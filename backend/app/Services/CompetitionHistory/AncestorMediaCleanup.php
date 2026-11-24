<?php

namespace App\Services\CompetitionHistory;

use App\Services\CompetitionImageService;
use App\Services\Media\Backfill\ManagedMediaDomain;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Current DB references only; privileged concurrent aliasing is outside the writer contract. */
final class AncestorMediaCleanup
{
    public function __construct(private readonly CompetitionImageService $covers) {}

    public function eligibleKeys(CompetitionTransactionContext $tx, LockedAncestorDeletionScope $locked): array
    {
        $eligible = [];
        $deleted = $locked->deletedIds();
        foreach (collect($locked->mediaKeys())->filter(fn ($key) => $this->covers->isManaged($key))->uniqueStrict() as $key) {
            $shared = false;
            foreach (ManagedMediaDomain::cases() as $domain) {
                // Query Builder includes soft-deleted News and avoids booting or
                // hydrating additional Eloquent models inside the protected unit.
                $table = match ($domain) {
                    ManagedMediaDomain::Avatar => 'users',
                    ManagedMediaDomain::News => 'news_articles',
                    ManagedMediaDomain::Sponsor => 'sponsors',
                    ManagedMediaDomain::Season => 'seasons',
                    ManagedMediaDomain::Championship => 'championships',
                    ManagedMediaDomain::Category => 'categories',
                };
                $tx->assertActive();
                // SQL errors must propagate to E6's latch, never become permission.
                $owner = $tx->connection->table($table)->where($domain->column(), $key)
                    ->whereNotIn('id', $deleted[$table] ?? [])->first(['id']);
                if ($owner !== null) {
                    $shared = true;
                    $context = ['root_type' => $locked->root->getTable(), 'root_id' => $locked->root->id,
                        'key_sha256' => hash('sha256', $key), 'surviving_domain' => $domain->value, 'surviving_id' => $owner->id];
                    try {
                        Log::warning('E6 ancestor deletion retained shared media.', $context);
                    } catch (Throwable) {
                        error_log('E6 ancestor deletion retained shared media: '.json_encode($context));
                    }
                    break;
                }
            }
            if (! $shared) {
                $eligible[] = $key;
            }
        }

        return $eligible;
    }
}
