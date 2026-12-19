<?php

namespace Tests\Feature;

use App\Exceptions\CupParticipationException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\User;
use App\Services\CategoryArchiveService;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\GenerateCupService;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Support\AncestorRaceTestCase;

class CupWithdrawalConcurrencyTest extends AncestorRaceTestCase
{
    use CreatesAccreditedCupFixture;

    #[DataProvider('orders')]
    public function test_actual_player_report_and_withdrawal_have_one_winner(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $other = ['operation' => 'cup-report', 'match' => $first->id, 'user' => $first->awayEntry->player->user_id];
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        [$w, $r, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($r, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawal_resolutions']);
        $this->assertCount($withdrawalFirst ? 0 : 1, $state['match_result_reports']);
    }

    #[DataProvider('orders')]
    public function test_rescheduling_proposal_and_withdrawal_refresh_availability(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $other = ['operation' => 'cup-reschedule', 'match' => $first->id, 'user' => $first->awayEntry->player->user_id,
            'date' => $first->scheduled_date->format('Y-m-d')];
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        [$w, $r, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($r, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawal_resolutions']);
        $this->assertCount($withdrawalFirst ? 0 : 1, $state['match_reschedule_requests']);
    }

    #[DataProvider('orders')]
    public function test_pending_validation_cannot_be_bypassed_by_a_withdrawal(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $submitted = $this->cupResult($category, $first, $admin, 'submitted');
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        $other = ['operation' => 'cup-validate', 'match' => $first->id, 'user' => $admin->id,
            'write_precondition' => app(MatchWritePrecondition::class)->token($submitted->fresh(), false)];
        [$w, $r, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, CupParticipationException::class, $withdrawalFirst ? 'blocked' : 'stale_preview');
        $this->assertOutcome($r, null);
        $this->assertSame('validated', $first->fresh()->status->value);
        $this->assertSame([], $state['cup_withdrawals']);
    }

    #[DataProvider('scoreOrders')]
    public function test_reset_and_correction_revalidate_the_genuine_anchor(bool $withdrawalFirst, string $status): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $played = $this->cupResult($category, $first, $admin);
        // A genuine change even when correcting a result to the same winner.
        if ($status === 'validated') {
            $played = app(MatchResultService::class)->updateFromAdmin($played, $category->id,
                CarbonImmutable::parse($played->getRawOriginal('scheduled_date')), $played->venue_id,
                'validated', 10, 8, $admin, app(MatchWritePrecondition::class)->token($played->fresh(), false));
        }
        $withdraw = $this->withdraw($category, $admin, $first->away_entry_id);
        $other = ['operation' => 'cup-score', 'category' => $category->id, 'match' => $first->id, 'status' => $status, 'user' => $admin->id,
            'write_precondition' => app(MatchWritePrecondition::class)->token($played->fresh(), false)];
        [$w, $r, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($r, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertSame($withdrawalFirst ? 'validated' : $status, $first->fresh()->status->value);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawals']);
    }

    #[DataProvider('orders')]
    public function test_generation_and_withdrawal_recompute_the_later_fixture(bool $withdrawalFirst): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        $other = ['operation' => 'cup-accredited-finals', 'category' => $category->id];
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        [$w, $g, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($g, null);
        [$final] = $this->cupFixtures($category, 'final');
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawal_resolutions']);
        $this->assertSame($withdrawalFirst, $final->scheduled_date === null);
    }

    #[DataProvider('orders')]
    public function test_d10_cannot_replace_the_final_pair_after_a_resolution(bool $withdrawalFirst): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$third] = $this->cupFixtures($category, 'third_place');
        $withdraw = $this->withdraw($category, $admin, $third->home_entry_id);
        $other = ['operation' => 'cup-accredited-finals', 'category' => $category->id];
        [$w, $d, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($d, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertSame($withdrawalFirst, $third->fresh() !== null);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawal_resolutions']);
    }

    #[DataProvider('orders')]
    public function test_an_accredited_draw_replacement_and_withdrawal_are_mutually_exclusive(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $other = ['operation' => 'cup-official-draw', 'category' => $category->id, 'user' => $admin->id];
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        [$w, $d, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($d, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertSame($withdrawalFirst, $first->fresh() !== null);
        $this->assertCount($withdrawalFirst ? 1 : 2, $state['cup_draw_sources']);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawals']);
    }

    #[DataProvider('orders')]
    public function test_d09_cannot_remove_a_draw_after_withdrawal(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $other = ['operation' => 'cup-delete', 'category' => $category->id];
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        [$w, $d, $state] = $this->compete($withdrawalFirst, $category, $withdraw, $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($d, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertSame($withdrawalFirst, $first->fresh() !== null);
        $this->assertCount(1, $state['cup_draw_sources']);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawals']);
    }

    #[DataProvider('orderedDeletions')]
    public function test_protected_direct_and_ancestral_deletion_never_removes_cup_or_league(bool $withdrawalFirst, string $kind): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $other = ['operation' => 'delete', 'kind' => $kind, 'http' => 'service', 'root' => match ($kind) {
            'category' => $category->id,
            'championship' => $category->championship_id,
            'season' => $category->championship->season_id,
        }];
        [$w, $d, $state] = $this->compete($withdrawalFirst, $category, $this->withdraw($category, $admin, $first->home_entry_id), $other);
        $this->assertOutcome($w, null);
        $this->assertOutcome($d, OfficialResultMutationBlockedException::class);
        $this->assertCount(1, $state['cup_withdrawals']);
        $this->assertCount(1, $state['cup_draw_sources']);
        $this->assertCount(1, $state['category_official_results']);
    }

    #[DataProvider('orders')]
    public function test_archive_and_withdrawal_invalidate_the_other_previews(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $other = ['operation' => 'archive', 'category' => $category->id, 'user' => $admin->id,
            'digest' => app(CategoryArchiveService::class)->preview($category, 'archived', $admin)['digest']];
        [$w, $a, $state] = $this->compete($withdrawalFirst, $category, $this->withdraw($category, $admin, $first->home_entry_id), $other);
        $this->assertOutcome($w, $withdrawalFirst ? null : CupParticipationException::class, $withdrawalFirst ? null : 'stale_preview');
        $this->assertOutcome($a, $withdrawalFirst ? InvalidArgumentException::class : null);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawals']);
        $this->assertCount($withdrawalFirst ? 0 : 1, $state['category_archive_events']);
    }

    #[DataProvider('confirmationOrders')]
    public function test_two_distinct_withdrawals_require_current_previews_and_exact_retries_once(bool $different, bool $homeFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $firstId = $homeFirst ? $first->home_entry_id : $first->away_entry_id;
        $secondId = $homeFirst ? $first->away_entry_id : $first->home_entry_id;
        $a = $this->withdraw($category, $admin, $firstId);
        $b = $different ? $this->withdraw($category, $admin, $secondId) : $a;
        [$w, $later, $state] = $this->compete(true, $category, $a, $b);
        $this->assertOutcome($w, null);
        $this->assertOutcome($later, $different ? CupParticipationException::class : null, $different ? 'stale_preview' : null);
        $this->assertCount(1, $state['cup_withdrawals']);
        $this->assertCount(1, $state['cup_withdrawal_resolutions']);
        if ($different) {
            $this->confirmCupWithdrawal($category, $admin, $secondId);
            $this->assertDatabaseHas('cup_withdrawal_resolutions', ['game_match_id' => $first->id, 'kind' => 'double_withdrawal']);
        } else {
            $this->assertSame($w['cup_withdrawal'], $later['cup_withdrawal']);
        }
    }

    #[DataProvider('orders')]
    public function test_league_reopening_remains_protected_in_both_orders(bool $withdrawalFirst): void
    {
        [$category, $admin, $first, , $official] = $this->accreditedCup();
        $other = ['operation' => 'reopen-league', 'category' => $category->id, 'user' => $admin->id, 'expected_result' => $official->id];
        [$w, $r, $state] = $this->compete($withdrawalFirst, $category, $this->withdraw($category, $admin, $first->home_entry_id), $other);
        $this->assertOutcome($w, null);
        $this->assertOutcome($r, CupParticipationException::class, 'league_reopen_cup_draw');
        $this->assertSame(['official'], array_column($state['category_official_results'], 'status'));
    }

    #[DataProvider('orders')]
    public function test_actor_deactivation_and_confirmation_serialize_on_locked_identity(bool $withdrawalFirst): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $withdraw = $this->withdraw($category, $admin, $first->home_entry_id);
        $other = ['operation' => 'deactivate-actor', 'user' => $admin->id];
        [$a, $b, , $state] = $this->race($withdrawalFirst ? $withdraw : $other,
            $withdrawalFirst ? $other : $withdraw, 'users', 'users', $admin->id);
        [$w, $d] = $withdrawalFirst ? [$a, $b] : [$b, $a];
        $this->assertOutcome($w, $withdrawalFirst ? null : InvalidOfficialResultActorException::class);
        $this->assertOutcome($d, null);
        $this->assertCount($withdrawalFirst ? 1 : 0, $state['cup_withdrawals']);
        $this->assertFalse($admin->fresh()->active);
    }

    public static function confirmationOrders(): array
    {
        return ['home-first' => [true, true], 'away-first' => [true, false], 'identical' => [false, true]];
    }

    public static function orderedDeletions(): array
    {
        $cases = [];
        foreach (['category', 'championship', 'season'] as $kind) {
            $cases[$kind.'-withdrawal-first'] = [true, $kind];
            $cases[$kind.'-other-first'] = [false, $kind];
        }

        return $cases;
    }

    public static function scoreOrders(): array
    {
        return [[true, 'scheduled'], [false, 'scheduled'], [true, 'validated'], [false, 'validated']];
    }

    public static function orders(): array
    {
        return [[true], [false]];
    }

    private function withdraw(Category $category, User $admin, int $entryId): array
    {
        return ['operation' => 'cup-withdraw', 'category' => $category->id, 'entry' => $entryId, 'user' => $admin->id,
            'digest' => app(CupWithdrawalService::class)->preview($category->id, $entryId)['digest']];
    }

    private function compete(bool $withdrawalFirst, Category $category, array $withdraw, array $other): array
    {
        [$first, $second, , $after] = $this->race($withdrawalFirst ? $withdraw : $other,
            $withdrawalFirst ? $other : $withdraw, 'categories', 'categories', $category->id);
        foreach ([$first, $second] as $worker) {
            $events = array_column($worker['events'], 'event');
            $this->assertCount(1, array_intersect(['begin'], $events));
            $this->assertCount(1, array_intersect(['commit_ack', 'rollback_ack'], $events));
        }

        return $withdrawalFirst ? [$first, $second, $after] : [$second, $first, $after];
    }

    private function assertOutcome(array $result, ?string $exception, ?string $reason = null): void
    {
        $this->assertSame($exception === null ? 'ok' : 'exception', $result['status']);
        $this->assertSame($exception, $result['class'] ?? null, json_encode($result['chain'] ?? []));
        $this->assertSame($reason, $result['reason'] ?? null);
    }
}
