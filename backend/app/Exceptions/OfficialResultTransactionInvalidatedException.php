<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * All ambient work has been rolled back. The owner must abort the entire
 * operation. Swallowing this exception can autocommit later writes: this is
 * an abort contract, not a connection write fence or a retry invitation.
 */
class OfficialResultTransactionInvalidatedException extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct(
            'La transacción externa ha quedado invalidada por un conflicto al oficializar la Liga. Debes abortar la operación completa.',
            previous: $previous,
        );
    }
}
