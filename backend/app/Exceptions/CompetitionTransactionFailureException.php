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
        /** @var list<array{connection: string, level: int, callback: int, exception: Throwable}> */
        public readonly array $compensationFailures = [],
        /** Physical rollback failure, distinct from storage/callback compensation. */
        public readonly ?Throwable $rollbackFailure = null,
        /** e6_connection or unattributed; an errno alone never proves rollback. */
        public readonly ?string $databaseErrorSource = null,
        /** @var list<Throwable> Original operation cause, then distinct root exit exception. */
        public readonly array $operationFailures = [],
    ) {
        parent::__construct('La unidad transaccional de competición no se ha completado.', previous: $previous);
    }
}
