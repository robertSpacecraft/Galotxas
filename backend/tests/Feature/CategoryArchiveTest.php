<?php

namespace Tests\Feature;

use App\Enums\OfficialResultCompetitionPart;
use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\VenueOccupancyConflictException;
use App\Models\GameMatch;
use App\Models\MatchResultReport;
use App\Models\User;
use App\Services\CategoryArchiveService;
use App\Services\CategoryEntryService;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\ReopenCupResultService;
use App\Services\ReopenLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\LegacyResultFlow;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;
use Throwable;

class CategoryArchiveTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesOfficialCupFixture;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    private const PENDING_RESULTS = 'Hay reportes pendientes o conflictos de resultado. Resuélvelos antes de archivar.';

    public function test_preview_lifecycle_and_events_protect_reactivated_categories_and_ancestors(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $before = $this->provenanceSnapshot();
        $preview = $this->preview($f);
        $this->assertTrue($preview['deletable']);
        $this->assertSame([], $preview['releases']);
        $this->assertSame($before, $this->provenanceSnapshot(), 'Preview must be read only');
        $this->confirm($f, digest: $preview['digest']);
        $event = DB::table('category_archive_events')->sole();
        $this->assertSame($event->recorded_at, $category->fresh()->archived_at);
        $this->assertSame([$category->id, $f['admin']->id, 'archived', 'Cambio de planificación', $preview['digest']],
            [$event->category_id, $event->actor_user_id, $event->action, $event->reason, $event->confirmed_digest]);
        $this->assertNotEmpty($this->preview($f)['blockers']);
        $this->assertRejected(InvalidArgumentException::class, fn () => $this->confirm($f, digest: $preview['digest']));

        $this->confirm($f, 'reactivated');
        $this->assertNull($category->fresh()->archived_at);
        $this->assertSame(['archived', 'reactivated'], DB::table('category_archive_events')->orderBy('id')->pluck('action')->all());
        $this->assertFalse($this->preview($f)['deletable']);
        $this->actingAs($f['admin']);
        $protected = $this->provenanceSnapshot();
        foreach (['categories' => $category, 'championships' => $category->championship, 'seasons' => $category->championship->season] as $path => $model) {
            $this->deleteJson('/api/v1/admin/'.$path.'/'.$model->id)->assertConflict();
            $this->delete('/admin/'.$path.'/'.$model->id)->assertRedirect()->assertSessionHas('error');
            $this->assertSame($protected, $this->provenanceSnapshot());
        }
        foreach (['update', 'delete'] as $action) {
            $this->assertRejected(QueryException::class, fn () => $action === 'update'
                ? DB::table('category_archive_events')->where('id', $event->id)->update(['reason' => 'Cambiar historia'])
                : DB::table('category_archive_events')->where('id', $event->id)->delete());
        }
        $this->assertSame($protected, $this->provenanceSnapshot());
    }

    public function test_archive_releases_occupancy_with_exact_match_evidence_and_never_reacquires_it(): void
    {
        $f = $this->writerFixture();
        $match = $f['match'];
        $original = $match->fresh()->getRawOriginal();
        $preview = $this->preview($f);
        $this->assertSame([['id' => $match->id, 'status' => 'scheduled', 'date' => $original['scheduled_date'], 'venue_id' => $f['venue']->id, 'occupies' => true]], $preview['releases']);
        $this->confirm($f);
        $this->assertSame(array_replace($original, ['status' => 'postponed', 'occupancy_guard' => null]), $match->fresh()->getRawOriginal());
        $event = DB::table('category_archive_events')->sole();
        $release = DB::table('category_archive_event_matches')->sole();
        $this->assertSame([$event->id, $match->id, 'scheduled', $original['scheduled_date'], $original['venue_id']],
            [$release->archive_event_id, $release->game_match_id, $release->previous_status, $release->previous_scheduled_date, $release->previous_venue_id]);
        $revision = DB::table('game_match_result_revisions')->sole();
        $this->assertSame(['admin_status_changed', $event->operation_id, $event->actor_user_id, null],
            [$revision->event_kind, $revision->operation_id, $revision->actor_source_user_id, $revision->cause_withdrawal_id]);
        $this->assertSame($event->id, json_decode($revision->causal_payload, true)['details']['archive_event_id']);
        $this->assertRejected(QueryException::class, fn () => DB::table('category_archive_event_matches')->where('archive_event_id', $event->id)->delete());
        $this->assertRejected(QueryException::class, fn () => DB::table('category_archive_event_matches')->where('archive_event_id', $event->id)
            ->update(['previous_venue_id' => 99999]));

        $other = $this->writerFixture(withMatch: false);
        $reserved = GameMatch::factory()->create([
            'round_id' => $other['category']->rounds()->create(['type' => 'league', 'name' => 'Jornada', 'order' => 1])->id,
            'home_entry_id' => $other['entries'][0]->id, 'away_entry_id' => $other['entries'][1]->id,
            'venue_id' => $original['venue_id'], 'scheduled_date' => $original['scheduled_date'], 'status' => 'scheduled',
        ]);
        $before = $this->provenanceSnapshot();
        $this->confirm($f, 'reactivated');
        $after = $this->provenanceSnapshot();
        foreach (array_diff(array_keys($before), ['category_archive_events', 'categories']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame('scheduled', $reserved->fresh()->status->value);
        $writer = app(GameMatchResultRevisionWriter::class);
        $this->assertSame($revision->revision_digest, $writer->head($match, $writer->state($match, false), false)['revision_digest']);

        $results = app(MatchResultService::class);
        $precondition = AdministrativeMatchPrecondition::for($match->fresh());
        $this->assertRejected(VenueOccupancyConflictException::class, fn () => $results->updateFromAdmin(
            $match, $f['category']->id, CarbonImmutable::parse($original['scheduled_date']), $f['venue']->id,
            'scheduled', null, null, $f['admin'], $precondition,
        ));
        $results->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse('2027-07-02 18:00:00'),
            $f['venue']->id, 'scheduled', null, null, $f['admin'], $precondition);
        $this->assertDatabaseHas('game_match_result_revisions', ['id' => $revision->id, 'revision_digest' => $revision->revision_digest]);
        $this->assertDatabaseHas('game_matches', ['id' => $match->id, 'scheduled_date' => '2027-07-02 18:00:00', 'status' => 'scheduled']);
    }

    #[DataProvider('officialVariants')]
    public function test_archive_preserves_validated_results_and_official_aggregates_exactly(bool $league, bool $cup): void
    {
        $f = $cup ? $this->createReadySinglesCup() : $this->createReadySinglesLeague();
        $f['admin'] = $this->createActiveAdmin();
        if ($league) {
            $this->seedHistoricalLeagueResult($f['category'], $f['admin']);
        }
        $changes = ['category_archive_events', 'categories'];
        if ($cup) {
            $thirdPlace = $f['thirdPlaceMatch'];
            $thirdPlace->update(['scheduled_date' => '2027-07-04 18:00:00']);
            app(OfficializeCupResultService::class)->officialize($f['category'], $f['admin']);
            $changes = [...$changes, 'category_archive_event_matches', 'game_match_result_revisions', 'game_matches'];
        }
        // Results older than the journal keep their original reports, whose score may differ from the official one.
        foreach (array_filter([$f['matches']->first(), $f['finalMatch'] ?? null]) as $match) {
            $this->historicalReport($match, 'home', 'submitted');
        }
        foreach (['home', 'away'] as $side) {
            $this->historicalReport($f['matches']->last(), $side, 'conflict');
        }
        $this->assertDatabaseCount('game_match_result_revisions', 0);
        $fixtures = DB::table('game_matches')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $ranking = app(BuildCategoryRankingService::class)->build($f['category']);
        $before = $this->provenanceSnapshot();
        $preview = $this->preview($f);
        $this->assertSame([], $preview['blockers']);
        $this->confirm($f, digest: $preview['digest']);
        $after = $this->provenanceSnapshot();
        foreach (array_diff(array_keys($before), $changes) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        if ($cup) {
            // The future third place is outside the official Cup source.
            $expected = array_map(fn ($row) => $row['id'] === $thirdPlace->id
                ? array_replace($row, ['status' => 'postponed', 'occupancy_guard' => null]) : $row, $fixtures);
            $this->assertSame($expected, DB::table('game_matches')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
            $this->assertDatabaseCount('category_archive_event_matches', 1);
            $this->assertDatabaseCount('game_match_result_revisions', 1);
            $this->assertDatabaseHas('category_archive_event_matches', ['game_match_id' => $thirdPlace->id, 'previous_scheduled_date' => '2027-07-04 18:00:00']);
        }
        $this->assertEquals($ranking, app(BuildCategoryRankingService::class)->build($f['category']->fresh()));
        $this->assertDatabaseCount('category_official_results', (int) $league + (int) $cup);
    }

    public static function officialVariants(): array
    {
        return ['clasificación no oficial' => [false, false], 'Liga oficial' => [true, false], 'Copa oficial' => [false, true], 'Liga y Copa oficiales' => [true, true]];
    }

    public function test_archive_with_withdrawal_and_provenance_preserves_all_existing_evidence(): void
    {
        $f = $this->writerFixture();
        $this->withdraw($this->withdrawalPayload($f));
        $this->manifest((array) DB::table('league_category_geneses')->where('category_id', $f['category']->id)->sole());
        $before = $this->provenanceSnapshot();
        $this->confirm($f);
        $this->confirm($f, 'reactivated');
        $after = $this->provenanceSnapshot();
        foreach (array_diff(array_keys($before), ['category_archive_events']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
    }

    public function test_open_report_blocks_archive_and_stale_preview_fails(): void
    {
        $f = $this->writerFixture();
        $preview = $this->preview($f);
        LegacyResultFlow::report($f['match'], $f['players'][0]->user, 10, 2);
        $this->assertNotEmpty($this->preview($f)['blockers']);
        $before = $this->provenanceSnapshot();
        $this->assertRejected(InvalidArgumentException::class, fn () => $this->confirm($f, digest: $preview['digest']));
        $this->assertRejected(InvalidArgumentException::class, fn () => $this->confirm($f));
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public function test_official_reservation_prevents_all_releases(): void
    {
        $f = $this->writerFixture();
        $thirdPlace = $f['category']->rounds()->create(['type' => 'cup', 'phase' => 'cup', 'stage' => 'third_place', 'name' => 'Tercer puesto', 'order' => 1]);
        $candidate = GameMatch::factory()->create([
            'round_id' => $thirdPlace->id, 'home_entry_id' => $f['entries'][2]->id, 'away_entry_id' => $f['entries'][3]->id,
            'venue_id' => $f['venue']->id, 'scheduled_date' => '2027-07-02 18:00:00',
        ]);
        $this->officialResult($f['category'], OfficialResultCompetitionPart::LEAGUE);
        $preview = $this->preview($f);
        $this->assertStringContainsString('resultado oficial', $preview['blockers'][0]);
        $this->assertSame([$candidate->id], array_column($preview['releases'], 'id'));
        $before = $this->provenanceSnapshot();
        $this->assertRejected(InvalidArgumentException::class, fn () => $this->confirm($f));
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public function test_d07_excludes_archived_protected_category_and_preserves_every_row(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $generator = app(GenerateLeagueScheduleService::class);
        $generator->generate($f['category']->championship);
        $this->confirm($f);
        $sibling = $this->writerFixture(withMatch: false);
        $sibling['category']->update(['championship_id' => $f['category']->championship_id]);
        $before = $this->provenanceSnapshot();
        $generator->generate($f['category']->championship);
        $after = $this->provenanceSnapshot();
        // The new calendar also notifies the four participants of the sibling category, and nobody else.
        $extended = ['rounds', 'game_matches', 'league_category_geneses', 'league_generation_manifests', 'notifications'];
        foreach (array_diff(array_keys($before), $extended) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        foreach ($extended as $table) {
            $this->assertSame($before[$table], array_values(array_intersect($before[$table], $after[$table])));
        }
        $this->assertCount(count($before['notifications']) + 4, $after['notifications']);
        $this->assertSame(3, $sibling['category']->rounds()->count());
        $fixture = $sibling['category']->rounds()->first()->matches()->first();
        $this->assertSame($sibling['category']->id, $fixture->homeEntry->category_id);

        $this->confirm($sibling);
        $before = $this->provenanceSnapshot();
        $this->assertRejected(ScheduleGenerationException::class, fn () => $generator->generate($f['category']->championship));
        $this->assertSame($before, $this->provenanceSnapshot());
        $this->actingAs($f['admin'])->post(route('admin.championships.generate-league', $f['category']->championship))
            ->assertSessionHas('error', 'El campeonato no tiene categorías sin archivar para generar la liga.');
    }

    public function test_d07_rejects_an_incoming_fixture_reference_from_an_archived_category(): void
    {
        $archived = $this->writerFixture();
        $sibling = $this->writerFixture(withMatch: false);
        $sibling['category']->update(['championship_id' => $archived['category']->championship_id]);
        $this->confirm($archived);
        // Synthetic cross-category damage must not become invisible at the archive boundary.
        DB::table('game_matches')->where('id', $archived['match']->id)
            ->update(['away_entry_id' => $sibling['entries'][0]->id]);
        $before = $this->provenanceSnapshot();
        $this->assertRejected(CompetitionScopeIntegrityException::class, fn () => app(GenerateLeagueScheduleService::class)
            ->generate($archived['category']->championship));
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public function test_archived_public_results_keep_minor_identity_and_effective_visibility(): void
    {
        $f = $this->createReadySinglesLeague();
        $f['admin'] = $this->createActiveAdmin();
        $category = $f['category'];
        foreach ([$category, $category->championship, $category->championship->season] as $entity) {
            $entity->forceFill(['is_public' => true])->save();
        }
        $match = $f['matches']->first();
        $minor = $match->homeEntry->player;
        $minor->update(['birth_date' => now()->subYears(12)->toDateString(), 'nickname' => 'Alias menor reservado']);
        $matchUrl = '/api/v1/matches/'.$match->id;
        $rankingUrl = '/api/v1/categories/'.$category->id.'/standings';
        $before = $this->getJson($matchUrl)->assertOk()->assertDontSee('Alias menor reservado')->json('data');
        $ranking = $this->getJson($rankingUrl)->assertOk()->assertDontSee('Alias menor reservado')->json();
        $this->confirm($f);
        $after = $this->getJson($matchUrl)->assertOk()->assertDontSee('Alias menor reservado')->assertDontSee('Cambio de planificación')->json('data');
        $this->assertNotNull($after['round']['category']['archived_at']);
        $after['round']['category']['archived_at'] = null;
        $this->assertSame($before, $after);
        $this->assertSame($ranking, $this->getJson($rankingUrl)->assertOk()->json());
        $category->championship->season->forceFill(['is_public' => false])->save();
        $this->getJson($matchUrl)->assertNotFound();
        $this->getJson($rankingUrl)->assertNotFound();
    }

    public function test_open_rescheduling_and_conflict_block_archive(): void
    {
        $f = $this->writerFixture();
        app(MatchRescheduleRequestService::class)->submitRequest($f['match'], $f['players'][0]->user, '2027-07-03', '18:00', $f['venue']->id);
        $this->assertContains('Hay solicitudes de reprogramación abiertas.', $this->preview($f)['blockers']);
        $service = app(MatchResultReportService::class);
        $service->submitReport($f['match'], $f['players'][0]->user, 10, 2, confirmed: true);
        $service->disputeResult($f['match'], $f['players'][1]->user, 3, 10);
        $this->assertContains(self::PENDING_RESULTS, $this->preview($f)['blockers']);
        // The result settles its reports, never an open rescheduling request.
        $this->resolveConflict($f);
        $this->assertSame(['Hay solicitudes de reprogramación abiertas.'], $this->preview($f)['blockers']);
        $this->assertDatabaseCount('category_archive_events', 0);
    }

    #[DataProvider('settledReports')]
    public function test_a_validated_result_settles_its_historical_reports(string $origin): void
    {
        $f = $this->writerFixture();
        $this->settle($f, $origin);
        $this->assertSame([$origin], MatchResultReport::query()->toBase()->distinct()->pluck('status')->all());
        $ranking = app(BuildCategoryRankingService::class)->build($f['category']);
        $before = $this->provenanceSnapshot();

        $preview = $this->preview($f);
        $this->assertSame([[], []], [$preview['blockers'], $preview['releases']]);
        $this->assertSame($before, $this->provenanceSnapshot(), 'Preview must be read only');
        $this->confirm($f, digest: $preview['digest']);

        $after = $this->provenanceSnapshot();
        foreach (array_diff(array_keys($before), ['category_archive_events', 'categories']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame($preview['digest'], DB::table('category_archive_events')->sole()->confirmed_digest);
        $this->assertNotNull($f['category']->fresh()->archived_at);
        $this->assertEquals($ranking, app(BuildCategoryRankingService::class)->build($f['category']->fresh()));
    }

    public static function settledReports(): array
    {
        return ['discrepancia resuelta' => ['conflict'], 'reporte sin respuesta y validación administrativa' => ['submitted']];
    }

    #[DataProvider('unsettledStates')]
    public function test_results_and_reports_without_a_validated_result_still_block(string $status, bool $withReports): void
    {
        $f = $this->writerFixture();
        // A settled fixture of the same category never covers a pending one.
        $other = $f;
        $other['match'] = GameMatch::factory()->create([
            'round_id' => $f['match']->round_id, 'home_entry_id' => $f['entries'][2]->id, 'away_entry_id' => $f['entries'][3]->id,
            'venue_id' => $f['venue']->id, 'scheduled_date' => '2027-07-02 18:00:00',
        ]);
        $other['players'] = [$f['players'][2], $f['players'][3]];
        $this->settle($other, 'conflict');
        $withReports ? $this->settle($f, 'submitted') : $this->edit($f, 'validated', 10, 4);
        $preview = $this->preview($f);
        $this->assertSame([], $preview['blockers']);

        $this->edit($f, $status, ...($status === 'submitted' ? [10, 4] : []));
        $before = $this->provenanceSnapshot();
        $this->assertContains(self::PENDING_RESULTS, $this->preview($f)['blockers']);
        $this->assertRejected(InvalidArgumentException::class, fn () => $this->confirm($f, digest: $preview['digest']));
        $this->assertRejected(InvalidArgumentException::class, fn () => $this->confirm($f));
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public static function unsettledStates(): array
    {
        return [
            'devuelto a programado con reporte' => ['scheduled', true], 'aplazado con reporte' => ['postponed', true],
            'cancelado con reporte' => ['cancelled', true], 'provisional con reporte' => ['submitted', true],
            'en revisión con reporte' => ['under_review', true], 'provisional sin reportes' => ['submitted', false],
            'en revisión sin reportes' => ['under_review', false],
        ];
    }

    public function test_reports_closed_as_an_incident_remain_settled_without_a_result(): void
    {
        $f = $this->writerFixture();
        $this->settle($f, 'submitted');
        $this->edit($f, 'postponed');
        $this->assertSame([self::PENDING_RESULTS], $this->preview($f)['blockers']);
        $service = app(LeagueIncidentResolutionService::class);
        $incident = $service->preview($f['category']->id, $f['match']->id, 'result_report');
        $service->resolve($f['category']->id, $f['match']->id, 'result_report', $f['admin'], 'Sin acuerdo', $incident['digest'], $incident['open_ids']);

        $before = $this->provenanceSnapshot();
        $this->assertSame([], $this->preview($f)['blockers']);
        $this->confirm($f);
        $after = $this->provenanceSnapshot();
        foreach (['match_result_reports', 'league_incident_resolutions', 'game_matches', 'game_match_result_revisions'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
    }

    public function test_projection_mismatch_is_rejected(): void
    {
        $f = $this->writerFixture();
        DB::table('categories')->where('id', $f['category']->id)->update(['archived_at' => '2026-12-15 05:00:00']);
        $this->assertRejected(CompetitionScopeIntegrityException::class, fn () => $this->preview($f, 'reactivated'));
        $this->assertDatabaseCount('category_archive_events', 0);
    }

    public function test_archived_workflows_and_mutations_are_blocked_while_historical_readers_remain_available(): void
    {
        $f = $this->writerFixture();
        $category = $f['category'];
        $category->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->championship->season->forceFill(['is_public' => true])->save();
        $this->confirm($f);
        $id = $category->id;
        $match = $f['match'];
        $admin = $f['admin'];
        $player = $f['players'][0];
        $before = $this->provenanceSnapshot();
        foreach ([
            fn () => app(MatchResultReportService::class)->submitReport($match, $player->user, 10, 2),
            fn () => app(MatchResultService::class)->updateFromAdmin($match, $id, CarbonImmutable::parse('2027-07-02 18:00'), $f['venue']->id, 'scheduled', null, null, $admin, AdministrativeMatchPrecondition::for($match->fresh())),
            fn () => app(MatchRescheduleRequestService::class)->submitRequest($match, $player->user, '2027-07-03', '18:00', $f['venue']->id),
            fn () => app(MatchRescheduleRequestService::class)->confirmRequest($match, $player->user),
            fn () => app(MatchResultService::class)->validateExistingResult($match, $admin),
            fn () => app(MatchResultService::class)->resolveConflict($match, 10, 2, $admin),
            fn () => DB::transaction(fn () => app(CategoryEntryService::class)->lockForParticipantMutation($category)),
            fn () => app(CategoryEntryWithdrawalService::class)->preview($id, $f['entries'][0]->id),
            fn () => app(OfficializeLeagueResultService::class)->officialize($category, $admin),
            fn () => app(OfficializeCupResultService::class)->officialize($category, $admin),
            fn () => app(ReopenLeagueResultService::class)->reopen($category, $admin, 'Rectificación'),
            fn () => app(ReopenCupResultService::class)->reopen($category, $admin, 'Rectificación'),
            fn () => app(GenerateCupService::class)->generateSemifinals($category),
            fn () => app(GenerateCupService::class)->deleteCup($category),
            fn () => app(GenerateCupService::class)->generateFinals($category),
        ] as $write) {
            $this->assertRejected(CategoryArchivedException::class, $write);
        }
        $this->assertSame($before, $this->provenanceSnapshot());

        $this->actingAs($player->user, 'sanctum');
        $this->getJson('/api/v1/categories/'.$id)->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonMissingPath('data.actor_user_id')->assertJsonMissingPath('data.reason')
            ->assertJsonPath('data.archived_at', fn ($value) => is_string($value));
        $this->getJson('/api/v1/categories/'.$id.'/schedule')->assertOk();
        $this->getJson('/api/v1/matches/'.$match->id.'/workflow')->assertOk()->assertJsonPath('data.workflow.can_report', false)
            ->assertJsonPath('data.workflow.blocked_reason', 'category_archived');
        $this->getJson('/api/v1/matches/'.$match->id.'/reschedule-workflow')->assertOk()
            ->assertJsonPath('data.workflow.can_submit', false)->assertJsonPath('data.workflow.can_confirm', false);
        $this->getJson('/api/v1/me/matches/pending-actions')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/me/calendar')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/v1/me/matches')->assertOk()->assertJsonPath('data.0.id', $match->id);
    }

    public function test_admin_blade_archive_and_authorization(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        $url = route('admin.categories.archive.preview', [$category, 'archived']);
        $this->actingAs($f['players'][0]->user)->get($url)->assertForbidden();
        $inactive = User::factory()->admin()->create(['active' => false]);
        $this->actingAs($inactive)->get($url)->assertRedirect(route('admin.login'));
        $this->actingAs($f['admin'])->get($url)->assertOk()->assertSee('Confirmar archivo')->assertSee('borrado ordinario');
        $this->from($url)->post($url, ['reason' => ' '])->assertSessionHasErrors(['reason', 'digest']);
        $this->post($url, ['reason' => 'Cambio de planificación', 'digest' => $this->preview($f)['digest']])
            ->assertRedirect(route('admin.categories.show', $category))->assertSessionHas('success', 'Categoría archivada.');
        $this->get(route('admin.categories.show', $category))->assertOk()->assertSee('Archivada')->assertSee('Cambio de planificación')
            ->assertDontSee(route('admin.categories.generate-cup', $category));
        $this->get(route('admin.championships.categories', $category->championship))->assertOk()
            ->assertSee('Trabajo activo')->assertSee('Archivo histórico')->assertSee($category->name);
    }

    #[DataProvider('rollbackStages')]
    public function test_rollback_after_each_archive_write_restores_exact_state(string $statement): void
    {
        $f = $this->writerFixture();
        $digest = $this->preview($f)['digest'];
        $before = $this->provenanceSnapshot();
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->afterStatement = static function (string $sql) use ($statement): void {
            if (str_starts_with($sql, $statement)) {
                throw new \RuntimeException('Inyección posterior al SQL de archivo');
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $this->assertRejected(\RuntimeException::class, fn () => $this->confirm($f, digest: $digest));
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public function test_failure_on_second_release_rolls_back_first_fixture_and_revision(): void
    {
        $f = $this->writerFixture();
        GameMatch::factory()->create([
            'round_id' => $f['match']->round_id, 'home_entry_id' => $f['entries'][2]->id, 'away_entry_id' => $f['entries'][3]->id,
            'venue_id' => $f['venue']->id, 'scheduled_date' => '2027-07-02 18:00:00',
        ]);
        $digest = $this->preview($f)['digest'];
        $before = $this->provenanceSnapshot();
        $pdo = new ScheduleMutationFaultPdo;
        $updates = 0;
        $pdo->afterStatement = static function (string $sql) use (&$updates): void {
            if (str_starts_with($sql, 'update `game_matches`') && ++$updates === 2) {
                throw new \RuntimeException('Inyección durante la segunda liberación');
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);

        $this->assertRejected(\RuntimeException::class, fn () => $this->confirm($f, digest: $digest));
        $this->assertSame(2, $updates);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public static function rollbackStages(): array
    {
        return [
            ['insert into `category_archive_events`'], ['insert into `category_archive_event_matches`'],
            ['update `game_matches`'], ['insert into `game_match_result_revisions`'], ['update `categories`'],
        ];
    }

    private function preview(array $f, string $action = 'archived'): array
    {
        return app(CategoryArchiveService::class)->preview($f['category'], $action, $f['admin']);
    }

    private function confirm(array $f, string $action = 'archived', ?string $digest = null): void
    {
        app(CategoryArchiveService::class)->confirm($f['category'], $action, $f['admin'], 'Cambio de planificación',
            $digest ?? $this->preview($f, $action)['digest']);
    }

    /** Validates the match through the ordinary routes and leaves its reports in the given state. */
    private function settle(array $f, string $origin): void
    {
        if ($origin === 'submitted') {
            LegacyResultFlow::report($f['match'], $f['players'][0]->user, 10, 2);
            $this->edit($f, 'validated', 10, 4);

            return;
        }
        $service = app(MatchResultReportService::class);
        $service->submitReport($f['match'], $f['players'][0]->user, 10, 2, confirmed: true);
        $service->disputeResult($f['match'], $f['players'][1]->user, 3, 10);
        $this->resolveConflict($f);
    }

    private function resolveConflict(array $f): void
    {
        app(MatchResultService::class)->resolveConflict($f['match'], 10, 5, $f['admin'],
            AdministrativeMatchPrecondition::for($f['match']->fresh()));
    }

    private function edit(array $f, string $status, ?int $home = null, ?int $away = null): void
    {
        $match = $f['match']->fresh();
        app(MatchResultService::class)->updateFromAdmin($match, $f['category']->id, CarbonImmutable::parse($match->scheduled_date),
            $f['venue']->id, $status, $home, $away, $f['admin'], AdministrativeMatchPrecondition::for($match));
    }

    private function historicalReport(GameMatch $match, string $side, string $status): void
    {
        $player = ($side === 'home' ? $match->homeEntry : $match->awayEntry)->player;
        $scores = $side === 'home' ? [10, 9] : [9, 10];
        $this->assertNotSame([$match->fresh()->home_score, $match->fresh()->away_score], $scores);
        MatchResultReport::query()->create([
            'game_match_id' => $match->id, 'user_id' => $player->user_id, 'player_id' => $player->id, 'side' => $side,
            'home_score' => $scores[0], 'away_score' => $scores[1], 'status' => $status,
        ]);
    }

    private function assertRejected(string $expected, callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            $this->assertInstanceOf($expected, $failure, $failure->getMessage());

            return;
        }
        $this->fail('Se esperaba el rechazo '.$expected);
    }
}
