<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Notifications\Notification;
use Ramsey\Uuid\Uuid;

/**
 * One domain event for one recipient. The deterministic id makes the primary
 * key the deduplication guarantee, so an instance must never be shared.
 */
final class InternalNotification extends Notification
{
    public const DATA_VERSION = 1;

    /** Fixed namespace. Changing it would break deduplication. */
    private const ID_NAMESPACE = '7f0d3c52-5b0e-4f0c-9a86-3a1d7c6e2b41';

    /** @param  array<string, int|string>  $data  identifiers and states only, never names, scores or comments */
    public function __construct(
        private readonly NotificationType $type,
        string $eventId,
        int $userId,
        private readonly array $data,
    ) {
        $this->id = self::idFor($eventId, $userId);
    }

    public static function idFor(string $eventId, int $userId): string
    {
        return Uuid::uuid5(self::ID_NAMESPACE, "{$eventId}|user:{$userId}")->toString();
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(User $notifiable): string
    {
        return $this->type->value;
    }

    /** @return array<string, int|string> */
    public function toDatabase(User $notifiable): array
    {
        return ['version' => self::DATA_VERSION, ...$this->data];
    }
}
