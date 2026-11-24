<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\NewsArticle;
use App\Models\Season;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\Media\ResponsiveMediaStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAncestorDeletionFixtures;
use Tests\Support\AncestorDeletionFaultPdo;
use Tests\TestCase;

class AncestorDeletionBoundaryTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAncestorDeletionFixtures;
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        config(['media.disk' => 'media_local']);
        Storage::fake('media_local');
    }

    public static function faults(): array
    {
        $cases = [];
        foreach (['championship', 'season'] as $kind) {
            foreach (['ambient' => 'not_started', 'begin-before' => 'rollback_unconfirmed', 'begin-after' => 'rolled_back',
                'after-delete' => 'rolled_back', 'rollback-failed' => 'rollback_unconfirmed', 'lost-ack' => 'commit_uncertain',
                'cleanup-after-ack' => 'committed'] as $fault => $outcome) {
                $cases[] = [$kind, $fault, $outcome];
            }
        }

        return $cases;
    }

    #[DataProvider('faults')]
    public function test_real_delete_preserves_all_five_outcomes_and_never_replays(string $kind, string $fault, string $outcome): void
    {
        $f = $this->ancestorFixture($kind);
        $key = $this->ancestorCover($f['root']);
        $before = $this->ancestorSnapshot();
        $observer = $this->ancestorObserver();
        $pdo = new AncestorDeletionFaultPdo;
        $failure = static fn () => throw new RuntimeException('controlled private fault');
        match ($fault) {
            'begin-before' => $pdo->beforeBegin = $failure,
            'begin-after' => $pdo->afterBegin = $failure,
            'after-delete', 'rollback-failed' => $pdo->afterDelete = $failure,
            'lost-ack' => $pdo->afterCommit = $failure,
            default => null,
        };
        if ($fault === 'rollback-failed') {
            $pdo->beforeRollback = $failure;
        }
        $storage = app(ResponsiveMediaStorage::class);
        $cleanup = Mockery::mock($storage)->makePartial();
        $cleanups = 0;
        if ($fault === 'cleanup-after-ack') {
            $cleanup->shouldReceive('deleteSet')->once()->andReturnUsing(function () use (&$cleanups, $observer, $f, $failure): void {
                $cleanups++;
                $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM '.$f['root']->getTable().' WHERE id='.$f['root']->id)->fetchColumn());
                $failure();
            });
        } else {
            $cleanup->shouldNotReceive('deleteSet');
        }
        app()->instance(ResponsiveMediaStorage::class, $cleanup);
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        if ($fault === 'ambient') {
            DB::beginTransaction();
        }
        try {
            $this->deleteAncestor($f['root']);
            $this->fail('Expected controlled failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame($outcome, $exception->outcome);
            $this->assertSame($fault === 'rollback-failed', $exception->rollbackFailure !== null);
            if ($fault === 'ambient') {
                $this->assertSame(1, DB::transactionLevel());
                $this->assertTrue($pdo->inTransaction());
            }
            $deleted = in_array($fault, ['lost-ack', 'cleanup-after-ack'], true);
            $this->assertSame($deleted ? 0 : 1, (int) $observer->query('SELECT COUNT(*) FROM '.$f['root']->getTable().' WHERE id='.$f['root']->id)->fetchColumn());
            if (! $deleted) {
                $this->assertSame($before, $this->ancestorSnapshot($observer));
            }
            Storage::disk('media_local')->assertExists($key);
            fwrite(STDERR, "\nC1.2-B controlled fault {$kind}/{$fault}: {$outcome}; observed_deleted=".(int) $deleted."; cleanup_calls={$cleanups}.\n");
        } finally {
            $pdo->beforeRollback = null;
            if ($fault === 'ambient') {
                DB::rollBack();
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertLessThanOrEqual(1, $pdo->deletes);
        $this->assertLessThanOrEqual(1, $pdo->commits);
    }

    public static function modelEvents(): array
    {
        $cases = [];
        foreach ([Championship::class, Season::class] as $model) {
            foreach (['retrieved', 'deleting', 'deleted', 'booting', 'booted'] as $event) {
                $cases[] = [$model, $event];
            }
        }
        $cases[] = [Category::class, 'booted'];
        $cases[] = [CategoryOfficialResult::class, 'booting'];

        return $cases;
    }

    #[DataProvider('modelEvents')]
    public function test_unsupported_events_are_rejected_before_root_or_callback(string $model, string $event): void
    {
        $f = $this->ancestorFixture($model === Season::class ? 'season' : 'championship');
        $dispatcher = Model::getEventDispatcher();
        $copy = clone $dispatcher;
        $calls = 0;
        $copy->listen("eloquent.{$event}: {$model}", static function () use (&$calls): void {
            $calls++;
        });
        Model::setEventDispatcher($copy);
        $pdo = new AncestorDeletionFaultPdo;
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            $this->deleteAncestor($f['root']);
            $this->fail('Unsupported hook must be rejected');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('not_started', $exception->outcome);
            $this->assertSame(0, $pdo->begins);
            $this->assertSame(0, $pdo->deletes);
            $this->assertSame(0, $calls);
        } finally {
            Model::setEventDispatcher($dispatcher);
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertModelExists($f['root']);
    }

    public function test_stored_boot_callbacks_are_rejected_without_execution(): void
    {
        $root = Season::factory()->create();
        $callbacks = (static fn () => static::$bootedCallbacks)->bindTo(null, Model::class)();
        $calls = 0;
        (static function ($callback): void {
            static::$bootedCallbacks[Category::class][] = $callback;
        })->bindTo(null, Model::class)(static function () use (&$calls): void {
            $calls++;
        });
        try {
            $this->deleteAncestor($root);
            $this->fail('Stored boot callback must be rejected');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('not_started', $exception->outcome);
            $this->assertSame(0, $calls);
        } finally {
            (static function ($original): void {
                static::$bootedCallbacks = $original;
            })->bindTo(null, Model::class)($callbacks);
        }
    }

    public static function owners(): array
    {
        return [['season'], ['championship'], ['category'], ['avatar'], ['news'], ['sponsor']];
    }

    #[DataProvider('owners')]
    public function test_surviving_managed_owners_retain_shared_keys(string $domain): void
    {
        $f = $this->ancestorFixture('season');
        $shared = $this->ancestorCover($f['root']);
        $this->ancestorCover($f['category'], $shared);
        $unique = $this->ancestorCover($f['sibling']);
        $owner = match ($domain) {
            'season' => Season::factory()->create(['image_path' => $shared]),
            'championship' => Championship::factory()->create(['image_path' => $shared]),
            'category' => Category::factory()->create(['image_path' => $shared]),
            'avatar' => User::factory()->create(['profile_photo_path' => $shared]),
            'news' => NewsArticle::factory()->create(['image_key' => $shared]),
            'sponsor' => Sponsor::factory()->create(['logo_key' => $shared]),
        };
        if ($domain === 'news') {
            $owner->delete(); // A soft-deleted owner still retains its reference.
        }
        Log::spy();
        $this->deleteAncestor($f['root']);
        Storage::disk('media_local')->assertExists($shared);
        Storage::disk('media_local')->assertMissing($unique);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'E6 ancestor deletion retained shared media.'
            && $context['key_sha256'] === hash('sha256', $shared) && $context['surviving_domain'] === $domain)->once();
    }

    public function test_duplicate_keys_inside_deleted_scope_cleanup_once_only_after_ack(): void
    {
        $f = $this->ancestorFixture('season');
        $key = $this->ancestorCover($f['root']);
        foreach ([$f['first'], $f['championship'], $f['category'], $f['sibling']] as $entity) {
            $this->ancestorCover($entity, $key);
        }
        $observer = $this->ancestorObserver();
        $real = app(ResponsiveMediaStorage::class);
        $storage = Mockery::mock($real)->makePartial();
        $storage->shouldReceive('deleteSet')->once()->withArgs(fn ($actual) => $actual === $key)
            ->andReturnUsing(function ($key, $profile) use ($observer, $f, $real): void {
                $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM seasons WHERE id='.$f['root']->id)->fetchColumn());
                $real->deleteSet($key, $profile);
            });
        app()->instance(ResponsiveMediaStorage::class, $storage);
        $this->deleteAncestor($f['root']);
        Storage::disk('media_local')->assertMissing($key);
    }

    public function test_ownership_sql_failure_poisoning_aborts_the_entire_delete(): void
    {
        $f = $this->ancestorFixture('season');
        $key = $this->ancestorCover($f['root']);
        $before = $this->ancestorSnapshot();
        $pdo = new AncestorDeletionFaultPdo;
        $pdo->afterStatement = static function ($sql, $pinned): void {
            if (str_contains($sql, 'from `users`') && str_contains($sql, '`profile_photo_path`')) {
                $pinned->exec("SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=1644, MESSAGE_TEXT='controlled ownership SQL failure'");
            }
        };
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            $this->deleteAncestor($f['root']);
            $this->fail('Ownership SQL failure cannot be swallowed');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rolled_back', $exception->outcome);
            $this->assertSame(1644, $exception->databaseError);
            $this->assertSame('e6_connection', $exception->databaseErrorSource);
            $this->assertSame(0, $pdo->deletes);
            $this->assertSame(0, $pdo->commits);
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertSame($before, $this->ancestorSnapshot());
        Storage::disk('media_local')->assertExists($key);
    }
}
