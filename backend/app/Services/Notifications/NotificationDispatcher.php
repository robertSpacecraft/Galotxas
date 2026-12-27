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
    /** A blocked account must not hold the response of a confirmed operation. */
    private const LOCK_WAIT_SECONDS = 5;

    /**
     * @param  string  $eventId  identity accredited by the domain
     * @param  array<string, int|string>  $data
     * @param  Closure(): iterable<int>  $recipients  user ids, read after the commit
     * @param  int|null  $actorId  nobody is notified of their own action
     */
    public function afterCommit(NotificationType $type, string $eventId, array $data, Closure $recipients, ?int $actorId = null): void
    {
        try {
            DB::afterCommit(fn () => $this->deliver($type, $eventId, $data, $recipients, $actorId));
        } catch (Throwable $exception) {
            $this->report($exception, $type, $eventId);
        }
    }

    private function deliver(NotificationType $type, string $eventId, array $data, Closure $recipients, ?int $actorId): void
    {
        try {
            $userIds = collect($recipients())->map(fn ($id): int => (int) $id)
                ->unique()->reject(fn (int $id): bool => $id === $actorId)->sort()->values();
        } catch (Throwable $exception) {
            $this->report($exception, $type, $eventId);

            return;
        }

        foreach ($userIds as $userId) {
            try {
                $this->deliverTo($userId, new InternalNotification($type, $eventId, $userId, $data));
            } catch (Throwable $exception) {
                $this->report($exception, $type, $eventId);
            }
        }
    }

    private function deliverTo(int $userId, InternalNotification $notification): void
    {
        try {
            DB::transaction(function () use ($userId, $notification): void {
                // The account row serializes delivery with its deletion and
                // deactivation, and makes created_at follow the commit order.
                $user = User::query()->whereKey($userId)
                    ->lock('for update wait '.self::LOCK_WAIT_SECONDS)->first();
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
            for ($cause = $exception; $cause !== null && ! $cause instanceof PDOException; $cause = $cause->getPrevious());

            Log::error('No se ha podido entregar una notificación interna.', [
                'type' => $type->value,
                'event_id' => $eventId,
                'exception' => $exception::class,
                'driver_code' => $cause?->errorInfo[1] ?? null,
            ]);
        } catch (Throwable) {
            // A logging failure cannot reach the confirmed operation either.
        }
    }
}
