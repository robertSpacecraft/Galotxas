<?php

namespace App\Services\CupCompetition;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use App\Services\CupOfficializationIssue;
use App\Services\CupOfficializationReadiness;

/**
 * B4.3b availability of the Cup v2 officialization. It reads under the same
 * protected root and sporting contract as the writer and never writes.
 */
final class EvaluateCupOfficializationReadinessV2
{
    private const STATUSES = ['archived_category', 'cup_already_official', 'no_accredited_draw', 'missing_draw_provenance'];

    public function __construct(
        private readonly LoadCupOfficialSourceV2 $loader,
        private readonly CupOfficialSchemaResolver $schemas,
        private readonly VerifyCupOfficialResult $verifier,
    ) {}

    public function evaluate(int $categoryId): CupOfficializationReadiness
    {
        try {
            return $this->loader->withLockedSource($categoryId,
                fn (?array $state, array $issues, CompetitionTransactionContext $tx): CupOfficializationReadiness => $this->evaluateLocked($categoryId, $state, $issues, $tx));
        } catch (OfficialResultSourceIntegrityException|CompetitionScopeIntegrityException) {
            // Diagnostics stay controlled: the cause is reported by the technical path, never echoed.
            return new CupOfficializationReadiness([new CupOfficializationIssue('cup_source_integrity')], status: 'technical_failure');
        }
    }

    /** Shared by the writer inside its own root. Integrity failures propagate to the caller. */
    public function evaluateLocked(int $categoryId, ?array $state, array $issues, CompetitionTransactionContext $tx): CupOfficializationReadiness
    {
        $tx->assertActive();
        if ($issues !== []) {
            $code = $issues[0]->code;

            return new CupOfficializationReadiness($issues, status: in_array($code, self::STATUSES, true) ? $code : 'sporting_blocker');
        }
        Source::assert($state !== null && $state['progress']['classification_complete'], 'disponibilidad deportiva');

        return new CupOfficializationReadiness([], status: 'ready', nextVersion: $this->nextVersion($categoryId, $state, $tx));
    }

    /** The ordinal is independent of the format; every earlier version of this bracket must still verify as v2. */
    private function nextVersion(int $categoryId, array $state, CompetitionTransactionContext $tx): int
    {
        $history = $tx->connection->table('category_official_results')->where('category_id', $categoryId)
            ->where('competition_part', 'cup')->orderBy('version')->get(['id', 'version', 'status']);
        foreach ($history as $offset => $root) {
            Source::assert($root->version === $offset + 1 && $root->status === 'reopened', 'secuencia de versiones de Copa');
            Source::assert($this->schemas->resolve($root->id, $tx->connection) === CupOfficialSchemaResolver::V2, 'historial de Copa v2');
            $verified = $this->verifier->verify($root->id, $tx->connection);
            Source::assert($verified['payload']['draw']['id'] === (int) $state['draw']['row']['id'], 'cuadro del historial');
        }

        return $history->count() + 1;
    }
}
