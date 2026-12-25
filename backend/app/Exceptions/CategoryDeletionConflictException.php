<?php

namespace App\Exceptions;

use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use DomainException;
use LogicException;

final class CategoryDeletionConflictException extends DomainException
{
    public const PROTECTED_MESSAGE = 'No se puede eliminar la categoría porque conserva histórico competitivo.';

    public const DEFERRED_MESSAGE = 'Los datos existentes requieren revisión administrativa antes de eliminar este elemento';

    public function __construct(public readonly CompetitiveHistoryOutcome $decision)
    {
        parent::__construct(match ($decision) {
            CompetitiveHistoryOutcome::DENY_PROTECTED => self::PROTECTED_MESSAGE,
            CompetitiveHistoryOutcome::DEFER_PRODUCT => self::DEFERRED_MESSAGE,
            default => throw new LogicException('Una decisión permisiva no es un conflicto.'),
        });
    }
}
