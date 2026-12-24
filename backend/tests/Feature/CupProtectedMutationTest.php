<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryOfficialResultMatchSnapshot;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\GenerateCupService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;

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
        $match = $this->unusedCupMatch($f, $stage);
        $this->writeResult($f, $match, 'validated');
        $this->writeResult($f, $match->fresh(), 'scheduled');
        $this->assertProtectedCup($operation, $f['category']);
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
        $this->unusedCupMatch($f, null);
        $reports = $this->rows(DB::table('match_result_reports'));
        $retainedMatches = $this->rows(DB::table('game_matches'));
        $revisions = $this->rows(DB::table('game_match_result_revisions'));
        $retainedRounds = $this->rows(DB::table('rounds'));
        $matchIds = array_column($retainedMatches, 'id');
        $roundIds = array_column($retainedRounds, 'id');
        $cup->generateFinals($f['category']);
        $oldFinalIds = GameMatch::whereNotIn('id', $matchIds)->pluck('id')->all();
        $oldFinalRoundIds = Round::whereNotIn('id', $roundIds)->pluck('id')->all();
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $cup->generateFinals($f['category']);
        $this->assertSame($retainedMatches, $this->rows(DB::table('game_matches')->whereIn('id', $matchIds)));
        $this->assertSame($retainedRounds, $this->rows(DB::table('rounds')->whereIn('id', $roundIds)));
        $this->assertSame($revisions, $this->rows(DB::table('game_match_result_revisions')));
        $this->assertSame($reports, $this->rows(DB::table('match_result_reports')));
        $this->assertSame([1, 1, 1, 1], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame(0, GameMatch::whereKey($oldFinalIds)->count());
        $this->assertSame(0, Round::whereKey($oldFinalRoundIds)->count());
        $this->assertSame(5, GameMatch::count());
        $this->assertSame(4, Round::count());
    }

    public static function cupOperations(): array
    {
        return [['generateSemifinals'], ['deleteCup'], ['generateFinals']];
    }

    #[DataProvider('cupOperations')]
    public function test_an_official_source_reference_alone_blocks_deleting_the_affected_fixture(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($operation === 'generateFinals') {
            foreach (GameMatch::all() as $semi) {
                $this->writeResult($f, $semi, 'validated');
            }
        }
        $match = $this->unusedCupMatch($f, $operation === 'generateFinals' ? 'final' : 'third_place');
        // A legacy official snapshot can retain a live source no longer carrying results.
        $official = CategoryOfficialResult::factory()->league()->create([
            'category_id' => $f['category']->id, 'officialized_by_user_id' => $f['admin']->id,
        ]);
        $source = CategoryOfficialResultMatchSnapshot::factory()->create([
            'official_result_id' => $official->id, 'source_game_match_id' => $match->id,
            'source_round_id' => $match->round_id, 'home_entry_id' => $match->home_entry_id,
            'away_entry_id' => $match->away_entry_id, 'winner_entry_id' => $match->home_entry_id,
            'home_score' => 10, 'away_score' => 0,
        ]);
        $before = $source->refresh()->getRawOriginal();
        $this->assertProtectedCup($operation, $f['category']);
        $this->assertSame($before, $source->fresh()->getRawOriginal());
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
        $genesis = $this->rows(DB::table('league_category_geneses'));
        $manifests = $this->rows(DB::table('league_generation_manifests'));
        $cup->$operation($f['category']);
        $this->assertSame($genesis, $this->rows(DB::table('league_category_geneses')));
        $this->assertSame($manifests, $this->rows(DB::table('league_generation_manifests')));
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
        $deletes = $this->affectedRows($pdo, 'delete from ');
        $this->assertCount(2, $deletes);
        $this->assertSame([2, 1], $deletes);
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
        $pdo->afterDelete = static fn () => throw new RuntimeException('Controlled post-DELETE fault');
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
    public function test_full_cup_scope_removes_all_stages_including_legacy_rounds(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        foreach (['semifinal', 'final', 'third_place', null] as $stage) {
            $this->unusedCupMatch($f, $stage);
        }
        $oldMatchIds = GameMatch::pluck('id')->all();
        $oldRoundIds = Round::pluck('id')->all();
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        app(GenerateCupService::class)->$operation($f['category']);
        $this->assertSame(array_fill(0, 8, 1), $this->affectedRows($pdo, 'delete from '));
        $this->assertSame(0, GameMatch::whereKey($oldMatchIds)->count());
        $this->assertSame(0, Round::whereKey($oldRoundIds)->count());
        $this->assertSame($operation === 'deleteCup' ? [] : ['semifinal'], Round::pluck('stage')->all());
        $this->assertSame($operation === 'deleteCup' ? 0 : 2, GameMatch::count());
    }

    #[DataProvider('cupOperations')]
    public function test_cup_operations_preserve_played_league_and_its_revisions(string $operation): void
    {
        $f = $this->writerFixture();
        $this->writeResult($f, $f['match'], 'validated');
        $league = $f['match']->fresh()->getRawOriginal();
        $leagueRound = $f['match']->round->getRawOriginal();
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($operation === 'generateFinals') {
            foreach (GameMatch::whereKeyNot($f['match']->id)->get() as $semi) {
                $this->writeResult($f, $semi, 'validated');
            }
        }
        $revisions = $this->rows(DB::table('game_match_result_revisions'));
        $cup->$operation($f['category']);
        $this->assertSame($league, $f['match']->fresh()->getRawOriginal());
        $this->assertSame($leagueRound, $f['match']->round()->firstOrFail()->getRawOriginal());
        $this->assertSame($revisions, $this->rows(DB::table('game_match_result_revisions')));
        [$matches, $rounds] = match ($operation) {
            'generateSemifinals' => [3, 2],
            'deleteCup' => [1, 1],
            'generateFinals' => [5, 4],
        };
        $this->assertDatabaseCount('game_matches', $matches);
        $this->assertDatabaseCount('rounds', $rounds);
    }

    public static function replacements(): array
    {
        return [
            ['generateSemifinals', [2, 1], 1, 1],
            ['generateSemifinals', [2, 1], 2, 1],
            ['generateFinals', [1, 1, 1, 1], 1, 1],
            ['generateFinals', [1, 1, 1, 1], 2, 2],
        ];
    }

    #[DataProvider('replacements')]
    public function test_failure_after_an_insert_restores_deleted_rows_and_removes_new_rows(string $operation, array $deletes, int $matchCount, int $roundCount): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        if ($operation === 'generateFinals') {
            foreach (GameMatch::all() as $semi) {
                $this->writeResult($f, $semi, 'validated');
            }
            $cup->generateFinals($f['category']);
        }
        $before = $this->snapshot();
        $fault = new RuntimeException('Controlled fault after inserting a replacement match');
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterDelete = static function () use ($pdo, $fault, $matchCount): void {
            $pdo->afterDelete = null;
            // Install the fault inside the operation, after the listener preflight.
            $inserted = 0;
            GameMatch::created(static function () use (&$inserted, $matchCount, $fault): void {
                if (++$inserted === $matchCount) {
                    throw $fault;
                }
            });
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $cup->$operation($f['category']);
            $this->fail('A partial replacement was committed');
        } catch (RuntimeException $failure) {
            $this->assertSame($fault, $failure);
        } finally {
            Model::setEventDispatcher($original);
        }
        $this->assertSame($deletes, $this->affectedRows($pdo, 'delete from '));
        $this->assertSame(array_fill(0, $roundCount, 1), $this->affectedRows($pdo, 'insert into `rounds`'));
        $this->assertSame(array_fill(0, $matchCount, 1), $this->affectedRows($pdo, 'insert into `game_matches`'));
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_required_final_court_error_precedes_the_retained_e6_rejection(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $cup = app(GenerateCupService::class);
        $cup->generateSemifinals($f['category']);
        foreach (GameMatch::all() as $semi) {
            $this->writeResult($f, $semi, 'validated');
        }
        $final = $this->unusedCupMatch($f, 'final');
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

    private function unusedCupMatch(array $f, ?string $stage): GameMatch
    {
        $round = Round::factory()->create([
            'category_id' => $f['category']->id, 'type' => 'cup', 'phase' => $stage === null ? null : 'cup', 'stage' => $stage,
        ]);

        return GameMatch::factory()->create([
            'round_id' => $round->id,
            'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id,
            'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null,
            'submitted_by' => null, 'validated_by' => null, 'venue_id' => null, 'scheduled_date' => null,
        ]);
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
        return [...$this->writerSnapshot(), 'revisions' => $this->rows(DB::table('game_match_result_revisions'))];
    }

    private function assertProtectedCup(string $operation, Category $category): void
    {
        $before = $this->snapshot();
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(GenerateCupService::class)->$operation($category);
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

    private function rows(Builder $query): array
    {
        return $query->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function affectedRows(ScheduleMutationFaultPdo $pdo, string $sqlPrefix): array
    {
        return array_column(array_filter($pdo->statements, fn ($statement) => str_starts_with($statement['sql'], $sqlPrefix)), 'affected');
    }
}
