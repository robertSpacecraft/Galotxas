<?php

namespace App\Services\LeagueCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\ResultRevisionCanonicalJson as Json;
use InvalidArgumentException;
use JsonException;

final class LeagueOfficialSourceV2
{
    public const SCHEMA = 'league-source-v2';

    private const MEMBER = ['player_id' => 'id', 'role' => 's'];

    private const ENTRY = [
        'id' => 'id', 'entry_type' => 's', 'player_id' => '?id', 'team_id' => '?id', 'members' => ['*' => self::MEMBER],
    ];

    private const WITHDRAWAL = [
        'id' => 'id', 'observation_id' => 'id', 'affected_player_id' => '?id', 'context' => 's',
        'manifest_id' => '?id', 'confirmation_version' => 'id',
    ];

    private const COORDINATES = ['id' => 'id', 'round_id' => 'id', 'home_entry_id' => 'id', 'away_entry_id' => 'id'];

    private const REPORT = ['id' => 'id', 'side' => 's', 'player_id' => 'id', 'home_score' => 'n', 'away_score' => 'n', 'status' => 's'];

    private const STATE = ['status' => 's', 'home_score' => '?n', 'away_score' => '?n', 'winner_entry_id' => '?id', 'reports' => ['*' => self::REPORT]];

    private const REVISION = [
        'id' => 'id', 'sequence' => 'id', 'manifest_id' => 'id', 'event' => 's', 'before' => self::STATE,
        'after' => self::STATE, 'withdrawal_id' => '?id', 'archive_event_id' => '?id', 'report_id' => '?id',
    ];

    private const CAUSE = ['id' => 'id', 'withdrawal_id' => 'id', 'observation_id' => 'id', 'action' => 's', 'previous' => self::STATE];

    /** G0.4: audited closure of one report/request; present only when the fixture has any. */
    private const INCIDENT_RESOLUTION = ['id' => 'id', 'revision_sequence' => 'n', 'evidence_digest' => 'digest', 'evidence' => 'array'];

    private const GENESIS = [
        'schema' => 's', 'category_id' => 'id', 'championship_id' => 'id', 'modality' => 's',
        'boundary_kind' => 's', 'boundary_origin' => 's', 'observed' => 'array',
    ];

    private const MANIFEST = [
        'schema' => 's', 'category_id' => 'id', 'championship_id' => 'id', 'modality' => 's',
        'genesis_id' => 'id', 'genesis_digest' => 'digest', 'generation_sequence' => 'id',
        'generation_run_id' => 's', 'provenance_type' => 's', 'generator_version' => 's',
        'affected_categories' => ['*' => 'id'], 'cohort' => ['*' => self::ENTRY],
        'rounds' => ['*' => ['id' => 'id', 'order' => 'id', 'type' => 's', 'phase' => '?s', 'stage' => '?s']],
        'fixtures' => ['*' => self::COORDINATES],
    ];

    private const SHAPE = [
        'schema' => 's', 'competition_part' => 's',
        'category' => ['id' => 'id', 'championship_id' => 'id', 'season_id' => 'id', 'modality' => 's'],
        'rules' => 'array',
        'provenance' => [
            'genesis' => ['id' => 'id', 'digest' => 'digest', 'document' => self::GENESIS],
            'manifests' => ['*' => [
                'id' => 'id', 'digest' => 'digest', 'previous_sequence' => '?id',
                'previous_digest' => '?digest', 'document' => self::MANIFEST,
            ]],
        ],
        'sets' => ['S' => ['*' => 'id'], 'A' => ['*' => 'id'], 'E' => ['*' => 'id'], 'P' => ['*' => 'id']],
        'participants' => ['*' => self::ENTRY + ['cohort_member' => 'bool', 'eligible' => 'bool', 'withdrawal' => ['?' => self::WITHDRAWAL]]],
        'fixtures' => ['*' => self::COORDINATES + [
            'outcome' => 's', 'state' => self::STATE, 'revisions' => ['*' => self::REVISION], 'withdrawal_cause' => ['?' => self::CAUSE],
            '~incident_resolutions' => ['*' => self::INCIDENT_RESOLUTION],
        ]],
        'classification' => ['*' => [
            'position' => 'id', 'entry_id' => 'id', 'played' => 'n', 'wins' => 'n', 'losses' => 'n',
            'points' => 'n', 'games_for' => 'n', 'games_against' => 'n', 'games_diff' => 'i',
        ]],
    ];

    public function __construct(private readonly LeagueOfficialRulesV2 $rules, private readonly VerifyLeagueOfficialSportV2 $sport) {}

    /** Project only the evidence c4 verified during the authoritative read. */
    public function project(LeagueCompetitionSource $source): array
    {
        self::assert($source->status === 'ready' && $source->snapshot !== null && $source->competition !== null, 'fuente c4');
        $snapshot = $source->snapshot;
        $evidence = $source->evidence;
        $genesis = $this->projectDocument($evidence['genesis'], 'genesis');
        $manifests = array_map(fn ($row) => $this->projectDocument($row, 'manifest') + [
            'previous_sequence' => $row['previous_generation_sequence'], 'previous_digest' => $row['previous_manifest_digest'],
        ], $evidence['manifests']);
        $observations = array_column($evidence['observations'], null, 'withdrawal_id');
        $withdrawals = array_column($snapshot->withdrawals, null, 'category_entry_id');
        $withdrawalsById = array_column($snapshot->withdrawals, null, 'id');
        $entries = array_column($snapshot->entries, null, 'id');
        $sets = $source->sets;
        $participants = [];
        foreach ($sets['P'] as $id) {
            $entry = $entries[$id];
            $members = collect($snapshot->members)->where('team_id', $entry['team_id'])->sortBy('player_id')
                ->map(fn ($member) => ['player_id' => $member['player_id'], 'role' => $member['role_in_team']])->values()->all();
            $withdrawal = null;
            if (isset($withdrawals[$id])) {
                $record = $withdrawals[$id];
                $observation = $observations[$record['id']];
                $withdrawal = ['id' => $record['id'], 'observation_id' => $observation['id'],
                    'affected_player_id' => $record['affected_player_id'], 'context' => $observation['generation_context'],
                    'manifest_id' => $observation['manifest_id'], 'confirmation_version' => $observation['confirmation_version']];
            }
            $participants[] = self::select($entry, self::ENTRY) + ['members' => $members] + [
                'cohort_member' => in_array($id, $sets['A'], true), 'eligible' => in_array($id, $sets['E'], true),
                'withdrawal' => $withdrawal,
            ];
        }
        $outcomes = [];
        foreach ($source->competition->fixtures as $classified) {
            $outcomes[$classified->matchId] = $classified->outcome->value;
        }
        $reports = collect($snapshot->reports)->groupBy('game_match_id');
        $causes = array_column($snapshot->withdrawalMatches, null, 'game_match_id');
        $fixtures = [];
        foreach ($snapshot->matches as $row) {
            $id = $row['id'];
            $revisions = array_map(function (array $revision): array {
                $details = json_decode($revision['causal_payload'], true, flags: JSON_THROW_ON_ERROR)['details'];

                return [
                    'id' => $revision['id'], 'sequence' => $revision['revision_sequence'], 'manifest_id' => $revision['manifest_id'],
                    'event' => $revision['event_kind'],
                    'before' => $this->state(json_decode($revision['before_state_payload'], true, flags: JSON_THROW_ON_ERROR)),
                    'after' => $this->state(json_decode($revision['after_state_payload'], true, flags: JSON_THROW_ON_ERROR)),
                    'withdrawal_id' => $revision['cause_withdrawal_id'], 'archive_event_id' => $details['archive_event_id'] ?? null,
                    'report_id' => $details['report_id'] ?? null,
                ];
            }, $evidence['revisions'][$id]);
            $cause = null;
            if (isset($causes[$id])) {
                $record = $causes[$id];
                $linked = array_values(array_filter($revisions, fn ($revision) => $revision['withdrawal_id'] === $record['withdrawal_id']));
                self::assert(count($linked) === 1 && isset($withdrawalsById[$record['withdrawal_id']]), 'revisión causal');
                $before = $linked[0]['before'];
                foreach (['status', 'home_score', 'away_score', 'winner_entry_id'] as $field) {
                    self::assert($record['previous_'.$field] === $before[$field], 'estado previo de retirada');
                }
                $cause = ['id' => $record['id'], 'withdrawal_id' => $record['withdrawal_id'],
                    'observation_id' => $observations[$record['withdrawal_id']]['id'], 'action' => $record['action'], 'previous' => $before];
            }
            $fixture = self::select($row, self::COORDINATES) + [
                'state' => $this->state($row + ['reports' => $reports->get($id, collect())->all()]),
                'outcome' => $outcomes[$id], 'revisions' => $revisions, 'withdrawal_cause' => $cause,
            ];
            // Byte-compatible extension: the key exists only when resolutions do.
            $closures = array_values(array_filter($snapshot->incidentResolutions, fn (array $resolution) => $resolution['game_match_id'] === $id));
            if ($closures !== []) {
                $fixture['incident_resolutions'] = array_map(fn (array $resolution): array => [
                    'id' => $resolution['id'], 'revision_sequence' => $resolution['revision_sequence'],
                    'evidence_digest' => $resolution['evidence_digest'],
                    'evidence' => json_decode($resolution['evidence_payload'], true, flags: JSON_THROW_ON_ERROR),
                ], $closures);
            }
            $fixtures[] = $fixture;
        }
        $rules = $this->rules->rules($snapshot->type->value);
        $payload = [
            'schema' => self::SCHEMA, 'competition_part' => 'league',
            'category' => ['id' => $snapshot->categoryId, ...$evidence['coordinates'], 'modality' => $snapshot->type->value],
            'rules' => $rules, 'provenance' => compact('genesis', 'manifests'), 'sets' => $sets,
            'participants' => $participants, 'fixtures' => $fixtures,
            'classification' => $this->rules->classify($rules, $sets['E'], $fixtures),
        ];

        return $this->decode(Json::encode($payload));
    }

    public function decode(string $bytes): array
    {
        try {
            $payload = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            $this->shape($payload, self::SHAPE, 'fuente');
            self::assert(Json::encode($payload) === $bytes, 'bytes canónicos');
            self::assert($payload['schema'] === self::SCHEMA && $payload['competition_part'] === 'league', 'esquema');
            $genesis = $payload['provenance']['genesis']['document'];
            if ($genesis['boundary_kind'] === 'empty_instrumented') {
                self::assert($genesis['observed'] === [], 'frontera vacía');
            } else {
                $this->shape($genesis['observed'], ['scope' => 's', 'round_ids' => ['*' => 'id'], 'fixture_ids' => ['*' => 'id']], 'frontera observada');
            }
            self::assert(Json::encode($payload['rules']) === Json::encode($this->rules->rules($payload['category']['modality'])), 'ruleset');
            $this->sport->verify($payload);

            return $payload;
        } catch (JsonException|InvalidArgumentException) {
            throw new OfficialResultSourceIntegrityException('Evidencia oficial no canónica.');
        }
    }

    private function projectDocument(array $row, string $kind): array
    {
        self::assert($row[$kind.'_payload'] === Json::encode($row['data']), 'documento '.$kind);

        return ['id' => $row['id'], 'digest' => $row[$kind.'_digest'], 'document' => $row['data']];
    }

    private function state(array $state): array
    {
        return self::select($state, self::STATE) + [
            'reports' => array_map(fn ($report) => self::select($report, self::REPORT), $state['reports']),
        ];
    }

    /** The nested parts are supplied explicitly by the projection. */
    private static function select(array $data, array $shape): array
    {
        return array_intersect_key($data, array_filter($shape, 'is_string'));
    }

    private function shape(mixed $value, array|string $shape, string $field): void
    {
        if (is_string($shape)) {
            if ($value === null && str_starts_with($shape, '?')) {
                return;
            }
            self::assert(match (ltrim($shape, '?')) {
                'id' => is_int($value) && $value > 0,
                'n' => is_int($value) && $value >= 0,
                'i' => is_int($value),
                'bool' => is_bool($value),
                'digest' => is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1,
                's' => is_string($value) && $value !== '',
                'array' => is_array($value),
            }, $field);

            return;
        }
        if (isset($shape['?'])) {
            if ($value !== null) {
                $this->shape($value, $shape['?'], $field);
            }

            return;
        }
        self::assert(is_array($value), $field);
        if (isset($shape['*'])) {
            self::assert(array_is_list($value), $field);
            foreach ($value as $element) {
                $this->shape($element, $shape['*'], $field);
            }

            return;
        }
        $required = $optional = [];
        foreach ($shape as $key => $type) {
            if (str_starts_with($key, '~')) {
                $optional[substr($key, 1)] = $type;
            } else {
                $required[$key] = $type;
            }
        }
        $present = array_intersect_key($optional, $value);
        self::assert(count($value) === count($required) + count($present) && array_diff_key($required, $value) === [], $field);
        foreach ($required as $key => $type) {
            $this->shape($value[$key], $type, $key);
        }
        // An optional extension is never present empty: absence is the v2 baseline.
        foreach ($present as $key => $type) {
            self::assert(is_array($value[$key]) && $value[$key] !== [], $key);
            $this->shape($value[$key], $type, $key);
        }
    }

    public static function assert(bool $condition, string $field): void
    {
        if (! $condition) {
            throw new OfficialResultSourceIntegrityException('Evidencia oficial Liga v2 incoherente: '.$field.'.');
        }
    }
}
