<?php

namespace App\Exceptions;

final class UnresolvedLeagueRankingException extends OfficialResultSourceIntegrityException
{
    /** @param list<list<int>> $groups */
    public function __construct(public readonly array $groups)
    {
        parent::__construct('Liga oficial tiene un empate deportivo sin resolver.');
    }
}
