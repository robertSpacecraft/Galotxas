<?php

namespace App\Services\CupCompetition;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CupAlreadyOfficialException;
use App\Exceptions\CupOfficializationNotReadyException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use App\Services\OfficialResultConflict;
use App\Services\ResultRevisionCanonicalJson as Json;

/**
 * B4.3b writer. The same protected root locks, prepares, verifies, persists,
 * rereads and verifies the whole aggregate before COMMIT. A candidate prepared
 * by an earlier transaction never authorizes an emission.
 */
final class PersistCupOfficialResultV2
{
    public function __construct(
        private readonly LoadCupOfficialSourceV2 $loader,
        private readonly EvaluateCupOfficializationReadinessV2 $readiness,
        private readonly PrepareCupOfficialEvidenceV2 $preparer,
        private readonly VerifyCupOfficialResult $verifier,
    ) {}

    public function persist(int $categoryId, User $actor): CategoryOfficialResult
    {
        try {
            return $this->loader->withLockedSource($categoryId,
                fn (?array $state, array $issues, CompetitionTransactionContext $tx): CategoryOfficialResult => $this->write($categoryId, $state, $issues, $tx, $actor));
        } catch (CompetitionTransactionFailureException $error) {
            if (OfficialResultConflict::recoverable($error)) {
                throw new OfficialResultConcurrencyConflictException($error);
            }

            throw $error;
        }
    }

    private function write(int $categoryId, ?array $state, array $issues, CompetitionTransactionContext $tx, User $actor): CategoryOfficialResult
    {
        $readiness = $this->readiness->evaluateLocked($categoryId, $state, $issues, $tx);
        match ($readiness->status) {
            'ready' => null,
            'archived_category' => throw new CategoryArchivedException,
            'cup_already_official' => throw new CupAlreadyOfficialException,
            'technical_failure' => throw new OfficialResultSourceIntegrityException,
            default => throw new CupOfficializationNotReadyException($readiness),
        };
        $candidate = $this->preparer->prepare($state, $actor, $tx);
        $payload = $candidate['verified']['payload'];
        $bytes = $candidate['bytes'];
        $digest = $candidate['digest'];
        $instant = $candidate['issued_at'];
        $attributes = [
            'category_id' => $categoryId, 'competition_part' => 'cup', 'version' => $readiness->nextVersion, 'status' => 'official',
            'officialized_at' => $instant, 'officialized_by_user_id' => $candidate['actor_id'],
            'officialized_by_name_snapshot' => $candidate['actor_name'], 'source_digest' => $digest,
        ];
        $result = CategoryOfficialResult::query()->create($attributes);
        Source::assert($result->exists && $result->getKey() > 0, 'inserción de raíz');
        $id = (int) $result->getKey();
        $db = $tx->connection;
        $recorded = $instant->clone()->utc()->format('Y-m-d H:i:s.u');
        $coordinates = CupOfficialCoordinatesV1::observe($db, $state, $payload, $digest, $id, $readiness->nextVersion);
        $coordinateBytes = Json::encode($coordinates);
        $db->table('cup_official_sources')->insert([
            'official_result_id' => $id, 'category_id' => $categoryId, 'official_version' => $readiness->nextVersion,
            'cup_draw_source_id' => $payload['draw']['id'], 'source_schema' => Source::SCHEMA, 'canonical_payload' => $bytes,
            'payload_digest' => $digest, 'coordinates_schema' => CupOfficialCoordinatesV1::SCHEMA,
            'coordinates_payload' => $coordinateBytes, 'coordinates_digest' => hash('sha256', $coordinateBytes),
            'actor_user_id' => $candidate['actor_id'], 'actor_name_snapshot' => $candidate['actor_name'], 'recorded_at' => $recorded,
        ]);
        $participants = VerifyCupOfficialResult::participants($candidate['verified']);
        $db->table('cup_official_participants')->insert(array_map(fn (array $row): array => $row + [
            'official_result_id' => $id, 'recorded_at' => $recorded,
        ], $participants));
        $snapshots = VerifyCupOfficialResult::snapshots($candidate['verified']);
        if ($snapshots !== []) {
            $result->matchSnapshots()->createMany($snapshots);
        }
        $tx->assertActive();

        // Reread every persisted component through the historical verifier.
        $stored = $this->verifier->verify($id, $db);
        VerifyCupOfficialResult::equal($payload, $stored['payload'], 'fuente emitida');
        VerifyCupOfficialResult::equal($coordinates, $stored['coordinates'], 'coordenadas emitidas');
        VerifyCupOfficialResult::equal($participants, array_map(fn (array $row): array => array_intersect_key($row,
            array_flip(VerifyCupOfficialResult::PARTICIPANT)), $stored['participants']), 'posiciones emitidas');
        VerifyCupOfficialResult::equal($snapshots, $stored['match_snapshots'], 'snapshots emitidos');
        $attributes['officialized_at'] = $instant->format('Y-m-d H:i:s');
        VerifyCupOfficialResult::equal($attributes, array_intersect_key($stored['root'], $attributes), 'auditoría de emisión');
        Source::assert($stored['root']['current_slot'] === 1, 'slot oficial vigente');
        $tx->assertActive();

        return $result->refresh();
    }
}
