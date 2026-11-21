<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionConnection;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\Media\ImagePreparationPolicy;
use App\Services\Media\ResponsiveImagePreparer;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaLifecycle;
use App\Services\Media\ResponsiveMediaStorage;
use App\Services\Media\StoredResponsiveSet;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitionRootBoundaryTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_coordinator_commit_preserves_real_nested_commits_and_savepoint_rollbacks(): void
    {
        $version = DB::selectOne('SELECT VERSION() version')->version;
        $this->assertStringStartsWith('11.4.', $version);
        fwrite(STDERR, "\nM-C1 real MariaDB version=$version\n");
        $user = User::factory()->create(['name' => 'Before']);
        $observer = DB::build(config('database.connections.mariadb'));
        $pdo = DB::connection()->getPdo();
        $callbacks = [];
        $rootRollbacks = $childRollbacks = 0;
        try {
            $result = app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $observer, $pdo, &$callbacks, &$rootRollbacks, &$childRollbacks): string {
                DB::afterRollBack(function () use (&$rootRollbacks): void {
                    $rootRollbacks++;
                });
                DB::afterCommit(function () use ($pdo, &$callbacks): void {
                    $this->assertFalse($pdo->inTransaction());
                    $callbacks[] = 'root';
                });
                DB::transaction(function () use ($user, &$callbacks): void {
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Nested']);
                    DB::afterCommit(function () use (&$callbacks): void {
                        $callbacks[] = 'nested';
                    });
                }, 4);
                // Explicit child boundaries remain valid when they retain level 1.
                DB::beginTransaction();
                DB::table('users')->where('id', $user->id)->update(['name' => 'Child committed']);
                DB::commit();
                foreach ([null, 1] as $target) {
                    DB::beginTransaction();
                    DB::afterRollBack(function () use (&$childRollbacks): void {
                        $childRollbacks++;
                    });
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Discard child']);
                    $target === null ? DB::rollBack() : DB::rollBack($target);
                    $this->assertSame(1, DB::transactionLevel());
                    $this->assertSame('Child committed', DB::table('users')->where('id', $user->id)->value('name'));
                }
                $this->assertSame('Before', $observer->table('users')->where('id', $user->id)->value('name'));
                $this->assertSame([], $callbacks);
                $this->assertSame($pdo, DB::connection()->getPdo());
                $tx->assertActive();

                return 'coordinator result';
            });
            $this->assertSame('coordinator result', $result);
            $this->assertSame('Child committed', $user->fresh()->name);
            $this->assertSame('Child committed', $observer->table('users')->where('id', $user->id)->value('name'));
            $this->assertSame(['nested', 'root'], $callbacks);
            $this->assertSame(0, $rootRollbacks);
            $this->assertSame(2, $childRollbacks);
        } finally {
            $observer->disconnect();
        }
    }

    #[DataProvider('boundaryAttempts')]
    public function test_premature_boundaries_are_rejected_before_pdo_and_cannot_be_caught_into_success(string $action, bool $swallow): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $observer = DB::build(config('database.connections.mariadb'));
        $owner = DB::connection();
        $pdo = $owner->getPdo();
        $originalDispatcher = $owner->getEventDispatcher();
        $dispatcher = clone $originalDispatcher;
        $committingEvents = $success = $rollback = $attempts = 0;
        $dispatcher->listen(TransactionCommitting::class, function () use (&$committingEvents): void {
            $committingEvents++;
        });
        $owner->setEventDispatcher($dispatcher);
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $observer, $pdo, $action, $swallow, &$success, &$rollback, &$attempts, &$committingEvents): void {
                $attempts++;
                DB::table('users')->where('id', $user->id)->update(['name' => 'Partial']);
                DB::afterCommit(function () use (&$success): void {
                    $success++;
                });
                DB::afterRollBack(function () use (&$rollback): void {
                    $rollback++;
                });
                if (str_starts_with($action, 'nested_rollback')) {
                    DB::beginTransaction();
                }
                $level = DB::transactionLevel();
                try {
                    $this->attempt($action, $tx->connection);
                    $this->fail('Premature boundary accepted');
                } catch (LogicException $exception) {
                    $this->assertSame($level, DB::transactionLevel());
                    // This read is only a test diagnostic on a still-active, healthy
                    // transaction, not the deadlock diagnostic discussed in LC-3.
                    $this->assertTrue($pdo->inTransaction());
                    $this->assertSame('Partial', $pdo->query('SELECT name FROM users WHERE id='.(int) $user->id)->fetchColumn());
                    $this->assertSame('Before', $observer->table('users')->where('id', $user->id)->value('name'));
                    $this->assertSame(0, $success);
                    $this->assertSame(0, $rollback);
                    $this->assertSame(0, $committingEvents);
                    if (! $swallow) {
                        throw $exception;
                    }
                }
                foreach ([
                    fn () => DB::table('users')->where('id', $user->id)->update(['name' => 'Continued']),
                    fn () => DB::commit(),
                ] as $continuation) {
                    try {
                        $continuation();
                        $this->fail('Invalidated unit continued');
                    } catch (LogicException) {
                        $this->addToAssertionCount(1);
                    }
                }
                // Returning normally must still fail the coordinator's final assertion.
            });
            $this->fail('Invalidated root returned success');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertNull($exception->databaseError);
        } finally {
            $owner->setEventDispatcher($originalDispatcher);
        }
        try {
            $this->assertSame(1, $attempts);
            $this->assertSame(0, $committingEvents);
            $this->assertSame(0, $success);
            $this->assertSame(1, $rollback);
            $this->assertSame('Before', $user->fresh()->name);
            $this->assertSame('Before', $observer->table('users')->where('id', $user->id)->value('name'));
            $this->assertSame(0, DB::transactionLevel());
            $this->assertFalse($pdo->inTransaction());
            $this->assertCount(0, app('db.transactions')->getPendingTransactions());
            $this->assertCount(0, app('db.transactions')->getCommittedTransactions());
            // The same process/PDO can run valid E6 units after the rejection.
            foreach (['Later one', 'Later two'] as $name) {
                app(CompetitionDestructiveTransaction::class)->run(function () use ($user, $name, &$success): void {
                    DB::table('users')->where('id', $user->id)->update(['name' => $name]);
                    DB::afterCommit(function () use (&$success): void {
                        $success++;
                    });
                });
                $this->assertSame($name, $observer->table('users')->where('id', $user->id)->value('name'));
                $this->assertSame($pdo, DB::connection()->getPdo());
            }
            $this->assertSame(2, $success);
            $this->assertSame(1, $rollback);
        } finally {
            $observer->disconnect();
        }
    }

    public static function boundaryAttempts(): array
    {
        $cases = [];
        foreach (['commit', 'rollback', 'rollback_zero', 'nested_rollback_zero', 'nested_rollback_string_zero', 'nested_rollback_false', 'inline_root_commit', 'forged_transition'] as $action) {
            foreach ([false, true] as $swallow) {
                $cases[$action.($swallow ? '_caught' : '_propagated')] = [$action, $swallow];
            }
        }

        return $cases;
    }

    #[DataProvider('mediaAttempts')]
    public function test_rejected_boundary_never_deletes_old_media_and_compensates_new_media_once(string $action): void
    {
        config(['media.disk' => 'media_local']);
        Storage::fake('media_local');
        $old = $this->stored();
        $new = $this->stored();
        $user = User::factory()->create(['profile_photo_path' => $old->masterKey]);
        $realStorage = app(ResponsiveMediaStorage::class);
        $deleted = [];
        $storage = Mockery::mock($realStorage)->makePartial();
        $storage->shouldReceive('deleteSet')->andReturnUsing(function ($key, $profile) use ($realStorage, &$deleted): void {
            $deleted[] = $key;
            $realStorage->deleteSet($key, $profile);
        });
        app()->instance(ResponsiveMediaStorage::class, $storage);
        $success = 0;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($user, $old, $new, $action, &$deleted, &$success): void {
                app(ResponsiveMediaLifecycle::class)->mutate($new, function ($obsolete) use ($user, $old, $new): void {
                    $obsolete($old->masterKey, ResponsiveImageProfile::Avatar);
                    $user->update(['profile_photo_path' => $new->masterKey]);
                });
                DB::afterCommit(function () use (&$success): void {
                    $success++;
                });
                if ($action === 'nested_rollback_zero') {
                    DB::beginTransaction();
                }
                try {
                    $this->attempt($action, $tx->connection);
                    $this->fail('Media boundary accepted');
                } catch (LogicException) {
                    $this->assertSame([], $deleted);
                    $this->assertSame(0, $success);
                    $this->assertStored($old, true);
                    $this->assertStored($new, true);
                }
            });
            $this->fail('Media unit returned success');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
        }
        $this->assertSame($old->masterKey, $user->fresh()->profile_photo_path);
        $this->assertSame([$new->masterKey], $deleted);
        $this->assertSame(0, $success);
        $this->assertStored($old, true);
        $this->assertStored($new, false);
    }

    public static function mediaAttempts(): array
    {
        return [['commit'], ['rollback'], ['nested_rollback_zero'], ['inline_root_commit']];
    }

    private function attempt(string $action, CompetitionConnection $connection): void
    {
        match ($action) {
            'commit' => DB::commit(),
            'rollback' => DB::rollBack(),
            'rollback_zero', 'nested_rollback_zero' => DB::rollBack(0),
            'nested_rollback_string_zero' => DB::rollBack('0'),
            'nested_rollback_false' => DB::rollBack(false),
            'inline_root_commit' => DB::transaction(fn () => DB::commit()),
            'forged_transition' => $connection->finishWork(new \stdClass),
        };
    }

    private function stored(): StoredResponsiveSet
    {
        return app(ResponsiveMediaStorage::class)->store(app(ResponsiveImagePreparer::class)->prepare(
            UploadedFile::fake()->image('mc1.png', 800, 400), ResponsiveImageProfile::Avatar, ImagePreparationPolicy::Photo,
        ));
    }

    private function assertStored(StoredResponsiveSet $set, bool $exists): void
    {
        foreach ([$set->masterKey, $set->manifestKey, ...array_column($set->manifest->variants, 'key')] as $key) {
            $this->assertSame($exists, Storage::disk('media_local')->exists($key), $key);
        }
    }
}
