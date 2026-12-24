<?php

namespace App\Services\Admin;

use App\Models\Category;

/** Administrative (non-public) labels of a category's entries and members. */
final class CategoryEntryAdminLabels
{
    /** @return array<int, array{label: string, members: array<int, string>, status: string}> */
    public function forCategory(Category $category): array
    {
        return $category->entries()->with(['player.user', 'team.players.user'])->orderBy('id')->get()->mapWithKeys(function ($entry): array {
            $players = $entry->team?->players ?? collect([$entry->player])->filter();
            $members = $players->mapWithKeys(fn ($player): array => [$player->id => $player->nickname
                ?: trim(($player->user?->name ?? '').' '.($player->user?->lastname ?? '')) ?: 'Jugador '.$player->id])->all();

            return [$entry->id => [
                'label' => $entry->team?->name ?? (reset($members) ?: 'Inscripción '.$entry->id),
                'members' => $members, 'status' => (string) $entry->status,
            ]];
        })->all();
    }
}
