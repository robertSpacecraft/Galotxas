<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Exceptions\CupParticipationException;
use App\Exceptions\InvalidOfficialResultActorException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\ScheduleGenerationException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryEntryService;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CupCompetition\CupDrawReader;
use App\Services\CupCompetition\CupDrawSourceV1;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\GenerateCupService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultLockService;
use App\Services\ReopenLeagueResultService;
use App\Services\ResultRevisionCanonicalJson as Json;
use App\Support\Migrations\CupDrawEvidenceMigration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

/** B4.1: Cup qualification and draw bound to the official League v2 version. */
class CupDrawFromOfficialLeagueTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_migration_installs_empty_immutable_tables_matching_the_effective_artifacts(): void
    {
        foreach (CupDrawEvidenceMigration::TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
            $create = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");
            $actual = preg_replace('/galotxas:g03-b4-1:[0-9a-f]{32}/', 'galotxas:g03-b4-1:TOKEN', $create['Create Table']);
            $this->assertSame(rtrim(file_get_contents(database_path("schema/cup-draw/{$table}.effective.sql")), "\n"), $actual);
        }
        $this->assertSame(4, DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
            ->whereIn('EVENT_OBJECT_TABLE', CupDrawEvidenceMigration::TABLES)->count());
        $migration = require database_path('migrations/2026_12_19_000000_create_cup_draw_evidence.php');
        $this->expectException(\LogicException::class);
        $migration->down();
    }

    public function test_checks_and_triggers_reject_invalid_or_mutated_evidence(): void
    {
        [$category, $entries, $league] = $this->officialLeague(4);
        $admin = $this->createActiveAdmin();
        $row = [
            'category_id' => $category->id, 'category_entry_id' => $entries[0]->id, 'affected_player_id' => null,
            'league_official_result_id' => $league->id, 'league_source_digest' => $league->source_digest, 'league_position' => 1,
            'actor_user_id' => $admin->id, 'actor_name_snapshot' => 'Ada', 'reason' => 'Motivo',
            'confirmed_digest' => str_repeat('a', 64), 'renounced_at' => now(),
        ];
        foreach ([['league_position' => 0], ['reason' => '   '], ['confirmed_digest' => 'X'], ['actor_name_snapshot' => ' ']] as $bad) {
            $this->assertRejected('cup_renunciations', array_replace($row, $bad), 4025);
        }
        $this->assertRejected('cup_renunciations', array_replace($row, ['category_entry_id' => 999999]), 1452);
        $id = DB::table('cup_renunciations')->insertGetId($row);
        $this->assertRejected('cup_renunciations', $row, 1062);
        $this->assertSignal(fn () => DB::table('cup_renunciations')->where('id', $id)->update(['reason' => 'Otro']));
        $this->assertSignal(fn () => DB::table('cup_renunciations')->where('id', $id)->delete());

        $draw = [
            'category_id' => $category->id, 'draw_sequence' => 1, 'league_official_result_id' => $league->id,
            'semifinal_round_id' => 1, 'source_schema' => 'cup-draw-v1', 'canonical_payload' => '{"schema":"cup-draw-v1"}',
            'payload_digest' => hash('sha256', '{"schema":"cup-draw-v1"}'), 'actor_user_id' => $admin->id,
            'actor_name_snapshot' => 'Ada', 'recorded_at' => now(),
        ];
        foreach ([['source_schema' => 'cup-source-v1'], ['payload_digest' => str_repeat('0', 64)], ['draw_sequence' => 0],
            ['canonical_payload' => '[]', 'payload_digest' => hash('sha256', '[]')]] as $bad) {
            $this->assertRejected('cup_draw_sources', array_replace($draw, $bad), 4025);
        }
        $drawId = DB::table('cup_draw_sources')->insertGetId($draw);
        $this->assertRejected('cup_draw_sources', array_replace($draw, ['semifinal_round_id' => 2]), 1062);
        $this->assertSignal(fn () => DB::table('cup_draw_sources')->where('id', $drawId)->update(['draw_sequence' => 2]));
        $this->assertSignal(fn () => DB::table('cup_draw_sources')->where('id', $drawId)->delete());
    }

    public function test_exactly_four_eligible_generate_one_versus_four_and_two_versus_three_bound_to_the_league_version(): void
    {
        [$category, $entries, $league] = $this->officialLeague(4);
        $leagueBefore = $this->leagueState($category);
        $admin = $this->createActiveAdmin();

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);

        $round = Round::query()->where('category_id', $category->id)->where('type', 'cup')->sole();
        $this->assertSame(['cup', 'semifinal'], [$round->phase, $round->stage]);
        $matches = GameMatch::query()->where('round_id', $round->id)->orderBy('id')->get();
        $this->assertSame([[$entries[0]->id, $entries[3]->id], [$entries[1]->id, $entries[2]->id]],
            $matches->map(fn ($match) => [$match->home_entry_id, $match->away_entry_id])->all());
        $draw = DB::table('cup_draw_sources')->sole();
        $payload = CupDrawSourceV1::decode($draw->canonical_payload);
        $this->assertSame(hash('sha256', $draw->canonical_payload), $draw->payload_digest);
        $this->assertSame([(int) $league->id, (int) $league->version, $league->source_digest],
            [$payload['league']['official_result_id'], $payload['league']['version'], $payload['league']['source_digest']]);
        $this->assertSame((int) $league->id, (int) $draw->league_official_result_id);
        $this->assertSame([1, (int) $round->id], [(int) $draw->draw_sequence, (int) $draw->semifinal_round_id]);
        $this->assertSame([1, 2, 3, 4], array_column($payload['selection'], 'league_position'));
        $this->assertSame($matches->modelKeys(), array_column($payload['semifinal']['fixtures'], 'id'));
        $this->assertSame('Ada Administradora', $draw->actor_name_snapshot);
        $this->assertSame($leagueBefore, $this->leagueState($category));
    }

    public function test_more_than_four_eligible_select_the_top_four_of_the_official_classification(): void
    {
        [$category, $entries] = $this->officialLeague(6);
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $this->createActiveAdmin());

        $payload = CupDrawSourceV1::decode(DB::table('cup_draw_sources')->value('canonical_payload'));
        $this->assertCount(6, $payload['classification']);
        $this->assertSame([$entries[0]->id, $entries[1]->id, $entries[2]->id, $entries[3]->id], array_column($payload['selection'], 'entry_id'));
    }

    public function test_insufficient_or_non_v2_source_cannot_produce_a_draw(): void
    {
        $admin = $this->createActiveAdmin();
        [$three] = $this->officialLeague(3);
        $this->assertGenerationRejected($three, $admin, 'Se necesitan al menos 4');

        $unofficial = $this->createReadySinglesLeague(4, instrumented: true)['category'];
        $this->assertGenerationRejected($unofficial, $admin, 'oficializa antes la Liga');

        $historical = $this->createReadySinglesLeague(4)['category'];
        $this->seedHistoricalLeagueResult($historical, $admin);
        $this->assertGenerationRejected($historical, $admin, 'evidencia v2');

        // Live entries drifting from the frozen League identity are not accredited.
        [$drifted, $entries] = $this->officialLeague(4);
        DB::table('category_entries')->where('id', $entries[2]->id)->update(['status' => 'pending']);
        $this->assertGenerationRejected($drifted, $admin, 'no es coherente');
        $this->assertDatabaseCount('cup_draw_sources', 0);
    }

    public function test_renunciation_preview_is_read_only_and_the_fifth_takes_the_vacant_place(): void
    {
        [$category, $entries, $league] = $this->officialLeague(5);
        $admin = $this->createActiveAdmin();
        $service = app(CupRenunciationService::class);
        $leagueBefore = $this->leagueState($category);

        $preview = $service->preview($category->id, $entries[1]->id);
        $this->assertTrue($preview['eligible']);
        $this->assertSame(2, $preview['league_position']);
        $this->assertSame([1, 2, 3, 4], array_column($preview['selection_before'], 'league_position'));
        $this->assertSame([1, 3, 4, 5], array_column($preview['selection_after'], 'league_position'));
        $this->assertSame([5, 4, true], [$preview['available_before'], $preview['available_after'], $preview['cup_possible_after']]);
        $this->assertDatabaseCount('cup_renunciations', 0);

        $stored = $service->confirm($category->id, $entries[1]->id, $admin, '  No puede asistir  ', $preview['digest']);
        $this->assertSame(['No puede asistir', 2, (int) $league->id, $league->source_digest],
            [$stored['reason'], (int) $stored['league_position'], (int) $stored['league_official_result_id'], $stored['league_source_digest']]);
        $this->assertSame('approved', $entries[1]->fresh()->status);
        $this->assertSame($leagueBefore, $this->leagueState($category));

        // Exact retry returns the original record; any difference fails closed.
        $retry = $service->confirm($category->id, $entries[1]->id, $admin, 'No puede asistir', $preview['digest']);
        $this->assertSame($stored['id'], $retry['id']);
        $this->assertDatabaseCount('cup_renunciations', 1);
        $this->assertRenunciationRejected(fn () => $service->confirm($category->id, $entries[1]->id, $admin, 'Otro motivo', $preview['digest']), 'retry_mismatch');

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $payload = CupDrawSourceV1::decode(DB::table('cup_draw_sources')->value('canonical_payload'));
        $this->assertSame([[1, 1], [2, 3], [3, 4], [4, 5]], array_map(fn ($row) => [$row['seed'], $row['league_position']], $payload['selection']));
        $this->assertSame(Json::encode([['id' => (int) $stored['id'], 'entry_id' => $entries[1]->id, 'affected_player_id' => null,
            'league_official_result_id' => (int) $league->id, 'league_position' => 2]]), Json::encode($payload['renunciations']));
        $semifinals = GameMatch::query()->orderBy('id')->get()->filter(fn ($match) => $match->round->type === 'cup')->values();
        $this->assertSame([[$entries[0]->id, $entries[4]->id], [$entries[2]->id, $entries[3]->id]],
            $semifinals->map(fn ($match) => [$match->home_entry_id, $match->away_entry_id])->all());

        // After the draw only a Cup withdrawal (B4.2) may apply.
        $after = $service->preview($category->id, $entries[3]->id);
        $this->assertContains('cup_draw_constituted', $after['blockers']);
        $this->assertRenunciationRejected(fn () => $service->confirm($category->id, $entries[3]->id, $admin, 'Tarde', $after['digest']), 'blocked');
    }

    public function test_successive_renunciations_use_the_next_positions_and_below_four_block_generation(): void
    {
        [$category, $entries] = $this->officialLeague(6);
        $admin = $this->createActiveAdmin();
        $service = app(CupRenunciationService::class);
        $first = $service->preview($category->id, $entries[0]->id);
        $second = $service->preview($category->id, $entries[3]->id);
        $service->confirm($category->id, $entries[0]->id, $admin, 'Lesión', $first['digest']);
        // A preview taken before another renunciation is stale.
        $this->assertRenunciationRejected(fn () => $service->confirm($category->id, $entries[3]->id, $admin, 'Viaje', $second['digest']), 'stale_preview');
        $second = $service->preview($category->id, $entries[3]->id);
        $this->assertSame([2, 3, 5, 6], array_column($second['selection_after'], 'league_position'));
        $service->confirm($category->id, $entries[3]->id, $admin, 'Viaje', $second['digest']);

        $third = $service->preview($category->id, $entries[5]->id);
        $this->assertTrue($third['eligible']);
        $this->assertFalse($third['cup_possible_after']);
        $this->assertNull($third['selection_after']);
        $service->confirm($category->id, $entries[5]->id, $admin, 'Trabajo', $third['digest']);
        $this->assertGenerationRejected($category, $admin, 'Se necesitan al menos 4');
        $this->assertDatabaseCount('rounds', Round::query()->where('type', 'league')->count());
    }

    public function test_renunciation_requires_an_eligible_entry_official_league_and_an_active_administrator(): void
    {
        [$category, $entries] = $this->officialLeague(4);
        $service = app(CupRenunciationService::class);
        $foreign = $this->createReadySinglesLeague(2)['entries'][0];
        $this->assertContains('entry_not_eligible', $service->preview($category->id, $foreign->id)['blockers']);
        $this->assertContains('affected_player_outside_entry', $service->preview($category->id, $entries[0]->id, $entries[1]->player_id)['blockers']);

        $preview = $service->preview($category->id, $entries[0]->id);
        $inactive = $this->createActiveAdmin(['active' => false]);
        $this->expectException(InvalidOfficialResultActorException::class);
        try {
            $service->confirm($category->id, $entries[0]->id, $inactive, 'Motivo', $preview['digest']);
        } finally {
            $this->assertDatabaseCount('cup_renunciations', 0);
            $unofficial = $this->createReadySinglesLeague(4, instrumented: true);
            $this->assertSame(['league_not_official'], array_values(array_diff(
                $service->preview($unofficial['category']->id, $unofficial['entries'][0]->id)['blockers'], ['entry_not_eligible'])));
        }
    }

    public function test_doubles_renunciation_of_one_member_removes_the_whole_pair_from_the_draw(): void
    {
        $fixture = $this->createReadyDoublesLeague(5, instrumented: true);
        $category = $fixture['category'];
        $admin = $this->createActiveAdmin();
        app(OfficializeLeagueResultService::class)->officialize($category, $admin);
        $entries = $fixture['entries']->values();
        $member = DB::table('team_members')->where('team_id', $entries[0]->team_id)->where('role_in_team', 'back')->value('player_id');
        $service = app(CupRenunciationService::class);
        $preview = $service->preview($category->id, $entries[0]->id, (int) $member);
        $this->assertTrue($preview['eligible']);
        $service->confirm($category->id, $entries[0]->id, $admin, 'Lesión del zaguero', $preview['digest'], (int) $member);

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $payload = CupDrawSourceV1::decode(DB::table('cup_draw_sources')->value('canonical_payload'));
        $this->assertSame('doubles', $payload['category']['modality']);
        $this->assertNotContains($entries[0]->id, array_column($payload['selection'], 'entry_id'));
        $this->assertSame((int) $member, $payload['renunciations'][0]['affected_player_id']);
        $this->assertSame(2, count($payload['participants'][0]['members']));
    }

    public function test_live_draw_blocks_league_reopen_until_an_intact_cup_is_deleted_and_the_draw_is_retained(): void
    {
        [$category, , $league] = $this->officialLeague(4);
        $admin = $this->createActiveAdmin();
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        try {
            app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $league);
            $this->fail('Reapertura aceptada con cuadro vivo');
        } catch (CupParticipationException $blocked) {
            $this->assertSame('league_reopen_cup_draw', $blocked->reason);
        }
        $this->assertSame('official', $league->fresh()->status->value);

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $this->assertSame([1, 2], DB::table('cup_draw_sources')->orderBy('id')->pluck('draw_sequence')->map(fn ($v) => (int) $v)->all());
        app(GenerateCupService::class)->deleteCup($category);
        $this->assertDatabaseCount('cup_draw_sources', 2);
        $reopened = app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $league);
        $this->assertSame('reopened', $reopened->status->value);
    }

    public function test_full_cycle_through_authorized_d09_reofficialization_and_regeneration_keeps_history(): void
    {
        [$category, $entries, $league] = $this->officialLeague(7);
        $admin = $this->createActiveAdmin();
        $renunciations = app(CupRenunciationService::class);
        $draws = fn (): array => app(CompetitionDestructiveTransaction::class)->run(fn () => app(CupDrawReader::class)->read($category->id));
        $renunciations->confirm($category->id, $entries[1]->id, $admin, 'Lesión', $renunciations->preview($category->id, $entries[1]->id)['digest']);

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $first = DB::table('cup_draw_sources')->sole();
        $this->assertSame([1, 3, 4, 5], array_column(CupDrawSourceV1::decode($first->canonical_payload)['selection'], 'league_position'));
        $this->assertSame([1, 0], [$draws()['current']['payload']['draw_sequence'], count($draws()['historical'])]);
        $this->assertReopenBlocked($category, $admin, $league);

        // Authorized D09 through the ordinary Blade route.
        $page = route('admin.categories.show', $category);
        $this->actingAs($admin)->from($page)->delete(route('admin.categories.delete-cup', $category))
            ->assertRedirect($page)->assertSessionHas('success', 'Copa eliminada correctamente.')->assertSessionMissing('error');
        $this->assertSame(0, Round::query()->where('category_id', $category->id)->where('type', 'cup')->count());
        $this->assertSame([(array) $first], DB::table('cup_draw_sources')->get()->map(fn ($row) => (array) $row)->all());
        $this->assertNull($draws()['current']);
        $this->assertSame([1], array_map(fn ($draw) => $draw['payload']['draw_sequence'], $draws()['historical']));

        // Historical evidence does not block the ordinary reopen.
        $this->assertSame('reopened', app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $league)->status->value);
        $second = app(OfficializeLeagueResultService::class)->officialize($category, $admin);
        $this->assertSame(2, (int) $second->version);
        $renunciations->confirm($category->id, $entries[0]->id, $admin, 'Viaje', $renunciations->preview($category->id, $entries[0]->id)['digest']);

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $rows = DB::table('cup_draw_sources')->orderBy('id')->get();
        $this->assertSame((array) $first, (array) $rows[0]);
        $payload = CupDrawSourceV1::decode($rows[1]->canonical_payload);
        $this->assertSame([2, (int) $second->id, 2, (int) $second->id], [(int) $rows[1]->draw_sequence, (int) $rows[1]->league_official_result_id,
            $payload['league']['version'], $payload['league']['official_result_id']]);
        $this->assertSame([3, 4, 5, 6], array_column($payload['selection'], 'league_position'));
        $this->assertSame([(int) $league->id, (int) $second->id], array_column($payload['renunciations'], 'league_official_result_id'));
        $this->assertNotSame($first->semifinal_round_id, $rows[1]->semifinal_round_id);
        $current = $draws();
        $this->assertSame([2, [1]], [$current['current']['payload']['draw_sequence'],
            array_map(fn ($draw) => $draw['payload']['draw_sequence'], $current['historical'])]);
        $this->assertReopenBlocked($category, $admin, $second);
        $this->assertSame(2, DB::table('cup_renunciations')->count());
    }

    #[DataProvider('ambiguousDraws')]
    public function test_draw_reader_fails_closed_on_ambiguous_current_or_historical_evidence(string $scenario): void
    {
        [$category, , $league] = $this->officialLeague(4);
        $admin = $this->createActiveAdmin();
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $draw = DB::table('cup_draw_sources')->sole();
        $payload = CupDrawSourceV1::decode($draw->canonical_payload);
        $insert = function (array $payload, int $roundColumn) use ($draw): void {
            $bytes = Json::encode($payload);
            DB::table('cup_draw_sources')->insert(array_replace((array) $draw, ['id' => null, 'draw_sequence' => $payload['draw_sequence'],
                'semifinal_round_id' => $roundColumn, 'canonical_payload' => $bytes, 'payload_digest' => hash('sha256', $bytes)]));
        };
        match ($scenario) {
            // A current draw that is not the last sequence.
            'current-not-last' => $insert(array_replace_recursive($payload, ['draw_sequence' => 2, 'semifinal' => ['round_id' => 999001]]), 999001),
            // Columns that do not restate the canonical payload.
            'column-mismatch' => $insert(array_replace_recursive($payload, ['draw_sequence' => 2, 'semifinal' => ['round_id' => 999002]]), 999003),
            // A sequence gap.
            'sequence-gap' => $insert(array_replace_recursive($payload, ['draw_sequence' => 3, 'semifinal' => ['round_id' => 999004]]), 999004),
            // The current round no longer holds exactly the frozen fixtures.
            'fixture-drift' => DB::table('game_matches')->where('id', $payload['semifinal']['fixtures'][0]['id'])
                ->update(['away_entry_id' => $payload['semifinal']['fixtures'][1]['away_entry_id']]),
        };
        $count = DB::table('cup_draw_sources')->count();

        foreach ([fn () => app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $league),
            fn () => app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin)] as $operation) {
            try {
                $operation();
                $this->fail('Ambiguous Cup draw evidence accepted');
            } catch (OfficialResultSourceIntegrityException $failure) {
                $this->assertStringContainsString('cuadro de Copa', $failure->getMessage());
            }
        }
        $this->assertSame('official', $league->fresh()->status->value);
        $this->assertSame($count, DB::table('cup_draw_sources')->count());
        $this->assertSame(1, Round::query()->where('category_id', $category->id)->where('type', 'cup')->count());
    }

    public static function ambiguousDraws(): array
    {
        return array_combine($names = ['current-not-last', 'column-mismatch', 'sequence-gap', 'fixture-drift'], array_map(fn ($name) => [$name], $names));
    }

    public function test_v1_cup_from_the_live_ranking_keeps_its_behaviour_and_never_creates_draw_evidence(): void
    {
        [$category, , $league] = $this->officialLeague(4);
        $admin = $this->createActiveAdmin();
        app(GenerateCupService::class)->generateSemifinals($category);

        $this->assertDatabaseCount('cup_draw_sources', 0);
        $this->assertSame(1, Round::query()->where('category_id', $category->id)->where('type', 'cup')->count());
        $this->assertSame('reopened', app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $league)->status->value);
    }

    public function test_renunciation_survives_league_reopening_and_the_draw_binds_the_new_version(): void
    {
        [$category, $entries, $league] = $this->officialLeague(5);
        $admin = $this->createActiveAdmin();
        $service = app(CupRenunciationService::class);
        $service->confirm($category->id, $entries[0]->id, $admin, 'Renuncia', $service->preview($category->id, $entries[0]->id)['digest']);
        app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Revisión', $league);
        $this->assertGenerationRejected($category, $admin, 'oficializa antes la Liga');
        $second = app(OfficializeLeagueResultService::class)->officialize($category, $admin);

        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
        $payload = CupDrawSourceV1::decode(DB::table('cup_draw_sources')->value('canonical_payload'));
        $this->assertSame([(int) $second->id, 2], [$payload['league']['official_result_id'], $payload['league']['version']]);
        $this->assertSame((int) $league->id, $payload['renunciations'][0]['league_official_result_id']);
        $this->assertSame([2, 3, 4, 5], array_column($payload['selection'], 'league_position'));
    }

    public function test_cup_evidence_protects_containers_and_renounced_entries_but_not_intact_cup_replacement(): void
    {
        [$category, $entries, $league] = $this->officialLeague(5);
        $admin = $this->createActiveAdmin();
        $service = app(CupRenunciationService::class);
        $service->confirm($category->id, $entries[4]->id, $admin, 'Renuncia', $service->preview($category->id, $entries[4]->id)['digest']);
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);

        $container = $this->evidence(CompetitionDestructionScope::category($category->id));
        $this->assertSame(1, $container->protected['cup_renunciations']);
        $this->assertSame(1, $container->protected['cup_draws']);
        $this->assertArrayHasKey('cup_draw_sources', $container->entityScopes);
        // Ancestral containers (D03–D06) protect the same evidence.
        foreach ([CompetitionDestructionScope::championship($category->championship_id),
            CompetitionDestructionScope::season($category->championship->season_id)] as $ancestor) {
            $evidence = $this->evidence($ancestor);
            $this->assertSame([1, 1], [$evidence->protected['cup_renunciations'], $evidence->protected['cup_draws']]);
        }
        // Replacement scopes (D07–D10) neither count nor destroy it.
        foreach ([CompetitionDestructionScope::cup($category->id), CompetitionDestructionScope::finals($category->id),
            CompetitionDestructionScope::league($category->championship_id)] as $replacement) {
            $evidence = $this->evidence($replacement);
            $this->assertArrayNotHasKey('cup_draws', $evidence->protected);
            $this->assertArrayNotHasKey('cup_renunciations', $evidence->protected);
        }

        app(GenerateCupService::class)->deleteCup($category);
        app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Revisión', $league);
        $this->expectException(CompetitiveHistoryDeletionBlockedException::class);
        DB::transaction(function () use ($category, $entries): void {
            $lock = app(OfficialResultLockService::class)->lockCategoryAndCurrentOfficialResults($category);
            app(CategoryEntryService::class)->deleteForPlayer($lock, $entries[4]->player_id);
        });
    }

    public function test_renunciation_refuses_an_ambient_transaction_without_consuming_caller_work(): void
    {
        [$category, $entries] = $this->officialLeague(4);
        DB::beginTransaction();
        try {
            $category->update(['name' => 'Caller-owned change']);
            try {
                app(CupRenunciationService::class)->preview($category->id, $entries[0]->id);
                $this->fail('Ambient root accepted');
            } catch (CompetitionTransactionFailureException $failure) {
                $this->assertSame('not_started', $failure->outcome);
            }
            $this->assertSame('Caller-owned change', $category->fresh()->name);
        } finally {
            DB::rollBack();
        }
    }

    public function test_draw_source_verification_rejects_any_altered_selection_or_pairing(): void
    {
        [$category] = $this->officialLeague(5);
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $this->createActiveAdmin());
        $payload = CupDrawSourceV1::decode(DB::table('cup_draw_sources')->value('canonical_payload'));
        foreach ([
            fn (array $p) => array_replace($p, ['selection' => array_reverse($p['selection'])]),
            fn (array $p) => array_replace_recursive($p, ['semifinal' => ['fixtures' => [0 => ['away_entry_id' => $p['selection'][2]['entry_id']]]]]),
            fn (array $p) => array_replace($p, ['classification' => array_slice($p['classification'], 0, 3)]),
            fn (array $p) => array_replace($p, ['renunciations' => [['id' => 1, 'entry_id' => $p['selection'][0]['entry_id'],
                'affected_player_id' => null, 'league_official_result_id' => 1, 'league_position' => 1]]]),
        ] as $alter) {
            try {
                CupDrawSourceV1::verify($alter($payload));
                $this->fail('Altered draw accepted');
            } catch (OfficialResultSourceIntegrityException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return array{0: Category, 1: \Illuminate\Support\Collection, 2: CategoryOfficialResult} */
    private function officialLeague(int $entries): array
    {
        $fixture = $this->createReadySinglesLeague($entries, instrumented: true);
        $league = app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $this->createActiveAdmin());
        app(VerifyLeagueOfficialResult::class)->verify($league->id, LeagueOfficialSourceV2::SCHEMA);

        return [$fixture['category']->fresh(), $fixture['entries']->sortBy('id')->values(), $league->fresh()];
    }

    private function leagueState(Category $category): array
    {
        $ids = DB::table('category_official_results')->where('category_id', $category->id)->where('competition_part', 'league')->pluck('id');
        $state = ['entries' => DB::table('category_entries')->where('category_id', $category->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()];
        foreach (['category_official_results' => 'id', 'category_official_result_sources' => 'official_result_id',
            'category_official_result_participants' => 'official_result_id', 'category_official_league_rows' => 'official_result_id',
            'category_official_result_match_snapshots' => 'official_result_id'] as $table => $column) {
            $state[$table] = DB::table($table)->whereIn($column, $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }
        $state['league_matches'] = DB::table('game_matches')->join('rounds', 'rounds.id', '=', 'game_matches.round_id')
            ->where('rounds.category_id', $category->id)->where('rounds.type', 'league')->orderBy('game_matches.id')
            ->get(['game_matches.*'])->map(fn ($r) => (array) $r)->all();
        $state['revisions'] = DB::table('game_match_result_revisions')->where('category_id', $category->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $state['manifests'] = DB::table('league_generation_manifests')->where('category_id', $category->id)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        return $state;
    }

    private function evidence(CompetitionDestructionScope $scope): \App\Services\CompetitionHistory\CompetitiveHistoryEvidence
    {
        return app(CompetitionDestructiveTransaction::class)->run(fn (CompetitionTransactionContext $tx) => app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope));
    }

    private function assertReopenBlocked(Category $category, User $admin, CategoryOfficialResult $league): void
    {
        try {
            app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Corrección', $league);
            $this->fail('Reapertura aceptada con cuadro vigente');
        } catch (CupParticipationException $blocked) {
            $this->assertSame('league_reopen_cup_draw', $blocked->reason);
        }
        $this->assertSame('official', $league->fresh()->status->value);
    }

    private function assertGenerationRejected(Category $category, User $admin, string $message): void
    {
        try {
            app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
            $this->fail('Generation accepted');
        } catch (ScheduleGenerationException $rejected) {
            $this->assertStringContainsString($message, $rejected->getMessage());
        }
        $this->assertSame(0, Round::query()->where('category_id', $category->id)->where('type', 'cup')->count());
    }

    private function assertRenunciationRejected(\Closure $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Renunciation accepted');
        } catch (CupParticipationException $rejected) {
            $this->assertSame($reason, $rejected->reason, $rejected->getMessage());
        }
    }

    private function assertRejected(string $table, array $row, int $code): void
    {
        try {
            DB::table($table)->insert($row);
            $this->fail('Row accepted');
        } catch (QueryException $rejected) {
            $this->assertSame($code, $rejected->errorInfo[1], $rejected->getMessage());
        }
    }

    private function assertSignal(\Closure $operation): void
    {
        try {
            $operation();
            $this->fail('Mutation accepted');
        } catch (QueryException $rejected) {
            $this->assertSame('45000', $rejected->errorInfo[0]);
        }
    }
}
