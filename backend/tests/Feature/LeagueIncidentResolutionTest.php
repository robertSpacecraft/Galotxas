<?php

namespace Tests\Feature;

use App\Exceptions\LeagueIncidentResolutionException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\Ranking\BuildAllTimeRankingService;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\Ranking\BuildSeasonRankingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;

/**
 * G0.4: audited incident closure, Blade League withdrawal and its presentation.
 */
final class LeagueIncidentResolutionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private const REASON = 'Lesión de rodilla confidencial';

    public function test_blade_resolves_both_incidents_then_withdraws_officializes_v2_and_generates_cup(): void
    {
        $f = $this->singlesWithIncidents();
        [$category, $admin, $retired, $orphan, $requested, $other] = [$f['category'], $f['admin'], $f['retired'], $f['orphan'], $f['requested'], $f['other']];
        $evidenceBefore = $this->evidenceRows();
        $otherBefore = $other->fresh()->getRawOriginal();
        $broad = fn (): array => [
            app(BuildSeasonRankingService::class)->build($category->championship->season)->toJson(JSON_THROW_ON_ERROR),
            app(BuildAllTimeRankingService::class)->build()->toJson(JSON_THROW_ON_ERROR),
        ];
        $broadBefore = $broad();
        $this->actingAs($admin);

        $this->get(route('admin.categories.league-withdrawals.index', $category))->assertOk()->assertSee('Previsualizar retirada')->assertDontSee('Registrar retirada');
        $blocked = $this->withdrawalPreview($category, $retired->id);
        $this->assertFalse($blocked['eligible']);
        $this->assertSame([$orphan->id => 'unresolved_reports', $requested->id => 'pending_reschedule'],
            array_column($blocked['blocked'], 'reason', 'id'));
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->withdrawalForm($retired->id, $blocked))
            ->assertSessionHas('error');
        $this->assertDatabaseCount('category_entry_withdrawals', 0);

        // Reports: complete set, digest, exact retry and a discordant retry.
        $reports = $this->incidentPreview($category, $orphan->id, 'result_report');
        $this->assertTrue($reports['eligible']);
        $form = fn (array $ids, string $digest, string $reason = 'Reporte huérfano tras volver a programar') => [
            'match_id' => $orphan->id, 'type' => 'result_report', 'digest' => $digest, 'evidence_ids' => $ids, 'reason' => $reason,
        ];
        $confirm = route('admin.categories.league-incidents.confirm', $category);
        $this->post($confirm, $form([$reports['open_ids'][0] + 999], $reports['digest']))->assertSessionHas('error');
        $this->post($confirm, $form($reports['open_ids'], str_repeat('0', 64)))->assertSessionHas('error');
        $this->post($confirm, $form($reports['open_ids'], $reports['digest'], ' '))->assertSessionHasErrors('reason');
        $this->assertDatabaseCount('league_incident_resolutions', 0);
        $this->post($confirm, $form($reports['open_ids'], $reports['digest']))->assertSessionHas('success');
        $this->post($confirm, $form($reports['open_ids'], $reports['digest']))->assertSessionHas('success');
        $this->post($confirm, $form($reports['open_ids'], $reports['digest'], 'Otro motivo'))->assertSessionHas('error');
        $row = DB::table('league_incident_resolutions')->sole();
        $this->assertSame([$admin->id, 'result_report', $reports['open_ids'][0], 'Reporte huérfano tras volver a programar'],
            [(int) $row->actor_user_id, $row->evidence_type, (int) $row->result_report_id, $row->reason]);
        $this->assertSame((int) DB::table('game_match_result_revisions')->where('game_match_id', $orphan->id)->max('revision_sequence'), (int) $row->revision_sequence);
        $this->assertStringNotContainsString('Comentario privado', $row->evidence_payload);
        $this->assertSame(hash('sha256', $row->evidence_payload), $row->evidence_digest);

        // Closed reports are neither confirmable nor reusable by the players.
        $this->assertRejected(MatchResultReportService::CLOSED_MESSAGE, fn () => app(MatchResultReportService::class)
            ->submitReport($orphan->fresh(), $orphan->awayEntry->player->user, null, null, null, confirmOpposite: true));
        $this->assertRejected(MatchResultReportService::CLOSED_MESSAGE, fn () => app(MatchResultReportService::class)
            ->submitReport($orphan->fresh(), $orphan->awayEntry->player->user, 10, 3));

        // Request: closed without changing the match and never confirmable afterwards.
        $request = $this->incidentPreview($category, $requested->id, 'reschedule_request');
        $this->post($confirm, ['match_id' => $requested->id, 'type' => 'reschedule_request', 'digest' => $request['digest'],
            'evidence_ids' => $request['open_ids'], 'reason' => 'Solicitud sin respuesta'])->assertSessionHas('success');
        $this->assertRejected(MatchRescheduleRequestService::CLOSED_MESSAGE, fn () => app(MatchRescheduleRequestService::class)
            ->confirmRequest($requested->fresh(), $requested->homeEntry->player->user));
        $this->assertSame($evidenceBefore, $this->evidenceRows(), 'La evidencia original no se modifica.');

        // Withdrawal: collective declaration, stale preview and exact retry.
        $preview = $this->withdrawalPreview($category, $retired->id);
        $this->assertTrue($preview['eligible']);
        $notPlayed = array_column($preview['proposed_not_played'], 'id');
        $this->assertContains($orphan->id, $notPlayed);
        $this->assertContains($requested->id, $notPlayed);
        $withdrawalConfirm = route('admin.categories.league-withdrawals.confirm', $category);
        $this->post($withdrawalConfirm, array_diff_key($this->withdrawalForm($retired->id, $preview), ['confirm_all_not_played' => 1]))
            ->assertSessionHasErrors('confirm_all_not_played');
        $this->post($withdrawalConfirm, ['digest' => str_repeat('a', 64)] + $this->withdrawalForm($retired->id, $preview))->assertSessionHas('error');
        $this->assertDatabaseCount('category_entry_withdrawals', 0);
        $this->post($withdrawalConfirm, $this->withdrawalForm($retired->id, $preview))->assertSessionHas('success');
        $this->post($withdrawalConfirm, $this->withdrawalForm($retired->id, $preview))->assertSessionHas('success');
        $this->assertDatabaseCount('category_entry_withdrawals', 1);
        $this->assertSame('withdrawn', $retired->fresh()->status);
        $this->assertSame($broadBefore, $broad(), 'Temporada y general conservan los resultados genuinos.');
        $this->assertNotContains($retired->id, app(BuildCategoryRankingService::class)->build($category)->pluck('entry_id')->all());
        $this->get(route('admin.categories.league-withdrawals.index', $category))->assertOk()->assertSee('Retirado')->assertSee(self::REASON);
        $this->get(route('admin.categories.show', $category))->assertOk()->assertSee('No se disputará · Retirada')->assertSee('Protegido por retirada');

        // A pending request on a validated fixture blocks officialization until it is closed without touching the result.
        $this->post(route('admin.categories.official-results.league.officialize', $category));
        $this->assertSame(0, $category->officialResults()->count());
        $closing = $this->incidentPreview($category, $other->id, 'reschedule_request');
        $this->assertTrue($closing['eligible']);
        $this->post($confirm, ['match_id' => $other->id, 'type' => 'reschedule_request', 'digest' => $closing['digest'],
            'evidence_ids' => $closing['open_ids'], 'reason' => 'Partido ya disputado'])->assertSessionHas('success');
        $this->assertSame($otherBefore, $other->fresh()->getRawOriginal());

        $this->post(route('admin.categories.official-results.league.officialize', $category))->assertSessionHas('success');
        $result = $category->officialResults()->league()->official()->sole();
        $payload = app(VerifyLeagueOfficialResult::class)->verify($result->id, LeagueOfficialSourceV2::SCHEMA)['payload'];
        $fixtures = collect($payload['fixtures'])->keyBy('id');
        $this->assertSame('not_played', $fixtures[$orphan->id]['outcome']);
        $this->assertSame($reports['open_ids'], array_column(array_column($fixtures[$orphan->id]['incident_resolutions'], 'evidence'), 'id'));
        $this->assertCount(1, $fixtures[$requested->id]['incident_resolutions']);
        $this->assertCount(1, $fixtures[$other->id]['incident_resolutions']);
        $this->assertSame($otherBefore['home_score'], $fixtures[$other->id]['state']['home_score'], 'El cierre no altera el resultado validado.');
        $this->assertFalse(array_column($payload['participants'], 'eligible', 'id')[$retired->id]);

        // A later resolution cannot exist on the official League: the issued version stays as it was.
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('success');
        $this->assertNotContains($retired->id, GameMatch::query()->whereHas('round', fn ($q) => $q->where('category_id', $category->id)->where('type', 'cup'))
            ->get()->flatMap(fn ($match) => [$match->home_entry_id, $match->away_entry_id])->all());

        // Public presentation: withdrawal state from the backend, no motive, actor or internal evidence.
        $this->publish($category);
        auth()->logout();
        $schedule = $this->getJson("/api/v1/categories/{$category->id}/schedule")->assertOk()
            ->assertDontSee(self::REASON)->assertDontSee('Reporte huérfano')->assertDontSee('Comentario privado');
        $match = collect($schedule->json('data'))->flatMap(fn (array $round) => $round['matches'])->firstWhere('id', $orphan->id);
        $this->assertSame('not_played', $match['league_withdrawal']['outcome']);
        $this->assertSame($orphan->home_entry_id === $retired->id ? 'home' : 'away', $match['league_withdrawal']['withdrawn_side']);
        $this->assertTrue($match['league_withdrawal']['upcoming']);
        $this->assertNull($match['home_score']);
        $side = $match['league_withdrawal']['withdrawn_side'].'_entry';
        $this->assertTrue($match[$side]['withdrawn']);
        $this->assertNotEmpty($match[$side]['public_display_name']);
        $this->getJson("/api/v1/matches/{$orphan->id}")->assertOk()->assertJsonPath('data.league_withdrawal.outcome', 'not_played')
            ->assertDontSee(self::REASON);
        $this->getJson("/api/v1/categories/{$category->id}/official-results")->assertOk()->assertDontSee(self::REASON)
            ->assertDontSee('Partido ya disputado');
    }

    public function test_closing_a_request_keeps_genuine_reports_and_reopening_by_players_is_refused(): void
    {
        $f = $this->singlesWithIncidents();
        $this->actingAs($f['admin']);
        $request = $this->incidentPreview($f['category'], $f['requested']->id, 'reschedule_request');
        $this->post(route('admin.categories.league-incidents.confirm', $f['category']), ['match_id' => $f['requested']->id,
            'type' => 'reschedule_request', 'digest' => $request['digest'], 'evidence_ids' => $request['open_ids'], 'reason' => 'Sin acuerdo'])
            ->assertSessionHas('success');
        $match = $f['requested']->fresh();
        $home = $match->homeEntry->player->user;
        $away = $match->awayEntry->player->user;
        $this->assertRejected(MatchRescheduleRequestService::CLOSED_MESSAGE, fn () => app(MatchRescheduleRequestService::class)
            ->submitRequest($match, $home, '2027-08-21', '18:00', $match->venue_id));
        $this->assertRejected(MatchRescheduleRequestService::CLOSED_MESSAGE, fn () => app(MatchRescheduleRequestService::class)
            ->submitRequest($match, $away, '2027-08-21', '18:00', $match->venue_id));
        // The closure is of the incident, not of the fixture: a genuine result is still reportable.
        app(MatchResultReportService::class)->submitReport($match, $home, 10, 6);
        app(MatchResultReportService::class)->submitReport($match->fresh(), $away, null, null, null, confirmOpposite: true);
        $this->assertSame('validated', $match->fresh()->status->value);
    }

    public function test_incident_guards_reject_ordinary_routes_validated_results_archive_and_foreign_matches(): void
    {
        $f = $this->singlesWithIncidents();
        [$category, $admin] = [$f['category'], $f['admin']];
        $this->actingAs($admin);
        $submitted = $this->ownMatches($f)->first(fn ($match) => $match->status->value === 'scheduled' && ! in_array($match->id, [$f['orphan']->id, $f['requested']->id], true));
        app(MatchResultReportService::class)->submitReport($submitted, $submitted->homeEntry->player->user, 10, 2);
        $this->assertContains('ordinary_result_route', $this->incidentPreview($category, $submitted->id, 'result_report')['blockers']);
        $this->assertContains('reports_resolved_by_result', $this->incidentPreview($category, $f['other']->id, 'result_report')['blockers']);
        $this->assertContains('no_open_evidence', $this->incidentPreview($category, $f['orphan']->id, 'reschedule_request')['blockers']);

        $foreign = $this->createReadySinglesLeague(4, instrumented: true, completed: false);
        $this->post(route('admin.categories.league-incidents.preview', $category), ['match_id' => $foreign['matches']->first()->id, 'type' => 'result_report'])
            ->assertNotFound();
        $preview = $this->incidentPreview($category, $f['orphan']->id, 'result_report');
        $this->post(route('admin.categories.league-incidents.confirm', $foreign['category']), ['match_id' => $f['orphan']->id, 'type' => 'result_report',
            'digest' => $preview['digest'], 'evidence_ids' => $preview['open_ids'], 'reason' => 'Ajena'])->assertNotFound();

        DB::table('categories')->where('id', $category->id)->update(['archived_at' => now()]);
        $this->assertContains('archived_category', $this->incidentPreview($category, $f['orphan']->id, 'result_report')['blockers']);
        $this->post(route('admin.categories.league-incidents.confirm', $category), ['match_id' => $f['orphan']->id, 'type' => 'result_report',
            'digest' => $preview['digest'], 'evidence_ids' => $preview['open_ids'], 'reason' => 'Archivada'])->assertSessionHas('error');
        $this->assertDatabaseCount('league_incident_resolutions', 0);
    }

    public function test_live_resolutions_must_cover_exactly_their_evidence(): void
    {
        $f = $this->singlesWithIncidents();
        $this->actingAs($f['admin']);
        $preview = $this->incidentPreview($f['category'], $f['orphan']->id, 'result_report');
        $this->post(route('admin.categories.league-incidents.confirm', $f['category']), ['match_id' => $f['orphan']->id, 'type' => 'result_report',
            'digest' => $preview['digest'], 'evidence_ids' => $preview['open_ids'], 'reason' => 'Huérfano'])->assertSessionHas('success');
        $reasons = fn (): array => array_column($this->withdrawalPreview($f['category'], $f['retired']->id)['blocked'], 'reason', 'id');
        $this->assertArrayNotHasKey($f['orphan']->id, $reasons());

        // A discordant live copy (evidence changed after closure) is never accepted as coverage.
        DB::unprepared('DROP TRIGGER league_incident_resolutions_no_update');
        try {
            DB::table('league_incident_resolutions')->update(['evidence_payload' => str_replace('"home_score":10', '"home_score":9',
                DB::table('league_incident_resolutions')->value('evidence_payload'))]);
            $this->assertSame('inconsistent_incident_resolution', $reasons()[$f['orphan']->id]);
            DB::table('league_incident_resolutions')->update(['game_match_id' => $f['requested']->id]);
            $this->assertArrayHasKey($f['orphan']->id, $reasons());
        } finally {
            $this->restoreImmutability();
        }
    }

    public function test_resolution_rows_are_immutable_protected_by_foreign_keys_and_e6(): void
    {
        $f = $this->singlesWithIncidents();
        $this->actingAs($f['admin']);
        $preview = $this->incidentPreview($f['category'], $f['orphan']->id, 'result_report');
        $this->post(route('admin.categories.league-incidents.confirm', $f['category']), ['match_id' => $f['orphan']->id, 'type' => 'result_report',
            'digest' => $preview['digest'], 'evidence_ids' => $preview['open_ids'], 'reason' => 'Huérfano'])->assertSessionHas('success');
        foreach ([fn () => DB::table('league_incident_resolutions')->update(['reason' => 'otro']),
            fn () => DB::table('league_incident_resolutions')->delete()] as $write) {
            try {
                $write();
                $this->fail('La resolución debía ser inmutable.');
            } catch (QueryException $exception) {
                $this->assertSame('45000', $exception->errorInfo[0]);
            }
        }
        try {
            DB::table('match_result_reports')->where('id', $preview['open_ids'][0])->delete();
            $this->fail('El reporte resuelto debía conservarse.');
        } catch (QueryException $exception) {
            $this->assertContains((int) $exception->errorInfo[1], [1451, 1644]);
        }
        $this->delete(route('admin.categories.destroy', $f['category']));
        $this->assertDatabaseHas('categories', ['id' => $f['category']->id]);
        $this->assertDatabaseCount('league_incident_resolutions', 1);
    }

    public function test_a_fault_after_the_first_of_several_resolutions_rolls_back_the_operation_and_keeps_prior_evidence(): void
    {
        [$f, $match, $service] = $this->twoOrphanReports();
        $preview = $service->preview($f['category']->id, $match->id, 'result_report');
        $this->assertCount(2, $preview['open_ids']);
        $before = $this->incidentTables();
        $this->assertCount(1, $before['league_incident_resolutions']);
        $pdo = new ScheduleMutationFaultPdo;
        $inserts = 0;
        $pdo->afterStatement = static function (string $sql) use (&$inserts): void {
            if (str_starts_with($sql, 'insert into `league_incident_resolutions`') && ++$inserts === 1) {
                throw new RuntimeException('Fallo controlado tras la primera resolución');
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $resolve = fn (): array => $service->resolve($f['category']->id, $match->id, 'result_report', $f['admin'], 'Sin acta', $preview['digest'], $preview['open_ids']);
        try {
            $resolve();
            $this->fail('La resolución debía fallar.');
        } catch (QueryException $exception) {
            // Laravel wraps the injected fault of the statement; nothing maps it to a conflict.
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertSame('Fallo controlado tras la primera resolución', $exception->getPrevious()->getMessage());
        }
        $this->assertSame(1, $inserts);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->incidentTables());
        $this->assertSame($preview['digest'], $service->preview($f['category']->id, $match->id, 'result_report')['digest']);

        $pdo->afterStatement = null;
        $rows = $resolve();
        $this->assertSame($preview['open_ids'], array_column($rows, 'result_report_id'));
        $this->assertCount(1, array_unique(array_column($rows, 'operation_id')));
        $after = $this->incidentTables();
        $this->assertCount(3, $after['league_incident_resolutions']);
        $this->assertSame($before['league_incident_resolutions'][0], $after['league_incident_resolutions'][0]);
        foreach (['match_result_reports', 'match_reschedule_requests', 'game_matches', 'game_match_result_revisions'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
    }

    public function test_a_lost_commit_acknowledgment_propagates_uncertainty_and_only_the_exact_retry_returns_the_committed_rows(): void
    {
        [$f, $match, $service] = $this->twoOrphanReports();
        $preview = $service->preview($f['category']->id, $match->id, 'result_report');
        $before = $this->incidentTables();
        $pdo = new ScheduleMutationFaultPdo;
        $lost = new RuntimeException('Acuse COMMIT perdido de forma controlada');
        $pdo->afterCommit = static fn () => throw $lost;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $resolve = fn (string $reason = 'Sin acta'): array => $service->resolve($f['category']->id, $match->id, 'result_report', $f['admin'],
            $reason, $preview['digest'], $preview['open_ids']);
        try {
            $resolve();
            $this->fail('El acuse perdido debía propagarse.');
        } catch (RuntimeException $exception) {
            // Neither a conflict, a rejection nor a confirmed rollback: the original uncertainty.
            $this->assertSame($lost, $exception);
        }
        $this->assertSame([1, 1, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, DB::transactionLevel());
        $pdo->afterCommit = null;

        $committed = $this->incidentTables();
        $written = array_slice($committed['league_incident_resolutions'], 1);
        $this->assertSame($preview['open_ids'], array_map('intval', array_column($written, 'result_report_id')));
        $this->assertCount(1, array_unique(array_column($written, 'operation_id')));
        foreach (['match_result_reports', 'match_reschedule_requests', 'game_matches', 'game_match_result_revisions'] as $table) {
            $this->assertSame($before[$table], $committed[$table], $table);
        }

        $retry = $resolve();
        $this->assertSame(array_column($written, 'id'), array_column($retry, 'id'));
        $this->assertSame([2, 2, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($committed, $this->incidentTables());
        try {
            $resolve('Otro motivo');
            $this->fail('Un reintento discordante debía rechazarse.');
        } catch (LeagueIncidentResolutionException $exception) {
            $this->assertSame('La evidencia ya fue resuelta por otra operación.', $exception->getMessage());
        }
        $this->assertSame($committed, $this->incidentTables());
        $this->assertContains('no_open_evidence', $service->preview($f['category']->id, $match->id, 'result_report')['blockers']);
    }

    public function test_doubles_withdrawal_through_blade_requires_special_attestation_and_keeps_the_pair(): void
    {
        $f = $this->doublesLeague();
        [$category, $admin, $retired] = [$f['category'], $f['admin'], $f['entries'][0]];
        $front = $f['teams'][0]->players()->wherePivot('role_in_team', 'front')->sole();
        $this->travelTo(CarbonImmutable::parse('2027-07-20 12:00:00', 'Europe/Madrid'));
        $this->actingAs($admin);
        $this->get(route('admin.categories.league-withdrawals.index', $category))->assertOk()->assertSee('Integrante que abandona');
        $preview = $this->withdrawalPreview($category, $retired->id, $front->id);
        $this->assertTrue($preview['eligible']);
        $this->assertTrue($preview['requires_special_verification']);
        $form = $this->withdrawalForm($retired->id, $preview) + ['affected_player_id' => $front->id];
        $confirm = route('admin.categories.league-withdrawals.confirm', $category);
        $this->post($confirm, $form)->assertSessionHas('error');
        $this->assertDatabaseCount('category_entry_withdrawals', 0);
        $this->post($confirm, $form + ['attest_past_or_undated' => 1])->assertSessionHas('success');
        $this->assertDatabaseHas('category_entry_withdrawals', ['category_entry_id' => $retired->id, 'affected_player_id' => $front->id]);
        $this->assertSame(2, $f['teams'][0]->players()->count(), 'La pareja conserva su composición histórica.');

        $match = GameMatch::query()->where('status', 'cancelled')->where(fn ($q) => $q->where('home_entry_id', $retired->id)->orWhere('away_entry_id', $retired->id))
            ->orderBy('id')->firstOrFail();
        $back = $f['teams'][0]->players()->wherePivot('role_in_team', 'back')->sole();
        Sanctum::actingAs($back->user);
        $workflow = $this->getJson("/api/v1/matches/{$match->id}/workflow")->assertOk()
            ->assertJsonPath('data.workflow.blocked_reason', 'league_withdrawal')
            ->assertJsonPath('data.workflow.can_report', false)
            ->assertJsonPath('data.match.league_withdrawal.outcome', 'not_played')
            ->assertJsonPath('data.match.league_withdrawal.upcoming', false)
            ->assertDontSee(self::REASON);
        $side = $match->home_entry_id === $retired->id ? 'home_entry' : 'away_entry';
        $this->assertTrue($workflow->json("data.match.{$side}.withdrawn"));
        $this->assertCount(2, $workflow->json("data.match.{$side}.team.players"));
        $this->getJson("/api/v1/matches/{$match->id}/reschedule-workflow")->assertOk()->assertJsonPath('data.workflow.blocked_reason', 'league_withdrawal');
        $this->assertNotContains($match->id, collect($this->getJson('/api/v1/me/matches/pending-actions')->json('data') ?? [])->pluck('match.id')->all());
        $calendar = collect($this->getJson('/api/v1/me/calendar')->assertOk()->json('data'))->flatMap(fn (array $day) => $day['matches']);
        $this->assertSame('not_played', $calendar->firstWhere('id', $match->id)['league_withdrawal']['outcome']);

        $this->actingAs($admin);
        $this->get(route('admin.categories.export', $category))->assertOk();
    }

    public function test_authorization_csrf_and_inactive_admin_cover_every_new_route(): void
    {
        $f = $this->singlesWithIncidents();
        $category = $f['category'];
        $routes = [
            ['get', route('admin.categories.league-withdrawals.index', $category), []],
            ['post', route('admin.categories.league-withdrawals.preview', $category), ['entry_id' => $f['retired']->id, 'reason' => 'x']],
            ['post', route('admin.categories.league-withdrawals.confirm', $category), ['entry_id' => $f['retired']->id]],
            ['post', route('admin.categories.league-incidents.preview', $category), ['match_id' => $f['orphan']->id, 'type' => 'result_report']],
            ['post', route('admin.categories.league-incidents.confirm', $category), ['match_id' => $f['orphan']->id, 'type' => 'result_report']],
        ];
        foreach ($routes as [$method, $uri, $data]) {
            $this->{$method}($uri, $data)->assertRedirect(route('admin.login'));
        }
        $player = $f['orphan']->homeEntry->player->user;
        $this->actingAs($player);
        foreach ($routes as [$method, $uri, $data]) {
            $this->{$method}($uri, $data)->assertForbidden();
        }
        $inactive = $this->createActiveAdmin(['active' => false]);
        foreach ($routes as [$method, $uri, $data]) {
            $this->actingAs($inactive);
            $this->{$method}($uri, $data)->assertRedirect(route('admin.login'));
        }

        // A deactivation that happens between preview and confirmation is rejected by the services.
        $admin = $f['admin'];
        $this->actingAs($admin);
        $preview = $this->incidentPreview($category, $f['orphan']->id, 'result_report');
        $withdrawal = $this->withdrawalPreview($category, $f['retired']->id);
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
        $this->post(route('admin.categories.league-incidents.confirm', $category), ['match_id' => $f['orphan']->id, 'type' => 'result_report',
            'digest' => $preview['digest'], 'evidence_ids' => $preview['open_ids'], 'reason' => 'Sin token'])->assertStatus(419);
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->withdrawalForm($f['retired']->id, $withdrawal))->assertStatus(419);
        $this->assertDatabaseCount('league_incident_resolutions', 0);
        $this->assertDatabaseCount('category_entry_withdrawals', 0);
    }

    /** @return array<string, mixed> */
    private function singlesWithIncidents(): array
    {
        $league = $this->createReadySinglesLeague(6, instrumented: true, completed: false);
        $category = $league['category'];
        $admin = $this->createActiveAdmin();
        foreach ($league['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
        }
        $retired = $league['entries']->values()[0];
        $f = compact('league', 'category', 'admin', 'retired');
        $own = $this->ownMatches($f);
        [$orphan, $requested] = [$own[0], $own[1]];
        $other = GameMatch::query()->whereIn('id', $league['matches']->modelKeys())
            ->where('home_entry_id', '!=', $retired->id)->where('away_entry_id', '!=', $retired->id)->orderBy('id')->firstOrFail();

        // Orphan: a player reports, then the organisation returns the fixture to scheduled.
        app(MatchResultReportService::class)->submitReport($orphan, $orphan->homeEntry->player->user, 10, 4, 'Comentario privado del jugador');
        $this->adminResult($category, $orphan->fresh(), $admin, 'scheduled');
        $this->assertSame(1, DB::table('match_result_reports')->where('game_match_id', $orphan->id)->count());

        $requests = app(MatchRescheduleRequestService::class);
        $requests->submitRequest($requested, $requested->awayEntry->player->user, '2027-08-20', '18:00', $requested->venue_id);
        $requests->submitRequest($other, $other->homeEntry->player->user, '2027-08-20', '19:00', $other->venue_id);
        foreach (GameMatch::query()->whereIn('id', $league['matches']->modelKeys())->where('status', 'scheduled')->orderBy('id')->get() as $match) {
            if (! in_array($retired->id, [$match->home_entry_id, $match->away_entry_id], true)) {
                $this->adminResult($category, $match, $admin, 'validated');
            }
        }

        return $f + ['orphan' => $orphan->fresh(), 'requested' => $requested->fresh(), 'other' => $other->fresh()];
    }

    /**
     * Prior closure of the pending request, plus a fixture with two orphan
     * reports (both sides disagreed, then the organisation returned it to scheduled).
     *
     * @return array{0: array<string, mixed>, 1: GameMatch, 2: LeagueIncidentResolutionService}
     */
    private function twoOrphanReports(): array
    {
        $f = $this->singlesWithIncidents();
        $service = app(LeagueIncidentResolutionService::class);
        $request = $service->preview($f['category']->id, $f['requested']->id, 'reschedule_request');
        $service->resolve($f['category']->id, $f['requested']->id, 'reschedule_request', $f['admin'], 'Previa', $request['digest'], $request['open_ids']);
        $match = $this->ownMatches($f)[2];
        app(MatchResultReportService::class)->submitReport($match, $match->homeEntry->player->user, 10, 4);
        app(MatchResultReportService::class)->submitReport($match->fresh(), $match->awayEntry->player->user, 4, 10);
        $this->assertSame('under_review', $match->fresh()->status->value);
        $this->adminResult($f['category'], $match->fresh(), $f['admin'], 'scheduled');

        return [$f, $match->fresh(), $service];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function incidentTables(): array
    {
        $tables = ['league_incident_resolutions', 'match_result_reports', 'match_reschedule_requests', 'game_matches', 'game_match_result_revisions'];

        return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), $tables));
    }

    private function ownMatches(array $f)
    {
        return GameMatch::query()->whereIn('id', $f['league']['matches']->modelKeys())
            ->where(fn ($query) => $query->where('home_entry_id', $f['retired']->id)->orWhere('away_entry_id', $f['retired']->id))
            ->orderBy('id')->get()->values();
    }

    /** @return array<string, mixed> */
    private function doublesLeague(): array
    {
        $championship = \App\Models\Championship::factory()->create(['type' => 'doubles']);
        $category = Category::factory()->create(['championship_id' => $championship->id]);
        $entries = [];
        $teams = [];
        for ($index = 0; $index < 4; $index++) {
            $team = Team::factory()->create(['category_id' => $category->id, 'name' => 'Pareja '.($index + 1)]);
            foreach (['front', 'back'] as $role) {
                $user = User::factory()->create(['active' => true]);
                $player = Player::factory()->create(['user_id' => $user->id, 'birth_date' => '1990-01-01', 'active' => true]);
                $team->players()->attach($player->id, ['role_in_team' => $role]);
                CategoryRegistration::factory()->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
            }
            $teams[] = $team;
            $entries[] = CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team->id, 'status' => 'approved']);
        }
        $this->generateOfficialLeagueCalendar($category, 12, false);
        $admin = $this->createActiveAdmin();
        $genuine = GameMatch::query()->whereHas('round', fn ($q) => $q->where('category_id', $category->id))
            ->where(fn ($q) => $q->where('home_entry_id', $entries[0]->id)->orWhere('away_entry_id', $entries[0]->id))->orderBy('id')->firstOrFail();
        $this->adminResult($category, $genuine, $admin, 'validated');

        return compact('category', 'entries', 'teams', 'admin');
    }

    private function adminResult(Category $category, GameMatch $match, User $admin, string $status): void
    {
        $target = app(MatchResultService::class)->getTargetScore($match);
        $homeWins = $match->home_entry_id < $match->away_entry_id;
        [$home, $away] = $status === 'validated' ? [$homeWins ? $target : 6, $homeWins ? 6 : $target] : [null, null];
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date),
            $match->venue_id, $status, $home, $away, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function withdrawalPreview(Category $category, int $entryId, ?int $affected = null): array
    {
        $response = $this->post(route('admin.categories.league-withdrawals.preview', $category), array_filter([
            'entry_id' => $entryId, 'affected_player_id' => $affected, 'reason' => self::REASON,
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) session('error'));

        return $response->viewData('preview');
    }

    private function withdrawalForm(int $entryId, array $preview): array
    {
        return [
            'entry_id' => $entryId, 'reason' => self::REASON, 'digest' => $preview['digest'], 'confirm_all_not_played' => 1,
            'not_played_ids' => array_column($preview['proposed_not_played'], 'id'), 'legacy_annulled_ids' => $preview['legacy_annulled_ids'],
        ];
    }

    private function incidentPreview(Category $category, int $matchId, string $type): array
    {
        return $this->post(route('admin.categories.league-incidents.preview', $category), ['match_id' => $matchId, 'type' => $type])
            ->assertOk()->viewData('preview');
    }

    private function assertRejected(string $message, callable $write): void
    {
        try {
            $write();
            $this->fail('La escritura debía rechazarse.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function evidenceRows(): array
    {
        return array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all(),
            ['match_result_reports', 'match_reschedule_requests']);
    }

    private function publish(Category $category): void
    {
        $category->championship->season->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->forceFill(['is_public' => true])->save();
    }

    private function restoreImmutability(): void
    {
        $sql = file_get_contents(base_path('database/schema/league-incident/immutability.sql'));
        foreach (array_filter(array_map('trim', explode("\n", $sql))) as $statement) {
            if (str_contains($statement, 'league_incident_resolutions_no_update')) {
                DB::unprepared(rtrim($statement, ';'));
            }
        }
    }
}
