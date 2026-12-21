<?php

namespace App\Services\LeagueCompetition;

use App\Enums\ChampionshipType;
use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Models\GameMatch;
use App\Services\LeagueOfficializationIssue;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\LeagueIncident\LeagueIncidentEvidence;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Log;

final class LoadLeagueCompetitionSource
{
    public function __construct(
        private readonly CompetitionDestructiveTransaction $transaction,
        private readonly CompetitiveHistoryEvidenceReader $history,
        private readonly LeagueProvenance $provenance,
        private readonly LeagueWithdrawalObservation $observations,
        private readonly GameMatchResultRevisionWriter $revisions,
        private readonly ClassifyLeagueCompetitionService $classifier,
    ) {}

    public function read(int $category): LeagueCompetitionSource
    {
        return $this->withLockedSource($category, static fn (LeagueCompetitionSource $source) => $source);
    }

    /** The consumer runs on the same connection, before releasing the locks. */
    public function withLockedSource(int $category, Closure $consume): mixed
    {
        return $this->transaction->run(function (CompetitionTransactionContext $tx) use ($category, $consume): mixed {
            try {
                $source = $this->load($tx, $category);
            } catch (CompetitionScopeIntegrityException $error) {
                $source = new LeagueCompetitionSource('technical_failure', [$error->reason]);
            } catch (InvalidCompetitionSnapshot $error) {
                $source = new LeagueCompetitionSource('technical_failure', [$error->issue]);
            } catch (ResultRevisionIntegrityException) {
                $source = new LeagueCompetitionSource('technical_failure', ['invalid_result_revision_chain']);
            }
            $tx->assertActive();

            return $consume($source, $tx);
        });
    }

    private function load(CompetitionTransactionContext $tx, int $category): LeagueCompetitionSource
    {
        $scope = CompetitionDestructionScope::category($category);
        $locked = $this->history->read($tx, $scope);
        $db = $tx->connection;
        $coordinates = $locked->coordinates[$category];
        $container = $db->table('categories')->where('id', $category)->first(['id', 'archived_at', 'championship_id']);
        $championship = $db->table('championships')->where('id', $coordinates['championship_id'])->first(['id', 'type', 'season_id']);
        $type = ChampionshipType::tryFrom($championship->type ?? '');
        if ($type === null || $container->championship_id !== $championship->id || $championship->season_id !== $coordinates['season_id']) {
            throw new CompetitionScopeIntegrityException('category_coordinates');
        }

        // E6 has already locked this scope and its incident edges. Read the
        // richer projections using the same pinned READ COMMITTED connection.
        $read = static fn (string $group, Builder $query): array => LeagueSnapshotProjection::rows($query, LeagueSnapshotProjection::shape($group), false);
        $ids = $locked->affected;
        $rounds = $read('rounds', $db->table('rounds')->whereIntegerInRaw('id', $ids['rounds']));
        $cup = array_column(array_filter($rounds, fn (array $round) => $this->classifier->recognizedCupRound($category, $round)), 'id');
        $allMatches = $read('matches', $db->table('game_matches')->whereIntegerInRaw('id', $ids['matches']));
        $matches = array_values(array_filter($allMatches, fn (array $match) => ! in_array($match['round_id'], $cup, true)));
        $matchIds = array_column($matches, 'id');
        $entries = $read('entries', $db->table('category_entries')->whereIntegerInRaw('id', $ids['entries']));
        $teams = $read('teams', $db->table('teams')->whereIntegerInRaw('id', $ids['teams_set_null']));
        $members = $read('members', $db->table('team_members')->whereIntegerInRaw('team_id', array_column($teams, 'id')));
        $players = $read('players', $db->table('players')->whereIntegerInRaw('id', array_filter([...array_column($entries, 'player_id'), ...array_column($members, 'player_id')])));
        $reports = $read('reports', $db->table('match_result_reports')->whereIntegerInRaw('game_match_id', $matchIds));
        $requests = $read('requests', $db->table('match_reschedule_requests')->whereIntegerInRaw('game_match_id', $matchIds));
        $resolutions = $read('incidentResolutions', $db->table('league_incident_resolutions')->where(fn (Builder $query) => $query
            ->whereIntegerInRaw('game_match_id', $matchIds)->orWhereIntegerInRaw('result_report_id', array_column($reports, 'id'))
            ->orWhereIntegerInRaw('reschedule_request_id', array_column($requests, 'id'))));
        $withdrawals = $read('withdrawals', $db->table('category_entry_withdrawals')->whereIntegerInRaw('category_entry_id', $ids['entries']));
        $causes = $read('withdrawalMatches', $db->table('category_entry_withdrawal_matches')->where(
            fn (Builder $query) => $query->whereIntegerInRaw('withdrawal_id', array_column($withdrawals, 'id'))->orWhereIntegerInRaw('game_match_id', $ids['matches']),
        ));
        $snapshot = new CompetitionSnapshot($category, $type, $entries, $rounds, $matches, $withdrawals, $causes, $teams, $members, $players, $reports, $requests, $resolutions);

        $chain = $this->provenance->read($category);
        $genesis = $chain['genesis'];
        if ($genesis !== null && $genesis['data']['championship_id'] !== $coordinates['championship_id']) {
            throw new CompetitionScopeIntegrityException('genesis_live_coordinates');
        }
        foreach ($chain['manifests'] as $manifest) {
            $this->provenance->assertRun($manifest);
        }
        $current = $chain['manifests'][array_key_last($chain['manifests'])] ?? null;
        if ($current !== null) {
            $leagueRounds = array_column(array_filter($rounds, fn (array $round) => $round['type'] === 'league'), 'id');
            $this->provenance->assertCurrentStructure($category, $current, $type->value, $leagueRounds);
        }

        $revisionRows = [];
        foreach ($matches as $row) {
            $match = new GameMatch;
            $match->setRawAttributes(['id' => $row['id']]);
            $live = $this->revisions->state($match, false);
            $revisionChain = $this->revisions->verifiedChain($match, $live, false);
            if ($current !== null && collect($current['data']['fixtures'])->contains('id', $row['id'])) {
                $this->assertInstrumentedFixtureCoverage($row, $live, $revisionChain, $current);
            }
            $revisionRows[$row['id']] = $revisionChain;
        }
        $evidence = [
            'coordinates' => $coordinates, 'archived_at' => $container->archived_at, ...$chain,
            'current_manifest' => $current, 'observations' => [], 'revisions' => $revisionRows,
            'official' => $this->officialReferences($tx, $category),
        ];
        $before = [];
        $unproven = [];
        foreach ($withdrawals as $withdrawal) {
            $original = array_values(array_filter($causes, fn (array $cause) => $cause['withdrawal_id'] === $withdrawal['id']));
            $observation = $this->observations->read($category, $withdrawal, $this->observations->causes($original), $chain, false);
            if ($observation !== null) {
                $evidence['observations'][] = $observation;
                // G0.5b-CLOCK: a clock discontinuity is a diagnostic, never a blocker.
                $clock = LeagueWithdrawalObservation::temporalDiagnostics($observation, $chain);
                if ($clock !== []) {
                    Log::warning('League withdrawal observation has clock discrepancies.', [
                        'category_id' => $category, 'withdrawal_id' => $withdrawal['id'], 'diagnostics' => $clock,
                    ]);
                }
            }
            if ($observation === null || $observation['generation_context'] === 'legacy_unproven') {
                $unproven[] = $withdrawal['id'];

                continue;
            }
            foreach ($original as $cause) {
                $revisions = $revisionRows[$cause['game_match_id']] ?? [];
                if (! collect($revisions)->contains(fn (array $row) => $row['cause_withdrawal_id'] === $withdrawal['id']
                    && $row['event_kind'] === 'withdrawal_'.$cause['action'] && $row['manifest_id'] === $observation['manifest_id'])) {
                    throw new CompetitionScopeIntegrityException('withdrawal_missing_causal_revision');
                }
            }
            if ($observation['generation_context'] === 'before_first_generation') {
                $before[] = $withdrawal['category_entry_id'];
            } elseif ($observation['manifest_id'] !== $current['id']) {
                throw new CompetitionScopeIntegrityException('withdrawal_from_noncurrent_manifest');
            }
        }

        $competition = $this->classifier->classify($snapshot, $current !== null, $before);
        $cohort = $current === null ? [] : array_column($current['data']['cohort'], 'id');
        $historical = array_merge($cohort, $before);
        sort($historical, SORT_NUMERIC);
        $sets = ['S' => $competition->scheduledCohort, 'A' => $cohort, 'E' => $competition->eligibleEntries, 'P' => $historical];
        if ($current === null || $unproven !== []) {
            return new LeagueCompetitionSource('insufficient_provenance', [
                'manifest_missing' => $current === null, 'unproven_withdrawal_ids' => $unproven,
            ], $snapshot, $competition, $sets, $evidence);
        }
        $issues = $competition->blockingIssues;
        // G0.5b-FIX2 M01: verify every closure's causal anchor against the
        // verified journal before emitting. The canonical v2 document freezes
        // only the sequence, so this is the point where the digest is checked.
        // Clock discrepancies are reported as diagnostics and never block.
        foreach ($resolutions as $resolution) {
            $journal = $revisionRows[$resolution['game_match_id']] ?? [];
            if (! LeagueIncidentEvidence::anchored($resolution, $journal)) {
                $issues[] = new LeagueOfficializationIssue('inconsistent_incident_resolution', ['match_id' => $resolution['game_match_id']]);
            }
            $clock = LeagueIncidentEvidence::temporalDiagnostics($resolution, $journal);
            if ($clock !== []) {
                Log::warning('League incident anchor has clock discrepancies.', [
                    'category_id' => $category, 'game_match_id' => $resolution['game_match_id'],
                    'operation_id' => $resolution['operation_id'], 'diagnostics' => $clock,
                ]);
            }
        }
        if ($sets['S'] !== $sets['A'] || array_diff($sets['E'], $sets['A']) !== []) {
            $issues[] = new LeagueOfficializationIssue('accredited_cohort_mismatch');
        }
        if ($container->archived_at !== null) {
            $issues[] = new LeagueOfficializationIssue('archived_category');
        }
        if (collect($evidence['official']['results'])->where('competition_part', 'league')->contains('status', 'official')) {
            $issues[] = new LeagueOfficializationIssue('league_already_official');
        }

        return new LeagueCompetitionSource($issues === [] ? 'ready' : 'sporting_blocker', $issues, $snapshot, $competition, $sets, $evidence);
    }

    /** A manifested fixture starts scheduled with no result, reports, or prior revision history. */
    private function assertInstrumentedFixtureCoverage(array $fixture, array $live, array $chain, array $manifest): void
    {
        $initial = [
            'schema' => GameMatchResultRevisionWriter::STATE_SCHEMA,
            'game_match_id' => $fixture['id'],
            'round_id' => $fixture['round_id'],
            'home_entry_id' => $fixture['home_entry_id'],
            'away_entry_id' => $fixture['away_entry_id'],
            'status' => 'scheduled',
            'home_score' => null,
            'away_score' => null,
            'winner_entry_id' => null,
            'submitted_by' => null,
            'validated_by' => null,
            'reports' => [],
        ];

        foreach ($chain as $revision) {
            if ($revision['generation_context'] !== 'manifested_generation'
                || $revision['manifest_id'] !== $manifest['id']
                || $revision['manifest_digest'] !== $manifest['manifest_digest']) {
                throw new ResultRevisionIntegrityException;
            }
        }

        $firstBefore = $chain === []
            ? $live
            : json_decode($chain[0]['before_state_payload'], true, 512, JSON_THROW_ON_ERROR);
        if (\App\Services\ResultRevisionCanonicalJson::encode($firstBefore)
            !== \App\Services\ResultRevisionCanonicalJson::encode($initial)) {
            throw new ResultRevisionIntegrityException;
        }
    }

    private function officialReferences(CompetitionTransactionContext $tx, int $category): array
    {
        $db = $tx->connection;
        $results = LeagueSnapshotProjection::rows($db->table('category_official_results')->where('category_id', $category), [
            'competition_part' => 'string', 'version' => 'int', 'status' => 'string', 'source_digest' => 'string', 'current_slot' => '?int',
        ], false);
        $references = ['results' => $results];
        foreach ([
            'category_official_result_match_snapshots' => ['source_game_match_id' => 'int', 'source_round_id' => '?int'],
            'category_official_league_rows' => ['source_entry_id' => 'int', 'source_team_id' => '?int'],
            'category_official_cup_winners' => ['source_entry_id' => 'int', 'source_team_id' => '?int', 'source_final_match_id' => 'int'],
        ] as $table => $columns) {
            $references[$table] = LeagueSnapshotProjection::rows($db->table($table)->whereIntegerInRaw('official_result_id', array_column($results, 'id')),
                ['official_result_id' => 'int'] + $columns, false);
        }

        return $references;
    }
}
