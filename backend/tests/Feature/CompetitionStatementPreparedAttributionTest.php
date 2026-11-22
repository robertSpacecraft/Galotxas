<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitionStatementPreparedAttributionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_booted_application_has_no_statement_prepared_listeners(): void
    {
        $listeners = DB::connection()->getEventDispatcher()->getListeners(StatementPrepared::class);
        $this->assertSame([], $listeners, 'New StatementPrepared listeners require E6 review.');
        fwrite(STDERR, "\nB0.1 StatementPrepared registered listeners=".count($listeners).', MariaDB='.DB::selectOne('SELECT VERSION() version')->version."\n");
    }

    #[DataProvider('listenerFailures')]
    public function test_preparation_listener_failure_never_proves_server_rollback(string $kind, string $state): void
    {
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $user = User::factory()->create(['name' => 'Before']);
        $external = new PDOException('Deadlock found when trying to get lock', 40001, new RuntimeException('external origin'));
        $external->errorInfo = ['40001', 1213, 'injected external error'];
        if ($kind === 'query') {
            // A matching logical name and a PDOException ancestor do not prove origin.
            $external = new QueryException('mariadb', 'injected external query', [], $external);
        } elseif ($kind === 'foreign_query') {
            $foreign = DB::build(config('database.connections.mariadb'));
            try {
                // Actual error from ANOTHER PDO; SIGNAL is a controlled injection,
                // not an InnoDB deadlock and not evidence about the E6 transaction.
                $this->assertNotSame((int) $observer->query('SELECT CONNECTION_ID()')->fetchColumn(), (int) $foreign->selectOne('SELECT CONNECTION_ID() id')->id);
                $foreign->statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO=1213, MESSAGE_TEXT='external SIGNAL injection'");
                $this->fail('Expected foreign SQL error');
            } catch (QueryException $exception) {
                $external = $exception;
            } finally {
                $foreign->disconnect();
            }
        }
        $owner = DB::connection();
        $originalDispatcher = $owner->getEventDispatcher();
        $originalListeners = $originalDispatcher->getListeners(StatementPrepared::class);
        $dispatcher = clone $originalDispatcher;
        $lease = null;
        $attempts = $calls = $rollbacks = $commits = 0;
        $root = app(CompetitionDestructiveTransaction::class);
        $dispatcher->listen(StatementPrepared::class, function ($event) use ($external, $state, $observer, &$calls): void {
            $calls++;
            $pdo = $event->connection->getPdo();
            // Fault injections only; raw physical boundaries are forbidden to callers.
            if ($state === 'ended_commit') {
                $pdo->commit();
            } elseif ($state === 'ended_rollback') {
                $pdo->rollBack();
            } elseif ($state === 'killed') {
                $observer->exec('KILL CONNECTION '.(int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
            }
            throw $external;
        });
        try {
            $root->run(function ($tx) use ($user, $external, $dispatcher, &$lease, &$attempts, &$rollbacks, &$commits): void {
                $attempts++;
                $lease = $tx->connection;
                DB::table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                DB::afterRollBack(function () use (&$rollbacks): void {
                    $rollbacks++;
                });
                DB::afterCommit(function () use (&$commits): void {
                    $commits++;
                });
                $lease->setEventDispatcher($dispatcher);
                try {
                    DB::table('users')->where('id', $user->id)->value('name');
                    $this->fail('Expected StatementPrepared failure');
                } catch (QueryException $wrapped) {
                    // Laravel wraps the listener exception inside a fresh QueryException.
                    // QueryException itself extends PDOException and copies errorInfo.
                    $this->assertSame($external, $wrapped->getPrevious());
                    $this->assertInstanceOf(PDOException::class, $wrapped->getPrevious());
                    $this->assertSame(1213, (int) $wrapped->errorInfo[1]);
                    $this->assertNull($lease->databaseFailure());
                    $this->assertSame($wrapped, $lease->integrityFailure());
                }
                foreach ([fn () => DB::commit(), fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Never'])] as $continue) {
                    try {
                        $continue();
                        $this->fail('Invalidated unit continued');
                    } catch (LogicException) {
                        $this->addToAssertionCount(1);
                    }
                }
                // Returning normally must still fail the final E6 integrity check.
            });
            $this->fail('Invalidated unit committed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame($state === 'active' ? 'rolled_back' : 'rollback_unconfirmed', $exception->outcome);
            $this->assertSame(1213, $exception->databaseError);
            $this->assertSame('unattributed', $exception->databaseErrorSource);
            $this->assertSame([], $exception->compensationFailures);
            $this->assertSame([], $exception->cleanupFailures);
            if ($state === 'killed') {
                $this->assertInstanceOf(PDOException::class, $exception->rollbackFailure);
            } else {
                $this->assertNull($exception->rollbackFailure);
            }
            $causes = [];
            for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                $causes[] = $cause;
            }
            $this->assertContains($external, $causes);
            $this->assertContains($external->getPrevious(), $causes);
            fwrite(STDERR, "\nB0.1 listener injection: ".json_encode([
                'kind' => $kind, 'state' => $state, 'source' => $exception->databaseErrorSource, 'outcome' => $exception->outcome,
            ], JSON_THROW_ON_ERROR)."\n");
        } finally {
            $dispatcher->forget(StatementPrepared::class);
            $lease?->setEventDispatcher($originalDispatcher);
            $this->assertSame($originalListeners, $originalDispatcher->getListeners(StatementPrepared::class));
            $this->assertSame($originalDispatcher, $owner->getEventDispatcher());
            if ($state === 'killed') {
                DB::purge(); // Explicit test teardown outside E6, not automatic recovery.
            }
        }
        $this->assertSame($state === 'ended_commit' ? 'Partial' : 'Before', $this->observedName($observer, $user->id));
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $calls);
        $this->assertSame($state === 'active' ? 1 : 0, $rollbacks);
        $this->assertSame(0, $commits);
        $root->run(fn () => $this->assertSame($state === 'ended_commit' ? 'Partial' : 'Before', DB::table('users')->where('id', $user->id)->value('name')));
        $this->assertSame(1, $calls, 'Listener leaked into the next unit');
    }

    public static function listenerFailures(): array
    {
        $cases = [];
        foreach (['query', 'pdo', 'foreign_query'] as $kind) {
            foreach (['active', 'ended_commit', 'ended_rollback', 'killed'] as $state) {
                $cases[] = [$kind, $state];
            }
        }

        return $cases;
    }

    public function test_real_1205_after_successful_statement_prepared_remains_attributed(): void
    {
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
        $user = User::factory()->create(['name' => 'Before']);
        $blocked = User::factory()->create();
        $blocker = DB::build(config('database.connections.mariadb'));
        $blocker->beginTransaction();
        $blocker->table('users')->where('id', $blocked->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout=1');
        $originalDispatcher = DB::connection()->getEventDispatcher();
        $dispatcher = clone $originalDispatcher;
        $calls = $rollbacks = 0;
        $lease = null;
        $dispatcher->listen(StatementPrepared::class, function () use (&$calls): void {
            $calls++;
        });
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $blocked, $dispatcher, &$lease, &$rollbacks): void {
                $lease = $tx->connection;
                DB::table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                DB::afterRollBack(function () use (&$rollbacks): void {
                    $rollbacks++;
                });
                $lease->setEventDispatcher($dispatcher);
                DB::table('users')->where('id', $blocked->id)->lockForUpdate()->first();
            });
            $this->fail('Expected actual InnoDB timeout');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertSame(1205, $exception->databaseError);
            $this->assertSame('e6_connection', $exception->databaseErrorSource);
            $this->assertNull($exception->rollbackFailure);
        } finally {
            $dispatcher->forget(StatementPrepared::class);
            $lease?->setEventDispatcher($originalDispatcher);
            $blocker->rollBack();
            $blocker->disconnect();
            DB::statement('SET SESSION innodb_lock_wait_timeout=50');
        }
        $this->assertSame('Before', $this->observedName($observer, $user->id));
        $this->assertSame(1, $calls);
        $this->assertSame(1, $rollbacks);
    }

    private function observedName(PDO $observer, int $id): string
    {
        $read = $observer->prepare('SELECT name FROM users WHERE id=?');
        $read->execute([$id]);

        return $read->fetchColumn();
    }
}
