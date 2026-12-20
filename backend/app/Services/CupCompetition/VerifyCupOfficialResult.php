<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\CategoryOfficialResult;
use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use App\Services\CupOfficialResultAggregateValidator;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\ResultRevisionCanonicalJson as Json;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Historical verifier of a persisted official Cup aggregate. The v2 branch
 * reconstructs from the issued bytes and the immutable B4.1/B4.2, revision and
 * League evidence, then compares the root, its attestation and every projection.
 * It never consults live classification, authorizations or sporting state.
 */
final class VerifyCupOfficialResult
{
    public const PARTICIPANT = ['final_position', 'source_entry_id', 'entry_type', 'source_player_id', 'source_team_id',
        'members_payload', 'seed', 'league_position', 'decisive_match_id', 'position_source', 'identity_projection',
        'display_name_snapshot', 'public_display_name', 'public_anonymized_at'];

    public const SNAPSHOT = ['source_game_match_id', 'source_round_id', 'stage', 'home_entry_id', 'away_entry_id',
        'home_score', 'away_score', 'winner_entry_id'];

    public function __construct(
        private readonly VerifyCupOfficialSourceV2 $source,
        private readonly CupOfficialSchemaResolver $schemas,
        private readonly CupOfficialResultAggregateValidator $legacy,
    ) {}

    /** Dispatch by evidence. v1 keeps its historical aggregate validator and returns null. */
    public function verifyStored(int $id, ?Connection $connection = null): ?array
    {
        if ($this->schemas->resolve($id, $connection) === CupOfficialSchemaResolver::V2) {
            return $this->verify($id, $connection);
        }
        $this->legacy->validate(CategoryOfficialResult::query()->findOrFail($id));

        return null;
    }

    public function verify(int $id, ?Connection $connection = null): array
    {
        $db = $connection ?? DB::connection();
        $root = (array) $db->table('category_official_results')->where('id', $id)->first();
        self::assertRoot($root);
        $record = (array) $db->table('cup_official_sources')->where('official_result_id', $id)->first();
        Source::assert($record !== [] && $record['source_schema'] === Source::SCHEMA
            && $record['coordinates_schema'] === CupOfficialCoordinatesV1::SCHEMA
            && $record['category_id'] === $root['category_id'] && $record['official_version'] === $root['version']
            && hash_equals($root['source_digest'], $record['payload_digest'])
            && hash_equals($record['payload_digest'], hash('sha256', $record['canonical_payload']))
            && hash_equals($record['coordinates_digest'], hash('sha256', $record['coordinates_payload'])), 'raíz, ordinal y digest');
        Source::assert(! $db->table('category_official_cup_winners')->where('official_result_id', $id)->exists()
            && ! $db->table('category_official_league_rows')->where('official_result_id', $id)->exists(), 'proyecciones ajenas a Copa v2');
        Source::assert(substr($record['recorded_at'], 0, 19) === $root['officialized_at']
            && $record['actor_name_snapshot'] === $root['officialized_by_name_snapshot']
            // The root's actor key is SET NULL on user deletion; the immutable copy keeps the issuer.
            && ($root['officialized_by_user_id'] === null || $root['officialized_by_user_id'] === $record['actor_user_id']),
            'auditoría de emisión');

        $verified = $this->source->verify($record['canonical_payload'], $record['payload_digest']);
        $payload = $verified['payload'];
        Source::assert($payload['category']['id'] === $root['category_id'] && $payload['draw']['id'] === $record['cup_draw_source_id'],
            'categoría y cuadro de la raíz');
        $coordinates = CupOfficialCoordinatesV1::decode($record['coordinates_payload']);
        CupOfficialCoordinatesV1::verify($coordinates, $root, $payload, $verified['draw'], $verified['participants']);

        $participants = self::participants($verified);
        $actual = $db->table('cup_official_participants')->where('official_result_id', $id)->orderBy('final_position')
            ->get()->map(fn ($row): array => (array) $row)->all();
        Source::assert(count($actual) === 4, 'participantes oficiales completos');
        foreach ($actual as $row) {
            Source::assert($row['recorded_at'] === $record['recorded_at'], 'instante de participante');
        }
        self::equal($participants, array_map(fn (array $row): array => array_intersect_key($row, array_flip(self::PARTICIPANT)), $actual),
            'posiciones e identidades persistidas');
        $snapshots = self::snapshots($verified);
        $stored = $db->table('category_official_result_match_snapshots')->where('official_result_id', $id)
            ->orderBy('source_game_match_id')->get(self::SNAPSHOT)->map(fn ($row): array => (array) $row)->all();
        self::equal($snapshots, $stored, 'snapshots de resultados genuinos');

        return ['root' => $root, 'source' => $record, 'payload' => $payload, 'coordinates' => $coordinates,
            'participants' => $actual, 'match_snapshots' => $stored, 'verified' => $verified];
    }

    /** Ordered by final position. Identity columns come from the digested document. */
    public static function participants(array $verified): array
    {
        $payload = $verified['payload'];
        $selection = array_column($payload['selection'], null, 'entry_id');
        $identities = array_column($payload['identities'], null, 'entry_id');
        $rows = [];
        foreach ($payload['positions'] as $position) {
            $id = $position['entry_id'];
            $entry = $verified['participants'][$id];
            $identity = $identities[$id];
            $rows[] = [
                'final_position' => $position['position'], 'source_entry_id' => $id, 'entry_type' => $entry['entry_type'],
                'source_player_id' => $entry['player_id'], 'source_team_id' => $entry['team_id'],
                'members_payload' => Json::encode($entry['members']), 'seed' => $selection[$id]['seed'],
                'league_position' => $selection[$id]['league_position'], 'decisive_match_id' => $position['match_id'],
                'position_source' => $position['source'], 'identity_projection' => $identity['identity_projection'],
                'display_name_snapshot' => $identity['display_name_snapshot'],
                'public_display_name' => $identity['public_display_name'], 'public_anonymized_at' => null,
            ];
        }

        return $rows;
    }

    /** Only genuinely validated matches have a result snapshot; resolutions never become scores. */
    public static function snapshots(array $verified): array
    {
        $rows = array_map(fn (array $row): array => array_intersect_key($row, array_flip(self::SNAPSHOT)), $verified['match_snapshots']);
        usort($rows, fn (array $a, array $b): int => $a['source_game_match_id'] <=> $b['source_game_match_id']);

        return array_map(fn (array $row): array => array_merge(array_flip(self::SNAPSHOT), $row), $rows);
    }

    public static function assertRoot(array $root): void
    {
        try {
            VerifyLeagueOfficialResult::assertRoot($root, 'cup');
        } catch (OfficialResultSourceIntegrityException) {
            Source::assert(false, 'raíz oficial y lifecycle');
        }
    }

    public static function equal(array $expected, array $actual, string $field): void
    {
        Source::assert(Json::encode($expected) === Json::encode($actual), $field);
    }
}
