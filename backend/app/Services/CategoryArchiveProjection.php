<?php

namespace App\Services;

use App\Exceptions\CompetitionScopeIntegrityException;
use Illuminate\Database\Connection;
use Illuminate\Support\Collection;

final class CategoryArchiveProjection
{
    /** Caller holds all Category locks; journal events are immutable. */
    public static function assertCurrent(Connection $connection, Collection $categories): void
    {
        $coordinates = $categories->pluck('id')->all();
        $lastEventIds = $connection->table('category_archive_events')->whereIn('category_id', $coordinates)
            ->selectRaw('MAX(id)')->groupBy('category_id');
        $events = $connection->table('category_archive_events')->whereIn('id', $lastEventIds)
            ->get(['category_id', 'action', 'recorded_at'])->keyBy('category_id');

        foreach ($categories as $category) {
            $last = $events->get($category->id);
            if ($category->archived_at !== ($last?->action === CategoryArchiveService::ARCHIVE ? $last->recorded_at : null)) {
                throw new CompetitionScopeIntegrityException('archive_projection_mismatch');
            }
        }
    }
}
