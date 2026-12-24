<?php

namespace App\Services\CupCompetition;

use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CupOfficializationReadiness;
use App\Services\EvaluateCupOfficializationReadinessService;
use App\Services\OfficializeCupResultService;
use App\Services\ReopenCupResultService;

final readonly class CupOfficialResultWorkflow
{
    public function __construct(
        private CupOfficialSchemaResolver $schemas,
        private EvaluateCupOfficializationReadinessService $legacyReadiness,
        private EvaluateCupOfficializationReadinessV2 $readiness,
        private OfficializeCupResultService $legacyWriter,
        private PersistCupOfficialResultV2 $writer,
        private ReopenCupResultService $legacyReopener,
        private ReopenCupOfficialResultV2 $reopener,
    ) {}

    public function evaluate(Category $category): CupOfficializationReadiness
    {
        return $this->schemas->forCategory($category->id) === CupOfficialSchemaResolver::V1
            ? $this->legacyReadiness->evaluate($category)
            : $this->readiness->evaluate($category->id);
    }

    public function officialize(Category $category, User $actor): CategoryOfficialResult
    {
        // Each writer owns its transaction and independently checks the selected
        // contract. A changed bracket leads to rejection in that writer.
        return $this->schemas->issuanceCandidate($category->id) === CupOfficialSchemaResolver::V1
            ? $this->legacyWriter->officialize($category, $actor)
            : $this->writer->persist($category->id, $actor);
    }

    public function reopen(Category $category, User $actor, string $reason, CategoryOfficialResult $expected): CategoryOfficialResult
    {
        return $this->schemas->resolve($expected->id) === CupOfficialSchemaResolver::V2
            ? $this->reopener->reopen($category, $actor, $reason, $expected)
            : $this->legacyReopener->reopen($category, $actor, $reason, $expected);
    }
}
