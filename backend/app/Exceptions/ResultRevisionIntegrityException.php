<?php

namespace App\Exceptions;

use InvalidArgumentException;

final class ResultRevisionIntegrityException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('La evidencia de resultado es incoherente. Se requiere revisión técnica; no se ha modificado el partido.');
    }
}
