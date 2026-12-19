<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\ResultRevisionCanonicalJson as Json;
use JsonException;

/**
 * B4.1 canonical draw document. It binds a Cup bracket to one official League
 * v2 version by value, so the draw can be verified without live sporting data.
 * Scheduling, names, actor and timestamps are excluded from the digest.
 */
final class CupDrawSourceV1
{
    public const SCHEMA = 'cup-draw-v1';

    public const MINIMUM = 4;

    /** Seed pairs per semifinal, in fixture order: 1.º–4.º, then 2.º–3.º. */
    public const PAIRINGS = [[1, 4], [2, 3]];

    private const ROOT = ['schema', 'competition_part', 'category', 'league', 'classification', 'participants',
        'renunciations', 'selection', 'pairings', 'draw_sequence', 'semifinal'];

    /**
     * Ordered selection: the first four available rows of the official League
     * classification. Renounced entries are skipped; positions never change.
     *
     * @param  list<array{position: int, entry_id: int}>  $classification
     * @param  list<int>  $renouncedEntryIds
     * @return list<array{seed: int, entry_id: int, league_position: int}>|null
     */
    public static function select(array $classification, array $renouncedEntryIds): ?array
    {
        $renounced = array_fill_keys($renouncedEntryIds, true);
        $selection = [];
        foreach ($classification as $row) {
            if (isset($renounced[$row['entry_id']])) {
                continue;
            }
            $selection[] = ['seed' => count($selection) + 1, 'entry_id' => $row['entry_id'], 'league_position' => $row['position']];
            if (count($selection) === self::MINIMUM) {
                return $selection;
            }
        }

        return null;
    }

    /** @param list<array{position: int, entry_id: int}> $classification */
    public static function available(array $classification, array $renouncedEntryIds): int
    {
        $renounced = array_fill_keys($renouncedEntryIds, true);

        return count(array_filter($classification, fn (array $row): bool => ! isset($renounced[$row['entry_id']])));
    }

    /**
     * @param  array{id: int, championship_id: int, season_id: int, modality: string}  $category
     * @param  array{official_result_id: int, version: int, source_schema: string, source_digest: string}  $league
     * @param  list<array{position: int, entry_id: int}>  $classification
     * @param  list<array{id: int, entry_type: string, player_id: ?int, team_id: ?int, members: list<array{player_id: int, role: string}>}>  $participants
     * @param  list<array{id: int, entry_id: int, affected_player_id: ?int, league_official_result_id: int, league_position: int}>  $renunciations
     * @param  list<array{id: int, order: int, home_entry_id: int, away_entry_id: int}>  $fixtures
     */
    public static function payload(array $category, array $league, array $classification, array $participants,
        array $renunciations, int $sequence, int $semifinalRoundId, array $fixtures): array
    {
        $renounced = array_column($renunciations, 'entry_id');
        $payload = [
            'schema' => self::SCHEMA,
            'competition_part' => 'cup',
            'category' => $category,
            'league' => $league,
            'classification' => array_values($classification),
            'participants' => array_values($participants),
            'renunciations' => array_values($renunciations),
            'selection' => self::select($classification, $renounced),
            'pairings' => array_map(fn (array $pair, int $index): array => ['order' => $index + 1, 'home_seed' => $pair[0], 'away_seed' => $pair[1]],
                self::PAIRINGS, array_keys(self::PAIRINGS)),
            'draw_sequence' => $sequence,
            'semifinal' => ['round_id' => $semifinalRoundId, 'fixtures' => array_values($fixtures)],
        ];
        self::verify($payload);

        return $payload;
    }

    public static function encode(array $payload): string
    {
        return Json::encode($payload);
    }

    public static function decode(string $bytes): array
    {
        try {
            $payload = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            self::fail('JSON');
        }
        self::assert(is_array($payload) && ! array_is_list($payload), 'objeto raíz');
        self::assert(Json::encode($payload) === $bytes, 'bytes canónicos');
        self::verify($payload);

        return $payload;
    }

    /** Independent, live-data-free verification of a draw document. */
    public static function verify(array $payload): void
    {
        self::keys($payload, self::ROOT, 'raíz');
        self::assert($payload['schema'] === self::SCHEMA && $payload['competition_part'] === 'cup', 'esquema');
        self::keys($payload['category'], ['id', 'championship_id', 'season_id', 'modality'], 'categoría');
        foreach (['id', 'championship_id', 'season_id'] as $key) {
            self::id($payload['category'][$key], 'categoría');
        }
        $modality = $payload['category']['modality'];
        self::assert(in_array($modality, ['singles', 'doubles'], true), 'modalidad');
        self::keys($payload['league'], ['official_result_id', 'version', 'source_schema', 'source_digest'], 'Liga');
        self::id($payload['league']['official_result_id'], 'Liga');
        self::id($payload['league']['version'], 'versión de Liga');
        self::assert($payload['league']['source_schema'] === 'league-source-v2', 'esquema de Liga');
        self::digest($payload['league']['source_digest'], 'digest de Liga');

        $classification = $payload['classification'];
        self::assert(is_array($classification) && array_is_list($classification), 'clasificación');
        $entryIds = [];
        foreach ($classification as $index => $row) {
            self::keys($row, ['position', 'entry_id'], 'fila de clasificación');
            self::assert($row['position'] === $index + 1, 'posiciones contiguas');
            self::id($row['entry_id'], 'entrada clasificada');
            $entryIds[] = $row['entry_id'];
        }
        self::assert(count(array_unique($entryIds)) === count($entryIds), 'entradas clasificadas únicas');

        $participants = $payload['participants'];
        self::assert(is_array($participants) && array_is_list($participants), 'participantes');
        $sorted = $entryIds;
        sort($sorted, SORT_NUMERIC);
        self::assert(array_column($participants, 'id') === $sorted, 'participantes de la clasificación');
        foreach ($participants as $participant) {
            self::participant($participant, $modality);
        }

        $renunciations = $payload['renunciations'];
        self::assert(is_array($renunciations) && array_is_list($renunciations), 'renuncias');
        $previous = 0;
        foreach ($renunciations as $renunciation) {
            self::keys($renunciation, ['id', 'entry_id', 'affected_player_id', 'league_official_result_id', 'league_position'], 'renuncia');
            foreach (['id', 'entry_id', 'league_official_result_id', 'league_position'] as $key) {
                self::id($renunciation[$key], 'renuncia');
            }
            self::assert($renunciation['affected_player_id'] === null || (is_int($renunciation['affected_player_id']) && $renunciation['affected_player_id'] > 0), 'jugador afectado');
            self::assert($renunciation['id'] > $previous, 'orden de renuncias');
            $previous = $renunciation['id'];
        }
        $renounced = array_column($renunciations, 'entry_id');
        self::assert(count(array_unique($renounced)) === count($renounced), 'renuncias únicas por entrada');

        $selection = self::select($classification, $renounced);
        self::assert($selection !== null, 'mínimo de cuatro disponibles');
        self::assert(Json::encode($payload['selection']) === Json::encode($selection), 'selección ordenada');
        $expectedPairings = array_map(fn (array $pair, int $index): array => ['order' => $index + 1, 'home_seed' => $pair[0], 'away_seed' => $pair[1]],
            self::PAIRINGS, array_keys(self::PAIRINGS));
        self::assert(Json::encode($payload['pairings']) === Json::encode($expectedPairings), 'emparejamientos');
        self::id($payload['draw_sequence'], 'secuencia del cuadro');

        self::keys($payload['semifinal'], ['round_id', 'fixtures'], 'semifinal');
        self::id($payload['semifinal']['round_id'], 'ronda semifinal');
        $fixtures = $payload['semifinal']['fixtures'];
        self::assert(is_array($fixtures) && array_is_list($fixtures) && count($fixtures) === 2, 'dos semifinales');
        $seeds = array_column($selection, 'entry_id', 'seed');
        $previous = 0;
        foreach ($fixtures as $index => $fixture) {
            self::keys($fixture, ['id', 'order', 'home_entry_id', 'away_entry_id'], 'semifinal');
            self::id($fixture['id'], 'partido semifinal');
            self::assert($fixture['id'] > $previous && $fixture['order'] === $index + 1, 'orden de semifinales');
            $previous = $fixture['id'];
            [$home, $away] = self::PAIRINGS[$index];
            self::assert($fixture['home_entry_id'] === $seeds[$home] && $fixture['away_entry_id'] === $seeds[$away], 'cruce de semifinal');
        }
    }

    public static function participant(array $participant, string $modality): void
    {
        self::keys($participant, ['id', 'entry_type', 'player_id', 'team_id', 'members'], 'participante');
        self::id($participant['id'], 'participante');
        self::assert(is_array($participant['members']) && array_is_list($participant['members']), 'miembros');
        if ($modality === 'singles') {
            self::assert($participant['entry_type'] === 'player' && is_int($participant['player_id']) && $participant['player_id'] > 0
                && $participant['team_id'] === null && $participant['members'] === [], 'participante individual');

            return;
        }
        self::assert($participant['entry_type'] === 'team' && $participant['player_id'] === null
            && is_int($participant['team_id']) && $participant['team_id'] > 0 && count($participant['members']) === 2, 'pareja');
        $roles = [];
        $previous = 0;
        foreach ($participant['members'] as $member) {
            self::keys($member, ['player_id', 'role'], 'miembro');
            self::id($member['player_id'], 'miembro');
            self::assert($member['player_id'] > $previous, 'orden de miembros');
            $previous = $member['player_id'];
            $roles[] = $member['role'];
        }
        sort($roles);
        self::assert($roles === ['back', 'front'], 'roles de la pareja');
    }

    private static function keys(mixed $value, array $keys, string $field): void
    {
        self::assert(is_array($value) && ($value === [] ? $keys === [] : ! array_is_list($value)), $field);
        $actual = array_keys($value);
        $expected = $keys;
        sort($actual);
        sort($expected);
        self::assert($actual === $expected, $field);
    }

    private static function id(mixed $value, string $field): void
    {
        self::assert(is_int($value) && $value > 0, $field);
    }

    private static function digest(mixed $value, string $field): void
    {
        self::assert(is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1, $field);
    }

    public static function assert(bool $condition, string $field): void
    {
        if (! $condition) {
            self::fail($field);
        }
    }

    private static function fail(string $field): never
    {
        throw new OfficialResultSourceIntegrityException('Evidencia del cuadro de Copa incoherente: '.$field.'.');
    }
}
