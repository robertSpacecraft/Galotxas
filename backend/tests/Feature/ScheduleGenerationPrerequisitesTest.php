<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryEntryWithdrawal;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\PublicIdentityAuthorization;
use App\Models\Round;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\ScheduleGenerationPrerequisites;
use App\Services\OfficialResultLockService;
use App\Services\Ranking\BuildCategoryRankingService;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\HasApiTokens;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;

class ScheduleGenerationPrerequisitesTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private function prerequisites(): ScheduleGenerationPrerequisites
    {
        return app(ScheduleGenerationPrerequisites::class);
    }

    public function test_real_league_graph_is_booted_outside_begin_and_reads_on_pinned_root(): void
    {
        $category = Category::factory()->create();
        $round = Round::factory()->create(['category_id' => $category->id, 'type' => 'league', 'phase' => 'league', 'stage' => 'matchday']);
        $entries = CategoryEntry::factory()->playerEntry()->count(2)->create(['category_id' => $category->id, 'status' => 'approved']);
        $match = GameMatch::factory()->create(['round_id' => $round->id,
            'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id]);
        $this->prerequisites()->assertSupported();
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($category, $round, $entries, $match): void {
            $championship = Championship::query()->lockForUpdate()->findOrFail($category->championship_id);
            $this->assertSame($tx->connection, $championship->getConnection());
            $locks = app(OfficialResultLockService::class);
            $this->assertCount(1, $locks->lockCategoriesAndCurrentOfficialResults([$category->id]));
            $structure = $locks->lockRoundsAndMatches([$category->id]);
            $this->assertSame([$round->id], $structure['rounds']->modelKeys());
            $this->assertSame([$match->id], $structure['matches']->modelKeys());
            $this->assertSame($entries->modelKeys(), $locks->lockEntriesAndTeams([$category->id])['entries']->modelKeys());
            $this->assertSame($tx->connection, Venue::firstOrFail()->getConnection());
        });
        fwrite(STDERR, "\nB1 league graph preflight accepted; root level=1; outside level=0\n");
    }

    public function test_real_cup_ranking_loads_user_authorizations_and_team_pivot_without_tokens_or_notifications(): void
    {
        Notification::fake();
        $category = Category::factory()->create();
        $player = Player::factory()->create(['nickname' => null]);
        $single = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
        $team = Team::factory()->create(['category_id' => $category->id]);
        $member = Player::factory()->create();
        $team->players()->attach($member, ['role_in_team' => 'back']);
        CategoryEntry::factory()->teamEntry()->create(['category_id' => $category->id, 'team_id' => $team->id, 'status' => 'approved']);
        PublicIdentityAuthorization::factory()->create(['school_enrollment_id' => null, 'player_id' => $player->id]);
        PublicIdentityAuthorization::factory()->create(['school_enrollment_id' => null, 'player_id' => $member->id]);
        $round = Round::factory()->create(['category_id' => $category->id, 'type' => 'league']);
        GameMatch::factory()->create(['round_id' => $round->id, 'home_entry_id' => $single->id,
            'away_entry_id' => $category->entries()->where('entry_type', 'team')->firstOrFail()->id,
            'status' => 'validated', 'home_score' => 10, 'away_score' => 5]);
        $this->prerequisites()->assertSupported();
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($category): void {
            $rows = app(BuildCategoryRankingService::class)->build(Category::findOrFail($category->id));
            $this->assertCount(2, $rows);
            foreach ($rows as $row) {
                $entry = $row['entry'];
                $this->assertSame($tx->connection, $entry->getConnection());
                $players = $entry->entry_type === 'player' ? collect([$entry->player]) : $entry->team->players;
                foreach ($players as $identity) {
                    $this->assertSame($tx->connection, $identity->user->getConnection());
                    $this->assertCount(1, $identity->publicIdentityAuthorizations);
                    $this->assertFalse($identity->user->relationLoaded('tokens'));
                    $this->assertFalse($identity->user->relationLoaded('notifications'));
                    if ($entry->entry_type === 'team') {
                        $this->assertSame(Pivot::class, $identity->pivot::class);
                        $this->assertSame('back', $identity->pivot->role_in_team);
                        $this->assertSame($tx->connection, $identity->pivot->getConnection());
                    }
                }
            }
        });
        Notification::assertNothingSent();
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $traits = class_uses_recursive(User::class);
        $this->assertContains(HasApiTokens::class, $traits);
        $this->assertContains(Notifiable::class, $traits);
        fwrite(STDERR, "\nB1 cup/ranking graph accepted; User traits passive; pivot hydrated; zero token/notification writes\n");
    }

    public static function modelEvents(): array
    {
        $models = [Championship::class, Category::class, CategoryOfficialResult::class, Round::class, GameMatch::class,
            CategoryEntry::class, Team::class, Venue::class, Player::class, User::class, PublicIdentityAuthorization::class,
            CategoryEntryWithdrawal::class, Pivot::class];
        $cases = [];
        foreach ($models as $model) {
            foreach (['retrieved', 'booting', 'booted'] as $event) {
                $cases[] = [$model, $event];
            }
        }
        foreach ([Round::class, GameMatch::class] as $model) {
            foreach (['creating', 'created', 'saving', 'saved', 'deleting', 'deleted', 'updating', 'updated'] as $event) {
                $cases[] = [$model, $event];
            }
        }

        return $cases;
    }

    private function rejectedBeforeBegin(Closure $assertion): void
    {
        $owner = DB::connection();
        $original = $owner->getPdo();
        $pdo = new ScheduleMutationFaultPdo;
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            try {
                $assertion();
                $this->fail('Unsafe prerequisite accepted');
            } catch (LogicException) {
                $this->assertSame(0, $pdo->begins);
                $this->assertFalse($pdo->inTransaction());
            }
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
    }

    #[DataProvider('modelEvents')]
    public function test_model_event_extensions_are_rejected_without_executing_them_before_begin(string $model, string $event): void
    {
        $original = Model::getEventDispatcher();
        $dispatcher = clone $original;
        Model::setEventDispatcher($dispatcher);
        $calls = 0;
        $dispatcher->listen("eloquent.{$event}: {$model}", function () use (&$calls): void {
            $calls++;
        });
        try {
            $this->rejectedBeforeBegin(fn () => $this->prerequisites()->assertSupported());
            $this->assertSame(0, $calls);
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    public function test_after_commit_observer_and_wildcard_callbacks_are_not_admitted(): void
    {
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        try {
            Round::observe(new class implements ShouldHandleEventsAfterCommit
            {
                public function created(Round $round): void
                {
                    throw new LogicException('Observer must not execute');
                }
            });
            $this->rejectedBeforeBegin(fn () => $this->prerequisites()->assertSupported());
            Model::getEventDispatcher()->forget('eloquent.created: '.Round::class);
            Model::getEventDispatcher()->listen('eloquent.*', fn () => throw new LogicException('Wildcard must not execute'));
            $this->rejectedBeforeBegin(fn () => $this->prerequisites()->assertSupported());
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    public static function runtimeExtensions(): array
    {
        return [['boot'], ['scope'], ['relation'], ['connection_hook'], ['statement_event'], ['resolver'], ['query_macro']];
    }

    #[DataProvider('runtimeExtensions')]
    public function test_runtime_extensions_are_rejected_and_not_globally_disabled(string $extension): void
    {
        $callbacks = (new ReflectionClass(Model::class))->getProperty('bootedCallbacks');
        $relations = (new ReflectionClass(Model::class))->getProperty('relationResolvers');
        $savedCallbacks = $callbacks->getValue();
        $savedRelations = $relations->getValue();
        $scopes = Model::getAllGlobalScopes();
        $owner = DB::connection();
        $dispatcher = $owner->getEventDispatcher();
        $resolver = Model::getConnectionResolver();
        $hooks = (new ReflectionClass($owner))->getProperty('beforeExecutingCallbacks');
        $savedHooks = $hooks->getValue($owner);
        $macros = (new ReflectionClass(Builder::class))->getProperty('macros');
        $savedMacros = $macros->getValue();
        try {
            match ($extension) {
                'boot' => $callbacks->setValue(null, [...$savedCallbacks, Round::class => [fn () => throw new LogicException('unsafe boot')]]),
                'scope' => Round::addGlobalScope('unsafe', fn () => throw new LogicException('unsafe scope')),
                'relation' => User::resolveRelationUsing('player', fn () => throw new LogicException('unsafe relation')),
                'query_macro' => Builder::macro('whereIn', fn () => throw new LogicException('unsafe query macro')),
                'connection_hook' => $owner->beforeExecuting(fn () => throw new LogicException('unsafe SQL hook')),
                'statement_event' => $owner->setEventDispatcher((function () use ($dispatcher) {
                    $clone = clone $dispatcher;
                    $clone->listen(StatementPrepared::class, fn () => throw new LogicException('unsafe statement callback'));

                    return $clone;
                })()),
                'resolver' => Model::setConnectionResolver(new ConnectionResolver(['foreign' => DB::build(config('database.connections.mariadb'))])),
            };
            $this->rejectedBeforeBegin(fn () => $this->prerequisites()->assertSupported());
        } finally {
            $callbacks->setValue(null, $savedCallbacks);
            $relations->setValue(null, $savedRelations);
            Model::setAllGlobalScopes($scopes);
            $hooks->setValue($owner, $savedHooks);
            $owner->setEventDispatcher($dispatcher);
            Model::setConnectionResolver($resolver);
            $macros->setValue(null, $savedMacros);
        }
        $this->prerequisites()->assertSupported();
    }

    public function test_every_single_stale_fingerprint_is_enough_to_reject_before_begin(): void
    {
        // Same guard source with exactly one altered fingerprint. No file, constant or check is relaxed.
        $path = (new ReflectionClass(ScheduleGenerationPrerequisites::class))->getFileName();
        $source = file_get_contents($path);
        $guard = function (string $suffix, string $code): object {
            $name = 'ScheduleGenerationPrerequisites'.$suffix;
            eval(substr(str_replace('final class ScheduleGenerationPrerequisites', "final class {$name}", $code), strlen('<?php')));

            return new ("App\\Services\\CompetitionHistory\\{$name}");
        };
        $guard('Unaltered', $source)->assertSupported();

        $messages = [
            'FRAMEWORK_SOURCES' => 'El framework del grafo de calendario requiere reauditoría.',
            'MODEL_SOURCES' => 'La definición del grafo de calendario requiere reauditoría.',
        ];
        $files = $counts = [];
        foreach ($messages as $list => $message) {
            $hashes = (new ReflectionClass(ScheduleGenerationPrerequisites::class))->getConstant($list);
            $counts[$list] = count($hashes);
            foreach ($hashes as $class => $hash) {
                $files[] = (new ReflectionClass($class))->getFileName();
                $offset = strpos($source, $hash, strpos($source, "const {$list}"));
                $altered = $guard('Stale'.count($files), substr_replace($source, str_repeat('0', 64), $offset, 64));
                $observed = null;
                $this->rejectedBeforeBegin(function () use ($altered, &$observed): void {
                    try {
                        $altered->assertSupported();
                    } catch (LogicException $failure) {
                        $observed = $failure->getMessage();
                        throw $failure;
                    }
                });
                $this->assertSame($message, $observed, $class);
            }
        }
        // Pivot is sealed in both lists: 38 fingerprints over 37 files.
        $this->assertSame(['FRAMEWORK_SOURCES' => 25, 'MODEL_SOURCES' => 13], $counts);
        $this->assertCount(37, array_unique($files));
    }

    public static function ambient(): array
    {
        return [['laravel'], ['pdo']];
    }

    #[DataProvider('ambient')]
    public function test_ambient_transactions_are_rejected_without_rolling_back_external_work(string $kind): void
    {
        $pdo = DB::connection()->getPdo();
        $kind === 'laravel' ? DB::beginTransaction() : $pdo->beginTransaction();
        try {
            DB::table('venues')->insert(['name' => 'External work']);
            try {
                $this->prerequisites()->assertSupported();
                $this->fail('Ambient accepted');
            } catch (LogicException) {
                $this->assertTrue($pdo->inTransaction());
                $this->assertSame(1, DB::table('venues')->count());
                $this->assertSame($kind === 'laravel' ? 1 : 0, DB::transactionLevel());
            }
        } finally {
            $kind === 'laravel' ? DB::rollBack() : $pdo->rollBack();
        }
    }

    public function test_stale_after_commit_record_is_rejected_without_consuming_callback(): void
    {
        $manager = app('db.transactions');
        $calls = 0;
        $manager->begin('mariadb', 1);
        $manager->addCallback(function () use (&$calls): void {
            $calls++;
        });
        $manager->stageTransactions('mariadb', 1);
        try {
            $this->rejectedBeforeBegin(fn () => $this->prerequisites()->assertSupported());
            $this->assertSame(0, $calls);
            $this->assertCount(1, $manager->getCommittedTransactions());
        } finally {
            $manager->rollback('mariadb', 0);
        }
    }

    public function test_preflight_itself_cannot_run_inside_e6(): void
    {
        $this->prerequisites()->assertSupported();
        $this->expectException(LogicException::class);
        app(CompetitionDestructiveTransaction::class)->run(fn () => $this->prerequisites()->assertSupported());
    }

    public function test_rate_limiter_database_store_is_prepared_before_temporary_e6_connection(): void
    {
        config(['cache.limiter' => 'database']);
        app()->forgetInstance(RateLimiter::class);
        $owner = DB::connection();
        $this->prerequisites()->assertSupported();
        $limiter = app(RateLimiter::class);
        $cache = (new ReflectionClass($limiter))->getProperty('cache')->getValue($limiter);
        $this->assertSame($owner, $cache->getStore()->getConnection());
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($limiter, $owner, $cache): void {
            $this->assertSame($limiter, app(RateLimiter::class));
            $this->assertSame($owner, $cache->getStore()->getConnection());
            $this->assertNotSame($tx->connection, $cache->getStore()->getConnection());
        });
        $this->assertSame($owner, $cache->getStore()->getConnection());
    }

    public function test_persistence_contracts_detect_round_veto_counts_and_nonpersisted_inserts(): void
    {
        $round = Round::factory()->create();
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        try {
            // Deliberate negative injection after preflight: never approved operationally.
            Round::deleting(fn () => false);
            $this->assertFalse($round->delete());
            try {
                $this->prerequisites()->assertRoundDeleted($round, false, 0);
                $this->fail('Veto accepted');
            } catch (LogicException) {
                $this->assertModelExists($round);
            }
        } finally {
            Model::setEventDispatcher($original);
        }
        foreach ([[0, [1]], [2, [1]], [2, [1, 1]]] as [$affected, $ids]) {
            try {
                $this->prerequisites()->assertAffectedRows($affected, $ids);
                $this->fail('Count mismatch accepted');
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->prerequisites()->assertAffectedRows(0, []);
        $this->prerequisites()->assertSupported();
        app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($round): void {
            $created = Round::create(['category_id' => $round->category_id, 'name' => 'Persisted', 'order' => 20, 'type' => 'cup']);
            $this->prerequisites()->assertInserted($tx, $created);
            foreach ([new Round, new GameMatch, (new Round)->forceFill(['id' => 999999])] as $missing) {
                $missing->exists = true;
                $missing->wasRecentlyCreated = true;
                try {
                    $this->prerequisites()->assertInserted($tx, $missing);
                    $this->fail('Unpersisted insert accepted');
                } catch (LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
    }

    public function test_partial_delete_is_reverted_by_real_root_when_count_contract_fails(): void
    {
        $rounds = Round::factory()->count(2)->create();
        $this->prerequisites()->assertSupported();
        try {
            app(CompetitionDestructiveTransaction::class)->run(function () use ($rounds): void {
                $count = Round::whereKey($rounds[0]->id)->delete();
                $this->prerequisites()->assertAffectedRows($count, $rounds->modelKeys());
            });
            $this->fail('Partial delete committed');
        } catch (LogicException) {
            $this->assertSame(2, Round::whereKey($rounds->modelKeys())->count());
        }
    }

    public function test_round_and_match_creation_vetoes_are_detected_inside_real_root_by_persistence_contract(): void
    {
        $category = Category::factory()->create();
        $this->prerequisites()->assertSupported();
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        try {
            // Deliberate late fault injection, not an allowed operational event.
            foreach ([Round::class, GameMatch::class] as $class) {
                $class::creating(fn () => false);
                try {
                    app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($class, $category): void {
                        $model = $class::create(['category_id' => $category->id]);
                        $this->prerequisites()->assertInserted($tx, $model);
                    });
                    $this->fail('Creation veto accepted');
                } catch (LogicException) {
                    $this->assertSame(0, $class::count());
                }
            }
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    public function test_eloquent_round_delete_return_is_checked_with_physical_affected_rows(): void
    {
        $round = Round::factory()->create();
        $owner = DB::connection();
        $original = $owner->getPdo();
        $pdo = new ScheduleMutationFaultPdo;
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            $this->prerequisites()->assertSupported();
            app(CompetitionDestructiveTransaction::class)->run(function () use ($round, $pdo): void {
                $fresh = Round::findOrFail($round->id);
                $result = $fresh->delete();
                $deletes = array_values(array_filter($pdo->statements, fn ($statement) => str_starts_with($statement['sql'], 'delete from `rounds`')));
                $this->assertCount(1, $deletes);
                $this->prerequisites()->assertRoundDeleted($fresh, $result, $deletes[0]['affected']);
            });
            $this->assertSame(1, $pdo->commits);
            $this->assertModelMissing($round);
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
    }
}
