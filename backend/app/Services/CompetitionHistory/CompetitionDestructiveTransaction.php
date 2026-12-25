<?php

namespace App\Services\CompetitionHistory;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Services\Transactions\ReadCommittedSession;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDOException;
use Throwable;

/** Internal E6 root. No operational caller until C1/C2 are separately authorized. */
final class CompetitionDestructiveTransaction
{
    private ?CompetitionTransactionContext $activeContext = null;

    public function assertOwns(CompetitionTransactionContext $context): void
    {
        if ($this->activeContext !== $context) {
            throw new LogicException('El contexto no pertenece a esta raíz de competición.');
        }
    }

    /**
     * @param  Closure(CompetitionTransactionContext): mixed  $operation
     * @param  bool  $reportPreflightFailure  Opt-in typed entry diagnostics; legacy preflight exceptions remain unchanged.
     */
    public function run(Closure $operation, bool $reportPreflightFailure = false): mixed
    {
        try {
            $owner = DB::connection();
            if ($owner->getDriverName() !== 'mariadb') {
                throw new LogicException('Se requiere MariaDB.');
            }
            $pdo = ReadCommittedSession::capture($owner, true, 'La operación requiere una transacción raíz propia.');
            $originalTransactions = app('db.transactions');
            if ($originalTransactions->getPendingTransactions()->contains('connection', $owner->getName())
                || $originalTransactions->getCommittedTransactions()->contains('connection', $owner->getName())) {
                throw new LogicException('El estado transaccional global de la conexión no es compatible.');
            }
            $flags = $pdo->query('SELECT @@foreign_key_checks AS fk, @@check_constraint_checks AS ck')->fetch(\PDO::FETCH_ASSOC);
            if ((int) $flags['fk'] !== 1 || (int) $flags['ck'] !== 1) {
                throw new LogicException('Se requieren las restricciones de integridad activas.');
            }
            // Scope both the facade/container and Eloquent's resolver. Hydrated
            // models retain the original connection name, so a default-only alias
            // would leave a reconnect/replay path through the old Connection.
            // Opaque identity retained only by the coordinator, never by the callback.
            $lifecycleOwner = new \stdClass;
            $unit = CompetitionConnection::from($owner, $lifecycleOwner);
            $manager = new CompetitionTransactionsManager;
            $originalDatabase = DB::getFacadeRoot();
            $originalResolver = Model::getConnectionResolver();
            $database = new CompetitionDatabaseManager($unit);
        } catch (Throwable $exception) {
            if ($reportPreflightFailure) {
                throw CompetitionTransactionFailureException::beforeStart($exception);
            }
            throw $exception;
        }
        $context = null;
        $committing = false;
        $establishmentAttempted = false;
        $operationEntered = false;
        $outcome = 'rollback_unconfirmed';
        $failure = null;
        $operationFailures = [];
        $code = null;
        $cleanupFailures = [];
        $rollbackFailure = null;
        $databaseErrorSource = null;
        try {
            $id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
            // From the first mutable framework binding onward, external hooks
            // could execute work. Only the preceding read-only preparation can
            // establish not_started; an absent PDO transaction alone cannot.
            $establishmentAttempted = true;
            app()->instance('db.transactions', $manager);
            $unit->setTransactionManager($manager);
            $unit->setReadPdo($pdo);
            $unit->setReconnector(static function (): never {
                throw new LogicException('No se permite reconectar una unidad de competición.');
            });
            DB::swap($database);
            Model::setConnectionResolver($database);
            // Last pre-BEGIN callback: reject physical drift, then acknowledge
            // SET on the pinned PDO immediately before BEGIN (after other hooks).
            $unit->beforeStartingTransaction(function (Connection $starting) use ($owner, $pdo): void {
                if ($owner->getRawPdo() !== $pdo || $starting->getRawPdo() !== $pdo) {
                    throw new LogicException('La conexión física cambió antes de BEGIN.');
                }
                if ($starting->transactionLevel() === 0) {
                    ReadCommittedSession::prepare($owner, true, 'La operación requiere una transacción raíz propia.');
                } else {
                    // Laravel also runs this hook before SAVEPOINT. The root
                    // already owns RC; nested media work must keep the same PDO.
                    ReadCommittedSession::assertPhysical($starting, $pdo);
                }
            });
            $unit->beginTransaction();
            ReadCommittedSession::assertPhysical($owner, $pdo);
            ReadCommittedSession::assertPhysical($unit, $pdo);
            $unit->protect($lifecycleOwner);
            $context = new CompetitionTransactionContext($unit, $owner, $pdo, $id, $this);
            $this->activeContext = $context;
            $context->assertActive();
            $operationEntered = true;
            $result = $operation($context);
            $context->assertActive();
            // The evidence lease ends before commit listeners/callbacks can
            // open another transaction on this same PDO.
            $context->close();
            $this->activeContext = null;
            $unit->finishWork($lifecycleOwner);
            $committing = true;
            $unit->commit();
            $outcome = 'committed';
        } catch (Throwable $exception) {
            $context?->close();
            $this->activeContext = null;
            $unit->finishWork($lifecycleOwner);
            $code = null;
            for ($cause = $unit->databaseFailure() ?? $unit->integrityFailure() ?? $exception; $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException) {
                    $code = isset($cause->errorInfo[1]) ? (int) $cause->errorInfo[1] : null;
                    break;
                }
            }
            if ($code !== null) {
                $databaseErrorSource = $unit->databaseFailure() !== null ? 'e6_connection' : 'unattributed';
            }
            // Capture the ACK before callbacks: they may open a new transaction
            // and change the level without undoing the original durable commit.
            $commitAcknowledged = $committing && $manager->rootCommitAcknowledged();
            $rolledBack = false;
            try {
                // Roll back the captured PDO even if a hook substituted a new one.
                if ($pdo->inTransaction()) {
                    $rolledBack = $pdo->rollBack();
                } elseif ($code === 1213 && $databaseErrorSource === 'e6_connection') {
                    // Only a PDO query failure observed by E6 can establish an
                    // InnoDB victim. LC-7's external exception latch is not proof.
                    $rolledBack = true;
                }
            } catch (Throwable $rollbackException) {
                $rollbackFailure = $rollbackException;
                // Preserve the original error and an explicitly unconfirmed outcome.
            }
            if ($rolledBack) {
                // After an ACK, Laravel already detached the original records.
                // Any pending records belong to new callback work just rolled
                // back; compensate those without undoing the durable root.
                try {
                    if ($unit->getRawPdo() === $pdo) {
                        $unit->rollBack(0);
                    }
                } catch (Throwable $synchronizationFailure) {
                    if (! in_array($synchronizationFailure, array_column($manager->compensationFailures(), 'exception'), true)) {
                        $cleanupFailures['rollback_synchronization'] = $synchronizationFailure;
                    }
                }
                // If Connection synchronization threw, still compensate remaining
                // detached/pending records once; the manager never replays callbacks.
                try {
                    $manager->rollback($unit->getName(), 0);
                } catch (Throwable $compensationFailure) {
                    if (! in_array($compensationFailure, array_column($manager->compensationFailures(), 'exception'), true)) {
                        $cleanupFailures['rollback_records'] = $compensationFailure;
                    }
                }
            } else {
                $manager->discard($unit->getName());
            }
            $outcome = $commitAcknowledged ? 'committed' : ($committing && ! $rolledBack ? 'commit_uncertain' : ($rolledBack ? 'rolled_back' : 'rollback_unconfirmed'));
            if ($reportPreflightFailure && ! $establishmentAttempted && ! $rolledBack && $rollbackFailure === null) {
                $outcome = 'not_started';
            }
            $operationException = $unit->compensatedOperationFailure() ?? $exception;
            $operationFailures = [$operationException];
            if ($exception !== $operationException) {
                $operationFailures[] = $exception;
            }
            $failure = $operationException;
            if (($reportPreflightFailure && ! $operationEntered) || $committing || ! $rolledBack || $code !== null || $unit->integrityFailure() !== null) {
                $failure = new CompetitionTransactionFailureException(
                    $outcome,
                    $code, $operationException, databaseErrorSource: $databaseErrorSource,
                    operationFailures: $operationFailures,
                );
            }
        } finally {
            $this->activeContext = null;
            // Each independent restoration is attempted once. Finalization must
            // neither mask the original cause nor relabel an acknowledged outcome.
            foreach ([
                'context' => fn () => $context?->close(),
                'records' => fn () => $manager->discard($unit->getName()),
                'transactions_retire' => fn () => $manager->retire(),
                'transactions_restore' => fn () => app()->instance('db.transactions', $originalTransactions),
                'eloquent_restore' => fn () => Model::setConnectionResolver($originalResolver),
                'database_restore' => fn () => DB::swap($originalDatabase),
                'database_retire' => fn () => $database->retire(),
                'service_references' => fn () => CompetitionServiceReferences::release($unit),
                'connection_expire' => fn () => $unit->expire(),
            ] as $step => $restore) {
                try {
                    $restore();
                } catch (Throwable $cleanupFailure) {
                    $cleanupFailures[$step] = $cleanupFailure;
                }
            }
        }
        $compensationFailures = $manager->compensationFailures();
        if ($cleanupFailures !== [] || $compensationFailures !== [] || $rollbackFailure !== null) {
            $diagnosticCause = $failure ?? ($cleanupFailures !== [] ? reset($cleanupFailures) : ($compensationFailures[0]['exception'] ?? $rollbackFailure));
            throw new CompetitionTransactionFailureException(
                $outcome, $code, $diagnosticCause,
                $cleanupFailures, $compensationFailures, $rollbackFailure, $databaseErrorSource, $operationFailures,
            );
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $result;
    }
}
