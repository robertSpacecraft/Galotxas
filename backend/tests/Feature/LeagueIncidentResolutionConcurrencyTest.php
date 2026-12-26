<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\LeagueIncidentResolutionException;
use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;
use Tests\Support\LegacyResultFlow;

/**
 * G0.4 W2/P-2: the incident writer against the real writers it can cross.
 * Every pair serializes on the category row (`lockAndGuardMatch` or the
 * officialization/withdrawal roots); the waiter re-reads under that lock.
 */
final class LeagueIncidentResolutionConcurrencyTest extends AncestorRaceTestCase
{
    private const STALE = 'La previsualización ha caducado; vuelve a previsualizar.';

    #[DataProvider('orders')]
    public function test_request_confirmation_and_closure_have_one_winner(bool $resolveFirst): void
    {
        $f = $this->league();
        $match = $f['requested'];
        $before = $this->rows('match_reschedule_requests');
        $other = ['operation' => 'league-reschedule-confirm', 'match' => $match->id, 'user' => $match->homeEntry->player->user_id];
        [$resolution, $writer, $final] = $this->compete($resolveFirst, $f, $this->resolve($f, $match, 'reschedule_request'), $other);
        if ($resolveFirst) {
            $this->assertOk($resolution);
            $this->assertRejected($writer, InvalidArgumentException::class, MatchRescheduleRequestService::CLOSED_MESSAGE);
            $this->assertSame($before, $final['match_reschedule_requests']);
            $this->assertSame($match->getRawOriginal('scheduled_date'), $match->fresh()->getRawOriginal('scheduled_date'));
            $this->assertResolutions(1);
        } else {
            $this->assertOk($writer);
            $this->assertRejected($resolution, LeagueIncidentResolutionException::class, self::STALE);
            $this->assertSame('2027-08-20 18:00:00', $match->fresh()->getRawOriginal('scheduled_date'));
            $this->assertResolutions(0);
        }
    }

    #[DataProvider('orders')]
    public function test_request_modification_and_closure_have_one_winner(bool $resolveFirst): void
    {
        $f = $this->league();
        $match = $f['requested'];
        $before = $this->rows('match_reschedule_requests');
        $other = ['operation' => 'cup-reschedule', 'match' => $match->id, 'user' => $match->awayEntry->player->user_id, 'date' => '2027-08-27'];
        [$resolution, $writer, $final] = $this->compete($resolveFirst, $f, $this->resolve($f, $match, 'reschedule_request'), $other);
        if ($resolveFirst) {
            $this->assertOk($resolution);
            $this->assertRejected($writer, InvalidArgumentException::class, MatchRescheduleRequestService::CLOSED_MESSAGE);
            $this->assertSame($before, $final['match_reschedule_requests']);
            $this->assertResolutions(1);
        } else {
            $this->assertOk($writer);
            $this->assertRejected($resolution, LeagueIncidentResolutionException::class, self::STALE);
            $this->assertSame(['2027-08-27 20:00:00'], array_column($final['match_reschedule_requests'], 'requested_scheduled_date'));
            $this->assertResolutions(0);
        }
    }

    #[DataProvider('orders')]
    public function test_rival_report_confirmation_and_report_closure_have_one_winner(bool $resolveFirst): void
    {
        $f = $this->league();
        $match = $f['orphan'];
        $before = $this->rows('match_result_reports');
        $other = ['operation' => 'league-report-confirm', 'match' => $match->id, 'user' => $match->awayEntry->player->user_id];
        [$resolution, $writer, $final] = $this->compete($resolveFirst, $f, $this->resolve($f, $match, 'result_report'), $other);
        if ($resolveFirst) {
            $this->assertOk($resolution);
            $this->assertRejected($writer, InvalidArgumentException::class, MatchResultReportService::CLOSED_MESSAGE);
            $this->assertSame($before, $final['match_result_reports']);
            $this->assertSame('scheduled', $match->fresh()->status->value);
            $this->assertResolutions(1);
        } else {
            // R1: a report of a match reset by the organization is never reactivated.
            $this->assertRejected($writer, InvalidArgumentException::class, MatchResultReportService::ORGANIZATION_MESSAGE);
            $this->assertOk($resolution);
            $this->assertSame($before, $final['match_result_reports']);
            $this->assertSame('scheduled', $match->fresh()->status->value);
            $this->assertResolutions(1);
        }
    }

    #[DataProvider('orders')]
    public function test_administrative_result_and_report_closure_keep_the_genuine_route(bool $resolveFirst): void
    {
        $f = $this->league();
        $match = $f['orphan'];
        $before = $this->rows('match_result_reports');
        $other = ['operation' => 'cup-score', 'category' => $f['category']->id, 'match' => $match->id, 'status' => 'validated',
            'user' => $f['admin']->id, 'write_precondition' => app(MatchWritePrecondition::class)->token($match->fresh(), false)];
        [$resolution, $writer, $final] = $this->compete($resolveFirst, $f, $this->resolve($f, $match, 'result_report'), $other);
        // The closure never blocks the audited administrative result: a genuine
        // result after a closure is the approved route; before it, the closure is stale.
        $this->assertOk($writer);
        $this->assertSame('validated', $match->fresh()->status->value);
        $this->assertSame($before, $final['match_result_reports']);
        if ($resolveFirst) {
            $this->assertOk($resolution);
            $this->assertResolutions(1);
        } else {
            $this->assertRejected($resolution, LeagueIncidentResolutionException::class, self::STALE);
            $this->assertResolutions(0);
        }
    }

    #[DataProvider('orders')]
    public function test_officialization_rereads_the_last_closed_request(bool $resolveFirst): void
    {
        $f = $this->league(completed: true);
        $match = $f['requested'];
        $validated = $match->fresh()->getRawOriginal();
        $other = ['operation' => 'officialize', 'category' => $f['category']->id, 'user' => $f['admin']->id];
        [$resolution, $official, $final] = $this->compete($resolveFirst, $f, $this->resolve($f, $match, 'reschedule_request'), $other);
        $this->assertOk($resolution);
        $this->assertResolutions(1);
        $this->assertSame($validated, $match->fresh()->getRawOriginal(), 'El cierre no altera el resultado validado.');
        if ($resolveFirst) {
            $this->assertOk($official);
            $result = $f['category']->officialResults()->league()->official()->sole();
            $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
            $fixture = collect($payload['fixtures'])->firstWhere('id', $match->id);
            $this->assertSame($this->rows('league_incident_resolutions')[0]['id'], $fixture['incident_resolutions'][0]['id']);
        } else {
            $this->assertRejected($official, LeagueOfficializationNotReadyException::class);
            $this->assertSame([], $final['category_official_results']);
        }
    }

    #[DataProvider('orders')]
    public function test_a_blocked_withdrawal_preview_is_never_enabled_by_a_concurrent_closure(bool $resolveFirst): void
    {
        $f = $this->league(completed: true);
        $match = $f['requested'];
        $entry = $match->home_entry_id;
        $service = app(CategoryEntryWithdrawalService::class);
        $preview = $service->preview($f['category']->id, $entry);
        $this->assertSame(['pending_reschedule'], array_column($preview['blocked'], 'reason'));
        $withdraw = ['operation' => 'withdraw', 'withdrawal' => [
            'categoryId' => $f['category']->id, 'entryId' => $entry, 'actor' => $f['admin']->id, 'reason' => 'Retirada concurrente',
            'expectedDigest' => $preview['digest'], 'confirmAllNotPlayed' => true,
            'confirmedNotPlayedIds' => array_column($preview['proposed_not_played'], 'id'), 'attestPastOrUndatedNotPlayed' => true,
        ]];
        [$resolution, $withdrawal, $final] = $this->compete($resolveFirst, $f, $this->resolve($f, $match, 'reschedule_request'), $withdraw);
        $this->assertOk($resolution);
        // Resolution first: the withdrawal re-reads the closure and its preview is stale.
        // Withdrawal first: the unchanged state still holds the pending request.
        $this->assertRejected($withdrawal, CategoryEntryIntegrityException::class, $resolveFirst
            ? self::STALE : 'Hay partidos bloqueados que deben resolverse antes de retirar la entrada.');
        $this->assertSame([], $final['category_entry_withdrawals']);
        $this->assertSame('approved', $final['category_entries'][array_search($entry, array_column($final['category_entries'], 'id'))]['status']);
        $this->assertResolutions(1);
    }

    public static function orders(): array
    {
        return ['resolution-first' => [true], 'writer-first' => [false]];
    }

    /** Four entries, D07 calendar, an orphan report and a pending request. */
    private function league(bool $completed = false): array
    {
        $league = $this->createReadySinglesLeague(4, instrumented: true, completed: false);
        $category = $league['category'];
        $admin = $this->createActiveAdmin();
        foreach ($league['players'] as $player) {
            \App\Models\CategoryRegistration::factory()->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
        }
        $matches = GameMatch::query()->whereIn('id', $league['matches']->modelKeys())->orderBy('id')->get()->values();
        [$orphan, $requested] = [$matches[0], $matches[1]];
        $results = app(MatchResultService::class);
        app(MatchRescheduleRequestService::class)->submitRequest($requested, $requested->awayEntry->player->user, '2027-08-20', '18:00', $requested->venue_id);
        if ($completed) {
            foreach ($matches as $match) {
                $this->validate($category->id, $match->fresh(), $admin);
            }
        } else {
            LegacyResultFlow::report($orphan, $orphan->homeEntry->player->user, 10, 4);
            $orphan = $orphan->fresh();
            $results->updateFromAdmin($orphan, $category->id, CarbonImmutable::parse($orphan->getRawOriginal('scheduled_date')), $orphan->venue_id,
                'scheduled', null, null, $admin, AdministrativeMatchPrecondition::for($orphan));
        }

        return ['category' => $category, 'admin' => $admin, 'orphan' => $orphan->fresh(), 'requested' => $requested->fresh()];
    }

    private function validate(int $category, GameMatch $match, User $admin): void
    {
        $homeWins = $match->home_entry_id < $match->away_entry_id;
        app(MatchResultService::class)->updateFromAdmin($match, $category, CarbonImmutable::parse($match->getRawOriginal('scheduled_date')),
            $match->venue_id, 'validated', $homeWins ? 10 : 6, $homeWins ? 6 : 10, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function resolve(array $f, GameMatch $match, string $type): array
    {
        $preview = app(LeagueIncidentResolutionService::class)->preview($f['category']->id, $match->id, $type);
        $this->assertTrue($preview['eligible'], json_encode($preview['blockers']));

        return ['operation' => 'league-incident-resolve', 'category' => $f['category']->id, 'match' => $match->id, 'type' => $type,
            'user' => $f['admin']->id, 'digest' => $preview['digest'], 'evidence' => $preview['open_ids']];
    }

    /** Both orders hold the first transaction on the category row until the second waits on it. */
    private function compete(bool $resolveFirst, array $f, array $resolve, array $other): array
    {
        [$first, $second, , $after] = $this->race($resolveFirst ? $resolve : $other, $resolveFirst ? $other : $resolve,
            'categories', 'categories', $f['category']->id);
        foreach ([$first, $second] as $worker) {
            $this->assertSingleTransaction($worker);
        }
        // The waiter re-read the evidence under the lock released by the first transaction.
        $waiter = $second;
        $this->assertNotEmpty(array_filter($waiter['sql'], fn (array $row): bool => isset($row['sql'])
            && str_contains($row['sql'], 'for update') && preg_match('/from `(match_reschedule_requests|match_result_reports|league_incident_resolutions|game_matches)`/', $row['sql']) === 1));
        $after['league_incident_resolutions'] = $this->rows('league_incident_resolutions');

        return $resolveFirst ? [$first, $second, $after] : [$second, $first, $after];
    }

    private function rows(string $table): array
    {
        return $this->observer()->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    }

    private function assertResolutions(int $count): void
    {
        $rows = $this->rows('league_incident_resolutions');
        $this->assertCount($count, $rows);
        $this->assertCount($count === 0 ? 0 : 1, array_unique(array_column($rows, 'operation_id')));
    }

    private function assertOk(array $result): void
    {
        $this->assertSame('ok', $result['status'], json_encode($result['chain'] ?? []));
    }

    private function assertRejected(array $result, string $class, ?string $message = null): void
    {
        $this->assertSame('exception', $result['status']);
        $this->assertSame($class, $result['class'], json_encode($result['chain'] ?? []));
        if ($message !== null) {
            $this->assertSame($message, $result['chain'][0]['message']);
        }
        $this->assertSame(0, $result['commits']);
    }
}
