<?php

namespace App\Services\LeagueCompetition;

use App\Services\LeagueOfficializationIssue;

final readonly class CompetitionState
{
    /**
     * @param  list<int>  $scheduledCohort
     * @param  list<int>  $eligibleEntries
     * @param  list<ClassifiedFixture>  $fixtures
     * @param  list<LeagueOfficializationIssue>  $structuralIssues
     * @param  list<LeagueOfficializationIssue>  $blockingIssues
     * @param  list<array<string, int|string|null>>  $rankingMatches  Genuine eligible rows only; never reconstructed from evidence
     */
    public function __construct(
        public array $scheduledCohort,
        public array $eligibleEntries,
        public array $fixtures,
        public bool $structurallyComplete,
        public array $structuralIssues,
        public array $blockingIssues,
        public array $rankingMatches,
    ) {}

    // Persisted fixtures alone cannot prove that no original matches were lost.
    public function provenanceStatus(): string
    {
        return 'original_cohort_unproven';
    }

    public function hasMinimumEligibleEntries(): bool
    {
        return count($this->eligibleEntries) >= 3;
    }
}
