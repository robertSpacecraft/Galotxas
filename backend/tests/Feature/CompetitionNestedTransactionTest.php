<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;
use Throwable;

class CompetitionNestedTransactionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_nested_success_and_ordinary_savepoint_rollback_preserve_the_root(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $callbacks = [];
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, &$callbacks): void {
            $pdo = DB::connection()->getPdo();
            DB::transaction(function () use ($user, $pdo, &$callbacks): void {
                $this->assertSame(2, DB::transactionLevel());
                $this->assertSame($pdo, DB::connection()->getPdo());
                DB::table('users')->where('id', $user->id)->update(['name' => 'Nested success']);
                DB::afterCommit(function () use (&$callbacks): void {
                    $callbacks[] = 'success';
                });
            }, 5);
            try {
                DB::transaction(function () use ($user, &$callbacks): void {
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Savepoint partial']);
                    DB::afterCommit(function () use (&$callbacks): void {
                        $callbacks[] = 'never';
                    });
                    throw new RuntimeException('ordinary nested failure');
                });
            } catch (RuntimeException $exception) {
                $this->assertSame('ordinary nested failure', $exception->getMessage());
            }
            $this->assertSame('Nested success', DB::table('users')->where('id', $user->id)->value('name'));
            $this->assertSame([], $callbacks);
            $tx->assertActive();
        });
        $this->assertSame('Nested success', $user->fresh()->name);
        $this->assertSame(['success'], $callbacks);
    }

    #[DataProvider('catchLocations')]
    public function test_real_nested_deadlock_never_allows_caught_failure_to_commit(bool $catchInside): void
    {
        $a = User::factory()->create(['name' => 'Before']);
        $heavy = User::factory()->count(24)->create();
        $target = User::factory()->create(['name' => 'Must survive']);
        $directory = sys_get_temp_dir().'/e6-nested-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $worker = null;
        $monitor = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $attempts = $caught = $rejected = $compensations = 0;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($a, $heavy, $target, $directory, $monitor, $catchInside, &$worker, &$attempts, &$caught, &$rejected, &$compensations): void {
                $attempts++;
                DB::table('users')->where('id', $a->id)->update(['name' => 'Victim partial']);
                DB::afterRollBack(function () use (&$compensations): void {
                    $compensations++;
                });
                $worker = new Process([PHP_BINARY, base_path('tests/Support/CompetitionNestedWorker.php'), json_encode([
                    'heavy' => $heavy->modelKeys(), 'wait' => $a->id, 'directory' => $directory,
                ], JSON_THROW_ON_ERROR)], base_path());
                $worker->setTimeout(20);
                $worker->start();
                $deadline = hrtime(true) + 10_000_000_000;
                do {
                    if (is_file($directory.'/connection')) {
                        $requester = (int) file_get_contents($directory.'/connection');
                        $wait = $monitor->prepare('SELECT COUNT(*) FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
                        $wait->execute([$requester, $tx->connectionId]);
                        if ((int) $wait->fetchColumn() > 0) {
                            break;
                        }
                    }
                    $this->assertTrue($worker->isRunning(), $worker->getErrorOutput());
                    usleep(100000);
                } while (hrtime(true) < $deadline);
                $this->assertLessThan($deadline, hrtime(true), 'Actual InnoDB wait required before closing the cycle.');
                $pdo = DB::connection()->getPdo();
                $deadlock = fn () => DB::table('users')->where('id', $heavy->first()->id)->update(['name' => 'Never']);
                $observe = function (Throwable $exception) use ($pdo, $target, $tx, $catchInside, &$caught, &$rejected): void {
                    $caught++;
                    $this->rejectContinuation($target->id, $rejected);
                    $reportedBefore = $pdo->inTransaction();
                    // MariaDB/PDO can retain SERVER_STATUS_IN_TRANS after 1213.
                    // Read-only raw diagnostic refreshes it; application queries stay poisoned.
                    $serverActive = (int) $pdo->query('SELECT @@in_transaction')->fetchColumn();
                    $this->assertSame(0, $serverActive);
                    fwrite(STDERR, "\nE6 C1.0 REAL nested deadlock: ".json_encode([
                        'catch' => $catchInside ? 'inside' : 'outside', 'class' => $exception::class,
                        'level' => DB::transactionLevel(), 'pdo_before_diagnostic' => $reportedBefore,
                        'server_in_transaction' => $serverActive, 'pdo_after_diagnostic' => $pdo->inTransaction(),
                    ], JSON_THROW_ON_ERROR)."\n");
                    try {
                        $tx->assertActive();
                        $this->fail('Invalid root accepted');
                    } catch (LogicException) {
                        $this->addToAssertionCount(1);
                    }
                };
                try {
                    DB::transaction(function () use ($deadlock, $observe, $catchInside): void {
                        if ($catchInside) {
                            try {
                                $deadlock();
                            } catch (Throwable $exception) {
                                $observe($exception);
                            }
                        } else {
                            $deadlock();
                        }
                    }, 9);
                } catch (Throwable $exception) {
                    if (! $catchInside) {
                        $observe($exception);
                    } else {
                        throw $exception;
                    }
                }
                // Even swallowing the continuation rejection cannot make run() commit.
            });
            $this->fail('Invalidated root committed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame(1213, $exception->databaseError);
            $this->assertSame('rolled_back', $exception->outcome);
        } finally {
            if ($worker !== null) {
                $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
                fwrite(STDERR, $worker->getOutput());
            }
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $caught);
        $this->assertSame(1, $rejected);
        $this->assertSame(1, $compensations);
        $this->assertSame('Other survivor', $a->fresh()->name);
        $this->assertNotNull($target->fresh());
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function catchLocations(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('sqlFailures')]
    public function test_real_nested_sql_failure_poison_is_sticky_even_when_caught(string $kind, bool $catchInside): void
    {
        $a = User::factory()->create(['name' => 'Before']);
        $b = User::factory()->create();
        $target = User::factory()->create();
        $blocker = DB::build(config('database.connections.mariadb'));
        $blocker->beginTransaction();
        $blocker->table('users')->where('id', $b->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout=1');
        $attempts = $rejected = 0;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($a, $b, $target, $kind, $catchInside, &$attempts, &$rejected): void {
                DB::table('users')->where('id', $a->id)->update(['name' => 'Root partial']);
                $sql = function () use ($a, $b, $kind, &$attempts): void {
                    $attempts++;
                    DB::table('users')->where('id', $a->id)->update(['name' => 'Nested partial']);
                    $kind === 'timeout'
                        ? DB::table('users')->where('id', $b->id)->update(['name' => 'Never'])
                        : DB::statement('UPDATE users SET e6_missing_column=1');
                };
                $caught = function () use ($target, &$rejected): void {
                    $this->rejectContinuation($target->id, $rejected);
                };
                try {
                    DB::transaction(function () use ($sql, $caught, $catchInside): void {
                        if ($catchInside) {
                            try {
                                $sql();
                            } catch (Throwable) {
                                $caught();
                            }
                        } else {
                            $sql();
                        }
                    }, 7);
                } catch (Throwable $exception) {
                    if ($catchInside) {
                        throw $exception;
                    }
                    $caught();
                }
            });
            $this->fail('Caught SQL failure committed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame($kind === 'timeout' ? 1205 : 1054, $exception->databaseError);
            $this->assertSame('rolled_back', $exception->outcome);
        } finally {
            $blocker->rollBack();
            $blocker->disconnect();
            DB::statement('SET SESSION innodb_lock_wait_timeout=50');
        }
        $this->assertSame(1, $attempts);
        $this->assertSame(1, $rejected);
        $this->assertSame('Before', $a->fresh()->name);
        $this->assertNotNull($target->fresh());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    public static function sqlFailures(): array
    {
        return [['timeout', true], ['timeout', false], ['unexpected', true], ['unexpected', false]];
    }

    private function rejectContinuation(int $id, int &$rejected): void
    {
        try {
            DB::table('users')->where('id', $id)->delete();
            $this->fail('Destructive continuation executed');
        } catch (LogicException) {
            $rejected++;
        }
    }
}
