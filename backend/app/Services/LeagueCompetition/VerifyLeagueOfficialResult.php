<?php

namespace App\Services\LeagueCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Services\LeagueCompetition\LeagueOfficialProjectionsV2 as Projections;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2 as Source;
use App\Services\LeagueOfficializationSource;
use App\Services\OfficialResultSourceDigestService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

final class VerifyLeagueOfficialResult
{
    public function __construct(private readonly Source $source, private readonly OfficialResultSourceDigestService $v1) {}

    /**
     * Dispatch persisted evidence after the caller has acquired the category mutex.
     * A legacy root has no recorded source from which to reproduce its digest.
     */
    public function verifyStored(int $id, ?Connection $connection = null): ?array
    {
        $db = $connection ?? DB::connection();
        $source = (array) $db->table('category_official_result_sources')->where('official_result_id', $id)->first();
        if ($source !== []) {
            $root = (array) $db->table('category_official_results')->where('id', $id)->first();
            self::assertRoot($root);
            $this->assertNoCupWinner($db, $id);

            return $this->verifyV2($db, $root, $source);
        }

        Source::assert(! $db->table('category_official_result_participants')->where('official_result_id', $id)->exists(),
            'participantes sin fuente de Liga');

        return null;
    }

    /** v1 verification needs the original v1 source supplied by its caller. */
    public function verify(int $id, string $expectedSchema, ?LeagueOfficializationSource $legacy = null, ?Connection $connection = null): array
    {
        $db = $connection ?? DB::connection();
        $root = (array) $db->table('category_official_results')->where('id', $id)->first();
        self::assertRoot($root);
        $source = (array) $db->table('category_official_result_sources')->where('official_result_id', $id)->first();
        $this->assertNoCupWinner($db, $id);

        return match ($expectedSchema) {
            Source::SCHEMA => $this->verifyV2($db, $root, $source),
            'league-source-v1' => $this->verifyV1($db, $root, $source, $legacy),
            default => throw new OfficialResultSourceIntegrityException('Esquema esperado de Liga desconocido.'),
        };
    }

    private function assertNoCupWinner(Connection $db, int $id): void
    {
        Source::assert(! $db->table('category_official_cup_winners')->where('official_result_id', $id)->exists(),
            'proyección de Copa inesperada');
    }

    private function verifyV2(Connection $db, array $root, array $record): array
    {
        $id = $root['id'];
        Source::assert(($record['source_schema'] ?? null) === Source::SCHEMA
            && $record['payload_digest'] === $root['source_digest']
            && hash_equals($record['payload_digest'], hash('sha256', $record['canonical_payload'])), 'digest de raíz y fuente');
        $payload = $this->source->decode($record['canonical_payload']);
        Source::assert($payload['category']['id'] === $root['category_id'], 'categoría de la raíz');
        Source::assert(substr($record['recorded_at'], 0, 19) === $root['officialized_at'], 'instante de la fuente');

        $historical = [];
        $entries = array_column($payload['participants'], null, 'id');
        $expectedParticipants = array_map(Projections::participant(...), $payload['participants']);
        $actualParticipants = $db->table('category_official_result_participants')->where('official_result_id', $id)
            ->orderBy('source_entry_id')->get()->map(fn ($row) => (array) $row)->all();
        Source::assert(count($expectedParticipants) === count($actualParticipants), 'participantes completos');
        foreach ($actualParticipants as $position => $participant) {
            $expected = $expectedParticipants[$position];
            self::equal($expected, array_intersect_key($participant, $expected), 'participante');
            Source::assert($participant['recorded_at'] === $record['recorded_at'], 'instante de participante');
            $historical[$participant['source_entry_id']] = Projections::identity($participant);
        }
        $expectedRanking = array_map(fn ($row) => Projections::ranking($row, $entries[$row['entry_id']]) + $historical[$row['entry_id']],
            $payload['classification']);
        self::assertProjection($db, 'category_official_league_rows', $id, 'position', $expectedRanking);
        self::assertProjection($db, 'category_official_result_match_snapshots', $id, 'source_game_match_id', Projections::matches($payload));

        return ['root' => $root, 'payload' => $payload, 'identity' => $historical, 'source' => $record, 'participants' => $actualParticipants];
    }

    private function verifyV1(Connection $db, array $root, array $record, ?LeagueOfficializationSource $legacy): array
    {
        Source::assert($legacy !== null && $record === [] && $legacy->category->id === $root['category_id']
            && ! $db->table('category_official_result_participants')->where('official_result_id', $root['id'])->exists()
            && hash_equals($root['source_digest'], $this->v1->leagueDigest($legacy)), 'fuente histórica v1');
        $entries = array_column($legacy->entries, null, 'source_entry_id');
        $ranking = array_map(fn (array $row) => $row + array_intersect_key($entries[$row['source_entry_id']], array_flip([
            'entry_type', 'source_player_id', 'source_team_id',
        ])), $legacy->ranking);
        self::assertProjection($db, 'category_official_league_rows', $root['id'], 'position', $ranking);
        $matches = collect($legacy->matches)->sortBy('source_game_match_id')->values()->all();
        self::assertProjection($db, 'category_official_result_match_snapshots', $root['id'], 'source_game_match_id', $matches);

        return ['root' => $root, 'payload' => $this->v1->leaguePayload($legacy)];
    }

    /** Cup v2 shares the lifecycle invariants of the official root. */
    public static function assertRoot(array $root, string $part = 'league'): void
    {
        Source::assert(($root['competition_part'] ?? null) === $part && $root['version'] > 0
            && $root['officialized_at'] !== null && trim($root['officialized_by_name_snapshot']) !== ''
            && preg_match('/^[0-9a-f]{64}$/D', $root['source_digest']) === 1, 'raíz oficial de Liga');
        Source::assert(match ($root['status']) {
            'official' => $root['current_slot'] === 1 && $root['reopened_at'] === null && $root['reopened_by_user_id'] === null
                && $root['reopened_by_name_snapshot'] === null && $root['reopen_reason'] === null,
            // G0.5b-CLOCK: only the reopen writer moves an official root to
            // reopened, under lock. That transition proves the order; comparing
            // reopened_at with officialized_at is only a diagnostic.
            'reopened' => $root['current_slot'] === null && $root['reopened_at'] !== null
                && trim((string) $root['reopened_by_name_snapshot']) !== ''
                && trim((string) $root['reopen_reason']) !== '',
            default => false,
        }, 'lifecycle de la raíz');
    }

    /**
     * G0.5b-CLOCK: clock discrepancies of a root lifecycle. Never a blocker.
     *
     * @return list<string>
     */
    public static function lifecycleDiagnostics(array $root): array
    {
        if (($root['status'] ?? null) !== 'reopened' || ($root['reopened_at'] ?? null) === null) {
            return [];
        }
        try {
            $officialized = CarbonImmutable::parse($root['officialized_at'], config('app.timezone'));
            $reopened = CarbonImmutable::parse($root['reopened_at'], config('app.timezone'));
        } catch (\Throwable) {
            return ['unreadable_timestamps'];
        }

        return $reopened->lessThan($officialized) ? ['reopened_before_officialized'] : [];
    }

    private static function assertProjection(Connection $db, string $table, int $id, string $order, array $expected): void
    {
        $query = $db->table($table)->where('official_result_id', $id)->orderBy($order);
        $actual = $expected === [] ? $query->get(['id'])->all()
            : $query->get(array_keys($expected[0]))->map(fn ($row) => (array) $row)->all();
        self::equal($expected, $actual, $table);
    }

    public static function equal(array $expected, array $actual, string $description): void
    {
        Source::assert(Json::encode($expected) === Json::encode($actual), $description);
    }
}
