<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use InvalidArgumentException;

class VenueOccupancyConflictException extends InvalidArgumentException
{
    public const MESSAGE = 'La pista seleccionada ya está ocupada en esa fecha y hora por otro partido.';

    /**
     * The original driver failure travels as a typed property, not as
     * previous: existing handlers treat any PDOException in the chain as a
     * technical failure and would silently replace this functional message.
     * Its own chain (QueryException -> PDOException) is kept intact.
     * Null for a preflight conflict detected without any SQL failure.
     */
    public function __construct(public readonly ?QueryException $databaseCause = null)
    {
        parent::__construct(self::MESSAGE);
    }
}
