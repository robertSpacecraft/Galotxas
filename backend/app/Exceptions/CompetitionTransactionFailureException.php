<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

final class CompetitionTransactionFailureException extends RuntimeException
{
    public function __construct(
        public readonly string $outcome,
        public readonly ?int $databaseError,
        Throwable $previous,
        /** @var array<string, Throwable> Failures from final restoration; never evidence of rollback. */
        public readonly array $cleanupFailures = [],
    ) {
        parent::__construct('La unidad transaccional de competición no se ha completado.', previous: $previous);
    }
}
