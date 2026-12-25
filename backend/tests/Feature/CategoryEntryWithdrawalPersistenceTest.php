<?php

namespace Tests\Feature;

use App\Enums\GameMatchStatus;
use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryEntryWithdrawalMatch;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryEntryService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesCategoryParticipantFixtures;
use Tests\TestCase;

class CategoryEntryWithdrawalPersistenceTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesCategoryParticipantFixtures;
    use DatabaseTruncation;

    public function test_withdrawal_evidence_round_trips_through_its_relations(): void
    {
        $fixture = $this->fixture('doubles', 'validated');
        $withdrawal = $this->withdraw($fixture, ['affected_player_id' => $fixture['partner']->id]);
        $evidence = $this->annul($withdrawal, $fixture['match']);

        $entry = $fixture['entry']->fresh();
        $this->assertSame(CategoryEntryService::WITHDRAWN, $entry->status);
        $this->assertTrue($entry->withdrawal->is($withdrawal));
        $this->assertTrue($withdrawal->affectedPlayer->is($fixture['partner']));
        $this->assertSame($fixture['admin']->id, $withdrawal->actor->id);
        $this->assertTrue($withdrawal->matches->sole()->is($evidence));
        $this->assertSame(GameMatchStatus::VALIDATED, $evidence->fresh()->previous_status);
        $this->assertSame([12, 3], [$evidence->fresh()->previous_home_score, $evidence->fresh()->previous_away_score]);
        $this->assertTrue($evidence->gameMatch->is($fixture['match']));
    }

    public function test_one_withdrawal_per_entry_and_one_evidence_row_per_match(): void
    {
        $fixture = $this->fixture('singles');
        $withdrawal = $this->withdraw($fixture);
        $this->notPlayed($withdrawal, $fixture['match']);

        $this->assertQueryFails(1062, fn () => $this->withdraw($fixture, [], false));

        $other = $this->fixture('singles');
        $otherWithdrawal = $this->withdraw($other);
        $this->assertQueryFails(1062, fn () => $this->notPlayed($otherWithdrawal, $fixture['match']));
    }

    #[DataProvider('invalidWithdrawals')]
    public function test_withdrawal_checks_reject_blank_reasons_and_malformed_digests(array $attributes): void
    {
        $fixture = $this->fixture('singles');

        $this->assertQueryFails(4025, fn () => $this->withdraw($fixture, $attributes));
        $this->assertSame(0, CategoryEntryWithdrawal::query()->count());
    }

    public static function invalidWithdrawals(): array
    {
        return [
            'blank reason' => [['reason' => "  \t "]],
            'short digest' => [['confirmed_digest' => str_repeat('a', 63)]],
            'uppercase digest' => [['confirmed_digest' => str_repeat('A', 64)]],
            'non hex digest' => [['confirmed_digest' => str_repeat('g', 64)]],
        ];
    }

    #[DataProvider('invalidEvidence')]
    public function test_evidence_check_keeps_each_action_tied_to_its_previous_state(array $attributes): void
    {
        $fixture = $this->fixture('singles', 'validated');
        $withdrawal = $this->withdraw($fixture);
        $valid = [
            'action' => CategoryEntryWithdrawalMatch::LEGACY_ANNULLED,
            'previous_status' => 'validated',
            'previous_home_score' => 10,
            'previous_away_score' => 0,
            'previous_winner_entry_id' => $fixture['entry']->id,
        ];

        $this->assertQueryFails(4025, fn () => $this->evidence($withdrawal, $fixture['match'], array_merge($valid, $attributes)));
        $this->assertSame(0, CategoryEntryWithdrawalMatch::query()->count());
    }

    public static function invalidEvidence(): array
    {
        $notPlayed = ['action' => 'not_played', 'previous_status' => 'scheduled', 'previous_home_score' => null, 'previous_away_score' => null, 'previous_winner_entry_id' => null];

        return [
            'annulled without score' => [['previous_home_score' => null, 'previous_away_score' => null]],
            'annulled tied score' => [['previous_away_score' => 10]],
            'annulled without winner' => [['previous_winner_entry_id' => null]],
            'annulled from scheduled' => [['previous_status' => 'scheduled']],
            'not played from validated' => [array_merge($notPlayed, ['previous_status' => 'validated'])],
            'not played from submitted' => [array_merge($notPlayed, ['previous_status' => 'submitted'])],
            'not played from under review' => [array_merge($notPlayed, ['previous_status' => 'under_review'])],
            'not played from cancelled' => [array_merge($notPlayed, ['previous_status' => 'cancelled'])],
            'not played with score' => [array_merge($notPlayed, ['previous_home_score' => 10, 'previous_away_score' => 0])],
            'not played with author' => [array_merge($notPlayed, ['previous_submitted_by' => 'actor'])],
            'not played with validator' => [array_merge($notPlayed, ['previous_validated_by' => 'actor'])],
        ];
    }

    public function test_postponed_fixtures_and_genuine_actors_are_valid_evidence(): void
    {
        $fixture = $this->fixture('singles', 'postponed');
        $withdrawal = $this->withdraw($fixture);
        $this->notPlayed($withdrawal, $fixture['match'], 'postponed');

        $legacy = $this->fixture('singles', 'validated');
        $legacyWithdrawal = $this->withdraw($legacy);
        $this->annul($legacyWithdrawal, $legacy['match'], [
            'previous_submitted_by' => User::factory()->create()->id,
            'previous_validated_by' => User::factory()->create()->id,
        ]);

        $this->assertSame(2, CategoryEntryWithdrawalMatch::query()->count());
    }

    public function test_foreign_keys_reject_unknown_references_and_restrict_actor_deletion(): void
    {
        $fixture = $this->fixture('singles', 'validated');
        $submitter = User::factory()->create();
        $validator = User::factory()->create();
        $affected = Player::factory()->create();
        $withdrawal = $this->withdraw($fixture, ['affected_player_id' => $affected->id]);
        $this->annul($withdrawal, $fixture['match'], [
            'previous_submitted_by' => $submitter->id,
            'previous_validated_by' => $validator->id,
        ]);

        $this->assertQueryFails(1452, fn () => $this->withdraw($this->fixture('singles'), ['actor_user_id' => 999999]));
        $this->assertQueryFails(1452, fn () => $this->evidence($withdrawal, $this->fixture('singles')['match'], ['game_match_id' => 999999]));

        foreach ([$fixture['admin'], $submitter, $validator] as $user) {
            $this->assertQueryFails(1451, fn () => DB::table('users')->where('id', $user->id)->delete());
        }
        $this->assertQueryFails(1451, fn () => DB::table('players')->where('id', $affected->id)->delete());
        $this->assertSame(1, CategoryEntryWithdrawalMatch::query()->count());
    }

    #[DataProvider('protectedEntryShapes')]
    public function test_withdrawn_entries_without_matches_cannot_be_deleted(string $type, string $path, string $shape): void
    {
        $fixture = $this->fixture($type);
        $round = $fixture['match']->round;
        $fixture['match']->delete();
        $round->delete();
        if ($shape !== 'record only') {
            $fixture['entry']->update(['status' => CategoryEntryService::WITHDRAWN]);
        }
        if ($shape !== 'status only') {
            $this->withdraw($fixture, [], false);
        }
        $before = $this->history();

        $this->attemptDeletion($path, $fixture);

        $this->assertSame($before, $this->history());
    }

    public static function protectedEntryShapes(): array
    {
        $cases = [];
        foreach (['singles' => ['registration', 'player', 'entry_player'], 'doubles' => ['team', 'entry_team', 'player']] as $type => $paths) {
            foreach ($paths as $path) {
                foreach (['withdrawn', 'status only', 'record only'] as $shape) {
                    $cases["{$type} {$path} {$shape}"] = [$type, $path, $shape];
                }
            }
        }

        return $cases;
    }

    public function test_previous_winner_evidence_protects_its_entry(): void
    {
        $fixture = $this->fixture('singles', 'validated');
        $withdrawal = $this->withdraw($fixture);
        $legacyWinner = CategoryEntry::factory()->playerEntry()->create(['category_id' => $fixture['category']->id]);
        // Incoherent legacy winner: no live match references it any more.
        $this->annul($withdrawal, $fixture['match'], ['previous_winner_entry_id' => $legacyWinner->id]);
        $before = $this->history();

        $this->attemptDeletion('entry_player', ['category' => $fixture['category'], 'player' => $legacyWinner->player]);

        $this->assertSame($before, $this->history());
    }

    public function test_affected_player_evidence_is_rejected_before_the_restrict_key(): void
    {
        $fixture = $this->fixture('doubles');
        $outsider = Player::factory()->create();
        // Inconsistent data: the service will only record members, but deletion must still fail closed.
        $this->withdraw($fixture, ['affected_player_id' => $outsider->id]);
        $before = $this->history();

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('admin.players.destroy', $outsider))
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');

        $this->assertSame($before, $this->history());
    }

    #[DataProvider('protectedUserRoles')]
    public function test_withdrawal_and_preserved_result_actors_cannot_be_deleted(string $role): void
    {
        $fixture = $this->fixture('singles', 'validated');
        $user = User::factory()->create();
        $withdrawal = $this->withdraw($fixture, $role === 'actor' ? ['actor_user_id' => $user->id] : []);
        $this->annul($withdrawal, $fixture['match'], match ($role) {
            'previous_submitted_by' => ['previous_submitted_by' => $user->id],
            'previous_validated_by' => ['previous_validated_by' => $user->id],
            default => [],
        });
        $admin = User::factory()->admin()->create();
        $before = $this->history();

        $this->actingAs($admin)
            ->delete(route('admin.users.destroy', $user))
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');
        $this->actingAs($admin)
            ->deleteJson(route('admin.users.destroy', $user))
            ->assertStatus(409)
            ->assertExactJson(['message' => CompetitiveHistoryDeletionBlockedException::MESSAGE, 'data' => null]);

        $this->assertModelExists($user);
        $this->assertSame($before, $this->history());
    }

    public static function protectedUserRoles(): array
    {
        return [
            'actor' => ['actor'],
            'previous_submitted_by' => ['previous_submitted_by'],
            'previous_validated_by' => ['previous_validated_by'],
        ];
    }

    public function test_registration_flow_neither_reuses_nor_duplicates_a_withdrawn_entry(): void
    {
        $fixture = $this->fixture('singles');
        $this->withdraw($fixture);
        $entries = app(CategoryEntryService::class);

        try {
            DB::transaction(function () use ($entries, $fixture): void {
                $lock = $entries->lockForParticipantMutation($fixture['category']);
                $entries->ensureForPlayer($lock, $fixture['player']->id);
            });
            $this->fail('Una entrada retirada no debe reutilizarse.');
        } catch (CategoryEntryIntegrityException) {
        }

        $this->assertSame(CategoryEntryService::WITHDRAWN, $fixture['entry']->fresh()->status);
        $this->assertSame(1, CategoryEntry::query()->where('player_id', $fixture['player']->id)->count());
    }

    public function test_category_deletion_preserves_withdrawal_evidence_without_changes(): void
    {
        $fixture = $this->fixture('doubles', 'validated');
        $withdrawal = $this->withdraw($fixture, ['affected_player_id' => $fixture['player']->id]);
        $this->annul($withdrawal, $fixture['match']);
        $notPlayed = $this->match($fixture, 'scheduled');
        $this->notPlayed($withdrawal, $notPlayed);

        $this->actingAs(User::factory()->admin()->create())
            ->delete(route('admin.categories.destroy', $fixture['category']))
            ->assertSessionHas('error', CategoryDeletionConflictException::PROTECTED_MESSAGE)
            ->assertSessionMissing('success');

        $this->assertModelExists($fixture['category']);
        $this->assertSame(1, CategoryEntryWithdrawal::query()->count());
        $this->assertSame(2, CategoryEntryWithdrawalMatch::query()->count());
        $this->assertModelExists($fixture['admin']);
        $this->assertModelExists($fixture['player']);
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
        $admin = User::factory()->admin()->create();
        $fixture = compact('category', 'player', 'partner', 'entry', 'opponent', 'admin');
        $fixture['match'] = $this->match($fixture, $status);

        return $fixture;
    }

    private function match(array $fixture, string $status): GameMatch
    {
        $validated = $status === 'validated';
        $doubles = $fixture['entry']->entry_type === 'team';

        return GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $fixture['category']->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday'])->id,
            'home_entry_id' => $fixture['entry']->id,
            'away_entry_id' => $fixture['opponent']->id,
            'status' => $status,
            'home_score' => $validated ? ($doubles ? 12 : 10) : null,
            'away_score' => $validated ? 3 : null,
            'winner_entry_id' => $validated ? $fixture['entry']->id : null,
        ]);
    }

    private function withdraw(array $fixture, array $attributes = [], bool $markEntry = true): CategoryEntryWithdrawal
    {
        $withdrawal = CategoryEntryWithdrawal::query()->create(array_merge([
            'category_entry_id' => $fixture['entry']->id,
            'actor_user_id' => $fixture['admin']->id,
            'affected_player_id' => null,
            'reason' => 'Abandono comunicado por el participante.',
            'confirmed_digest' => hash('sha256', 'preview-'.$fixture['entry']->id),
            'withdrawn_at' => now(),
        ], $attributes));

        if ($markEntry) {
            $fixture['entry']->update(['status' => CategoryEntryService::WITHDRAWN]);
        }

        return $withdrawal;
    }

    private function notPlayed(CategoryEntryWithdrawal $withdrawal, GameMatch $match, string $previous = 'scheduled'): CategoryEntryWithdrawalMatch
    {
        return $this->evidence($withdrawal, $match, [
            'action' => CategoryEntryWithdrawalMatch::NOT_PLAYED,
            'previous_status' => $previous,
        ]);
    }

    private function annul(CategoryEntryWithdrawal $withdrawal, GameMatch $match, array $attributes = []): CategoryEntryWithdrawalMatch
    {
        return $this->evidence($withdrawal, $match, array_merge([
            'action' => CategoryEntryWithdrawalMatch::LEGACY_ANNULLED,
            'previous_status' => $match->status->value,
            'previous_home_score' => $match->home_score,
            'previous_away_score' => $match->away_score,
            'previous_winner_entry_id' => $match->winner_entry_id,
        ], $attributes));
    }

    private function evidence(CategoryEntryWithdrawal $withdrawal, GameMatch $match, array $attributes): CategoryEntryWithdrawalMatch
    {
        foreach (['previous_submitted_by', 'previous_validated_by'] as $column) {
            if (($attributes[$column] ?? null) === 'actor') {
                $attributes[$column] = $withdrawal->actor_user_id;
            }
        }

        return CategoryEntryWithdrawalMatch::query()->create(array_merge([
            'withdrawal_id' => $withdrawal->id,
            'game_match_id' => $match->id,
        ], $attributes));
    }

    private function assertQueryFails(int $code, callable $write): void
    {
        try {
            DB::transaction(fn () => $write());
            $this->fail("La base de datos debía rechazar la escritura con {$code}.");
        } catch (QueryException $exception) {
            $this->assertSame($code, $exception->errorInfo[1]);
        }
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
                $this->fail('La eliminación de evidencia de retirada debe rechazarse.');
            } catch (CompetitiveHistoryDeletionBlockedException $exception) {
                $this->assertSame(CompetitiveHistoryDeletionBlockedException::MESSAGE, $exception->getMessage());
            }

            return;
        }

        $url = match ($path) {
            'registration' => route('admin.categories.registrations.destroy', [$fixture['category'], CategoryRegistration::where('category_id', $fixture['category']->id)->where('player_id', $fixture['player']->id)->sole()]),
            'team' => route('admin.categories.teams.destroy', [$fixture['category'], $fixture['entry']->team_id]),
            default => route('admin.players.destroy', $fixture['player']),
        };

        $this->actingAs(User::factory()->admin()->create())->delete($url)
            ->assertRedirect()
            ->assertSessionHas('error', CompetitiveHistoryDeletionBlockedException::MESSAGE)
            ->assertSessionMissing('success');
    }

    private function history(): array
    {
        $snapshot = [];
        foreach (['players', 'category_registrations', 'teams', 'team_members', 'category_entries', 'rounds', 'game_matches', 'category_entry_withdrawals', 'category_entry_withdrawal_matches'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $snapshot;
    }
}
