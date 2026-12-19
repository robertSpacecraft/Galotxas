<?php

namespace App\Exceptions;

use DomainException;

/** Controlled B4 rejection of a Cup renunciation or withdrawal, safe to show in administration. */
class CupParticipationException extends DomainException
{
    public function __construct(string $message, public readonly string $reason = 'cup_participation')
    {
        parent::__construct($message);
    }
}
