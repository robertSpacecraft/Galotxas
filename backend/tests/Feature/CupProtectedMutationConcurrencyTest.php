<?php

namespace Tests\Feature;

use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\GameMatch;
use App\Models\Player;
use App\Services\GenerateCupService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\OfficializeCupResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;

/** NOT_RUN. Reuses the ancestral harness; execution/capture requires its own authorization. */
class CupProtectedMutationConcurrencyTest extends AncestorRaceTestCase
{
    public static function cupPairs(): array
    {
        return [
            ['cup-regenerate-preparatory', 'cup-regenerate-preparatory', 2],
            ['cup-regenerate-preparatory', 'cup-delete', 0],
            ['cup-delete', 'cup-regenerate-preparatory', 2],
            ['cup-delete', 'cup-delete', 0],
        ];
    }

    #[DataProvider('cupPairs')]
    public function test_unused_cup_mutations_serialize_without_partial_replacement(string $firstOperation, string $secondOperation, int $matches): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        [$first, $second, $before, $after] = $this->race(
            ['operation' => $firstOperation, 'category' => $f['category']->id],
            ['operation' => $secondOperation, 'category' => $f['category']->id], 'categories', 'championships',
        );
        foreach ([$first, $second] as $result) {
            $this->assertSame('ok', $result['status'], json_encode($result['chain'] ?? []));
            $this->assertSame(1, $result['begins']);
            $this->assertSame(1, $result['commits']);
            $this->assertSame(0, $result['rollbacks']);
            $this->assertFalse($result['physical_active_on_exit']);
            $this->assertSame(0, $result['pending_records']);
            $this->assertSame(0, $result['committed_records']);
        }
        $this->assertSame($matches, count($after['game_matches']));
        $this->assertSame($before['category_entries'], $after['category_entries']);
        $this->assertSame(end($second['snapshots']), $after);
    }

    public static function matchWriters(): array
    {
        $cases = [];
        foreach (['cup-regenerate-preparatory', 'cup-delete', 'cup-finals'] as $cup) {
            foreach (['report', 'admin', 'reset', 'validate', 'conflict', 'request', 'confirm'] as $writer) {
                foreach ([true, false] as $writerFirst) {
                    $cases[] = [$cup, $writer, $writerFirst];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('matchWriters')]
    public function test_real_match_writers_and_each_cup_scope_serialize_without_lost_history(string $operation, string $writerOperation, bool $writerFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($operation === 'cup-finals') {
            foreach (GameMatch::all() as $semi) {
                app(MatchResultService::class)->updateFromAdmin($semi, $f['category']->id, CarbonImmutable::parse($semi->scheduled_date),
                    $semi->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($semi));
            }
            $cup->generateFinals($f['category']);
        }
        $match = GameMatch::whereHas('round', fn ($query) => $query->where('stage', $operation === 'cup-finals' ? 'final' : 'semifinal'))->orderBy('id')->firstOrFail();
        $home = $match->homeEntry->player->user;
        $away = $match->awayEntry->player->user;
        if ($writerOperation === 'reset') {
            app(MatchResultService::class)->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date),
                $match->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        } elseif ($writerOperation === 'validate') {
            // Valid legacy result awaiting validation, without inventing a report.
            $match->update(['status' => 'submitted', 'home_score' => 10, 'away_score' => 0, 'submitted_by' => $home->id]);
        } elseif ($writerOperation === 'conflict') {
            app(MatchResultReportService::class)->submitReport($match, $home, 10, 0);
            app(MatchResultReportService::class)->submitReport($match->fresh(), $away, 0, 10);
        } elseif ($writerOperation === 'confirm') {
            app(MatchRescheduleRequestService::class)->submitRequest($match, $home, '2027-07-03', '18:00', $f['venue']->id);
        }
        $match->refresh();
        $writer = ['operation' => $writerOperation, 'match' => $match->id, 'category' => $f['category']->id,
            'user' => match ($writerOperation) {
                'report', 'request' => $home->id, 'confirm' => $away->id, default => $f['admin']->id,
            }, 'venue' => $f['venue']->id, 'write_precondition' => AdministrativeMatchPrecondition::for($match)];
        $generation = ['operation' => $operation, 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $generation,
            $writerFirst ? $generation : $writer, 'categories', 'categories');
        [$written, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $initialHistory = in_array($writerOperation, ['reset', 'validate', 'conflict', 'confirm'], true);
        if ($writerFirst || $initialHistory) {
            $this->assertSame('ok', $written['status'], json_encode($written['chain'] ?? []));
            $this->assertSame($writerOperation === 'reset' && $writerFirst
                ? ScheduleMutationConflictException::class : ScheduleGenerationException::class, $generated['class']);
            $this->assertSame(0, $generated['commits']);
            $this->assertSame(1, $generated['rollbacks']);
            $this->assertSame([], array_filter($generated['sql'], fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
            $this->assertSame(end($written['snapshots']), $after);
        } else {
            $this->assertSame('ok', $generated['status']);
            $this->assertSame(ModelNotFoundException::class, $written['class']);
            $this->assertSame(GameMatch::class, $written['missing_model']);
            $this->assertSame([$match->id], $written['missing_ids']);
            $this->assertSame(0, $written['commits']);
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
            $this->assertSame(end($generated['snapshots']), $after);
        }
    }

    public static function officialWriters(): array
    {
        $cases = [];
        foreach (['cup-regenerate-preparatory', 'cup-delete', 'cup-finals'] as $cup) {
            foreach (['officialize-cup', 'reopen-cup'] as $writer) {
                foreach ([true, false] as $writerFirst) {
                    $cases[] = [$cup, $writer, $writerFirst];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('officialWriters')]
    public function test_officialization_and_reopening_keep_all_cup_sources(string $operation, string $writerOperation, bool $writerFirst): void
    {
        $f = $this->createReadySinglesCup(4);
        $category = $f['category'];
        $category->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
        $category->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
        $admin = $this->createActiveAdmin();
        if ($writerOperation === 'reopen-cup') {
            app(OfficializeCupResultService::class)->officialize($category->id, $admin);
        }
        $writer = ['operation' => $writerOperation, 'category' => $category->id, 'user' => $admin->id];
        $generation = ['operation' => $operation, 'category' => $category->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $generation,
            $writerFirst ? $generation : $writer, 'categories', 'categories');
        [$written, $generated] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $written['status']);
        $blockedByCurrent = $writerOperation === 'officialize-cup' ? $writerFirst : ! $writerFirst;
        $this->assertSame($blockedByCurrent ? OfficialResultMutationBlockedException::class : ScheduleGenerationException::class, $generated['class']);
        $this->assertSame(0, $generated['commits']);
        $this->assertSame(1, $generated['rollbacks']);
        $this->assertSame($before['game_matches'], $after['game_matches']);
        $this->assertSame($before['rounds'], $after['rounds']);
        $this->assertSame(end($written['snapshots']), $after);
    }

    public static function participantWriters(): array
    {
        return [['ensure', true], ['ensure', false], ['register', true], ['register', false], ['team', true], ['team', false]];
    }

    #[DataProvider('participantWriters')]
    public function test_cup_deletion_and_participant_additions_keep_both_serialized_successes(string $operation, bool $writerFirst): void
    {
        $f = $this->writerFixture($operation === 'team' ? 'doubles' : 'singles', false);
        $writer = ['operation' => $operation, 'category' => $f['category']->id];
        if ($operation === 'register') {
            $player = Player::factory()->create();
            $this->withApprovedChampionshipRequest($f['category'], $player);
            $writer['player'] = $player->id;
        } else {
            $writer['player'] = $this->registeredPlayer($f['category'])->id;
            if ($operation === 'team') {
                $writer['partner'] = $this->registeredPlayer($f['category'])->id;
            }
        }
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        $delete = ['operation' => 'cup-delete', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $delete,
            $writerFirst ? $delete : $writer, 'categories', 'categories');
        $this->assertSame('ok', $first['status'], json_encode($first['chain'] ?? []));
        $this->assertSame('ok', $second['status'], json_encode($second['chain'] ?? []));
        $this->assertSame([], $after['game_matches']);
        $this->assertGreaterThan(count($before['category_entries']), count($after['category_entries']));
        $this->assertSame(end($second['snapshots']), $after);
    }

    public static function disappearingRoutes(): array
    {
        return [['championship', 'delete-cup'], ['season', 'delete-cup'],
            ['championship', 'generate-finals'], ['season', 'generate-finals']];
    }

    #[DataProvider('disappearingRoutes')]
    public function test_d09_d10_parent_disappearance_yields_a_real_404_without_dml(string $kind, string $action): void
    {
        $f = $this->writerFixture(withMatch: false);
        $h = $this->hierarchy($kind, $f['category'], false);
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id,
            'admin' => $f['admin']->id, 'http' => 'api'];
        $writer = ['operation' => 'writer-http', 'admin' => $f['admin']->id,
            'method' => $action === 'delete-cup' ? 'DELETE' : 'POST',
            'route' => '/admin/categories/'.$f['category']->id.'/'.($action === 'delete-cup' ? 'cup' : $action)];
        [$deleted, $failed] = $this->race($delete, $writer, 'categories', 'championships');
        $this->assertDelete($deleted, true, 'api');
        $this->assertSame(404, $failed['http']);
        $this->assertSame(0, $failed['commits']);
        $this->assertSame(1, $failed['rollbacks']);
        $this->assertSame([], array_filter($failed['sql'], fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
        $this->assertArrayNotHasKey('success', $failed['flash']);
    }

    public static function orders(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('orders')]
    public function test_report_and_replacement_preserve_history_or_return_missing_old_match(bool $reportFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        $match = GameMatch::orderBy('id')->firstOrFail();
        $report = ['operation' => 'report', 'match' => $match->id, 'user' => $match->homeEntry->player->user_id];
        $generation = ['operation' => 'cup-regenerate-preparatory', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($reportFirst ? $report : $generation,
            $reportFirst ? $generation : $report, 'categories', 'categories');
        [$reportResult, $generationResult] = $reportFirst ? [$first, $second] : [$second, $first];
        if ($reportFirst) {
            $this->assertSame('ok', $reportResult['status']);
            $this->assertSame(ScheduleGenerationException::class, $generationResult['class']);
            $this->assertSame(0, $generationResult['commits']);
            $this->assertSame(1, $generationResult['rollbacks']);
            $this->assertNotEmpty($after['match_result_reports']);
            $this->assertNotEmpty($after['game_match_result_revisions']);
            $this->assertSame(end($reportResult['snapshots']), $after);
        } else {
            $this->assertSame('ok', $generationResult['status']);
            $this->assertSame(ModelNotFoundException::class, $reportResult['class']);
            $this->assertSame(GameMatch::class, $reportResult['missing_model']);
            $this->assertSame([$match->id], $reportResult['missing_ids']);
            $this->assertSame([], $after['match_result_reports']);
            $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        }
    }

    #[DataProvider('orders')]
    public function test_finals_and_cup_delete_keep_validated_semifinals_and_their_revisions(bool $finalsFirst): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        foreach (GameMatch::all() as $match) {
            app(MatchResultService::class)->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date),
                $match->venue_id, 'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
        }
        $semis = DB::table('game_matches')->orderBy('id')->get()->toArray();
        $cup->generateFinals($f['category']);
        $finals = ['operation' => 'cup-finals', 'category' => $f['category']->id];
        $delete = ['operation' => 'cup-delete', 'category' => $f['category']->id];
        [$first, $second, $before, $after] = $this->race($finalsFirst ? $finals : $delete,
            $finalsFirst ? $delete : $finals, 'categories', 'championships');
        [$generation, $deletion] = $finalsFirst ? [$first, $second] : [$second, $first];
        $this->assertSame('ok', $generation['status']);
        $this->assertSame(ScheduleGenerationException::class, $deletion['class']);
        $this->assertSame(0, $deletion['commits']);
        $this->assertSame(1, $deletion['rollbacks']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        $this->assertSame($semis, DB::table('game_matches')->whereIn('id', array_column($semis, 'id'))->orderBy('id')->get()->toArray());
        $this->assertCount(4, $after['game_matches']);
    }
}
