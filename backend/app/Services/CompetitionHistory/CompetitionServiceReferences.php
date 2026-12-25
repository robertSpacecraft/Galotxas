<?php

namespace App\Services\CompetitionHistory;

use App\Exceptions\CompetitionCleanupFailureException;
use Closure;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Queue\DatabaseQueue;
use Throwable;

/** Release only framework caches proven to retain this exact temporary connection. */
final class CompetitionServiceReferences
{
    public static function release(CompetitionConnection $unit): void
    {
        $instances = (function (): array {
            return $this->instances;
        })->call(app());
        $failures = [];
        $attempt = static function (string $step, Closure $release) use (&$failures): void {
            try {
                $release();
            } catch (Throwable $exception) {
                $failures[$step] = $exception;
            }
        };
        $attempt('queue_inventory', static function () use ($instances, $unit, $attempt): void {
            if (isset($instances['queue'])) {
                // Laravel 12 QueueManager has no public per-driver forget API.
                // Preserve its connectors, listeners and every unrelated cached driver.
                $removed = (function () use ($unit, $attempt): array {
                    $removed = [];
                    foreach ($this->connections as $name => $driver) {
                        $attempt('queue.'.$name, function () use ($name, $driver, $unit, &$removed): void {
                            if ($driver instanceof DatabaseQueue && $driver->getDatabase() === $unit) {
                                $removed[] = $driver;
                                unset($this->connections[$name]);
                            }
                        });
                    }

                    return $removed;
                })->call($instances['queue']);
                if (in_array($instances['queue.connection'] ?? null, $removed, true)) {
                    $attempt('queue.connection', fn () => app()->forgetInstance('queue.connection'));
                }
            }
        });
        $attempt('cache_inventory', static function () use ($instances, $unit, $attempt): void {
            if (isset($instances['cache'])) {
                $stores = (function (): array {
                    return $this->stores;
                })->call($instances['cache']);
                foreach ($stores as $name => $repository) {
                    $attempt('cache.'.$name, static function () use ($repository, $unit, $instances, $name): void {
                        $store = $repository->getStore();
                        if ($store instanceof DatabaseStore && ($store->getConnection() === $unit || $store->getLockConnection() === $unit)) {
                            $instances['cache']->forgetDriver($name);
                            if (($instances['cache.store'] ?? null) === $repository) {
                                app()->forgetInstance('cache.store');
                            }
                        }
                    });
                }
            }
        });
        foreach ([BatchRepository::class, DatabaseBatchRepository::class] as $binding) {
            $attempt($binding, static function () use ($instances, $binding, $unit): void {
                $repository = $instances[$binding] ?? null;
                if ($repository instanceof DatabaseBatchRepository && $repository->getConnection() === $unit) {
                    app()->forgetInstance($binding);
                }
            });
        }
        if ($failures !== []) {
            throw new CompetitionCleanupFailureException($failures);
        }
    }
}
