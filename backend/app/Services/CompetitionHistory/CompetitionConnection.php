<?php

namespace App\Services\CompetitionHistory;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\MariaDbConnection;
use Illuminate\Database\QueryException;
use LogicException;
use PDO;
use PDOStatement;
use Throwable;
use WeakMap;

/** A single-use connection. SQL failure poisons the entire E6 unit, even if caught. */
final class CompetitionConnection extends MariaDbConnection
{
    private bool $protecting = false;

    private bool $expired = false;

    private bool $rollingBack = false;

    private ?Throwable $failure = null;

    private ?QueryException $databaseFailure = null;

    /** @var WeakMap<Throwable, bool>|null */
    private ?WeakMap $preparationFailures = null;

    private ?Throwable $compensatedOperationFailure = null;

    private PDO $pinned;

    private readonly object $lifecycleOwner;

    public static function from(Connection $owner, object $lifecycleOwner): self
    {
        // Do not silently discard overrides from an unreviewed custom connection.
        if ($owner::class !== MariaDbConnection::class) {
            throw new LogicException('La clase de conexión requiere revisión para E6.');
        }
        $unit = new self($owner->getRawPdo(), $owner->getDatabaseName(), $owner->getTablePrefix(), $owner->getConfig());
        // Laravel's connection state is protected (including hooks/dispatcher).
        // Copy the same state formerly cloned by E6-B, without changing the owner.
        foreach (get_object_vars($owner) as $property => $value) {
            $unit->{$property} = $value;
        }
        $unit->pinned = $owner->getPdo();
        $unit->lifecycleOwner = $lifecycleOwner;

        return $unit;
    }

    public function protect(object $lifecycleOwner): void
    {
        $this->assertLifecycleOwner($lifecycleOwner);
        $this->protecting = true;
        $this->assertUsable();
    }

    public function finishWork(object $lifecycleOwner): void
    {
        $this->assertLifecycleOwner($lifecycleOwner);
        $this->protecting = false;
    }

    private function assertLifecycleOwner(object $lifecycleOwner): void
    {
        if ($this->lifecycleOwner !== $lifecycleOwner) {
            $this->rejectBoundary();
        }
    }

    private function rejectBoundary(): never
    {
        $this->failure ??= new LogicException('Sólo el coordinador puede finalizar la raíz de competición.');
        throw $this->failure;
    }

    public function expire(): void
    {
        $this->expired = true;
        $this->disconnect();
    }

    public function integrityFailure(): ?Throwable
    {
        return $this->failure;
    }

    public function databaseFailure(): ?QueryException
    {
        return $this->databaseFailure;
    }

    public function compensatedOperationFailure(): ?Throwable
    {
        return $this->compensatedOperationFailure;
    }

    protected function prepared(PDOStatement $statement)
    {
        try {
            return parent::prepared($statement);
        } catch (Throwable $exception) {
            // Laravel dispatches StatementPrepared here, inside runQueryCallback.
            // A failure crossing this hook (including a bare PDOException) does
            // not establish that the pinned PDO executed/rolled back a statement.
            $this->preparationFailures ??= new WeakMap;
            $this->preparationFailures[$exception] = true;
            throw $exception;
        }
    }

    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        try {
            return parent::runQueryCallback($query, $bindings, $callback);
        } catch (QueryException $exception) {
            // Only the actual PDO query boundary attributes a database failure.
            // Hooks/listeners and nested external exceptions may also throw a
            // QueryException, even bearing this connection's name and errno.
            if ($this->protecting && $this->getRawPdo() === $this->pinned
                && $exception->getPrevious() instanceof \PDOException
                && ! isset($this->preparationFailures[$exception->getPrevious()])) {
                $this->databaseFailure ??= $exception;
            }
            throw $exception;
        }
    }

    public function assertUsable(): void
    {
        if ($this->expired) {
            throw new LogicException('La conexión temporal de competición ha caducado.');
        }
        if ($this->failure !== null) {
            throw new LogicException('La integridad de la unidad de competición está invalidada.', previous: $this->failure);
        }
        if ($this->protecting && ($this->getRawPdo() !== $this->pinned || ! $this->pinned->inTransaction())) {
            $this->failure = new LogicException('La transacción física de competición ya no está activa.');
            throw $this->failure;
        }
    }

    protected function run($query, $bindings, Closure $callback)
    {
        $this->assertUsable();
        try {
            return parent::run($query, $bindings, $callback);
        } catch (Throwable $exception) {
            if ($this->protecting) {
                $this->failure ??= $exception;
            }
            throw $exception;
        }
    }

    public function getPdo()
    {
        if (! $this->rollingBack) {
            $this->assertUsable();
        }

        return parent::getPdo();
    }

    public function getReadPdo()
    {
        $this->assertUsable();

        return parent::getReadPdo();
    }

    public function afterCommit($callback)
    {
        $this->assertUsable();

        return parent::afterCommit($callback);
    }

    public function afterRollBack($callback)
    {
        $this->assertUsable();

        return parent::afterRollBack($callback);
    }

    public function beginTransaction()
    {
        $this->assertUsable();
        try {
            return parent::beginTransaction();
        } catch (Throwable $exception) {
            if ($this->protecting) {
                $this->failure ??= $exception;
            }
            throw $exception;
        }
    }

    public function commit()
    {
        $this->assertUsable();
        if ($this->protecting && $this->transactionLevel() === 1) {
            $this->rejectBoundary();
        }

        return parent::commit();
    }

    public function transaction(Closure $callback, $attempts = 1)
    {
        // Laravel's normal savepoints remain available; destructive work is never replayed.
        $level = $this->transactionLevel();

        return parent::transaction(function (Connection $connection) use ($callback, $level) {
            $result = $callback($connection);
            // Laravel transaction() commits inline, without calling commit().
            // A callback must not consume its own savepoint and promote that
            // inline commit to the protected root.
            if ($this->protecting && $this->transactionLevel() !== $level + 1) {
                $this->rejectBoundary();
            }
            $this->assertUsable();

            return $result;
        }, 1);
    }

    protected function handleTransactionException(Throwable $e, $currentAttempt, $maxAttempts)
    {
        // Laravel's nested concurrency branch decrements the level and publishes
        // rollback callbacks WITHOUT rolling back the savepoint. Its detector
        // also accepts exceptions from outside this connection (including text).
        // Latch before callbacks: catching the propagated error cannot restore
        // transaction integrity. Ordinary savepoint rollback stays unchanged.
        if ($this->protecting && $this->transactions > 1 && $this->causedByConcurrencyError($e)) {
            $this->failure ??= $e;
        }

        $compensationsBefore = count($this->transactionsManager->compensationFailures());
        try {
            return parent::handleTransactionException($e, $currentAttempt, $maxAttempts);
        } catch (Throwable $propagated) {
            // Laravel's ordinary savepoint path can replace $e with a throwing
            // compensation. Keep the operation cause separately for the root;
            // the manager retains every callback failure without replaying it.
            if ($this->protecting && $propagated !== $e
                && count($this->transactionsManager->compensationFailures()) > $compensationsBefore) {
                $this->compensatedOperationFailure ??= $e;
            }
            throw $propagated;
        }
    }

    public function rollBack($toLevel = null)
    {
        // Match Laravel's effective target and numeric comparisons, including
        // "0"/false. Reject before changing counters, PDO, manager or callbacks.
        $target = $toLevel ?? $this->transactionLevel() - 1;
        if ($this->protecting && $target >= 0 && $target < $this->transactionLevel() && $target == 0) {
            $this->rejectBoundary();
        }
        $this->rollingBack = true;
        try {
            return parent::rollBack($toLevel);
        } catch (Throwable $exception) {
            if ($this->protecting) {
                $this->failure ??= $exception;
            }
            throw $exception;
        } finally {
            $this->rollingBack = false;
        }
    }
}
