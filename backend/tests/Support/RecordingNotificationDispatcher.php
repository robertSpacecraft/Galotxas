<?php

namespace Tests\Support;

use App\Enums\NotificationType;
use App\Services\Notifications\NotificationDispatcher;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Test instrumentation only: it runs the real delivery and moves its own
 * transactions out of the counters of the operation that produced it.
 */
class RecordingNotificationDispatcher extends NotificationDispatcher
{
    /** @var list<array<string, mixed>> */
    public array $deliveries = [];

    public function __construct(private readonly AncestorConcurrencyPdo $pdo) {}

    public function afterCommit(NotificationType $type, string $eventId, array $data, Closure $recipients, ?int $actorId = null): void
    {
        $start = [];
        DB::afterCommit(function () use (&$start): void {
            $start = [$this->pdo->begins, $this->pdo->commits, $this->pdo->rollbacks, count($this->pdo->events),
                count($this->pdo->snapshots), $this->pdo->inTransaction()];
        });
        parent::afterCommit($type, $eventId, $data, $recipients, $actorId);
        DB::afterCommit(function () use (&$start, $type): void {
            [$begins, $commits, $rollbacks, $events, $snapshots, $physical] = $start;
            $this->deliveries[] = ['type' => $type->value, 'physical_on_start' => $physical,
                'previous_event' => $this->pdo->events[$events - 1]['event'] ?? null, 'begins' => $this->pdo->begins - $begins,
                'commits' => $this->pdo->commits - $commits, 'rollbacks' => $this->pdo->rollbacks - $rollbacks];
            [$this->pdo->begins, $this->pdo->commits, $this->pdo->rollbacks] = [$begins, $commits, $rollbacks];
            array_splice($this->pdo->events, $events);
            array_splice($this->pdo->snapshots, $snapshots);
        });
    }
}
