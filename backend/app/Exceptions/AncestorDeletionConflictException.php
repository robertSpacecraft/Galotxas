<?php

namespace App\Exceptions;

use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use DomainException;
use LogicException;

final class AncestorDeletionConflictException extends DomainException
{
    public function __construct(public readonly CompetitiveHistoryOutcome $decision, string $kind)
    {
        $entity = match ($kind) {
            'championship' => 'este campeonato',
            'season' => 'esta temporada',
            default => throw new LogicException('El ancestro no es válido.'),
        };
        parent::__construct(match ($decision) {
            CompetitiveHistoryOutcome::DENY_PROTECTED => "No se puede eliminar {$entity} porque conserva historial competitivo o procedencia protegida.",
            CompetitiveHistoryOutcome::DEFER_PRODUCT => CategoryDeletionConflictException::DEFERRED_MESSAGE,
            default => throw new LogicException('Una decisión permisiva no es un conflicto.'),
        });
    }
}
