<?php

namespace App\Services\Notifications;

use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\User;
use App\Notifications\InternalNotification;
use App\Services\CompetitionScheduleDateTimeFormatter;
use App\Services\PublicPlayerIdentityService;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Current context of stored notifications. The permission is checked again on
 * every read: a resource that no longer exists, or in which the user no longer
 * takes part, yields null and discloses nothing.
 */
class NotificationContextResolver
{
    public function __construct(private readonly PublicPlayerIdentityService $identities) {}

    /**
     * @param  iterable<DatabaseNotification>  $notifications
     * @return array<string, array{context: array<string, mixed>, target: array{type: string, id: int}}>
     */
    public function resolve(User $user, iterable $notifications): array
    {
        $matchIds = collect($notifications)
            ->mapWithKeys(fn (DatabaseNotification $notification): array => [$notification->id => $this->matchId($notification)])
            ->filter();
        $playerId = $user->player?->id;
        if ($playerId === null || $matchIds->isEmpty()) {
            return [];
        }

        $identity = ['player.user', 'player.publicIdentityAuthorizations', 'team.players'];
        $matches = GameMatch::query()->whereKey($matchIds->unique()->values()->all())
            ->with([
                'round.category.championship',
                'homeEntry' => fn ($query) => $query->with($identity),
                'awayEntry' => fn ($query) => $query->with($identity),
            ])->get()
            ->filter(fn (GameMatch $match): bool => $this->takesPart($match, (int) $playerId))->keyBy('id');

        $resolved = [];
        foreach ($notifications as $notification) {
            $match = $matches->get($matchIds->get($notification->id));
            if ($match !== null) {
                $resolved[$notification->id] = [
                    'context' => $this->matchContext($match, $notification),
                    'target' => ['type' => 'match', 'id' => (int) $match->id],
                ];
            }
        }

        return $resolved;
    }

    private function matchId(DatabaseNotification $notification): ?int
    {
        $data = $notification->data;

        return is_array($data) && ($data['version'] ?? null) === InternalNotification::DATA_VERSION && is_int($data['match_id'] ?? null)
            ? $data['match_id'] : null;
    }

    private function takesPart(GameMatch $match, int $playerId): bool
    {
        return collect([$match->homeEntry, $match->awayEntry])->filter()->contains(
            fn (CategoryEntry $entry): bool => $entry->entry_type === 'team'
                ? (bool) $entry->team?->players->contains('id', $playerId)
                : (int) $entry->player_id === $playerId,
        );
    }

    /** @return array<string, mixed> */
    private function matchContext(GameMatch $match, DatabaseNotification $notification): array
    {
        $category = $match->round?->category;
        $resolution = $notification->data['resolution_status'] ?? null;

        return [
            'match' => [
                'scheduled_date' => CompetitionScheduleDateTimeFormatter::format($match->scheduled_date),
                'home_name' => $match->homeEntry === null ? null : $this->identities->entryDisplayName($match->homeEntry),
                'away_name' => $match->awayEntry === null ? null : $this->identities->entryDisplayName($match->awayEntry),
                'category_name' => $category?->name,
                'championship_name' => $category?->championship?->name,
            ],
            ...($resolution === null ? [] : ['resolution_status' => $resolution]),
        ];
    }
}
