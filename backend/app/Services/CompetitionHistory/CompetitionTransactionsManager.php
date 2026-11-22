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

    /** @var list<array{connection: string, level: int, callback: int, exception: Throwable}> */
    private array $compensationFailures = [];

    public function compensationFailures(): array
    {
        return $this->compensationFailures;
    }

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
        $records = [];
        $record = $this->currentTransaction[$connection] ?? null;
        while ($record !== null && $record->level > $newTransactionLevel) {
            $records[] = $record;
            if ($newTransactionLevel !== 0) {
                $this->removeCommittedTransactionsThatAreChildrenOf($record);
            }
            $record = $record->parent;
        }
        // Detach BEFORE compensation at savepoints as well as at the root.
        // A throwing nested callback must not be executed again by root cleanup.
        if ($newTransactionLevel === 0) {
            $this->discard($connection);
        } else {
            $this->pendingTransactions = $this->pendingTransactions->reject(
                fn ($pending) => $pending->connection === $connection && $pending->level > $newTransactionLevel
            )->values();
            $this->currentTransaction[$connection] = $record;
        }
        $failure = null;
        foreach ($records as $record) {
            foreach ($record->getCallbacksForRollback() as $index => $callback) {
                try {
                    $callback();
                } catch (Throwable $exception) {
                    $this->compensationFailures[] = [
                        'connection' => (string) $connection, 'level' => $record->level,
                        'callback' => $index, 'exception' => $exception,
                    ];
                    $failure ??= $exception;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
