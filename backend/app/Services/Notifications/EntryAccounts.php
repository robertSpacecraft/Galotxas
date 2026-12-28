<?php

namespace App\Services\Notifications;

use App\Models\CategoryEntry;
use Illuminate\Support\Collection;

/** Accounts behind competition entries: the player, or every member of the team. */
final class EntryAccounts
{
    public const RELATIONS = ['player', 'team.players'];

    /**
     * @param  iterable<CategoryEntry|null>  $entries  with RELATIONS loaded
     * @return Collection<int, int>
     */
    public static function userIds(iterable $entries): Collection
    {
        return collect($entries)->filter()
            ->flatMap(fn (CategoryEntry $entry): Collection => $entry->entry_type === 'team'
                ? collect($entry->team?->players)
                : collect([$entry->player])->filter())
            ->pluck('user_id');
    }
}
