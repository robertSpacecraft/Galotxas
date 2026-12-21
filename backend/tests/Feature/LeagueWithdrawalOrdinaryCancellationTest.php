<?php

namespace Tests\Feature;

use App\Exceptions\CategoryEntryIntegrityException;
use App\Models\Category;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchResultService;
use App\Services\MatchWritePrecondition;
use App\Services\OfficializeLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\TestCase;

/**
 * G0.5b-FIX H02: an ordinary cancellation of the withdrawing entry would stay
 * unresolved forever behind the withdrawal guard. Preview and confirmation
 * block it; the ordinary administrative route restores it first.
 */
final class LeagueWithdrawalOrdinaryCancellationTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private const REASON = 'Abandono comunicado';

    public function test_singles_block_without_writes_and_recover_through_the_ordinary_route(): void
    {
        $f = $this->singles();
        [$category, $admin] = [$f['category'], $f['admin']];
        $entry = $f['matches']->first()->home_entry_id;
        $target = $f['matches']->first();
        $this->adminResult($category, $target, $admin, 'cancelled');
        foreach ($this->matchesWithout($f, [$entry]) as $match) {
            $this->adminResult($category, $match, $admin, 'validated');
        }

        $this->actingAs($admin);
        $preview = $this->preview($category, $entry);
        $this->assertFalse($preview['eligible']);
        $this->assertSame([[$target->id, 'ordinary_cancellation']], $this->blocked($preview));
        $this->assertSame([], $preview['cancelled']);
        $this->post(route('admin.categories.league-withdrawals.preview', $category), ['entry_id' => $entry, 'reason' => self::REASON])
            ->assertOk()->assertSee('Cancelación ordinaria sin causa de retirada')
            ->assertSee(route('admin.categories.show', $category).'#league-match-'.$target->id, false);
        $this->get(route('admin.categories.show', $category))->assertOk()->assertSee('id="league-match-'.$target->id.'"', false);

        $before = $this->tables();
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->form($entry, $preview) + ['attest_past_or_undated' => 1])
            ->assertSessionHas('error', 'Hay partidos bloqueados que deben resolverse antes de retirar la entrada.');
        try {
            app(CategoryEntryWithdrawalService::class)->confirm($category->id, $entry, $admin, self::REASON, $preview['digest'], true,
                array_column($preview['proposed_not_played'], 'id'), attestPastOrUndatedNotPlayed: true);
            $this->fail('La confirmación debía rechazarse.');
        } catch (CategoryEntryIntegrityException $exception) {
            $this->assertSame('Hay partidos bloqueados que deben resolverse antes de retirar la entrada.', $exception->getMessage());
        }
        $this->assertSame($before, $this->tables(), 'El bloqueo no deja escrituras.');

        // The legitimate route: the administrator restores the fixture first.
        $this->bladeStatus($category, $target, 'scheduled');
        $preview = $this->preview($category, $entry);
        $this->assertTrue($preview['eligible']);
        $this->assertContains($target->id, array_column($preview['proposed_not_played'], 'id'));
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->form($entry, $preview) + ['attest_past_or_undated' => 1])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('category_entry_withdrawal_matches', ['game_match_id' => $target->id, 'action' => 'not_played']);
        $this->assertOfficializable($category, $admin);
    }

    public function test_doubles_block_the_pair_and_recover_through_the_ordinary_route(): void
    {
        $f = $this->createReadyDoublesLeague(4, instrumented: true);
        [$category, $admin] = [$f['category'], $this->createActiveAdmin()];
        foreach ($f['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
        }
        $entry = $f['entries'][0]->id;
        $front = $f['teams'][0]->players()->wherePivot('role_in_team', 'front')->sole();
        $target = $f['matches']->first(fn (GameMatch $match): bool => in_array($entry, [$match->home_entry_id, $match->away_entry_id], true));
        $this->adminResult($category, $target->fresh(), $admin, 'cancelled');

        $this->actingAs($admin);
        $preview = $this->preview($category, $entry, $front->id);
        $this->assertFalse($preview['eligible']);
        $this->assertSame([[$target->id, 'ordinary_cancellation']], $this->blocked($preview));
        $before = $this->tables();
        $form = $this->form($entry, $preview) + ['affected_player_id' => $front->id, 'attest_past_or_undated' => 1];
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $form)->assertSessionHas('error');
        $this->assertSame($before, $this->tables(), 'El bloqueo no deja escrituras.');

        $this->bladeStatus($category, $target, 'scheduled');
        $preview = $this->preview($category, $entry, $front->id);
        $this->assertTrue($preview['eligible']);
        $this->assertSame([$target->id], array_column($preview['proposed_not_played'], 'id'));
        $form = $this->form($entry, $preview) + ['affected_player_id' => $front->id, 'attest_past_or_undated' => 1];
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $form)->assertSessionHas('success');
        $this->assertSame(2, $f['teams'][0]->players()->count());
        $this->assertOfficializable($category, $admin);
    }

    public function test_successive_withdrawals_keep_a_caused_cancellation_and_block_only_the_ordinary_one(): void
    {
        $f = $this->singles();
        [$category, $admin] = [$f['category'], $f['admin']];
        $first = $f['matches']->first()->home_entry_id;
        $this->actingAs($admin);
        $preview = $this->preview($category, $first);
        $this->assertTrue($preview['eligible']);
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->form($first, $preview) + ['attest_past_or_undated' => 1])
            ->assertSessionHas('success');

        $second = $f['matches']->first()->away_entry_id;
        $caused = $f['matches']->first()->id;
        $ordinary = $this->matchesWithout($f, [$first])->first(fn (GameMatch $match): bool => in_array($second, [$match->home_entry_id, $match->away_entry_id], true));
        $this->adminResult($category, $ordinary, $admin, 'cancelled');
        foreach ($this->matchesWithout($f, [$first, $second]) as $match) {
            $this->adminResult($category, $match, $admin, 'validated');
        }

        $preview = $this->preview($category, $second);
        $this->assertSame([[$ordinary->id, 'ordinary_cancellation']], $this->blocked($preview));
        $this->assertSame([$caused], array_column($preview['cancelled'], 'id'), 'La cancelación causada por la retirada anterior se conserva.');
        $before = $this->tables();
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->form($second, $preview) + ['attest_past_or_undated' => 1])
            ->assertSessionHas('error');
        $this->assertSame($before, $this->tables());

        $this->bladeStatus($category, $ordinary, 'postponed');
        $preview = $this->preview($category, $second);
        $this->assertTrue($preview['eligible']);
        $this->assertSame([$caused], array_column($preview['cancelled'], 'id'));
        $this->assertContains($ordinary->id, array_column($preview['proposed_not_played'], 'id'));
        $this->post(route('admin.categories.league-withdrawals.confirm', $category), $this->form($second, $preview) + ['attest_past_or_undated' => 1])
            ->assertSessionHas('success');
        $this->assertSame(1, DB::table('category_entry_withdrawal_matches')->where('game_match_id', $caused)->count());
        $this->assertOfficializable($category, $admin);
    }

    /** @return array<string, mixed> */
    private function singles(): array
    {
        $f = $this->createReadySinglesLeague(5, instrumented: true, completed: false);
        foreach ($f['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $f['category']->id, 'player_id' => $player->id, 'status' => 'approved']);
        }

        return $f + ['admin' => $this->createActiveAdmin()];
    }

    private function matchesWithout(array $f, array $entries)
    {
        return GameMatch::query()->whereIn('id', $f['matches']->modelKeys())->whereNotIn('home_entry_id', $entries)
            ->whereNotIn('away_entry_id', $entries)->orderBy('id')->get();
    }

    private function adminResult(Category $category, GameMatch $match, User $admin, string $status): void
    {
        $target = app(MatchResultService::class)->getTargetScore($match);
        $homeWins = $match->home_entry_id < $match->away_entry_id;
        [$home, $away] = $status === 'validated' ? [$homeWins ? $target : 6, $homeWins ? 6 : $target] : [null, null];
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date),
            $match->venue_id, $status, $home, $away, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function bladeStatus(Category $category, GameMatch $match, string $status): void
    {
        $match = $match->fresh();
        $this->patch(route('admin.categories.matches.update', [$category, $match]), [
            'write_precondition' => app(MatchWritePrecondition::class)->token($match, false),
            'scheduled_date' => $match->scheduled_date->format('Y-m-d'),
            'scheduled_time' => $match->scheduled_date->format('H:i'),
            'venue_id' => $match->venue_id,
            'status' => $status,
            'home_score' => null,
            'away_score' => null,
        ])->assertSessionHas('success');
        $this->assertSame($status, $match->fresh()->status->value);
    }

    private function preview(Category $category, int $entry, ?int $affected = null): array
    {
        $response = $this->post(route('admin.categories.league-withdrawals.preview', $category), array_filter([
            'entry_id' => $entry, 'affected_player_id' => $affected, 'reason' => self::REASON,
        ]));
        $this->assertSame(200, $response->getStatusCode(), (string) session('error'));

        return $response->viewData('preview');
    }

    private function form(int $entry, array $preview): array
    {
        return [
            'entry_id' => $entry, 'reason' => self::REASON, 'digest' => $preview['digest'], 'confirm_all_not_played' => 1,
            'not_played_ids' => array_column($preview['proposed_not_played'], 'id'), 'legacy_annulled_ids' => $preview['legacy_annulled_ids'],
        ];
    }

    private function blocked(array $preview): array
    {
        return array_map(fn (array $row): array => [$row['id'], $row['reason']], $preview['blocked']);
    }

    private function tables(): array
    {
        $tables = ['category_entries', 'category_entry_withdrawals', 'category_entry_withdrawal_matches',
            'category_entry_withdrawal_observations', 'game_matches', 'game_match_result_revisions', 'category_official_results'];

        return array_combine($tables, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), $tables));
    }

    private function assertOfficializable(Category $category, User $admin): void
    {
        $readiness = app(EvaluateLeagueOfficializationReadinessService::class)->evaluate($category->fresh());
        $this->assertSame([], $readiness->reasonCodes());
        $result = app(OfficializeLeagueResultService::class)->officialize($category->fresh(), $admin);
        $this->assertNotNull(app(VerifyLeagueOfficialResult::class)->verifyStored($result->id));
    }
}
