<?php

namespace App\Services\CompetitionHistory;

use App\Services\CompetitionImageService;
use App\Services\Media\ManagedMediaOwners;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Current DB references only; privileged concurrent aliasing is outside the writer contract. */
final class AncestorMediaCleanup
{
    public function __construct(private readonly CompetitionImageService $covers, private readonly ManagedMediaOwners $owners) {}

    public function eligibleKeys(CompetitionTransactionContext $tx, LockedAncestorDeletionScope $locked): array
    {
        $eligible = [];
        $deleted = $locked->deletedIds();
        foreach (collect($locked->mediaKeys())->filter(fn ($key) => $this->covers->isManaged($key))->uniqueStrict() as $key) {
            $owner = $this->owners->firstSurvivingOwner($tx->connection, $key, $deleted, $tx->assertActive(...));
            if ($owner !== null) {
                $context = ['root_type' => $locked->root->getTable(), 'root_id' => $locked->root->id,
                    'key_sha256' => hash('sha256', $key), 'surviving_domain' => $owner['domain'], 'surviving_id' => $owner['id']];
                try {
                    Log::warning('E6 ancestor deletion retained shared media.', $context);
                } catch (Throwable) {
                    error_log('E6 ancestor deletion retained shared media: '.json_encode($context));
                }
            } else {
                $eligible[] = $key;
            }
        }

        return $eligible;
    }
}
