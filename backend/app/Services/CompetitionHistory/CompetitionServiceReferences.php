<?php

namespace App\Services\CompetitionHistory;

use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Queue\DatabaseQueue;

/** Release only framework caches proven to retain this exact temporary connection. */
final class CompetitionServiceReferences
{
    public static function release(CompetitionConnection $unit): void
    {
        $instances = (function (): array {
            return $this->instances;
        })->call(app());
        if (isset($instances['queue'])) {
            // Laravel 12 QueueManager has no public per-driver forget API.
            // Preserve its connectors, listeners and every unrelated cached driver.
            $removed = (function () use ($unit): array {
                $removed = [];
                foreach ($this->connections as $name => $driver) {
                    if ($driver instanceof DatabaseQueue && $driver->getDatabase() === $unit) {
                        $removed[] = $driver;
                        unset($this->connections[$name]);
                    }
                }

                return $removed;
            })->call($instances['queue']);
            if (in_array($instances['queue.connection'] ?? null, $removed, true)) {
                app()->forgetInstance('queue.connection');
            }
        }
        if (isset($instances['cache'])) {
            $stores = (function (): array {
                return $this->stores;
            })->call($instances['cache']);
            foreach ($stores as $name => $repository) {
                $store = $repository->getStore();
                if ($store instanceof DatabaseStore && ($store->getConnection() === $unit || $store->getLockConnection() === $unit)) {
                    $instances['cache']->forgetDriver($name);
                    if (($instances['cache.store'] ?? null) === $repository) {
                        app()->forgetInstance('cache.store');
                    }
                }
            }
        }
        foreach ([BatchRepository::class, DatabaseBatchRepository::class] as $binding) {
            $repository = $instances[$binding] ?? null;
            if ($repository instanceof DatabaseBatchRepository && $repository->getConnection() === $unit) {
                app()->forgetInstance($binding);
            }
        }
    }
}
