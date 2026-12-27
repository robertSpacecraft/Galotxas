<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Championship;

/**
 * Declared visibility and first publication (ADR-066). The caller has locked the
 * row and validated its parents: a child is only declared public under a public
 * branch, so this transition is also the first effective publication.
 */
final class CompetitionPublication
{
    /** Hiding and republishing keep the first date, as news articles do. */
    public static function declare(Championship|Category $entity, bool $isPublic): void
    {
        if ($isPublic && ! $entity->is_public && $entity->published_at === null) {
            $entity->published_at = now()->toDateTimeString();
        }
        $entity->is_public = $isPublic;
    }
}
