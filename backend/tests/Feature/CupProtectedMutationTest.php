<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\GenerateCupService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;

/** B2 prepared only: NOT_RUN; requires authorized isolated MariaDB. */
class CupProtectedMutationTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    public static function protectedStages(): array
    {
        return [
            ['generateSemifinals', 'semifinal'], ['generateSemifinals', 'final'],
            ['generateSemifinals', 'third_place'], ['deleteCup', 'semifinal'],
            ['deleteCup', 'final'], ['deleteCup', 'third_place'],
            ['generateFinals', 'final'], ['generateFinals', 'third_place'],
        ];
    }

    #[DataProvider('protectedStages')]
    public function test_reset_revision_blocks_the_whole_affected_cup_before_any_delete(string $operation, string $stage): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        if ($operation === 'generateFinals') {
            foreach (GameMatch::all() as $semi) {
                $this->writeResult($f, $semi, 'validated');
            }
        }
        $round = Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => $stage]);
        $match = GameMatch::factory()->create([
            'round_id' => $round->id, 'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id,
            'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null,
            'submitted_by' => null, 'validated_by' => null, 'venue_id' => null, 'scheduled_date' => null,
        ]);
        $this->writeResult($f, $match, 'validated');
        $this->writeResult($f, $match->fresh(), 'scheduled');
        $before = $this->snapshot();
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(GenerateCupService::class)->$operation($f['category']);
            $this->fail('Protected Cup was changed');
        } catch (ScheduleMutationConflictException $failure) {
            $this->assertSame($operation === 'deleteCup' ? 'protected_cup' : 'protected_calendar', $failure->reason);
        }
        $this->assertSame(1, $pdo->begins);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame([], array_filter($pdo->statements, fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_finals_replacement_preserves_semifinal_rows_reports_and_revision_chains(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        foreach (GameMatch::all() as $semi) {
            app(MatchResultReportService::class)->submitReport($semi, $semi->homeEntry->player->user, 10, 0);
            $this->writeResult($f, $semi->fresh(), 'validated');
        }
        $reports = DB::table('match_result_reports')->orderBy('id')->get()->toArray();
        $semis = DB::table('game_matches')->orderBy('id')->get()->toArray();
        $revisions = DB::table('game_match_result_revisions')->orderBy('id')->get()->toArray();
        $rounds = DB::table('rounds')->orderBy('id')->get()->toArray();
        $cup->generateFinals($f['category']);
        $oldFinalIds = GameMatch::whereNotIn('id', array_column($semis, 'id'))->pluck('id')->all();
        $cup->generateFinals($f['category']);
        $this->assertSame($semis, DB::table('game_matches')->whereIn('id', array_column($semis, 'id'))->orderBy('id')->get()->toArray());
        $this->assertSame($rounds, DB::table('rounds')->whereIn('id', array_column($rounds, 'id'))->orderBy('id')->get()->toArray());
        $this->assertSame($revisions, DB::table('game_match_result_revisions')->orderBy('id')->get()->toArray());
        $this->assertSame($reports, DB::table('match_result_reports')->orderBy('id')->get()->toArray());
        $this->assertSame(0, GameMatch::whereKey($oldFinalIds)->count());
        $this->assertSame(4, GameMatch::count());
        $this->assertSame(3, Round::count());
    }

    public static function cupOperations(): array
    {
        return [['generateSemifinals'], ['deleteCup'], ['generateFinals']];
    }

    #[DataProvider('cupOperations')]
    public function test_league_provenance_does_not_veto_cup_and_survives(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($operation === 'generateFinals') {
            foreach (GameMatch::all() as $semi) {
                $this->writeResult($f, $semi, 'validated');
            }
        }
        $this->manifest($this->genesis($f['category']));
        $before = DB::table('league_generation_manifests')->get()->toArray();
        $cup->$operation($f['category']);
        $this->assertSame($before, DB::table('league_generation_manifests')->get()->toArray());
    }

    public function test_delete_empty_cup_with_a_withdrawal_is_a_valid_noop(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->snapshot();
        app(GenerateCupService::class)->deleteCup($f['category']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_pure_cup_builder_deletes_have_exact_physical_counts(): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        app(GenerateCupService::class)->deleteCup($f['category']);
        $deletes = array_values(array_filter($pdo->statements, fn ($statement) => str_starts_with($statement['sql'], 'delete ')));
        $this->assertCount(2, $deletes);
        $this->assertSame([2, 1], array_column($deletes, 'affected'));
        $this->assertSame(0, Round::count());
        $this->assertSame(0, GameMatch::count());
        $this->assertModelExists($f['category']);
        $this->assertDatabaseCount('category_entries', 4);
        $this->assertSame(1, $pdo->commits);
    }

    public function test_failure_after_first_delete_rolls_back_the_complete_old_calendar(): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateCupService::class)->generateSemifinals($f['category']);
        $before = $this->snapshot();
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterDelete = static fn () => throw new \RuntimeException('Controlled post-DELETE fault');
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(GenerateCupService::class)->generateSemifinals($f['category']);
            $this->fail('Fault committed');
        } catch (CompetitionTransactionFailureException $failure) {
            $this->assertSame('rolled_back', $failure->outcome);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, $pdo->commits);
        $this->assertFalse($pdo->inTransaction());
    }

    public function test_a_synthetic_count_discrepancy_aborts_and_restores_all_authorized_rounds(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        $extra = Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'final']);
        $before = $this->snapshot();
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterDelete = static function () use ($pdo, $extra): void {
            $pdo->afterDelete = null;
            // Negative PDO-boundary fault: remove a later authorized row inside
            // this same transaction. Its eventual DELETE must affect zero.
            $pdo->exec('DELETE FROM rounds WHERE id='.(int) $extra->id);
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $cup->deleteCup($f['category']);
            $this->fail('A missing authorized row was accepted');
        } catch (LogicException $failure) {
            $this->assertStringContainsString('conjunto autorizado', $failure->getMessage());
        }
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_nonpersisted_replacement_round_aborts_and_restores_the_old_calendar(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        $before = $this->snapshot();
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterDelete = static function () use ($pdo): void {
            $pdo->afterDelete = null;
            // Negative injection AFTER preflight, not an approved listener.
            Round::creating(static fn () => false);
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            try {
                $cup->generateSemifinals($f['category']);
                $this->fail('A vetoed replacement was accepted');
            } catch (LogicException $failure) {
                $this->assertStringContainsString('alta del calendario', $failure->getMessage());
            }
            $this->assertSame(0, $pdo->commits);
            $this->assertSame($before, $this->snapshot());
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    public static function fullCupOperations(): array
    {
        return [['generateSemifinals'], ['deleteCup']];
    }

    #[DataProvider('fullCupOperations')]
    public function test_full_cup_scope_includes_legacy_rounds_with_null_phase_and_stage(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        $legacy = Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => null, 'stage' => null]);
        $match = GameMatch::factory()->create([
            'round_id' => $legacy->id, 'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id,
            'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null,
            'submitted_by' => null, 'validated_by' => null, 'venue_id' => null, 'scheduled_date' => null,
        ]);
        app(GenerateCupService::class)->$operation($f['category']);
        $this->assertModelMissing($legacy);
        $this->assertModelMissing($match);
    }

    public function test_delete_cup_preserves_played_league_and_its_revisions(): void
    {
        $f = $this->writerFixture();
        $this->writeResult($f, $f['match'], 'validated');
        $league = $f['match']->fresh()->getRawOriginal();
        $revisions = DB::table('game_match_result_revisions')->orderBy('id')->get()->toArray();
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        $cup->deleteCup($f['category']);
        $this->assertSame($league, $f['match']->fresh()->getRawOriginal());
        $this->assertSame($revisions, DB::table('game_match_result_revisions')->orderBy('id')->get()->toArray());
        $this->assertSame(1, GameMatch::count());
    }

    public function test_required_final_court_error_precedes_the_retained_e6_rejection(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        foreach (GameMatch::all() as $semi) {
            $this->writeResult($f, $semi, 'validated');
        }
        $final = GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'final'])->id,
            'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id,
            'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null,
            'submitted_by' => null, 'validated_by' => null, 'venue_id' => null, 'scheduled_date' => null,
        ]);
        $this->writeResult($f, $final, 'validated');
        $this->writeResult($f, $final->fresh(), 'scheduled');
        $f['category']->update(['gender' => 'male', 'level' => 1]);
        $before = $this->snapshot();
        try {
            $cup->generateFinals($f['category']);
            $this->fail('Required final court was accepted');
        } catch (ScheduleGenerationException $failure) {
            $this->assertSame('Falta la pista 4 obligatoria para la Final. Configura su número de pista.', $failure->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    private function writeResult(array $f, GameMatch $match, string $status): void
    {
        app(MatchResultService::class)->updateFromAdmin(
            $match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date ?? '2027-07-02 17:00:00'),
            $match->venue_id ?? $f['venue']->id, $status, $status === 'validated' ? 10 : null,
            $status === 'validated' ? 0 : null, $f['admin'], AdministrativeMatchPrecondition::for($match),
        );
    }

    private function snapshot(): array
    {
        return [...$this->writerSnapshot(), 'revisions' => DB::table('game_match_result_revisions')->orderBy('id')->get()->toArray()];
    }
}
