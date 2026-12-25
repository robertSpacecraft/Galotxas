<?php

namespace App\Services\CompetitionHistory;

final class CompetitiveHistoryProtection
{
    public function evaluate(
        CompetitionTransactionContext $context,
        CompetitiveHistoryEvidence $evidence,
        CompetitionDestructionScope $scope,
    ): CompetitiveHistoryEvaluation {
        $context->assertEvidence($evidence, $scope);
        // A protected descendant blocks the whole unit, even alongside pending
        // policy cases. Keep both reason sets; never short-circuit to permission.
        $outcome = $evidence->protected !== [] ? CompetitiveHistoryOutcome::DENY_PROTECTED
            : ($evidence->unresolved !== [] ? CompetitiveHistoryOutcome::DEFER_PRODUCT : CompetitiveHistoryOutcome::ALLOW_CORE);

        return new CompetitiveHistoryEvaluation($outcome, $evidence);
    }
}
