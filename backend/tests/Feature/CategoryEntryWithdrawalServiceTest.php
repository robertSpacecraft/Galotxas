<?php

namespace Tests\Feature;

use App\Enums\OfficialResultCompetitionPart;
use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\GameMatch;
use App\Models\MatchRescheduleRequest;
use App\Models\MatchResultReport;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreatesCategoryParticipantFixtures;
use Tests\TestCase;

class CategoryEntryWithdrawalServiceTest extends TestCase
{
    use CreatesCategoryParticipantFixtures;
    use RefreshDatabase;

    #[DataProvider('participants')]
    public function test_withdraws_the_whole_entry_and_preserves_its_identity(string $type, string $affected): void
    {
        $f = $this->fixture($type);
        $playerId = $affected === 'unknown' ? null : $f[$affected]->id;
        $this->match($f);
        $before = $this->snapshot(['players', 'category_registrations', 'teams', 'team_members', 'category_entries']);
        $preview = $this->preview($f, $playerId);
        $this->assertTrue($preview['eligible']);
        $withdrawal = $this->confirm($f, $preview, $playerId);
        $this->assertSame('withdrawn', $f['entry']->fresh()->status);
        $this->assertSame($playerId, $withdrawal->affected_player_id);
        $this->assertSame($f['admin']->id, $withdrawal->actor_user_id);
        $this->assertSame($preview['digest'], $withdrawal->confirmed_digest);
        $this->assertCount(1, $withdrawal->matches);
        $this->assertSame('not_played', $withdrawal->matches->sole()->action);
        // Exactly the entry status/timestamp may change; every other participant row survives.
        unset($before['category_entries']);
        $this->assertSame($before, $this->snapshot(array_keys($before)));
        $this->assertSame(2, CategoryEntry::query()->count());
    }

    public static function participants(): array
    {
        return [['singles', 'player'], ['singles', 'unknown'], ['doubles', 'player'], ['doubles', 'partner'], ['doubles', 'unknown']];
    }

    public function test_withdrawal_before_fixture_generation_still_requires_confirmation(): void
    {
        $f = $this->fixture();
        $p = $this->preview($f);
        $this->assertSame([], $p['proposed_not_played']);
        $this->reject(fn () => $this->confirm($f, $p, overrides: ['confirmAllNotPlayed' => false]));
        $w = $this->confirm($f, $p);
        $this->assertCount(0, $w->matches);
        $this->assertSame('withdrawn', $f['entry']->fresh()->status);
    }

    public function test_one_confirmation_resolves_all_future_scheduled_and_postponed_fixtures(): void
    {
        $f = $this->fixture();
        $one = $this->match($f);
        $two = $this->match($f, ['status' => 'postponed']);
        $three = $this->match($f, ['home_entry_id' => $f['opponent']->id, 'away_entry_id' => $f['entry']->id]);
        $p = $this->preview($f);
        $this->assertSame([$one->id, $two->id, $three->id], array_column($p['proposed_not_played'], 'id'));
        $this->assertSame([], array_column($p['cancelled'], 'id'));
        $this->confirm($f, $p);
        foreach ([$one, $two, $three] as $match) {
            $this->assertSame('cancelled', $match->fresh()->status->value);
            foreach (['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'] as $field) {
                $this->assertNull($match->fresh()->$field);
            }
        }
        $this->assertSame(3, CategoryEntryWithdrawalMatch::query()->count());
        $this->assertSame('postponed', CategoryEntryWithdrawalMatch::where('game_match_id', $two->id)->sole()->previous_status->value);
    }

    #[DataProvider('proposalDates')]
    public function test_all_eligible_dates_are_proposed_and_require_the_appropriate_collective_attestations(string $status, ?string $stored, string $timing): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-01-15T11:00:00Z'));
        try {
            $f = $this->fixture();
            $match = $this->match($f, ['status' => $status, 'scheduled_date' => $stored, 'venue_id' => null]);
            $p = $this->preview($f);
            $special = $timing !== 'future';
            $this->assertTrue($p['eligible']);
            $this->assertSame([], $p['blocked']);
            $this->assertSame([$match->id], array_column($p['proposed_not_played'], 'id'));
            $this->assertSame($timing, $p['proposed_not_played'][0]['schedule_timing']);
            $this->assertSame($special, $p['requires_special_verification']);
            $this->assertSame($special, $p['proposed_not_played'][0]['requires_special_verification']);
            $this->assertSame($special ? [$match->id] : [], $p['special_verification_match_ids']);
            $this->assertSame($special, $p['proposed_not_played'][0]['verification_notice'] !== null);
            $before = $this->snapshot();
            $this->reject(fn () => $this->confirm($f, $p, overrides: ['confirmAllNotPlayed' => false, 'attestPastOrUndatedNotPlayed' => true]));
            if ($special) {
                $this->reject(fn () => $this->confirm($f, $p));
            }
            $this->assertSame($before, $this->snapshot());
            $w = $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => $special]);
            $this->assertSame('cancelled', $match->fresh()->status->value);
            $this->assertSame($stored, DB::table('game_matches')->where('id', $match->id)->value('scheduled_date'));
            $this->assertSame('not_played', $w->matches->sole()->action);
            $this->assertSame($status, $w->matches->sole()->previous_status->value);

            // A later retry uses the original decision instant, so a formerly
            // future fixture does not acquire a new attestation requirement.
            $this->travelTo(CarbonImmutable::parse('2026-01-20T11:00:00Z'));
            if ($special) {
                $this->reject(fn () => $this->confirm($f, $p));
            }
            $this->assertSame($w->id, $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => $special])->id);
            $this->assertSame(1, CategoryEntryWithdrawal::query()->count());
            $this->assertSame(1, CategoryEntryWithdrawalMatch::query()->count());
        } finally {
            $this->travelBack();
        }
    }

    public static function proposalDates(): array
    {
        $cases = [];
        foreach (['scheduled', 'postponed'] as $status) {
            foreach (['future' => '2026-01-15 13:00:00', 'past' => '2026-01-15 11:00:00', 'undated' => null] as $timing => $stored) {
                $cases[$status.' '.$timing] = [$status, $stored, $timing];
            }
        }

        return $cases;
    }

    #[DataProvider('localScheduleBoundaries')]
    public function test_preview_uses_madrid_civil_time_in_winter_summer_and_at_boundaries(string $stored, string $clock, string $expectedIso, string $expectedTiming): void
    {
        $this->travelTo(CarbonImmutable::parse($clock));
        try {
            $f = $this->fixture();
            $match = $this->match($f, ['scheduled_date' => $stored]);
            $p = $this->preview($f);
            $this->assertSame('UTC', config('app.timezone'));
            $this->assertSame('Europe/Madrid', $p['schedule_timezone']);
            $this->assertTrue($p['eligible']);
            $this->assertSame($stored, $p['proposed_not_played'][0]['scheduled_date']);
            $this->assertSame($expectedIso, $p['proposed_not_played'][0]['scheduled_at']);
            $this->assertSame($expectedTiming, $p['proposed_not_played'][0]['schedule_timing']);
            $this->assertSame($expectedTiming !== 'future', $p['requires_special_verification']);
            $this->assertSame($stored, DB::table('game_matches')->where('id', $match->id)->value('scheduled_date'));
        } finally {
            $this->travelBack();
        }
    }

    public static function localScheduleBoundaries(): array
    {
        return [
            'winter already past despite larger UTC wall clock' => ['2026-01-15 12:00:00', '2026-01-15T11:30:00Z', '2026-01-15T12:00:00+01:00', 'past'],
            'summer already past despite larger UTC wall clock' => ['2026-07-15 12:00:00', '2026-07-15T10:30:00Z', '2026-07-15T12:00:00+02:00', 'past'],
            'winter one microsecond before' => ['2026-01-15 12:00:00', '2026-01-15T10:59:59.999999Z', '2026-01-15T12:00:00+01:00', 'future'],
            'winter exact start' => ['2026-01-15 12:00:00', '2026-01-15T11:00:00Z', '2026-01-15T12:00:00+01:00', 'past'],
            'summer one microsecond before' => ['2026-07-15 12:00:00', '2026-07-15T09:59:59.999999Z', '2026-07-15T12:00:00+02:00', 'future'],
            'summer exact start' => ['2026-07-15 12:00:00', '2026-07-15T10:00:00Z', '2026-07-15T12:00:00+02:00', 'past'],
            'summer one microsecond after' => ['2026-07-15 12:00:00', '2026-07-15T10:00:00.000001Z', '2026-07-15T12:00:00+02:00', 'past'],
            'winter midnight crosses UTC date' => ['2026-01-16 00:00:00', '2026-01-15T23:30:00Z', '2026-01-16T00:00:00+01:00', 'past'],
            'summer midnight crosses UTC date' => ['2026-07-16 00:00:00', '2026-07-15T22:30:00Z', '2026-07-16T00:00:00+02:00', 'past'],
            'spring DST just before jump' => ['2026-03-29 03:00:00', '2026-03-29T00:59:59Z', '2026-03-29T03:00:00+02:00', 'future'],
            'spring DST at jump' => ['2026-03-29 03:00:00', '2026-03-29T01:00:00Z', '2026-03-29T03:00:00+02:00', 'past'],
            'autumn DST before unambiguous start' => ['2026-10-25 03:00:00', '2026-10-25T01:59:59Z', '2026-10-25T03:00:00+01:00', 'future'],
            'autumn DST at unambiguous start' => ['2026-10-25 03:00:00', '2026-10-25T02:00:00Z', '2026-10-25T03:00:00+01:00', 'past'],
        ];
    }

    public function test_mixed_proposal_requires_one_collective_confirmation_and_one_additional_attestation(): void
    {
        $f = $this->fixture();
        $future = $this->match($f);
        $past = $this->match($f, ['scheduled_date' => '2000-01-01 12:00:00']);
        $undated = $this->match($f, ['status' => 'postponed', 'scheduled_date' => null, 'venue_id' => null]);
        $played = $this->validated($f, ['scheduled_date' => '2000-01-02 12:00:00']);
        $playedBefore = $played->fresh()->getRawOriginal();
        $this->report($f, $played);
        $legacy = $this->validated($f, ['away_score' => 0]);
        $p = $this->preview($f, legacy: [$legacy->id]);
        $this->assertSame([$future->id, $past->id, $undated->id], array_column($p['proposed_not_played'], 'id'));
        $this->assertSame([$past->id, $undated->id], $p['special_verification_match_ids']);
        $this->assertSame([$played->id], array_column($p['preserved'], 'id'));
        $this->assertSame([$legacy->id], array_column($p['proposed_legacy_annulled'], 'id'));
        $before = $this->snapshot();
        $this->reject(fn () => $this->confirm($f, $p, legacy: [$legacy->id]));
        $this->reject(fn () => $this->confirm($f, $p, legacy: [$legacy->id], overrides: ['confirmedNotPlayedIds' => [$future->id], 'attestPastOrUndatedNotPlayed' => true]));
        $this->reject(fn () => $this->confirm($f, $p, legacy: [$legacy->id], overrides: ['confirmAllNotPlayed' => false, 'attestPastOrUndatedNotPlayed' => true]));
        $this->reject(fn () => $this->confirm($f, $p, legacy: [], overrides: ['attestPastOrUndatedNotPlayed' => true]));
        $this->assertSame($before, $this->snapshot());
        $w = $this->confirm($f, $p, legacy: [$legacy->id], overrides: ['attestPastOrUndatedNotPlayed' => true]);
        $this->assertSame(4, $w->matches()->count());
        $this->assertSame(3, $w->matches()->where('action', 'not_played')->count());
        $this->assertSame(1, $w->matches()->where('action', 'legacy_annulled')->count());
        $this->assertSame($playedBefore, $played->fresh()->getRawOriginal());
        $this->assertSame($before['match_result_reports'], $this->snapshot()['match_result_reports']);
    }

    public function test_crossing_the_local_schedule_boundary_invalidates_the_digest_and_requires_new_attestation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-07-15T09:59:59Z'));
        try {
            $f = $this->fixture();
            $this->match($f, ['scheduled_date' => '2026-07-15 12:00:00']);
            $p = $this->preview($f);
            $this->assertFalse($p['requires_special_verification']);
            $this->travelTo(CarbonImmutable::parse('2026-07-15T10:00:00Z'));
            $before = $this->snapshot();
            $this->reject(fn () => $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => true]));
            $updated = $this->preview($f);
            $this->assertTrue($updated['requires_special_verification']);
            $this->assertNotSame($p['digest'], $updated['digest']);
            $this->reject(fn () => $this->confirm($f, $updated));
            $this->assertSame($before, $this->snapshot());
            $this->confirm($f, $updated, overrides: ['attestPastOrUndatedNotPlayed' => true]);
        } finally {
            $this->travelBack();
        }
    }

    public function test_preview_performs_no_writes_even_with_special_verification_legacy_and_blocked_incidents(): void
    {
        $f = $this->fixture();
        $this->match($f);
        $this->match($f, ['scheduled_date' => '2000-01-01 12:00:00']);
        $this->match($f, ['status' => 'postponed', 'scheduled_date' => null, 'venue_id' => null]);
        $legacy = $this->validated($f);
        $this->report($f, $legacy);
        $blocked = $this->match($f);
        $this->request($f, $blocked);
        $service = app(CategoryEntryWithdrawalService::class);
        $service->establishLegacyBoundary($f['category']->id, $f['admin']);
        $before = $this->snapshot(['categories', 'championships', 'players', 'users', 'rounds', 'category_entries', 'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'game_matches', 'match_result_reports', 'match_reschedule_requests', 'category_registrations', 'teams', 'team_members', 'league_category_geneses', 'category_entry_withdrawal_observations']);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $p = $service->preview($f['category']->id, $f['entry']->id, legacyAnnulledIds: [$legacy->id]);
        $this->assertSame($p, $service->preview($f['category']->id, $f['entry']->id, legacyAnnulledIds: [$legacy->id]));
        $this->assertTrue($p['requires_special_verification']);
        $this->assertFalse($p['eligible']);
        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|replace|create|alter|drop|truncate)\b|\bfor update\b|^select \*/i', $query);
        }
        $this->assertSame($before, $this->snapshot(array_keys($before)));
    }

    public function test_genuine_validated_results_including_ten_zero_and_reports_are_preserved(): void
    {
        $f = $this->fixture();
        $one = $this->validated($f);
        $two = $this->validated($f, ['away_score' => 0]);
        $this->report($f, $one);
        $this->report($f, $two);
        $before = $this->snapshot(['game_matches', 'match_result_reports']);
        $p = $this->preview($f);
        $this->assertSame([$one->id, $two->id], array_column($p['preserved'], 'id'));
        $this->confirm($f, $p);
        $this->assertSame($before, $this->snapshot(array_keys($before)));
        $this->assertSame(0, CategoryEntryWithdrawalMatch::query()->count());
    }

    public function test_only_explicit_legacy_selection_is_annulled_with_all_original_typed_values(): void
    {
        $f = $this->fixture();
        $legacy = $this->validated($f, ['away_score' => 0]);
        $real = $this->validated($f, ['away_score' => 0])->fresh();
        $this->report($f, $legacy);
        $reports = $this->snapshot(['match_result_reports']);
        $p = $this->preview($f, legacy: [$legacy->id]);
        $this->assertSame([$real->id], array_column($p['preserved'], 'id'));
        $w = $this->confirm($f, $p, legacy: [$legacy->id]);
        $e = $w->matches->sole();
        $this->assertSame('legacy_annulled', $e->action);
        $this->assertSame('validated', $e->previous_status->value);
        foreach (['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'] as $field) {
            $this->assertSame($legacy->$field, $e->{'previous_'.$field});
            $this->assertNull($legacy->fresh()->$field);
        }
        $this->assertSame('cancelled', $legacy->fresh()->status->value);
        $this->assertSame($real->getRawOriginal(), $real->fresh()->getRawOriginal());
        $this->assertSame($reports, $this->snapshot(['match_result_reports']));
    }

    public function test_validated_adjudication_preserves_immutable_historical_conflicting_reports(): void
    {
        $f = $this->fixture();
        $match = $this->validated($f);
        $this->report($f, $match, ['status' => 'conflict', 'home_score' => 8, 'away_score' => 10]);
        $this->report($f, $match, ['side' => 'away', 'status' => 'conflict', 'user_id' => $f['opponent']->player->user_id, 'player_id' => $f['opponent']->player_id]);
        $before = $this->snapshot(['game_matches', 'match_result_reports']);
        $p = $this->preview($f);
        $this->assertSame([$match->id], array_column($p['preserved'], 'id'));
        $this->confirm($f, $p);
        $this->assertSame($before, $this->snapshot(array_keys($before)));
    }

    public function test_later_opponent_withdrawal_preserves_preexisting_cancellation_evidence_and_reports(): void
    {
        $f = $this->fixture();
        $legacy = $this->validated($f);
        $this->report($f, $legacy);
        $p = $this->preview($f, legacy: [$legacy->id]);
        $first = $this->confirm($f, $p, legacy: [$legacy->id]);
        $before = $this->snapshot(['game_matches', 'match_result_reports', 'category_entry_withdrawal_matches']);
        $f['entry'] = $f['opponent'];
        $p = $this->preview($f);
        $this->assertSame([$legacy->id], array_column($p['cancelled'], 'id'));
        $second = $this->confirm($f, $p);
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(0, $second->matches()->count());
        $this->assertSame($before, $this->snapshot(array_keys($before)));
    }

    public function test_legacy_annulment_does_not_invent_missing_result_actors(): void
    {
        $f = $this->fixture();
        $legacy = $this->validated($f, ['submitted_by' => null, 'validated_by' => null]);
        $p = $this->preview($f, legacy: [$legacy->id]);
        $w = $this->confirm($f, $p, legacy: [$legacy->id]);
        $this->assertNull($w->matches->sole()->previous_submitted_by);
        $this->assertNull($w->matches->sole()->previous_validated_by);
    }

    public function test_inconsistent_winner_and_foreign_fixture_coordinates_block(): void
    {
        $f = $this->fixture();
        $match = $this->validated($f, ['winner_entry_id' => $f['opponent']->id]);
        $this->assertSame('inconsistent_validated_result', $this->preview($f)['blocked'][0]['reason']);
        $match->update(['winner_entry_id' => $f['entry']->id]);
        $foreignRound = Round::factory()->create(['type' => 'league', 'phase' => 'league', 'stage' => 'matchday']);
        $match->update(['round_id' => $foreignRound->id]);
        $p = $this->preview($f);
        $this->assertSame('inconsistent_fixture', $p['blocked'][0]['reason']);
        $this->reject(fn () => $this->confirm($f, $p));
    }

    public function test_report_author_must_belong_to_the_recorded_side(): void
    {
        $f = $this->fixture();
        $match = $this->validated($f);
        $this->report($f, $match, ['side' => 'away']);
        $p = $this->preview($f);
        $this->assertSame('unresolved_reports', $p['blocked'][0]['reason']);
        $this->reject(fn () => $this->confirm($f, $p));
    }

    #[DataProvider('blockedFixtures')]
    public function test_unresolved_and_ambiguous_fixtures_block_the_whole_operation(array $attributes, string $reason): void
    {
        $f = $this->fixture();
        $this->match($f);
        if (($attributes['submitted_by'] ?? null) === 'actor') {
            $attributes['submitted_by'] = $f['admin']->id;
        }
        $blocked = $this->match($f, $attributes);
        $before = $this->snapshot();
        $p = $this->preview($f);
        $this->assertFalse($p['eligible']);
        $this->assertCount(1, $p['blocked']);
        $this->assertSame($blocked->id, $p['blocked'][0]['id']);
        $this->assertSame($reason, $p['blocked'][0]['reason']);
        $this->reject(fn () => $this->confirm($f, $p));
        $this->reject(fn () => $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => true]));
        $this->assertSame($before, $this->snapshot());
    }

    public static function blockedFixtures(): array
    {
        return [
            'submitted without result' => [['status' => 'submitted'], 'unresolved_result'],
            'under review without result' => [['status' => 'under_review'], 'unresolved_result'],
            'partial score' => [['home_score' => 10], 'ambiguous_result'],
            'cancelled with score' => [['status' => 'cancelled', 'home_score' => 0], 'ambiguous_result'],
            'past submitted' => [['status' => 'submitted', 'scheduled_date' => '2000-01-01 12:00:00'], 'unresolved_result'],
            'undated under review' => [['status' => 'under_review', 'scheduled_date' => null, 'venue_id' => null], 'unresolved_result'],
            'postponed with authorship' => [['status' => 'postponed', 'submitted_by' => 'actor'], 'ambiguous_result'],
            'validated missing scores' => [['status' => 'validated'], 'inconsistent_validated_result'],
            // G0.5b-FIX H02: the guard would freeze it unresolved after the withdrawal.
            'ordinary cancellation' => [['status' => 'cancelled'], 'ordinary_cancellation'],
            'past ordinary cancellation' => [['status' => 'cancelled', 'scheduled_date' => '2000-01-01 12:00:00'], 'ordinary_cancellation'],
        ];
    }

    #[DataProvider('reportStates')]
    public function test_reports_on_unresolved_fixtures_block_and_remain_immutable(string $status): void
    {
        $f = $this->fixture();
        $match = $this->match($f, ['status' => 'postponed', 'scheduled_date' => null, 'venue_id' => null]);
        $this->report($f, $match, ['status' => $status]);
        $before = $this->snapshot();
        $p = $this->preview($f);
        $this->assertSame('unresolved_reports', $p['blocked'][0]['reason']);
        $this->reject(fn () => $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => true]));
        $this->assertSame($before, $this->snapshot());
    }

    public static function reportStates(): array
    {
        return [['submitted'], ['conflict'], ['validated']];
    }

    public function test_pending_rescheduling_blocks_and_preserves_all_evidence(): void
    {
        $f = $this->fixture();
        $match = $this->match($f, ['scheduled_date' => '2000-01-01 12:00:00']);
        $this->request($f, $match);
        $before = $this->snapshot();
        $p = $this->preview($f);
        $this->assertSame('pending_reschedule', $p['blocked'][0]['reason']);
        $this->reject(fn () => $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => true]));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_completed_rescheduling_is_preserved_and_inconsistent_history_blocks(): void
    {
        $f = $this->fixture();
        $match = $this->match($f);
        $request = $this->request($f, $match, ['status' => 'validated']);
        $p = $this->preview($f);
        $this->assertSame('inconsistent_reschedule', $p['blocked'][0]['reason']);
        $this->request($f, $match, ['status' => 'validated', 'side' => 'away', 'user_id' => $f['opponent']->player->user_id, 'player_id' => $f['opponent']->player_id]);
        $before = $this->snapshot(['match_reschedule_requests']);
        $p = $this->preview($f);
        $this->assertTrue($p['eligible']);
        $this->confirm($f, $p);
        $this->assertSame($before, $this->snapshot(['match_reschedule_requests']));
        $this->assertModelExists($request);
    }

    public function test_any_cup_round_blocks_even_without_matches(): void
    {
        $f = $this->fixture();
        $p = $this->preview($f);
        Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'quarterfinal']);
        $this->reject(fn () => $this->preview($f));
        $this->reject(fn () => $this->confirm($f, $p));
        $this->assertSame(0, CategoryEntryWithdrawal::query()->count());
    }

    #[DataProvider('officialParts')]
    public function test_official_results_guard_both_preview_and_confirmation(string $part): void
    {
        $f = $this->fixture();
        $p = $this->preview($f);
        $this->officialResult($f['category'], OfficialResultCompetitionPart::from($part));
        foreach ([fn () => $this->preview($f), fn () => $this->confirm($f, $p)] as $operation) {
            try {
                $operation();
                $this->fail('Los resultados oficiales deben bloquear.');
            } catch (OfficialResultMutationBlockedException) {
                $this->assertSame(0, CategoryEntryWithdrawal::query()->count());
            }
        }
    }

    public static function officialParts(): array
    {
        return [['league'], ['cup']];
    }

    #[DataProvider('invalidParticipants')]
    public function test_identity_membership_modality_and_status_are_revalidated(string $case): void
    {
        $f = $this->fixture(str_starts_with($case, 'team') ? 'doubles' : 'singles');
        $p = $this->preview($f);
        $affected = null;
        switch ($case) {
            case 'foreign category':
                $f['category'] = $this->categoryOfType('singles');
                break;
            case 'foreign player':
            case 'team outsider':
                $affected = Player::factory()->create()->id;
                break;
            case 'unapproved entry':
                $f['entry']->update(['status' => 'pending']);
                break;
            case 'withdrawn without evidence':
                $f['entry']->update(['status' => 'withdrawn']);
                break;
            case 'unapproved registration':
                DB::table('category_registrations')->where('player_id', $f['player']->id)->update(['status' => 'pending']);
                break;
            case 'wrong modality':
                $f['category']->championship->update(['type' => 'doubles']);
                break;
            case 'team wrong category':
                $f['entry']->team->update(['category_id' => $this->categoryOfType('doubles')->id]);
                break;
            case 'team incomplete':
                $f['entry']->team->players()->detach($f['partner']->id);
                break;
            case 'team duplicate role':
                DB::table('team_members')->where('player_id', $f['partner']->id)->update(['role_in_team' => 'front']);
                break;
            case 'record without withdrawn status':
                CategoryEntryWithdrawal::create(['category_entry_id' => $f['entry']->id, 'actor_user_id' => $f['admin']->id, 'reason' => 'Registro incoherente', 'confirmed_digest' => $p['digest'], 'withdrawn_at' => now()]);
                break;
        }
        $before = $this->snapshot();
        $this->reject(fn () => $this->preview($f, $affected));
        $this->reject(fn () => $this->confirm($f, $p, $affected));
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidParticipants(): array
    {
        return array_map(fn ($value) => [$value], ['foreign category', 'foreign player', 'unapproved entry', 'withdrawn without evidence', 'unapproved registration', 'wrong modality', 'team wrong category', 'team incomplete', 'team duplicate role', 'team outsider', 'record without withdrawn status']);
    }

    #[DataProvider('badConfirmations')]
    public function test_missing_or_mismatched_confirmation_changes_nothing(string $case): void
    {
        $f = $this->fixture();
        $match = $this->match($f);
        $p = $this->preview($f);
        $overrides = match ($case) {
            'missing' => ['confirmAllNotPlayed' => false],
            'omitted fixture' => ['confirmedNotPlayedIds' => []],
            'extra fixture' => ['confirmedNotPlayedIds' => [$match->id, 999999]],
            'duplicates' => ['confirmedNotPlayedIds' => [$match->id, $match->id]],
            'invalid digest' => ['expectedDigest' => 'invalid'],
            'stale digest' => ['expectedDigest' => str_repeat('a', 64)],
            'blank reason' => ['reason' => '  '],
            'non admin' => ['actor' => User::factory()->create()],
            'inactive admin' => ['actor' => User::factory()->admin()->create(['active' => false])],
        };
        $before = $this->snapshot();
        $this->reject(fn () => $this->confirm($f, $p, overrides: $overrides));
        $this->assertSame($before, $this->snapshot());
    }

    public static function badConfirmations(): array
    {
        return array_map(fn ($value) => [$value], ['missing', 'omitted fixture', 'extra fixture', 'duplicates', 'invalid digest', 'stale digest', 'blank reason', 'non admin', 'inactive admin']);
    }

    public function test_legacy_selection_must_match_preview_and_cannot_target_other_or_unresolved_matches(): void
    {
        $f = $this->fixture();
        $legacy = $this->validated($f);
        $scheduled = $this->match($f);
        $p = $this->preview($f);
        $this->reject(fn () => $this->confirm($f, $p, legacy: [$legacy->id]));
        $this->reject(fn () => $this->preview($f, legacy: [$scheduled->id]));
        $other = $this->fixture();
        $foreign = $this->validated($other);
        $this->reject(fn () => $this->preview($f, legacy: [$foreign->id]));
        $this->assertSame(0, CategoryEntryWithdrawal::query()->count());
    }

    #[DataProvider('digestMutations')]
    public function test_digest_covers_decision_relevant_changes(string $case): void
    {
        $f = $this->fixture('doubles');
        $match = $this->validated($f);
        $report = $this->report($f, $match);
        $scheduled = $this->match($f);
        $p = $this->preview($f);
        $this->assertSame($p, $this->preview($f));
        match ($case) {
            'score' => $match->update(['away_score' => 2]),
            'winner' => $match->update(['winner_entry_id' => $f['opponent']->id]),
            'submitter' => $match->update(['submitted_by' => User::factory()->create()->id]),
            'validator' => $match->update(['validated_by' => User::factory()->admin()->create()->id]),
            'report' => $report->update(['comment' => 'Nueva evidencia']),
            'request' => $this->request($f, $scheduled),
            'round' => $match->round->update(['order' => $match->round->order + 1]),
            'fixture' => $scheduled->update(['scheduled_date' => now()->addDays(7)]),
            'new fixture' => $this->match($f),
            'entry' => $f['opponent']->update(['status' => 'withdrawn']),
            'members' => DB::table('team_members')->where('team_id', $f['entry']->team_id)
                ->update(['role_in_team' => DB::raw("CASE WHEN role_in_team = 'front' THEN 'back' ELSE 'front' END")]),
        };
        $this->assertNotSame($p['digest'], $this->preview($f)['digest']);
        $this->reject(fn () => $this->confirm($f, $p));
        $this->assertSame(0, CategoryEntryWithdrawal::query()->count());
    }

    public static function digestMutations(): array
    {
        return array_map(fn ($value) => [$value], ['score', 'winner', 'submitter', 'validator', 'report', 'request', 'round', 'fixture', 'new fixture', 'entry', 'members']);
    }

    public function test_v3_ignores_editorial_names_and_incidental_timestamps(): void
    {
        $f = $this->fixture('doubles');
        $match = $this->match($f);
        $preview = $this->preview($f);
        $match->round->update(['name' => 'Jornada editada']);
        $f['entry']->team->update(['name' => 'Pareja editada']);
        DB::table('team_members')->where('player_id', $f['partner']->id)->update(['updated_at' => now()->addSecond()]);
        $this->assertSame($preview['digest'], $this->preview($f)['digest']);
    }

    public function test_exact_retries_are_idempotent_and_conflicting_retries_are_rejected(): void
    {
        $f = $this->fixture('doubles');
        $legacy = $this->validated($f);
        $this->match($f);
        $p = $this->preview($f, $f['player']->id, [$legacy->id]);
        $w = $this->confirm($f, $p, $f['player']->id, [$legacy->id]);
        $before = $this->snapshot();
        $retry = $this->confirm($f, $p, $f['player']->id, [$legacy->id]);
        $this->assertSame($w->id, $retry->id);
        foreach ([['reason' => 'Otro motivo'], ['actor' => User::factory()->admin()->create()], ['affectedPlayerId' => $f['partner']->id], ['legacyAnnulledIds' => []], ['confirmedNotPlayedIds' => []], ['expectedDigest' => str_repeat('b', 64)]] as $overrides) {
            $this->reject(fn () => $this->confirm($f, $p, $f['player']->id, [$legacy->id], $overrides));
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(1, CategoryEntryWithdrawal::query()->count());
        $this->assertSame(2, CategoryEntryWithdrawalMatch::query()->count());
    }

    public function test_failure_on_second_evidence_write_rolls_back_every_change(): void
    {
        $f = $this->fixture();
        $this->match($f, ['scheduled_date' => '2000-01-01 12:00:00']);
        $this->match($f, ['status' => 'postponed', 'scheduled_date' => null, 'venue_id' => null]);
        $p = $this->preview($f);
        $before = $this->snapshot();
        $writes = 0;
        Event::listen('eloquent.creating: '.CategoryEntryWithdrawalMatch::class, function () use (&$writes): void {
            if (++$writes === 2) {
                throw new RuntimeException('Fallo de evidencia inyectado');
            }
        });
        try {
            $this->confirm($f, $p, overrides: ['attestPastOrUndatedNotPlayed' => true]);
            $this->fail('Debe revertirse toda la retirada.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo de evidencia inyectado', $e->getMessage());
        }
        $this->assertSame(2, $writes);
        $this->assertSame($before, $this->snapshot());
    }

    private function fixture(string $type = 'singles'): array
    {
        $category = $this->categoryOfType($type);
        $team = $type === 'doubles' ? $this->doublesTeam($category) : null;
        $player = $team['front'] ?? $this->registeredPlayer($category);
        $partner = $team['back'] ?? null;
        $entry = $team !== null
            ? CategoryEntry::factory()->teamEntry()->create(['status' => 'approved', 'category_id' => $category->id, 'team_id' => $team['team']->id])
            : CategoryEntry::factory()->playerEntry()->create(['status' => 'approved', 'category_id' => $category->id, 'player_id' => $player->id]);
        $opponent = $type === 'doubles'
            ? CategoryEntry::factory()->teamEntry()->create(['status' => 'approved', 'category_id' => $category->id, 'team_id' => $this->doublesTeam($category)['team']->id])
            : CategoryEntry::factory()->playerEntry()->create(['status' => 'approved', 'category_id' => $category->id, 'player_id' => $this->registeredPlayer($category)->id]);
        $admin = User::factory()->admin()->create(['active' => true]);

        return compact('category', 'player', 'partner', 'entry', 'opponent', 'admin');
    }

    private function match(array $f, array $attributes = []): GameMatch
    {
        return GameMatch::factory()->create(array_merge([
            'round_id' => Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday'])->id,
            'home_entry_id' => $f['entry']->id, 'away_entry_id' => $f['opponent']->id,
            'scheduled_date' => now('Europe/Madrid')->addDays(3)->startOfHour(), 'status' => 'scheduled',
        ], $attributes));
    }

    private function validated(array $f, array $attributes = []): GameMatch
    {
        return $this->match($f, array_merge(['status' => 'validated', 'home_score' => 10, 'away_score' => 3, 'winner_entry_id' => $f['entry']->id, 'submitted_by' => $f['player']->user_id, 'validated_by' => $f['admin']->id], $attributes));
    }

    private function report(array $f, GameMatch $match, array $attributes = []): MatchResultReport
    {
        return MatchResultReport::create(array_merge(['game_match_id' => $match->id, 'user_id' => $f['player']->user_id, 'player_id' => $f['player']->id, 'side' => 'home', 'status' => 'validated', 'home_score' => $match->home_score ?? 10, 'away_score' => $match->away_score ?? 3], $attributes));
    }

    private function request(array $f, GameMatch $match, array $attributes = []): MatchRescheduleRequest
    {
        return MatchRescheduleRequest::create(array_merge(['game_match_id' => $match->id, 'user_id' => $f['player']->user_id, 'player_id' => $f['player']->id, 'side' => 'home', 'status' => 'submitted', 'requested_scheduled_date' => $match->scheduled_date, 'requested_venue_id' => $match->venue_id], $attributes));
    }

    private function preview(array $f, ?int $affected = null, array $legacy = []): array
    {
        $service = app(CategoryEntryWithdrawalService::class);
        $service->establishLegacyBoundary($f['category']->id, $f['admin']);

        return $service->preview($f['category']->id, $f['entry']->id, $affected, $legacy);
    }

    private function confirm(array $f, array $p, ?int $affected = null, array $legacy = [], array $overrides = []): CategoryEntryWithdrawal
    {
        return app(CategoryEntryWithdrawalService::class)->confirm(...array_merge([
            'categoryId' => $f['category']->id, 'entryId' => $f['entry']->id, 'actor' => $f['admin'], 'reason' => 'Abandono comunicado', 'expectedDigest' => $p['digest'], 'confirmAllNotPlayed' => true, 'confirmedNotPlayedIds' => array_column($p['proposed_not_played'], 'id'), 'affectedPlayerId' => $affected, 'legacyAnnulledIds' => $legacy,
        ], $overrides));
    }

    private function reject(callable $operation): void
    {
        try {
            $operation();
            $this->fail('La operación debía rechazarse con error controlado.');
        } catch (CategoryEntryIntegrityException $exception) {
            $this->assertSame('withdrawal', $exception->field);
        }
    }

    private function snapshot(array $tables = ['category_entries', 'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'game_matches', 'match_result_reports', 'match_reschedule_requests', 'category_registrations', 'teams', 'team_members']): array
    {
        $snapshot = [];
        foreach ($tables as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }
}
