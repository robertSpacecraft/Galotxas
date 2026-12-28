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
 * E6 operation has returned. The entries come from that operation, because a
 * later one may already have replaced its fixtures (G2-N6). It never derives
 * positions or winners.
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

    /**
     * One event per category, delivered together so one generation waits once.
     *
     * @param  array<int, list<int>>  $entryIds  by category: entries that this same generation gave their first calendar
     */
    public function leagueCalendarsAvailable(array $entryIds, ?User $actor): void
    {
        $events = [];
        foreach ($entryIds as $categoryId => $drawn) {
            $events['league-calendar:'.$categoryId] = [
                'data' => ['category_id' => $categoryId],
                'recipients' => fn (): Collection => $this->accountsOf($drawn),
            ];
        }
        $this->dispatcher->afterCommitBatch(NotificationType::LEAGUE_CALENDAR_AVAILABLE, $events, $actor === null ? null : (int) $actor->id);
    }

    /**
     * One event per phase, delivered together so one generation waits once.
     *
     * @param  array<string, list<int>>  $entryIds  by stage: entries that this same generation drew for the first time
     * @param  int|null  $drawId  accredited draw of this generation
     */
    public function cupPhasesGenerated(int $categoryId, array $entryIds, ?int $drawId, ?User $actor): void
    {
        $events = [];
        foreach ($entryIds as $stage => $drawn) {
            $events["cup-phase:{$categoryId}:{$stage}"] = [
                'data' => ['category_id' => $categoryId, 'stage' => $stage],
                'recipients' => fn (): Collection => $this->accountsOf(array_diff($drawn, $this->withdrawnFrom($drawId))),
            ];
        }
        $this->dispatcher->afterCommitBatch(NotificationType::CUP_PHASE_QUALIFIED, $events, $actor === null ? null : (int) $actor->id);
    }

    /**
     * @param  array<int, int>  $entryIds
     * @return Collection<int, int>
     */
    private function accountsOf(array $entryIds): Collection
    {
        return EntryAccounts::userIds(CategoryEntry::query()->with(EntryAccounts::RELATIONS)->whereKey($entryIds)->get());
    }

    /**
     * A final may include an entry that withdrew from this same draw: its
     * fixture is already resolved and there is nothing to announce to it.
     *
     * @return list<int>
     */
    private function withdrawnFrom(?int $drawId): array
    {
        return $drawId === null ? []
            : DB::table('cup_withdrawals')->where('cup_draw_source_id', $drawId)->pluck('category_entry_id')->map(fn ($id): int => (int) $id)->all();
    }
}
