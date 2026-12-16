<?php

namespace App\Services\LeagueCompetition;

final readonly class LeagueCompetitionSource
{
    public function __construct(
        public string $status,
        public array $diagnostics,
        public ?CompetitionSnapshot $snapshot = null,
        public ?CompetitionState $competition = null,
        public array $sets = [],
        public array $evidence = [],
    ) {}
}
