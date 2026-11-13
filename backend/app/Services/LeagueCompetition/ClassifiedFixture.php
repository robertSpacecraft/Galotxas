<?php

namespace App\Services\LeagueCompetition;

use App\Services\LeagueOfficializationIssue;

final readonly class ClassifiedFixture
{
    /** @param list<LeagueOfficializationIssue> $issues */
    public function __construct(
        public int $matchId,
        public FixtureOutcome $outcome,
        public array $issues,
    ) {}
}
