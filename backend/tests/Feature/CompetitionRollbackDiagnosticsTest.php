<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\Media\ImagePreparationPolicy;
use App\Services\Media\ResponsiveImagePreparer;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaLifecycle;
use App\Services\Media\ResponsiveMediaStorage;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;
use Throwable;

class CompetitionRollbackDiagnosticsTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    #[DataProvider('compensations')]
    public function test_root_compensation_diagnostics_do_not_change_database_outcome(array $failing, bool $sql): void
    {
        Storage::fake('local');
        foreach (range(0, 2) as $index) {
            Storage::disk('local')->put('compensation-'.$index, 'retained until compensation');
        }
        $observer = $this->observer();
        $user = User::factory()->create(['name' => 'Before']);
        $original = new RuntimeException('operation failed', previous: new LogicException('original cause'));
        $errors = [new RuntimeException('storage compensation 0'), new RuntimeException('storage compensation 1'), new RuntimeException('storage compensation 2')];
        $order = [];
        $calls = $commits = 0;
        $manager = null;
        $root = app(CompetitionDestructiveTransaction::class);
        try {
            $root->run(function () use ($user, $sql, $failing, $errors, &$original, &$order, &$calls, &$commits, &$manager): void {
                $calls++;
                $manager = app('db.transactions');
                DB::table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                DB::afterCommit(function () use (&$commits): void {
                    $commits++;
                });
                foreach (range(0, 2) as $index) {
                    DB::afterRollBack(function () use ($index, $failing, $errors, &$order): void {
                        $order[] = $index;
                        if (in_array($index, $failing, true)) {
                            throw $errors[$index];
                        }
                        Storage::disk('local')->delete('compensation-'.$index);
                    });
                }
                if ($sql) {
                    try {
                        DB::statement('UPDATE users SET b0_missing_column=1');
                    } catch (Throwable $exception) {
                        $original = $exception;
                    }
                }
                throw $original;
            });
            $this->fail('Operation error disappeared');
        } catch (Throwable $exception) {
            if ($failing !== [] || $sql) {
                $this->assertInstanceOf(CompetitionTransactionFailureException::class, $exception);
                $this->assertSame('rolled_back', $exception->outcome);
                $this->assertSame($sql ? 1054 : null, $exception->databaseError);
                $this->assertSame($sql ? 'e6_connection' : null, $exception->databaseErrorSource);
                $this->assertNull($exception->rollbackFailure);
                $this->assertSame([], $exception->cleanupFailures);
                $this->assertSame($failing, array_column($exception->compensationFailures, 'callback'));
                foreach ($exception->compensationFailures as $diagnostic) {
                    $this->assertSame('mariadb', $diagnostic['connection']);
                    $this->assertSame(1, $diagnostic['level']);
                    $this->assertSame($errors[$diagnostic['callback']], $diagnostic['exception']);
                }
                $this->assertCause($original, $exception);
                $this->assertCause($original->getPrevious(), $exception);
            } else {
                $this->assertSame($original, $exception);
            }
        }
        $this->assertSame('Before', $this->nameFrom($observer, $user->id));
        $this->assertSame([0, 1, 2], $order);
        $this->assertSame(1, $calls);
        $this->assertSame(0, $commits);
        foreach (range(0, 2) as $index) {
            $this->assertSame(in_array($index, $failing, true), Storage::disk('local')->exists('compensation-'.$index));
        }
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
        $root->run(fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Next unit']));
        $this->assertSame('Next unit', $this->nameFrom($observer, $user->id));
        $this->assertSame([0, 1, 2], $order, 'No transaction or compensation replay');
    }

    public static function compensations(): array
    {
        return [[[], false], [[0], false], [[0, 2], false], [[], true], [[0], true], [[0, 2], true]];
    }

    public function test_nested_compensation_failure_preserves_original_application_cause_and_order(): void
    {
        $observer = $this->observer();
        $user = User::factory()->create(['name' => 'Before']);
        $original = new RuntimeException('ordinary nested failure', previous: new LogicException('application cause'));
        $errors = [new RuntimeException('child compensation 0'), new RuntimeException('child compensation 1')];
        $rootError = new RuntimeException('root compensation also failed');
        $order = [];
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $original, $errors, $rootError, &$order): void {
                $pdo = $tx->connection->getPdo();
                DB::table('users')->where('id', $user->id)->update(['name' => 'Root partial']);
                DB::afterRollBack(function () use ($rootError, &$order): void {
                    $order[] = 'root';
                    throw $rootError;
                });
                try {
                    DB::transaction(function () use ($user, $original, $errors, &$order): void {
                        DB::table('users')->where('id', $user->id)->update(['name' => 'Nested partial']);
                        foreach ($errors as $index => $error) {
                            DB::afterRollBack(function () use ($index, $error, &$order): void {
                                $order[] = 'child'.$index;
                                throw $error;
                            });
                        }
                        throw $original;
                    });
                } catch (Throwable $propagated) {
                    $this->assertSame($errors[0], $propagated, 'Preserve Laravel propagation until the E6 root');
                    $this->assertSame($original, $tx->connection->compensatedOperationFailure());
                    // Harness-only raw read: savepoint rollback succeeded before compensation failed.
                    $this->assertSame('Root partial', $pdo->query('SELECT name FROM users WHERE id='.(int) $user->id)->fetchColumn());
                }
            });
            $this->fail('Poisoned root committed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertCause($original, $exception);
            $this->assertCause($original->getPrevious(), $exception);
            $this->assertSame([...$errors, $rootError], array_column($exception->compensationFailures, 'exception'));
            $this->assertSame([2, 2, 1], array_column($exception->compensationFailures, 'level'));
            $this->assertSame([0, 1, 0], array_column($exception->compensationFailures, 'callback'), 'Repeated indices across levels must not overwrite diagnostics');
            $this->assertNull($exception->rollbackFailure);
        }
        $this->assertSame(['child0', 'child1', 'root'], $order);
        $this->assertSame('Before', $this->nameFrom($observer, $user->id));
    }

    #[DataProvider('mediaCompensations')]
    public function test_real_media_lifecycle_rollback_has_separate_storage_diagnostics(bool $failStorage): void
    {
        config(['media.disk' => 'media_local']);
        Storage::fake('media_local');
        $observer = $this->observer();
        $real = app(ResponsiveMediaStorage::class);
        $new = $real->store(app(ResponsiveImagePreparer::class)->prepare(
            UploadedFile::fake()->image('b0.png', 400, 200), ResponsiveImageProfile::Avatar, ImagePreparationPolicy::Photo,
        ));
        $storageError = new RuntimeException('injected media service compensation failure');
        $calls = 0;
        $storage = Mockery::mock($real)->makePartial();
        $storage->shouldReceive('deleteSet')->andReturnUsing(function ($key, $profile) use ($real, $failStorage, $storageError, &$calls): void {
            $calls++;
            if ($failStorage) {
                throw $storageError;
            }
            $real->deleteSet($key, $profile);
        });
        app()->instance(ResponsiveMediaStorage::class, $storage);
        $user = User::factory()->create(['profile_photo_path' => null]);
        $original = new RuntimeException('fail after media mutation');
        try {
            app(CompetitionDestructiveTransaction::class)->run(function () use ($user, $new, $original): void {
                app(ResponsiveMediaLifecycle::class)->mutate($new, function () use ($user, $new): void {
                    DB::table('users')->where('id', $user->id)->update(['profile_photo_path' => $new->masterKey]);
                });
                throw $original;
            });
            $this->fail('Expected failure');
        } catch (Throwable $exception) {
            if ($failStorage) {
                $this->assertInstanceOf(CompetitionTransactionFailureException::class, $exception);
                $this->assertSame('rolled_back', $exception->outcome);
                $this->assertNull($exception->rollbackFailure);
                $this->assertSame([$storageError], array_column($exception->compensationFailures, 'exception'));
                $this->assertCause($original, $exception);
            } else {
                $this->assertSame($original, $exception);
            }
        }
        $read = $observer->prepare('SELECT profile_photo_path FROM users WHERE id=?');
        $read->execute([$user->id]);
        $this->assertNull($read->fetchColumn(), 'MariaDB observation is independent of Storage fake');
        foreach ([$new->masterKey, $new->manifestKey, ...array_column($new->manifest->variants, 'key')] as $key) {
            $this->assertSame($failStorage, Storage::disk('media_local')->exists($key));
        }
        app(CompetitionDestructiveTransaction::class)->run(fn () => null);
        $this->assertSame(1, $calls);
    }

    public static function mediaCompensations(): array
    {
        return [[false], [true]];
    }

    public function test_compensation_of_failed_post_commit_work_keeps_original_commit_ack(): void
    {
        $observer = $this->observer();
        $user = User::factory()->create(['name' => 'Before']);
        $callbackError = new RuntimeException('post-commit work failed');
        $compensationError = new RuntimeException('post-commit work compensation failed');
        $calls = 0;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function () use ($user, $callbackError, $compensationError, &$calls): void {
                DB::table('users')->where('id', $user->id)->update(['name' => 'Durable']);
                DB::afterCommit(function () use ($user, $callbackError, $compensationError, &$calls): void {
                    DB::beginTransaction();
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Callback partial']);
                    DB::afterRollBack(function () use ($compensationError, &$calls): void {
                        $calls++;
                        throw $compensationError;
                    });
                    throw $callbackError;
                });
            });
            $this->fail('Expected post-commit error');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('committed', $exception->outcome);
            $this->assertCause($callbackError, $exception);
            $this->assertSame([$compensationError], array_column($exception->compensationFailures, 'exception'));
            $this->assertNull($exception->rollbackFailure);
        }
        $this->assertSame('Durable', $this->nameFrom($observer, $user->id));
        $this->assertSame(1, $calls);
    }

    private function assertCause(Throwable $cause, Throwable $exception): void
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current === $cause) {
                $this->addToAssertionCount(1);

                return;
            }
        }
        $this->fail('Original causal exception was lost');
    }

    private function observer(): PDO
    {
        return new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
    }

    private function nameFrom(PDO $observer, int $id): string
    {
        $read = $observer->prepare('SELECT name FROM users WHERE id=?');
        $read->execute([$id]);

        return $read->fetchColumn();
    }
}
