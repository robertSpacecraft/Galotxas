<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\TestCase;

/**
 * G0.5b-FIX M02/M03: participant actions follow the real writer guards, and
 * closed or withdrawal-resolved evidence is never offered or republished.
 */
final class LeagueIncidentWorkflowAlignmentTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private const COMMENT = 'Comentario privado del reporte cerrado';

    public function test_a_closed_request_offers_no_request_action_and_keeps_a_genuine_report_possible(): void
    {
        $f = $this->league();
        $match = $f['match'];
        [$home, $away] = [$match->homeEntry->player->user, $match->awayEntry->player->user];
        app(MatchRescheduleRequestService::class)->submitRequest($match, $home, '2027-08-20', '18:00', $match->venue_id, 'Comentario de la solicitud');
        $this->resolve($f, $match, 'reschedule_request');
        $evidence = $this->evidence();

        foreach ([$away, $home] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/v1/matches/{$match->id}/reschedule-workflow")->assertOk()
                ->assertJsonPath('data.workflow.can_confirm', false)->assertJsonPath('data.workflow.can_submit', false)
                ->assertJsonPath('data.workflow.blocked_reason', 'incident_closed')
                ->assertJsonPath('data.workflow.my_request', null)->assertJsonPath('data.workflow.opposite_request', null)
                ->assertDontSee('Comentario de la solicitud');
        }
        $this->assertWriterRejects(MatchRescheduleRequestService::CLOSED_MESSAGE,
            fn () => app(MatchRescheduleRequestService::class)->confirmRequest($match->fresh(), $away));

        // Closing the request does not block a genuine report afterwards.
        Sanctum::actingAs($home);
        $this->getJson("/api/v1/matches/{$match->id}/workflow")->assertOk()
            ->assertJsonPath('data.workflow.can_report', true)->assertJsonPath('data.workflow.blocked_reason', null);
        $this->assertSame('submit_result', collect($this->getJson('/api/v1/me/matches/pending-actions')->json('data'))
            ->firstWhere('match.id', $match->id)['type']);
        $target = app(MatchResultService::class)->getTargetScore($match);
        $this->postJson("/api/v1/matches/{$match->id}/submit-result", ['home_score' => $target, 'away_score' => 3])->assertOk();
        Sanctum::actingAs($away);
        $this->getJson("/api/v1/matches/{$match->id}/workflow")->assertOk()->assertJsonPath('data.workflow.can_report', true);
        $this->postJson("/api/v1/matches/{$match->id}/confirm-result")->assertOk();
        $this->assertSame('validated', $match->fresh()->status->value);
        $this->assertSame($evidence['league_incident_resolutions'], $this->evidence()['league_incident_resolutions']);
        $this->assertSame($evidence['match_reschedule_requests'], $this->evidence()['match_reschedule_requests']);
    }

    public function test_a_closed_report_is_neither_offered_nor_republished_in_api_and_my_panel(): void
    {
        $f = $this->league();
        $match = $f['match'];
        [$home, $away] = [$match->homeEntry->player->user, $match->awayEntry->player->user];
        app(MatchResultReportService::class)->submitReport($match, $home, 10, 4, self::COMMENT);
        $this->adminResult($f['category'], $match->fresh(), $f['admin'], 'scheduled');
        $this->resolve($f, $match, 'result_report');
        $evidence = $this->evidence();

        foreach ([$away, $home] as $user) {
            Sanctum::actingAs($user);
            $this->getJson("/api/v1/matches/{$match->id}/workflow")->assertOk()
                ->assertJsonPath('data.workflow.can_report', false)->assertJsonPath('data.workflow.blocked_reason', 'incident_closed')
                ->assertJsonPath('data.workflow.my_report', null)->assertJsonPath('data.workflow.opposite_report', null)
                ->assertDontSee(self::COMMENT);
            $this->assertNull(collect($this->getJson('/api/v1/me/matches/pending-actions')->assertOk()->json('data'))
                ->firstWhere('match.id', $match->id));
        }
        $this->assertWriterRejects(MatchResultReportService::CLOSED_MESSAGE,
            fn () => app(MatchResultReportService::class)->submitReport($match->fresh(), $away, null, null, null, confirmOpposite: true));
        $this->assertWriterRejects(MatchResultReportService::CLOSED_MESSAGE,
            fn () => app(MatchResultReportService::class)->submitReport($match->fresh(), $away, 4, 10, null));
        $this->assertSame($evidence, $this->evidence(), 'La evidencia original no cambia.');
    }

    public function test_withdrawal_resolved_fixtures_never_republish_report_scores_or_comments(): void
    {
        $f = $this->league();
        [$category, $admin, $match] = [$f['category'], $f['admin'], $f['match']];
        $entry = $match->home_entry_id;
        [$home, $away] = [$match->homeEntry->player->user, $match->awayEntry->player->user];
        app(MatchResultReportService::class)->submitReport($match, $home, 10, 4, self::COMMENT);
        $this->adminResult($category, $match->fresh(), $admin, 'scheduled');
        $this->resolve($f, $match, 'result_report');

        // A genuine result reported by both sides, later annulled as a legacy assignment.
        $annulled = GameMatch::query()->whereIn('id', $f['matches']->modelKeys())->whereKeyNot($match->id)
            ->where(fn ($query) => $query->where('home_entry_id', $entry)->orWhere('away_entry_id', $entry))->orderBy('id')->firstOrFail();
        $target = app(MatchResultService::class)->getTargetScore($annulled);
        foreach ([$annulled->homeEntry->player->user, $annulled->awayEntry->player->user] as $user) {
            app(MatchResultReportService::class)->submitReport($annulled->fresh(), $user, $target, 2, self::COMMENT.' anulado');
        }
        $this->assertSame('validated', $annulled->fresh()->status->value);

        $service = app(CategoryEntryWithdrawalService::class);
        $preview = $service->preview($category->id, $entry, legacyAnnulledIds: [$annulled->id]);
        $this->assertTrue($preview['eligible'], json_encode($preview['blocked']));
        $evidence = $this->evidence();
        $service->confirm($category->id, $entry, $admin, 'Retirada', $preview['digest'], true,
            array_column($preview['proposed_not_played'], 'id'), legacyAnnulledIds: [$annulled->id], attestPastOrUndatedNotPlayed: true);

        foreach ([$match, $annulled] as $resolved) {
            foreach ([$resolved->homeEntry->player->user, $resolved->awayEntry->player->user] as $user) {
                Sanctum::actingAs($user);
                $this->getJson("/api/v1/matches/{$resolved->id}/workflow")->assertOk()
                    ->assertJsonPath('data.workflow.blocked_reason', 'league_withdrawal')->assertJsonPath('data.workflow.can_report', false)
                    ->assertJsonPath('data.workflow.my_report', null)->assertJsonPath('data.workflow.same_side_report_by_teammate', null)
                    ->assertJsonPath('data.workflow.opposite_report', null)->assertDontSee(self::COMMENT);
            }
        }
        $this->assertSame($evidence['match_result_reports'], $this->evidence()['match_result_reports']);
        $this->assertSame($evidence['league_incident_resolutions'], $this->evidence()['league_incident_resolutions']);
    }

    /** @return array<string, mixed> */
    private function league(): array
    {
        $f = $this->createReadySinglesLeague(4, instrumented: true, completed: false);
        foreach ($f['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $f['category']->id, 'player_id' => $player->id, 'status' => 'approved']);
        }

        return $f + ['admin' => $this->createActiveAdmin(), 'match' => $f['matches']->first()];
    }

    private function adminResult(Category $category, GameMatch $match, User $admin, string $status): void
    {
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date),
            $match->venue_id, $status, null, null, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function resolve(array $f, GameMatch $match, string $type): void
    {
        $service = app(LeagueIncidentResolutionService::class);
        $preview = $service->preview($f['category']->id, $match->id, $type);
        $this->assertTrue($preview['eligible'], json_encode($preview['blockers']));
        $service->resolve($f['category']->id, $match->id, $type, $f['admin'], 'Cierre administrativo', $preview['digest'], $preview['open_ids']);
    }

    private function assertWriterRejects(string $message, callable $write): void
    {
        try {
            $write();
            $this->fail('El writer debía rechazar la acción.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    private function evidence(): array
    {
        $tables = ['league_incident_resolutions', 'match_result_reports', 'match_reschedule_requests'];

        return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), $tables));
    }
}
