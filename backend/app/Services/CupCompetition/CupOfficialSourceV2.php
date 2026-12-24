<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\GameMatchResultRevisionWriter as Journal;
use App\Services\ResultRevisionCanonicalJson as Json;
use InvalidArgumentException;
use JsonException;

/** Canonical form of the evidence. Historical references are resolved by VerifyCupOfficialSourceV2. */
final class CupOfficialSourceV2
{
    public const SCHEMA = 'cup-source-v2';

    private const CATEGORY = ['id' => 'id', 'championship_id' => 'id', 'season_id' => 'id', 'modality' => 's'];

    private const LEAGUE = ['official_result_id' => 'id', 'version' => 'id', 'source_schema' => 's', 'source_digest' => 'digest'];

    private const REFERENCE = ['id' => 'id', 'digest' => 'digest'];

    private const REPORT = [
        'id' => 'id', 'side' => 's', 'user_id' => 'id', 'player_id' => 'id', 'home_score' => 'n', 'away_score' => 'n', 'status' => 's',
    ];

    private const STATE = [
        'schema' => 's', 'game_match_id' => 'id', 'round_id' => 'id', 'home_entry_id' => 'id', 'away_entry_id' => 'id',
        'status' => 's', 'home_score' => '?n', 'away_score' => '?n', 'winner_entry_id' => '?id', 'submitted_by' => '?id',
        'validated_by' => '?id', 'reports' => ['*' => self::REPORT],
    ];

    private const IDENTITY = ['identity_projection' => 's', 'display_name_snapshot' => 's', 'public_display_name' => 's'];

    private const SHAPE = [
        'schema' => 's', 'competition_part' => 's', 'category' => self::CATEGORY, 'league' => self::LEAGUE,
        'draw' => ['id' => 'id', 'sequence' => 'id', 'digest' => 'digest'],
        'selection' => ['*' => ['seed' => 'id', 'entry_id' => 'id', 'league_position' => 'id']],
        'renunciations' => ['*' => self::REFERENCE],
        'fixtures' => ['*' => ['stage' => 's', 'state' => self::STATE, 'revisions' => ['*' => self::REFERENCE]]],
        'withdrawals' => ['*' => self::REFERENCE], 'resolutions' => ['*' => self::REFERENCE],
        'positions' => ['*' => [
            'position' => 'id', 'entry_id' => 'id', 'match_id' => 'id', 'source' => 's', 'withdrawal_ids' => ['*' => 'id'],
            'semifinal' => ['match_id' => 'id', 'source' => 's', 'withdrawal_ids' => ['*' => 'id']],
        ]],
        'identities' => ['*' => ['entry_id' => 'id'] + self::IDENTITY],
    ];

    /** Construct only from the verified B4.2 state and B4.1 facts frozen by the draw. */
    public function project(array $state, array $renunciations, array $identities): array
    {
        $draw = $state['draw']['payload'];
        self::assert($state['progress']['classification_complete'], 'cuatro posiciones');
        $fixtures = [];
        foreach ([...$state['semifinals'], $state['later']['final'], $state['later']['third_place']] as $match) {
            $id = $match['id'];
            $revisions = [];
            foreach ($state['revisions'][$id] as $revisionId => $digest) {
                $revisions[] = ['id' => $revisionId, 'digest' => $digest];
            }
            $reports = [];
            foreach ($state['reports'] as $report) {
                if ($report['game_match_id'] === $id) {
                    $reports[] = array_intersect_key($report, self::REPORT);
                }
            }
            $fixtures[] = ['stage' => $match['stage'], 'state' => [
                'schema' => Journal::STATE_SCHEMA, 'game_match_id' => $id,
                'home_entry_id' => $match['entry_ids'][0], 'away_entry_id' => $match['entry_ids'][1], 'reports' => $reports,
            ] + array_intersect_key($match, self::STATE), 'revisions' => $revisions];
        }
        usort($identities, fn (array $a, array $b): int => $a['entry_id'] <=> $b['entry_id']);

        return $this->decode(Json::encode([
            'schema' => self::SCHEMA, 'competition_part' => 'cup',
            'category' => $draw['category'], 'league' => $draw['league'],
            'draw' => ['id' => $state['draw']['row']['id'], 'sequence' => $draw['draw_sequence'],
                'digest' => $state['draw']['row']['payload_digest']],
            'selection' => $draw['selection'], 'renunciations' => self::references($renunciations),
            'fixtures' => $fixtures, 'withdrawals' => self::references($state['withdrawals']),
            'resolutions' => self::references($state['resolutions']), 'positions' => self::positions($state['progress']),
            'identities' => $identities,
        ]));
    }

    public function decode(string $bytes): array
    {
        try {
            $payload = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            $this->assertShape($payload, self::SHAPE, 'raíz');
            self::assert(Json::encode($payload) === $bytes, 'bytes canónicos');
            self::assert($payload['schema'] === self::SCHEMA && $payload['competition_part'] === 'cup', 'esquema');

            return $payload;
        } catch (JsonException|InvalidArgumentException) {
            throw new OfficialResultSourceIntegrityException('Evidencia oficial de Copa no canónica.');
        }
    }

    public static function references(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return array_map(fn (array $row): array => ['id' => $row['id'], 'digest' => Json::digest($row)], $rows);
    }

    public static function positions(array $progress): array
    {
        $paths = [];
        foreach ($progress['semifinals'] as $semi) {
            foreach ($semi['entry_ids'] as $entry) {
                $paths[$entry] = [
                    'match_id' => $semi['match_id'], 'source' => $semi['outcome'], 'withdrawal_ids' => $semi['withdrawal_ids'],
                ];
            }
        }

        return array_map(fn (array $position): array => $position + ['semifinal' => $paths[$position['entry_id']]], $progress['positions']);
    }

    public static function assertEqual(array $expected, array $actual, string $field): void
    {
        self::assert(Json::encode($expected) === Json::encode($actual), $field);
    }

    public static function assert(bool $condition, string $field): void
    {
        if (! $condition) {
            throw new OfficialResultSourceIntegrityException('Evidencia oficial de Copa v2 incoherente: '.$field.'.');
        }
    }

    private function assertShape(mixed $value, array|string $shape, string $field): void
    {
        if (is_string($shape)) {
            if ($value === null && str_starts_with($shape, '?')) {
                return;
            }
            self::assert(match (ltrim($shape, '?')) {
                'id' => is_int($value) && $value > 0,
                'n' => is_int($value) && $value >= 0,
                'digest' => is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1,
                's' => is_string($value) && $value !== '',
            }, $field);

            return;
        }

        self::assert(is_array($value), $field);
        if (isset($shape['*'])) {
            self::assert(array_is_list($value), $field);
            foreach ($value as $element) {
                $this->assertShape($element, $shape['*'], $field);
            }

            return;
        }
        self::assert(count($value) === count($shape) && array_diff_key($shape, $value) === [], $field);
        foreach ($shape as $key => $type) {
            $this->assertShape($value[$key], $type, $key);
        }
    }
}
