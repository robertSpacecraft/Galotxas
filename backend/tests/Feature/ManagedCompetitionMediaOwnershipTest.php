<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\NewsArticle;
use App\Models\Season;
use App\Models\Sponsor;
use App\Models\User;
use App\Services\CategoryMutationService;
use App\Services\ChampionshipMutationService;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\Media\ImagePreparationPolicy;
use App\Services\Media\ManagedMediaOwners;
use App\Services\Media\ResponsiveImagePreparer;
use App\Services\Media\ResponsiveImageProfile;
use App\Services\Media\ResponsiveMediaStorage;
use App\Services\OfficialResultProtectedDeletionService;
use App\Services\SeasonService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\AncestorRaceState;
use Tests\Support\AncestorRaceTestCase;
use Tests\Support\CategoryDeletionFaultPdo;

/** Real MariaDB and local responsive objects; sequential proofs are not races. */
class ManagedCompetitionMediaOwnershipTest extends AncestorRaceTestCase
{
    private array $deletions = [];

    private array $warnings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $real = Storage::disk('e6_ancestor_race');
        $disk = Mockery::mock($real)->makePartial();
        $disk->shouldReceive('delete')->andReturnUsing(function ($key) use ($real) {
            $this->deletions[] = ['key' => $key, 'physical' => DB::connection()->getPdo()->inTransaction(),
                'level' => DB::transactionLevel()];

            return $real->delete($key);
        });
        Storage::set('e6_ancestor_race', $disk);
        Log::listen(function (MessageLogged $event): void {
            if (str_contains($event->message, 'retained shared media')) {
                $this->warnings[] = ['message' => $event->message, 'context' => $event->context];
            }
        });
        $this->evidence['classification'] = ['proof_type' => 'sequential MariaDB / real local storage'];
    }

    protected function tearDown(): void
    {
        $this->evidence['media_deletes'] = $this->deletions;
        $this->evidence['warnings'] = $this->warnings;
        parent::tearDown();
    }

    public static function owners(): array
    {
        return array_map(fn ($owner) => [$owner], ['avatar', 'news', 'deleted-news', 'sponsor', 'season', 'championship', 'category']);
    }

    public static function mutations(): array
    {
        $cases = [];
        foreach (['season', 'championship', 'category'] as $entity) {
            foreach ([false, true] as $remove) {
                foreach (self::owners() as [$owner]) {
                    $cases[$entity.'-'.($remove ? 'remove' : 'replace').'-'.$owner] = [$entity, $remove, $owner];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('mutations')]
    public function test_sequential_replacement_or_removal_preserves_every_managed_survivor(string $kind, bool $remove, string $domain): void
    {
        $entity = $this->entity($kind);
        $key = $this->storedCover($entity);
        $owner = $this->owner($domain, $key);
        $before = AncestorRaceState::files($this->directory.'/media');
        $pdo = new AncestorConcurrencyPdo;
        $this->withPdo($pdo, fn () => $this->mutate($entity, $remove));
        $this->assertSame($key, $this->ownerKey($owner));
        foreach (array_keys($before) as $object) {
            $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($object));
        }
        $this->assertSame([], $this->deletions);
        $this->assertCount(1, $this->warnings);
        $context = $this->warnings[0]['context'];
        $this->assertSame(hash('sha256', $key), $context['key_sha256']);
        $this->assertSame($owner->id, $context['surviving_id']);
        $this->assertStringNotContainsString($key, json_encode($this->warnings));
        $this->assertSame(1, $pdo->commits);
        $this->assertSame($remove, $entity->fresh()->image_path === null);
        if (! $remove) {
            $this->assertNotSame($key, $entity->fresh()->image_path);
            $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($entity->fresh()->image_path));
        }
        $this->assertOwnershipReads($pdo);
        $this->evidence['owner'] = ['table' => $owner->getTable(), 'id' => $owner->id, 'excluded' => []];
    }

    public static function uniqueMutations(): array
    {
        return [['season', false], ['championship', false], ['category', false], ['season', true], ['championship', true], ['category', true]];
    }

    #[DataProvider('uniqueMutations')]
    public function test_unique_old_object_is_removed_only_after_acknowledged_commit(string $kind, bool $remove): void
    {
        $entity = $this->entity($kind);
        $key = $this->storedCover($entity);
        $pdo = new AncestorConcurrencyPdo;
        $this->withPdo($pdo, function () use ($entity, $remove, $key, $pdo): void {
            $pdo->afterStatement = function (string $sql) use ($key): void {
                if (str_starts_with($sql, 'select `id` from')) {
                    $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($key));
                    $this->assertSame([], $this->deletions);
                }
            };
            $this->mutate($entity, $remove);
        });
        $this->assertFalse(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertCount(1, array_filter($this->deletions, fn ($r) => $r['key'] === $key));
        $this->assertNotEmpty($this->deletions);
        foreach ($this->deletions as $delete) {
            $this->assertFalse($delete['physical']);
            $this->assertSame(0, $delete['level']);
        }
        $this->assertSame(1, $pdo->commits);
        $this->assertSame([], $this->warnings);
    }

    public function test_last_competition_owner_relinquishing_shared_key_cleans_the_object(): void
    {
        $first = Category::factory()->create();
        $key = $this->storedCover($first);
        $last = $this->owner('championship', $key);
        $this->mutate($first, true);
        $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertSame([], $this->deletions);
        $this->mutate($last, true);
        $this->assertFalse(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertCount(1, array_filter($this->deletions, fn ($r) => $r['key'] === $key));
    }

    #[DataProvider('owners')]
    public function test_direct_category_delete_preserves_each_managed_surviving_owner(string $domain): void
    {
        $category = Category::factory()->create();
        $key = $this->storedCover($category);
        $owner = $this->owner($domain, $key);
        $pdo = new AncestorConcurrencyPdo;
        $this->withPdo($pdo, fn () => app(OfficialResultProtectedDeletionService::class)->deleteCategory($category));
        $this->assertModelMissing($category);
        $this->assertSame($key, $this->ownerKey($owner));
        $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertSame([], $this->deletions);
        $this->assertCount(1, $this->warnings);
        $this->assertSame(hash('sha256', $key), $this->warnings[0]['context']['key_sha256']);
        $this->assertStringNotContainsString($key, json_encode($this->warnings));
        $this->assertSame(1, $pdo->commits);
        $this->assertOwnershipReads($pdo);
        $this->evidence['excluded'] = ['categories' => [$category->id]];
    }

    public function test_direct_category_unique_cover_is_cleaned_once_after_commit(): void
    {
        $category = Category::factory()->create();
        $key = $this->storedCover($category);
        $pdo = new AncestorConcurrencyPdo;
        $this->withPdo($pdo, fn () => app(OfficialResultProtectedDeletionService::class)->deleteCategory($category));
        $this->assertModelMissing($category);
        $this->assertFalse(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertCount(1, array_filter($this->deletions, fn ($r) => $r['key'] === $key));
        foreach ($this->deletions as $delete) {
            $this->assertSame(['physical' => false, 'level' => 0], array_diff_key($delete, ['key' => true]));
        }
        $this->assertSame(1, $pdo->commits);
    }

    public static function sqlFailures(): array
    {
        $cases = [];
        foreach (['season', 'championship', 'category', 'delete-category', 'delete-championship', 'delete-season'] as $kind) {
            foreach ([1644, 1213, 1205] as $errno) {
                $cases[] = [$kind, $errno];
            }
        }

        return $cases;
    }

    #[DataProvider('sqlFailures')]
    public function test_owner_query_sql_failure_aborts_and_compensates_without_touching_old_set(string $kind, int $errno): void
    {
        $delete = str_starts_with($kind, 'delete-');
        $entity = $this->entity(str_replace('delete-', '', $kind));
        $key = $this->storedCover($entity);
        $before = AncestorRaceState::files($this->directory.'/media');
        $pdo = new AncestorConcurrencyPdo;
        $signals = 0;
        $pdo->beforeStatement = function (string $sql) use ($pdo, $errno, &$signals): void {
            if (str_starts_with($sql, 'select `id` from `users` where `profile_photo_path` =')) {
                $signals++;
                $this->assertTrue($pdo->inTransaction());
                $state = $errno === 1213 ? '40001' : '45000';
                $message = match ($errno) {
                    1213 => 'Deadlock found when trying to get lock; try restarting transaction',
                    1205 => 'Lock wait timeout exceeded; try restarting transaction',
                    default => 'controlled ownership failure',
                };
                $pdo->exec("SIGNAL SQLSTATE '{$state}' SET MYSQL_ERRNO = {$errno}, MESSAGE_TEXT = '{$message}'");
            }
        };
        $this->withPdo($pdo, function () use ($entity, $delete, $errno): void {
            try {
                if ($delete) {
                    $service = app(OfficialResultProtectedDeletionService::class);
                    match (true) {
                        $entity instanceof Season => $service->deleteSeason($entity),
                        $entity instanceof Championship => $service->deleteChampionship($entity),
                        default => $service->deleteCategory($entity),
                    };
                } else {
                    $this->mutate($entity, false);
                }
                $this->fail('An ownership SQL error must never permit cleanup or a successful mutation');
            } catch (CompetitionTransactionFailureException $failure) {
                $this->assertTrue($delete);
                $this->assertSame('rolled_back', $failure->outcome);
                $this->assertSame($errno, $failure->databaseError);
                $this->evidence['outcome'] = $failure->outcome;
            } catch (QueryException $failure) {
                $this->assertFalse($delete);
                $this->assertSame($errno, $failure->errorInfo[1]);
            }
        });
        $this->assertSame($delete || $errno === 1644 ? 1 : 3, $signals, 'Only existing non-destructive mutation retries are allowed');
        $this->assertSame(0, $pdo->commits);
        $this->assertSame($signals, $pdo->rollbacks);
        $this->assertSame($key, $entity->fresh()->image_path);
        $this->assertSame($before, AncestorRaceState::files($this->directory.'/media'));
        $this->assertSame([], array_values(array_filter($this->deletions, fn ($r) => $r['key'] === $key)));
        $this->evidence['fault'] = ['type' => 'controlled MariaDB SIGNAL; not a physical deadlock/timeout', 'errno' => $errno, 'signals' => $signals];
    }

    public static function categoryRejections(): array
    {
        return [['deny'], ['defer'], ['rollback'], ['rollback-unconfirmed'], ['commit-uncertain']];
    }

    #[DataProvider('categoryRejections')]
    public function test_category_rejection_and_uncertain_outcomes_never_authorize_cleanup(string $fault): void
    {
        $f = $this->writerFixture();
        $key = $this->storedCover($f['category']);
        if ($fault === 'deny') {
            $f['match']->update(['home_score' => 0]);
        } elseif ($fault === 'defer') {
            $f['match']->update(['status' => 'postponed']);
        }
        $pdo = new CategoryDeletionFaultPdo;
        $failure = static fn () => throw new RuntimeException('controlled physical boundary failure');
        if (in_array($fault, ['rollback', 'rollback-unconfirmed'])) {
            $pdo->afterDelete = $failure;
        }
        if ($fault === 'rollback-unconfirmed') {
            $pdo->beforeRollback = $failure;
        } elseif ($fault === 'commit-uncertain') {
            $pdo->afterCommit = $failure;
        }
        $this->withPdo($pdo, function () use ($f, $fault): void {
            try {
                app(OfficialResultProtectedDeletionService::class)->deleteCategory($f['category']);
                $this->fail('Expected rejection or technical failure');
            } catch (CategoryDeletionConflictException $failure) {
                $this->assertSame($fault === 'deny' ? CompetitiveHistoryOutcome::DENY_PROTECTED : CompetitiveHistoryOutcome::DEFER_PRODUCT, $failure->decision);
            } catch (CompetitionTransactionFailureException $failure) {
                $this->assertSame(match ($fault) {
                    'rollback' => 'rolled_back', 'rollback-unconfirmed' => 'rollback_unconfirmed', default => 'commit_uncertain'
                }, $failure->outcome);
                $this->evidence['outcome'] = $failure->outcome;
            }
        });
        $this->assertSame([], $this->deletions);
        $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertSame($fault === 'commit-uncertain' ? 0 : 1,
            (int) $this->observer()->query('SELECT COUNT(*) FROM categories WHERE id='.$f['category']->id)->fetchColumn());
    }

    public function test_helper_excludes_only_definitely_deleted_owners_and_uses_no_row_locks(): void
    {
        $category = Category::factory()->create();
        $key = $this->storedCover($category);
        $survivor = $this->owner('category', $key);
        $pdo = new AncestorConcurrencyPdo;
        $this->withPdo($pdo, function () use ($category, $key, $survivor): void {
            $owner = app(ManagedMediaOwners::class)->firstSurvivingOwner(DB::connection(), $key, ['categories' => [$category->id]]);
            $this->assertSame(['domain' => 'category', 'id' => $survivor->id], $owner);
            $this->assertNull(app(ManagedMediaOwners::class)->firstSurvivingOwner(DB::connection(), $key, ['categories' => [$category->id, $survivor->id]]));
        });
        $this->assertOwnershipReads($pdo);
    }

    private function entity(string $kind): Season|Championship|Category
    {
        return match ($kind) {
            'season' => Season::factory()->create(), 'championship' => Championship::factory()->create(), default => Category::factory()->create(),
        };
    }

    private function owner(string $domain, string $key): Model
    {
        $owner = match ($domain) {
            'avatar' => User::factory()->create(['profile_photo_path' => $key]),
            'news', 'deleted-news' => NewsArticle::factory()->create(['image_key' => $key]),
            'sponsor' => Sponsor::factory()->create(['logo_key' => $key]),
            default => $this->entity($domain)->forceFill(['image_path' => $key]),
        };
        $owner->save();
        if ($domain === 'deleted-news') {
            $owner->delete();
        }

        return $owner;
    }

    private function ownerKey(Model $owner): mixed
    {
        $column = match (true) {
            $owner instanceof User => 'profile_photo_path', $owner instanceof NewsArticle => 'image_key',
            $owner instanceof Sponsor => 'logo_key', default => 'image_path',
        };

        return $this->observer()->query('SELECT '.$column.' FROM '.$owner->getTable().' WHERE id='.$owner->id)->fetchColumn();
    }

    private function storedCover(Season|Championship|Category $entity): string
    {
        $set = app(ResponsiveMediaStorage::class)->store(app(ResponsiveImagePreparer::class)->prepare(
            UploadedFile::fake()->image('old.png', 640, 360), ResponsiveImageProfile::Banner, ImagePreparationPolicy::Photo,
        ));
        $entity->forceFill(['image_path' => $set->masterKey])->save();
        $this->evidence['files_initial'] = AncestorRaceState::files($this->directory.'/media');

        return $set->masterKey;
    }

    private function mutate(Season|Championship|Category $entity, bool $remove): void
    {
        $entity->refresh();
        $attributes = $entity->only(match (true) {
            $entity instanceof Season => ['name', 'status', 'start_date', 'end_date'],
            $entity instanceof Championship => ['season_id', 'name', 'type', 'status', 'registration_status', 'start_date', 'end_date'],
            default => ['name', 'status', 'gender', 'age_group', 'level'],
        }) + ['is_public' => false];
        $service = app(match (true) {
            $entity instanceof Season => SeasonService::class,
            $entity instanceof Championship => ChampionshipMutationService::class,
            default => CategoryMutationService::class,
        });
        $service->update($entity, $attributes, $remove ? null : UploadedFile::fake()->image('replacement.png', 640, 360), $remove);
    }

    private function withPdo(PDO $pdo, callable $operation): void
    {
        $connection = DB::connection();
        $original = $connection->getPdo();
        $connection->setPdo($pdo)->setReadPdo($pdo);
        $this->evidence['connection_id'] = $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        $this->evidence['session_isolation'] = $pdo->query('SELECT @@tx_isolation')->fetchColumn();
        if ($pdo instanceof AncestorConcurrencyPdo) {
            $originalBefore = $pdo->beforeStatement;
            $pdo->beforeStatement = function (string $sql, mixed $params, AncestorConcurrencyPdo $physical) use ($originalBefore): void {
                if (str_starts_with($sql, 'select `id` from') && str_contains($sql, 'where')) {
                    $this->evidence['read_states'][] = ['sql' => $sql, 'physical' => $physical->inTransaction(),
                        'level' => DB::transactionLevel(), 'connection_id' => $physical->query('SELECT CONNECTION_ID()')->fetchColumn(),
                        'isolation' => $physical->query('SELECT @@tx_isolation')->fetchColumn()];
                }
                $originalBefore?->__invoke($sql, $params, $physical);
            };
        }
        try {
            $operation();
        } finally {
            $this->evidence['physical_after_operation'] = $pdo->inTransaction();
            $this->evidence['commits'] = $pdo->commits;
            $this->evidence['rollbacks'] = $pdo->rollbacks;
            if ($pdo instanceof AncestorConcurrencyPdo) {
                $this->evidence['sql'] = $pdo->sql;
                $this->evidence['transaction_events'] = $pdo->events;
                $this->evidence['commit_snapshots'] = $pdo->snapshots;
            } else {
                $pdo->beforeRollback = null;
            }
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $connection->setPdo($original)->setReadPdo($original);
            $this->evidence['independent_snapshot'] = $this->snapshot($this->observer());
        }
    }

    private function assertOwnershipReads(AncestorConcurrencyPdo $pdo): void
    {
        $reads = array_values(array_filter($pdo->sql, fn ($r) => str_starts_with($r['sql'], 'select `id` from') && str_contains($r['sql'], '_path` =') || str_contains($r['sql'], 'where `image_key` =') || str_contains($r['sql'], 'where `logo_key` =')));
        $this->assertNotEmpty($reads);
        foreach ($reads as $read) {
            $this->assertStringNotContainsString('for update', $read['sql']);
            $this->assertStringNotContainsString('deleted_at', $read['sql']);
        }
        $this->evidence['ownership_reads'] = $reads;
    }
}
