<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;
use Throwable;

class CompetitionRollbackAttributionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    #[DataProvider('externalStates')]
    public function test_external_concurrency_is_not_evidence_of_e6_server_rollback(string $kind, string $state): void
    {
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $user = User::factory()->create(['name' => 'Before']);
        $external = $kind === 'query' ? $this->external1213() : new DomainException('deadlock detected by adapter');
        $owner = DB::connection();
        $originalDispatcher = $owner->getEventDispatcher();
        if ($state === 'committing') {
            $dispatcher = clone $originalDispatcher;
            $dispatcher->listen(TransactionCommitting::class, function ($event) use ($external): void {
                // Controlled durable COMMIT before acknowledgement. No network failure.
                $event->connection->getPdo()->commit();
                throw $external;
            });
            $owner->setEventDispatcher($dispatcher);
        }
        $attempts = $nestedRollbacks = $rootRollbacks = $commits = 0;
        $root = app(CompetitionDestructiveTransaction::class);
        try {
            $root->run(function ($tx) use ($user, $observer, $external, $state, &$attempts, &$nestedRollbacks, &$rootRollbacks, &$commits): void {
                $attempts++;
                $pdo = $tx->connection->getPdo();
                DB::table('users')->where('id', $user->id)->update(['name' => 'Root partial']);
                DB::afterRollBack(function () use (&$rootRollbacks): void {
                    $rootRollbacks++;
                });
                DB::afterCommit(function () use (&$commits): void {
                    $commits++;
                });
                if ($state === 'committing') {
                    return;
                }
                try {
                    DB::transaction(function () use ($user, $external, &$nestedRollbacks): void {
                        DB::table('users')->where('id', $user->id)->update(['name' => 'Nested partial']);
                        DB::afterRollBack(function () use (&$nestedRollbacks): void {
                            $nestedRollbacks++;
                        });
                        throw $external;
                    }, 8);
                } catch (Throwable) {
                    $this->assertSame($external, $tx->connection->integrityFailure());
                    $this->assertNull($tx->connection->databaseFailure());
                    $this->assertSame(1, DB::transactionLevel());
                    $this->assertSame(1, $nestedRollbacks);
                    $this->assertSame('Before', $this->observedName($observer, $user->id));
                    // Raw manipulations below are explicit fault injections of an
                    // unavailable/ended physical unit, forbidden to real callers.
                    if ($state === 'ended_rollback') {
                        $pdo->rollBack();
                    } elseif ($state === 'ended_commit') {
                        $pdo->commit();
                    } elseif ($state === 'killed') {
                        $observer->exec('KILL CONNECTION '.$tx->connectionId);
                    } else {
                        $this->assertTrue($pdo->inTransaction());
                        $this->assertSame('Nested partial', $pdo->query('SELECT name FROM users WHERE id='.(int) $user->id)->fetchColumn());
                    }
                    foreach ([fn () => DB::commit(), fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Never'])] as $continue) {
                        try {
                            $continue();
                            $this->fail('Invalid unit continued');
                        } catch (LogicException) {
                            $this->addToAssertionCount(1);
                        }
                    }
                }
            });
            $this->fail('Expected failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $expected = $state === 'active' ? 'rolled_back' : ($state === 'committing' ? 'commit_uncertain' : 'rollback_unconfirmed');
            $this->assertSame($expected, $exception->outcome);
            $this->assertSame($kind === 'query' ? 1213 : null, $exception->databaseError);
            $this->assertSame($kind === 'query' ? 'unattributed' : null, $exception->databaseErrorSource);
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
            if ($kind === 'query') {
                $this->assertContains($external->getPrevious(), $causes);
                $this->assertSame(1213, (int) $external->errorInfo[1]);
            }
            fwrite(STDERR, "\nB0 injected external: ".json_encode([
                'kind' => $kind, 'physical_state' => $state, 'outcome' => $exception->outcome,
                'errno' => $exception->databaseError, 'source' => $exception->databaseErrorSource,
                'rollback_failure' => $exception->rollbackFailure?->getMessage(),
            ], JSON_THROW_ON_ERROR)."\n");
        } finally {
            $owner->setEventDispatcher($originalDispatcher);
            if ($state === 'killed') {
                DB::purge(); // Test teardown outside the rejected unit, never E6 reconnect.
            }
        }
        $this->assertSame(1, $attempts);
        $this->assertSame($state === 'committing' ? 0 : 1, $nestedRollbacks);
        $this->assertSame($state === 'active' ? 1 : 0, $rootRollbacks);
        $this->assertSame(0, $commits);
        $this->assertSame(match ($state) {
            'ended_commit' => 'Nested partial', 'committing' => 'Root partial', default => 'Before',
        }, $this->observedName($observer, $user->id));
        $root->run(fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Next unit']));
        $this->assertSame('Next unit', $this->observedName($observer, $user->id));
    }

    public static function externalStates(): array
    {
        $cases = [];
        foreach (['query', 'domain'] as $kind) {
            foreach (['active', 'ended_rollback', 'ended_commit', 'killed', 'committing'] as $state) {
                $cases[] = [$kind, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('queryHooks')]
    public function test_external_1213_from_query_hooks_is_not_attributed_to_e6_pdo(string $hook): void
    {
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
        $user = User::factory()->create(['name' => 'Before']);
        $external = $this->external1213();
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $external, $hook): void {
                DB::table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                if ($hook === 'before') {
                    $tx->connection->beforeExecuting(fn () => throw $external);
                } else {
                    $dispatcher = clone $tx->connection->getEventDispatcher();
                    $dispatcher->listen(QueryExecuted::class, fn () => throw $external);
                    $tx->connection->setEventDispatcher($dispatcher);
                }
                try {
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Hook partial']);
                } catch (QueryException $exception) {
                    $this->assertSame($external, $exception);
                    $this->assertNull($tx->connection->databaseFailure());
                    throw $exception;
                }
            });
            $this->fail('Expected hook failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertSame(1213, $exception->databaseError);
            $this->assertSame('unattributed', $exception->databaseErrorSource);
            $this->assertSame($external, $exception->getPrevious());
        }
        $this->assertSame('Before', $this->observedName($observer, $user->id));
    }

    public static function queryHooks(): array
    {
        return [['before'], ['after']];
    }

    private function external1213(): QueryException
    {
        $pdoError = new PDOException('Deadlock found when trying to get lock');
        $pdoError->errorInfo = ['40001', 1213, 'controlled external error'];

        // Deliberately use the SAME logical name: labels are not PDO attribution.
        return new QueryException('mariadb', 'external controlled injection', [], $pdoError);
    }

    private function observedName(PDO $observer, int $id): string
    {
        $read = $observer->prepare('SELECT name FROM users WHERE id=?');
        $read->execute([$id]);

        return $read->fetchColumn();
    }
}
