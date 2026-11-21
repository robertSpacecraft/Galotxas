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

    /** @param Closure(CompetitionTransactionContext): mixed $operation */
    public function run(Closure $operation): mixed
    {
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
        $context = null;
        $committing = false;
        try {
            $id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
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
            $result = $operation($context);
            $context->assertActive();
            // The evidence lease ends before commit listeners/callbacks can
            // open another transaction on this same PDO.
            $context->close();
            $this->activeContext = null;
            $unit->finishWork($lifecycleOwner);
            $committing = true;
            $unit->commit();

            return $result;
        } catch (Throwable $exception) {
            $context?->close();
            $this->activeContext = null;
            $unit->finishWork($lifecycleOwner);
            $code = null;
            for ($cause = $unit->integrityFailure() ?? $exception; $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException) {
                    $code = isset($cause->errorInfo[1]) ? (int) $cause->errorInfo[1] : null;
                    break;
                }
            }
            // Capture the ACK before callbacks: they may open a new transaction
            // and change the level without undoing the original durable commit.
            $commitAcknowledged = $committing && $manager->rootCommitAcknowledged();
            $rolledBack = false;
            try {
                // Roll back the captured PDO even if a hook substituted a new one.
                if ($pdo->inTransaction()) {
                    $rolledBack = $pdo->rollBack();
                } elseif ($code === 1213 && $unit->integrityFailure() !== null) {
                    $rolledBack = true; // InnoDB victim; synthetic SIGNAL tests also exercise cleanup.
                }
            } catch (Throwable) {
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
                    $manager->rollback($unit->getName(), 0);
                } catch (Throwable) {
                    // Compensation failures cannot trigger another callback attempt.
                }
            } else {
                $manager->discard($unit->getName());
            }
            if ($committing || ! $rolledBack || $code !== null || $unit->integrityFailure() !== null) {
                throw new CompetitionTransactionFailureException(
                    $commitAcknowledged ? 'committed' : ($committing && ! $rolledBack ? 'commit_uncertain' : ($rolledBack ? 'rolled_back' : 'rollback_unconfirmed')),
                    $code, $exception,
                );
            }
            throw $exception;
        } finally {
            $context?->close();
            $this->activeContext = null;
            $manager->discard($unit->getName());
            $manager->retire();
            app()->instance('db.transactions', $originalTransactions);
            Model::setConnectionResolver($originalResolver);
            DB::swap($originalDatabase);
            $database->retire();
            try {
                CompetitionServiceReferences::release($unit);
            } finally {
                $unit->expire();
            }
        }
    }
}
