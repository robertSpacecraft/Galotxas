<?php

namespace App\Services\LeagueCompetition;

use App\Services\LeagueOfficializationIssue;
use InvalidArgumentException;

/** Malformed input fails before any sporting outcome can be returned. */
final class InvalidCompetitionSnapshot extends InvalidArgumentException
{
    public readonly LeagueOfficializationIssue $issue;

    /** @param array<string, int|string> $context */
    public function __construct(string $code, array $context)
    {
        $this->issue = new LeagueOfficializationIssue($code, $context);
        parent::__construct($code);
    }
}
