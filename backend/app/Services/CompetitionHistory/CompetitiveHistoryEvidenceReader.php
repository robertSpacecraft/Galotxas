<?php

namespace App\Services\CompetitionHistory;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use App\Services\CategoryArchiveProjection;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/** Current reads on the pinned root. Validate official v2 documents without acquiring foreign locks. */
final class CompetitiveHistoryEvidenceReader
{
    private const COLUMNS = [
        'seasons' => ['id'],
        'championships' => ['id', 'season_id'],
        'categories' => ['id', 'championship_id', 'archived_at'],
        'category_archive_events' => ['id', 'category_id'],
        'category_official_results' => ['id', 'category_id', 'status', 'competition_part'],
        'category_official_result_sources' => ['id', 'official_result_id'],
        'category_official_result_participants' => ['id', 'official_result_id', 'source_entry_id', 'source_player_id', 'source_team_id', 'entry_type'],
        'category_official_result_match_snapshots' => ['id', 'official_result_id', 'source_game_match_id', 'source_round_id', 'home_entry_id', 'away_entry_id', 'winner_entry_id'],
        'category_official_league_rows' => ['id', 'official_result_id', 'source_entry_id', 'source_team_id'],
        'category_official_cup_winners' => ['id', 'official_result_id', 'source_entry_id', 'source_team_id', 'source_final_match_id'],
        'rounds' => ['id', 'category_id', 'type', 'phase', 'stage'],
        'game_matches' => ['id', 'round_id', 'home_entry_id', 'away_entry_id', 'winner_entry_id', 'home_score', 'away_score', 'status', 'submitted_by', 'validated_by'],
        'category_entries' => ['id', 'category_id', 'team_id', 'status'],
        'teams' => ['id', 'category_id'],
        'team_members' => ['id', 'team_id'],
        'category_registrations' => ['id', 'category_id'],
        'championship_registration_requests' => ['id', 'championship_id', 'suggested_category_id', 'payment_status'],
        'match_result_reports' => ['id', 'game_match_id'],
        'match_reschedule_requests' => ['id', 'game_match_id', 'status'],
        'category_entry_withdrawals' => ['id', 'category_entry_id'],
        'category_entry_withdrawal_matches' => ['id', 'withdrawal_id', 'game_match_id', 'previous_winner_entry_id'],
        'league_category_geneses' => ['id', 'category_id', 'genesis_digest'],
        'league_generation_manifests' => ['id', 'category_id', 'genesis_id', 'generation_sequence', 'manifest_digest'],
        'category_entry_withdrawal_observations' => ['id', 'category_id', 'genesis_id', 'withdrawal_id', 'manifest_id'],
        'game_match_result_revisions' => ['id', 'category_id', 'game_match_id', 'manifest_id', 'cause_withdrawal_id', 'cause_game_match_id', 'revision_sequence', 'revision_digest'],
        'cup_renunciations' => ['id', 'category_id', 'category_entry_id', 'league_official_result_id'],
        'cup_draw_sources' => ['id', 'category_id', 'league_official_result_id', 'semifinal_round_id'],
        'cup_withdrawals' => ['id', 'cup_draw_source_id', 'category_entry_id', 'source_game_match_id'],
        'cup_withdrawal_resolutions' => ['id', 'game_match_id', 'first_withdrawal_id', 'second_withdrawal_id'],
        'cup_official_sources' => ['id', 'official_result_id', 'category_id', 'cup_draw_source_id'],
        'cup_official_participants' => ['id', 'official_result_id', 'source_entry_id', 'source_player_id', 'source_team_id', 'entry_type', 'decisive_match_id'],
        'league_incident_resolutions' => ['id', 'category_id', 'game_match_id', 'result_report_id', 'reschedule_request_id'],
    ];

    public function read(CompetitionTransactionContext $tx, CompetitionDestructionScope $scope): CompetitiveHistoryEvidence
    {
        return $tx->readEvidence($scope, $this);
    }

    /** @internal Entry verified against the context's in-progress read, not an issuance API. */
    public function readLockedScope(CompetitionTransactionContext $tx, CompetitionDestructionScope $scope): CompetitiveHistoryEvidence
    {
        $tx->assertReadingScope($scope, $this);
        // Validate required schema even for an empty scope. Missing tables/columns
        // are technical failures, never "no evidence". No static schema cache.
        foreach (self::COLUMNS as $table => $columns) {
            $tx->connection->table($table)->limit(0)->get($columns);
        }
        [$categories, $championships] = $this->prefix($tx, $scope);
        $c = $categories->pluck('id')->map(fn ($id) => (int) $id)->all();
        $h = $championships->pluck('id')->map(fn ($id) => (int) $id)->all();
        $archiveEvents = $scope->isContainer() ? $this->rows($tx, 'category_archive_events', 'category_id', $c) : collect();
        $coordinates = [];
        foreach ($categories as $category) {
            $championship = $championships->firstWhere('id', $category->championship_id);
            if (! $championship) {
                throw new CompetitionScopeIntegrityException;
            }
            $coordinates[(int) $category->id] = ['championship_id' => (int) $championship->id, 'season_id' => (int) $championship->season_id];
        }
        $officialIds = $tx->connection->table('category_official_results')->whereIn('category_id', $c)->pluck('id')->all();
        $officials = $tx->connection->table('category_official_results')->forceIndex('PRIMARY')->whereIntegerInRaw('id', $officialIds)
            ->orderBy('category_id')->orderByRaw("case status when 'official' then 0 else 1 end")
            ->orderByRaw("case competition_part when 'league' then 0 else 1 end")
            ->orderBy('id')->lockForUpdate()->get(self::COLUMNS['category_official_results']);
        if ($officials->contains(fn ($row) => ! in_array((int) $row->category_id, $c, true))) {
            throw new CompetitionScopeIntegrityException;
        }
        $rounds = $this->rows($tx, 'rounds', 'category_id', $c, ['category_id', 'id']);
        $matches = $this->rows($tx, 'game_matches', 'round_id', $rounds->pluck('id')->all(), ['round_id', 'id']);
        $entries = $this->rows($tx, 'category_entries', 'category_id', $c, ['category_id', 'id']);
        $teams = $this->rows($tx, 'teams', 'category_id', $c, ['category_id', 'id']);
        $members = $this->rows($tx, 'team_members', 'team_id', $teams->pluck('id')->all(), ['team_id', 'id']);
        $this->assertLocalReferences($tx, $matches, $rounds, $entries, $teams);
        $incidentArchiveReleases = $tx->connection->table('category_archive_event_matches as release')
            ->join('category_archive_events as events', 'events.id', '=', 'release.archive_event_id')
            ->join('game_matches as games', 'games.id', '=', 'release.game_match_id')
            ->join('rounds as fixture_rounds', 'fixture_rounds.id', '=', 'games.round_id')
            ->where(fn (Builder $query) => $query->whereIn('release.game_match_id', $matches->pluck('id')->all())
                ->orWhereIn('release.archive_event_id', $archiveEvents->pluck('id')->all()))
            ->where(fn (Builder $query) => $query->whereColumn('fixture_rounds.category_id', '!=', 'events.category_id')
                ->orWhere('events.action', '!=', 'archived'));
        if ($incidentArchiveReleases->exists()) {
            throw new CompetitionScopeIntegrityException('archive_release_category_mismatch');
        }
        $selectedRounds = $rounds->filter(fn ($r) => match ($scope->purpose) {
            'container' => true,
            'league_replace' => $r->type === 'league',
            'cup_replace' => $r->type === 'cup',
            'finals_replace' => $r->type === 'cup' && $r->phase === 'cup' && in_array($r->stage, ['final', 'third_place'], true),
        });
        $r = $selectedRounds->pluck('id')->all();
        $selectedMatches = $matches->whereIn('round_id', $r);
        $m = $selectedMatches->pluck('id')->all();
        $e = $scope->isContainer() ? $entries->pluck('id')->all() : [];
        $t = $scope->isContainer() ? $teams->pluck('id')->all() : [];
        // All reverse edges are inspected without locking the foreign row. Our
        // locked FK parents prevent new incoming edges; never chase another mutex.
        $this->assertNoIncomingMatch($tx, $matches, $scope->purpose === 'league_replace' ? $entries->pluck('id')->all() : $e);
        $this->assertNoIncomingEntry($tx, $entries, $t);
        $registrations = $this->rows($tx, 'category_registrations', 'category_id', $c);
        [$requests, $suggestions] = $this->registrationRequests($tx,
            $scope->isContainer() && $scope->kind !== 'category' ? $h : [],
            $scope->isContainer() ? $c : []);
        $reports = $this->rows($tx, 'match_result_reports', 'game_match_id', $m);
        $reschedules = $this->rows($tx, 'match_reschedule_requests', 'game_match_id', $m);
        // G0.4 closures are immutable, category-owned evidence of their fixture.
        $incidents = $this->related($tx, 'league_incident_resolutions', [
            'category_id' => $scope->isContainer() ? $c : [], 'game_match_id' => $m,
            'result_report_id' => $reports->pluck('id')->all(), 'reschedule_request_id' => $reschedules->pluck('id')->all(),
        ]);
        $incidents = $this->rows($tx, 'league_incident_resolutions', 'id', $incidents->pluck('id')->all());
        foreach ($incidents as $incident) {
            $match = $matches->firstWhere('id', $incident->game_match_id);
            $round = $match === null ? null : $rounds->firstWhere('id', $match->round_id);
            $evidence = $incident->result_report_id !== null
                ? $reports->firstWhere('id', $incident->result_report_id) : $reschedules->firstWhere('id', $incident->reschedule_request_id);
            if ($round === null || $round->category_id != $incident->category_id || $evidence === null || $evidence->game_match_id != $match->id) {
                throw new CompetitionScopeIntegrityException('incident_resolution_scope');
            }
        }
        $withdrawals = $this->rows($tx, 'category_entry_withdrawals', 'category_entry_id', $entries->pluck('id')->all());
        $w = $scope->isContainer() ? $withdrawals->pluck('id')->all() : [];
        $causes = $this->related($tx, 'category_entry_withdrawal_matches', [
            'withdrawal_id' => $w, 'game_match_id' => $m, 'previous_winner_entry_id' => $e,
        ]);
        $this->assertCauseScope($tx, $causes, $matches, $withdrawals, $entries, $coordinates);
        $causes = $this->rows($tx, 'category_entry_withdrawal_matches', 'id', $causes->pluck('id')->all());
        $geneses = $this->rows($tx, 'league_category_geneses', 'category_id', $c);
        $manifests = $this->rows($tx, 'league_generation_manifests', 'category_id', $c);
        $observations = $this->related($tx, 'category_entry_withdrawal_observations', [
            'category_id' => $scope->isContainer() ? $c : [],
            'genesis_id' => $scope->isContainer() ? $geneses->pluck('id')->all() : [],
            'withdrawal_id' => $w, 'manifest_id' => $scope->isContainer() ? $manifests->pluck('id')->all() : [],
        ]);
        foreach ($observations as $observation) {
            $withdrawal = $withdrawals->firstWhere('id', $observation->withdrawal_id);
            $entry = $withdrawal ? $entries->firstWhere('id', $withdrawal->category_entry_id) : null;
            if (! in_array($observation->category_id, $c) || ! $entry || $entry->category_id != $observation->category_id) {
                throw new CompetitionScopeIntegrityException;
            }
        }
        $observations = $this->rows($tx, 'category_entry_withdrawal_observations', 'id', $observations->pluck('id')->all());
        $revisions = $this->related($tx, 'game_match_result_revisions', [
            'category_id' => $scope->isContainer() ? $c : [], 'game_match_id' => $m,
            'cause_withdrawal_id' => $w, 'cause_game_match_id' => $m,
        ]);
        foreach ($revisions as $revision) {
            $match = $matches->firstWhere('id', $revision->game_match_id);
            $round = $match ? $rounds->firstWhere('id', $match->round_id) : null;
            $withdrawal = $revision->cause_withdrawal_id === null ? null : $withdrawals->firstWhere('id', $revision->cause_withdrawal_id);
            $cause = $causes->firstWhere('game_match_id', $revision->game_match_id);
            if (! $round || $round->category_id != $revision->category_id
                || ($revision->cause_withdrawal_id !== null && (! $withdrawal || ! $cause || $cause->withdrawal_id != $withdrawal->id))) {
                throw new CompetitionScopeIntegrityException;
            }
        }
        $revisions = $this->rows($tx, 'game_match_result_revisions', 'id', $revisions->pluck('id')->all());
        // B4.1 Cup evidence is category-owned and immutable. It is retained by
        // Cup replacement (as League manifests are by D07) and protects containers.
        $renunciations = $this->rows($tx, 'cup_renunciations', 'category_id', $c);
        $draws = $this->rows($tx, 'cup_draw_sources', 'category_id', $c);
        foreach ($renunciations as $renunciation) {
            $entry = $entries->firstWhere('id', $renunciation->category_entry_id);
            if (! $entry || $entry->category_id != $renunciation->category_id
                || ! $officials->contains(fn ($row) => $row->id == $renunciation->league_official_result_id && $row->category_id == $renunciation->category_id
                    && $row->competition_part === 'league')) {
                throw new CompetitionScopeIntegrityException('cup_renunciation_scope');
            }
        }
        foreach ($draws as $draw) {
            if (! $officials->contains(fn ($row) => $row->id == $draw->league_official_result_id && $row->category_id == $draw->category_id
                && $row->competition_part === 'league')) {
                throw new CompetitionScopeIntegrityException('cup_draw_scope');
            }
        }
        $cupWithdrawals = $this->related($tx, 'cup_withdrawals', [
            'cup_draw_source_id' => $draws->pluck('id')->all(),
            'category_entry_id' => $entries->pluck('id')->all(),
            'source_game_match_id' => $matches->pluck('id')->all(),
        ]);
        $cupWithdrawals = $this->rows($tx, 'cup_withdrawals', 'id', $cupWithdrawals->pluck('id')->all())->keyBy('id');
        $cupResolutions = $this->related($tx, 'cup_withdrawal_resolutions', [
            'first_withdrawal_id' => $cupWithdrawals->keys()->all(),
            'second_withdrawal_id' => $cupWithdrawals->keys()->all(),
            'game_match_id' => $matches->pluck('id')->all(),
        ]);
        $cupResolutions = $this->rows($tx, 'cup_withdrawal_resolutions', 'id', $cupResolutions->pluck('id')->all());
        foreach ($cupWithdrawals as $row) {
            $draw = $draws->firstWhere('id', $row->cup_draw_source_id);
            $entry = $entries->firstWhere('id', $row->category_entry_id);
            $match = $matches->firstWhere('id', $row->source_game_match_id);
            $round = $match === null ? null : $rounds->firstWhere('id', $match->round_id);
            if ($draw === null || $entry === null || $round === null || $round->type !== 'cup' || $round->phase !== 'cup'
                || $draw->category_id != $round->category_id || $entry->category_id != $round->category_id
                || ! in_array((int) $entry->id, [(int) $match->home_entry_id, (int) $match->away_entry_id], true)
                || ! $rounds->contains(fn ($semi) => $semi->id == $draw->semifinal_round_id && $semi->category_id == $draw->category_id
                    && $semi->type === 'cup' && $semi->phase === 'cup' && $semi->stage === 'semifinal')) {
                throw new CompetitionScopeIntegrityException('cup_withdrawal_scope');
            }
        }
        foreach ($cupResolutions as $row) {
            $match = $matches->firstWhere('id', $row->game_match_id);
            $round = $match === null ? null : $rounds->firstWhere('id', $match->round_id);
            $first = $cupWithdrawals->get($row->first_withdrawal_id);
            $draw = $first === null ? null : $draws->firstWhere('id', $first->cup_draw_source_id);
            $second = $cupWithdrawals->get($row->second_withdrawal_id);
            if ($round === null || $draw === null || $round->type !== 'cup' || $round->phase !== 'cup'
                || $round->category_id != $draw->category_id
                || ! in_array((int) $first->category_entry_id, [(int) $match->home_entry_id, (int) $match->away_entry_id], true)
                || ($row->second_withdrawal_id !== null && ($second === null || $second->cup_draw_source_id != $draw->id
                    || $second->category_entry_id == $first->category_entry_id
                    || ! in_array((int) $second->category_entry_id, [(int) $match->home_entry_id, (int) $match->away_entry_id], true)))) {
                throw new CompetitionScopeIntegrityException('cup_resolution_scope');
            }
        }
        // Official sources are by value, not FK. Inspect every affected source,
        // including snapshots in a different category, without external row locks.
        $officialSources = $this->officialSources($tx, $officials, $r, $m, $e, $t, $coordinates, $scope->isContainer());
        $protected = $unresolved = [];
        $add = static function (array &$set, string $reason, int $count): void {
            if ($count > 0) {
                $set[$reason] = $count;
            }
        };
        $add($protected, 'archive_events', $archiveEvents->count());
        $add($protected, 'official_current', $scope->isContainer() ? $officials->where('status', 'official')->count() : 0);
        $add($protected, 'official_history', $scope->isContainer() ? $officials->where('status', 'reopened')->count() : 0);
        $add($protected, 'official_sources', $officialSources['count']);
        $protectedMatchIds = array_fill_keys([
            ...$reports->pluck('game_match_id')->all(), ...$revisions->pluck('game_match_id')->all(),
            ...$causes->pluck('game_match_id')->all(),
            ...$cupWithdrawals->pluck('source_game_match_id')->all(), ...$cupResolutions->pluck('game_match_id')->all(),
            ...$reschedules->where('status', 'validated')->pluck('game_match_id')->all(),
            ...$incidents->pluck('game_match_id')->all(),
            ...$officialSources['matches'],
        ], true);
        foreach ($selectedMatches as $match) {
            if (! in_array($match->status, ['scheduled', 'submitted', 'under_review', 'validated', 'postponed', 'cancelled'], true)) {
                throw new CompetitionScopeIntegrityException('unknown_sporting_status');
            }
            $sport = in_array($match->status, ['submitted', 'under_review', 'validated'], true);
            foreach (['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'] as $field) {
                $sport = $sport || $match->$field !== null;
            }
            if ($sport) {
                $protected['sporting_state'] = ($protected['sporting_state'] ?? 0) + 1;
            } elseif (in_array($match->status, ['postponed', 'cancelled'], true) && ! isset($protectedMatchIds[$match->id])) {
                $unresolved['DE-1'] = ($unresolved['DE-1'] ?? 0) + 1;
            }
        }
        $add($protected, 'reports', $reports->count());
        $add($protected, 'result_revisions', $revisions->count());
        $add($protected, 'validated_rescheduling', $reschedules->where('status', 'validated')->count());
        $closedRequests = $incidents->pluck('reschedule_request_id')->filter()->map(fn ($id) => (int) $id)->all();
        $add($unresolved, 'DR-1', $reschedules->where('status', 'submitted')
            ->reject(fn ($row) => in_array((int) $row->id, $closedRequests, true))->count());
        $add($protected, 'incident_resolutions', $incidents->count());
        foreach ($reschedules as $request) {
            if (! in_array($request->status, ['submitted', 'validated'], true)) {
                throw new CompetitionScopeIntegrityException('unknown_rescheduling_status');
            }
        }
        $add($protected, 'withdrawn_entries', $scope->isContainer() ? $entries->where('status', 'withdrawn')->count() : 0);
        $add($protected, 'withdrawals', $scope->isContainer() ? $withdrawals->count() : 0);
        $add($protected, 'withdrawal_causes', $causes->count());
        $add($protected, 'withdrawal_observations', $observations->count());
        $add($protected, 'generation_manifests', $scope->isContainer() ? $manifests->count() : 0);
        $add($protected, 'cup_renunciations', $scope->isContainer() ? $renunciations->count() : 0);
        $add($protected, 'cup_draws', $scope->isContainer() ? $draws->count() : 0);
        $add($protected, 'cup_withdrawals', $cupWithdrawals->whereIn('source_game_match_id', $m)->count());
        $add($protected, 'cup_withdrawal_resolutions', $cupResolutions->whereIn('game_match_id', $m)->count());
        $add($unresolved, 'DE-2', $requests->filter(fn ($row) => ! in_array($row->payment_status, ['pending', 'not_required'], true))->count());
        ksort($protected);
        ksort($unresolved);

        $entityScopes = $officialSources['scopes'];
        $matchCategory = fn ($id) => $rounds->firstWhere('id', $matches->firstWhere('id', $id)->round_id)->category_id;
        foreach ([
            'rounds' => [$rounds, fn ($row) => $row->category_id],
            'game_matches' => [$matches, fn ($row) => $matchCategory($row->id)],
            'category_entries' => [$entries, fn ($row) => $row->category_id],
            'teams' => [$teams, fn ($row) => $row->category_id],
            'team_members' => [$members, fn ($row) => $teams->firstWhere('id', $row->team_id)->category_id],
            'category_archive_events' => [$archiveEvents, fn ($row) => $row->category_id],
            'category_registrations' => [$registrations, fn ($row) => $row->category_id],
            'category_official_results' => [$officials, fn ($row) => $row->category_id],
            'match_result_reports' => [$reports, fn ($row) => $matchCategory($row->game_match_id)],
            'match_reschedule_requests' => [$reschedules, fn ($row) => $matchCategory($row->game_match_id)],
            'category_entry_withdrawals' => [$withdrawals, fn ($row) => $entries->firstWhere('id', $row->category_entry_id)->category_id],
            'category_entry_withdrawal_matches' => [$causes, fn ($row) => $matchCategory($row->game_match_id)],
            'league_category_geneses' => [$geneses, fn ($row) => $row->category_id],
            'league_generation_manifests' => [$manifests, fn ($row) => $row->category_id],
            'category_entry_withdrawal_observations' => [$observations, fn ($row) => $row->category_id],
            'game_match_result_revisions' => [$revisions, fn ($row) => $row->category_id],
            'cup_renunciations' => [$renunciations, fn ($row) => $row->category_id],
            'cup_draw_sources' => [$draws, fn ($row) => $row->category_id],
            'cup_withdrawals' => [$cupWithdrawals, fn ($row) => $matchCategory($row->source_game_match_id)],
            'cup_withdrawal_resolutions' => [$cupResolutions, fn ($row) => $matchCategory($row->game_match_id)],
            'league_incident_resolutions' => [$incidents, fn ($row) => $row->category_id],
        ] as $table => [$rows, $categoryOf]) {
            foreach ($rows as $row) {
                $categoryId = (int) $categoryOf($row);
                $entityScopes[$table][(int) $row->id] = ['category_id' => $categoryId, ...$coordinates[$categoryId]];
            }
        }
        foreach ($requests->merge($suggestions)->unique('id') as $request) {
            // Requests belong to a championship, not to their nullable suggestion.
            // A foreign suggestion's ancestor is observed, never locked late.
            $parent = $tx->connection->table('championships')->where('id', $request->championship_id)->first(['id', 'season_id']);
            if (! $parent) {
                throw new CompetitionScopeIntegrityException;
            }
            $entityScopes['championship_registration_requests'][(int) $request->id] = [
                'category_id' => null, 'championship_id' => (int) $parent->id, 'season_id' => (int) $parent->season_id,
            ];
        }
        foreach ($entityScopes as &$entityMap) {
            ksort($entityMap);
        }
        unset($entityMap);
        ksort($entityScopes);

        return new CompetitiveHistoryEvidence($scope, $coordinates,
            ['categories' => $c, 'championships' => $h, 'rounds' => $r, 'matches' => $m, 'entries' => $e,
                'teams_set_null' => $t, 'suggestions_set_null' => $suggestions->pluck('id')->all()],
            $protected, $unresolved,
            ['entries' => $entries->count(), 'registrations' => $registrations->count(), 'teams' => $teams->count(),
                'geneses' => $geneses->count(), 'fixtures' => $selectedMatches->count(), 'retained_manifests' => $scope->isContainer() ? 0 : $manifests->count()], $entityScopes);
    }

    private function prefix(CompetitionTransactionContext $tx, CompetitionDestructionScope $scope): array
    {
        $db = $tx->connection;
        if ($scope->kind === 'season') {
            $this->requested($db->table('seasons')->where('id', $scope->id)->lockForUpdate()->first(['id']), Season::class, $scope->id);
            $championships = $this->rows($tx, 'championships', 'season_id', [$scope->id]);
            $categories = $this->rows($tx, 'categories', 'championship_id', $championships->pluck('id')->all());
        } elseif ($scope->kind === 'championship') {
            $championships = collect([$this->requested($db->table('championships')->where('id', $scope->id)->lockForUpdate()->first(self::COLUMNS['championships']), Championship::class, $scope->id)]);
            $categories = $this->rows($tx, 'categories', 'championship_id', [$scope->id]);
        } else {
            // Hint only, solely for Cup's pre-existing Championship -> Category prefix.
            $hint = $db->table('categories')->where('id', $scope->id)->first(self::COLUMNS['categories']);
            $this->requested($hint, Category::class, $scope->id);
            $championship = $db->table('championships')->where('id', $hint->championship_id);
            if (! $scope->isContainer()) {
                $championship->lockForUpdate();
            }
            $championships = collect([$championship->first(self::COLUMNS['championships'])]);
            $category = $this->requested($db->table('categories')->where('id', $scope->id)->lockForUpdate()->first(self::COLUMNS['categories']), Category::class, $scope->id);
            if ($category->championship_id != $hint->championship_id || ! $championships->first()) {
                throw new CompetitionScopeIntegrityException;
            }
            $categories = collect([$category]);
            if ($scope->isContainer()) {
                $championships = collect([$db->table('championships')->where('id', $category->championship_id)->first(self::COLUMNS['championships'])]);
                if (! $championships->first()) {
                    throw new CompetitionScopeIntegrityException;
                }
            }
        }
        foreach ($championships as $championship) {
            if (! $db->table('seasons')->where('id', $championship->season_id)->exists()) {
                throw new CompetitionScopeIntegrityException;
            }
        }

        CategoryArchiveProjection::assertCurrent($db, $categories);
        if ($scope->purpose === 'league_replace') {
            $categories = $categories->whereNull('archived_at')->values();
        }

        return [$categories, $championships];
    }

    private function requested(?object $row, string $model, int $id): object
    {
        return $row ?? throw (new ModelNotFoundException)->setModel($model, [$id]);
    }

    private function registrationRequests(CompetitionTransactionContext $tx, array $championships, array $categories): array
    {
        $tx->assertActive();
        $table = 'championship_registration_requests';
        // The locked Championship/Category FK parents freeze new incoming edges.
        // Enumerate the complete union before taking ANY request-row lock.
        $ids = $tx->connection->table($table)->where(fn (Builder $query) => $query
            ->whereIn('championship_id', $championships)->orWhereIn('suggested_category_id', $categories))
            ->pluck('id')->all();
        $rows = $tx->connection->table($table)->forceIndex('PRIMARY')->whereIntegerInRaw('id', $ids)
            ->orderBy('id')->lockForUpdate()->get(self::COLUMNS[$table]);
        foreach ($rows as $row) {
            if (! in_array((int) $row->championship_id, $championships, true)
                && ($row->suggested_category_id === null || ! in_array((int) $row->suggested_category_id, $categories, true))) {
                throw new CompetitionScopeIntegrityException;
            }
        }

        // External suggestions survive through SET NULL; their payment is not DE-2.
        return [$rows->filter(fn ($row) => in_array((int) $row->championship_id, $championships, true)),
            $rows->filter(fn ($row) => $row->suggested_category_id !== null && in_array((int) $row->suggested_category_id, $categories, true))];
    }

    private function rows(CompetitionTransactionContext $tx, string $table, string $column, array $ids, array $order = ['id']): Collection
    {
        $tx->assertActive();
        // Enumerate under locked FK parents, then lock only those primary keys.
        // A predicate + ORDER BY alone can full-scan and wait on foreign rows.
        $keys = $tx->connection->table($table)->whereIn($column, $ids)->pluck('id')->all();
        $query = $tx->connection->table($table)->forceIndex('PRIMARY')->whereIntegerInRaw('id', $keys);
        foreach ($order as $field) {
            $query->orderBy($field);
        }
        $rows = $query->lockForUpdate()->get(self::COLUMNS[$table]);
        foreach ($rows as $row) {
            if (! in_array($row->$column, $ids)) {
                throw new CompetitionScopeIntegrityException;
            }
        }
        // Composite FK lookups can lock a secondary unique record without
        // waiting for a PRIMARY-only parent lock (observed on MariaDB 11.4).
        $referenceIndexes = match ($table) {
            'league_category_geneses' => ['uq_lcg_identity_digest' => ['id', 'category_id', 'genesis_digest']],
            'league_generation_manifests' => [
                'uq_lgm_identity_category_digest' => ['id', 'category_id', 'manifest_digest'],
                'uq_lgm_chain_target' => ['category_id', 'generation_sequence', 'manifest_digest'],
            ],
            'game_match_result_revisions' => ['uq_gmrr_chain_target' => ['category_id', 'game_match_id', 'revision_sequence', 'revision_digest']],
            'category_entry_withdrawal_matches' => ['category_entry_withdrawal_matches_match_unique' => ['game_match_id']],
            default => [],
        };
        foreach ($rows as $row) {
            foreach ($referenceIndexes as $index => $fields) {
                $reference = $tx->connection->table($table)->forceIndex($index);
                foreach ($fields as $field) {
                    $reference->where($field, $row->$field);
                }
                $reference->lockForUpdate()->first(self::COLUMNS[$table]);
            }
        }

        return $rows;
    }

    private function related(CompetitionTransactionContext $tx, string $table, array $edges): Collection
    {
        $query = $tx->connection->table($table)->where(function (Builder $query) use ($edges): void {
            foreach ($edges as $column => $ids) {
                $query->orWhereIn($column, $ids);
            }
        });
        // Diagnose foreign references first. No locking read follows a foreign ID.
        $rows = $query->orderBy('id')->get(self::COLUMNS[$table]);
        if ($table !== 'category_entry_withdrawal_matches') {
            $local = $edges['category_id'] ?? [];
            if ($local !== [] && $rows->contains(fn ($row) => ! in_array($row->category_id, $local))) {
                throw new CompetitionScopeIntegrityException;
            }
        }

        return $rows; // callers verify scope before any evidence locking; parents stay X
    }

    private function assertLocalReferences(CompetitionTransactionContext $tx, Collection $matches, Collection $rounds, Collection $entries, Collection $teams): void
    {
        foreach ($matches as $match) {
            $category = $rounds->firstWhere('id', $match->round_id)->category_id;
            foreach (['home_entry_id', 'away_entry_id', 'winner_entry_id'] as $field) {
                if ($match->$field === null) {
                    continue;
                }
                $entry = $entries->firstWhere('id', $match->$field);
                if (! $entry || $entry->category_id != $category) {
                    throw new CompetitionScopeIntegrityException;
                }
            }
        }
        foreach ($entries as $entry) {
            if (! in_array($entry->status, ['pending', 'approved', 'rejected', 'withdrawn'], true)) {
                throw new CompetitionScopeIntegrityException('unknown_entry_status');
            }
            if ($entry->team_id !== null) {
                $team = $teams->firstWhere('id', $entry->team_id);
                if (! $team || $team->category_id != $entry->category_id) {
                    throw new CompetitionScopeIntegrityException;
                }
            }
        }
    }

    private function assertNoIncomingMatch(CompetitionTransactionContext $tx, Collection $matches, array $entries): void
    {
        if ($tx->connection->table('game_matches')->whereNotIn('id', $matches->pluck('id')->all())
            ->where(fn ($q) => $q->whereIn('home_entry_id', $entries)->orWhereIn('away_entry_id', $entries)->orWhereIn('winner_entry_id', $entries))->exists()) {
            throw new CompetitionScopeIntegrityException;
        }
    }

    private function assertNoIncomingEntry(CompetitionTransactionContext $tx, Collection $entries, array $teams): void
    {
        if ($tx->connection->table('category_entries')->whereIn('team_id', $teams)->whereNotIn('id', $entries->pluck('id')->all())->exists()) {
            throw new CompetitionScopeIntegrityException;
        }
    }

    private function assertCauseScope(CompetitionTransactionContext $tx, Collection $causes, Collection $matches, Collection $withdrawals, Collection $entries, array $coordinates): void
    {
        foreach ($causes as $cause) {
            $match = $matches->firstWhere('id', $cause->game_match_id);
            $withdrawal = $withdrawals->firstWhere('id', $cause->withdrawal_id);
            $entry = $withdrawal ? $entries->firstWhere('id', $withdrawal->category_entry_id) : null;
            if (! $match || ! $entry || ($cause->previous_winner_entry_id !== null && ! $entries->contains('id', $cause->previous_winner_entry_id))) {
                throw new CompetitionScopeIntegrityException;
            }
            $roundCategory = $tx->connection->table('rounds')->where('id', $match->round_id)->value('category_id');
            if ($roundCategory != $entry->category_id || ! isset($coordinates[(int) $entry->category_id])) {
                throw new CompetitionScopeIntegrityException;
            }
        }
    }

    private function officialSources(CompetitionTransactionContext $tx, Collection $officials, array $r, array $m, array $e, array $t, array $coordinates, bool $container): array
    {
        $count = 0;
        $scopes = [];
        $protectedMatches = [];
        foreach ([
            'category_official_result_match_snapshots' => ['source_round_id' => $r, 'source_game_match_id' => $m, 'home_entry_id' => $e, 'away_entry_id' => $e, 'winner_entry_id' => $e],
            'category_official_league_rows' => ['source_entry_id' => $e, 'source_team_id' => $t],
            'category_official_cup_winners' => ['source_entry_id' => $e, 'source_team_id' => $t, 'source_final_match_id' => $m],
            'category_official_result_participants' => ['source_entry_id' => $e, 'source_team_id' => $t],
            'cup_official_participants' => ['source_entry_id' => $e, 'source_team_id' => $t, 'decisive_match_id' => $m],
        ] as $table => $edges) {
            $ownRows = $tx->connection->table($table)->whereIn('official_result_id', $officials->pluck('id')->all())->get(self::COLUMNS[$table]);
            foreach ($ownRows as $source) {
                $categoryId = $officials->firstWhere('id', $source->official_result_id)->category_id;
                $scopes[$table][(int) $source->id] = ['category_id' => (int) $categoryId, ...$coordinates[(int) $categoryId]];
                if (in_array($table, ['category_official_result_participants', 'cup_official_participants'], true)) {
                    $entry = $tx->connection->table('category_entries')->where('id', $source->source_entry_id)
                        ->first(['entry_type', 'player_id', 'team_id']);
                    if ($entry !== null && [$entry->entry_type, $entry->player_id, $entry->team_id]
                        !== [$source->entry_type, $source->source_player_id, $source->source_team_id]) {
                        throw new CompetitionScopeIntegrityException('official_participant_identity');
                    }
                }
                foreach (array_keys($edges) as $field) {
                    $id = $source->$field;
                    if (in_array($field, ['source_game_match_id', 'source_final_match_id', 'decisive_match_id'], true) && in_array($id, $m)) {
                        $protectedMatches[] = (int) $id;
                    }
                    if ($id === null) {
                        continue;
                    }
                    $lookup = match ($field) {
                        'source_round_id' => $tx->connection->table('rounds')->where('id', $id),
                        'source_game_match_id', 'source_final_match_id', 'decisive_match_id' => $tx->connection->table('game_matches')->join('rounds', 'rounds.id', '=', 'game_matches.round_id')->where('game_matches.id', $id),
                        'source_team_id' => $tx->connection->table('teams')->where('id', $id),
                        default => $tx->connection->table('category_entries')->where('id', $id),
                    };
                    $liveCategory = $lookup->value('category_id');
                    if ($liveCategory !== null && $liveCategory != $categoryId) {
                        throw new CompetitionScopeIntegrityException;
                    }
                }
            }
            $rows = $this->related($tx, $table, $edges);
            foreach ($rows as $row) {
                if (! $officials->contains('id', $row->official_result_id)) {
                    throw new CompetitionScopeIntegrityException;
                }
            }
            $count += $this->rows($tx, $table, 'id', $rows->pluck('id')->all())->count();
        }
        $sources = $this->rows($tx, 'category_official_result_sources', 'official_result_id', $officials->pluck('id')->all());
        $participantResults = $tx->connection->table('category_official_result_participants')
            ->whereIn('official_result_id', $officials->pluck('id')->all())->distinct()->pluck('official_result_id')->all();
        if (array_diff($participantResults, $sources->pluck('official_result_id')->all()) !== []) {
            throw new CompetitionScopeIntegrityException('missing_official_league_source');
        }
        foreach ($sources as $source) {
            $categoryId = (int) $officials->firstWhere('id', $source->official_result_id)->category_id;
            $scopes['category_official_result_sources'][(int) $source->id] = ['category_id' => $categoryId, ...$coordinates[$categoryId]];
            try {
                $payload = app(VerifyLeagueOfficialResult::class)
                    ->verify((int) $source->official_result_id, LeagueOfficialSourceV2::SCHEMA,
                        connection: $tx->connection)['payload'];
            } catch (OfficialResultSourceIntegrityException) {
                throw new CompetitionScopeIntegrityException('invalid_official_league_source');
            }
            $fixtures = array_column($payload['fixtures'], null, 'id');
            $live = $tx->connection->table('game_matches')->join('rounds', 'game_matches.round_id', '=', 'rounds.id')
                ->whereIntegerInRaw('game_matches.id', array_keys($fixtures))
                ->get(['game_matches.id', 'rounds.category_id', 'game_matches.round_id', 'game_matches.home_entry_id', 'game_matches.away_entry_id']);
            foreach ($live as $match) {
                $frozen = $fixtures[$match->id];
                if ($match->category_id !== $categoryId || [$match->round_id, $match->home_entry_id, $match->away_entry_id]
                    !== [$frozen['round_id'], $frozen['home_entry_id'], $frozen['away_entry_id']]) {
                    throw new CompetitionScopeIntegrityException('official_league_fixture_coordinates');
                }
            }
            $incidence = array_intersect(array_keys($fixtures), $m);
            array_push($protectedMatches, ...$incidence);
            $count += (int) ($container || $incidence !== [] || array_intersect(array_column($payload['fixtures'], 'round_id'), $r) !== []);
        }

        // B4.3b: a Cup v2 source attests its four fixtures and rounds by value.
        $cupSources = $this->rows($tx, 'cup_official_sources', 'official_result_id', $officials->pluck('id')->all());
        $cupPositionResults = $tx->connection->table('cup_official_participants')
            ->whereIn('official_result_id', $officials->pluck('id')->all())->distinct()->pluck('official_result_id')->all();
        if (array_diff($cupPositionResults, $cupSources->pluck('official_result_id')->all()) !== []) {
            throw new CompetitionScopeIntegrityException('missing_official_cup_source');
        }
        foreach ($cupSources as $source) {
            $official = $officials->firstWhere('id', $source->official_result_id);
            $categoryId = (int) $official->category_id;
            if ($official->competition_part !== 'cup' || (int) $source->category_id !== $categoryId) {
                throw new CompetitionScopeIntegrityException('official_cup_source_scope');
            }
            $scopes['cup_official_sources'][(int) $source->id] = ['category_id' => $categoryId, ...$coordinates[$categoryId]];
            try {
                $attested = app(VerifyCupOfficialResult::class)->verify((int) $source->official_result_id, $tx->connection)['coordinates'];
            } catch (OfficialResultSourceIntegrityException) {
                throw new CompetitionScopeIntegrityException('invalid_official_cup_source');
            }
            $fixtures = array_column($attested['fixtures'], null, 'id');
            $live = $tx->connection->table('game_matches')->join('rounds', 'game_matches.round_id', '=', 'rounds.id')
                ->whereIntegerInRaw('game_matches.id', array_keys($fixtures))
                ->get(['game_matches.id', 'rounds.category_id', 'game_matches.round_id', 'game_matches.home_entry_id', 'game_matches.away_entry_id']);
            foreach ($live as $match) {
                $frozen = $fixtures[$match->id];
                if ($match->category_id !== $categoryId || [$match->round_id, $match->home_entry_id, $match->away_entry_id]
                    !== [$frozen['round_id'], $frozen['home_entry_id'], $frozen['away_entry_id']]) {
                    throw new CompetitionScopeIntegrityException('official_cup_fixture_coordinates');
                }
            }
            $incidence = array_intersect(array_keys($fixtures), $m);
            array_push($protectedMatches, ...$incidence);
            $count += (int) ($container || $incidence !== [] || array_intersect(array_column($attested['rounds'], 'id'), $r) !== []);
        }

        return ['count' => $count, 'scopes' => $scopes, 'matches' => array_values(array_unique($protectedMatches))];
    }
}
