<?php

namespace App\Services;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\UnresolvedLeagueRankingException;
use App\Models\Category;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\LeagueCompetition\LeagueCompetitionSource;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\LoadLeagueCompetitionSource;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use Illuminate\Support\Facades\Log;

class EvaluateLeagueOfficializationReadinessService
{
    public function __construct(
        private readonly LoadLeagueCompetitionSource $loader,
        private readonly LeagueOfficialSourceV2 $projector,
    ) {}

    public function evaluate(Category|int $category): LeagueOfficializationReadiness
    {
        $id = $category instanceof Category ? (int) $category->getKey() : $category;

        return $this->loader->withLockedSource($id, fn (LeagueCompetitionSource $source, CompetitionTransactionContext $tx) => $this->evaluateSource($id, $source, $tx));
    }

    /** Preparation and emission apply the same rules to their respective locked source. */
    public function evaluateSource(int $category, LeagueCompetitionSource $source, CompetitionTransactionContext $tx): LeagueOfficializationReadiness
    {
        $tx->assertActive();
        $db = $tx->connection;
        if ($db->table('categories')->where('id', $category)->whereNotNull('archived_at')->exists()) {
            return $this->blocked('archived_category', 'archived_category');
        }

        $history = $db->table('category_official_results')->where('category_id', $category)
            ->where('competition_part', 'league')->orderBy('version')->get();
        try {
            foreach ($history as $offset => $root) {
                VerifyLeagueOfficialResult::assertRoot((array) $root);
                $clock = VerifyLeagueOfficialResult::lifecycleDiagnostics((array) $root);
                if ($clock !== []) {
                    Log::warning('League official result lifecycle has clock discrepancies.', [
                        'category_id' => $category, 'official_result_id' => (int) $root->id, 'diagnostics' => $clock,
                    ]);
                }
                LeagueOfficialSourceV2::assert($root->version === $offset + 1
                    && ($root->status === 'reopened' || $offset === $history->count() - 1), 'secuencia de versiones de Liga');
            }
        } catch (OfficialResultSourceIntegrityException) {
            return $this->blocked('technical_failure', 'league_history_integrity');
        }

        if ($source->status === 'technical_failure') {
            $code = match ($source->diagnostics[0]) {
                'invalid_result_revision_chain', 'withdrawal_missing_causal_revision' => 'league_revision_integrity',
                'missing_official_league_source', 'invalid_official_league_source',
                'official_league_fixture_coordinates', 'official_participant_identity' => 'league_history_integrity',
                'manifest_digest', 'manifest_chain', 'manifest_schema', 'manifest_structure', 'manifest_fixture_membership',
                'manifest_live_modality', 'manifest_live_cohort', 'manifest_live_rounds', 'manifest_live_fixtures',
                'manifest_without_genesis', 'manifest_run_categories', 'manifest_run_identity' => 'league_manifest_integrity',
                default => 'league_source_integrity',
            };

            return $this->blocked('technical_failure', $code);
        }
        if ($history->last()?->status === 'official') {
            return $this->blocked('league_already_official', 'league_already_official');
        }

        return match ($source->status) {
            'ready' => $this->project($source, $history->count() + 1),
            'insufficient_provenance' => $this->withoutProvenance($source),
            'sporting_blocker' => $this->sportingIssues($source),
        };
    }

    private function project(LeagueCompetitionSource $source, int $nextVersion): LeagueOfficializationReadiness
    {
        try {
            return new LeagueOfficializationReadiness([], status: 'ready',
                payload: $this->projector->project($source), nextVersion: $nextVersion);
        } catch (UnresolvedLeagueRankingException $error) {
            return new LeagueOfficializationReadiness(array_map(
                fn (array $group) => new LeagueOfficializationIssue('unsupported_ranking_tie', ['entry_ids' => $group]),
                $error->groups,
            ), status: 'sporting_blocker');
        } catch (OfficialResultSourceIntegrityException) {
            return $this->blocked('technical_failure', 'league_source_integrity');
        }
    }

    private function sportingIssues(LeagueCompetitionSource $source): LeagueOfficializationReadiness
    {
        $sportingCodes = ['insufficient_eligible_entries', 'unresolved_fixture', 'pending_reschedule',
            'unresolved_reports', 'ordinary_cancellation_unresolved'];
        $inconsistent = collect($source->diagnostics)->contains(
            fn (LeagueOfficializationIssue $issue) => ! in_array($issue->code, $sportingCodes, true),
        );

        return $inconsistent
            ? $this->blocked('technical_failure', 'league_source_integrity')
            : new LeagueOfficializationReadiness($source->diagnostics, status: 'sporting_blocker');
    }

    private function withoutProvenance(LeagueCompetitionSource $source): LeagueOfficializationReadiness
    {
        $issues = [];
        if ($source->diagnostics['manifest_missing']) {
            $issues[] = new LeagueOfficializationIssue('league_manifest_missing');
        }
        if ($source->diagnostics['unproven_withdrawal_ids'] !== []) {
            $issues[] = new LeagueOfficializationIssue('league_unproven_withdrawal');
        }
        $eligible = count($source->sets['E']);
        if ($eligible < 2) {
            $issues[] = new LeagueOfficializationIssue('insufficient_eligible_entries', ['eligible_entries' => $eligible]);
        }

        return new LeagueOfficializationReadiness($issues, status: 'insufficient_provenance');
    }

    private function blocked(string $status, string $code): LeagueOfficializationReadiness
    {
        return new LeagueOfficializationReadiness([new LeagueOfficializationIssue($code)], status: $status);
    }
}
