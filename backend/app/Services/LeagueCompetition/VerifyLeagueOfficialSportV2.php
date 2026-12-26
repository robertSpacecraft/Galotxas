<?php

namespace App\Services\LeagueCompetition;

use App\Services\LeagueCompetition\LeagueOfficialSourceV2 as Source;
use App\Services\LeagueIncident\LeagueIncidentEvidence;
use App\Services\ResultRevisionCanonicalJson as Json;

/** Rebuild the sporting meaning of a decoded v2 document without a live lookup. */
final class VerifyLeagueOfficialSportV2
{
    private const EMPTY = ['status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null, 'reports' => []];

    private const SPORT_FIELDS = ['id', 'entry_type', 'player_id', 'team_id', 'members'];

    public function __construct(private readonly LeagueOfficialRulesV2 $rules) {}

    public function verify(array $payload): void
    {
        $manifest = $this->provenance($payload['category'], $payload['provenance']);
        $cohort = array_column($manifest['document']['cohort'], null, 'id');
        $entries = $this->participants($payload, $manifest, $cohort);
        $fixtureIds = array_column($payload['fixtures'], 'id');
        Source::assert($fixtureIds === array_column($manifest['document']['fixtures'], 'id'), 'fixtures del manifest vigente');
        $seen = [];
        $closures = [];
        foreach ($payload['fixtures'] as $index => $fixture) {
            $coordinates = $manifest['document']['fixtures'][$index];
            Source::assert(array_intersect_key($fixture, $coordinates) === $coordinates, 'coordenadas de fixture');
            $this->fixture($fixture, $entries, $manifest['id'], $payload['rules']['match_target_score'], $seen, $closures);
        }
        Source::assert(Json::encode($payload['classification'])
            === Json::encode($this->rules->classify($payload['rules'], $payload['sets']['E'], $payload['fixtures'])), 'clasificación recalculada');
    }

    private function provenance(array $category, array $chain): array
    {
        $genesis = $chain['genesis'];
        $document = $genesis['document'];
        Source::assert($document['schema'] === 'league-genesis-v1' && $document['category_id'] === $category['id']
            && $document['championship_id'] === $category['championship_id'] && $genesis['digest'] === Json::digest($document)
            && in_array($document['modality'], ['singles', 'doubles'], true), 'genesis');
        if ($document['boundary_kind'] === 'empty_instrumented') {
            Source::assert($document['boundary_origin'] === 'category_creation', 'origen de genesis');
        } else {
            Source::assert($document['boundary_kind'] === 'legacy_boundary' && $document['boundary_origin'] === 'legacy_observation'
                && in_array($document['observed']['scope'], ['league_generation', 'withdrawal_preparation'], true), 'origen observado de genesis');
            $this->ordered($document['observed']['round_ids']);
            $this->ordered($document['observed']['fixture_ids']);
        }
        $this->ordered(array_column($chain['manifests'], 'id'));
        $previous = null;
        $runs = [];
        foreach ($chain['manifests'] as $index => $manifest) {
            $data = $manifest['document'];
            $run = $data['generation_run_id'];
            Source::assert($data['schema'] === 'league-generation-v1' && $data['provenance_type'] === 'instrumented_generation'
                && $data['generator_version'] === 'round-robin-v1' && $data['category_id'] === $category['id']
                && $data['championship_id'] === $category['championship_id'] && $data['genesis_id'] === $genesis['id']
                && $data['genesis_digest'] === $genesis['digest'] && $data['generation_sequence'] === $index + 1
                && $manifest['previous_sequence'] === ($previous['document']['generation_sequence'] ?? null)
                && $manifest['previous_digest'] === ($previous['digest'] ?? null) && $manifest['digest'] === Json::digest($data)
                && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $run) === 1
                && ! isset($runs[$run]), 'cadena de manifests');
            $this->ordered($data['affected_categories']);
            Source::assert(in_array($category['id'], $data['affected_categories'], true), 'lote declarado');
            $this->calendar($data);
            $previous = $manifest;
            $runs[$run] = true;
        }
        Source::assert($previous !== null && $previous['document']['modality'] === $category['modality'], 'manifest vigente');

        return $previous;
    }

    private function calendar(array $document): void
    {
        $entries = array_column($document['cohort'], 'id');
        $roundIds = array_column($document['rounds'], 'id');
        $this->ordered($entries);
        $this->ordered($roundIds);
        $this->ordered(array_column($document['fixtures'], 'id'));
        $this->identities($document['cohort'], $document['modality']);
        // Round-robin structure of every manifest: N-1 rounds for an even N, N for an odd N,
        // orders exactly 1..R and floor(N/2) fixtures per round.
        $size = count($entries);
        $expectedRounds = $size % 2 === 0 ? $size - 1 : $size;
        Source::assert($size >= 2 && count($roundIds) === $expectedRounds, 'número reglamentario de rondas');
        $roundOrders = [];
        foreach ($document['rounds'] as $round) {
            Source::assert($round['type'] === 'league' && $round['phase'] === 'league' && $round['stage'] === 'matchday'
                && ! isset($roundOrders[$round['order']]), 'ronda acreditada');
            $roundOrders[$round['order']] = true;
        }
        $orders = array_keys($roundOrders);
        sort($orders, SORT_NUMERIC);
        Source::assert($orders === range(1, $expectedRounds), 'órdenes consecutivos de ronda');
        $pairs = [];
        $slots = [];
        $perRound = array_fill_keys($roundIds, 0);
        foreach ($document['fixtures'] as $fixture) {
            $round = $fixture['round_id'];
            $home = $fixture['home_entry_id'];
            $away = $fixture['away_entry_id'];
            $pair = min($home, $away).':'.max($home, $away);
            Source::assert(in_array($round, $roundIds, true) && in_array($home, $entries, true)
                && in_array($away, $entries, true) && $home !== $away && ! isset($pairs[$pair])
                && ! isset($slots[$round][$home]) && ! isset($slots[$round][$away]), 'calendario acreditado');
            $slots[$round][$home] = $slots[$round][$away] = true;
            $pairs[$pair] = true;
            $perRound[$round]++;
        }
        foreach ($perRound as $fixtures) {
            Source::assert($fixtures === intdiv($size, 2), 'partidos por ronda');
        }
        Source::assert(count($pairs) === intdiv($size * ($size - 1), 2)
            && count($slots) === count($roundIds), 'calendario completo');
    }

    private function participants(array $payload, array $manifest, array $cohort): array
    {
        $ids = array_column($payload['participants'], 'id');
        $this->ordered($ids);
        $this->identities($payload['participants'], $payload['category']['modality']);
        $eligible = [];
        $withdrawals = [];
        $observations = [];
        $everScheduled = [];
        foreach ($payload['provenance']['manifests'] as $historical) {
            $everScheduled += array_fill_keys(array_column($historical['document']['cohort'], 'id'), true);
        }
        foreach ($payload['participants'] as $entry) {
            $id = $entry['id'];
            $withdrawal = $entry['withdrawal'];
            $member = isset($cohort[$id]);
            Source::assert($member === $entry['cohort_member'], 'pertenencia a cohorte');
            if ($member) {
                Source::assert(array_intersect_key($entry, array_flip(self::SPORT_FIELDS)) === $cohort[$id], 'identidad por valor de cohorte');
            }
            if ($withdrawal === null) {
                Source::assert($member && $entry['eligible'], 'participante elegible');
                $eligible[] = $id;

                continue;
            }
            $context = $member ? 'manifested_generation' : 'before_first_generation';
            Source::assert(! $entry['eligible'] && $withdrawal['context'] === $context && $withdrawal['confirmation_version'] === 3
                && $withdrawal['manifest_id'] === ($member ? $manifest['id'] : null)
                && ! isset($withdrawals[$withdrawal['id']]) && ! isset($observations[$withdrawal['observation_id']])
                && ($withdrawal['affected_player_id'] === null || in_array($withdrawal['affected_player_id'], $this->players($entry), true)),
                'retirada acreditada');
            if (! $member) {
                Source::assert($payload['provenance']['genesis']['document']['boundary_kind'] === 'empty_instrumented'
                    && ! isset($everScheduled[$id]), 'retirada anterior al primer calendario');
            }
            $withdrawals[$withdrawal['id']] = $observations[$withdrawal['observation_id']] = true;
        }
        $a = array_keys($cohort);
        Source::assert(array_diff($a, $ids) === [] && $payload['sets'] === ['A' => $a, 'E' => $eligible, 'P' => $ids, 'S' => $a], 'conjuntos S/A/E/P');

        return array_column($payload['participants'], null, 'id');
    }

    private function identities(array $entries, string $modality): void
    {
        Source::assert(in_array($modality, ['singles', 'doubles'], true), 'modalidad');
        $players = [];
        $teams = [];
        foreach ($entries as $entry) {
            $members = $entry['members'];
            $memberIds = array_column($members, 'player_id');
            $roles = array_column($members, 'role');
            sort($roles);
            $this->ordered($memberIds);
            Source::assert($modality === 'singles'
                ? $entry['entry_type'] === 'player' && $entry['player_id'] !== null && $entry['team_id'] === null && $members === []
                : $entry['entry_type'] === 'team' && $entry['player_id'] === null && $entry['team_id'] !== null
                    && $roles === ['back', 'front'] && ! isset($teams[$entry['team_id']]), 'composición histórica');
            if ($entry['team_id'] !== null) {
                $teams[$entry['team_id']] = true;
            }
            foreach ($this->players($entry) as $player) {
                Source::assert(! isset($players[$player]), 'jugador duplicado');
                $players[$player] = true;
            }
        }
    }

    private function players(array $entry): array
    {
        return $entry['entry_type'] === 'player' ? [$entry['player_id']] : array_column($entry['members'], 'player_id');
    }

    private function ordered(array $ids): void
    {
        $sorted = array_values(array_unique($ids));
        sort($sorted, SORT_NUMERIC);
        Source::assert($ids === $sorted, 'identificadores ordenados y únicos');
    }

    private function fixture(array $fixture, array $entries, int $manifest, int $target, array &$seen, array &$closures): void
    {
        $home = $entries[$fixture['home_entry_id']];
        $away = $entries[$fixture['away_entry_id']];
        $cause = $fixture['withdrawal_cause'];
        $prior = Json::encode(self::EMPTY);
        $linked = 0;
        foreach ($fixture['revisions'] as $index => $revision) {
            Source::assert($revision['sequence'] === $index + 1 && $revision['manifest_id'] === $manifest
                && ! isset($seen[$revision['id']]) && Json::encode($revision['before']) === $prior, 'continuidad de revisiones');
            $seen[$revision['id']] = true;
            $this->state($revision['after'], $home, $away, $target, $fixture);
            $this->event($revision, $cause, $fixture['revisions'][$index - 1] ?? null);
            $linked += (int) ($revision['withdrawal_id'] !== null);
            $prior = Json::encode($revision['after']);
        }
        $state = $fixture['state'];
        $this->state($state, $home, $away, $target, $fixture);
        Source::assert($prior === Json::encode($state), 'cabeza deportiva del fixture');
        $closedReports = $this->incidentResolutions($fixture, $home, $away, $closures);
        if ($state['status'] === 'validated') {
            $outcome = $home['eligible'] && $away['eligible'] ? 'genuine_eligible' : 'genuine_withdrawn';
            Source::assert($cause === null && $linked === 0 && $fixture['outcome'] === $outcome, 'resultado genuino');

            return;
        }
        Source::assert($state['status'] === 'cancelled' && $this->emptyScore($state) && $cause !== null && $linked === 1
            && $fixture['outcome'] === $cause['action'], 'cancelación causal');
        $owners = array_filter([$home['withdrawal'], $away['withdrawal']], fn ($w) => $w !== null && $w['id'] === $cause['withdrawal_id']
            && $w['observation_id'] === $cause['observation_id'] && $w['manifest_id'] === $manifest);
        Source::assert(count($owners) === 1, 'titular de la retirada');
        $before = $cause['previous'];
        Source::assert(match ($cause['action']) {
            'not_played' => in_array($before['status'], ['scheduled', 'postponed'], true) && $this->emptyScore($before)
                && $this->closedBefore($before['reports'], $closedReports, $fixture['revisions'], $cause['withdrawal_id']),
            'legacy_annulled' => $before['status'] === 'validated',
            default => false,
        }, 'valores previos de la cancelación');
    }

    /**
     * G0.4: identity, membership, integrity, exact coverage and causality of
     * each audited closure. Returns closed report IDs with their anchor.
     *
     * @return array<int, int>
     */
    private function incidentResolutions(array $fixture, array $home, array $away, array &$closures): array
    {
        $rows = $fixture['incident_resolutions'] ?? [];
        $this->ordered(array_column($rows, 'id'));
        $reports = array_column($fixture['state']['reports'], null, 'id');
        $covered = [LeagueIncidentEvidence::REPORT => [], LeagueIncidentEvidence::REQUEST => []];
        foreach ($rows as $row) {
            $evidence = $row['evidence'];
            Source::assert(! isset($closures[$row['id']]) && LeagueIncidentEvidence::validPayload($evidence)
                && Json::digest($evidence) === $row['evidence_digest'] && $evidence['game_match_id'] === $fixture['id']
                && ! isset($covered[$evidence['type']][$evidence['id']])
                && $row['revision_sequence'] <= count($fixture['revisions'])
                && in_array($evidence['player_id'], $this->players($evidence['side'] === 'home' ? $home : $away), true), 'resolución de incidencia');
            $closures[$row['id']] = true;
            if ($evidence['type'] === LeagueIncidentEvidence::REPORT) {
                $report = $reports[$evidence['id']] ?? null;
                $introduced = array_values(array_filter($fixture['revisions'], fn (array $revision) => $revision['report_id'] === $evidence['id']));
                Source::assert($report !== null && Json::encode($report) === Json::encode(array_intersect_key($evidence, $report))
                    && count($introduced) === 1 && $introduced[0]['sequence'] <= $row['revision_sequence'], 'cobertura causal de reporte');
            } else {
                Source::assert($evidence['status'] === 'submitted', 'resolución de reprogramación pendiente');
            }
            $covered[$evidence['type']][$evidence['id']] = $row['revision_sequence'];
        }

        return $covered[LeagueIncidentEvidence::REPORT];
    }

    /** Every report present before a not-played withdrawal was closed before that event. */
    private function closedBefore(array $reports, array $closed, array $revisions, int $withdrawalId): bool
    {
        $event = array_values(array_filter($revisions, fn (array $revision) => $revision['withdrawal_id'] === $withdrawalId));
        if (count($event) !== 1) {
            return false;
        }
        foreach ($reports as $report) {
            if (! isset($closed[$report['id']]) || $closed[$report['id']] >= $event[0]['sequence']) {
                return false;
            }
        }

        return true;
    }

    private function state(array $state, array $home, array $away, int $target, array $fixture): void
    {
        Source::assert(in_array($state['status'], ['scheduled', 'submitted', 'validated', 'under_review', 'postponed', 'cancelled'], true), 'estado deportivo');
        if (! $this->emptyScore($state) || $state['status'] === 'validated') {
            Source::assert($this->rules->validScore($target, $state['home_score'], $state['away_score']), 'tanteo reglamentario');
            $winner = $state['home_score'] > $state['away_score'] ? $fixture['home_entry_id'] : $fixture['away_entry_id'];
            Source::assert($state['winner_entry_id'] === $winner
                || ($state['status'] !== 'validated' && $state['winner_entry_id'] === null), 'ganador');
        }
        $this->ordered(array_column($state['reports'], 'id'));
        $sides = [];
        foreach ($state['reports'] as $report) {
            Source::assert(in_array($report['side'], ['home', 'away'], true)
                && ! isset($sides[$report['side']]) && in_array($report['status'], ['submitted', 'validated', 'conflict'], true)
                && $this->rules->validScore($target, $report['home_score'], $report['away_score'])
                && in_array($report['player_id'], $this->players($report['side'] === 'home' ? $home : $away), true), 'reporte deportivo');
            $sides[$report['side']] = true;
        }
    }

    private function emptyScore(array $state): bool
    {
        return $state['home_score'] === null && $state['away_score'] === null && $state['winner_entry_id'] === null;
    }

    private function event(array $r, ?array $cause, ?array $previous): void
    {
        $before = $r['before'];
        $after = $r['after'];
        $event = $r['event'];
        if ($r['withdrawal_id'] !== null) {
            Source::assert($cause !== null && $cause['withdrawal_id'] === $r['withdrawal_id'] && $event === 'withdrawal_'.$cause['action']
                && $cause['previous'] === $before && $after['status'] === 'cancelled' && $this->emptyScore($after)
                && $after['reports'] === $before['reports'] && $r['archive_event_id'] === null && $r['report_id'] === null, 'evento de retirada');

            return;
        }
        if ($r['report_id'] !== null) {
            $this->reportEvent($r, $previous);

            return;
        }
        Source::assert($before['reports'] === $after['reports'], 'reportes ajenos al evento');
        if ($r['archive_event_id'] !== null) {
            Source::assert($event === 'admin_status_changed' && $before['status'] === 'scheduled'
                && $this->emptyScore($before) && $before['reports'] === [] && $after === array_replace($before, ['status' => 'postponed']), 'causa de archivo');

            return;
        }
        $scoresBefore = [$before['home_score'], $before['away_score'], $before['winner_entry_id']];
        $scoresAfter = [$after['home_score'], $after['away_score'], $after['winner_entry_id']];
        $removed = false;
        foreach ($scoresBefore as $i => $value) {
            $removed = $removed || ($value !== null && $scoresAfter[$i] === null);
        }
        $created = ! $removed && $this->emptyScore($before) && ! $this->emptyScore($after);
        $validated = ! $removed && ! $created && ! $this->emptyScore($before) && $before['status'] !== 'validated'
            && $after['status'] === 'validated' && array_slice($scoresBefore, 0, 2) === array_slice($scoresAfter, 0, 2)
            && ($scoresBefore[2] === null || $scoresBefore[2] === $scoresAfter[2]);
        $expected = match (true) {
            $removed => 'admin_reset_result',
            $created => 'admin_set_result',
            $validated => 'admin_validate_result',
            $scoresBefore !== $scoresAfter => 'admin_correct_result',
            $before['status'] !== $after['status'] => 'admin_status_changed',
            default => 'admin_attribution_changed',
        };
        Source::assert($event === $expected || ($event === 'conflict_resolved' && $before['status'] === 'under_review'
            && $after['status'] === 'validated'), 'tipo de transición deportiva');
    }

    private function reportEvent(array $revision, ?array $priorRevision): void
    {
        $before = $revision['before'];
        $after = $revision['after'];
        $old = array_column($before['reports'], null, 'id');
        $next = array_column($after['reports'], null, 'id');
        $added = array_diff_key($next, $old);
        $report = $added[$revision['report_id']] ?? null;
        Source::assert($revision['archive_event_id'] === null && $report !== null && count($added) === 1
            && count($next) === count($old) + 1 && array_diff_key($old, $next) === [], 'alta por reporte');
        foreach ($old as $id => $previous) {
            Source::assert($next[$id] === array_replace($previous, ['status' => $report['status']]), 'continuidad de reporte');
        }
        $prior = $before['reports'][0] ?? null;
        $agree = $prior !== null && $prior['home_score'] === $report['home_score'] && $prior['away_score'] === $report['away_score'];
        // R1: the first report of an untouched match may validate it directly.
        $direct = $old === [] && $after['status'] === 'validated';
        if ($direct) {
            Source::assert(Json::encode($before) === Json::encode(self::EMPTY), 'origen de la validación directa');
        } elseif ($before['status'] === 'validated') {
            Source::assert(! $agree && $priorRevision !== null && $priorRevision['event'] === 'report_submitted'
                && $priorRevision['after']['status'] === 'validated' && $priorRevision['report_id'] === ($prior['id'] ?? null), 'discrepancia sobre validación directa');
        }
        [$event, $reportStatus, $matchStatus] = match (true) {
            $direct => ['report_submitted', 'validated', 'validated'],
            $old === [] => ['report_submitted', 'submitted', 'submitted'],
            $agree => ['reports_agreed', 'validated', 'validated'],
            default => ['reports_disagreed', 'conflict', 'under_review'],
        };
        Source::assert($revision['event'] === $event && $report['status'] === $reportStatus && $after['status'] === $matchStatus
            && ($agree || $direct ? $after['home_score'] === $report['home_score'] && $after['away_score'] === $report['away_score']
                : $this->emptyScore($after)), 'resultado de reportes');
    }
}
