<?php

namespace App\Services;

use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Participant deletion only; category and ancestor deletion keep their own policy.
 * Withdrawal evidence (G0.2a) is protected history like matches and snapshots.
 */
class CompetitiveHistoryDeletionGuard
{
    public function __construct(private readonly OfficialResultLockService $locks) {}

    /** @param iterable<int> $entryIds */
    public function assertEntriesCanBeDeleted(iterable $entryIds): void
    {
        $this->locks->assertInsideTransaction();
        $ids = collect($entryIds)->all();

        if ($ids === []) {
            return;
        }

        foreach (['game_matches', 'category_official_result_match_snapshots'] as $table) {
            if (DB::table($table)->where(fn ($query) => $query
                ->whereIn('home_entry_id', $ids)
                ->orWhereIn('away_entry_id', $ids)
                ->orWhereIn('winner_entry_id', $ids))->exists()) {
                throw new CompetitiveHistoryDeletionBlockedException;
            }
        }

        // Withdrawal evidence cascades with its entry, even without any match.
        // Current reads are essential for an ambient REPEATABLE READ transaction
        // whose snapshot predates withdrawal (even an entry without fixtures).
        if (CategoryEntry::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['status'])
            ->contains('status', CategoryEntryService::WITHDRAWN)
            || DB::table('category_entry_withdrawals')->whereIn('category_entry_id', $ids)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()
            || DB::table('category_entry_withdrawal_matches')->whereIn('previous_winner_entry_id', $ids)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()
            // B4.1: an irrevocable Cup renunciation is immutable history of its entry.
            || DB::table('cup_renunciations')->whereIn('category_entry_id', $ids)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()
            || DB::table('cup_withdrawals')->whereIn('category_entry_id', $ids)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new CompetitiveHistoryDeletionBlockedException;
        }

        $this->assertNoOfficialIdentityReferences('source_entry_id', $ids);
    }

    /** @return Collection<int, int> */
    public function playerCategoryIds(int $playerId): Collection
    {
        return Category::query()
            ->where(fn ($query) => $query
                ->whereHas('entries', fn ($entries) => $entries
                    ->where('player_id', $playerId)
                    ->orWhereHas('team.players', fn ($players) => $players->where('players.id', $playerId)))
                ->orWhereHas('registrations', fn ($registrations) => $registrations->where('player_id', $playerId))
                ->orWhereHas('teams.players', fn ($players) => $players->where('players.id', $playerId)))
            ->orderBy('id')
            ->pluck('id');
    }

    public function assertTeamCanBeDeleted(int $teamId): void
    {
        $this->locks->assertInsideTransaction();
        // Team deletion cascades through every entry, including incoherent
        // legacy references outside the team's owning category.
        $this->assertEntriesCanBeDeleted(CategoryEntry::query()->where('team_id', $teamId)->orderBy('id')->lockForUpdate()->pluck('id'));
        $this->assertNoOfficialIdentityReferences('source_team_id', [$teamId]);
    }

    /**
     * Caller owns category/competition locks and the Player lock. Player deletion
     * uses READ COMMITTED so rechecks see commits made during lock acquisition.
     * New categories cause a rollback instead of acquiring locks in reverse order.
     * History is checked before team membership so the feedback names the
     * blocking reason that a team deletion could not resolve.
     *
     * @param  Collection<int, int>  $lockedCategoryIds
     */
    public function assertPlayerCanBeDeleted(Player $player, Collection $lockedCategoryIds): void
    {
        $this->locks->assertInsideTransaction();

        if ($this->playerCategoryIds($player->id)->diff($lockedCategoryIds)->isNotEmpty()) {
            throw new CompetitiveHistoryDeletionBlockedException(
                'La participación del jugador ha cambiado durante la operación. Vuelve a intentarlo.'
            );
        }

        $teamIds = DB::table('team_members')->where('player_id', $player->id)->pluck('team_id');
        $entryIds = CategoryEntry::query()
            ->where(fn ($query) => $query->where('player_id', $player->id)->orWhereIn('team_id', $teamIds))
            ->pluck('id');
        $this->assertEntriesCanBeDeleted($entryIds);
        $this->assertNoOfficialIdentityReferences('source_player_id', [$player->id]);
        $this->assertNoOfficialIdentityReferences('source_team_id', $teamIds->all());
        if (DB::table('category_official_result_participants')
            ->whereJsonContains('members_payload', ['player_id' => (int) $player->id])->exists()
            || DB::table('cup_official_participants')
                ->whereJsonContains('members_payload', ['player_id' => (int) $player->id])->exists()) {
            throw new CompetitiveHistoryDeletionBlockedException;
        }
        // The global Player cascade cannot stand in for the category's
        // authorized championship-wide replacement operation.
        if (CategoryEntry::query()->whereKey($entryIds)->whereHas('category.rounds',
            fn ($rounds) => $rounds->where('type', 'league'))->exists()) {
            throw new CompetitiveHistoryDeletionBlockedException;
        }
        foreach ($this->playerCategoryIds($player->id) as $categoryId) {
            app(CategoryEntryService::class)->assertBeforeFirstValidation($categoryId);
        }

        // Authorship has its own cascading FK, even without current membership.
        foreach (['match_result_reports', 'match_reschedule_requests'] as $table) {
            if (DB::table($table)->where('player_id', $player->id)->exists()) {
                throw new CompetitiveHistoryDeletionBlockedException;
            }
        }

        if (DB::table('category_entry_withdrawals')->where('affected_player_id', $player->id)->exists()) {
            throw new CompetitiveHistoryDeletionBlockedException;
        }

        // Without history, the cascade would still leave a one-member team. Teams
        // orphaned by a category deletion and without entries are not competitive
        // and have no deletion workflow, so they do not block.
        if ($teamIds->isNotEmpty() && Team::query()
            ->whereKey($teamIds->all())
            ->where(fn ($query) => $query->whereNotNull('category_id')->orWhereHas('entries'))
            ->exists()) {
            throw new CompetitiveHistoryDeletionBlockedException(
                CompetitiveHistoryDeletionBlockedException::TEAM_MEMBER_MESSAGE
            );
        }
    }

    public function assertUserCanBeDeleted(User $user): void
    {
        $this->locks->assertInsideTransaction();

        // deleteUser owns category/competition locks before locking User. Use
        // current reads here: SET NULL/CASCADE must never erase history hidden
        // by an ambient snapshot, including genuinely preserved results.
        if ($user->player()->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new CompetitiveHistoryDeletionBlockedException(
                'No se puede eliminar el usuario porque tiene un jugador asociado. Puedes desactivarlo.'
            );
        }

        foreach (['match_result_reports', 'match_reschedule_requests'] as $table) {
            if (DB::table($table)->where('user_id', $user->id)
                ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
                throw new CompetitiveHistoryDeletionBlockedException;
            }
        }

        // Result authorship uses SET NULL: deleting the user would erase it.
        if (DB::table('game_matches')->where(fn ($query) => $query
            ->where('submitted_by', $user->id)
            ->orWhere('validated_by', $user->id))->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new CompetitiveHistoryDeletionBlockedException;
        }

        // Withdrawal actors and the result actors they preserve use RESTRICT keys.
        if (DB::table('category_entry_withdrawals')->where('actor_user_id', $user->id)
            ->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()
            || DB::table('category_entry_withdrawal_matches')->where(fn ($query) => $query
                ->where('previous_submitted_by', $user->id)
                ->orWhere('previous_validated_by', $user->id))->orderBy('id')->lockForUpdate()->get(['id'])->isNotEmpty()) {
            throw new CompetitiveHistoryDeletionBlockedException;
        }
    }

    /** @param list<int> $ids */
    private function assertNoOfficialIdentityReferences(string $column, array $ids): void
    {
        foreach (['category_official_league_rows', 'category_official_cup_winners', 'category_official_result_participants', 'cup_official_participants'] as $table) {
            if (DB::table($table)->whereIn($column, $ids)->exists()) {
                throw new CompetitiveHistoryDeletionBlockedException;
            }
        }
    }
}
