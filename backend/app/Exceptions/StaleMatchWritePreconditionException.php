<?php

namespace App\Exceptions;

use InvalidArgumentException;

final class StaleMatchWritePreconditionException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('El partido ha cambiado. Recarga el formulario y revisa los datos antes de guardar.');
    }
}
