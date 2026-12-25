<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\Team;
use App\Services\CategoryEntryService;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\CompetitionWriterActions;
use Tests\TestCase;

class CompetitionWithdrawalWritersTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    #[DataProvider('protectedWriters')]
    public function test_all_match_writers_preserve_withdrawal_and_historical_evidence(string $type, string $operation, string $history): void
    {
        $f = $this->writerFixture($type);
        $target = app(MatchResultService::class)->getTargetScore($f['match']);
        // Use real report services to create genuine historical result/authorship.
        if ($history !== 'not_played') {
            $reports = app(MatchResultReportService::class);
            $reports->submitReport($f['match'], $f['players'][0]->user, $target, 0);
            $reports->submitReport($f['match'], $f['players'][1]->user, $target, 0);
        }
        $original = $f['match']->fresh()->getRawOriginal();
        $legacy = $history === 'legacy_annulled' ? [$f['match']->id] : [];
        $this->withdraw($this->withdrawalPayload($f, $legacy));
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => CompetitionWriterActions::run($this->writerPayload($f, $operation)));
        $this->assertSame($before, $this->writerSnapshot());
        if ($history === 'preserved') {
            $this->assertSame($original, $f['match']->fresh()->getRawOriginal());
        } else {
            $this->assertSame('cancelled', $f['match']->fresh()->status->value);
        }
    }

    public static function protectedWriters(): array
    {
        $cases = [];
        foreach (['singles', 'doubles'] as $type) {
            foreach (['admin', 'validate', 'conflict', 'report', 'request', 'confirm'] as $writer) {
                foreach (['not_played', 'preserved', 'legacy_annulled'] as $history) {
                    $cases["$type $writer $history"] = [$type, $writer, $history];
                }
            }
        }

        return $cases;
    }

    public function test_ordinary_cancellation_can_still_be_reopened(): void
    {
        $f = $this->writerFixture();
        $f['match']->update(['status' => 'cancelled']);
        app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id,
            Carbon::parse('2027-07-02 17:00:00'), $f['venue']->id, 'scheduled', null, null, $f['admin'], writePrecondition: AdministrativeMatchPrecondition::for($f['match']));
        $this->assertSame('scheduled', $f['match']->fresh()->status->value);
    }

    #[DataProvider('modalities')]
    public function test_withdrawal_on_the_away_side_protects_both_sides_and_cannot_be_reopened(string $type): void
    {
        $f = $this->writerFixture($type);
        $f['match']->update(['home_entry_id' => $f['entries'][1]->id, 'away_entry_id' => $f['entries'][0]->id]);
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->writerSnapshot();
        foreach ($f['players'] as $player) {
            $this->rejectWithdrawal(fn () => app(MatchResultReportService::class)->submitReport($f['match'], $player->user, 10, 0));
        }
        if ($type === 'doubles') {
            foreach ($f['entries'][0]->team->players as $member) {
                $this->rejectWithdrawal(fn () => app(MatchResultReportService::class)->submitReport($f['match'], $member->user, 12, 0));
            }
        }
        $this->rejectWithdrawal(fn () => app(MatchResultService::class)->updateFromAdmin($f['match'], $f['category']->id,
            Carbon::parse('2027-07-02 17:00:00'), $f['venue']->id, 'scheduled', null, null, $f['admin'], writePrecondition: AdministrativeMatchPrecondition::for($f['match'])));
        $this->assertSame($before, $this->writerSnapshot());
    }

    public function test_withdrawal_record_alone_blocks_writers_if_entry_status_is_inconsistent(): void
    {
        $f = $this->writerFixture();
        CompetitionWriterActions::run($this->writerPayload($f, 'admin'));
        $this->withdraw($this->withdrawalPayload($f));
        // A preserved result has no match withdrawal evidence. Its entry's
        // withdrawal record must protect it even if its status is corrupted.
        $f['entries'][0]->update(['status' => 'approved']);
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => CompetitionWriterActions::run($this->writerPayload($f, 'validate')));
        $this->assertSame($before, $this->writerSnapshot());
    }

    public function test_evidence_protects_a_match_even_if_live_participants_and_status_are_inconsistent(): void
    {
        $f = $this->writerFixture();
        $token = AdministrativeMatchPrecondition::for($f['match']);
        $this->withdraw($this->withdrawalPayload($f));
        // Deliberately simulate corrupt live state: evidence alone must still protect it.
        $f['match']->update(['status' => 'scheduled', 'home_entry_id' => $f['entries'][2]->id, 'away_entry_id' => $f['entries'][3]->id]);
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => CompetitionWriterActions::run([...$this->writerPayload($f, 'admin'), 'write_precondition' => $token]));
        $this->rejectWithdrawal(fn () => app(GenerateLeagueScheduleService::class)->generate($f['category']->championship));
        $this->assertSame($before, $this->writerSnapshot());
        $f['match']->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal']);
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => app(GenerateCupService::class)->deleteCup($f['category']));
        $this->assertSame($before, $this->writerSnapshot());
    }

    #[DataProvider('modalities')]
    public function test_league_excludes_withdrawn_entries_and_cup_waits_for_g03(string $type): void
    {
        $f = $this->writerFixture($type, false);
        $this->withdraw($this->withdrawalPayload($f));
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $this->assertSame(3, GameMatch::count());
        $this->assertDatabaseMissing('game_matches', ['home_entry_id' => $f['entries'][0]->id]);
        $this->assertDatabaseMissing('game_matches', ['away_entry_id' => $f['entries'][0]->id]);
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => app(GenerateCupService::class)->generateSemifinals($f['category']));
        $this->assertSame($before, $this->writerSnapshot());
    }

    public static function modalities(): array
    {
        return [['singles'], ['doubles']];
    }

    public function test_cup_finals_cannot_reintroduce_a_withdrawn_semifinalist(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->withdraw($this->withdrawalPayload($f));
        // Legacy/inconsistent Cup introduced outside the normal withdrawal flow.
        $round = Round::factory()->create([
            'category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal',
        ]);
        foreach ([[0, 1], [2, 3]] as [$home, $away]) {
            GameMatch::factory()->create([
                'round_id' => $round->id, 'home_entry_id' => $f['entries'][$home]->id,
                'away_entry_id' => $f['entries'][$away]->id, 'status' => 'validated',
                'home_score' => 10, 'away_score' => 0, 'winner_entry_id' => $f['entries'][$home]->id,
            ]);
        }
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => app(GenerateCupService::class)->generateFinals($f['category']));
        $this->assertSame($before, $this->writerSnapshot());
    }

    public function test_preexisting_pending_request_blocks_withdrawal_and_is_not_discarded(): void
    {
        $f = $this->writerFixture();
        CompetitionWriterActions::run($this->writerPayload($f, 'request'));
        $payload = $this->withdrawalPayload($f);
        $before = $this->writerSnapshot();
        try {
            $this->withdraw($payload);
            $this->fail('Pending evidence must block withdrawal.');
        } catch (CategoryEntryIntegrityException) {
            $this->assertSame($before, $this->writerSnapshot());
        }
        // Also fail closed for inconsistent legacy withdrawn state with a pending request.
        $f['entries'][0]->update(['status' => 'withdrawn']);
        $before = $this->writerSnapshot();
        foreach (['request', 'confirm'] as $operation) {
            $this->rejectWithdrawal(fn () => CompetitionWriterActions::run($this->writerPayload($f, $operation)));
            $this->assertSame($before, $this->writerSnapshot());
        }
    }

    public function test_completed_reschedule_evidence_survives_withdrawal_and_rejected_confirmation(): void
    {
        $f = $this->writerFixture('doubles');
        CompetitionWriterActions::run($this->writerPayload($f, 'request'));
        CompetitionWriterActions::run($this->writerPayload($f, 'confirm'));
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => CompetitionWriterActions::run($this->writerPayload($f, 'confirm')));
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertDatabaseCount('match_reschedule_requests', 2);
    }

    public function test_withdrawn_entry_cannot_be_reused_or_deleted_and_doubles_members_cannot_be_reassigned(): void
    {
        foreach (['singles', 'doubles'] as $type) {
            $f = $this->writerFixture($type, false);
            $this->withdraw($this->withdrawalPayload($f));
            $before = $this->writerSnapshot();
            $entries = app(CategoryEntryService::class);
            try {
                DB::transaction(function () use ($entries, $f, $type): void {
                    $lock = $entries->lockForParticipantMutation($f['category']);
                    if ($type === 'singles') {
                        $entries->ensureForPlayer($lock, $f['players'][0]->id);
                    } else {
                        $entries->deleteForTeam($lock, $f['entries'][0]->team_id);
                    }
                });
                $this->fail('Withdrawn identity must remain protected.');
            } catch (CategoryEntryIntegrityException|CompetitiveHistoryDeletionBlockedException) {
                $this->assertSame($before, $this->writerSnapshot());
            }
            if ($type === 'doubles') {
                $this->actingAs($f['admin'])->post(route('admin.categories.teams.store', $f['category']), [
                    'name' => 'Sustitución', 'front_player_id' => $f['players'][0]->id,
                    'back_player_id' => $f['players'][2]->id,
                ])->assertSessionHas('error');
                $this->assertSame($before, $this->writerSnapshot());
            }
        }
    }

    #[DataProvider('integrityWriters')]
    public function test_unrelated_integrity_failures_propagate_and_roll_back(string $operation): void
    {
        $f = $this->writerFixture();
        $user = $f['players'][0]->user;
        $user->id = 99999999;
        $user->setRelation('player', $f['players'][0]);
        $before = $this->writerSnapshot();
        try {
            if ($operation === 'report') {
                app(MatchResultReportService::class)->submitReport($f['match'], $user, 10, 0);
            } else {
                app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $user, '2027-07-03', '18:00', $f['venue']->id);
            }
            $this->fail('Foreign key failure must propagate.');
        } catch (QueryException $e) {
            $this->assertSame(1452, $e->errorInfo[1]);
            $this->assertSame($before, $this->writerSnapshot());
        }
    }

    public static function integrityWriters(): array
    {
        return [['report'], ['request']];
    }

    public function test_team_entry_service_rejects_reusing_a_withdrawn_member_without_controller_checks(): void
    {
        $f = $this->writerFixture('doubles', false);
        $this->withdraw($this->withdrawalPayload($f));
        $newPartner = $this->registeredPlayer($f['category']);
        $before = $this->writerSnapshot();
        $this->rejectWithdrawal(fn () => DB::transaction(function () use ($f, $newPartner): void {
            $entries = app(CategoryEntryService::class);
            $lock = $entries->lockForParticipantMutation($f['category']);
            $team = Team::factory()->create(['category_id' => $f['category']->id]);
            $team->players()->attach($f['players'][0]->id, ['role_in_team' => 'front']);
            $team->players()->attach($newPartner->id, ['role_in_team' => 'back']);
            $entries->createForTeam($lock, $team->id);
        }));
        $this->assertSame($before, $this->writerSnapshot());
    }

    private function rejectWithdrawal(callable $write): void
    {
        try {
            $write();
            $this->fail('Expected withdrawal protection.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('retirada', $exception->getMessage());
        }
    }
}
