<?php

namespace Tests\Feature;

use App\Enums\GameMatchStatus;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialCupWinner;
use App\Models\CategoryOfficialLeagueRow;
use App\Models\CategoryOfficialResult;
use App\Models\CategoryOfficialResultMatchSnapshot;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryEntryService;
use App\Services\GenerateLeagueScheduleService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesCategoryParticipantFixtures;
use Tests\TestCase;

class CompetitiveParticipantDeletionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesCategoryParticipantFixtures;
    use DatabaseTruncation;

    #[DataProvider('destructivePaths')]
    public function test_deletion_preserves_every_match_status_and_its_history(string $path, string $status): void
    {
        $fixture = $this->fixture(str_contains($path, 'team') ? 'doubles' : 'singles', $status);
        $this->addAuthoredHistory($fixture['match'], $fixture['player']);
        $before = $this->history();

        $this->attemptDeletion($path, $fixture);

        $this->assertSame($before, $this->history());
    }

    public static function destructivePaths(): array
    {
        $cases = [];
        foreach (['registration', 'team', 'player', 'team_player', 'entry_player', 'entry_team'] as $path) {
            foreach (GameMatchStatus::cases() as $status) {
                $cases[$path.' '.$status->value] = [$path, $status->value];
            }
        }

        return $cases;
    }

    #[DataProvider('entryReferences')]
    public function test_away_and_winner_only_references_also_prevent_entry_deletion(string $column): void
    {
        $fixture = $this->fixture('singles');
        $target = CategoryEntry::factory()->playerEntry()->create(['category_id' => $fixture['category']->id]);
        $fixture['match']->update([$column => $target->id]);
        $fixture['entry'] = $target;
        $fixture['player'] = $target->player;
        $before = $this->history();

        $this->attemptDeletion('entry_player', $fixture);

        $this->assertSame($before, $this->history());
    }

    public static function entryReferences(): array
    {
        return ['away' => ['away_entry_id'], 'winner only' => ['winner_entry_id']];
    }

    #[DataProvider('authorshipPaths')]
    public function test_authorship_alone_prevents_player_and_user_cascades(string $table, bool $deleteUser): void
    {
        $fixture = $this->fixture('singles');
        $author = Player::factory()->create();
        $this->addAuthoredHistory($fixture['match'], $author, [$table]);
        $user = $author->user;
        if ($deleteUser) {
            // An admin can relink a Player: the original user remains an author.
            $author->update(['user_id' => User::factory()->create()->id]);
        }
        $before = $this->history();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route($deleteUser ? 'admin.users.destroy' : 'admin.players.destroy', $deleteUser ? $user : $author))
            ->assertRedirect()
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');

        $this->assertSame($before, $this->history());
        $this->assertModelExists($author);
        $this->assertModelExists($user);
    }

    public static function authorshipPaths(): array
    {
        return [
            'player report' => ['match_result_reports', false],
            'player reschedule' => ['match_reschedule_requests', false],
            'user report' => ['match_result_reports', true],
            'user reschedule' => ['match_reschedule_requests', true],
        ];
    }

    #[DataProvider('officialParts')]
    public function test_current_official_protection_still_takes_precedence(string $part): void
    {
        foreach (['registration', 'team', 'player', 'team_player'] as $path) {
            $fixture = $this->fixture(str_contains($path, 'team') ? 'doubles' : 'singles');
            CategoryOfficialResult::factory()->create([
                'category_id' => $fixture['category']->id,
                'competition_part' => $part,
            ]);
            $before = $this->history();

            $this->actingAs(User::factory()->admin()->create())
                ->delete($this->deletionUrl($path, $fixture))
                ->assertSessionHas('error', OfficialResultMutationBlockedException::MESSAGE);

            $this->assertSame($before, $this->history());
        }
    }

    public static function officialParts(): array
    {
        return ['league' => ['league'], 'cup' => ['cup']];
    }

    #[DataProvider('historicalReferences')]
    public function test_reopened_official_identity_and_match_evidence_are_preserved(string $kind): void
    {
        $fixture = $this->fixture($kind === 'team' ? 'doubles' : 'singles');
        // Reopened snapshots retain source IDs even if live matches are gone.
        $fixture['match']->delete();
        $result = CategoryOfficialResult::factory()->reopened()->create([
            'category_id' => $fixture['category']->id,
            'competition_part' => $kind === 'team' ? 'cup' : 'league',
        ]);
        $entry = $fixture['entry'];
        if ($kind === 'match') {
            CategoryOfficialResultMatchSnapshot::factory()->create([
                'official_result_id' => $result->id,
                'home_entry_id' => $entry->id,
                'away_entry_id' => $entry->id + 100000,
                'winner_entry_id' => $entry->id,
            ]);
        } else {
            $model = $kind === 'player' ? CategoryOfficialLeagueRow::class : CategoryOfficialCupWinner::class;
            $model::factory()->create([
                'official_result_id' => $result->id,
                'source_entry_id' => $entry->id,
                'entry_type' => $entry->entry_type,
                'source_player_id' => $entry->player_id,
                'source_team_id' => $entry->team_id,
            ]);
        }
        $before = $this->history();

        $this->attemptDeletion($kind === 'team' ? 'team' : 'registration', $fixture);

        $this->assertSame($before, $this->history());
    }

    public static function historicalReferences(): array
    {
        return ['league player' => ['player'], 'cup team' => ['team'], 'match snapshot' => ['match']];
    }

    public function test_team_deletion_cannot_cascade_through_an_incoherent_entry_in_another_category(): void
    {
        $fixture = $this->fixture('doubles');
        $other = $this->fixture('doubles');
        // The database identity constraint does not check the team's category.
        $other['entry']->update(['team_id' => $fixture['entry']->team_id]);
        $fixture['match']->delete();
        $before = $this->history();

        $this->actingAs(User::factory()->admin()->create())
            ->delete($this->deletionUrl('team', $fixture))
            ->assertRedirect()
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');

        $this->assertSame($before, $this->history());
    }

    public function test_historical_source_ids_protect_player_and_team_even_without_live_entries(): void
    {
        foreach (['singles', 'doubles'] as $type) {
            $fixture = $this->fixture($type);
            $fixture['match']->delete();
            $fixture['entry']->delete();
            $result = CategoryOfficialResult::factory()->reopened()->create([
                'category_id' => $fixture['category']->id,
            ]);
            CategoryOfficialLeagueRow::factory()->create([
                'official_result_id' => $result->id,
                'source_entry_id' => $fixture['entry']->id,
                'entry_type' => $fixture['entry']->entry_type,
                'source_player_id' => $fixture['entry']->player_id,
                'source_team_id' => $fixture['entry']->team_id,
            ]);
            $before = $this->history();

            $this->attemptDeletion($type === 'doubles' ? 'team' : 'player', $fixture);
            if ($type === 'doubles') {
                $this->attemptDeletion('team_player', $fixture);
            }

            $this->assertSame($before, $this->history());
        }
    }

    public function test_unused_participants_can_be_deleted_even_when_the_category_only_has_cup_matches(): void
    {
        foreach (['singles', 'doubles'] as $type) {
            $fixture = $this->fixture($type);
            $category = $fixture['category'];
            $fixture['match']->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal']);
            $player = $this->registeredPlayer($category);
            if ($type === 'singles') {
                CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id, 'player_id' => $player->id]);
            } else {
                $team = $this->doublesTeam($category)['team'];
                CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team->id]);
                $this->actingAs(User::factory()->admin()->create())
                    ->delete(route('admin.categories.teams.destroy', [$category, $team]))
                    ->assertSessionHas('success');
                $this->assertModelMissing($team);
            }

            $registration = CategoryRegistration::where('category_id', $category->id)->where('player_id', $player->id)->sole();
            $this->actingAs(User::factory()->admin()->create())
                ->delete(route('admin.categories.registrations.destroy', [$category, $registration]))
                ->assertSessionHas('success');
            $this->assertModelMissing($registration);

            $this->delete(route('admin.players.destroy', $player))->assertSessionHas('success');
            $this->assertModelMissing($player);
            $this->assertModelExists($fixture['match']);
        }
    }

    public function test_unused_team_entry_deletion_remains_available_but_members_need_the_team_removed(): void
    {
        $fixture = $this->fixture('doubles');
        $round = $fixture['match']->round;
        $fixture['match']->delete();
        $round->delete();
        $teamId = $fixture['entry']->team_id;
        $entries = app(CategoryEntryService::class);
        DB::transaction(function () use ($entries, $fixture, $teamId): void {
            $lock = $entries->lockForParticipantMutation($fixture['category']);
            $this->assertSame(1, $entries->deleteForTeam($lock, $teamId));
            $this->assertSame(0, $entries->deleteForTeam($lock, $teamId));
        });
        $admin = User::factory()->admin()->create();
        $before = $this->history();

        // The team row still belongs to the category: deleting a member would leave it incomplete.
        $this->actingAs($admin)
            ->delete(route('admin.players.destroy', $fixture['player']))
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::TEAM_MEMBER_MESSAGE)
            ->assertSessionMissing('success');
        $this->assertSame($before, $this->history());

        $this->actingAs($admin)
            ->delete(route('admin.categories.teams.destroy', [$fixture['category'], $teamId]))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->delete(route('admin.players.destroy', $fixture['player']))->assertSessionHas('success');
        $this->assertModelMissing($fixture['player']);
        $this->assertModelExists($fixture['partner']);
    }

    #[DataProvider('isolatedMatchReferences')]
    public function test_match_references_alone_block_participant_deletion(string $path, string $status): void
    {
        $type = in_array($path, ['registration', 'player', 'entry_player'], true) ? 'singles' : 'doubles';
        $fixture = $this->fixture($type, $status);
        if ($type === 'singles' && $status === 'validated') {
            // A genuine 10-0 is a valid singles result and must stay intact.
            $fixture['match']->update(['home_score' => 10, 'away_score' => 0]);
        }
        if ($path === 'partner') {
            $fixture['player'] = $fixture['partner'];
        }
        $this->assertSame(0, DB::table('match_result_reports')->count() + DB::table('match_reschedule_requests')->count());
        $before = $this->history();

        $this->attemptDeletion($path === 'partner' ? 'team_player' : $path, $fixture);

        $this->assertSame($before, $this->history());
        $match = $fixture['match']->fresh();
        $this->assertSame($status, $match->status->value);
        if ($type === 'singles' && $status === 'validated') {
            $this->assertSame([10, 0, $fixture['entry']->id], [$match->home_score, $match->away_score, (int) $match->winner_entry_id]);
        }
    }

    public static function isolatedMatchReferences(): array
    {
        $cases = [];
        foreach (['registration', 'player', 'entry_player', 'team', 'team_player', 'partner', 'entry_team'] as $path) {
            foreach (['scheduled', 'validated'] as $status) {
                $cases[$path.' '.$status] = [$path, $status];
            }
        }

        return $cases;
    }

    public function test_non_reporting_partner_cannot_be_deleted_while_the_team_has_matches(): void
    {
        $fixture = $this->fixture('doubles', 'validated');
        $this->addAuthoredHistory($fixture['match'], $fixture['player']);
        $before = $this->history();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('admin.players.destroy', $fixture['partner']))
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');

        $this->assertSame($before, $this->history());
        $this->assertDatabaseHas('team_members', ['team_id' => $fixture['entry']->team_id, 'player_id' => $fixture['partner']->id]);
    }

    #[DataProvider('unusedTeamShapes')]
    public function test_member_of_an_unused_team_can_be_deleted_only_after_removing_the_team(bool $withEntry): void
    {
        $category = $this->categoryOfType('doubles');
        $team = $this->doublesTeam($category);
        if ($withEntry) {
            CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team['team']->id]);
        }
        $admin = User::factory()->admin()->create();
        $before = $this->history();

        $this->actingAs($admin)
            ->delete(route('admin.players.destroy', $team['front']))
            ->assertRedirect()
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::TEAM_MEMBER_MESSAGE)
            ->assertSessionMissing('success');
        $this->actingAs($admin)
            ->deleteJson(route('admin.players.destroy', $team['back']))
            ->assertStatus(409)
            ->assertExactJson(['message' => CompetitiveHistoryDeletionBlockedException::TEAM_MEMBER_MESSAGE, 'data' => null]);
        $this->assertSame($before, $this->history());

        $this->actingAs($admin)
            ->delete(route('admin.categories.teams.destroy', [$category, $team['team']]))
            ->assertSessionHas('success');
        $this->actingAs($admin)
            ->delete(route('admin.players.destroy', $team['front']))
            ->assertRedirect(route('admin.players.index'))
            ->assertSessionHas('success');

        $this->assertModelMissing($team['team']);
        $this->assertModelMissing($team['front']);
        $this->assertModelExists($team['back']);
        $this->assertDatabaseHas('category_registrations', ['category_id' => $category->id, 'player_id' => $team['back']->id]);
        $this->assertSame(0, DB::table('category_entries')->where('category_id', $category->id)->count());
    }

    public static function unusedTeamShapes(): array
    {
        return ['with entry' => [true], 'without entry' => [false]];
    }

    public function test_team_without_category_or_entries_does_not_block_player_deletion(): void
    {
        $category = $this->categoryOfType('doubles');
        $team = $this->doublesTeam($category);
        // A category deletion sets teams.category_id to NULL and leaves no route to remove the team.
        $team['team']->update(['category_id' => null]);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('admin.players.destroy', $team['front']))
            ->assertSessionHas('success');

        $this->assertModelMissing($team['front']);
    }

    public function test_official_guard_precedes_team_membership_feedback(): void
    {
        $category = $this->categoryOfType('doubles');
        $team = $this->doublesTeam($category);
        CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team['team']->id]);
        CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'competition_part' => 'league']);
        $before = $this->history();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('admin.players.destroy', $team['front']))
            ->assertSessionHas('error', OfficialResultMutationBlockedException::MESSAGE);

        $this->assertSame($before, $this->history());
    }

    #[DataProvider('matchAuthorshipColumns')]
    public function test_match_result_authorship_alone_prevents_user_deletion(string $column): void
    {
        $fixture = $this->fixture('singles', 'validated');
        $user = User::factory()->create();
        $fixture['match']->update([$column => $user->id]);
        $this->assertFalse($user->player()->exists());
        $this->assertSame(0, DB::table('match_result_reports')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('match_reschedule_requests')->where('user_id', $user->id)->count());
        $admin = User::factory()->admin()->create();
        $before = $this->history();

        $this->actingAs($admin)
            ->delete(route('admin.users.destroy', $user))
            ->assertRedirect()
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');
        $this->actingAs($admin)
            ->deleteJson(route('admin.users.destroy', $user))
            ->assertStatus(409)
            ->assertExactJson(['message' => CompetitiveHistoryDeletionBlockedException::MESSAGE, 'data' => null]);

        $this->assertSame($before, $this->history());
        $this->assertModelExists($user);
        $this->assertSame($user->id, $fixture['match']->fresh()->{$column});

        // Once no match references the user, the same deletion is allowed.
        $fixture['match']->update([$column => null]);
        $this->actingAs($admin)
            ->delete(route('admin.users.destroy', $user))
            ->assertSessionHas('success');
        $this->assertModelMissing($user);
    }

    public static function matchAuthorshipColumns(): array
    {
        return ['submitted_by' => ['submitted_by'], 'validated_by' => ['validated_by']];
    }

    public function test_json_error_is_controlled_and_admin_authorization_is_preserved(): void
    {
        $fixture = $this->fixture('singles');
        $url = route('admin.players.destroy', $fixture['player']);
        $this->delete($url)->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->create())->delete($url)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->deleteJson($url)
            ->assertStatus(409)
            ->assertExactJson(['message' => CompetitiveHistoryDeletionBlockedException::MESSAGE, 'data' => null]);
        $this->assertModelExists($fixture['match']);
    }

    private function fixture(string $type, string $status = 'scheduled'): array
    {
        $category = $this->categoryOfType($type);
        $team = $type === 'doubles' ? $this->doublesTeam($category) : null;
        $player = $team['front'] ?? $this->registeredPlayer($category);
        $partner = $team['back'] ?? null;
        $entry = $team !== null
            ? CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team['team']->id])
            : CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id, 'player_id' => $player->id]);
        $opponent = $type === 'doubles'
            ? CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $this->doublesTeam($category)['team']->id])
            : CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id, 'player_id' => $this->registeredPlayer($category)->id]);
        $match = GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday'])->id,
            'home_entry_id' => $entry->id,
            'away_entry_id' => $opponent->id,
            'status' => $status,
            'home_score' => $status === 'validated' ? ($type === 'doubles' ? 12 : 10) : null,
            'away_score' => $status === 'validated' ? 3 : null,
            'winner_entry_id' => $status === 'validated' ? $entry->id : null,
        ]);

        return compact('category', 'player', 'partner', 'entry', 'match');
    }

    private function addAuthoredHistory(GameMatch $match, Player $player, array $tables = ['match_result_reports', 'match_reschedule_requests']): void
    {
        foreach ($tables as $table) {
            $attributes = [
                'game_match_id' => $match->id,
                'player_id' => $player->id,
                'user_id' => $player->user_id,
                'side' => 'home',
                'status' => 'submitted',
                'comment' => 'Evidencia que debe conservarse.',
            ];
            DB::table($table)->insert($attributes + ($table === 'match_result_reports'
                ? ['home_score' => 10, 'away_score' => 3]
                : ['requested_scheduled_date' => '2026-11-20 17:00:00', 'requested_venue_id' => $match->venue_id]));
        }
    }

    private function deletionUrl(string $path, array $fixture): string
    {
        return match ($path) {
            'registration' => route('admin.categories.registrations.destroy', [$fixture['category'], CategoryRegistration::where('category_id', $fixture['category']->id)->where('player_id', $fixture['player']->id)->sole()]),
            'team' => route('admin.categories.teams.destroy', [$fixture['category'], $fixture['entry']->team_id]),
            default => route('admin.players.destroy', $fixture['player']),
        };
    }

    private function attemptDeletion(string $path, array $fixture): void
    {
        if (str_starts_with($path, 'entry_')) {
            try {
                DB::transaction(function () use ($path, $fixture): void {
                    $entries = app(CategoryEntryService::class);
                    $lock = $entries->lockForParticipantMutation($fixture['category']);
                    $path === 'entry_team'
                        ? $entries->deleteForTeam($lock, $fixture['entry']->team_id)
                        : $entries->deleteForPlayer($lock, $fixture['player']->id);
                });
                $this->fail('La eliminación con histórico debe rechazarse.');
            } catch (CompetitiveHistoryDeletionBlockedException $exception) {
                $this->assertSame(CompetitiveHistoryDeletionBlockedException::MESSAGE, $exception->getMessage());
            }

            return;
        }

        $response = $this->actingAs(User::factory()->admin()->create())->delete($this->deletionUrl($path, $fixture));
        $response->assertRedirect()->assertSessionMissing('success');
        if (in_array($path, ['registration', 'team'], true)) {
            // With a League calendar these routes first evaluate whether the
            // entire championship can be rebuilt with the changed cohort.
            $response->assertSessionHas('error', fn (string $message) => $message === GenerateLeagueScheduleService::COMPOSITION_CLOSED
                || str_contains($message, 'historia')
                || str_contains($message, 'primer resultado validado') || str_contains($message, 'regenerar la liga')
                || str_contains($message, 'participantes aprobados'));
        } else {
            $response->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE);
        }
    }

    private function history(): array
    {
        $snapshot = [];
        foreach (['players', 'category_registrations', 'teams', 'team_members', 'category_entries', 'rounds', 'game_matches', 'match_result_reports', 'match_reschedule_requests', 'category_official_results', 'category_official_league_rows', 'category_official_cup_winners', 'category_official_result_match_snapshots'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }
}
