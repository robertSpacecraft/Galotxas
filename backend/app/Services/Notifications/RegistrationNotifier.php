<?php

namespace App\Services\Notifications;

use App\Enums\ChampionshipRegistrationRequestStatus;
use App\Enums\NotificationType;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Decisions on championship registrations. The service detects each effective
 * transition under the row lock, so every call is a new event: it takes a fresh
 * identity, because status and time cannot tell two transitions apart.
 */
class RegistrationNotifier
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /** @param  list<ChampionshipRegistrationRequest>  $requests  effective transitions of one operation */
    public function decided(array $requests, ChampionshipRegistrationRequestStatus $status, ?User $actor): void
    {
        $events = [];
        foreach ($requests as $request) {
            $userId = (int) $request->user_id;
            $events[(string) Str::uuid()] = [
                'data' => ['registration_request_id' => (int) $request->id],
                'recipients' => fn (): array => [$userId],
            ];
        }
        $this->dispatcher->afterCommitBatch(
            $status === ChampionshipRegistrationRequestStatus::APPROVED
                ? NotificationType::REGISTRATION_APPROVED : NotificationType::REGISTRATION_REJECTED,
            $events, $actor === null ? null : (int) $actor->id,
        );
    }
}
