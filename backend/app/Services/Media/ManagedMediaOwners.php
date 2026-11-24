<?php

namespace App\Services\Media;

use App\Services\Media\Backfill\ManagedMediaDomain;
use Illuminate\Database\Connection;

/** Current references only; operational uploads assign fresh keys, never existing aliases. */
final class ManagedMediaOwners
{
    /**
     * Non-locking reads may conservatively retain an obsolete object. SQL errors
     * propagate: a failed ownership query is never permission to delete media.
     *
     * @param  array<string, list<int>>  $excluded
     * @return array{domain: string, id: int}|null
     */
    public function firstSurvivingOwner(Connection $connection, string $key, array $excluded = [], ?callable $beforeQuery = null): ?array
    {
        foreach (ManagedMediaDomain::cases() as $domain) {
            $table = match ($domain) {
                ManagedMediaDomain::Avatar => 'users',
                ManagedMediaDomain::News => 'news_articles',
                ManagedMediaDomain::Sponsor => 'sponsors',
                ManagedMediaDomain::Season => 'seasons',
                ManagedMediaDomain::Championship => 'championships',
                ManagedMediaDomain::Category => 'categories',
            };
            if ($beforeQuery !== null) {
                $beforeQuery();
            }
            // Query Builder deliberately includes soft-deleted News. Pin reads
            // to the caller's write PDO, including inside the exclusive E6 unit.
            $owner = $connection->table($table)->useWritePdo()->where($domain->column(), $key)
                ->whereNotIn('id', $excluded[$table] ?? [])->first(['id']);
            if ($owner !== null) {
                return ['domain' => $domain->value, 'id' => (int) $owner->id];
            }
        }

        return null;
    }
}
