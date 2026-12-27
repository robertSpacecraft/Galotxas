<?php

namespace App\Services\Notifications;

use App\Enums\GameMatchStatus;
use App\Enums\NotificationType;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\User;
use Illuminate\Support\Collection;

/** Result events. Their identity is the operation_id of the journal revision. */
class MatchResultNotifier
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function resultRecorded(int $matchId, string $operationId, User $actor): void
    {
        $this->notify(NotificationType::MATCH_RESULT_RECORDED, $matchId, $operationId, $actor);
    }

    public function resultDisputed(int $matchId, string $operationId, User $actor): void
    {
        $this->notify(NotificationType::MATCH_RESULT_DISPUTED, $matchId, $operationId, $actor);
    }

    /** $status is what the resolution left; only "validated" means a result. */
    public function disputeResolved(int $matchId, string $operationId, User $actor, GameMatchStatus $status): void
    {
        $this->notify(NotificationType::MATCH_DISPUTE_RESOLVED, $matchId, $operationId, $actor, ['resolution_status' => $status->value]);
    }

    /** @param  array<string, string>  $extra */
    private function notify(NotificationType $type, int $matchId, string $operationId, User $actor, array $extra = []): void
    {
        $this->dispatcher->afterCommit($type, $operationId, ['match_id' => $matchId, ...$extra],
            fn (): Collection => $this->participantUserIds($matchId), (int) $actor->id);
    }

    /** @return Collection<int, int> */
    private function participantUserIds(int $matchId): Collection
    {
        $match = GameMatch::query()
            ->with(['homeEntry.player', 'homeEntry.team.players', 'awayEntry.player', 'awayEntry.team.players'])
            ->find($matchId);

        return collect([$match?->homeEntry, $match?->awayEntry])->filter()
            ->flatMap(fn (CategoryEntry $entry): Collection => $entry->entry_type === 'team'
                ? collect($entry->team?->players)
                : collect([$entry->player])->filter())
            ->pluck('user_id');
    }
}
