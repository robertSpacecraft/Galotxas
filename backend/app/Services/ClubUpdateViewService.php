<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Whether an account has club updates it has not consulted. A single reference
 * per account (ADR-065): there is no read state per update.
 */
class ClubUpdateViewService
{
    private const TABLE = 'club_update_views';

    public function __construct(private readonly PublicUpdatesService $updates) {}

    public function hasNew(User $user): bool
    {
        $seenAt = DB::table(self::TABLE)->where('user_id', $user->getKey())->value('seen_at');

        return $this->updates->existsAfter($seenAt === null ? null : CarbonImmutable::parse($seenAt, 'UTC'));
    }

    /** Never moves backwards, whatever the order in which tabs or devices confirm. */
    public function markSeen(User $user, CarbonImmutable $until): void
    {
        // A reference in the future would silence updates nobody has seen.
        $seenAt = $until->min(CarbonImmutable::now())->utc()->format('Y-m-d H:i:s');

        DB::transaction(function () use ($user, $seenAt): void {
            // Account first, as its deletion does: no deadlock and no orphan insert.
            if (User::query()->whereKey($user->getKey())->sharedLock()->value('id') === null) {
                return;
            }
            DB::table(self::TABLE)->upsert(
                [['user_id' => $user->getKey(), 'seen_at' => $seenAt]],
                ['user_id'],
                ['seen_at' => DB::raw('GREATEST(seen_at, VALUES(seen_at))')],
            );
        });
    }
}
