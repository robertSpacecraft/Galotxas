<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\ScheduleGenerationException;
use App\Services\CategoryArchiveService;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\EvaluateCupOfficializationReadinessService;
use App\Services\GenerateCupService;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchResultReportService;
use App\Services\Ranking\BuildAllTimeRankingService;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\Ranking\BuildChampionshipRankingService;
use App\Services\Ranking\BuildSeasonRankingService;
use App\Services\ReopenLeagueResultService;
use App\Support\Migrations\CupWithdrawalEvidenceMigration;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;
use Throwable;

class CupWithdrawalTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialCupFixture;
    use DatabaseTruncation;

    public function test_semifinal_walkover_keeps_league_and_all_match_rows_intact_and_carries_to_third_place(): void
    {
        [$category, $admin, $first, $second, $official] = $this->accreditedCup();
        $tables = ['game_matches', 'game_match_result_revisions', 'category_entries', 'rounds', 'teams', 'team_members',
            'category_official_results', 'category_official_league_rows', 'category_official_result_match_snapshots',
            'category_official_result_sources', 'category_official_result_participants', 'league_category_geneses',
            'league_generation_manifests', 'cup_draw_sources'];
        $before = $this->snapshot($tables);
        $service = app(CupWithdrawalService::class);
        $preview = $service->preview($category->id, $first->home_entry_id);
        $this->assertSame('walkover', $preview['after']['semifinals'][0]['outcome']);
        $this->assertSame($first->away_entry_id, $preview['after']['semifinals'][0]['winner_entry_id']);
        $this->assertDatabaseCount('cup_withdrawals', 0);
        $this->assertDatabaseCount('cup_withdrawal_resolutions', 0);
        $stored = $service->confirm($category->id, $first->home_entry_id, $admin, 'Motivo', $preview['digest']);
        $this->assertSame($before, $this->snapshot($tables));
        $this->assertSame($stored, $service->confirm($category->id, $first->home_entry_id, $admin, 'Motivo', $preview['digest']));
        $this->assertSame('retry_mismatch', $this->failure(CupParticipationException::class, fn () => $service
            ->confirm($category->id, $first->home_entry_id, $admin, 'Otro motivo', $preview['digest']))->reason);
        $this->failure(InvalidOfficialResultActorException::class, fn () => $service->confirm($category->id, $first->home_entry_id,
            $this->createActiveAdmin(['active' => false]), 'Motivo', $preview['digest']));

        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->assertSame([$first->away_entry_id, $second->home_entry_id], [$final->home_entry_id, $final->away_entry_id]);
        $this->assertSame([$first->home_entry_id, $second->away_entry_id], [$third->home_entry_id, $third->away_entry_id]);
        $this->assertSame([null, null, null, null, null], [$third->home_score, $third->away_score, $third->winner_entry_id, $third->scheduled_date, $third->venue_id]);
        $this->assertDatabaseHas('cup_withdrawal_resolutions', ['game_match_id' => $third->id, 'kind' => 'walkover', 'first_withdrawal_id' => $stored['id']]);
        $this->assertSame(['accredited_draw_requires_v2'], app(EvaluateCupOfficializationReadinessService::class)->evaluate($category)->reasonCodes());
        $this->assertSame('official', $official->fresh()->status->value);
        app(VerifyLeagueOfficialResult::class)->verify($official->id, 'league-source-v2');
    }

    public function test_after_genuine_semi_only_pending_later_phase_is_affected_and_later_withdrawal_completes_positions(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $genuine = $this->cupResult($category, $first, $admin)->getAttributes();
        $row = $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->assertSame('final', $row['effective_stage']);
        $this->assertSame($first->id, $row['source_game_match_id']);
        $this->assertDatabaseCount('cup_withdrawal_resolutions', 0);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->assertSame($genuine, $first->fresh()->getAttributes());
        $this->failure(InvalidArgumentException::class, fn () => $this->cupResult($category, $first, $admin, 'scheduled'));
        $this->confirmCupWithdrawal($category, $admin, $third->away_entry_id);
        $state = app(CupWithdrawalService::class)->availability($category->id)['progress'];
        $this->assertTrue($state['classification_complete']);
        $this->assertSame([$final->away_entry_id, $final->home_entry_id, $third->home_entry_id, $third->away_entry_id],
            array_column($state['positions'], 'entry_id'));
        $this->assertSame(array_fill(0, 4, 'walkover'), array_column($state['positions'], 'source'));
        $this->assertSame([null, null], [$final->fresh()->winner_entry_id, $third->fresh()->winner_entry_id]);
        $this->assertDatabaseMissing('game_match_result_revisions', ['game_match_id' => $third->id]);
    }

    #[DataProvider('phases')]
    public function test_double_withdrawal_keeps_first_fact_and_never_uses_league_tiebreak(string $stage): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $match = $first;
        if ($stage !== 'semifinal') {
            $this->cupResult($category, $first, $admin);
            $this->cupResult($category, $second, $admin);
            app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
            [$match] = $this->cupFixtures($category, $stage);
            [$other] = $this->cupFixtures($category, $stage === 'final' ? 'third_place' : 'final');
            $this->cupResult($category, $other, $admin);
        }
        $a = $this->confirmCupWithdrawal($category, $admin, $match->away_entry_id);
        $original = $this->cupDatabaseRows('cup_withdrawal_resolutions')[0];
        $b = $this->confirmCupWithdrawal($category, $admin, $match->home_entry_id);
        $this->assertSame($original, $this->cupDatabaseRows('cup_withdrawal_resolutions')[0]);
        $this->assertDatabaseHas('cup_withdrawal_resolutions', ['game_match_id' => $match->id, 'kind' => 'double_withdrawal',
            'first_withdrawal_id' => $a['id'], 'second_withdrawal_id' => $b['id']]);
        $progress = app(CupWithdrawalService::class)->availability($category->id)['progress'];
        $this->assertFalse($progress['classification_complete']);
        $this->assertSame([$stage], array_column($progress['impediments'], 'stage'));
        $this->assertCount($stage === 'semifinal' ? 0 : 2, $progress['positions']);
        if ($stage === 'semifinal') {
            $this->failure(ScheduleGenerationException::class, fn () => app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category));
        }
    }

    public static function phases(): array
    {
        return [['semifinal'], ['final'], ['third_place']];
    }

    public function test_two_semifinal_withdrawals_generate_a_double_third_place_without_a_prior_walkover(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->confirmCupWithdrawal($category, $admin, $first->away_entry_id);
        $this->confirmCupWithdrawal($category, $admin, $second->away_entry_id);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->assertDatabaseHas('cup_withdrawal_resolutions', ['game_match_id' => $third->id, 'kind' => 'double_withdrawal']);
        $this->assertDatabaseMissing('cup_withdrawal_resolutions', ['game_match_id' => $third->id, 'kind' => 'walkover']);
        $row = $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->assertSame($final->id, $row['source_game_match_id']);
        $this->assertDatabaseMissing('cup_withdrawal_resolutions', ['game_match_id' => $first->id, 'kind' => 'double_withdrawal']);
        $state = app(CupWithdrawalService::class)->availability($category->id)['progress'];
        $this->assertFalse($state['classification_complete']);
        $this->assertSame([1, 2], array_column($state['positions'], 'position'));
    }

    #[DataProvider('ordinaryResolutions')]
    public function test_pending_reports_block_until_ordinary_resolution_and_make_old_previews_stale(string $resolution): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $service = app(CupWithdrawalService::class);
        $original = $service->preview($category->id, $first->home_entry_id);
        $submitted = $this->cupResult($category, $first, $admin, 'submitted');
        $this->assertSame(['resolve_pending_report'], $service->preview($category->id, $first->home_entry_id)['blockers']);
        $this->assertSame('stale_preview', $this->failure(CupParticipationException::class, fn () => $service->confirm($category->id,
            $first->home_entry_id, $admin, 'Lesión', $original['digest']))->reason);
        $this->cupResult($category, $submitted, $admin, $resolution);
        $row = $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->assertSame($resolution === 'validated' ? 'final' : 'semifinal', $row['effective_stage']);
        $this->assertDatabaseCount('cup_withdrawal_resolutions', $resolution === 'validated' ? 0 : 1);
    }

    public function test_a_player_conflict_must_be_resolved_through_the_ordinary_writer(): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $reports = app(MatchResultReportService::class);
        $reports->submitReport($first, $first->homeEntry->player->user, 10, 4, confirmed: true);
        $reports->disputeResult($first, $first->awayEntry->player->user, 5, 10);
        $this->assertSame('under_review', $first->fresh()->status->value);
        $this->assertSame(['resolve_pending_report'], app(CupWithdrawalService::class)->preview($category->id, $first->away_entry_id)['blockers']);
        $this->cupResult($category, $first->fresh(), $admin, 'scheduled');
        $before = $this->cupDatabaseRows('match_result_reports');
        $this->confirmCupWithdrawal($category, $admin, $first->away_entry_id);
        $this->assertSame($before, $this->cupDatabaseRows('match_result_reports'));
        $this->assertSame('walkover', app(CupWithdrawalService::class)->availability($category->id)['progress']['semifinals'][0]['outcome']);
    }

    public function test_a_cup_place_does_not_add_points_or_played_matches_to_any_live_ranking(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $third, $admin);
        $rankings = fn (): array => [
            app(BuildCategoryRankingService::class)->build($category)->toJson(JSON_THROW_ON_ERROR),
            app(BuildChampionshipRankingService::class)->build($category->championship)->toJson(JSON_THROW_ON_ERROR),
            app(BuildSeasonRankingService::class)->build($category->championship->season)->toJson(JSON_THROW_ON_ERROR),
            app(BuildAllTimeRankingService::class)->build()->toJson(JSON_THROW_ON_ERROR),
        ];
        $before = $rankings();
        foreach ($before as $ranking) {
            $this->assertNotSame('[]', $ranking);
        }
        $this->confirmCupWithdrawal($category, $admin, $final->home_entry_id);
        $progress = app(CupWithdrawalService::class)->availability($category->id)['progress'];
        $this->assertTrue($progress['classification_complete']);
        $this->assertSame(['walkover', 'walkover', 'played', 'played'], array_column($progress['positions'], 'source'));
        $this->assertSame($before, $rankings());
    }

    public function test_a_validated_status_without_a_genuine_revision_does_not_seed_the_final(): void
    {
        [$category, , $first] = $this->accreditedCup();
        $first->update(['status' => 'validated', 'home_score' => 10, 'away_score' => 0, 'winner_entry_id' => $first->home_entry_id]);
        $this->failure(OfficialResultSourceIntegrityException::class, fn () => app(CupWithdrawalService::class)->availability($category->id));
        $this->assertDatabaseCount('cup_withdrawals', 0);
    }

    public static function ordinaryResolutions(): array
    {
        return [['validated'], ['scheduled']];
    }

    public function test_genuine_final_completes_participation_and_d10_only_replaces_an_intact_pair(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin);
        $semis = [$first->fresh()->getAttributes(), $second->fresh()->getAttributes()];
        $generate = app(GenerateCupService::class);
        $generate->generateFinalsFromAccreditedDraw($category);
        [$original] = $this->cupFixtures($category, 'final');
        $generate->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        $this->assertNotSame($original->id, $final->id);
        $this->assertSame($semis, [$first->fresh()->getAttributes(), $second->fresh()->getAttributes()]);
        $this->cupResult($category, $final, $admin);
        $service = app(CupWithdrawalService::class);
        $this->assertSame(['participation_complete'], $service->preview($category->id, $final->away_entry_id)['blockers']);
        $this->assertDatabaseCount('cup_withdrawals', 0);
        $this->failure(ScheduleGenerationException::class, fn () => $generate->generateFinalsFromAccreditedDraw($category));
    }

    public function test_partners_withdraw_the_whole_team_and_outside_players_are_rejected(): void
    {
        [$category, $admin, $first] = $this->accreditedCup(doubles: true);
        $affected = (int) $first->homeEntry->team->players->first()->id;
        $foreign = (int) $first->awayEntry->team->players->first()->id;
        $service = app(CupWithdrawalService::class);
        $this->assertSame(['affected_player_outside_entry'], $service->preview($category->id, $first->home_entry_id, $foreign)['blockers']);
        $row = $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id, $affected);
        $this->assertSame($affected, $row['affected_player_id']);
        $this->assertSame('approved', $first->homeEntry->fresh()->status);
        $this->assertSame($first->away_entry_id, $service->availability($category->id)['progress']['semifinals'][0]['winner_entry_id']);
    }

    public function test_direct_and_ancestral_guards_delegate_to_b4_history_and_archive_preserves_it(): void
    {
        [$category, $admin, $first, , $official] = $this->accreditedCup();
        $this->travelTo(now()->setDate(2027, 10, 1));
        $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->failure(InvalidArgumentException::class, fn () => app(GenerateCupService::class)->deleteCup($category));
        $this->failure(CupParticipationException::class, fn () => app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $official));
        foreach ([CompetitionDestructionScope::category($category->id), CompetitionDestructionScope::championship($category->championship_id),
            CompetitionDestructionScope::season($category->championship->season_id), CompetitionDestructionScope::cup($category->id)] as $scope) {
            $evidence = app(CompetitionDestructiveTransaction::class)->run(fn ($tx) => app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope));
            $this->assertSame(1, $evidence->protected['cup_withdrawals']);
            $this->assertSame(1, $evidence->protected['cup_withdrawal_resolutions']);
        }
        $archive = app(CategoryArchiveService::class);
        $before = $this->snapshot(['cup_withdrawals', 'cup_withdrawal_resolutions', 'game_matches']);
        $preview = $archive->preview($category, 'archived', $admin);
        $this->assertSame([], $preview['blockers']);
        $archive->confirm($category, 'archived', $admin, 'Archivo', $preview['digest']);
        $this->assertSame($before, $this->snapshot(array_keys($before)));
        $this->assertContains('archived_category', app(CupWithdrawalService::class)->availability($category->id)['blockers']);
    }

    public function test_non_accredited_cup_is_unavailable_and_an_inconsistent_accredited_draw_fails_closed(): void
    {
        $legacy = $this->createReadySinglesCup();
        $service = app(CupWithdrawalService::class);
        $this->assertSame(['no_accredited_draw'], $service->availability($legacy['category']->id)['blockers']);
        $this->assertTrue(app(EvaluateCupOfficializationReadinessService::class)->evaluate($legacy['category'])->isReady());

        [$category, , $first] = $this->accreditedCup();
        $first->update(['home_entry_id' => $first->away_entry_id]);
        $this->failure(OfficialResultSourceIntegrityException::class, fn () => $service->availability($category->id));
        $this->assertDatabaseCount('cup_withdrawals', 0);
    }

    public function test_ambient_root_is_rejected_without_consuming_the_callers_transaction(): void
    {
        [$category] = $this->accreditedCup();
        DB::beginTransaction();
        try {
            $failure = $this->failure(CompetitionTransactionFailureException::class, fn () => app(CupWithdrawalService::class)->availability($category->id));
            $this->assertSame('not_started', $failure->outcome);
            $this->assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
    }

    #[DataProvider('evidenceInserts')]
    public function test_fault_after_a_physical_insert_rolls_back_all_evidence_and_allows_exact_request(string $table): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $tables = ['cup_withdrawals', 'cup_withdrawal_resolutions', 'game_matches', 'rounds', 'game_match_result_revisions'];
        $before = $this->snapshot($tables);
        $service = app(CupWithdrawalService::class);
        $preview = $service->preview($category->id, $first->home_entry_id);
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterStatement = static function (string $sql) use ($table): void {
            if (str_starts_with($sql, 'insert into `'.$table.'`')) {
                throw new RuntimeException('Fallo controlado después de insertar la evidencia');
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $confirm = fn () => $service->confirm($category->id, $first->home_entry_id, $admin, 'Lesión', $preview['digest']);
        $failure = $this->failure(CompetitionTransactionFailureException::class, $confirm);
        $this->assertSame('rolled_back', $failure->outcome);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame($before, $this->snapshot($tables));
        $pdo->afterStatement = null;
        $confirm();
        $this->assertDatabaseCount('cup_withdrawal_resolutions', 1);
    }

    public static function evidenceInserts(): array
    {
        return [['cup_withdrawals'], ['cup_withdrawal_resolutions']];
    }

    public function test_commit_acknowledgment_loss_allows_only_the_exact_committed_request(): void
    {
        [$category, $admin, $first] = $this->accreditedCup();
        $service = app(CupWithdrawalService::class);
        $preview = $service->preview($category->id, $first->home_entry_id);
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterCommit = static fn () => throw new RuntimeException('Acuse COMMIT perdido de forma controlada');
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $confirm = fn () => $service->confirm($category->id, $first->home_entry_id, $admin, 'Lesión', $preview['digest']);
        $failure = $this->failure(CompetitionTransactionFailureException::class, $confirm);
        $this->assertSame('commit_uncertain', $failure->outcome);
        $this->assertSame([1, 1, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $original = $this->cupDatabaseRows('cup_withdrawals')[0];
        $resolutions = $this->cupDatabaseRows('cup_withdrawal_resolutions');
        $pdo->afterCommit = null;
        $this->assertSame($original, $confirm());
        $this->assertSame([$original], $this->cupDatabaseRows('cup_withdrawals'));
        $this->assertSame($resolutions, $this->cupDatabaseRows('cup_withdrawal_resolutions'));
    }

    public function test_generation_failure_after_writing_the_inherited_resolution_restores_both_rounds(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        $this->cupResult($category, $second, $admin);
        $before = $this->snapshot(['cup_withdrawals', 'cup_withdrawal_resolutions', 'rounds', 'game_matches', 'game_match_result_revisions']);
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterStatement = static function (string $sql): void {
            if (str_starts_with($sql, 'insert into `cup_withdrawal_resolutions`')) {
                throw new RuntimeException('Fallo controlado durante la generación de las fases posteriores');
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $generate = fn () => app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        $failure = $this->failure(CompetitionTransactionFailureException::class, $generate);
        $this->assertSame('rolled_back', $failure->outcome);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $this->snapshot(array_keys($before)));
        $pdo->afterStatement = null;
        $generate();
        $this->assertDatabaseCount('cup_withdrawal_resolutions', 2);
    }

    public function test_effective_ddl_and_physical_integrity(): void
    {
        foreach (CupWithdrawalEvidenceMigration::TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
            $create = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");
            $actual = preg_replace('/galotxas:g03-b4-2:[0-9a-f]{32}/', 'galotxas:g03-b4-2:TOKEN', $create['Create Table']);
            $this->assertSame(rtrim(file_get_contents(database_path("schema/cup-withdrawal/{$table}.effective.sql")), "\n"), $actual);
        }
        [$category, $admin, $first] = $this->accreditedCup();
        $withdrawal = $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
        foreach (CupWithdrawalEvidenceMigration::TABLES as $table) {
            $row = $this->cupDatabaseRows($table)[0];
            $id = $row['id'];
            unset($row['id']);
            $duplicate = $this->failure(QueryException::class, fn () => DB::table($table)->insert($row));
            $this->assertSame(1062, $duplicate->errorInfo[1]);
            $update = $this->failure(QueryException::class, fn () => DB::table($table)->where('id', $id)->update(['id' => $id]));
            $delete = $this->failure(QueryException::class, fn () => DB::table($table)->where('id', $id)->delete());
            $this->assertSame(['45000', '45000'], [$update->errorInfo[0], $delete->errorInfo[0]]);
        }
        $bad = ['game_match_id' => $first->id, 'first_withdrawal_id' => $withdrawal['id'], 'resolved_at' => now()];
        $this->assertSame(4025, $this->failure(QueryException::class, fn () => DB::table('cup_withdrawal_resolutions')
            ->insert([...$bad, 'kind' => 'double_withdrawal']))->errorInfo[1]);
        $this->assertSame(1451, $this->failure(QueryException::class, fn () => DB::table('game_matches')->where('id', $first->id)->delete())->errorInfo[1]);
        $migration = require database_path('migrations/'.CupWithdrawalEvidenceMigration::NAME.'.php');
        $this->expectException(\LogicException::class);
        $migration->down();
    }

    private function snapshot(array $tables): array
    {
        return array_combine($tables, array_map($this->cupDatabaseRows(...), $tables));
    }

    private function failure(string $class, Closure $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $failure) {
            $this->assertInstanceOf($class, $failure);

            return $failure;
        }

        $this->fail('Se esperaba '.$class);
    }
}
