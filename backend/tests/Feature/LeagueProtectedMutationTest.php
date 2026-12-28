<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryOfficialResultMatchSnapshot;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\LeagueWeekendAllocator;
use App\Services\MatchResultService;
use App\Services\OfficialResultProtectedDeletionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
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
use Throwable;

/** D07: Liga generation/regeneration as one E6 root per Championship (doc39 §33). */
class LeagueProtectedMutationTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private const TABLES = ['seasons', 'championships', 'categories', 'category_entries', 'teams', 'team_members',
        'category_registrations', 'rounds', 'game_matches', 'match_result_reports', 'match_reschedule_requests',
        'game_match_result_revisions', 'category_entry_withdrawals', 'category_entry_withdrawal_matches',
        'category_entry_withdrawal_observations', 'league_category_geneses', 'league_generation_manifests',
        'category_official_results', 'category_official_result_match_snapshots', 'venues'];

    public function test_initial_generation_is_one_committed_root_without_deletes(): void
    {
        [$f, $second] = $this->twoCategories();
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $root = null;
        $pdo->afterCommit = static function (ScheduleMutationFaultPdo $pdo) use (&$root): void {
            $root ??= [$pdo->begins, $pdo->commits, $pdo->rollbacks, (int) $pdo->query('SELECT COUNT(*) FROM game_matches')->fetchColumn()];
        };
        $this->generate($f);
        // One root commits every fixture; only then does each of the eight participants get a notice of their own.
        $this->assertSame([1, 1, 0, 12], $root);
        $this->assertSame([9, 9, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertDatabaseCount('notifications', 8);
        $this->assertSame([], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame(array_fill(0, 6, 1), $this->affectedRows($pdo, 'insert into `rounds`'));
        $this->assertSame(array_fill(0, 12, 1), $this->affectedRows($pdo, 'insert into `game_matches`'));
        $after = $this->snapshot();
        foreach (array_diff(self::TABLES, ['rounds', 'game_matches', 'league_category_geneses', 'league_generation_manifests']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame([1, 1], $this->affectedRows($pdo, 'insert into `league_category_geneses`'));
        $this->assertSame([1, 1], $this->affectedRows($pdo, 'insert into `league_generation_manifests`'));
        $this->assertCount(1, array_unique(array_column($after['league_generation_manifests'], 'generation_run_id')));
        foreach ([$f['category'], $second] as $category) {
            $rounds = DB::table('rounds')->where('category_id', $category->id)->orderBy('id')->get();
            $this->assertSame([[1, 'league', 'league', 'matchday'], [2, 'league', 'league', 'matchday'], [3, 'league', 'league', 'matchday']],
                $rounds->map(fn ($r) => [(int) $r->order, $r->type, $r->phase, $r->stage])->all());
            $matches = DB::table('game_matches')->whereIn('round_id', $rounds->pluck('id'))->get();
            $this->assertCount(6, $matches);
            foreach ($matches as $match) {
                $this->assertSame(['scheduled', null, null, null, null, null],
                    [$match->status, $match->home_score, $match->away_score, $match->winner_entry_id, $match->submitted_by, $match->validated_by]);
            }
        }
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_regeneration_replaces_every_history_free_category_with_exact_physical_counts(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        $oldRounds = Round::pluck('id')->all();
        $oldMatches = GameMatch::pluck('id')->all();
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $this->generate($f);
        $this->assertSame([1, 1, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        // Matches before their rounds, per category, in category order.
        $this->assertSame([6, 3, 6, 3], $this->affectedRows($pdo, 'delete from '));
        $deletes = array_values(array_filter($pdo->statements, fn ($s) => str_starts_with($s['sql'], 'delete from ')));
        $this->assertSame(['game_matches', 'rounds', 'game_matches', 'rounds'],
            array_map(fn ($s) => explode('`', $s['sql'])[1], $deletes));
        $this->assertSame(array_fill(0, 6, 1), $this->affectedRows($pdo, 'insert into `rounds`'));
        $this->assertSame(array_fill(0, 12, 1), $this->affectedRows($pdo, 'insert into `game_matches`'));
        $this->assertSame(0, Round::whereKey($oldRounds)->count());
        $this->assertSame(0, GameMatch::whereKey($oldMatches)->count());
        $this->assertSame(6, Round::count());
        $this->assertSame(12, GameMatch::count());
        $after = $this->snapshot();
        foreach (array_diff(self::TABLES, ['rounds', 'game_matches', 'league_generation_manifests']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame($before['league_generation_manifests'], array_slice($after['league_generation_manifests'], 0, 2));
        $this->assertSame([2, 2], array_column(array_slice($after['league_generation_manifests'], 2), 'generation_sequence'));
        $plan = fn (array $rows) => array_map(fn ($m) => [$m['home_entry_id'], $m['away_entry_id'], $m['venue_id'], $m['scheduled_date'], $m['status']], $rows);
        $this->assertSame($plan($before['game_matches']), $plan($after['game_matches']), 'Deterministic replacement plan');
        $this->assertModelExists($second);
    }

    public function test_reset_revision_in_one_category_blocks_the_whole_championship_before_any_delete(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        $match = $this->leagueMatches($second)->first();
        $this->writeResult($f, $match, 'validated', $second);
        $this->writeResult($f, $match->fresh(), 'scheduled', $second);
        $this->assertDatabaseCount('game_match_result_revisions', 2);
        $this->assertProtected($f, 'protected_calendar');
    }

    public function test_official_history_of_an_affected_category_keeps_its_sports_message_and_full_state(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        $match = $this->leagueMatches($second)->first();
        $official = CategoryOfficialResult::factory()->league()->reopened()->create(['category_id' => $second->id]);
        CategoryOfficialResultMatchSnapshot::factory()->create([
            'official_result_id' => $official->id, 'source_game_match_id' => $match->id,
            'source_round_id' => $match->round_id, 'home_entry_id' => $match->home_entry_id,
            'away_entry_id' => $match->away_entry_id, 'winner_entry_id' => $match->home_entry_id,
            'home_score' => 10, 'away_score' => 0,
        ]);
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame(ScheduleGenerationException::class, $failure::class);
        $this->assertSame('No se puede regenerar la liga: existe historial de resultados oficiales.', $failure->getMessage());
        $this->assertNoDml($pdo);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_foreign_official_source_naming_an_affected_fixture_fails_closed_without_dml(): void
    {
        [$f] = $this->twoCategories();
        $this->generate($f);
        $match = $this->leagueMatches($f['category'])->first();
        $foreign = Category::factory()->create(['championship_id' => Championship::factory()->create()->id]);
        $official = CategoryOfficialResult::factory()->league()->create([
            'category_id' => $foreign->id, 'officialized_by_user_id' => $f['admin']->id,
        ]);
        CategoryOfficialResultMatchSnapshot::factory()->create([
            'official_result_id' => $official->id, 'source_game_match_id' => $match->id,
            'source_round_id' => $match->round_id, 'home_entry_id' => $match->home_entry_id,
            'away_entry_id' => $match->away_entry_id, 'winner_entry_id' => $match->home_entry_id,
            'home_score' => 10, 'away_score' => 0,
        ]);
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        // Sources are by value and must belong to the live category: a
        // discordant reference is an integrity failure, never an ALLOW.
        $this->assertSame(CompetitionScopeIntegrityException::class, $failure::class);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertNoDml($pdo);
        $this->assertSame($before, $this->snapshot());
    }

    public static function sportsPrecedence(): array
    {
        return [
            'report' => ['report', 'No se puede regenerar la liga: hay informes de resultado o solicitudes de reprogramación.'],
            'too few entries' => ['entries', 'debe tener entre 2 y 10 participantes aprobados para generar la liga.'],
            'window' => ['window', 'Define las fechas de inicio y fin del campeonato antes de generar el calendario.'],
        ];
    }

    #[DataProvider('sportsPrecedence')]
    public function test_existing_sports_message_precedes_retained_e6_and_provenance_rejections(string $kind, string $message): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        $match = $this->leagueMatches($f['category'])->first();
        // Protected history (revision) AND league provenance coexist with the sports reason.
        $this->writeResult($f, $match, 'validated');
        $this->writeResult($f, $match->fresh(), 'scheduled');
        match ($kind) {
            'report' => DB::table('match_result_reports')->insert([
                'game_match_id' => $match->id, 'player_id' => $match->homeEntry->player_id,
                'user_id' => $match->homeEntry->player->user_id, 'side' => 'home', 'status' => 'submitted',
                'home_score' => 10, 'away_score' => 0,
            ]),
            'entries' => CategoryEntry::where('category_id', $second->id)->where('id', '!=', CategoryEntry::where('category_id', $second->id)->min('id'))
                ->update(['status' => 'pending']),
            'window' => $f['category']->championship->update(['end_date' => null]),
        };
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame(ScheduleGenerationException::class, $failure::class);
        $this->assertStringEndsWith($message, $failure->getMessage());
        $this->assertNoDml($pdo);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_protected_history_precedes_an_invalid_manifest(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        $match = $this->leagueMatches($f['category'])->first();
        $this->writeResult($f, $match, 'validated');
        $this->writeResult($f, $match->fresh(), 'scheduled');
        DB::table('league_generation_manifests')->where('category_id', $second->id)
            ->update(['manifest_digest' => str_repeat('c', 64)]);
        $this->assertProtected($f, 'protected_calendar');
    }

    public static function provenanceCases(): array
    {
        return [
            'genesis only, first generation' => [false, false],
            'genesis only, regeneration' => [true, false],
            'genesis and manifest, first generation' => [false, true],
            'genesis and manifest, regeneration' => [true, true],
        ];
    }

    #[DataProvider('provenanceCases')]
    public function test_invalid_provenance_in_one_category_blocks_the_whole_championship(bool $regenerate, bool $manifest): void
    {
        [$f, $second] = $this->twoCategories();
        if ($regenerate) {
            $this->generate($f);
            $table = $manifest ? 'league_generation_manifests' : 'league_category_geneses';
            DB::table($table)->where('category_id', $second->id)->update(['writer_version' => 'unknown-writer']);
        } else {
            $genesis = $this->genesis($second);
            if ($manifest) {
                $this->manifest($genesis);
            }
        }
        $this->assertProtected($f, 'league_provenance');
    }

    public function test_rejects_unverifiable_genesis_and_observation_without_manifest(): void
    {
        [$f, $category] = $this->twoCategories();
        $genesis = $this->genesis($category);
        $observation = $this->observation($genesis);
        $entryId = DB::table('category_entry_withdrawals')->where('id', $observation['withdrawal_id'])->value('category_entry_id');
        DB::table('category_entries')->where('id', $entryId)->update(['status' => 'withdrawn']);

        $this->assertDatabaseCount('league_generation_manifests', 0);
        $this->assertDatabaseHas('category_entry_withdrawal_observations', [
            'id' => $observation['id'], 'generation_context' => 'before_first_generation', 'manifest_id' => null,
        ]);
        $this->assertProtected($f, 'league_provenance');
    }

    public function test_a_foreign_withdrawal_observation_naming_an_affected_category_blocks_without_dml(): void
    {
        [$f, $category] = $this->twoCategories();
        $other = $this->writerFixture(withMatch: false);
        $genesis = DB::transaction(fn () => app(LeagueProvenance::class)->establish(
            $category->id, $category->championship_id, 'singles', 'empty_instrumented', $f['admin'],
        ));
        $entry = $other['entries'][0];
        $entry->update(['status' => 'withdrawn']);
        $withdrawal = DB::table('category_entry_withdrawals')->insertGetId([
            'category_entry_id' => $entry->id, 'actor_user_id' => $other['admin']->id, 'confirmed_digest' => str_repeat('a', 64),
            'reason' => 'Retirada ajena sintética', 'withdrawn_at' => '2026-01-03 12:00:00',
        ]);
        $this->observation($genesis, attributes: ['withdrawal_id' => $withdrawal]);

        $this->assertProtected($f, 'league_provenance');
    }

    public function test_isolated_genesis_preserves_the_approved_operation_to_delete_its_category(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->genesis($second);
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($second);
        $this->assertModelMissing($second);
        $this->assertDatabaseCount('league_category_geneses', 0);
        $this->generate($f);
        $this->assertSame(3, Round::count());
        $this->assertSame(6, GameMatch::count());
    }

    public function test_genesis_and_history_of_another_championship_do_not_veto_and_survive(): void
    {
        [$f] = $this->twoCategories();
        $other = $this->writerFixture();
        $this->writeResult($other, $other['match'], 'validated', $other['category']);
        $this->manifest($this->genesis($other['category']));
        app(GenerateCupService::class)->generateSemifinals($other['category']);
        $foreign = fn () => array_map(fn ($table) => $this->rows($table), [
            'rounds' => DB::table('rounds')->where('category_id', $other['category']->id),
            'game_matches' => DB::table('game_matches')->whereIn('round_id', Round::where('category_id', $other['category']->id)->select('id')),
            'revisions' => DB::table('game_match_result_revisions'),
            'geneses' => DB::table('league_category_geneses')->where('category_id', $other['category']->id),
            'manifests' => DB::table('league_generation_manifests')->where('category_id', $other['category']->id),
        ]);
        $before = $foreign();
        $this->generate($f);
        $this->generate($f);
        $this->assertSame($before, $foreign());
        $this->assertSame(['league', 'cup'], Round::where('category_id', $other['category']->id)->orderBy('id')->pluck('type')->unique()->values()->all());
    }

    public function test_existing_cup_in_one_category_blocks_regeneration_and_preserves_cup_and_league(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        app(GenerateCupService::class)->generateSemifinals($second);
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame('No se puede regenerar la liga: existe Copa u otra estructura dependiente. Revisa el campeonato.', $failure->getMessage());
        $this->assertNoDml($pdo);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_confirmed_withdrawal_evidence_on_a_fixture_keeps_its_sports_message_and_full_state(): void
    {
        $f = $this->writerFixture();
        $this->withdraw($this->withdrawalPayload($f));
        $this->assertDatabaseCount('category_entry_withdrawal_matches', 1);
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame('La evidencia de retirada del partido debe conservarse sin cambios.', $failure->getMessage());
        $this->assertNoDml($pdo);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_withdrawn_entry_without_fixtures_is_excluded_and_its_evidence_is_retained(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->snapshot();
        $this->generate($f);
        $after = $this->snapshot();
        foreach (['category_entries', 'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'game_match_result_revisions'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame(3, GameMatch::count());
        $this->assertSame(0, GameMatch::where('home_entry_id', $f['entries'][0]->id)->orWhere('away_entry_id', $f['entries'][0]->id)->count());
    }

    public function test_live_championship_without_categories_is_a_sports_error_not_an_absence(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $championship = $f['category']->championship;
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($f['category']);
        $failure = $this->failure(fn () => app(GenerateLeagueScheduleService::class)->generate($championship));
        $this->assertSame(ScheduleGenerationException::class, $failure::class);
        $this->assertSame('El campeonato no tiene categorías para generar la liga.', $failure->getMessage());
        $this->assertFalse(app(GenerateLeagueScheduleService::class)->consumeConfirmedRootAbsence($failure, [Championship::class => $championship->id]));
    }

    public function test_absent_championship_is_the_original_typed_absence_with_a_one_use_receipt(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $championship = $f['category']->championship;
        DB::table('championships')->where('id', $championship->id)->delete();
        $pdo = $this->faultPdo();
        $service = app(GenerateLeagueScheduleService::class);
        $failure = $this->failure(fn () => $service->generate($championship));
        $this->assertSame(ModelNotFoundException::class, $failure::class);
        $this->assertSame(Championship::class, $failure->getModel());
        $this->assertSame([$championship->id], $failure->getIds());
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertNoDml($pdo);
        $roots = [Championship::class => $championship->id];
        $this->assertTrue($service->consumeConfirmedRootAbsence($failure, $roots));
        $this->assertFalse($service->consumeConfirmedRootAbsence($failure, $roots), 'One use only');
        $again = $this->failure(fn () => $service->generate($championship));
        $this->assertFalse($service->consumeConfirmedRootAbsence($again, [Championship::class => $championship->id + 1]));
        $this->assertFalse($service->consumeConfirmedRootAbsence($again, $roots), 'A wrong-root attempt consumes the receipt');
        $different = (new ModelNotFoundException)->setModel(Championship::class, [$championship->id]);
        $this->failure(fn () => $service->generate($championship));
        $this->assertFalse($service->consumeConfirmedRootAbsence($different, $roots));
    }

    public function test_ambient_transaction_is_rejected_before_start_without_writing(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $before = $this->snapshot();
        DB::beginTransaction();
        try {
            $failure = $this->failure(fn () => $this->generate($f));
        } finally {
            DB::rollBack();
        }
        $this->assertSame(CompetitionTransactionFailureException::class, $failure::class);
        $this->assertSame('not_started', $failure->outcome);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_failure_after_the_first_delete_restores_the_complete_previous_calendar(): void
    {
        [$f] = $this->twoCategories();
        $this->generate($f);
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $pdo->afterDelete = static fn () => throw new RuntimeException('Controlled post-DELETE fault');
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame(CompetitionTransactionFailureException::class, $failure::class);
        $this->assertSame('rolled_back', $failure->outcome);
        $this->assertSame([6], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_synthetic_count_discrepancy_in_a_later_category_aborts_every_delete(): void
    {
        [$f, $second] = $this->twoCategories();
        $this->generate($f);
        $victim = $this->leagueMatches($second)->first();
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $pdo->afterDelete = static function () use ($pdo, $victim): void {
            $pdo->afterDelete = null;
            // Negative PDO-boundary fault inside this same transaction: a later
            // authorized row disappears, so its batch must not match |M|.
            $pdo->exec('DELETE FROM game_matches WHERE id='.(int) $victim->id);
        };
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame(LogicException::class, $failure::class);
        $this->assertStringContainsString('conjunto autorizado', $failure->getMessage());
        $this->assertSame([6, 3, 5], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame([], $this->affectedRows($pdo, 'insert into '));
        $this->assertSame([0, 1], [$pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_nonpersisted_replacement_round_aborts_and_restores_the_old_calendar(): void
    {
        [$f] = $this->twoCategories();
        $this->generate($f);
        $before = $this->snapshot();
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        $pdo = $this->faultPdo();
        $pdo->afterDelete = static function () use ($pdo): void {
            $pdo->afterDelete = null;
            // Negative injection AFTER preflight, not an approved listener.
            Round::creating(static fn () => false);
        };
        try {
            $failure = $this->failure(fn () => $this->generate($f));
        } finally {
            Model::setEventDispatcher($original);
        }
        $this->assertSame(LogicException::class, $failure::class);
        $this->assertStringContainsString('alta del calendario', $failure->getMessage());
        $this->assertSame([6, 3, 6, 3], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame([], $this->affectedRows($pdo, 'insert into '));
        $this->assertSame([0, 1], [$pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $this->snapshot());
    }

    public static function insertFaults(): array
    {
        return [[1], [4], [12]];
    }

    #[DataProvider('insertFaults')]
    public function test_failure_after_an_insert_restores_deleted_rows_and_removes_new_rows(int $failingMatch): void
    {
        [$f] = $this->twoCategories();
        $this->generate($f);
        $before = $this->snapshot();
        $fault = new RuntimeException('Controlled fault after inserting a replacement league match');
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        $pdo = $this->faultPdo();
        $pdo->afterDelete = static function () use ($pdo, $fault, $failingMatch): void {
            $pdo->afterDelete = null;
            $inserted = 0;
            GameMatch::created(static function () use (&$inserted, $failingMatch, $fault): void {
                if (++$inserted === $failingMatch) {
                    throw $fault;
                }
            });
        };
        try {
            $failure = $this->failure(fn () => $this->generate($f));
        } finally {
            Model::setEventDispatcher($original);
        }
        $this->assertSame($fault, $failure);
        $this->assertSame([6, 3, 6, 3], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame(array_fill(0, $failingMatch, 1), $this->affectedRows($pdo, 'insert into `game_matches`'));
        $rounds = $this->affectedRows($pdo, 'insert into `rounds`');
        $this->assertNotEmpty($rounds);
        $this->assertSame(array_fill(0, count($rounds), 1), $rounds);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_planning_failure_in_a_later_week_restores_the_deleted_calendar(): void
    {
        [$f] = $this->twoCategories();
        $this->generate($f);
        $before = $this->snapshot();
        $real = app(LeagueWeekendAllocator::class);
        $calls = 0;
        $this->mock(LeagueWeekendAllocator::class)->shouldReceive('allocate')->andReturnUsing(
            function (...$arguments) use ($real, &$calls) {
                if (++$calls === 2) {
                    throw new ScheduleGenerationException('No hay suficientes huecos libres para programar todas las categorías.');
                }

                return $real->allocate(...$arguments);
            });
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame('Jornada 2: No hay suficientes huecos libres para programar todas las categorías.', $failure->getMessage());
        $this->assertSame([6, 3, 6, 3], $this->affectedRows($pdo, 'delete from '));
        $this->assertSame([], $this->affectedRows($pdo, 'insert into '));
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $this->snapshot());
    }

    private function twoCategories(): array
    {
        $f = $this->writerFixture(withMatch: false);
        $second = Category::factory()->create([
            'championship_id' => $f['category']->championship_id, 'age_group' => 'open', 'gender' => 'female', 'level' => 3,
        ]);
        for ($i = 0; $i < 4; $i++) {
            CategoryEntry::factory()->playerEntry()->create([
                'category_id' => $second->id, 'status' => 'approved', 'player_id' => $this->registeredPlayer($second)->id,
            ]);
        }

        return [$f, $second];
    }

    private function generate(array $f): void
    {
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship()->firstOrFail());
    }

    private function assertProtected(array $f, string $reason): void
    {
        $before = $this->snapshot();
        $pdo = $this->faultPdo();
        $failure = $this->failure(fn () => $this->generate($f));
        $this->assertSame(ScheduleMutationConflictException::class, $failure::class, $failure->getMessage());
        $this->assertSame($reason, $failure->reason);
        $this->assertSame($reason === 'league_provenance' ? ScheduleMutationConflictException::LEAGUE_PROVENANCE
            : ScheduleMutationConflictException::PROTECTED_CALENDAR, $failure->getMessage());
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertNoDml($pdo);
        $this->assertSame([], $pdo->errors);
        $this->assertSame($before, $this->snapshot());
    }

    private function assertNoDml(ScheduleMutationFaultPdo $pdo): void
    {
        $this->assertSame([], array_values(array_filter($pdo->statements, fn ($s) => preg_match('/^(delete|insert|update) /i', $s['sql']))));
        $this->assertSame(0, $pdo->commits);
    }

    private function faultPdo(): ScheduleMutationFaultPdo
    {
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);

        return $pdo;
    }

    private function leagueMatches(Category $category)
    {
        return GameMatch::whereIn('round_id', Round::where('category_id', $category->id)->where('type', 'league')->select('id'))
            ->orderBy('id')->get();
    }

    private function writeResult(array $f, GameMatch $match, string $status, ?Category $category = null): void
    {
        app(MatchResultService::class)->updateFromAdmin(
            $match, ($category ?? $f['category'])->id, CarbonImmutable::parse($match->scheduled_date ?? '2027-07-02 17:00:00'),
            $match->venue_id ?? $f['venue']->id, $status, $status === 'validated' ? 10 : null,
            $status === 'validated' ? 0 : null, $f['admin'], AdministrativeMatchPrecondition::for($match),
        );
    }

    private function snapshot(): array
    {
        $snapshot = [];
        foreach (self::TABLES as $table) {
            $snapshot[$table] = $this->rows(DB::table($table));
        }

        return $snapshot;
    }

    private function rows($query): array
    {
        return $query->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function affectedRows(ScheduleMutationFaultPdo $pdo, string $prefix): array
    {
        return array_values(array_column(array_filter($pdo->statements, fn ($s) => str_starts_with($s['sql'], $prefix)), 'affected'));
    }

    private function failure(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }
        $this->fail('Expected failure');
    }
}
