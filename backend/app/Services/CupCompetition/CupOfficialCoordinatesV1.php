<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use App\Services\ResultRevisionCanonicalJson as Json;
use Illuminate\Database\Connection;
use JsonException;

/**
 * B4.3b attestation of the aggregate coordinates observed under the emission locks.
 * It is bound to one official root and to the digest of its cup-source-v2 bytes,
 * so it never reads as metadata independent of that evidence.
 */
final class CupOfficialCoordinatesV1
{
    public const SCHEMA = 'cup-official-coordinates-v1';

    public const STAGES = ['semifinal', 'final', 'third_place'];

    /** Observe live rows already locked by LoadCupOfficialSourceV2 and cross-check them with the verified document. */
    public static function observe(Connection $db, array $state, array $payload, string $digest, int $resultId, int $version): array
    {
        $locked = $state['locked'];
        $category = $locked['category'];
        $championship = $db->table('championships')->where('id', $category->championship_id)->first(['id', 'season_id', 'type']);
        Source::assert($championship !== null, 'campeonato de la categoría');
        $rounds = $locked['structure']['rounds']->keyBy('id');
        $matches = $locked['structure']['matches']->keyBy('id');
        $fixtures = [];
        $roundIds = [];
        foreach ($payload['fixtures'] as $fixture) {
            $match = $matches->get($fixture['state']['game_match_id']);
            Source::assert($match !== null, 'partido observado');
            $fixtures[] = ['id' => (int) $match->id, 'round_id' => (int) $match->round_id, 'stage' => $fixture['stage'],
                'home_entry_id' => (int) $match->home_entry_id, 'away_entry_id' => (int) $match->away_entry_id];
            $roundIds[$fixture['stage']] = (int) $match->round_id;
        }
        $observedRounds = [];
        foreach (self::STAGES as $stage) {
            $round = $rounds->get($roundIds[$stage] ?? 0);
            Source::assert($round !== null, 'ronda observada');
            $observedRounds[] = ['id' => (int) $round->id, 'category_id' => (int) $round->category_id,
                'type' => (string) $round->type, 'phase' => (string) $round->phase, 'stage' => (string) $round->stage];
        }
        $entries = $locked['composition']['entries']->keyBy('id');
        $members = $locked['composition']['team_members']->groupBy('team_id');
        $participants = [];
        $ids = array_keys($state['participants']);
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            $entry = $entries->get($id);
            Source::assert($entry !== null, 'inscripción observada');
            $participants[] = [
                'id' => (int) $entry->id, 'category_id' => (int) $entry->category_id, 'status' => (string) $entry->status,
                'entry_type' => (string) $entry->entry_type, 'player_id' => $entry->player_id === null ? null : (int) $entry->player_id,
                'team_id' => $entry->team_id === null ? null : (int) $entry->team_id,
                'members' => $entry->team_id === null ? [] : $members->get($entry->team_id, collect())->sortBy('player_id')->values()
                    ->map(fn ($member): array => ['player_id' => (int) $member->player_id, 'role' => (string) $member->role_in_team])->all(),
            ];
        }
        $draw = $state['draw'];
        $document = self::decode(Json::encode([
            'schema' => self::SCHEMA,
            'official_result' => ['id' => $resultId, 'category_id' => (int) $category->id, 'competition_part' => 'cup', 'version' => $version],
            'source' => ['schema' => Source::SCHEMA, 'digest' => $digest],
            'category' => ['id' => (int) $category->id, 'championship_id' => (int) $championship->id,
                'season_id' => (int) $championship->season_id, 'modality' => (string) $championship->type],
            'draw' => ['id' => (int) $draw['row']['id'], 'sequence' => (int) $draw['row']['draw_sequence'],
                'digest' => $draw['row']['payload_digest'], 'semifinal_round_id' => (int) $draw['row']['semifinal_round_id']],
            'rounds' => $observedRounds, 'fixtures' => $fixtures, 'participants' => $participants,
        ]));
        self::verify($document, ['id' => $resultId, 'category_id' => (int) $category->id, 'competition_part' => 'cup',
            'version' => $version, 'source_digest' => $digest], $payload, $draw['payload'], $state['participants']);

        return $document;
    }

    /**
     * Pure check of the attestation against the root and the reconstructed evidence.
     * It reads no live sporting rows, so it stays valid for historical versions.
     */
    public static function verify(array $document, array $root, array $payload, array $draw, array $participants): void
    {
        $category = $payload['category'];
        Source::assertEqual(['id' => (int) $root['id'], 'category_id' => (int) $root['category_id'], 'competition_part' => 'cup',
            'version' => (int) $root['version']], $document['official_result'], 'coordenadas de la raíz');
        Source::assertEqual(['schema' => Source::SCHEMA, 'digest' => $root['source_digest']], $document['source'], 'coordenadas de la fuente');
        Source::assertEqual($category, $document['category'], 'coordenadas de la categoría');
        Source::assertEqual(['id' => $payload['draw']['id'], 'sequence' => $payload['draw']['sequence'],
            'digest' => $payload['draw']['digest'], 'semifinal_round_id' => $draw['semifinal']['round_id']], $document['draw'], 'coordenadas del cuadro');

        $byStage = [];
        foreach ($payload['fixtures'] as $fixture) {
            $byStage[$fixture['stage']] = $fixture['state']['round_id'];
        }
        $rounds = array_map(fn (string $stage): array => ['id' => $byStage[$stage], 'category_id' => $category['id'],
            'type' => 'cup', 'phase' => 'cup', 'stage' => $stage], self::STAGES);
        Source::assert($byStage['semifinal'] === $draw['semifinal']['round_id']
            && count(array_unique(array_column($rounds, 'id'))) === 3, 'rondas acreditadas');
        Source::assertEqual($rounds, $document['rounds'], 'coordenadas de las rondas');
        Source::assertEqual(array_map(fn (array $fixture): array => [
            'id' => $fixture['state']['game_match_id'], 'round_id' => $fixture['state']['round_id'], 'stage' => $fixture['stage'],
            'home_entry_id' => $fixture['state']['home_entry_id'], 'away_entry_id' => $fixture['state']['away_entry_id'],
        ], $payload['fixtures']), $document['fixtures'], 'coordenadas de los partidos');

        $expected = [];
        $ids = array_keys($participants);
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) {
            $entry = $participants[$id];
            $expected[] = ['id' => $id, 'category_id' => $category['id'], 'status' => 'approved',
                'entry_type' => $entry['entry_type'], 'player_id' => $entry['player_id'], 'team_id' => $entry['team_id'],
                'members' => $entry['members']];
        }
        Source::assertEqual($expected, $document['participants'], 'pertenencia de los participantes');
    }

    public static function decode(string $bytes): array
    {
        try {
            $document = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new OfficialResultSourceIntegrityException('Coordenadas oficiales de Copa no canónicas.');
        }
        Source::assert(is_array($document) && Json::encode($document) === $bytes && ($document['schema'] ?? null) === self::SCHEMA
            && array_keys($document) === ['category', 'draw', 'fixtures', 'official_result', 'participants', 'rounds', 'schema', 'source']
            && array_is_list($document['rounds']) && array_is_list($document['fixtures']) && array_is_list($document['participants']),
            'coordenadas canónicas');

        return $document;
    }
}
