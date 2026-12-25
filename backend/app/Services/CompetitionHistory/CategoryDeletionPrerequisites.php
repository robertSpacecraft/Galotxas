<?php

namespace App\Services\CompetitionHistory;

use App\Models\Category;
use App\Models\CategoryOfficialResult;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Exceptions\Renderer\Listener;
use Illuminate\Support\Facades\DB;
use LogicException;
use ReflectionFunction;

/** The audited direct-delete call graph permits no additional execution hooks. */
final class CategoryDeletionPrerequisites
{
    public function assertSupported(): void
    {
        // Middleware/session/auth live outside E6. A late database cache store
        // retained by a RateLimiter would otherwise escape with an expired unit.
        app(RateLimiter::class);
        $connection = DB::connection();
        $events = [TransactionBeginning::class, TransactionCommitting::class,
            TransactionCommitted::class, TransactionRolledBack::class,
            StatementPrepared::class, QueryExecuted::class];
        $this->assertNoListeners($connection->getEventDispatcher(), $events);
        foreach ([Category::class, CategoryOfficialResult::class] as $model) {
            $this->assertNoListeners(Model::getEventDispatcher(), array_map(
                static fn (string $event): string => "eloquent.{$event}: {$model}",
                ['retrieved', 'deleting', 'deleted'],
            ));
        }
        // Laravel 12 exposes registration, but no public enumeration of hooks.
        // Fail closed for extensions; do not copy unreviewed callbacks into E6.
        $hooks = (function (): array {
            return [$this->beforeStartingTransaction, $this->beforeExecutingCallbacks];
        })->call($connection);
        if ($hooks !== [[], []]) {
            throw new LogicException('Los hooks de conexión requieren revisión antes del borrado de categoría.');
        }
    }

    private function assertNoListeners(?object $dispatcher, array $events): void
    {
        if ($dispatcher === null || ! method_exists($dispatcher, 'getListeners')) {
            throw new LogicException('El dispatcher requiere revisión antes del borrado de categoría.');
        }
        foreach ($events as $event) {
            $listeners = $dispatcher->getListeners($event);
            if ($event === QueryExecuted::class && method_exists($dispatcher, 'getRawListeners')) {
                $raw = $dispatcher->getRawListeners()[$event] ?? [];
                // Laravel's debug renderer only records bounded diagnostic data;
                // it executes no SQL and holds no Connection. No app listeners
                // or wildcards share this allowance, even when debug is enabled.
                $reviewed = array_filter($raw, static function ($listener): bool {
                    if (! $listener instanceof Closure) {
                        return false;
                    }
                    $reflection = new ReflectionFunction($listener);

                    return $reflection->getClosureThis() !== null && $reflection->getClosureThis()::class === Listener::class
                        && $reflection->getName() === 'onQueryExecuted';
                });
                if (count($reviewed) === count($listeners)) {
                    continue;
                }
            }
            if ($listeners !== []) {
                throw new LogicException('Los listeners requieren revisión antes del borrado de categoría: '.$event);
            }
        }
    }
}
