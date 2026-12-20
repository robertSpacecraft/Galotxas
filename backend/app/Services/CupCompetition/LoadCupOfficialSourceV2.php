<?php

namespace App\Services\CupCompetition;

use App\Enums\OfficialResultCompetitionPart;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CupOfficializationIssue;
use App\Services\OfficialResultLockService;
use Closure;

/** Shared preparation for readiness and the official writer, inside one category-first root. */
final class LoadCupOfficialSourceV2
{
    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly OfficialResultLockService $locks,
        private readonly CupWithdrawalEvidenceReader $evidence,
    ) {}

    /** @return list<CupOfficializationIssue> */
    public function issues(int $categoryId): array
    {
        return $this->withLockedSource($categoryId, fn (?array $state, array $issues): array => $issues);
    }

    /**
     * @template T
     *
     * @param  Closure(?array, list<CupOfficializationIssue>, CompetitionTransactionContext): T  $consume
     * @return T
     */
    public function withLockedSource(int $categoryId, Closure $consume): mixed
    {
        return $this->transaction->run(function (CompetitionTransactionContext $tx) use ($categoryId, $consume): mixed {
            $lock = $this->locks->lockCategoryAndCurrentOfficialResults($categoryId);
            if ($lock->category->archived_at !== null) {
                return $consume(null, [new CupOfficializationIssue('archived_category')], $tx);
            }
            if ($lock->currentOfficialResults->contains(fn ($result): bool => $result->competition_part === OfficialResultCompetitionPart::CUP)) {
                return $consume(null, [new CupOfficializationIssue('cup_already_official')], $tx);
            }

            $structure = $this->locks->lockRoundsAndMatches([$categoryId]);
            $composition = $this->locks->lockEntriesAndTeams([$categoryId]);
            $state = $this->evidence->readLocked($categoryId, $structure);
            $issues = $this->sportingIssues($state, $structure);
            if ($state !== null) {
                // B4.3b accredits the observed coordinates from these same locked rows.
                $state['locked'] = ['category' => $lock->category, 'structure' => $structure, 'composition' => $composition];
            }
            $tx->assertActive();

            return $consume($state, $issues, $tx);
        }, reportPreflightFailure: true);
    }

    private function sportingIssues(?array $state, array $structure): array
    {
        if ($state === null) {
            // Cup rounds without a current B4.1 draw lack provenance: they are never read as v2.
            return [new CupOfficializationIssue($structure['rounds']->contains(fn ($round): bool => $round->type === 'cup'
                || $round->phase === 'cup') ? 'missing_draw_provenance' : 'no_accredited_draw')];
        }

        $progress = $state['progress'];
        if ($progress['classification_complete']) {
            return [];
        }

        $issues = [];
        foreach ([...$progress['semifinals'], ...array_values($progress['later'])] as $match) {
            $code = match ($match['outcome']) {
                'pending' => 'required_match_pending',
                'pending_report' => 'resolve_pending_report',
                'double_withdrawal' => 'double_withdrawal',
                default => null,
            };
            if ($code !== null) {
                $context = ['stage' => $match['stage']];
                if ($match['match_id'] !== null) {
                    $context['match_id'] = $match['match_id'];
                }
                $issues[] = new CupOfficializationIssue($code, $context);
            }
        }
        $issues[] = new CupOfficializationIssue('cup_classification_incomplete');

        return $issues;
    }
}
