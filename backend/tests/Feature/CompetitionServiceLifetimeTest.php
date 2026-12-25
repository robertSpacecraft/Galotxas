<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\Media\ResponsiveMediaLifecycle;
use Illuminate\Bus\BatchRepository;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitionServiceLifetimeTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    #[DataProvider('endings')]
    public function test_first_resolution_inside_unit_and_subsequent_service_use(string $ending): void
    {
        config([
            'queue.default' => 'e6_database',
            'queue.connections.e6_database' => ['driver' => 'database', 'connection' => 'mariadb', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => true],
            'queue.connections.e6_other' => ['driver' => 'sync', 'after_commit' => true],
            'cache.stores.e6_database' => ['driver' => 'database', 'connection' => 'mariadb', 'table' => 'cache', 'lock_table' => 'cache_locks', 'prefix' => 'e6_'],
        ]);
        // Check real first resolution, without replacing Laravel services by mocks.
        $this->assertFalse(app()->resolved('queue'));
        $this->assertFalse(app()->resolved('validation.presence'));
        $this->assertFalse(app()->resolved(ResponsiveMediaLifecycle::class));
        $this->assertFalse(app()->resolved(BatchRepository::class));
        $user = User::factory()->create(['name' => 'Before']);
        $owner = DB::connection();
        $pdo = $owner->getPdo();
        $queue = $presence = $driver = $lease = $resolver = $media = $cache = $batch = $other = $validator = $failer = $transactions = null;
        $callbacks = $rollbacks = 0;
        $probe = new CompetitionServiceEventProbe;
        app()->instance(CompetitionServiceEventProbe::class, $probe);
        Event::listen(CompetitionServiceEvent::class, CompetitionServiceEventListener::class);
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($ending, $user, $pdo, &$queue, &$presence, &$driver, &$lease, &$resolver, &$media, &$cache, &$batch, &$other, &$validator, &$failer, &$transactions, &$callbacks, &$rollbacks): void {
                $lease = $tx->connection;
                $transactions = app('db.transactions');
                $resolver = app('db');
                $queue = app('queue');
                $driver = app('queue.connection');
                $other = $queue->connection('e6_other');
                $presence = app('validation.presence');
                $validator = app('validator');
                $failer = app('queue.failer');
                $media = app(ResponsiveMediaLifecycle::class);
                $batch = app(BatchRepository::class);
                $cache = app('cache')->store('e6_database');
                $this->assertSame($lease, $driver->getDatabase());
                $this->assertSame($lease, $batch->getConnection());
                $this->assertSame($pdo, $driver->getDatabase()->getPdo());
                $this->assertSame(1, $presence->getCount('users', 'id', $user->id));
                $media->mutate(null, fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Unit']));
                $cache->put('inside', 'value', 60);
                DB::afterCommit(function () use (&$callbacks): void {
                    $callbacks++;
                });
                DB::afterRollBack(function () use (&$rollbacks): void {
                    $rollbacks++;
                });
                $driver->push(new CompetitionServiceJob);
                $this->assertSame(0, DB::table('jobs')->count());
                Event::dispatch(new CompetitionServiceEvent);
                if ($ending === 'callback_failure') {
                    DB::afterCommit(fn () => throw new RuntimeException('callback failure'));
                } elseif ($ending === 'rollback_callback_failure') {
                    DB::afterRollBack(fn () => throw new RuntimeException('rollback callback failure'));
                    throw new RuntimeException('rollback');
                } elseif ($ending === 'rollback') {
                    throw new RuntimeException('rollback');
                }
            });
            $this->assertSame('commit', $ending);
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertContains($ending, ['callback_failure', 'rollback_callback_failure']);
            $this->assertSame($ending === 'callback_failure' ? 'committed' : 'rolled_back', $exception->outcome);
            if ($ending === 'rollback_callback_failure') {
                $this->assertSame('rollback', $exception->getPrevious()->getMessage());
                $this->assertSame('rollback callback failure', $exception->compensationFailures[0]['exception']->getMessage());
                $this->assertNull($exception->rollbackFailure);
            }
        } catch (RuntimeException $exception) {
            if ($exception instanceof AssertionFailedError) {
                throw $exception;
            }
            $this->assertContains($ending, ['rollback', 'rollback_callback_failure']);
            $this->assertSame('rollback', $exception->getMessage());
        }
        $committed = in_array($ending, ['commit', 'callback_failure'], true);
        $this->assertSame($committed ? 1 : 0, $callbacks);
        $this->assertSame($committed ? 0 : 1, $rollbacks);
        $this->assertSame($committed ? 1 : 0, $probe->calls);
        $this->assertSame($committed ? 'Unit' : 'Before', $user->fresh()->name);
        $this->assertSame($pdo, DB::connection()->getPdo());
        $this->assertSame($owner, $resolver->connection());
        $this->assertSame($queue, app('queue'));
        $this->assertSame($presence, app('validation.presence'));
        $this->assertSame($validator, app('validator'));
        $this->assertTrue($validator->make(['id' => $user->id], ['id' => 'exists:users,id'])->passes());
        $this->assertSame($failer, app('queue.failer'));
        $this->assertSame([], $failer->all());
        $this->assertSame(1, $presence->getCount('users', 'id', $user->id));
        $fresh = $queue->connection('e6_database');
        $this->assertNotSame($driver, $fresh);
        $this->assertSame($owner, $fresh->getDatabase());
        $this->assertSame($fresh, app('queue.connection'));
        $this->assertSame($other, $queue->connection('e6_other'));
        $fresh->pushRaw('{}');
        $this->assertSame($committed ? 2 : 1, DB::table('jobs')->count());
        $this->assertNotSame($batch, app(BatchRepository::class));
        $this->assertSame($owner, app(BatchRepository::class)->getConnection());
        $this->assertNull(app(BatchRepository::class)->find('missing-e6-batch'));
        $outsideCache = app('cache')->store('e6_database');
        $this->assertNotSame($cache, $outsideCache);
        $outsideCache->put('outside', 'usable', 60);
        $this->assertSame('usable', $outsideCache->get('outside'));
        $lock = $outsideCache->lock('outside-lock', 10);
        $this->assertTrue($lock->get());
        $this->assertTrue($lock->release());
        $media->mutate(null, fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Outside']));
        $this->assertSame('Outside', $user->fresh()->name);
        Event::dispatch(new CompetitionServiceEvent);
        $this->assertSame($committed ? 2 : 1, $probe->calls);
        // A retained resolver follows the NEXT active unit; an expired Connection never does.
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($resolver, $presence, $user): void {
            $this->assertSame($tx->connection, $resolver->connection());
            $this->assertSame(1, $presence->getCount('users', 'id', $user->id));
        });
        foreach ([fn () => $lease->table('users')->delete(), fn () => $lease->beginTransaction(), fn () => $driver->size(), fn () => $cache->get('inside'),
            fn () => $lease->afterCommit(fn () => throw new RuntimeException('stale success callback')),
            fn () => $lease->afterRollBack(fn () => throw new RuntimeException('stale rollback callback')),
            fn () => $transactions->addCallback(fn () => throw new RuntimeException('stale manager callback')),
            fn () => $transactions->addCallbackForRollback(fn () => null),
            fn () => $transactions->begin('mariadb', 1),
            fn () => $transactions->commit('mariadb', 1, 0),
            fn () => $transactions->rollback('mariadb', 0)] as $staleUse) {
            try {
                $staleUse();
                $this->fail('Expired direct connection silently reused');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('caducado', $exception->getMessage());
            }
        }
    }

    public static function endings(): array
    {
        return [['commit'], ['rollback'], ['callback_failure'], ['rollback_callback_failure']];
    }

    #[DataProvider('recordStates')]
    public function test_stale_global_records_reject_without_clearing_unrelated_state(bool $staged): void
    {
        $manager = app('db.transactions');
        $connection = DB::connection();
        $calls = 0;
        $manager->begin($connection->getName(), 1);
        $manager->addCallback(function () use (&$calls): void {
            $calls++;
        });
        if ($staged) {
            $manager->stageTransactions($connection->getName(), 1);
        }
        $pending = $manager->getPendingTransactions()->all();
        $committed = $manager->getCommittedTransactions()->all();
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn () => $this->fail('Stale records accepted'));
            $this->fail('Expected fail-closed rejection');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('estado transaccional global', $exception->getMessage());
        } finally {
            $this->assertSame($pending, $manager->getPendingTransactions()->all());
            $this->assertSame($committed, $manager->getCommittedTransactions()->all());
            $this->assertSame(0, $calls);
            $this->assertFalse($connection->getPdo()->inTransaction());
            // Test fixture owns these records; E6 must never perform this cleanup.
            $manager->rollback($connection->getName(), 0);
        }
    }

    public static function recordStates(): array
    {
        return [[false], [true]];
    }
}

class CompetitionServiceEvent {}

class CompetitionServiceEventProbe
{
    public int $calls = 0;
}

class CompetitionServiceEventListener implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly CompetitionServiceEventProbe $probe) {}

    public function handle(CompetitionServiceEvent $event): void
    {
        $this->probe->calls++;
    }
}

class CompetitionServiceJob implements ShouldQueue
{
    public function handle(): void {}
}
