<?php

namespace App\Services;

use App\Exceptions\MatchParticipantTransactionInvalidatedException;
use App\Services\Transactions\ReadCommittedSession;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;
use Throwable;

/** Transaction boundary for match results, reports, withdrawal and rescheduling. */
class MatchParticipantTransaction
{
    public const CONFLICT_MESSAGE = 'Se ha producido un conflicto de concurrencia. Inténtalo de nuevo.';

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws MatchParticipantTransactionInvalidatedException Abort the entire ambient operation; never continue writing.
     */
    public function run(Closure $write, bool $exclusiveRoot = false): mixed
    {
        $connection = DB::connection();
        $ambient = $connection->transactionLevel() > 0;
        $pdo = ReadCommittedSession::prepare(
            $connection, $exclusiveRoot,
            'La edición administrativa requiere una transacción raíz propia.',
        );

        try {
            return $connection->transaction(function () use ($connection, $pdo, $write) {
                ReadCommittedSession::assertPhysical($connection, $pdo);

                return $write();
            });
        } catch (Throwable $exception) {
            // Laravel wraps nested concurrency failures in DeadlockException.
            // Match the original MariaDB codes, not arbitrary database errors.
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof PDOException && in_array($cause->errorInfo[1] ?? null, [1213, 1205], true)) {
                    // 1213 already aborts the entire InnoDB transaction; 1205 may
                    // abort only a statement. In both cases discard ALL caller
                    // work and normalize Laravel's transaction/savepoint state.
                    // The external owner must propagate this failure, not commit
                    // or retry just the service inside its old transaction.
                    $connection->rollBack(0);

                    if ($ambient) {
                        throw new MatchParticipantTransactionInvalidatedException($exception);
                    }

                    throw new InvalidArgumentException(self::CONFLICT_MESSAGE, previous: $exception);
                }
            }

            // A nested SQL/connection failure invalidates the whole caller unit,
            // never just a journal savepoint. Do not label uncertain commits as
            // confirmed rollbacks or concurrency conflicts.
            if ($ambient) {
                for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                    if ($cause instanceof PDOException) {
                        try {
                            $connection->rollBack(0);
                        } catch (Throwable) {
                            // Preserve the original failure, including uncertainty.
                        }
                        throw new MatchParticipantTransactionInvalidatedException($exception, concurrency: false);
                    }
                }
            }

            throw $exception;
        }
    }
}
