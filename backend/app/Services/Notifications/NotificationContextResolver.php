<?php

namespace App\Services\Notifications;

use App\Enums\NotificationType;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\GameMatch;
use App\Models\User;
use App\Notifications\InternalNotification;
use App\Services\CategoryEntryService;
use App\Services\CompetitionScheduleDateTimeFormatter;
use App\Services\PublicPlayerIdentityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

/**
 * Current context of stored notifications. The permission is checked again on
 * every read: a resource that no longer exists, or in which the user no longer
 * takes part, yields null and discloses nothing. Every kind loads in one batch.
 */
class NotificationContextResolver
{
    private const IDENTITY = ['player.user', 'player.publicIdentityAuthorizations', 'team.players'];

    public function __construct(private readonly PublicPlayerIdentityService $identities) {}

    /**
     * @param  iterable<DatabaseNotification>  $notifications
     * @return array<string, array{context: array<string, mixed>, target: array{type: string, id: int}|null}>
     */
    public function resolve(User $user, iterable $notifications): array
    {
        $groups = collect($notifications)->groupBy(fn (DatabaseNotification $notification): string => match (NotificationType::tryFrom($notification->type)) {
            NotificationType::MATCH_RESULT_RECORDED, NotificationType::MATCH_RESULT_DISPUTED, NotificationType::MATCH_DISPUTE_RESOLVED,
            NotificationType::MATCH_POSTPONED, NotificationType::MATCH_CANCELLED => 'match',
            NotificationType::REGISTRATION_APPROVED, NotificationType::REGISTRATION_REJECTED => 'registration',
            NotificationType::LEAGUE_ENTRY_WITHDRAWN => 'withdrawal',
            NotificationType::LEAGUE_CALENDAR_AVAILABLE => 'calendar',
            NotificationType::CUP_PHASE_QUALIFIED => 'cup',
            null => 'unknown',
        });
        $playerId = $user->player?->id;
        $resolved = $this->registrations($user, $groups->get('registration', collect()));

        return $playerId === null ? $resolved : [
            ...$resolved,
            ...$this->matches((int) $playerId, $groups->get('match', collect())),
            ...$this->withdrawals((int) $playerId, $groups->get('withdrawal', collect())),
            ...$this->calendars((int) $playerId, $groups->get('calendar', collect())),
            ...$this->cupPhases((int) $playerId, $groups->get('cup', collect())),
        ];
    }

    private function matches(int $playerId, Collection $notifications): array
    {
        $ids = $this->ids($notifications, 'match_id');
        $matches = $ids->isEmpty() ? collect() : $this->ownMatches($playerId, GameMatch::query()->whereKey($ids->unique()->values()->all()))->keyBy('id');

        return $this->project($notifications, function (DatabaseNotification $notification) use ($ids, $matches): ?array {
            $match = $matches->get($ids->get($notification->id));
            $resolution = $notification->data['resolution_status'] ?? null;

            return $match === null ? null : [
                'context' => ['match' => $this->matchContext($match), ...($resolution === null ? [] : ['resolution_status' => $resolution])],
                'target' => ['type' => 'match', 'id' => (int) $match->id],
            ];
        });
    }

    /** The request belongs to whoever made it, also when the championship is no longer public. */
    private function registrations(User $user, Collection $notifications): array
    {
        $ids = $this->ids($notifications, 'registration_request_id');
        $requests = $ids->isEmpty() ? collect() : ChampionshipRegistrationRequest::query()->whereKey($ids->unique()->values()->all())
            ->where('user_id', $user->id)->with('championship')->get()->keyBy('id');

        return $this->project($notifications, function (DatabaseNotification $notification) use ($ids, $requests): ?array {
            $request = $requests->get($ids->get($notification->id));

            return $request === null ? null : [
                'context' => ['registration' => ['championship_name' => $request->championship?->name]],
                'target' => ['type' => 'championship_registration', 'id' => (int) $request->id],
            ];
        });
    }

    /** Only a public category names who withdrew; the reason is never read. */
    private function withdrawals(int $playerId, Collection $notifications): array
    {
        $ids = $this->ids($notifications, 'withdrawal_id');
        if ($ids->isEmpty()) {
            return [];
        }
        $withdrawals = CategoryEntryWithdrawal::query()->whereKey($ids->unique()->values()->all())
            ->with(['entry' => fn ($query) => $query->with([...self::IDENTITY, 'category.championship'])])
            ->get(['id', 'category_entry_id'])->keyBy('id');
        $categoryIds = $withdrawals->pluck('entry.category_id')->filter()->unique()->values();
        $own = $this->ownEntries($playerId, $categoryIds);
        $public = Category::query()->whereKey($categoryIds->all())->effectivelyPublic()->pluck('id');

        return $this->project($notifications, function (DatabaseNotification $notification) use ($ids, $withdrawals, $own, $public): ?array {
            $entry = $withdrawals->get($ids->get($notification->id))?->entry;
            if ($entry === null || ! $own->contains('category_id', $entry->category_id)) {
                return null;
            }
            $isPublic = $public->contains($entry->category_id);

            return [
                'context' => ['withdrawal' => [
                    'own' => $own->contains('id', $entry->id),
                    'participant_name' => $isPublic ? $this->identities->entryDisplayName($entry) : null,
                    ...$this->categoryContext($entry->category),
                ]],
                'target' => $isPublic ? ['type' => 'category', 'id' => (int) $entry->category_id] : null,
            ];
        });
    }

    /** Same access as the personal calendar: own fixtures in a category that is not archived. */
    private function calendars(int $playerId, Collection $notifications): array
    {
        $ids = $this->ids($notifications, 'category_id');
        if ($ids->isEmpty()) {
            return [];
        }
        $entryIds = $this->ownEntries($playerId, $ids->unique()->values())->pluck('id')->all();
        $categories = Category::query()->whereKey($ids->unique()->values()->all())->whereNull('archived_at')
            ->whereHas('rounds', fn (Builder $rounds) => $rounds->where('type', 'league')->whereHas('matches',
                fn (Builder $matches) => $matches->where(fn (Builder $side) => $side->whereIn('home_entry_id', $entryIds)->orWhereIn('away_entry_id', $entryIds))))
            ->with('championship')->get()->keyBy('id');

        return $this->project($notifications, function (DatabaseNotification $notification) use ($ids, $categories): ?array {
            $category = $categories->get($ids->get($notification->id));

            return $category === null ? null : [
                'context' => ['calendar' => $this->categoryContext($category)],
                'target' => ['type' => 'category_calendar', 'id' => (int) $category->id],
            ];
        });
    }

    /** The current fixture of the phase: a regeneration replaces the one that existed when notifying. */
    private function cupPhases(int $playerId, Collection $notifications): array
    {
        $ids = $this->ids($notifications, 'category_id');
        if ($ids->isEmpty()) {
            return [];
        }
        $matches = $this->ownMatches($playerId, GameMatch::query()->whereHas('round',
            fn (Builder $rounds) => $rounds->where('type', 'cup')->whereIn('category_id', $ids->unique()->values()->all())));

        return $this->project($notifications, function (DatabaseNotification $notification) use ($ids, $matches): ?array {
            $stage = $notification->data['stage'] ?? null;
            $match = $matches->first(fn (GameMatch $match): bool => $match->round->category_id === $ids->get($notification->id) && $match->round->stage === $stage);

            return $match === null ? null : [
                'context' => ['cup' => ['stage' => $stage], 'match' => $this->matchContext($match)],
                'target' => ['type' => 'match', 'id' => (int) $match->id],
            ];
        });
    }

    /** @return array<string, array{context: array<string, mixed>, target: array{type: string, id: int}|null}> */
    private function project(Collection $notifications, callable $projection): array
    {
        return $notifications->mapWithKeys(fn (DatabaseNotification $notification): array => [$notification->id => $projection($notification)])->filter()->all();
    }

    /** @return Collection<string, int> identifier by notification, only from payloads of a known version */
    private function ids(Collection $notifications, string $key): Collection
    {
        return $notifications->mapWithKeys(function (DatabaseNotification $notification) use ($key): array {
            $data = $notification->data;

            return [$notification->id => is_array($data) && ($data['version'] ?? null) === InternalNotification::DATA_VERSION && is_int($data[$key] ?? null)
                ? $data[$key] : null];
        })->filter();
    }

    /** @return EloquentCollection<int, GameMatch> */
    private function ownMatches(int $playerId, Builder $matches): EloquentCollection
    {
        return $matches->with([
            'round.category.championship',
            'homeEntry' => fn ($query) => $query->with(self::IDENTITY),
            'awayEntry' => fn ($query) => $query->with(self::IDENTITY),
        ])->get()->filter(fn (GameMatch $match): bool => $this->takesPart($match, $playerId));
    }

    /** Current membership: a competing or withdrawn entry of the user in those categories. */
    private function ownEntries(int $playerId, Collection $categoryIds): EloquentCollection
    {
        return CategoryEntry::query()->whereIn('category_id', $categoryIds->all())
            ->whereIn('status', [CategoryEntryService::APPROVED, CategoryEntryService::WITHDRAWN])
            ->where(fn (Builder $query) => $query->where('player_id', $playerId)
                ->orWhereHas('team.players', fn (Builder $players) => $players->whereKey($playerId)))
            ->get(['id', 'category_id']);
    }

    private function takesPart(GameMatch $match, int $playerId): bool
    {
        return collect([$match->homeEntry, $match->awayEntry])->filter()->contains(
            fn (CategoryEntry $entry): bool => $entry->entry_type === 'team'
                ? (bool) $entry->team?->players->contains('id', $playerId)
                : (int) $entry->player_id === $playerId,
        );
    }

    /** @return array<string, string|null> */
    private function matchContext(GameMatch $match): array
    {
        return [
            'scheduled_date' => CompetitionScheduleDateTimeFormatter::format($match->scheduled_date),
            'home_name' => $match->homeEntry === null ? null : $this->identities->entryDisplayName($match->homeEntry),
            'away_name' => $match->awayEntry === null ? null : $this->identities->entryDisplayName($match->awayEntry),
            ...$this->categoryContext($match->round?->category),
        ];
    }

    /** @return array{category_name: string|null, championship_name: string|null} */
    private function categoryContext(?Category $category): array
    {
        return ['category_name' => $category?->name, 'championship_name' => $category?->championship?->name];
    }
}
