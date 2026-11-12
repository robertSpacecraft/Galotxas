<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The entire ambient transaction has been rolled back, including caller work.
 * Abort the enclosing operation. Catching this and continuing can autocommit
 * subsequent writes; this exception is a contract, not a connection write fence.
 */
class MatchParticipantTransactionInvalidatedException extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct(
            'La transacción externa ha quedado invalidada por un conflicto de concurrencia. Debes abortar la operación completa.',
            previous: $previous,
        );
    }
}
