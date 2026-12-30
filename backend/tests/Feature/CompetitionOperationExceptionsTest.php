<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionCleanupFailureException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use SplObjectStorage;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;
use Throwable;

class CompetitionOperationExceptionsTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    #[DataProvider('operationErrors')]
    public function test_distinct_operation_errors_remain_accessible_without_replacing_diagnostics(string $laterKind, bool $cleanupFails, bool $kill): void
    {
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $user = User::factory()->create(['name' => 'Before']);
        $originalCause = new LogicException('original application cause');
        $original = new RuntimeException('original application exception', previous: $originalCause);
        $compensationError = new RuntimeException('nested compensation failed', previous: new LogicException('storage cause'));
        $laterCause = new LogicException('subsequent application cause');
        $later = match ($laterKind) {
            'same' => $original,
            'wrap_original' => new RuntimeException('subsequent wrapper', previous: $original),
            default => new RuntimeException('subsequent distinct exception', previous: $laterCause),
        };
        $cleanupError = new RuntimeException('reference cleanup failed');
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
        app('cache')->extend('b01_fault', fn () => $fault);
        config(['cache.stores.b01_fault' => ['driver' => 'b01_fault']]);
        app('cache')->store('b01_fault');
        $attempts = $nestedCompensations = $rootCompensations = $commits = 0;
        $order = [];
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $observer, $original, $later, $compensationError, $cleanupError, $fault, $cleanupFails, $kill, &$attempts, &$nestedCompensations, &$rootCompensations, &$commits, &$order): void {
                $attempts++;
                DB::table('users')->where('id', $user->id)->update(['name' => 'Root partial']);
                DB::afterRollBack(function () use (&$rootCompensations, &$order): void {
                    $rootCompensations++;
                    $order[] = 'root compensation';
                });
                DB::afterCommit(function () use (&$commits): void {
                    $commits++;
                });
                try {
                    DB::transaction(function () use ($user, $original, $compensationError, &$nestedCompensations, &$order): void {
                        DB::table('users')->where('id', $user->id)->update(['name' => 'Nested partial']);
                        DB::afterRollBack(function () use ($compensationError, &$nestedCompensations, &$order): void {
                            $nestedCompensations++;
                            $order[] = 'nested compensation';
                            throw $compensationError;
                        });
                        $order[] = 'original operation';
                        throw $original;
                    }, 9);
                } catch (Throwable $exception) {
                    $this->assertSame($compensationError, $exception);
                    $this->assertSame($original, $tx->connection->compensatedOperationFailure());
                    $order[] = 'subsequent operation';
                    if ($cleanupFails) {
                        $fault->failure = $cleanupError;
                    }
                    if ($kill) {
                        // Controlled physical failure; no new query or reconnect by E6.
                        $observer->exec('KILL CONNECTION '.$tx->connectionId);
                    }
                    throw $later;
                }
            });
            $this->fail('Expected typed failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame($kill ? 'rollback_unconfirmed' : 'rolled_back', $exception->outcome);
            $this->assertNull($exception->databaseError);
            $this->assertNull($exception->databaseErrorSource);
            $this->assertSame($later === $original ? [$original] : [$original, $later], $exception->operationFailures);
            $this->assertCause($original, $exception);
            $this->assertCause($originalCause, $exception);
            $this->assertSame($original, $exception->operationFailures[0]);
            $this->assertSame($later, $exception->operationFailures[array_key_last($exception->operationFailures)]);
            $this->assertCause($later->getPrevious(), $exception->operationFailures[array_key_last($exception->operationFailures)]);
            $this->assertSame([$compensationError], array_column($exception->compensationFailures, 'exception'));
            $this->assertSame(2, $exception->compensationFailures[0]['level']);
            if ($cleanupFails) {
                $cleanup = $exception->cleanupFailures['service_references'];
                $this->assertInstanceOf(CompetitionCleanupFailureException::class, $cleanup);
                $this->assertSame(['cache.b01_fault' => $cleanupError], $cleanup->failures);
            } else {
                $this->assertSame([], $exception->cleanupFailures);
            }
            if ($kill) {
                $this->assertInstanceOf(PDOException::class, $exception->rollbackFailure);
            } else {
                $this->assertNull($exception->rollbackFailure);
            }
            $identities = new SplObjectStorage;
            foreach ($exception->operationFailures as $failure) {
                $this->assertNotSame($exception, $failure);
                $this->assertFalse($identities->offsetExists($failure), 'Duplicate diagnostic entry');
                $identities[$failure] = null;
                $this->assertAcyclic($failure);
            }
            $this->assertAcyclic($exception);
        } finally {
            $fault->failure = null;
            if ($kill) {
                DB::purge(); // Test teardown outside the failed unit.
            }
        }
        $read = $observer->prepare('SELECT name FROM users WHERE id=?');
        $read->execute([$user->id]);
        $this->assertSame('Before', $read->fetchColumn());
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $nestedCompensations);
        $this->assertSame($kill ? 0 : 1, $rootCompensations);
        $this->assertSame(0, $commits);
        $this->assertSame($kill
            ? ['original operation', 'nested compensation', 'subsequent operation']
            : ['original operation', 'nested compensation', 'subsequent operation', 'root compensation'], $order);
        app(CompetitionDestructiveTransaction::class)->run(fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Healthy next unit']));
        $this->assertSame(1, $nestedCompensations);
        $this->assertSame($kill ? 0 : 1, $rootCompensations);
    }

    public static function operationErrors(): array
    {
        return [
            ['distinct', false, false], ['distinct', true, false], ['distinct', true, true],
            ['wrap_original', false, false], ['same', false, false],
        ];
    }

    private function assertCause(Throwable $expected, Throwable $exception): void
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause === $expected) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail('Expected causal identity is inaccessible');
    }

    private function assertAcyclic(Throwable $exception): void
    {
        $seen = new SplObjectStorage;
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $this->assertFalse($seen->offsetExists($cause), 'Cyclic exception chain');
            $seen[$cause] = null;
        }
    }
}
