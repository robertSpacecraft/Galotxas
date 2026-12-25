<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use DomainException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;
use Throwable;

class CompetitionExternalConcurrencyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_booted_application_has_no_registered_transaction_event_listeners(): void
    {
        $dispatcher = DB::connection()->getEventDispatcher();
        foreach ([TransactionBeginning::class, TransactionCommitting::class, TransactionCommitted::class, TransactionRolledBack::class] as $event) {
            $listeners = $dispatcher->getListeners($event);
            fwrite(STDERR, "\nE6 C1.1-A registered listeners: ".$event.'='.count($listeners)."\n");
            $this->assertSame([], $listeners, 'New transaction listeners require E6 boundary review.');
        }
    }

    #[DataProvider('externalFailures')]
    public function test_external_concurrency_branch_is_fatal_even_if_caught(string $kind, bool $callbackFails): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
        // Controlled exception injection. No SQL has failed on the E6 connection.
        $cause = new DomainException('deadlock detected by domain adapter');
        $external = $kind === 'query'
            ? new QueryException('external', 'controlled injection', [], new RuntimeException('Deadlock found when trying to get lock', previous: $cause))
            : $cause;
        $root = app(CompetitionDestructiveTransaction::class);
        $attempts = $nestedRollbacks = $rootRollbacks = $commits = 0;
        try {
            $root->run(function ($tx) use ($user, $external, $callbackFails, &$attempts, &$nestedRollbacks, &$rootRollbacks, &$commits): void {
                $pdo = $tx->connection->getPdo();
                DB::afterRollBack(function () use (&$rootRollbacks): void {
                    $rootRollbacks++;
                });
                DB::afterCommit(function () use (&$commits): void {
                    $commits++;
                });
                DB::table('users')->where('id', $user->id)->update(['name' => 'Root partial']);
                try {
                    DB::transaction(function () use ($user, $external, $callbackFails, &$attempts, &$nestedRollbacks): void {
                        $attempts++;
                        DB::afterRollBack(function () use ($callbackFails, &$nestedRollbacks): void {
                            $nestedRollbacks++;
                            if ($callbackFails) {
                                throw new RuntimeException('rollback observer failure');
                            }
                        });
                        DB::table('users')->where('id', $user->id)->update(['name' => 'Savepoint partial']);
                        throw $external;
                    }, 9);
                } catch (Throwable $caught) {
                    $this->assertInstanceOf($callbackFails ? RuntimeException::class : DeadlockException::class, $caught);
                    $this->assertSame($external, $tx->connection->integrityFailure());
                    $this->assertSame(1, DB::transactionLevel());
                    $this->assertSame(1, $nestedRollbacks);
                    // Raw diagnostic ONLY in the harness: Laravel never rolled
                    // back trans2; nested writes and the physical savepoint survive.
                    $this->assertSame('Savepoint partial', $pdo->query('SELECT name FROM users WHERE id='.(int) $user->id)->fetchColumn());
                    $this->assertSame(1, (int) $pdo->query('SELECT @@in_transaction')->fetchColumn());
                    $pdo->exec('ROLLBACK TO SAVEPOINT trans2');
                    $this->assertSame('Root partial', $pdo->query('SELECT name FROM users WHERE id='.(int) $user->id)->fetchColumn());
                    foreach ([
                        fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Never']),
                        fn () => DB::commit(),
                        fn () => $tx->assertActive(),
                    ] as $continuation) {
                        try {
                            $continuation();
                            $this->fail('Invalid unit continued');
                        } catch (LogicException) {
                            $this->addToAssertionCount(1);
                        }
                    }
                }
                // Even swallowing all rejections cannot allow root commit.
            });
            $this->fail('Invalid root committed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertNull($exception->databaseError);
            $this->assertSame($external, $exception->getPrevious()->getPrevious());
        }
        $read = $observer->prepare('SELECT name FROM users WHERE id=?');
        $read->execute([$user->id]);
        $this->assertSame('Before', $read->fetchColumn());
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $rootRollbacks);
        $this->assertSame(1, $nestedRollbacks);
        $this->assertSame(0, $commits);
        $root->run(fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Next unit']));
        $read->execute([$user->id]);
        $this->assertSame('Next unit', $read->fetchColumn());
    }

    public static function externalFailures(): array
    {
        return [['query', false], ['domain', false], ['query', true], ['domain', true]];
    }
}
