<?php

namespace App\Services\Notifications;

use App\Enums\GameMatchStatus;
use App\Enums\NotificationType;
use App\Models\GameMatch;
use App\Models\User;
use Illuminate\Support\Collection;

/** Result and administrative status events. Their identity is the operation_id of the journal revision. */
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

    /** Administrative transition outside a dispute, which already reports the state it leaves. */
    public function statusChanged(int $matchId, string $operationId, User $actor, GameMatchStatus $status): void
    {
        $type = match ($status) {
            GameMatchStatus::POSTPONED => NotificationType::MATCH_POSTPONED,
            GameMatchStatus::CANCELLED => NotificationType::MATCH_CANCELLED,
            default => null,
        };
        if ($type !== null) {
            $this->notify($type, $matchId, $operationId, $actor);
        }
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
        $match = GameMatch::query()->with(['homeEntry' => fn ($query) => $query->with(EntryAccounts::RELATIONS),
            'awayEntry' => fn ($query) => $query->with(EntryAccounts::RELATIONS)])->find($matchId);

        return EntryAccounts::userIds([$match?->homeEntry, $match?->awayEntry]);
    }
}
