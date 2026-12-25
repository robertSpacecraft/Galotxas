<?php

namespace App\Exceptions;

use DomainException;

class CompetitiveHistoryDeletionBlockedException extends DomainException
{
    public const MESSAGE = 'No se puede eliminar este participante porque tiene partidos o histórico competitivo asociado.';

    public const TEAM_MEMBER_MESSAGE = 'No se puede eliminar el jugador porque pertenece a un equipo de dobles. Elimina antes el equipo.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }
}
