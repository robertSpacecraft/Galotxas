<?php

namespace App\Services;

use App\Models\Player;
use Illuminate\Support\Collection;

/**
 * G0.5b-FIX H01: publication gate for identities frozen in an official result.
 *
 * The frozen snapshot stays intact as historical evidence. It is published
 * only while the current public identity rules still allow that exact
 * identity: a minor needs an effective authorization whose projection is the
 * frozen name, and an unknown age or a missing player is never published.
 * Otherwise the neutral label is returned; a newer identity is never
 * substituted for the historical one.
 */
class OfficialResultPublicIdentityPolicy
{
    public function __construct(
        private readonly PublicPlayerIdentityService $identities,
        private readonly PublicIdentityAuthorizationService $authorizations,
    ) {}

    /**
     * @param  iterable<int|null>  $playerIds
     * @return Collection<int, Player>
     */
    public function players(iterable $playerIds): Collection
    {
        $ids = collect($playerIds)->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all();

        return $ids === [] ? collect() : Player::query()->whereKey($ids)
            ->with(['user', 'publicIdentityAuthorizations'])->get()->keyBy('id');
    }

    /** @param  Collection<int, Player>  $players  loaded by players() */
    public function publicName(
        string $entryType,
        ?int $sourcePlayerId,
        ?string $frozenName,
        mixed $anonymizedAt,
        Collection $players,
    ): string {
        $name = (string) $frozenName;
        if ($anonymizedAt !== null || trim($name) === '') {
            return PublicPlayerIdentityService::NEUTRAL_LABEL;
        }
        if ($entryType !== 'player') {
            return $name;
        }
        $player = $sourcePlayerId === null ? null : $players->get($sourcePlayerId);
        if ($player === null || $player->birth_date === null) {
            return PublicPlayerIdentityService::NEUTRAL_LABEL;
        }
        if ($this->authorizations->isMinor($player)
            && $this->identities->resolve($player)->displayName !== $name) {
            return PublicPlayerIdentityService::NEUTRAL_LABEL;
        }

        return $name;
    }
}
