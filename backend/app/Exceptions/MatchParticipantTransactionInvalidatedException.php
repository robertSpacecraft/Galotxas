<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Concurrency errors roll back the entire ambient unit, including caller work.
 * Other SQL/connection failures require abort and outcome verification.
 * Catching this and continuing can autocommit
 * subsequent writes; this exception is a contract, not a connection write fence.
 */
class MatchParticipantTransactionInvalidatedException extends RuntimeException
{
    public function __construct(Throwable $previous, bool $concurrency = true)
    {
        parent::__construct(
            $concurrency
                ? 'La transacción externa ha quedado invalidada por un conflicto de concurrencia. Debes abortar la operación completa.'
                : 'La unidad externa no puede continuar tras un error SQL o de conexión. Debes abortar y verificar su resultado.',
            previous: $previous,
        );
    }
}
