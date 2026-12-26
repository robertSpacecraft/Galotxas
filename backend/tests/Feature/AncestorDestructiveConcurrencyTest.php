<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\Player;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;

class AncestorDestructiveConcurrencyTest extends AncestorRaceTestCase
{
    public static function writers(): array
    {
        $cases = [];
        foreach (['report', 'admin', 'reset', 'validate', 'conflict', 'withdraw', 'request', 'confirm',
            'officialize', 'officialize-cup', 'reopen-league', 'reopen-cup', 'ensure', 'register', 'team',
            'league', 'league-regenerate', 'cup-preparatory', 'cup-regenerate-preparatory',
            'cup-history', 'cup-regenerate-history', 'cup-finals', 'cup-delete', 'cup-delete-history'] as $operation) {
            foreach (['championship', 'season'] as $kind) {
                foreach ([true, false] as $writerFirst) {
                    foreach (['api', 'blade'] as $http) {
                        $cases[$operation.'-'.$kind.'-'.($writerFirst ? 'writer' : 'delete').'-'.$http] = [$operation, $kind, $writerFirst, $http];
                    }
                }
            }
        }

        return $cases;
    }

    #[DataProvider('writers')]
    public function test_production_writer_and_ancestor_http_delete(string $operation, string $kind, bool $writerFirst, string $http): void
    {
        $generator = str_starts_with($operation, 'league') || str_starts_with($operation, 'cup-');
        $official = str_starts_with($operation, 'officialize') || str_starts_with($operation, 'reopen');
        $cupHistory = in_array($operation, ['cup-history', 'cup-regenerate-history', 'cup-finals', 'cup-delete-history'], true);
        $leagueOfficial = in_array($operation, ['officialize', 'reopen-league'], true);
        if ($official || $cupHistory) {
            $ready = in_array($operation, ['officialize-cup', 'reopen-cup'], true)
                ? $this->createReadySinglesCup(4) : $this->createReadySinglesLeague(4, completed: ! $leagueOfficial);
            $f = $this->writerFixture();
            $f['category'] = $ready['category'];
            $f['category']->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
            $f['category']->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
        } else {
            $f = $this->writerFixture($operation === 'team' ? 'doubles' : 'singles',
                withMatch: ! in_array($operation, ['ensure', 'register', 'team'], true));
        }
        $h = $this->hierarchy($kind, $f['category'], ! $generator,
            $leagueOfficial ? fn ($target) => $this->generateOfficialLeagueCalendar($target, 10, true) : null);
        $category = $f['category'];
        $payload = $this->writerPayload($f, $operation) + ['category' => $category->id];
        $key = $this->cover($category);
        $siblingKey = $this->cover($h['sibling']);
        $this->cover($h['root']);
        if ($operation === 'reset') {
            app(MatchResultService::class)->updateFromAdmin($f['match'], $category->id, CarbonImmutable::parse('2027-07-02 17:00:00'),
                $f['venue']->id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
        } elseif ($operation === 'validate') {
            // Valid legacy official score awaiting administrative validation;
            // a single participant report intentionally leaves live scores NULL.
            $f['match']->update(['home_score' => 10, 'away_score' => 0, 'status' => 'submitted',
                'submitted_by' => $f['players'][0]->user_id]);
        } elseif ($operation === 'conflict') {
            app(MatchResultReportService::class)->submitReport($f['match'], $f['players'][0]->user, 10, 0, confirmed: true);
            app(MatchResultReportService::class)->disputeResult($f['match'], $f['players'][1]->user, 0, 10);
        } elseif ($operation === 'confirm') {
            app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id);
        } elseif ($operation === 'withdraw') {
            $payload['withdrawal'] = $this->withdrawalPayload($f);
        } elseif ($operation === 'ensure') {
            $payload['player'] = $this->registeredPlayer($category)->id;
        } elseif ($operation === 'register') {
            $player = Player::factory()->create();
            $this->withApprovedChampionshipRequest($category, $player);
            $payload['player'] = $player->id;
        } elseif ($operation === 'team') {
            $payload['player'] = $this->registeredPlayer($category)->id;
            $payload['partner'] = $this->registeredPlayer($category)->id;
        }
        if (in_array($operation, ['admin', 'reset', 'validate', 'conflict'], true)) {
            $payload['write_precondition'] = AdministrativeMatchPrecondition::for($f['match']);
        }
        if ($operation === 'league-regenerate') {
            app(GenerateLeagueScheduleService::class)->generate($category->championship);
        }
        if (in_array($operation, ['cup-regenerate-preparatory', 'cup-regenerate-history', 'cup-finals', 'cup-delete', 'cup-delete-history'], true)) {
            app(GenerateCupService::class)->generateSemifinals($category);
            if ($operation === 'cup-finals') {
                foreach ($category->rounds()->where('type', 'cup')->firstOrFail()->matches as $semi) {
                    app(MatchResultService::class)->updateFromAdmin($semi, $category->id, CarbonImmutable::parse($semi->scheduled_date),
                        $semi->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($semi));
                }
            }
        }
        if (str_starts_with($operation, 'reopen')) {
            $service = $operation === 'reopen-cup' ? OfficializeCupResultService::class : OfficializeLeagueResultService::class;
            app($service)->officialize($category->id, $f['admin']);
        }
        $deletion = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        [$first, $second, $before, $after, $locks] = $this->race($writerFirst ? $payload : $deletion,
            $writerFirst ? $deletion : $payload, 'categories', $generator ? 'championships' : 'categories',
            str_starts_with($operation, 'cup-') ? $h['championship']->id : ($leagueOfficial ? $category->id : null));
        [$writer, $delete] = $writerFirst ? [$first, $second] : [$second, $first];
        $protectedInitially = in_array($operation, ['reset', 'validate', 'conflict', 'league-regenerate'], true) || $official || $cupHistory;
        $protectedAfterWriter = in_array($operation, ['report', 'admin', 'reset', 'validate', 'conflict', 'withdraw', 'confirm', 'league', 'league-regenerate'], true) || $official || $cupHistory;
        $deferred = $operation === 'request' && $writerFirst || $operation === 'confirm' && ! $writerFirst;
        $deleted = ! $protectedInitially && ! $deferred && (! $writerFirst || ! $protectedAfterWriter);
        $this->assertDelete($delete, $deleted, $http, $deferred ? CategoryDeletionConflictException::DEFERRED_MESSAGE : null);
        if ($writerFirst || ! $deleted) {
            $this->assertSame('ok', $writer['status'], json_encode($writer['chain'] ?? $writer['http_failure']));
            $this->assertGreaterThanOrEqual(1, $writer['commits']);
            if (! $deleted) {
                $this->assertSame(end($writer['snapshots']), $after, 'Every committed writer row survives ancestor rejection');
            }
        } else {
            $this->assertSame('exception', $writer['status']);
            $this->assertSame(ModelNotFoundException::class, $writer['class'], json_encode($writer['chain']));
            $this->assertSame($generator ? Championship::class : Category::class, $writer['missing_model']);
            $this->assertSame([$generator ? $h['championship']->id : $category->id], $writer['missing_ids']);
            $this->assertNull($writer['errno']);
            $this->assertSame(0, $writer['commits']);
            $this->assertSame(1, $writer['rollbacks']);
        }
        $rootIds = array_column($after[$kind.'s'], 'id');
        $this->assertSame(! $deleted, in_array($h['root']->id, $rootIds));
        $this->assertSame(! $deleted, Storage::disk('e6_ancestor_race')->exists($key));
        if ($kind === 'season' || ! $generator) {
            $this->assertSame(! $deleted, in_array($h['sibling']->id, array_column($after['categories'], 'id')));
            $this->assertSame(! $deleted, Storage::disk('e6_ancestor_race')->exists($siblingKey));
        }
        if ($deleted) {
            $this->assertSame([], array_values(array_filter($after['categories'], fn ($row) => (int) $row['championship_id'] === $h['championship']->id)));
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
            $this->assertSame($before['match_result_reports'], $after['match_result_reports']);
            $this->assertSame($before['category_entry_withdrawals'], $after['category_entry_withdrawals']);
            $this->assertSame($before['match_reschedule_requests'], $after['match_reschedule_requests']);
            $committed = $writerFirst ? end($writer['snapshots']) : $before;
            $this->assertSame(count($committed['teams']), count($after['teams']));
            $this->assertSame($committed['team_members'], $after['team_members']);
            foreach ($after['teams'] as $team) {
                if (in_array($team['id'], array_column(array_filter($before['teams'], fn ($row) => (int) $row['category_id'] === $category->id), 'id'))) {
                    $this->assertNull($team['category_id']);
                }
            }
        } else {
            $this->assertSame([], $delete['media_deletes']);
        }
        $this->evidence['classification'] = ['kind' => $kind, 'operation' => $operation, 'writer_first' => $writerFirst,
            'http' => $http, 'deleted' => $deleted, 'decision' => $deleted ? 'ALLOW_CORE' : ($deferred ? 'DEFER_PRODUCT' : 'DENY_PROTECTED')];
    }
}
