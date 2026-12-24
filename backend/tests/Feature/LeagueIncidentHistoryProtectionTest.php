<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\ScheduleGenerationException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Models\Venue;
use App\Services\CategoryArchiveService;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

/**
 * G0.5a: E6 integration of a G0.4 closure as the only history of a category.
 * A closed request must turn the deferred DR-1 decision into protected history
 * for D01–D07 and DM-2; it must never make the category destructible.
 */
final class LeagueIncidentHistoryProtectionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private const TABLES = ['categories', 'championships', 'seasons', 'rounds', 'game_matches', 'category_entries',
        'match_reschedule_requests', 'league_incident_resolutions'];

    public function test_a_closed_request_is_protected_history_for_direct_ancestral_league_and_archive_operations(): void
    {
        [$category, $match, $admin] = $this->legacyFixtureWithPendingRequest();
        $championship = $category->championship;
        $container = [
            CompetitionDestructionScope::category($category->id),
            CompetitionDestructionScope::championship($championship->id),
            CompetitionDestructionScope::season($championship->season_id),
            CompetitionDestructionScope::league($championship->id),
        ];
        foreach ($container as $scope) {
            $evidence = $this->evidence($scope);
            $this->assertSame([], $evidence->protected, $scope->kind);
            $this->assertSame(['DR-1' => 1], $evidence->unresolved, $scope->kind);
        }
        Sanctum::actingAs($admin);
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertConflict()
            ->assertExactJson(['message' => CategoryDeletionConflictException::DEFERRED_MESSAGE, 'data' => null]);

        $service = app(LeagueIncidentResolutionService::class);
        $preview = $service->preview($category->id, $match->id, 'reschedule_request');
        $service->resolve($category->id, $match->id, 'reschedule_request', $admin, 'Sin acuerdo', $preview['digest'], $preview['open_ids']);
        foreach ($container as $scope) {
            $evidence = $this->evidence($scope);
            $this->assertSame(['incident_resolutions' => 1], $evidence->protected, $scope->kind);
            $this->assertSame([], $evidence->unresolved, $scope->kind);
        }
        foreach ([CompetitionDestructionScope::cup($category->id), CompetitionDestructionScope::finals($category->id)] as $scope) {
            $this->assertArrayNotHasKey('incident_resolutions', $this->evidence($scope)->protected, $scope->purpose);
        }

        $before = $this->rows();
        $this->assertDeletionsRejected($category, $admin);
        $this->assertSame($before, $this->rows());

        // D07: sporting precedence rejects the closed evidence before E6, which
        // also counts it in the league scope above. Nothing is replaced.
        try {
            app(GenerateLeagueScheduleService::class)->generate($championship->fresh(), $admin);
            $this->fail('La regeneración debía rechazarse.');
        } catch (ScheduleGenerationException $exception) {
            $this->assertSame('No se puede regenerar la liga: hay informes de resultado o solicitudes de reprogramación.', $exception->getMessage());
        }
        $this->assertSame($before, $this->rows());

        // DM-2: a closed request is no pending work, but its future reservation
        // is history that cannot be released; once past, archiving preserves it.
        $archive = app(CategoryArchiveService::class);
        $this->assertSame(["La reserva del partido {$match->id} tiene historia protegida y no se puede liberar."],
            $archive->preview($category->fresh(), 'archived', $admin)['blockers']);
        $this->travelTo('2027-08-01 12:00:00');
        $archivePreview = $archive->preview($category->fresh(), 'archived', $admin);
        $this->assertSame([], $archivePreview['blockers']);
        $archive->confirm($category->fresh(), 'archived', $admin, 'Archivo', $archivePreview['digest']);
        $this->assertSame($before['league_incident_resolutions'], $this->rows()['league_incident_resolutions']);
        $this->assertSame($before['match_reschedule_requests'], $this->rows()['match_reschedule_requests']);
        $this->assertSame(['incident_resolutions' => 1], array_intersect_key(
            $this->evidence(CompetitionDestructionScope::category($category->id))->protected, ['incident_resolutions' => true]));
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertConflict()
            ->assertExactJson(['message' => CategoryDeletionConflictException::PROTECTED_MESSAGE, 'data' => null]);
        $this->assertDatabaseCount('league_incident_resolutions', 1);
    }

    private function assertDeletionsRejected(Category $category, User $admin): void
    {
        $championship = $category->championship;
        $season = $championship->season;
        Sanctum::actingAs($admin);
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertConflict()
            ->assertExactJson(['message' => CategoryDeletionConflictException::PROTECTED_MESSAGE, 'data' => null]);
        $this->deleteJson('/api/v1/admin/championships/'.$championship->id)->assertConflict()
            ->assertJsonPath('message', 'No se puede eliminar este campeonato porque conserva historial competitivo o procedencia protegida.');
        $this->deleteJson('/api/v1/admin/seasons/'.$season->id)->assertConflict()
            ->assertJsonPath('message', 'No se puede eliminar esta temporada porque conserva historial competitivo o procedencia protegida.');

        $this->actingAs($admin);
        $this->delete(route('admin.categories.destroy', $category))
            ->assertSessionHas('error', CategoryDeletionConflictException::PROTECTED_MESSAGE)->assertSessionMissing('success');
        $this->delete(route('admin.championships.destroy', $championship))
            ->assertSessionHas('error')->assertSessionMissing('success');
        $this->delete(route('admin.seasons.destroy', $season))
            ->assertSessionHas('error')->assertSessionMissing('success');
    }

    /** @return array{0: Category, 1: GameMatch, 2: User} */
    private function legacyFixtureWithPendingRequest(): array
    {
        $championship = Championship::factory()->create(['type' => 'singles']);
        $category = Category::factory()->create(['championship_id' => $championship->id]);
        $entries = collect(range(1, 2))->map(fn (int $index) => CategoryEntry::factory()->playerEntry()->create([
            'category_id' => $category->id, 'status' => 'approved',
            'player_id' => Player::factory()->create(['user_id' => User::factory()->create()->id, 'birth_date' => '1990-01-01'])->id,
        ]));
        $round = Round::factory()->create(['category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday', 'order' => 1]);
        $venue = Venue::factory()->create();
        $match = GameMatch::factory()->create(['round_id' => $round->id, 'venue_id' => $venue->id, 'status' => 'scheduled',
            'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id, 'scheduled_date' => '2027-07-02 17:00:00']);
        $player = $entries[0]->player;
        DB::table('match_reschedule_requests')->insert([
            'game_match_id' => $match->id, 'user_id' => $player->user_id, 'player_id' => $player->id, 'side' => 'home',
            'requested_scheduled_date' => '2027-07-03 17:00:00', 'requested_venue_id' => $venue->id, 'status' => 'submitted',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$category, $match, $this->createActiveAdmin()];
    }

    private function evidence(CompetitionDestructionScope $scope)
    {
        return app(CompetitionDestructiveTransaction::class)->run(fn ($tx) => app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope));
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        return array_combine(self::TABLES, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), self::TABLES));
    }
}
