<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitionTransactionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private function runUnit(\Closure $operation): mixed
    {
        return app(CompetitionDestructiveTransaction::class)->run($operation);
    }

    public function test_pinned_root_is_really_read_committed_and_preserves_session_default(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $pdo = DB::connection()->getPdo();
        $default = $pdo->query('SELECT @@tx_isolation')->fetchColumn();
        $other = DB::build(config('database.connections.mariadb'));
        $context = null;
        $this->runUnit(function ($tx) use ($user, $pdo, $other, &$context): void {
            $context = $tx;
            $this->assertSame($pdo, $tx->connection->getPdo());
            $this->assertSame(1, $tx->connection->transactionLevel());
            $this->assertNotSame($tx->connectionId, (int) $other->selectOne('SELECT CONNECTION_ID() id')->id);
            $this->assertSame('Before', $tx->connection->table('users')->where('id', $user->id)->value('name'));
            $other->table('users')->where('id', $user->id)->update(['name' => 'Committed elsewhere']);
            // This second consistent read would still say Before under RR.
            $this->assertSame('Committed elsewhere', $tx->connection->table('users')->where('id', $user->id)->value('name'));
            try {
                $this->runUnit(fn () => $this->fail('Nested root ran'));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
        $other->disconnect();
        $this->assertSame($default, $pdo->query('SELECT @@tx_isolation')->fetchColumn());
        $this->assertFalse($pdo->inTransaction());
        $this->expectException(\LogicException::class);
        $context->assertActive();
    }

    public function test_facades_named_connections_and_models_share_the_root_and_resolvers_are_restored(): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        $connections = array_keys(config('database.connections'));
        $default = DB::getDefaultConnection();
        $resolver = Model::getConnectionResolver();
        $database = DB::getFacadeRoot();
        $callbacks = [];
        try {
            $this->runUnit(function ($tx) use ($user, &$callbacks): void {
                $this->assertSame($tx->connection, DB::connection());
                $this->assertSame(1, DB::transactionLevel());
                $this->assertSame($tx->connection, DB::connection($tx->connection->getName()));
                $this->assertSame($tx->connection, $user->getConnection());
                $this->assertSame($tx->connection, User::findOrFail($user->id)->getConnection());
                $user->update(['name' => 'Partial model write']);
                DB::afterCommit(function () use (&$callbacks): void {
                    $callbacks[] = 'never';
                });
                throw new RuntimeException('stop');
            });
        } catch (RuntimeException $e) {
            $this->assertSame('stop', $e->getMessage());
        }
        $this->assertSame('Original', $user->fresh()->name);
        $this->assertSame([], $callbacks);
        $this->assertSame($connections, array_keys(config('database.connections')));
        $this->assertSame($default, DB::getDefaultConnection());
        $this->assertSame($resolver, Model::getConnectionResolver());
        $this->assertSame($database, DB::getFacadeRoot());
    }

    public function test_physical_change_at_begin_aborts_before_callback_without_rolling_back_foreign_work(): void
    {
        $owner = DB::connection();
        $pdo = $owner->getPdo();
        $replacement = DB::build(config('database.connections.mariadb'))->getPdo();
        $original = $owner->getEventDispatcher();
        $dispatcher = new Dispatcher;
        $dispatcher->listen(TransactionBeginning::class, function ($event) use ($replacement): void {
            $replacement->beginTransaction();
            $event->connection->setPdo($replacement);
        });
        $owner->setEventDispatcher($dispatcher);
        $called = false;
        try {
            $this->runUnit(function () use (&$called): void {
                $called = true;
            });
            $this->fail('Expected physical drift');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('conexión física', $e->getMessage());
        } finally {
            $owner->setEventDispatcher($original);
        }
        $this->assertFalse($called);
        $this->assertFalse($pdo->inTransaction());
        $this->assertTrue($replacement->inTransaction());
        $replacement->rollBack();
    }

    #[DataProvider('ambientModes')]
    public function test_ambient_rejection_preserves_caller_work_and_isolation(bool $raw): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $raw ? $pdo->beginTransaction() : $connection->beginTransaction();
        try {
            $connection->table('users')->where('id', $user->id)->update(['name' => 'Caller']);
            try {
                $this->runUnit(fn () => $this->fail('Ambient operation ran'));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            $this->assertTrue($pdo->inTransaction());
            $this->assertSame('Caller', $connection->table('users')->where('id', $user->id)->value('name'));
        } finally {
            $raw ? $pdo->rollBack() : $connection->rollBack();
        }
        $this->assertSame('Original', $user->fresh()->name);
    }

    public static function ambientModes(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('failures')]
    public function test_every_ordinary_failure_rolls_back_all_work_without_retry(string $kind): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        $attempts = 0;
        $invalid = Category::factory()->raw(['championship_id' => 999999]);
        try {
            $this->runUnit(function ($tx) use ($user, $kind, $invalid, &$attempts): void {
                $attempts++;
                $tx->connection->table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                match ($kind) {
                    '1213', '1205' => $tx->connection->statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $kind, MESSAGE_TEXT = 'synthetic E6 failure'"),
                    'fk' => $tx->connection->table('categories')->insert($invalid),
                    default => throw new RuntimeException('operation failed'),
                };
            });
            $this->fail('Failure expected');
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame('rolled_back', $e->outcome);
            $this->assertSame(match ($kind) {
                'fk' => 1452, default => (int) $kind
            }, $e->databaseError);
        } catch (RuntimeException $e) {
            $this->assertSame('operation', $kind);
            $this->assertSame('operation failed', $e->getMessage());
        }
        $this->assertSame(1, $attempts);
        $this->assertSame('Original', $user->fresh()->name);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    public static function failures(): array
    {
        return [['operation'], ['1213'], ['1205'], ['fk']];
    }

    public function test_post_commit_failure_never_claims_confirmed_rollback_or_replays(): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        $owner = DB::connection();
        $original = $owner->getEventDispatcher();
        $dispatcher = new Dispatcher;
        $dispatcher->listen(TransactionCommitted::class, fn () => throw new RuntimeException('after COMMIT'));
        $owner->setEventDispatcher($dispatcher);
        try {
            $this->runUnit(fn ($tx) => $tx->connection->table('users')->where('id', $user->id)->update(['name' => 'Committed']));
            $this->fail('Expected uncertain result');
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame('committed', $e->outcome);
        } finally {
            $owner->setEventDispatcher($original);
        }
        $this->assertSame('Committed', $user->fresh()->name);
    }

    public function test_commit_ack_loss_injection_is_uncertain_and_never_replayed(): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        $owner = DB::connection();
        $original = $owner->getEventDispatcher();
        $dispatcher = new Dispatcher;
        $dispatcher->listen(TransactionCommitting::class, function ($event): void {
            // Fault injection: durable commit, then lose the boundary acknowledgement.
            // Unlike TransactionCommitted, Laravel has not recorded a successful COMMIT.
            $event->connection->getPdo()->commit();
            throw new RuntimeException('injected lost commit acknowledgement');
        });
        $owner->setEventDispatcher($dispatcher);
        try {
            $this->runUnit(fn ($tx) => $tx->connection->table('users')->where('id', $user->id)->update(['name' => 'Durable']));
            $this->fail('Expected uncertain commit');
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame('commit_uncertain', $e->outcome);
        } finally {
            $owner->setEventDispatcher($original);
        }
        $this->assertSame('Durable', $user->fresh()->name);
    }

    public function test_other_named_or_new_connections_are_rejected_inside_the_unit(): void
    {
        $this->runUnit(function ($tx): void {
            foreach ([fn () => DB::connection('another'), fn () => DB::reconnect(), fn () => DB::build(config('database.connections.mariadb'))] as $operation) {
                try {
                    $operation();
                    $this->fail('Independent connection accepted');
                } catch (\LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
            $tx->assertActive();
        });
    }

    public function test_forged_ambient_and_cloned_contexts_cannot_bypass_the_root_contract(): void
    {
        $boundary = app(CompetitionDestructiveTransaction::class);
        DB::beginTransaction();
        try {
            $fake = new CompetitionTransactionContext(
                DB::connection(), DB::connection(), DB::connection()->getPdo(),
                (int) DB::selectOne('SELECT CONNECTION_ID() id')->id, $boundary,
            );
            try {
                $fake->assertActive();
                $this->fail('Forged ambient context accepted');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
            $this->assertSame(1, DB::transactionLevel());
        } finally {
            DB::rollBack();
        }
        $boundary->run(function ($tx): void {
            $clone = clone $tx;
            try {
                $clone->assertActive();
                $this->fail('Cloned context accepted');
            } catch (\LogicException) {
                $this->addToAssertionCount(1);
            }
            $tx->assertActive();
        });
    }

    #[DataProvider('lossPhases')]
    public function test_real_connection_loss_does_not_reconnect_or_replay(string $phase): void
    {
        $this->assertSame('test-db', config('database.connections.mariadb.host'));
        $monitor = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $user = User::factory()->create(['name' => 'Original']);
        $connection = DB::connection();
        $id = (int) $connection->selectOne('SELECT CONNECTION_ID() id')->id;
        $attempts = 0;
        if ($phase === 'begin') {
            $connection->beforeStartingTransaction(fn () => $monitor->exec('KILL CONNECTION '.$id));
        }
        try {
            $this->runUnit(function ($tx) use ($monitor, $id, $user, $phase, &$attempts): void {
                $attempts++;
                if ($phase === 'model') {
                    $user->update(['name' => 'Partial']);
                } else {
                    $tx->connection->table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                }
                $monitor->exec('KILL CONNECTION '.$id);
                if ($phase === 'model') {
                    $user->update(['name' => 'Never replay']);
                } else {
                    $tx->connection->table('users')->where('id', $user->id)->update(['name' => 'Never replay']);
                }
            });
            $this->fail('Expected connection loss');
        } catch (CompetitionTransactionFailureException $e) {
            $this->assertSame('rollback_unconfirmed', $e->outcome);
        } finally {
            DB::purge();
        }
        $this->assertSame($phase === 'begin' ? 0 : 1, $attempts);
        $this->assertSame('Original', $user->fresh()->name);
    }

    public static function lossPhases(): array
    {
        return [['begin'], ['operation'], ['model']];
    }
}
