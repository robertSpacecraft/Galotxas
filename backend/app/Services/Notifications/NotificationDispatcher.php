<?php

namespace App\Services\Notifications;

use App\Enums\NotificationType;
use App\Models\User;
use App\Notifications\InternalNotification;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * Best-effort delivery after the definitive commit (ADR-065, A3). Nothing here
 * may throw: the domain operation is already confirmed. Never call it from
 * inside an E6 operation; call it once that operation has returned.
 */
class NotificationDispatcher
{
    /** MariaDB error of a lock that is not available, with or without wait. */
    private const LOCK_WAIT_TIMEOUT = 1205;

    /** Total wait shared by every blocked account of one operation, however many there are. */
    private const LOCK_WAIT_SECONDS = 5;

    /**
     * @param  string  $eventId  identity accredited by the domain
     * @param  array<string, int|string>  $data
     * @param  Closure(): iterable<int>  $recipients  user ids, read after the commit
     * @param  int|null  $actorId  nobody is notified of their own action
     */
    public function afterCommit(NotificationType $type, string $eventId, array $data, Closure $recipients, ?int $actorId = null): void
    {
        $this->afterCommitBatch($type, [$eventId => ['data' => $data, 'recipients' => $recipients]], $actorId);
    }

    /**
     * Several events of one operation, delivered together so they share the wait.
     *
     * @param  array<string, array{data: array<string, int|string>, recipients: Closure(): iterable<int>}>  $events  by event id
     */
    public function afterCommitBatch(NotificationType $type, array $events, ?int $actorId = null): void
    {
        if ($events === []) {
            return;
        }
        try {
            DB::afterCommit(fn () => $this->deliver($type, $events, $actorId));
        } catch (Throwable $exception) {
            $this->report($exception, $type, (string) array_key_first($events));
        }
    }

    /**
     * Available accounts never wait for a blocked one: the first pass skips
     * whoever is locked and only then the rest share the bounded wait.
     */
    private function deliver(NotificationType $type, array $events, ?int $actorId): void
    {
        $blocked = [];
        foreach ($events as $eventId => ['data' => $data, 'recipients' => $recipients]) {
            $eventId = (string) $eventId;
            try {
                $userIds = collect($recipients())->map(fn ($id): int => (int) $id)
                    ->unique()->reject(fn (int $id): bool => $id === $actorId)->sort()->values();
            } catch (Throwable $exception) {
                $this->report($exception, $type, $eventId);

                continue;
            }
            foreach ($userIds as $userId) {
                try {
                    $this->deliverTo($userId, new InternalNotification($type, $eventId, $userId, $data), 0);
                } catch (Throwable $exception) {
                    if ($this->driverCode($exception) === self::LOCK_WAIT_TIMEOUT) {
                        $blocked[] = [$eventId, $userId, $data];
                    } else {
                        $this->report($exception, $type, $eventId);
                    }
                }
            }
        }

        $deadline = hrtime(true) + self::LOCK_WAIT_SECONDS * 1_000_000_000;
        foreach ($blocked as [$eventId, $userId, $data]) {
            try {
                $wait = max(0, (int) ceil(($deadline - hrtime(true)) / 1_000_000_000));
                $this->deliverTo($userId, new InternalNotification($type, $eventId, $userId, $data), $wait);
            } catch (Throwable $exception) {
                $this->report($exception, $type, $eventId);
            }
        }
    }

    private function deliverTo(int $userId, InternalNotification $notification, int $waitSeconds): void
    {
        try {
            DB::transaction(function () use ($userId, $notification, $waitSeconds): void {
                // The account row serializes delivery with its deletion and
                // deactivation, and makes created_at follow the commit order.
                $user = User::query()->whereKey($userId)
                    ->lock($waitSeconds === 0 ? 'for update nowait' : 'for update wait '.$waitSeconds)->first();
                if ($user === null || ! $user->active) {
                    return;
                }

                $user->notifyNow($notification);

                // Eloquent's date format drops the microseconds.
                $createdAt = now()->format('Y-m-d H:i:s.u');
                DB::table('notifications')->where('id', $notification->id)
                    ->update(['created_at' => $createdAt, 'updated_at' => $createdAt]);
            });
        } catch (UniqueConstraintViolationException $exception) {
            $delivered = DB::table('notifications')->where('id', $notification->id)
                ->where('notifiable_type', (new User)->getMorphClass())->where('notifiable_id', $userId)->exists();
            if (! $delivered) {
                throw $exception;
            }
        }
    }

    /** Messages may carry SQL bindings, so only technical identifiers are logged. */
    private function report(Throwable $exception, NotificationType $type, string $eventId): void
    {
        try {
            Log::error('No se ha podido entregar una notificación interna.', [
                'type' => $type->value,
                'event_id' => $eventId,
                'exception' => $exception::class,
                'driver_code' => $this->driverCode($exception),
            ]);
        } catch (Throwable) {
            // A logging failure cannot reach the confirmed operation either.
        }
    }

    private function driverCode(Throwable $exception): ?int
    {
        for ($cause = $exception; $cause !== null && ! $cause instanceof PDOException; $cause = $cause->getPrevious());

        return isset($cause?->errorInfo[1]) ? (int) $cause->errorInfo[1] : null;
    }
}
