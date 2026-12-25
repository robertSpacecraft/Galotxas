<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionCleanupFailureException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;
use Throwable;

class CompetitionCleanupOutcomeTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    #[DataProvider('endings')]
    public function test_cleanup_failure_keeps_outcome_causes_and_restoration_across_repeated_units(string $ending, string $outcome): void
    {
        $owner = DB::connection();
        $database = app('db');
        $resolver = Model::getConnectionResolver();
        $manager = app('db.transactions');
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
        $originalDispatcher = $owner->getEventDispatcher();
        $fault = new class(new ArrayStore) extends Repository
        {
            public ?Throwable $failure = null;

            public function getStore()
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return parent::getStore();
            }
        };
        app('cache')->extend('e6_cleanup_fault', fn () => $fault);
        config([
            'cache.stores.e6_cleanup_fault' => ['driver' => 'e6_cleanup_fault'],
            'cache.stores.e6_cleanup_second' => ['driver' => 'e6_cleanup_fault'],
            'cache.stores.e6_cleanup_database' => ['driver' => 'database', 'connection' => 'mariadb', 'table' => 'cache', 'lock_table' => 'cache_locks', 'prefix' => 'e6_'],
        ]);
        app('cache')->store('e6_cleanup_fault');
        app('cache')->store('e6_cleanup_second');

        // Same application, services and root object across failed and healthy units.
        $root = app(CompetitionDestructiveTransaction::class);
        for ($iteration = 0; $iteration < 2; $iteration++) {
            app()->forgetInstance(BatchRepository::class);
            app()->forgetInstance(DatabaseBatchRepository::class);
            app('cache')->forgetDriver('e6_cleanup_database');
            $user = User::factory()->create(['name' => 'Before']);
            $original = new RuntimeException('original '.$ending, previous: new LogicException('original cause'));
            $cleanup = new RuntimeException('injected service reference failure');
            $lease = $store = $batch = null;
            $calls = $commits = $rollbacks = 0;
            $dispatcher = clone $originalDispatcher;
            if (in_array($ending, ['before_commit', 'uncertain'], true)) {
                $dispatcher->listen(TransactionCommitting::class, function ($event) use ($ending, $original): void {
                    if ($ending === 'uncertain') {
                        // Controlled loss of acknowledgement, NOT a network test.
                        $event->connection->getPdo()->commit();
                    }
                    throw $original;
                });
            }
            $owner->setEventDispatcher($dispatcher);
            try {
                $root->run(function ($tx) use ($user, $ending, $original, $cleanup, $fault, &$lease, &$store, &$batch, &$calls, &$commits, &$rollbacks): void {
                    $calls++;
                    $lease = $tx->connection;
                    $store = app('cache')->store('e6_cleanup_database');
                    $batch = app(BatchRepository::class);
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Durable']);
                    $fault->failure = $cleanup;
                    DB::afterCommit(function () use ($ending, $original, &$commits): void {
                        $commits++;
                        if ($ending === 'callback_failure') {
                            throw $original;
                        }
                    });
                    DB::afterRollBack(function () use ($ending, $original, &$rollbacks): void {
                        $rollbacks++;
                        if ($ending === 'rollback_callback_failure') {
                            throw new RuntimeException('rollback callback failed', previous: $original);
                        }
                    });
                    if (in_array($ending, ['rollback', 'rollback_callback_failure'], true)) {
                        throw $original;
                    }
                    if ($ending === 'sql_failure') {
                        DB::statement('UPDATE users SET e6_nonexistent_column=1');
                    }
                });
                $this->fail('Cleanup failure must be observable');
            } catch (CompetitionTransactionFailureException $exception) {
                $this->assertSame($outcome, $exception->outcome);
                $this->assertSame($ending === 'sql_failure' ? 1054 : null, $exception->databaseError);
                $release = $exception->cleanupFailures['service_references'];
                $this->assertInstanceOf(CompetitionCleanupFailureException::class, $release);
                $this->assertSame(['cache.e6_cleanup_fault', 'cache.e6_cleanup_second'], array_keys($release->failures));
                foreach ($release->failures as $failure) {
                    $this->assertSame($cleanup, $failure);
                }
                if ($ending === 'commit') {
                    $this->assertSame($release, $exception->getPrevious());
                } elseif ($ending === 'sql_failure') {
                    $this->assertInstanceOf(CompetitionTransactionFailureException::class, $exception->getPrevious());
                    $this->assertNotNull($exception->getPrevious()->getPrevious());
                } else {
                    $causes = [];
                    for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                        $causes[] = $cause;
                    }
                    $this->assertContains($original, $causes);
                    $this->assertContains($original->getPrevious(), $causes);
                }
            } finally {
                $fault->failure = null;
                $owner->setEventDispatcher($originalDispatcher);
            }
            $persisted = in_array($ending, ['commit', 'callback_failure', 'uncertain'], true);
            $read = $observer->prepare('SELECT name FROM users WHERE id=?');
            $read->execute([$user->id]);
            $this->assertSame($persisted ? 'Durable' : 'Before', $read->fetchColumn());
            $this->assertSame(1, $calls);
            $this->assertSame(in_array($ending, ['commit', 'callback_failure'], true) ? 1 : 0, $commits);
            $this->assertSame($persisted ? 0 : 1, $rollbacks);
            $this->assertSame($database, app('db'));
            $this->assertSame($resolver, Model::getConnectionResolver());
            $this->assertSame($manager, app('db.transactions'));
            $this->assertSame(0, $owner->transactionLevel());
            $this->assertFalse($owner->getPdo()->inTransaction());
            $this->assertCount(0, $manager->getPendingTransactions());
            $this->assertCount(0, $manager->getCommittedTransactions());
            // A failed cache release does not skip later cache/batch release or expiration.
            $this->assertNotSame($batch, app(BatchRepository::class));
            $this->assertSame($owner, app(BatchRepository::class)->getConnection());
            $this->assertNotSame($store, app('cache')->store('e6_cleanup_database'));
            try {
                $lease->table('users')->count();
                $this->fail('Temporary connection remained usable');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('caducado', $exception->getMessage());
            }
            $root->run(fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Healthy next unit']));
            $read->execute([$user->id]);
            $this->assertSame('Healthy next unit', $read->fetchColumn());
        }
    }

    public static function endings(): array
    {
        return [
            ['commit', 'committed'], ['before_commit', 'rolled_back'], ['rollback', 'rolled_back'],
            ['uncertain', 'commit_uncertain'], ['callback_failure', 'committed'],
            ['rollback_callback_failure', 'rolled_back'], ['sql_failure', 'rolled_back'],
        ];
    }
}
