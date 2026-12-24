<?php

namespace App\Services\LeagueCompetition;

use App\Enums\ChampionshipType;
use App\Services\LeagueIncident\LeagueIncidentEvidence;
use App\Services\LeagueOfficializationIssue;
use App\Services\MatchScoreRulesService;
use App\Services\Ranking\CompetitiveRankingEligibilityService;
use InvalidArgumentException;

/** Pure classification: no reads, writes, scoring formula or officialization. */
final class ClassifyLeagueCompetitionService
{
    private const RESULT_FIELDS = ['home_score', 'away_score', 'winner_entry_id', 'submitted_by', 'validated_by'];

    public function __construct(
        private readonly MatchScoreRulesService $scores,
        private readonly CompetitiveRankingEligibilityService $eligibility,
    ) {}

    public function classify(CompetitionSnapshot $s, bool $accredited = false, array $beforeFirstGeneration = []): CompetitionState
    {
        $issues = [];
        $structural = [];
        $fixtureIssues = [];
        $add = static function (string $code, array $context = [], bool $structure = false, array $matchIds = []) use (&$issues, &$structural, &$fixtureIssues): void {
            $issue = new LeagueOfficializationIssue($code, $context);
            $issues[] = $issue;
            if ($structure) {
                $structural[] = $issue;
            }
            foreach ($matchIds as $id) {
                $fixtureIssues[$id][] = $issue;
            }
        };
        $entries = collect($s->entries)->keyBy('id');
        // Review ALL category metadata before excluding recognized Cup rounds.
        // Ambiguous/foreign rounds stay in scope and block even when empty.
        $leagueRounds = array_values(array_filter($s->rounds, fn (array $r): bool => ! $this->recognizedCupRound($s->categoryId, $r)));
        $rounds = collect($leagueRounds)->keyBy('id');
        $withdrawals = collect($s->withdrawals)->groupBy('category_entry_id');
        $eligible = [];
        $invalidEntries = [];
        $identities = [];
        $playerOwners = [];
        foreach ($s->entries as $e) {
            $count = $withdrawals->get($e['id'], collect())->count();
            if (($e['status'] === 'withdrawn') !== ($count === 1) || $count > 1) {
                $add('withdrawal_status_mismatch', ['entry_id' => $e['id']]);
                $invalidEntries[$e['id']] = true;
            }
            if (! $this->validIdentity($s, $e) || ! in_array($e['status'], ['approved', 'withdrawn'], true)) {
                $add('invalid_entry_identity', ['entry_id' => $e['id']]);
                $invalidEntries[$e['id']] = true;
            }
            $identity = $e['entry_type'].'|'.($e['player_id'] ?? $e['team_id']);
            $identities[$identity][] = $e['id'];
            foreach (array_unique($this->entryPlayers($s, $e)) as $playerId) {
                if ($playerId !== null) {
                    $playerOwners[$playerId][] = $e['id'];
                }
            }
        }
        foreach ($identities as $ids) {
            if (count($ids) > 1) {
                $add('duplicate_entry_identity', ['entry_ids' => $ids]);
                foreach ($ids as $id) {
                    $invalidEntries[$id] = true;
                }
            }
        }
        foreach ($playerOwners as $playerId => $ids) {
            if (count($ids) > 1) {
                $add('player_in_multiple_entries', ['player_id' => $playerId, 'entry_ids' => $ids]);
                foreach ($ids as $id) {
                    $invalidEntries[$id] = true;
                }
            }
        }
        foreach ($s->entries as $e) {
            if (! isset($invalidEntries[$e['id']]) && $e['status'] === 'approved'
                && $this->eligibility->isNotWithdrawn($e['status'], $withdrawals->has($e['id']))) {
                $eligible[] = $e['id'];
            }
        }
        foreach ($s->withdrawals as $w) {
            $e = $entries->get($w['category_entry_id']);
            if ($e === null || $e['category_id'] !== $s->categoryId) {
                $add('foreign_withdrawal', ['withdrawal_id' => $w['id']]);
            }
            if ($w['affected_player_id'] !== null && ($e === null || ! in_array($w['affected_player_id'], $this->entryPlayers($s, $e), true))) {
                $add('invalid_withdrawal_member', ['withdrawal_id' => $w['id']]);
                if ($e !== null) {
                    $invalidEntries[$e['id']] = true;
                }
            }
        }
        // Only known local sides of persisted league fixtures contribute to S.
        $cohort = [];
        $pairs = [];
        $appearances = [];
        foreach ($s->matches as $m) {
            $id = $m['id'];
            $r = $rounds->get($m['round_id']);
            if ($r === null || ! $this->validRound($s, $r)) {
                $add('invalid_fixture_round', ['match_id' => $id, 'round_id' => $m['round_id']], true, [$id]);
            }
            foreach (['home_entry_id', 'away_entry_id'] as $side) {
                $e = $entries->get($m[$side]);
                if ($e === null || $e['category_id'] !== $s->categoryId) {
                    $add('foreign_or_missing_entry', ['match_id' => $id, 'side' => $side], true, [$id]);
                } else {
                    if ($r !== null && $this->validRound($s, $r)) {
                        $cohort[$e['id']] = true;
                    }
                    if (isset($invalidEntries[$e['id']])) {
                        $add('inconsistent_fixture_entry', ['match_id' => $id, 'entry_id' => $e['id']], false, [$id]);
                    }
                    $appearances[$m['round_id']][$e['id']][] = $id;
                }
            }
            if ($m['home_entry_id'] === $m['away_entry_id']) {
                $add('self_pairing', ['match_id' => $id], true, [$id]);
            }
            if ($m['home_entry_id'] !== null && $m['away_entry_id'] !== null) {
                $pairs[$this->pair($m['home_entry_id'], $m['away_entry_id'])][] = $id;
            }
        }
        $cohort = array_keys($cohort);
        sort($cohort);
        sort($eligible);
        // Evidence ownership can invalidate eligibility; never expose that entry.
        $eligible = array_values(array_filter($eligible, fn (int $id): bool => ! isset($invalidEntries[$id])));
        foreach ($s->entries as $e) {
            if (! in_array($e['id'], $cohort, true)) {
                if (in_array($e['id'], $eligible, true)) {
                    $add('eligible_entry_absent_from_calendar', ['entry_id' => $e['id']], true);
                }
                if (($e['status'] === 'withdrawn' || $withdrawals->has($e['id'])) && ! in_array($e['id'], $beforeFirstGeneration, true)) {
                    $add('withdrawn_entry_without_fixtures', ['entry_id' => $e['id']]);
                }
            }
        }
        foreach ($pairs as $pair => $ids) {
            if (count($ids) > 1) {
                $add('duplicate_pairing', ['pair' => $pair, 'match_ids' => $ids], true, $ids);
            }
        }
        foreach ($appearances as $roundId => $byEntry) {
            foreach ($byEntry as $entryId => $ids) {
                if (count($ids) > 1) {
                    $add('entry_repeated_in_round', ['round_id' => $roundId, 'entry_id' => $entryId], true, array_unique($ids));
                }
            }
        }
        $n = count($cohort);
        $expectedRounds = $n < 2 ? 0 : ($n % 2 === 0 ? $n - 1 : $n);
        if ($n < 2) {
            $add('missing_scheduled_cohort', [], true);
        }
        if (count($leagueRounds) !== $expectedRounds) {
            $add('invalid_round_count', ['expected' => $expectedRounds, 'actual' => count($leagueRounds)], true);
        }
        $orders = [];
        foreach ($leagueRounds as $r) {
            $ids = collect($s->matches)->where('round_id', $r['id'])->pluck('id')->all();
            if (! $this->validRound($s, $r) || $r['order'] < 1 || $r['order'] > $expectedRounds) {
                $add('invalid_round', ['round_id' => $r['id']], true, $ids);
            }
            $orders[$r['order']] = array_merge($orders[$r['order']] ?? [], $ids);
            if (count($ids) !== intdiv($n, 2)) {
                $add('incomplete_round', ['round_id' => $r['id'], 'expected' => intdiv($n, 2), 'actual' => count($ids)], true);
            }
        }
        $roundOrders = array_column($leagueRounds, 'order');
        foreach (array_count_values($roundOrders) as $order => $count) {
            if ($count > 1) {
                $add('duplicate_round_order', ['order' => $order], true, $orders[$order]);
            }
        }
        for ($order = 1; $order <= $expectedRounds; $order++) {
            if (! in_array($order, $roundOrders, true)) {
                $add('missing_round_order', ['order' => $order], true);
            }
        }
        foreach ($cohort as $i => $a) {
            foreach (array_slice($cohort, $i + 1) as $b) {
                if (! isset($pairs[$this->pair($a, $b)])) {
                    $add('missing_pairing', ['entry_ids' => [$a, $b]], true);
                }
            }
        }
        foreach (['withdrawalMatches', 'reports', 'requests', 'incidentResolutions'] as $source) {
            foreach ($s->$source as $row) {
                if (! collect($s->matches)->contains('id', $row['game_match_id'])) {
                    $add('foreign_fixture_evidence', ['source' => $source, 'evidence_id' => $row['id'], 'match_id' => $row['game_match_id']]);
                }
            }
        }
        $fixtures = [];
        $ranking = [];
        foreach ($s->matches as $m) {
            [$outcome, $local] = $this->classifyFixture($s, $m, $eligible);
            $all = array_merge($fixtureIssues[$m['id']] ?? [], $local);
            if (($fixtureIssues[$m['id']] ?? []) !== []) {
                $outcome = FixtureOutcome::Inconsistent;
            }
            array_push($issues, ...$local);
            $fixtures[] = new ClassifiedFixture($m['id'], $outcome, $all);
            if ($outcome === FixtureOutcome::GenuineEligible) {
                $ranking[] = $m;
            }
        }
        if (! $accredited) {
            $add('original_cohort_unproven', ['scheduled_entry_ids' => $cohort]);
        }
        if (count($eligible) < ($accredited ? 2 : 3)) {
            $add('insufficient_eligible_entries', ['eligible_entries' => count($eligible)]);
        }

        return new CompetitionState($cohort, $eligible, $fixtures, $structural === [], $structural, $issues, $ranking, $accredited);
    }

    private function classifyFixture(CompetitionSnapshot $s, array $m, array $eligible): array
    {
        $issues = [];
        $bad = false;
        $unresolved = false;
        $add = static function (string $code, bool $inconsistent = true) use (&$issues, &$bad, &$unresolved, $m): void {
            $issues[] = new LeagueOfficializationIssue($code, ['match_id' => $m['id']]);
            $bad = $bad || $inconsistent;
            $unresolved = true;
        };
        $evidence = collect($s->withdrawalMatches)->where('game_match_id', $m['id']);
        $witness = $evidence->first();
        if ($evidence->count() > 1) {
            $add('duplicate_withdrawal_evidence');
        }
        foreach ($evidence as $ev) {
            $w = collect($s->withdrawals)->firstWhere('id', $ev['withdrawal_id']);
            $entry = $w === null ? null : collect($s->entries)->firstWhere('id', $w['category_entry_id']);
            if ($entry === null || $entry['category_id'] !== $s->categoryId || $entry['status'] !== 'withdrawn'
                || ! in_array($entry['id'], [$m['home_entry_id'], $m['away_entry_id']], true)) {
                $add('invalid_withdrawal_cause');
            }
            if ($m['status'] !== 'cancelled' || ! $this->emptyResult($m)) {
                $add('withdrawal_evidence_live_result');
            }
            $previous = [];
            foreach (array_merge(['status'], self::RESULT_FIELDS) as $field) {
                $previous[$field] = $ev['previous_'.$field];
            }
            $previous['home_entry_id'] = $m['home_entry_id'];
            $previous['away_entry_id'] = $m['away_entry_id'];
            if ($ev['action'] === 'not_played') {
                if (! in_array($previous['status'], ['scheduled', 'postponed'], true) || ! $this->emptyResult($previous)) {
                    $add('invalid_not_played_previous_state');
                }
            } elseif ($ev['action'] === 'legacy_annulled') {
                if ($previous['status'] !== 'validated' || ! $this->validResult($s, $previous)) {
                    $add('invalid_legacy_previous_state');
                }
            } else {
                $add('unknown_withdrawal_action');
            }
        }
        // G0.4: an intact resolution covers exactly its own row by value; a
        // foreign, duplicated or discordant one is inconsistent evidence.
        $coverage = LeagueIncidentEvidence::coverage($s->categoryId, $m['id'], $s->reports, $s->requests, $s->incidentResolutions);
        if ($coverage['inconsistent']) {
            $add('inconsistent_incident_resolution');
        }
        $allRequests = collect($s->requests)->where('game_match_id', $m['id']);
        $requests = $allRequests->reject(fn (array $r): bool => in_array($r['id'], $coverage['request_ids'], true));
        if ($requests->contains(fn (array $r): bool => $r['status'] !== 'validated')) {
            $add('pending_reschedule', false);
        }
        $allRequestsValidated = $requests->every(fn (array $r): bool => $r['status'] === 'validated');
        if ($allRequests->contains(fn (array $r): bool => ! in_array($r['status'], ['submitted', 'validated'], true)
            || ! $this->validAuthor($s, $m, $r))
            || ($requests->isNotEmpty() && $allRequestsValidated && ($requests->count() !== 2
                || $requests->pluck('side')->sort()->values()->all() !== ['away', 'home']
                || $requests->pluck('requested_scheduled_date')->unique()->count() !== 1
                || $requests->pluck('requested_venue_id')->unique()->count() !== 1))) {
            $add('inconsistent_reschedule');
        }
        $reports = collect($s->reports)->where('game_match_id', $m['id']);
        if ($reports->pluck('side')->unique()->count() !== $reports->count()
            || $reports->contains(fn (array $r): bool => ! $this->validAuthor($s, $m, $r))) {
            $add('inconsistent_reports');
        }
        if ($reports->isNotEmpty() && $m['status'] !== 'validated'
            && ! ($m['status'] === 'cancelled' && ($witness['action'] ?? null) === 'legacy_annulled')
            && $reports->pluck('id')->diff($coverage['report_ids'])->isNotEmpty()) {
            $add('unresolved_reports', false);
        }
        if ($m['status'] === 'validated') {
            if (! $this->validResult($s, $m)) {
                $add('invalid_validated_result');
            }
            $outcome = in_array($m['home_entry_id'], $eligible, true) && in_array($m['away_entry_id'], $eligible, true)
                ? FixtureOutcome::GenuineEligible : FixtureOutcome::GenuineWithdrawn;
        } elseif ($m['status'] === 'cancelled') {
            if (! $this->emptyResult($m)) {
                $add('cancelled_result_present');
            }
            if ($witness === null) {
                $add('ordinary_cancellation_unresolved', false);
            }
            $outcome = ($witness['action'] ?? null) === 'not_played' ? FixtureOutcome::NotPlayed : FixtureOutcome::LegacyAnnulled;
        } elseif (in_array($m['status'], ['scheduled', 'postponed', 'submitted', 'under_review'], true)) {
            if (in_array($m['status'], ['scheduled', 'postponed'], true) && ! $this->emptyResult($m)) {
                $add('pending_result_present');
            }
            // The first participant report records its author while leaving the official score empty.
            $submittedReport = $m['status'] === 'submitted' && $m['home_score'] === null && $m['away_score'] === null
                && $m['winner_entry_id'] === null && $m['validated_by'] === null && $m['submitted_by'] !== null
                && $reports->contains('user_id', $m['submitted_by']);
            if (in_array($m['status'], ['submitted', 'under_review'], true)
                && ! $this->emptyResult($m) && ! $submittedReport && ! $this->validResult($s, $m)) {
                $add('inconsistent_pending_result');
            }
            $add('unresolved_fixture', false);
            $outcome = FixtureOutcome::Pending;
        } else {
            $add('unknown_fixture_status');
            $outcome = FixtureOutcome::Inconsistent;
        }
        if ($bad) {
            $outcome = FixtureOutcome::Inconsistent;
        } elseif ($unresolved && $outcome !== FixtureOutcome::Pending) {
            $outcome = FixtureOutcome::Ambiguous;
        }

        return [$outcome, $issues];
    }

    private function validResult(CompetitionSnapshot $s, array $m): bool
    {
        try {
            $this->scores->validate($s->type, $m['home_score'], $m['away_score']);
        } catch (InvalidArgumentException) {
            return false;
        }

        return $m['winner_entry_id'] === ($m['home_score'] > $m['away_score'] ? $m['home_entry_id'] : $m['away_entry_id']);
    }

    private function emptyResult(array $m): bool
    {
        foreach (self::RESULT_FIELDS as $field) {
            if ($m[$field] !== null) {
                return false;
            }
        }

        return true;
    }

    public function recognizedCupRound(int $categoryId, array $r): bool
    {
        return $r['category_id'] === $categoryId && $r['type'] === 'cup'
            && $r['phase'] === 'cup' && in_array($r['stage'], ['semifinal', 'final', 'third_place'], true);
    }

    private function validRound(CompetitionSnapshot $s, array $r): bool
    {
        return $r['category_id'] === $s->categoryId && $r['type'] === 'league'
            && (($r['phase'] === null && $r['stage'] === null) || ($r['phase'] === 'league' && $r['stage'] === 'matchday'));
    }

    private function pair(int $a, int $b): string
    {
        return min($a, $b).'|'.max($a, $b);
    }

    private function entryPlayers(CompetitionSnapshot $s, array $e): array
    {
        return $e['entry_type'] === 'player' ? [$e['player_id']]
            : collect($s->members)->where('team_id', $e['team_id'])->pluck('player_id')->all();
    }

    private function validIdentity(CompetitionSnapshot $s, array $e): bool
    {
        if ($e['category_id'] !== $s->categoryId) {
            return false;
        }
        if ($s->type === ChampionshipType::SINGLES) {
            return $e['entry_type'] === 'player' && $e['team_id'] === null && $e['player_id'] !== null
                && collect($s->players)->contains('id', $e['player_id']);
        }
        $team = collect($s->teams)->firstWhere('id', $e['team_id']);
        $members = collect($s->members)->where('team_id', $e['team_id']);

        return $e['entry_type'] === 'team' && $e['player_id'] === null && $team !== null && $team['category_id'] === $s->categoryId
            && $members->count() === 2 && $members->pluck('player_id')->unique()->count() === 2
            && $members->pluck('role_in_team')->sort()->values()->all() === ['back', 'front']
            && $members->every(fn (array $member): bool => collect($s->players)->contains('id', $member['player_id']));
    }

    private function validAuthor(CompetitionSnapshot $s, array $m, array $row): bool
    {
        if (! in_array($row['side'], ['home', 'away'], true)) {
            return false;
        }
        $entry = collect($s->entries)->firstWhere('id', $m[$row['side'].'_entry_id']);
        $player = collect($s->players)->firstWhere('id', $row['player_id']);

        return $entry !== null && $player !== null && $player['user_id'] === $row['user_id']
            && in_array($row['player_id'], $this->entryPlayers($s, $entry), true);
    }
}
