<?php

namespace App\Exceptions;

use DomainException;
use Throwable;

class OfficialResultConcurrencyConflictException extends DomainException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Otra operación modificó concurrentemente el resultado oficial de la categoría.', previous: $previous);
    }
}
