<?php

namespace Tests\Feature;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CupAlreadyOfficialException;
use App\Exceptions\CupOfficializationNotReadyException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\NoCurrentCupOfficialResultException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Models\Category;
use App\Models\GameMatch;
use App\Models\PublicIdentityAuthorization;
use App\Models\User;
use App\Services\CategoryArchiveService;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\CupCompetition\PersistCupOfficialResultV2;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\GenerateCupService;
use App\Services\MatchWritePrecondition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Support\AncestorRaceTestCase;
use Tests\Support\LegacyResultFlow;

/**
 * W2/P-2 crossings of Cup v2 officialization and reopening. Every case runs two
 * independent PHP processes with their own PDO, holds the first one on a real
 * InnoDB lock and proves the second waited on the expected record before both
 * resolve with exactly one COMMIT or ROLLBACK.
 */
class CupOfficialResultV2ConcurrencyTest extends AncestorRaceTestCase
{
    use CreatesAccreditedCupFixture;

    public function test_two_emissions_publish_exactly_one_version(): void
    {
        [$category, $admin] = $this->resolvedCup();
        $emit = $this->emit($category, $admin);
        [$first, $second, $state] = $this->compete(true, $category, $emit, $emit);
        $this->assertOutcome($first, null);
        $this->assertOutcome($second, CupAlreadyOfficialException::class);
        $this->assertCount(1, $state['cup_official_sources']);
        $this->assertCount(4, $state['cup_official_participants']);
        $this->assertVerified($first['official_result']);
    }

    #[DataProvider('orders')]
    public function test_blade_officialization_and_withdrawal_serialize_on_the_writer_root(bool $emitFirst): void
    {
        [$category, $admin, , $third] = $this->pendingFixture('third');
        $entryId = $third->home_entry_id;
        $withdraw = $this->withdraw($category, $admin, $entryId);
        $http = ['operation' => 'writer-http', 'admin' => $admin->id, 'follow_error' => false];
        $issuance = $http + ['route' => route('admin.categories.official-results.cup.officialize', $category, false)];
        $withdrawal = $http + ['route' => route('admin.categories.cup-participation.confirm', $category, false),
            'data' => ['operation' => 'withdrawal', 'entry_id' => $entryId, 'reason' => 'Retirada concurrente', 'digest' => $withdraw['digest']]];
        [$first, $second, , $after, $wait] = $this->race(
            $emitFirst ? $issuance : $withdrawal, $emitFirst ? $withdrawal : $issuance,
            'categories', 'categories', $category->id,
        );

        [$issued, $withdrawn] = $emitFirst ? [$first, $second] : [$second, $first];
        foreach ([$issued, $withdrawn] as $worker) {
            $this->assertSame(302, $worker['http']);
            $this->assertSame(1, $worker['begins']);
            $this->assertFalse($worker['physical_active_on_exit']);
            $this->assertSame(0, $worker['level_on_exit']);
        }
        $this->assertSame('READ COMMITTED', $wait[0]['requester_isolation']);
        $this->assertSame('READ COMMITTED', $wait[0]['blocker_isolation']);
        $this->assertSame('Retirada registrada.', $withdrawn['flash']['success']);
        $this->assertSame(1, $withdrawn['commits']);
        $this->assertArrayHasKey($emitFirst ? 'error' : 'success', $issued['flash']);
        $this->assertSame($emitFirst ? 1 : 0, $issued['rollbacks']);
        $this->assertSame($emitFirst ? 0 : 1, $issued['commits']);
        $this->assertCount(1, $after['cup_withdrawal_resolutions']);
        $this->assertCount($emitFirst ? 0 : 1, $after['cup_official_sources']);
        if (! $emitFirst) {
            $verified = $this->assertVerified($after['cup_official_sources'][0]['official_result_id']);
            $this->assertSame(['played', 'played', 'walkover', 'walkover'], array_column($verified['participants'], 'position_source'));
        }
    }

    #[DataProvider('orders')]
    public function test_public_cup_reader_and_blade_reopen_observe_one_committed_version(bool $readFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $category->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->championship->season->forceFill(['is_public' => true])->save();
        $official = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $read = ['operation' => 'writer-http', 'route' => "/api/v1/categories/{$category->id}/official-results",
            'method' => 'GET', 'accept' => 'application/json'];
        if ($readFirst) {
            $read['barriers'] = [['contains' => 'lock in share mode', 'for_update' => false]];
        }
        $reopen = ['operation' => 'writer-http', 'admin' => $admin->id,
            'route' => route('admin.categories.official-results.reopen', [$category, $official], false),
            'data' => ['reason' => 'Reapertura concurrente']];

        [$first, $second, $before, $after, $waits] = $this->race(
            $readFirst ? $read : $reopen, $readFirst ? $reopen : $read, 'categories', 'categories',
        );
        [$public, $reopened] = $readFirst ? [$first, $second] : [$second, $first];
        $this->assertSame(200, $public['http']);
        $this->assertSame(302, $reopened['http']);
        $this->assertArrayHasKey('success', $reopened['flash']);
        foreach ([$public, $reopened] as $worker) {
            $this->assertSame([1, 1, 0], [$worker['begins'], $worker['commits'], $worker['rollbacks']]);
            $this->assertFalse($worker['physical_active_on_exit']);
            $this->assertSame(0, $worker['level_on_exit']);
        }
        $this->assertSame('PRIMARY', $waits[0]['lock_index']);
        $this->assertSame('PRIMARY', $waits[0]['blocking_index']);
        $this->assertSame((string) $category->id, $waits[0]['lock_data']);
        $this->assertSame($waits[0]['lock_data'], $waits[0]['blocking_data']);
        $this->assertSame($readFirst ? 'READ COMMITTED' : 'REPEATABLE READ', $waits[0]['requester_isolation']);
        $this->assertSame($readFirst ? 'REPEATABLE READ' : 'READ COMMITTED', $waits[0]['blocker_isolation']);
        $this->assertStringStartsWith($readFirst ? 'X' : 'S', $waits[0]['lock_mode']);
        $this->assertStringStartsWith($readFirst ? 'S' : 'X', $waits[0]['blocking_mode']);
        $commit = collect($first['events'])->sole('event', 'commit_ack');
        $observed = $this->evidence['wait_observed_ns'];
        $this->assertGreaterThan($observed, $commit['sent_ns']);
        $waitedStatement = collect($second['sql'])->sole(fn ($statement) => isset($statement['sent_ns'], $statement['ack_ns'])
            && $statement['sent_ns'] <= $observed && $statement['ack_ns'] >= $commit['sent_ns']);
        $this->assertStringContainsString($readFirst ? 'for update' : 'lock in share mode', $waitedStatement['sql']);
        $this->assertSame($before['cup_official_sources'], $after['cup_official_sources']);
        $this->assertSame($before['cup_official_participants'], $after['cup_official_participants']);
        $this->assertSame('reopened', $this->assertVerified($official->id)['root']['status']);
        $this->assertSame(1, $public['json']['data']['league']['version']);
        $cup = $public['json']['data']['cup'];
        if ($readFirst) {
            $this->assertSame(1, $cup['version']);
            $this->assertSame([1, 2, 3, 4], array_column($cup['positions'], 'position'));
        } else {
            $this->assertNull($cup);
        }
    }

    #[DataProvider('pendingFixtures')]
    public function test_a_withdrawal_in_a_pending_fixture_is_seen_only_if_committed_first(bool $emitFirst, string $stage): void
    {
        [$category, $admin, $final, $third] = $this->pendingFixture($stage);
        $pending = $stage === 'final' ? $final : $third;
        $withdraw = $this->withdraw($category, $admin, $pending->home_entry_id);
        [$e, $w, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $withdraw);
        $this->assertOutcome($w, null);
        $this->assertOutcome($e, $emitFirst ? CupOfficializationNotReadyException::class : null);
        $this->assertCount(1, $state['cup_withdrawal_resolutions']);
        $this->assertCount($emitFirst ? 0 : 1, $state['cup_official_sources']);
        if (! $emitFirst) {
            $verified = $this->assertVerified($e['official_result']);
            $walkover = array_values(array_filter($verified['participants'], fn ($row) => $row['position_source'] === 'walkover'));
            $this->assertSame($stage === 'final' ? [1, 2] : [3, 4], array_column($walkover, 'final_position'));
            $this->assertNotContains($pending->id, array_column($verified['match_snapshots'], 'source_game_match_id'));
        }
    }

    #[DataProvider('orders')]
    public function test_a_direct_third_place_result_is_included_only_if_committed_first(bool $emitFirst): void
    {
        [$category, $admin, , $third] = $this->pendingFixture('third');
        $report = ['operation' => 'cup-report', 'match' => $third->id, 'user' => $third->homeEntry->player->user_id];
        [$e, $r, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $report);
        $this->assertOutcome($r, null);
        $this->assertOutcome($e, $emitFirst ? CupOfficializationNotReadyException::class : null);
        $this->assertCount(1, $state['match_result_reports']);
        $this->assertCount($emitFirst ? 0 : 4, $state['cup_official_participants']);
        $this->assertSame('validated', $third->fresh()->status->value);
    }

    public function test_a_historical_pending_third_place_report_keeps_the_emission_blocked(): void
    {
        [$category, $admin, , $third] = $this->pendingFixture('third');
        LegacyResultFlow::pending($third, $third->homeEntry->player->user, 10, 4);
        $this->assertThrows(fn () => app(PersistCupOfficialResultV2::class)->persist($category->id, $admin), CupOfficializationNotReadyException::class);
        $this->assertDatabaseCount('cup_official_sources', 0);
        $this->assertDatabaseCount('match_result_reports', 1);
    }

    #[DataProvider('orders')]
    public function test_validation_of_the_third_place_is_included_only_if_committed_first(bool $emitFirst): void
    {
        [$category, $admin, , $third] = $this->pendingFixture('third');
        $submitted = $this->cupResult($category, $third, $admin, 'submitted');
        $validate = ['operation' => 'cup-validate', 'match' => $third->id, 'user' => $admin->id,
            'write_precondition' => app(MatchWritePrecondition::class)->token($submitted->fresh(), false)];
        [$e, $v, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $validate);
        $this->assertOutcome($v, null);
        $this->assertOutcome($e, $emitFirst ? CupOfficializationNotReadyException::class : null);
        $this->assertCount($emitFirst ? 0 : 4, $state['cup_official_participants']);
        $this->assertSame('validated', $third->fresh()->status->value);
    }

    #[DataProvider('scoreOrders')]
    public function test_third_place_reset_or_correction_and_emission_have_one_winner(bool $emitFirst, string $status): void
    {
        [$category, $admin, , , , $third] = $this->resolvedCup();
        $score = ['operation' => 'cup-score', 'category' => $category->id, 'match' => $third->id, 'status' => $status, 'user' => $admin->id,
            'write_precondition' => app(MatchWritePrecondition::class)->token($third, false)];
        [$e, $s, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $score);
        // Cup v2 protects the third place: an emission committed first blocks the late writer.
        $this->assertOutcome($s, $emitFirst ? OfficialResultMutationBlockedException::class : null);
        $this->assertOutcome($e, ! $emitFirst && $status === 'scheduled' ? CupOfficializationNotReadyException::class : null);
        $this->assertSame($emitFirst ? 'validated' : $status, $third->fresh()->status->value);
        if ($e['status'] === 'ok') {
            $snapshot = array_column($this->assertVerified($e['official_result'])['match_snapshots'], null, 'source_game_match_id')[$third->id];
            $this->assertSame($third->fresh()->home_score, $snapshot['home_score']);
            $this->assertSame($third->fresh()->away_score, $snapshot['away_score']);
        }
        $this->assertCount($e['status'] === 'ok' ? 1 : 0, $state['cup_official_sources']);
    }

    #[DataProvider('orders')]
    public function test_finals_generation_and_emission_serialize(bool $emitFirst): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        $generate = ['operation' => 'cup-accredited-finals', 'category' => $category->id];
        [$e, $g, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $generate);
        $this->assertOutcome($g, null);
        $this->assertOutcome($e, CupOfficializationNotReadyException::class);
        $this->assertCount(2, array_merge($this->cupFixtures($category, 'final'), $this->cupFixtures($category, 'third_place')));
        $this->assertSame([], $state['cup_official_sources']);
    }

    #[DataProvider('orders')]
    public function test_the_draw_cannot_be_removed_and_never_reaches_a_partial_version(bool $emitFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $delete = ['operation' => 'cup-delete', 'category' => $category->id];
        [$e, $d, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $delete);
        $this->assertOutcome($e, null);
        // Emission first: the v2 guard blocks D09; deletion first: the genuine results keep the bracket.
        $this->assertOutcome($d, $emitFirst ? OfficialResultMutationBlockedException::class : ScheduleGenerationException::class);
        $this->assertCount(1, $state['cup_draw_sources']);
        $this->assertVerified($e['official_result']);
    }

    #[DataProvider('orderedDeletions')]
    public function test_protected_direct_and_ancestral_deletion_keeps_the_v2_aggregate(bool $emitFirst, string $kind): void
    {
        [$category, $admin] = $this->resolvedCup();
        $delete = ['operation' => 'delete', 'kind' => $kind, 'http' => 'service', 'root' => match ($kind) {
            'category' => $category->id,
            'championship' => $category->championship_id,
            'season' => $category->championship->season_id,
        }];
        [$e, $d, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $delete);
        $this->assertOutcome($e, null);
        $this->assertOutcome($d, OfficialResultMutationBlockedException::class);
        $this->assertCount(2, $state['category_official_results']);
        $this->assertVerified($e['official_result']);
    }

    #[DataProvider('orders')]
    public function test_archive_and_emission_exclude_each_other(bool $emitFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $archive = ['operation' => 'archive', 'category' => $category->id, 'user' => $admin->id,
            'digest' => app(CategoryArchiveService::class)->preview($category, 'archived', $admin)['digest']];
        [$e, $a, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $archive);
        $this->assertOutcome($e, $emitFirst ? null : CategoryArchivedException::class);
        $this->assertOutcome($a, $emitFirst ? InvalidArgumentException::class : null);
        $this->assertCount($emitFirst ? 1 : 0, $state['cup_official_sources']);
        $this->assertCount($emitFirst ? 0 : 1, $state['category_archive_events']);
    }

    #[DataProvider('orders')]
    public function test_actor_deactivation_is_reflected_only_if_committed_before_emission(bool $emitFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $deactivate = ['operation' => 'deactivate-actor', 'user' => $admin->id];
        [$e, $d, $state] = $this->compete($emitFirst, $category, $this->emit($category, $admin), $deactivate, 'users', $admin->id);
        $this->assertOutcome($d, null);
        $this->assertOutcome($e, $emitFirst ? null : InvalidOfficialResultActorException::class);
        $this->assertCount($emitFirst ? 1 : 0, $state['cup_official_sources']);
        $this->assertFalse($admin->fresh()->active);
    }

    #[DataProvider('orders')]
    public function test_identity_revocation_is_reflected_only_if_committed_before_emission(bool $emitFirst): void
    {
        [$category, $admin, , , $final] = $this->resolvedCup();
        $player = $final->winnerEntry->player;
        $player->update(['birth_date' => now()->subYears(13)->format('Y-m-d'), 'nickname' => 'Alias autorizado']);
        $authorization = PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $player->id, 'mode' => 'alias']);
        $emit = [...$this->emit($category, $admin), 'identity_enabled' => true];
        $revoke = ['operation' => 'revoke-public-identity', 'authorization' => $authorization->id, 'user' => $admin->id];
        [$e, $r, $state] = $this->compete($emitFirst, $category, $emit, $revoke, 'public_identity_authorizations', $authorization->id);
        $this->assertOutcome($r, null);
        $this->assertOutcome($e, null);
        $row = collect($state['cup_official_participants'])->firstWhere('source_player_id', $player->id);
        $this->assertSame(1, $row['final_position']);
        $this->assertSame($emitFirst ? 'Alias autorizado' : 'Participante', $row['public_display_name']);
        $this->assertSame('revoked', $authorization->fresh()->state->value);
        $this->assertVerified($e['official_result']);
    }

    #[DataProvider('orders')]
    public function test_reopening_and_a_new_emission_produce_a_contiguous_history(bool $reopenFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $original = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $reopen = $this->reopen($category, $admin, $original->id);
        [$r, $e, $state] = $this->compete($reopenFirst, $category, $reopen, $this->emit($category, $admin));
        $this->assertOutcome($r, null);
        $this->assertOutcome($e, $reopenFirst ? null : CupAlreadyOfficialException::class);
        $this->assertSame($reopenFirst ? ['reopened', 'official'] : ['reopened'],
            array_column(array_values(array_filter($state['category_official_results'], fn ($row) => $row['competition_part'] === 'cup')), 'status'));
        $this->assertSame($reopenFirst ? [1, 2] : [1], array_column($state['cup_official_sources'], 'official_version'));
        $this->assertVerified($original->id);
        if ($reopenFirst) {
            $this->assertVerified($e['official_result']);
        }
    }

    public function test_two_reopenings_change_the_lifecycle_once(): void
    {
        [$category, $admin] = $this->resolvedCup();
        $original = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $reopen = $this->reopen($category, $admin, $original->id);
        [$first, $second, $state] = $this->compete(true, $category, $reopen, $reopen);
        $this->assertOutcome($first, null);
        $this->assertOutcome($second, NoCurrentCupOfficialResultException::class);
        $this->assertSame('reopened', collect($state['category_official_results'])->firstWhere('id', $original->id)['status']);
        $this->assertVerified($original->id);
    }

    #[DataProvider('scoreOrders')]
    public function test_third_place_writer_is_released_only_after_a_committed_reopening(bool $reopenFirst, string $status): void
    {
        [$category, $admin, , , , $third] = $this->resolvedCup();
        $original = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $score = ['operation' => 'cup-score', 'category' => $category->id, 'match' => $third->id, 'status' => $status, 'user' => $admin->id,
            'write_precondition' => app(MatchWritePrecondition::class)->token($third, false)];
        [$r, $s] = $this->compete($reopenFirst, $category, $this->reopen($category, $admin, $original->id), $score);
        $this->assertOutcome($r, null);
        $this->assertOutcome($s, $reopenFirst ? null : OfficialResultMutationBlockedException::class);
        $this->assertSame($reopenFirst ? $status : 'validated', $third->fresh()->status->value);
        $this->assertVerified($original->id);
    }

    #[DataProvider('orders')]
    public function test_league_reopening_stays_blocked_by_the_accredited_draw_around_cup_reopening(bool $reopenFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $league = $category->officialResults()->where('competition_part', 'league')->sole();
        $original = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $other = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $league->id];
        [$r, $l, $state] = $this->compete($reopenFirst, $category, $this->reopen($category, $admin, $original->id), $other);
        $this->assertOutcome($r, null);
        $this->assertOutcome($l, CupParticipationException::class, 'league_reopen_cup_draw');
        $this->assertSame('official', collect($state['category_official_results'])->firstWhere('id', $league->id)['status']);
    }

    #[DataProvider('orders')]
    public function test_archive_and_reopening_exclude_each_other(bool $reopenFirst): void
    {
        [$category, $admin] = $this->resolvedCup();
        $original = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $archive = ['operation' => 'archive', 'category' => $category->id, 'user' => $admin->id,
            'digest' => app(CategoryArchiveService::class)->preview($category, 'archived', $admin)['digest']];
        [$r, $a, $state] = $this->compete($reopenFirst, $category, $this->reopen($category, $admin, $original->id), $archive);
        $this->assertOutcome($r, $reopenFirst ? null : CategoryArchivedException::class);
        $this->assertOutcome($a, $reopenFirst ? InvalidArgumentException::class : null);
        $this->assertSame($reopenFirst ? 'reopened' : 'official', collect($state['category_official_results'])->firstWhere('id', $original->id)['status']);
        $this->assertVerified($original->id);
    }

    #[DataProvider('orderedDeletions')]
    public function test_protected_deletion_never_removes_a_reopened_v2_version(bool $reopenFirst, string $kind): void
    {
        [$category, $admin] = $this->resolvedCup();
        $original = app(PersistCupOfficialResultV2::class)->persist($category->id, $admin);
        $delete = ['operation' => 'delete', 'kind' => $kind, 'http' => 'service', 'root' => match ($kind) {
            'category' => $category->id,
            'championship' => $category->championship_id,
            'season' => $category->championship->season_id,
        }];
        [$r, $d, $state] = $this->compete($reopenFirst, $category, $this->reopen($category, $admin, $original->id), $delete);
        $this->assertOutcome($r, null);
        $this->assertOutcome($d, OfficialResultMutationBlockedException::class);
        $this->assertCount(1, $state['cup_official_sources']);
        $this->assertVerified($original->id);
    }

    public static function pendingFixtures(): array
    {
        return ['final-emission-first' => [true, 'final'], 'final-withdrawal-first' => [false, 'final'],
            'third-emission-first' => [true, 'third'], 'third-withdrawal-first' => [false, 'third']];
    }

    public static function orderedDeletions(): array
    {
        $cases = [];
        foreach (['category', 'championship', 'season'] as $kind) {
            $cases[$kind.'-cup-first'] = [true, $kind];
            $cases[$kind.'-deletion-first'] = [false, $kind];
        }

        return $cases;
    }

    public static function scoreOrders(): array
    {
        return ['reset-cup-first' => [true, 'scheduled'], 'reset-writer-first' => [false, 'scheduled'],
            'correction-cup-first' => [true, 'validated'], 'correction-writer-first' => [false, 'validated']];
    }

    public static function orders(): array
    {
        return ['cup-first' => [true], 'other-first' => [false]];
    }

    /** @return array{0: Category, 1: User, 2: GameMatch, 3: GameMatch} */
    private function pendingFixture(string $pending): array
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $pending === 'final' ? $third : $final, $admin);

        return [$category, $admin, $final->fresh(), $third->fresh()];
    }

    private function emit(Category $category, User $admin): array
    {
        return ['operation' => 'cup-officialize-v2', 'category' => $category->id, 'user' => $admin->id];
    }

    private function reopen(Category $category, User $admin, int $expected): array
    {
        return ['operation' => 'cup-reopen-v2', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $expected];
    }

    private function withdraw(Category $category, User $admin, int $entryId): array
    {
        return ['operation' => 'cup-withdraw', 'category' => $category->id, 'entry' => $entryId, 'user' => $admin->id,
            'digest' => app(CupWithdrawalService::class)->preview($category->id, $entryId)['digest']];
    }

    private function compete(bool $cupFirst, Category $category, array $cup, array $other, string $table = 'categories', ?int $id = null): array
    {
        [$first, $second, , $after] = $this->race($cupFirst ? $cup : $other, $cupFirst ? $other : $cup, $table, $table, $id ?? $category->id);
        foreach ([$first, $second] as $worker) {
            $this->assertSingleTransaction($worker);
            $this->assertSame($worker['status'] === 'ok' ? [1, 1, 0] : [1, 0, 1],
                [$worker['begins'], $worker['commits'], $worker['rollbacks']], json_encode($worker['chain'] ?? []));
            $this->assertFalse($worker['physical_active_on_exit']);
            $this->assertSame(0, $worker['level_on_exit']);
        }

        return $cupFirst ? [$first, $second, $after] : [$second, $first, $after];
    }

    private function assertVerified(int $resultId): array
    {
        return app(VerifyCupOfficialResult::class)->verify($resultId);
    }

    private function assertOutcome(array $result, ?string $exception, ?string $reason = null): void
    {
        $this->assertSame($exception === null ? 'ok' : 'exception', $result['status'], json_encode($result['chain'] ?? []));
        $this->assertSame($exception, $result['class'] ?? null, json_encode($result['chain'] ?? []));
        $this->assertSame($reason, $result['reason'] ?? null);
    }
}
