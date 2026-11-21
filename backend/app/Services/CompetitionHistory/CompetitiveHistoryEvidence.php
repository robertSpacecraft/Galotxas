<?php

namespace App\Services\CompetitionHistory;

/** Only structural IDs, counts and fixed reason keys. No identities or historical JSON. */
final readonly class CompetitiveHistoryEvidence
{
    public function __construct(
        public CompetitionDestructionScope $scope,
        public array $coordinates,
        public array $affected,
        public array $protected,
        public array $unresolved,
        public array $preparatory,
        public array $entityScopes = [],
    ) {}
}
