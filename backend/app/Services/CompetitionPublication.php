<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use Illuminate\Validation\ValidationException;

/**
 * Declared visibility and first publication (ADR-066). A child is only declared
 * public under a public branch, so this transition is also the first effective
 * publication. The branch is checked again under lock, because it may have been
 * hidden after the request was validated.
 *
 * Lock order: Season, Championship, Category. The caller locks its own row last.
 */
final class CompetitionPublication
{
    public const PRIVATE_SEASON = 'No puedes hacer público el campeonato mientras su temporada sea privada.';

    public const PRIVATE_BRANCH = 'No puedes hacer pública la categoría mientras su campeonato o temporada sean privados.';

    /** Shared: it waits for whoever is hiding the season, not for other publications. */
    public static function lockPublicSeason(int $seasonId): bool
    {
        return (bool) Season::query()->sharedLock()->find($seasonId, ['id', 'is_public'])?->is_public;
    }

    /** @param  int|null  $seasonId  read before the transaction, to lock the season first */
    public static function lockPublicBranch(int $championshipId, ?int $seasonId): bool
    {
        $publicSeason = $seasonId !== null && self::lockPublicSeason($seasonId);
        $championship = Championship::query()->lockForUpdate()->find($championshipId, ['id', 'season_id', 'is_public']);

        return $publicSeason && $championship !== null && $championship->is_public && (int) $championship->season_id === $seasonId;
    }

    /**
     * Hiding and republishing keep the first date, as news articles do.
     *
     * @param  bool  $publicBranch  result of the locks above; only decides a transition to public
     */
    public static function declare(Championship|Category $entity, bool $isPublic, bool $publicBranch): void
    {
        if ($isPublic && ! $entity->is_public) {
            if (! $publicBranch) {
                throw ValidationException::withMessages(['is_public' => $entity instanceof Championship ? self::PRIVATE_SEASON : self::PRIVATE_BRANCH]);
            }
            $entity->published_at ??= now()->toDateTimeString();
        }
        $entity->is_public = $isPublic;
    }
}
