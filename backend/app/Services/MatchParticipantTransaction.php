<?php

namespace App\Services;

use App\Exceptions\MatchParticipantTransactionInvalidatedException;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDOException;
use Throwable;

/** Transaction boundary shared by participant reports and rescheduling. */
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
    public function run(Closure $write): mixed
    {
        $connection = DB::connection();
        $ambient = $connection->transactionLevel() > 0;

        // One transaction only; never change the session default or the isolation
        // of a caller-owned transaction. Keep all current/locking reads in either case.
        if (! $ambient) {
            $connection->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        try {
            return $connection->transaction($write);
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

            throw $exception;
        }
    }
}
