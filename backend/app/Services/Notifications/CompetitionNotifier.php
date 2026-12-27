<?php

namespace App\Services\Notifications;

use App\Enums\NotificationType;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\User;
use App\Services\CategoryEntryService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * League withdrawals, league calendars and cup phases. Call it only after the
 * E6 operation has returned. It reads fixtures and entries already accredited
 * by the domain and never derives positions or winners.
 */
class CompetitionNotifier
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /** One event per withdrawal, also for a pair and whatever fixtures it cancels. */
    public function leagueEntryWithdrawn(CategoryEntryWithdrawal $withdrawal, int $categoryId, User $actor): void
    {
        $entryId = (int) $withdrawal->category_entry_id;
        $this->dispatcher->afterCommit(NotificationType::LEAGUE_ENTRY_WITHDRAWN, 'league-withdrawal:'.$withdrawal->id,
            ['withdrawal_id' => (int) $withdrawal->id],
            fn (): Collection => EntryAccounts::userIds(CategoryEntry::query()->with(EntryAccounts::RELATIONS)
                ->where('category_id', $categoryId)
                ->where(fn ($query) => $query->where('status', CategoryEntryService::APPROVED)->orWhere('id', $entryId))->get()),
            (int) $actor->id);
    }

    /** @param  list<int>  $previousEntryIds  entries that already had a calendar before this generation */
    public function leagueCalendarAvailable(int $categoryId, array $previousEntryIds, ?User $actor): void
    {
        $this->dispatcher->afterCommit(NotificationType::LEAGUE_CALENDAR_AVAILABLE, 'league-calendar:'.$categoryId,
            ['category_id' => $categoryId],
            fn (): Collection => $this->newlyDrawn($categoryId, 'league', null, $previousEntryIds),
            $actor === null ? null : (int) $actor->id);
    }

    /** @param  list<int>  $previousEntryIds  entries already drawn in the replaced fixtures of this phase */
    public function cupPhaseGenerated(int $categoryId, string $stage, array $previousEntryIds, ?User $actor): void
    {
        $this->dispatcher->afterCommit(NotificationType::CUP_PHASE_QUALIFIED, "cup-phase:{$categoryId}:{$stage}",
            ['category_id' => $categoryId, 'stage' => $stage],
            fn (): Collection => $this->newlyDrawn($categoryId, 'cup', $stage,
                [...$previousEntryIds, ...$this->withdrawnFromCurrentCup($categoryId)]),
            $actor === null ? null : (int) $actor->id);
    }

    /**
     * @param  list<int>  $excludedEntryIds
     * @return Collection<int, int>
     */
    private function newlyDrawn(int $categoryId, string $type, ?string $stage, array $excludedEntryIds): Collection
    {
        $fixtures = DB::table('game_matches')->join('rounds', 'rounds.id', '=', 'game_matches.round_id')
            ->where('rounds.category_id', $categoryId)->where('rounds.type', $type)
            ->when($stage !== null, fn ($query) => $query->where('rounds.stage', $stage))
            ->get(['game_matches.home_entry_id', 'game_matches.away_entry_id']);
        $entryIds = $fixtures->pluck('home_entry_id')->merge($fixtures->pluck('away_entry_id'))->filter()->unique()->diff($excludedEntryIds);

        return EntryAccounts::userIds(CategoryEntry::query()->with(EntryAccounts::RELATIONS)->whereKey($entryIds->values()->all())->get());
    }

    /**
     * A final may include an entry that withdrew from this same draw: its
     * fixture is already resolved and there is nothing to announce to it.
     *
     * @return list<int>
     */
    private function withdrawnFromCurrentCup(int $categoryId): array
    {
        $draw = DB::table('cup_draw_sources')->where('category_id', $categoryId)->orderByDesc('draw_sequence')->value('id');

        return $draw === null ? []
            : DB::table('cup_withdrawals')->where('cup_draw_source_id', $draw)->pluck('category_entry_id')->map(fn ($id): int => (int) $id)->all();
    }
}
