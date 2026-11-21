<?php

namespace App\Services\CompetitionHistory;

use Illuminate\Database\DatabaseTransactionsManager;
use LogicException;
use Throwable;

/** Shared by the pinned connection and Laravel's db.transactions during this root only. */
final class CompetitionTransactionsManager extends DatabaseTransactionsManager
{
    private bool $rootCommitAcknowledged = false;

    private bool $retired = false;

    public function retire(): void
    {
        $this->retired = true;
    }

    private function assertAvailable(): void
    {
        if ($this->retired) {
            throw new LogicException('El gestor transaccional temporal ha caducado.');
        }
    }

    public function begin($connection, $level)
    {
        $this->assertAvailable();

        return parent::begin($connection, $level);
    }

    public function addCallback($callback)
    {
        $this->assertAvailable();

        return parent::addCallback($callback);
    }

    public function addCallbackForRollback($callback)
    {
        $this->assertAvailable();

        return parent::addCallbackForRollback($callback);
    }

    public function commit($connection, $levelBeingCommitted, $newTransactionLevel)
    {
        $this->assertAvailable();
        // Laravel calls this only AFTER PDO COMMIT returned successfully, and
        // BEFORE callbacks can open another transaction or change its counter.
        if ($levelBeingCommitted === 1 && $newTransactionLevel === 0) {
            $this->rootCommitAcknowledged = true;
        }

        return parent::commit($connection, $levelBeingCommitted, $newTransactionLevel);
    }

    public function rootCommitAcknowledged(): bool
    {
        return $this->rootCommitAcknowledged;
    }

    /** Remove an uncertain/finished unit WITHOUT publishing success or compensation. */
    public function discard(string $connection): void
    {
        unset($this->currentTransaction[$connection]);
        $this->pendingTransactions = $this->pendingTransactions->reject(
            fn ($record) => $record->connection === $connection
        )->values();
        $this->committedTransactions = $this->committedTransactions->reject(
            fn ($record) => $record->connection === $connection
        )->values();
    }

    public function rollback($connection, $newTransactionLevel): void
    {
        $this->assertAvailable();
        if ($newTransactionLevel !== 0) {
            parent::rollback($connection, $newTransactionLevel);

            return;
        }
        $records = [];
        for ($record = $this->currentTransaction[$connection] ?? null; $record !== null; $record = $record->parent) {
            $records[] = $record;
        }
        // Detach first: a throwing compensation must never be retried by finally.
        $this->discard($connection);
        $failure = null;
        foreach ($records as $record) {
            foreach ($record->getCallbacksForRollback() as $callback) {
                try {
                    $callback();
                } catch (Throwable $exception) {
                    $failure ??= $exception;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
