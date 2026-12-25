<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/** Internal diagnostics; does not describe the database outcome. */
final class CompetitionCleanupFailureException extends RuntimeException
{
    /** @param array<string, Throwable> $failures */
    public function __construct(public readonly array $failures)
    {
        parent::__construct('No se han liberado todas las referencias temporales de competición.', previous: reset($failures));
    }
}
