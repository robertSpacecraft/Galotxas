<?php

namespace App\Exceptions;

use RuntimeException;

final class CompetitionScopeIntegrityException extends RuntimeException
{
    public function __construct(public readonly string $reason = 'scope_inconsistent')
    {
        parent::__construct('El ámbito de competición requiere revisión de integridad.');
    }
}
