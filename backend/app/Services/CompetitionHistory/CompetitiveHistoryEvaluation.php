<?php

namespace App\Services\CompetitionHistory;

final readonly class CompetitiveHistoryEvaluation
{
    public function __construct(
        public CompetitiveHistoryOutcome $outcome,
        public CompetitiveHistoryEvidence $evidence,
    ) {}
}
