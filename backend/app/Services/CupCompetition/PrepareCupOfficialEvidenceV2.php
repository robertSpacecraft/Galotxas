<?php

namespace App\Services\CupCompetition;

use App\Models\CategoryEntry;
use App\Models\Team;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\OfficialResultIdentitySnapshotService;
use App\Services\OfficialResultLockService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;

/** Resolves the historical identities and prepares verified bytes while the source locks are held. */
final class PrepareCupOfficialEvidenceV2
{
    public function __construct(
        private readonly OfficialResultLockService $locks,
        private readonly OfficialResultActorSnapshotService $actors,
        private readonly OfficialResultIdentitySnapshotService $identities,
        private readonly CupOfficialSourceV2 $source,
        private readonly VerifyCupOfficialSourceV2 $verifier,
    ) {}

    /** Caller consumes the result within the same root supplied by LoadCupOfficialSourceV2. */
    public function prepare(array $state, User $actor, CompetitionTransactionContext $tx): array
    {
        $tx->assertActive();
        CupOfficialSourceV2::assert($state['progress']['classification_complete'], 'cuatro posiciones');
        $entries = $state['participants'];
        $players = array_merge(...array_map(CupSportingProgress::players(...), array_values($entries)));
        $identity = $this->locks->lockIdentitySources($players, $actor, $tx);
        $byPlayer = $identity->players->keyBy('id');
        CupOfficialSourceV2::assert($byPlayer->count() === count(array_unique($players)), 'jugadores de identidad bloqueados');
        $actorName = $this->actors->snapshot($identity->actor);
        $instant = CarbonImmutable::now('UTC');
        $teamIds = array_values(array_filter(array_column($entries, 'team_id')));
        // Team rows already belong to the locked composition.
        $teams = Team::query()->whereKey($teamIds)->get()->keyBy('id');
        CupOfficialSourceV2::assert($teams->count() === count($teamIds), 'equipos bloqueados');

        $snapshots = [];
        foreach ($entries as $entry) {
            $model = new CategoryEntry;
            $model->setRawAttributes(['id' => $entry['id'], 'entry_type' => $entry['entry_type']]);
            if ($entry['entry_type'] === 'player') {
                $model->setRelation('player', $byPlayer->get($entry['player_id']));
            } else {
                $model->setRelation('team', $teams->get($entry['team_id']));
            }
            $snapshot = $this->identities->snapshot($model, $instant);
            $snapshots[] = ['entry_id' => $entry['id'], 'identity_projection' => $snapshot->projection->value,
                'display_name_snapshot' => $snapshot->displayName, 'public_display_name' => $snapshot->publicDisplayName];
        }

        $renunciations = $this->verifier->renunciationsForDraw($state['draw']['payload']);
        $bytes = Json::encode($this->source->project($state, $renunciations, $snapshots));
        $digest = hash('sha256', $bytes);
        $verified = $this->verifier->verify($bytes, $digest);
        $tx->assertActive();

        return ['bytes' => $bytes, 'digest' => $digest, 'verified' => $verified, 'issued_at' => $instant,
            'actor_id' => (int) $identity->actor->id, 'actor_name' => $actorName];
    }
}
