<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GameMatch;
use App\Models\PublicIdentityAuthorization;
use App\Services\CompetitionExport\BuildCategoryCompetitionExportDocumentService;
use App\Services\MatchWritePrecondition;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\PublicIdentityAuthorizationService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

final class CupOperationalHttpTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_played_cup_issues_reopens_and_preserves_four_positions_and_prior_evidence(): void
    {
        config(['public_identity.authorization_enabled' => true]);
        $category = $this->createReadySinglesLeague(4, instrumented: true)['category'];
        $admin = $this->createActiveAdmin();
        $this->actingAs($admin);
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('error');
        $this->assertDatabaseCount('cup_draw_sources', 0);
        $this->post(route('admin.categories.official-results.league.officialize', $category))->assertSessionHas('success');
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('success');

        foreach ($this->cupFixtures($category, 'semifinal') as $match) {
            $this->validateThroughBlade($category, $match);
        }
        $this->post(route('admin.categories.generate-finals', $category))->assertSessionHas('success');
        foreach (['final', 'third_place'] as $stage) {
            $this->validateThroughBlade($category, $this->cupFixtures($category, $stage)[0]);
        }
        $champion = $this->cupFixtures($category, 'final')[0]->winnerEntry->player;
        $champion->update(['birth_date' => now()->subYears(13)->format('Y-m-d'), 'nickname' => 'Alias menor de Copa']);
        $authorization = PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $champion->id]);

        $issue = route('admin.categories.official-results.cup.officialize', $category);
        $this->post($issue)->assertSessionHas('success');
        $first = $category->officialResults()->cup()->sole();
        $detail = route('admin.categories.official-results.show', [$category, $first]);
        $this->get($detail)->assertOk()->assertSeeInOrder(['Campeón', 'Subcampeón', 'Tercero', 'Cuarto'])
            ->assertSee('cup-source-v2');
        $verifier = app(VerifyCupOfficialResult::class);
        $before = $verifier->verify($first->id);
        $this->makePublic($category);
        $api = "/api/v1/categories/{$category->id}/official-results";
        $this->getJson($api)->assertOk()->assertJsonPath('data.cup.version', 1)
            ->assertJsonPath('data.cup.source_schema', 'cup-source-v2')->assertJsonCount(4, 'data.cup.positions')
            ->assertJsonPath('data.cup.champion.public_display_name', 'Alias menor de Copa')
            ->assertJsonPath('data.cup.positions.0.public_display_name', 'Alias menor de Copa');
        app(PublicIdentityAuthorizationService::class)->revoke($authorization, $admin);
        $this->getJson($api)->assertOk()->assertJsonPath('data.cup.champion.public_display_name', 'Participante')
            ->assertDontSee('Alias menor de Copa');
        $this->get(route('admin.categories.official-results.reopen.form', [$category, $first]))->assertOk();
        $this->post(route('admin.categories.official-results.reopen', [$category, $first]), ['reason' => 'Revisión administrativa'])
            ->assertSessionHas('success');
        $this->getJson($api)->assertOk()->assertJsonPath('data.cup', null);
        $this->post($issue)->assertSessionHas('success');
        $this->getJson($api)->assertOk()->assertJsonPath('data.cup.version', 2);
        $this->assertSame($before['source'], $verifier->verify($first->id)['source']);
        $this->assertSame($before['participants'], $verifier->verify($first->id)['participants']);
        $this->get($detail)->assertOk()->assertSee('Reabierto')->assertSee('Cuarto');
        $current = $category->officialResults()->cup()->official()->sole();
        $current->forceFill(['source_digest' => str_repeat('0', 64)])->save();
        $this->getJson($api)->assertStatus(500)->assertExactJson([
            'message' => 'No se ha podido obtener el resultado oficial.',
            'data' => null,
        ]);
        $this->get(route('admin.categories.official-results.show', [$category, $current]))
            ->assertSessionHas('error');
    }

    public function test_walkover_preserves_reservation_and_blocks_player_writes_and_actions(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->makePublic($category);
        $this->actingAs($admin);
        $this->confirmWithdrawal($category, $first->home_entry_id);
        $this->validateThroughBlade($category, $second);
        $this->post(route('admin.categories.generate-finals', $category))->assertSessionHas('success');
        $third = $this->cupFixtures($category, 'third_place')[0];
        $this->assertNull($third->scheduled_date);
        $this->assertNull($third->venue_id);
        $this->validateThroughBlade($category, $this->cupFixtures($category, 'final')[0]);
        $this->post(route('admin.categories.official-results.cup.officialize', $category))->assertSessionHas('success');

        $matchApi = "/api/v1/matches/{$first->id}";
        $public = $this->getJson($matchApi)->assertOk()->assertJsonPath('data.cup_sporting_state.outcome', 'walkover')
            ->assertJsonPath('data.cup_sporting_state.winning_side', 'away')->assertJsonPath('data.home_score', null)
            ->assertJsonPath('data.winner_entry', null)->assertJsonMissingPath('data.cup_sporting_state.reason')
            ->assertDontSee('Motivo confidencial');
        $this->assertNotNull($public->json('data.scheduled_date'));
        $this->getJson("/api/v1/categories/{$category->id}/official-results")->assertOk()
            ->assertJsonPath('data.cup.positions.2.source', 'walkover')->assertJsonCount(4, 'data.cup.positions')
            ->assertDontSee('Motivo confidencial');

        $this->actingAs($first->awayEntry->player->user, 'sanctum');
        $this->getJson("$matchApi/workflow")->assertOk()->assertJsonPath('data.workflow.can_report', false)
            ->assertJsonPath('data.workflow.blocked_reason', 'cup_match_resolved');
        $this->getJson("$matchApi/reschedule-workflow")->assertOk()->assertJsonPath('data.workflow.can_submit', false)
            ->assertJsonPath('data.workflow.can_confirm', false);
        $this->postJson("$matchApi/submit-result", ['home_score' => 4, 'away_score' => 10])->assertConflict();
        $this->assertDatabaseMissing('match_result_reports', ['game_match_id' => $first->id]);
        $actions = $this->getJson('/api/v1/me/matches/pending-actions')->assertOk()->json('data');
        $this->assertNotContains($first->id, array_column(array_column($actions, 'match'), 'id'));
        $this->getJson('/api/v1/me/calendar')->assertOk()->assertSee('walkover');

        $document = app(BuildCategoryCompetitionExportDocumentService::class)->build($category);
        $this->assertSame(2, count(array_filter($document->cupMatches,
            fn ($row) => $row->resultText === 'Resuelto por retirada')));
    }

    public function test_doubles_withdrawal_after_a_genuine_semifinal_and_double_withdrawal_block_issuance(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup(doubles: true);
        $this->actingAs($admin);
        $this->validateThroughBlade($category, $first, 12);
        $this->validateThroughBlade($category, $second, 12);
        $member = $first->homeEntry->team->players()->firstOrFail();
        $this->confirmWithdrawal($category, $first->home_entry_id, affected: $member->id);
        $this->post(route('admin.categories.generate-finals', $category))->assertSessionHas('success');
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->assertSame(12, $first->fresh()->home_score);
        $this->assertNull($final->scheduled_date);
        $this->confirmWithdrawal($category, $third->home_entry_id, count: 2);
        $this->confirmWithdrawal($category, $third->away_entry_id, count: 3);
        $this->post(route('admin.categories.official-results.cup.officialize', $category))
            ->assertSessionHas('official_result_issues', fn ($issues) => str_contains(implode(' ', $issues), 'doble retirada'));
        $this->assertDatabaseCount('cup_official_sources', 0);
        $this->makePublic($category);
        $this->getJson("/api/v1/matches/{$third->id}")->assertOk()
            ->assertJsonPath('data.cup_sporting_state.outcome', 'double_withdrawal')
            ->assertJsonPath('data.cup_sporting_state.winning_side', null);
    }

    public function test_withdrawal_in_a_generated_final_keeps_its_reservation_and_awards_two_positions(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $this->actingAs($admin);
        foreach ([$first, $second] as $semifinal) {
            $this->validateThroughBlade($category, $semifinal);
        }
        $this->post(route('admin.categories.generate-finals', $category))->assertSessionHas('success');
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->validateThroughBlade($category, $third);
        $this->confirmWithdrawal($category, $final->home_entry_id);
        $this->assertSame($final->getRawOriginal('scheduled_date'), $final->fresh()->getRawOriginal('scheduled_date'));
        $this->assertSame($final->venue_id, $final->fresh()->venue_id);
        $this->assertNull($final->fresh()->home_score);
        $this->assertNull($final->fresh()->away_score);
        $rows = fn (): string => DB::table('game_matches')->orderBy('id')->get()->toJson().DB::table('rounds')->orderBy('id')->get()->toJson();
        $before = $rows();
        $this->post(route('admin.categories.generate-finals', $category))->assertSessionMissing('success')
            ->assertSessionHas('error', 'La retirada de Copa protege este partido y su historial.');
        $this->assertSame($before, $rows());
        $this->post(route('admin.categories.official-results.cup.officialize', $category))->assertSessionHas('success');

        $this->makePublic($category);
        $this->getJson("/api/v1/categories/{$category->id}/official-results")->assertOk()
            ->assertJsonPath('data.cup.champion.public_display_name', $final->awayEntry->player->nickname)
            ->assertJsonPath('data.cup.positions.0.source', 'walkover')
            ->assertJsonPath('data.cup.positions.1.source', 'walkover')
            ->assertJsonPath('data.cup.positions.2.source', 'played');
    }

    private function confirmWithdrawal(Category $category, int $entry, int $count = 1, ?int $affected = null): void
    {
        $form = ['operation' => 'withdrawal', 'entry_id' => $entry, 'reason' => 'Motivo confidencial', 'affected_player_id' => $affected];
        $preview = $this->post(route('admin.categories.cup-participation.preview', $category), $form)->assertOk();
        $form['digest'] = $preview->viewData('preview')['digest'];
        $confirm = route('admin.categories.cup-participation.confirm', $category);
        $this->post($confirm, $form)->assertSessionHas('success');
        $this->post($confirm, $form)->assertSessionHas('success');
        $this->assertDatabaseCount('cup_withdrawals', $count);
    }

    private function validateThroughBlade(Category $category, GameMatch $match, int $target = 10): void
    {
        $this->patch(route('admin.categories.matches.update', [$category, $match]), [
            'write_precondition' => app(MatchWritePrecondition::class)->token($match, false),
            'scheduled_date' => $match->scheduled_date->format('Y-m-d'),
            'scheduled_time' => $match->scheduled_date->format('H:i'),
            'venue_id' => $match->venue_id,
            'status' => 'validated',
            'home_score' => $target,
            'away_score' => 4,
        ])->assertSessionHas('success');
    }

    private function makePublic(Category $category): void
    {
        $category->championship->season->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->forceFill(['is_public' => true])->save();
    }
}
