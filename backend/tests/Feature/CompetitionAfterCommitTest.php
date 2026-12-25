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
use App\Services\Media\StoredResponsiveSet;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class CompetitionAfterCommitTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    #[DataProvider('outcomes')]
    public function test_laravel_and_media_share_the_active_unit_and_only_publish_after_ack(string $outcome): void
    {
        config(['media.disk' => 'media_local', 'queue.connections.e6_after_commit' => ['driver' => 'sync', 'after_commit' => true]]);
        Storage::fake('media_local');
        $probe = new CompetitionAfterCommitProbe;
        app()->instance(CompetitionAfterCommitProbe::class, $probe);
        // Resolve framework components before entering: their real resolvers must see the unit.
        app('queue')->connection('e6_after_commit');
        Event::listen(CompetitionAfterCommitEvent::class, CompetitionAfterCommitListener::class);
        $old = $this->stored();
        $new = $this->stored();
        $user = User::factory()->create(['profile_photo_path' => $old->masterKey]);
        $real = app(ResponsiveMediaStorage::class);
        $deleted = [];
        $storage = Mockery::mock($real)->makePartial();
        $storage->shouldReceive('deleteSet')->andReturnUsing(function ($key, $profile) use ($real, &$deleted): void {
            $deleted[] = $key;
            $real->deleteSet($key, $profile);
        });
        app()->instance(ResponsiveMediaStorage::class, $storage);
        $originalManager = app('db.transactions');
        $originalDispatcher = DB::connection()->getEventDispatcher();
        if ($outcome === 'uncertain') {
            $faultDispatcher = clone $originalDispatcher;
            $faultDispatcher->listen(TransactionCommitting::class, function ($event): void {
                $event->connection->getPdo()->commit();
                throw new RuntimeException('injected missing COMMIT acknowledgement');
            });
            DB::connection()->setEventDispatcher($faultDispatcher);
        }
        try {
            app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($outcome, $probe, $user, $old, $new, &$deleted): void {
                $this->assertNotEmpty(app('db.transactions')->getPendingTransactions());
                $this->assertSame($tx->connection->getName(), app('db.transactions')->getPendingTransactions()->last()->connection);
                DB::afterCommit(fn () => $probe->record('db'));
                Bus::dispatch((new CompetitionAfterCommitJob)->onConnection('e6_after_commit'));
                Event::dispatch(new CompetitionAfterCommitEvent);
                $this->assertSame([], $probe->calls);
                app(ResponsiveMediaLifecycle::class)->mutate($new, function ($obsolete) use ($user, $old, $new, $outcome): void {
                    $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                    $obsolete($old->masterKey, ResponsiveImageProfile::Avatar);
                    $locked->forceFill(['profile_photo_path' => $new->masterKey])->save();
                    if ($outcome === 'media_failure') {
                        throw new RuntimeException('media mutation failed');
                    }
                });
                $this->assertSame([], $probe->calls);
                $this->assertSame([], $deleted);
                $this->assertSet($old, true);
                $this->assertSet($new, true);
                if ($outcome === 'rollback' || $outcome === 'rollback_callback_failure') {
                    if ($outcome === 'rollback_callback_failure') {
                        DB::afterRollBack(fn () => throw new RuntimeException('rollback observer failed'));
                    }
                    throw new RuntimeException('failure after callback registration');
                }
            });
            $this->assertSame('commit', $outcome);
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertContains($outcome, ['uncertain', 'rollback_callback_failure']);
            $this->assertSame($outcome === 'uncertain' ? 'commit_uncertain' : 'rolled_back', $exception->outcome);
            if ($outcome === 'rollback_callback_failure') {
                $this->assertSame('failure after callback registration', $exception->getPrevious()->getMessage());
                $this->assertSame('rollback observer failed', $exception->compensationFailures[0]['exception']->getMessage());
                $this->assertNull($exception->rollbackFailure);
            }
        } catch (RuntimeException $exception) {
            $this->assertContains($outcome, ['rollback', 'media_failure', 'rollback_callback_failure']);
            $this->assertSame($outcome === 'media_failure' ? 'media mutation failed' : 'failure after callback registration', $exception->getMessage());
        } finally {
            DB::connection()->setEventDispatcher($originalDispatcher);
        }
        $this->assertSame($originalManager, app('db.transactions'));
        $this->assertCount(0, $originalManager->getPendingTransactions());
        $this->assertCount(0, $originalManager->getCommittedTransactions());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($outcome === 'commit' ? ['db', 'job', 'listener'] : [], array_column($probe->calls, 'kind'));
        foreach ($probe->calls as $call) {
            $this->assertSame(0, $call['level']);
            $this->assertFalse($call['physical_transaction']);
        }
        $persisted = in_array($outcome, ['commit', 'uncertain'], true);
        $this->assertSame($persisted ? $new->masterKey : $old->masterKey, $user->fresh()->profile_photo_path);
        $this->assertSet($old, $outcome !== 'commit');
        $this->assertSet($new, $persisted);
        $this->assertSame(match ($outcome) {
            'commit' => [$old->masterKey], 'uncertain' => [], default => [$new->masterKey],
        }, $deleted);
        $outside = [];
        DB::transaction(function () use (&$outside): void {
            DB::afterCommit(function () use (&$outside): void {
                $outside[] = 'later';
            });
        });
        $this->assertSame(['later'], $outside);
    }

    public static function outcomes(): array
    {
        return [['commit'], ['rollback'], ['media_failure'], ['uncertain'], ['rollback_callback_failure']];
    }

    public function test_callback_opening_another_transaction_cannot_hide_the_original_commit_ack(): void
    {
        $user = User::factory()->create(['name' => 'Original']);
        $manager = app('db.transactions');
        $calls = 0;
        $compensations = 0;
        try {
            app(CompetitionDestructiveTransaction::class)->run(function () use ($user, &$calls, &$compensations): void {
                DB::table('users')->where('id', $user->id)->update(['name' => 'Durable']);
                DB::afterCommit(function () use ($user, &$calls, &$compensations): void {
                    $calls++;
                    DB::beginTransaction();
                    DB::afterRollBack(function () use (&$compensations): void {
                        $compensations++;
                    });
                    DB::table('users')->where('id', $user->id)->update(['name' => 'Callback partial']);
                    throw new RuntimeException('callback failed after opening a transaction');
                });
            });
            $this->fail('Expected post-commit failure.');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('committed', $exception->outcome);
            $this->assertSame('callback failed after opening a transaction', $exception->getPrevious()->getMessage());
        }
        $this->assertSame(1, $calls);
        $this->assertSame(1, $compensations);
        $this->assertSame('Durable', $user->fresh()->name);
        $this->assertSame($manager, app('db.transactions'));
        $this->assertCount(0, $manager->getPendingTransactions());
        $this->assertCount(0, $manager->getCommittedTransactions());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    public function test_other_connection_records_and_callbacks_are_preserved_and_not_consumed_by_the_unit(): void
    {
        $manager = app('db.transactions');
        $other = DB::build(config('database.connections.mariadb'));
        $other->beginTransaction();
        $calls = [];
        $other->afterCommit(function () use (&$calls): void {
            $calls[] = 'other';
        });
        $records = $manager->getPendingTransactions()->all();
        try {
            app(CompetitionDestructiveTransaction::class)->run(function () use ($manager, &$calls): void {
                $this->assertNotSame($manager, app('db.transactions'));
                DB::afterCommit(function () use (&$calls): void {
                    $calls[] = 'unit';
                });
                $this->assertSame([], $calls);
            });
            $this->assertSame($manager, app('db.transactions'));
            $this->assertSame($records, $manager->getPendingTransactions()->all());
            $this->assertSame(['unit'], $calls);
            $other->commit();
            $this->assertSame(['unit', 'other'], $calls);
        } finally {
            if ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            $other->disconnect();
        }
    }

    private function stored(): StoredResponsiveSet
    {
        return app(ResponsiveMediaStorage::class)->store(app(ResponsiveImagePreparer::class)->prepare(
            UploadedFile::fake()->image('e6.png', 800, 400), ResponsiveImageProfile::Avatar, ImagePreparationPolicy::Photo,
        ));
    }

    private function assertSet(StoredResponsiveSet $set, bool $exists): void
    {
        foreach ([$set->masterKey, $set->manifestKey, ...array_column($set->manifest->variants, 'key')] as $key) {
            $this->assertSame($exists, Storage::disk('media_local')->exists($key), $key);
        }
    }
}

class CompetitionAfterCommitProbe
{
    public array $calls = [];

    public function record(string $kind): void
    {
        $this->calls[] = ['kind' => $kind, 'level' => DB::transactionLevel(), 'physical_transaction' => DB::connection()->getPdo()->inTransaction()];
    }
}

class CompetitionAfterCommitJob implements ShouldQueue
{
    use Queueable;

    public function handle(CompetitionAfterCommitProbe $probe): void
    {
        $probe->record('job');
    }
}

class CompetitionAfterCommitEvent {}

class CompetitionAfterCommitListener implements ShouldHandleEventsAfterCommit
{
    public function __construct(private readonly CompetitionAfterCommitProbe $probe) {}

    public function handle(CompetitionAfterCommitEvent $event): void
    {
        $this->probe->record('listener');
    }
}
