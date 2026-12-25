<?php

namespace App\Services\LeagueCompetition;

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\LeagueAlreadyOfficialException;
use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialResult;
use App\Models\Team;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\LeagueCompetition\LeagueOfficialProjectionsV2 as Projections;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2 as Source;
use App\Services\EvaluateLeagueOfficializationReadinessService;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\OfficialResultIdentitySnapshotService;
use App\Services\OfficialResultLockService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;

/** The writer obtains and consumes a fresh source in the same protected root. */
final class PersistLeagueOfficialResultV2
{
    public function __construct(
        private readonly LoadLeagueCompetitionSource $loader,
        private readonly EvaluateLeagueOfficializationReadinessService $readiness,
        private readonly OfficialResultLockService $locks,
        private readonly OfficialResultIdentitySnapshotService $identities,
        private readonly OfficialResultActorSnapshotService $actors,
        private readonly VerifyLeagueOfficialResult $verifier,
    ) {}

    public function persist(int $category, User $actor): CategoryOfficialResult
    {
        return $this->loader->withLockedSource($category, fn (LeagueCompetitionSource $loaded, CompetitionTransactionContext $tx) => $this->write($category, $loaded, $tx, $actor));
    }

    private function write(int $category, LeagueCompetitionSource $loaded, CompetitionTransactionContext $tx, User $actor): CategoryOfficialResult
    {
        $tx->assertActive();
        $readiness = $this->readiness->evaluateSource($category, $loaded, $tx);
        $payload = match ($readiness->status) {
            'ready' => $readiness->payload,
            'archived_category' => throw new CategoryArchivedException,
            'league_already_official' => throw new LeagueAlreadyOfficialException,
            'technical_failure' => throw new OfficialResultSourceIntegrityException,
            default => throw new LeagueOfficializationNotReadyException($readiness),
        };
        $bytes = Json::encode($payload);
        $digest = hash('sha256', $bytes);
        $players = [];
        $teams = [];
        foreach ($payload['participants'] as $entry) {
            if ($entry['player_id'] !== null) {
                $players[] = $entry['player_id'];
            } else {
                $teams[] = $entry['team_id'];
                array_push($players, ...array_column($entry['members'], 'player_id'));
            }
        }
        $identity = $this->locks->lockIdentitySources($players, $actor, $tx);
        $byPlayer = $identity->players->keyBy('id');
        Source::assert($byPlayer->count() === count(array_unique($players)), 'jugadores de identidad bloqueados');
        // E6 already owns these entries and teams. Read only missing presentation columns.
        $models = Team::query()->whereKey($teams)->get()->keyBy('id');
        Source::assert($models->count() === count($teams), 'equipos bloqueados');
        $actorName = $this->actors->snapshot($identity->actor);
        $instant = CarbonImmutable::now('UTC');
        $rows = [];
        $snapshots = [];
        foreach ($payload['participants'] as $entry) {
            $model = new CategoryEntry;
            $model->setRawAttributes(['id' => $entry['id'], 'entry_type' => $entry['entry_type']]);
            if ($entry['entry_type'] === 'player') {
                $model->setRelation('player', $byPlayer->get($entry['player_id']));
            } else {
                $model->setRelation('team', $models->get($entry['team_id']));
            }
            $resolved = $this->identities->snapshot($model, $instant);
            $snapshots[$entry['id']] = ['identity_projection' => $resolved->projection->value, 'display_name_snapshot' => $resolved->displayName,
                'public_display_name' => $resolved->publicDisplayName, 'public_anonymized_at' => null];
            $rows[] = Projections::participant($entry) + $snapshots[$entry['id']];
        }
        $db = $tx->connection;
        $attributes = [
            'category_id' => $category, 'competition_part' => 'league', 'version' => $readiness->nextVersion, 'status' => 'official',
            'officialized_at' => $instant, 'officialized_by_user_id' => $identity->actor->id, 'officialized_by_name_snapshot' => $actorName,
            'source_digest' => $digest,
        ];
        $result = CategoryOfficialResult::query()->create($attributes);
        Source::assert($result->exists && $result->getKey() > 0, 'inserción de raíz');
        $id = $result->getKey();
        $recorded = $instant->clone()->utc()->format('Y-m-d H:i:s.u');
        $db->table('category_official_result_sources')->insert([
            'official_result_id' => $id, 'source_schema' => Source::SCHEMA, 'canonical_payload' => $bytes,
            'payload_digest' => $digest, 'recorded_at' => $recorded,
        ]);
        $db->table('category_official_result_participants')->insert(array_map(fn ($row) => $row + [
            'official_result_id' => $id, 'recorded_at' => $recorded,
        ], $rows));
        $byEntry = array_column($payload['participants'], null, 'id');
        $result->leagueRows()->createMany(array_map(fn ($row) => Projections::ranking($row, $byEntry[$row['entry_id']])
            + $snapshots[$row['entry_id']], $payload['classification']));
        $result->matchSnapshots()->createMany(Projections::matches($payload));
        $tx->assertActive();
        $verified = $this->verifier->verify($id, Source::SCHEMA, connection: $db);
        VerifyLeagueOfficialResult::equal($payload, $verified['payload'], 'fuente emitida');
        // IDs form a map here. Their integer keys cannot be sorted as JSON object keys.
        VerifyLeagueOfficialResult::equal(array_values($snapshots), array_values($verified['identity']), 'resolución de identidad emitida');
        $attributes['officialized_at'] = $instant->format('Y-m-d H:i:s');
        VerifyLeagueOfficialResult::equal($attributes, array_intersect_key($verified['root'], $attributes), 'auditoría de emisión');
        $tx->assertActive();

        return $result->refresh();
    }
}
