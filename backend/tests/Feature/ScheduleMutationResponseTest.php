<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Exceptions\VenueOccupancyConflictException;
use App\Http\Controllers\Concerns\HandlesScheduleMutationErrors;
use App\Http\Responses\ScheduleMutationResponse;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\ScheduleGenerationPrerequisites;
use App\Services\VenueOccupancyService;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;
use Throwable;

/** B1 direct component tests. No generator integration or concurrency claim. */
class ScheduleMutationResponseTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private function request(?string $referer = null): Request
    {
        $request = Request::create('http://localhost/admin/categories/1/generate-cup', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('success', 'stale');
        if ($referer !== null) {
            $request->headers->set('referer', $referer);
        }

        return $request;
    }

    private function rootFailure(Closure $operation): Throwable
    {
        try {
            app(CompetitionDestructiveTransaction::class)->run($operation, reportPreflightFailure: true);
        } catch (Throwable $failure) {
            return $failure;
        }
        $this->fail('Expected E6 failure');
    }

    private function fixture(): GameMatch
    {
        $category = Category::factory()->create();
        $entries = CategoryEntry::factory()->playerEntry()->count(2)->create(['category_id' => $category->id, 'status' => 'approved']);

        return GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $category->id])->id,
            'home_entry_id' => $entries[0]->id, 'away_entry_id' => $entries[1]->id,
            'scheduled_date' => '2026-09-11 17:00:00',
        ]);
    }

    public static function occupancyPaths(): array
    {
        return [['raw'], ['translated_inside_root']];
    }

    #[DataProvider('occupancyPaths')]
    public function test_physical_occupancy_1062_raw_and_translated_preserve_driver_cause(string $path): void
    {
        $match = $this->fixture();
        $pdo = new ScheduleMutationFaultPdo;
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            app(ScheduleGenerationPrerequisites::class)->assertSupported();
            $failure = $this->rootFailure(function () use ($match, $path): void {
                $write = fn () => GameMatch::create($match->only(['round_id', 'venue_id', 'home_entry_id', 'away_entry_id', 'scheduled_date']) + ['status' => 'scheduled']);
                if ($path === 'translated_inside_root') {
                    app(VenueOccupancyService::class)->withConflictTranslation($write);
                } else {
                    $write();
                }
            });
            $this->assertInstanceOf(CompetitionTransactionFailureException::class, $failure);
            $this->assertSame('rolled_back', $failure->outcome);
            $this->assertSame(1062, $failure->databaseError);
            $this->assertSame('e6_connection', $failure->databaseErrorSource);
            $this->assertCount(1, $failure->operationFailures);
            $operation = $failure->operationFailures[0];
            $this->assertInstanceOf($path === 'raw' ? QueryException::class : VenueOccupancyConflictException::class, $operation);
            if ($path === 'translated_inside_root') {
                // Legacy chain unchanged (no previous); the driver cause travels typed.
                $this->assertSame(VenueOccupancyConflictException::MESSAGE, $operation->getMessage());
                $this->assertNull($operation->getPrevious());
                $this->assertInstanceOf(QueryException::class, $operation->databaseCause);
                $this->assertInstanceOf(\PDOException::class, $operation->databaseCause->getPrevious());
                $this->assertSame($pdo->errors[0]['errorInfo'], $operation->databaseCause->errorInfo);
                $this->assertSame($operation->databaseCause->errorInfo, $operation->databaseCause->getPrevious()->errorInfo);
            }
            $request = $this->request();
            $seen = $this->classifications();
            $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame(['occupancy_confirmed'], $seen->getArrayCopy());
            $this->assertSame(VenueOccupancyConflictException::MESSAGE, $request->session()->get('error'));
            $this->assertSame('rolled_back', $response->headers->get('X-Galotxas-Schedule-Outcome'));
            $this->assertNoTechnicalLeak($request, $response);
            $this->assertSame(1, $pdo->begins);
            $this->assertSame(0, $pdo->commits);
            $this->assertSame(1, $pdo->rollbacks);
            $this->assertFalse($pdo->inTransaction());
            $this->assertSame(0, $owner->transactionLevel());
            $this->assertCount(1, $pdo->errors);
            $this->assertTrue($pdo->errors[0]['in_transaction']);
            $this->assertStringContainsString(VenueOccupancyService::UNIQUE_INDEX, $pdo->errors[0]['errorInfo'][2]);
            $this->assertStringEndsWith("for key '".VenueOccupancyService::UNIQUE_INDEX."'", $pdo->errors[0]['errorInfo'][2]);
            $this->assertSame('en_US', $pdo->query('SELECT @@lc_messages')->fetchColumn());
            fwrite(STDERR, "\nB1 physical occupancy ".json_encode([
                'path' => $path, 'php' => PHP_VERSION, 'memory_limit' => ini_get('memory_limit'),
                'mariadb' => $pdo->query('SELECT VERSION()')->fetchColumn(),
                'lc_messages' => $pdo->query('SELECT @@lc_messages')->fetchColumn(),
                'connection_id' => $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(),
                'outcome' => $failure->outcome, 'source' => $failure->databaseErrorSource,
                'operation_type' => $operation::class,
                'database_cause' => $operation instanceof VenueOccupancyConflictException ? $operation->databaseCause?->errorInfo : null,
                'errors' => $pdo->errors,
                'begins' => $pdo->begins, 'commits' => $pdo->commits, 'rollbacks' => $pdo->rollbacks,
                'message' => $request->session()->get('error'),
            ], JSON_UNESCAPED_UNICODE)."\n");
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
        $observer = DB::build(config('database.connections.mariadb'));
        try {
            $this->assertSame(1, $observer->table('game_matches')->count());
        } finally {
            $observer->disconnect();
        }
    }

    public static function foreignBindings(): array
    {
        return [
            'index name as slug' => [VenueOccupancyService::UNIQUE_INDEX],
            'forged driver suffix as slug' => ["x' for key '".VenueOccupancyService::UNIQUE_INDEX],
        ];
    }

    #[DataProvider('foreignBindings')]
    public function test_physical_other_1062_never_becomes_occupancy_even_with_index_name_in_binding(string $slug): void
    {
        $category = Category::factory()->create(['slug' => $slug]);
        $failure = $this->rootFailure(fn () => DB::table('categories')->insert([
            'championship_id' => $category->championship_id, 'slug' => $category->slug, 'name' => 'duplicate',
        ]));
        $this->assertSame(1062, $failure->databaseError);
        $this->assertStringContainsString(VenueOccupancyService::UNIQUE_INDEX, $failure->operationFailures[0]->getMessage());
        $this->assertNull(app(VenueOccupancyService::class)->conflictFrom($failure->operationFailures[0]));
        $request = $this->request();
        $seen = $this->classifications();
        $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
        $this->assertSame(['other_constraint'], $seen->getArrayCopy());
        $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
        $this->assertNoTechnicalLeak($request, $response);
    }

    #[DataProvider('foreignBindings')]
    public function test_physical_other_1062_through_existing_translation_does_not_become_occupancy(string $slug): void
    {
        $category = Category::factory()->create(['slug' => $slug]);
        $pdo = new ScheduleMutationFaultPdo;
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            $failure = $this->rootFailure(fn () => app(VenueOccupancyService::class)->withConflictTranslation(
                fn () => DB::table('categories')->insert([
                    'championship_id' => $category->championship_id, 'slug' => $category->slug, 'name' => 'duplicate',
                ])
            ));
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertSame('rolled_back', $failure->outcome);
        $this->assertSame(1062, $failure->databaseError);
        // The translator now leaves a foreign 1062 untouched: the original
        // driver exception and its chain cross E6 unchanged.
        $this->assertInstanceOf(QueryException::class, $failure->operationFailures[0]);
        $this->assertInstanceOf(\PDOException::class, $failure->operationFailures[0]->getPrevious());
        $this->assertStringEndsWith("for key 'categories_championship_id_slug_unique'", $failure->operationFailures[0]->errorInfo[2]);
        fwrite(STDERR, "\nB1 translated foreign 1062 ".json_encode([
            'slug' => $slug, 'errors' => $pdo->errors, 'outcome' => $failure->outcome, 'databaseError' => $failure->databaseError,
            'source' => $failure->databaseErrorSource, 'operations' => array_map(fn ($cause) => $cause::class, $failure->operationFailures),
            'cleanupFailures' => count($failure->cleanupFailures), 'compensationFailures' => count($failure->compensationFailures),
            'rollbackFailure' => $failure->rollbackFailure !== null,
        ])."\n");
        $request = $this->request();
        $seen = $this->classifications();
        $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
        $this->assertSame(['other_constraint'], $seen->getArrayCopy());
        $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
        $this->assertNoTechnicalLeak($request, $response);
    }

    public function test_installed_schema_names_a_single_unique_occupancy_index(): void
    {
        $rows = DB::select('SELECT TABLE_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS '
            .'WHERE TABLE_SCHEMA = DATABASE() AND INDEX_NAME = ? ORDER BY TABLE_NAME, SEQ_IN_INDEX', [VenueOccupancyService::UNIQUE_INDEX]);
        $this->assertSame([['game_matches', 0, 1, 'venue_id'], ['game_matches', 0, 2, 'scheduled_date'], ['game_matches', 0, 3, 'occupancy_guard']],
            array_map(fn ($row) => [$row->TABLE_NAME, (int) $row->NON_UNIQUE, (int) $row->SEQ_IN_INDEX, $row->COLUMN_NAME], $rows));
        $this->assertTrue(app(VenueOccupancyService::class)->installedIndexIsUnambiguous(DB::connection()));
    }

    public function test_same_key_name_on_another_installed_table_fails_closed(): void
    {
        // MariaDB 11.4 names the key without its table. A homonymous UNIQUE on
        // another table yields an identical driver text: only the schema decides.
        DB::statement('CREATE TABLE `b1_dp5_homonymous` (`id` INT PRIMARY KEY AUTO_INCREMENT, `v` INT NOT NULL, '
            .'UNIQUE KEY `'.VenueOccupancyService::UNIQUE_INDEX.'` (`v`)) ENGINE=InnoDB');
        try {
            DB::table('b1_dp5_homonymous')->insert(['v' => 1]);
            $failure = $this->rootFailure(fn () => app(VenueOccupancyService::class)->withConflictTranslation(
                fn () => DB::table('b1_dp5_homonymous')->insert(['v' => 1])
            ));
            $this->assertSame('rolled_back', $failure->outcome);
            $this->assertSame(1062, $failure->databaseError);
            $operation = $failure->operationFailures[0];
            // Documented limit: the legacy translator only has driver proof and
            // cannot query a poisoned E6 unit; the adapter must not trust it.
            $this->assertSame(VenueOccupancyConflictException::class, $operation::class);
            $this->assertStringEndsWith("for key '".VenueOccupancyService::UNIQUE_INDEX."'", $operation->databaseCause->errorInfo[2]);
            $this->assertFalse(app(VenueOccupancyService::class)->installedIndexIsUnambiguous(DB::connection()));
            $request = $this->request();
            $seen = $this->classifications();
            $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame(['schema_mismatch'], $seen->getArrayCopy());
            $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
            $this->assertNoTechnicalLeak($request, $response);
        } finally {
            DB::statement('DROP TABLE IF EXISTS `b1_dp5_homonymous`');
        }
        $this->assertTrue(app(VenueOccupancyService::class)->installedIndexIsUnambiguous(DB::connection()));
    }

    public function test_physical_prefixed_index_on_another_table_is_not_occupancy(): void
    {
        // M1: this is a literal dotted key name on another table, not a table
        // qualifier. The exact-name schema query does not see this different key.
        $key = 'game_matches.'.VenueOccupancyService::UNIQUE_INDEX;
        DB::statement('CREATE TABLE `b1_m1_prefixed` (`id` INT PRIMARY KEY AUTO_INCREMENT, `v` INT NOT NULL, '
            .'UNIQUE KEY `'.$key.'` (`v`)) ENGINE=InnoDB');
        try {
            DB::table('b1_m1_prefixed')->insert(['v' => 1]);
            $failure = $this->rootFailure(fn () => app(VenueOccupancyService::class)->withConflictTranslation(
                fn () => DB::table('b1_m1_prefixed')->insert(['v' => 1])
            ));
            $this->assertSame('rolled_back', $failure->outcome);
            $this->assertSame(1062, $failure->databaseError);
            $this->assertSame('e6_connection', $failure->databaseErrorSource);
            $operation = $failure->operationFailures[0];
            $this->assertInstanceOf(QueryException::class, $operation);
            $this->assertInstanceOf(\PDOException::class, $operation->getPrevious());
            $this->assertSame($operation->errorInfo, $operation->getPrevious()->errorInfo);
            $this->assertStringEndsWith("for key '".$key."'", $operation->errorInfo[2]);
            $this->assertNull(app(VenueOccupancyService::class)->conflictFrom($operation));
            $this->assertTrue(app(VenueOccupancyService::class)->installedIndexIsUnambiguous(DB::connection()));
            $request = $this->request();
            $seen = $this->classifications();
            $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame(['other_constraint'], $seen->getArrayCopy());
            $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
            $this->assertNoTechnicalLeak($request, $response);
            fwrite(STDERR, "\nB1-M1 physical prefixed foreign index ".json_encode([
                'errorInfo' => $operation->errorInfo, 'outcome' => $failure->outcome,
                'source' => $failure->databaseErrorSource, 'classification' => $seen->getArrayCopy(),
                'mariadb' => DB::selectOne('SELECT VERSION() AS version')->version,
                'lc_messages' => DB::selectOne('SELECT @@lc_messages AS language')->language,
                'php' => PHP_VERSION, 'memory_limit' => ini_get('memory_limit'),
                'physical_transaction' => DB::connection()->getPdo()->inTransaction(),
                'laravel_level' => DB::transactionLevel(),
            ], JSON_UNESCAPED_UNICODE)."\n");
        } finally {
            DB::statement('DROP TABLE IF EXISTS `b1_m1_prefixed`');
        }
    }

    public function test_schema_verification_failure_or_ambient_transaction_fails_closed_without_leak(): void
    {
        $failure = $this->physicalOccupancyFailure();
        $seen = $this->classifications();
        DB::beginTransaction();
        try {
            $request = $this->request();
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
        } finally {
            DB::rollBack();
        }
        $this->partialMock(VenueOccupancyService::class, fn ($mock) => $mock->shouldReceive('installedIndexIsUnambiguous')
            ->once()->andThrow(new RuntimeException('SQLSTATE private /srv/private.php')));
        $request = $this->request();
        $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
        $this->assertSame(['schema_unverified', 'schema_unverified'], $seen->getArrayCopy());
        $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
        $this->assertNoTechnicalLeak($request, $response);
    }

    public function test_insufficient_or_inconsistent_driver_information_is_never_occupancy(): void
    {
        $service = app(VenueOccupancyService::class);
        $text = "Duplicate entry '1-2026-09-11 17:00:00-1' for key '".VenueOccupancyService::UNIQUE_INDEX."'";
        $driver = function (?array $info): \PDOException {
            $pdo = new \PDOException('driver');
            $pdo->errorInfo = $info;

            return $pdo;
        };
        foreach ([
            'no driver' => new QueryException('mariadb', 'insert', [], new RuntimeException($text)),
            'no errorInfo' => new QueryException('mariadb', 'insert', [], $driver(null)),
            'other sqlstate' => new QueryException('mariadb', 'insert', [], $driver(['HY000', 1062, $text])),
            'other errno' => new QueryException('mariadb', 'insert', [], $driver(['23000', 1586, $text])),
            'unverified game_matches prefix' => new QueryException('mariadb', 'insert', [], $driver(['23000', 1062,
                "Duplicate entry '1' for key 'game_matches.".VenueOccupancyService::UNIQUE_INDEX."'"])),
            'other table prefix' => new QueryException('mariadb', 'insert', [], $driver(['23000', 1062,
                "Duplicate entry '1' for key 'categories.".VenueOccupancyService::UNIQUE_INDEX."'"])),
            'trailing text' => new QueryException('mariadb', 'insert', [], $driver(['23000', 1062, $text.' extra'])),
            'unparsed text' => new QueryException('mariadb', 'insert', [], $driver(['23000', 1062, VenueOccupancyService::UNIQUE_INDEX])),
        ] as $label => $exception) {
            $this->assertNull($service->conflictFrom($exception), $label);
        }
        $this->assertNotNull($service->conflictFrom(new QueryException('mariadb', 'insert', [], $driver(['23000', 1062, $text]))));
        // A driver-shaped cause outside the E6 1062 attribution is not trusted either.
        $typed = new VenueOccupancyConflictException(new QueryException('mariadb', 'insert', [], $driver(['23000', 1062, $text])));
        foreach ([
            $typed,
            new CompetitionTransactionFailureException('rolled_back', null, $typed, operationFailures: [$typed]),
            new CompetitionTransactionFailureException('rolled_back', 1062, $typed, databaseErrorSource: 'unattributed', operationFailures: [$typed]),
        ] as $failure) {
            $request = $this->request();
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertNotSame(VenueOccupancyConflictException::MESSAGE, $request->session()->get('error'));
        }
    }

    public static function uncertainOutcomes(): array
    {
        return array_map(fn ($outcome) => [$outcome], ['not_started', 'rollback_unconfirmed', 'commit_uncertain', 'committed']);
    }

    #[DataProvider('uncertainOutcomes')]
    public function test_genuine_occupancy_cause_is_recovered_only_after_confirmed_rollback(string $outcome): void
    {
        $physical = $this->physicalOccupancyFailure();
        $cause = $physical->operationFailures[0];
        $this->assertInstanceOf(QueryException::class, $cause->databaseCause);
        // Same genuine translated cause, without any extra failure, under each
        // non-confirmed authoritative outcome: the outcome always wins.
        $failure = new CompetitionTransactionFailureException($outcome, 1062, $cause,
            databaseErrorSource: 'e6_connection', operationFailures: [$cause]);
        $request = $this->request();
        $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
        $this->assertSame(ScheduleMutationResponse::message($outcome), $request->session()->get('error'));
        $this->assertSame($outcome, $response->headers->get('X-Galotxas-Schedule-Outcome'));
        $this->assertNoTechnicalLeak($request, $response);
        $request = $this->request();
        app(ScheduleMutationResponse::class)->fromRootFailure($request, $physical, []);
        $this->assertSame(VenueOccupancyConflictException::MESSAGE, $request->session()->get('error'));
    }

    public function test_legacy_schedule_handler_keeps_occupancy_message_for_translated_cause(): void
    {
        $cause = $this->physicalOccupancyFailure()->operationFailures[0];
        $handler = new class
        {
            use HandlesScheduleMutationErrors;

            public function handle(Throwable $exception): RedirectResponse
            {
                return $this->scheduleMutationError($exception);
            }
        };
        $response = $handler->handle($cause);
        $this->assertSame(VenueOccupancyConflictException::MESSAGE, $response->getSession()->get('error'));
    }

    private function physicalOccupancyFailure(): CompetitionTransactionFailureException
    {
        $match = $this->fixture();
        $failure = $this->rootFailure(fn () => app(VenueOccupancyService::class)->withConflictTranslation(
            fn () => GameMatch::create($match->only(['round_id', 'venue_id', 'home_entry_id', 'away_entry_id', 'scheduled_date']) + ['status' => 'scheduled'])
        ));
        $this->assertInstanceOf(CompetitionTransactionFailureException::class, $failure);
        $this->assertSame('rolled_back', $failure->outcome);
        $this->assertSame(VenueOccupancyConflictException::class, $failure->operationFailures[0]::class);

        return $failure;
    }

    /** Captures only the sanitized classification the adapter logs server-side. */
    private function classifications(): \ArrayObject
    {
        $seen = new \ArrayObject;
        Log::shouldReceive('error')->andReturnUsing(function ($message, $context) use ($seen): void {
            $seen[] = $context['occupancyClassification'] ?? null;
        });

        return $seen;
    }

    private function assertNoTechnicalLeak(Request $request, $response): void
    {
        $public = json_encode([$request->session()->all(), $response->headers->all()], JSON_UNESCAPED_UNICODE);
        foreach (['SQLSTATE', 'Duplicate entry', 'for key', 'insert into', 'game_matches', 'categories_', '_unique',
            'Connection:', '/srv', '.php', '#0 ', 'errorInfo', 'occupancyClassification'] as $needle) {
            $this->assertStringNotContainsString($needle, $public);
        }
    }

    public function test_preflight_occupancy_without_sql_failure_keeps_its_existing_message_after_rollback(): void
    {
        $failure = $this->rootFailure(static fn () => throw new VenueOccupancyConflictException);
        $this->assertSame(VenueOccupancyConflictException::class, $failure::class);
        $request = $this->request();
        app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
        $this->assertSame(VenueOccupancyConflictException::MESSAGE, $request->session()->get('error'));
    }

    public static function outcomes(): array
    {
        return array_map(fn ($outcome) => [$outcome], ['not_started', 'rolled_back', 'rollback_unconfirmed', 'commit_uncertain', 'committed']);
    }

    #[DataProvider('outcomes')]
    public function test_real_root_with_controlled_faults_preserves_all_five_outcomes(string $outcome): void
    {
        $round = Round::factory()->create();
        $pdo = new ScheduleMutationFaultPdo;
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        $private = static fn () => throw new RuntimeException('SQLSTATE private /srv/private.php');
        if (in_array($outcome, ['rolled_back', 'rollback_unconfirmed'], true)) {
            $pdo->afterDelete = $private;
        }
        if ($outcome === 'rollback_unconfirmed') {
            $pdo->beforeRollback = $private;
        }
        if ($outcome === 'commit_uncertain') {
            $pdo->afterCommit = $private;
        }
        if ($outcome === 'not_started') {
            DB::beginTransaction();
        }
        try {
            $failure = $this->rootFailure(function () use ($round, $outcome, $private): void {
                if ($outcome === 'committed') {
                    DB::afterCommit($private); // Injected boundary, no sports callback exists today.
                }
                DB::table('rounds')->where('id', $round->id)->delete();
            });
            // PDO-boundary injection is wrapped by Laravel and retained by E6.
            $this->assertSame($outcome, $failure->outcome);
            $request = $this->request('http://localhost/admin/seasons');
            $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame($outcome, $response->headers->get('X-Galotxas-Schedule-Outcome'));
            $this->assertSame(ScheduleMutationResponse::message($outcome), $request->session()->get('error'));
            $this->assertFalse($request->session()->has('success'));
            $this->assertTrue(Str::isUuid($response->headers->get('X-Galotxas-Incident-Id')));
            $this->assertStringNotContainsString('SQLSTATE', json_encode($request->session()->all()));
            $this->assertFalse($request->session()->get('schedule_mutation_diagnostic.retryable'));
            fwrite(STDERR, "\nB1 controlled outcome ".json_encode([
                'requested' => $outcome, 'outcome' => $response->headers->get('X-Galotxas-Schedule-Outcome'),
                'begins' => $pdo->begins, 'commits' => $pdo->commits, 'rollbacks' => $pdo->rollbacks,
                'physical_transaction' => $pdo->inTransaction(), 'laravel_level' => DB::transactionLevel(),
            ])."\n");
        } finally {
            $pdo->beforeRollback = null;
            if ($outcome === 'not_started') {
                DB::rollBack();
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertSame(in_array($outcome, ['commit_uncertain', 'committed'], true) ? 0 : 1, Round::whereKey($round->id)->count());
    }

    public static function missingRoots(): array
    {
        return [[Championship::class], [Category::class]];
    }

    #[DataProvider('missingRoots')]
    public function test_confirmed_typed_root_absence_maps_to_standard_404(string $class): void
    {
        $failure = $this->rootFailure(function () use ($class): void {
            if ($class::query()->lockForUpdate()->find(999999) === null) {
                throw ScheduleMutationConflictException::missingRoot($class, 999999);
            }
        });
        try {
            app(ScheduleMutationResponse::class)->fromRootFailure($this->request(), $failure, [$class => 999999]);
            $this->fail('Expected standard missing model');
        } catch (ModelNotFoundException $missing) {
            $this->assertSame($class, $missing->getModel());
            $this->assertSame([999999], $missing->getIds());
            $handler = app(ExceptionHandler::class);
            config(['app.debug' => false]);
            $this->assertSame(404, $handler->render($this->request(), $missing)->getStatusCode());
        }
    }

    public function test_inconsistent_or_untyped_relation_is_technical_and_never_404(): void
    {
        foreach ([(new ModelNotFoundException)->setModel(Player::class, [1]),
            (new ModelNotFoundException)->setModel(Category::class, [1]),
            new CompetitionScopeIntegrityException('private inconsistent relation'),
            ScheduleMutationConflictException::missingRoot(Category::class, 2)] as $failure) {
            $request = $this->request();
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, [Category::class => 1]);
            $this->assertSame(ScheduleMutationResponse::TECHNICAL, $request->session()->get('error'));
        }
    }

    #[DataProvider('outcomes')]
    public function test_outcome_precedes_nested_absence_domain_or_occupancy(string $outcome): void
    {
        foreach ([ScheduleMutationConflictException::missingRoot(Category::class, 1),
            ScheduleMutationConflictException::protectedCalendar(), new VenueOccupancyConflictException] as $cause) {
            $request = $this->request();
            // Deliberate extra cleanup failure rules out domain recovery even on rolled_back.
            $failure = new CompetitionTransactionFailureException($outcome, 1062, $cause,
                cleanupFailures: ['restore' => new RuntimeException('private')], databaseErrorSource: 'e6_connection', operationFailures: [$cause]);
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, [Category::class => 1]);
            $this->assertSame(ScheduleMutationResponse::message($outcome), $request->session()->get('error'));
        }
    }

    public static function sqlCodes(): array
    {
        return [[1213], [1205], [1451], [1452]];
    }

    #[DataProvider('sqlCodes')]
    public function test_controlled_signal_is_not_physical_deadlock_but_exercises_real_root_sql_classification(int $code): void
    {
        $failure = $this->rootFailure(fn () => DB::statement("SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO={$code}, MESSAGE_TEXT='controlled B1 SQL fault'"));
        $this->assertSame('rolled_back', $failure->outcome);
        $this->assertSame($code, $failure->databaseError);
        $request = $this->request();
        app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
        $this->assertSame(in_array($code, [1213, 1205]) ? ScheduleMutationResponse::CONCURRENCY : ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
    }

    public function test_isolated_precedence_contract_keeps_selected_sports_message_before_historical_rejection(): void
    {
        // Caller has retained an E6 denial, then its earlier sports guard throws.
        // This is not a generator flow and does not implement DP-3 in generators.
        $history = ScheduleMutationConflictException::protectedCalendar();
        $sports = new ScheduleGenerationException('No existen semifinales.');
        foreach ([new OfficialResultMutationBlockedException, $sports, $history,
            ScheduleMutationConflictException::protectedCup(), ScheduleMutationConflictException::leagueProvenance()] as $cause) {
            $request = $this->request();
            $failure = $this->rootFailure(static fn () => throw $cause);
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame($cause->getMessage(), $request->session()->get('error'));
        }
    }

    public function test_confirmed_rollback_wrapper_recovers_typed_absence_but_uncertainty_does_not(): void
    {
        $cause = ScheduleMutationConflictException::missingRoot(Championship::class, 42);
        foreach (['not_started', 'rollback_unconfirmed', 'commit_uncertain', 'committed'] as $outcome) {
            $request = $this->request();
            $wrapper = new CompetitionTransactionFailureException($outcome, null, $cause, operationFailures: [$cause]);
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $wrapper, [Championship::class => 42]);
            $this->assertSame(ScheduleMutationResponse::message($outcome), $request->session()->get('error'));
        }
        $this->expectException(ModelNotFoundException::class);
        app(ScheduleMutationResponse::class)->fromRootFailure($this->request(),
            new CompetitionTransactionFailureException('rolled_back', null, $cause, operationFailures: [$cause]), [Championship::class => 42]);
    }

    public function test_physical_occupancy_failure_with_injected_rollback_failure_keeps_uncertainty(): void
    {
        $match = $this->fixture();
        $pdo = new ScheduleMutationFaultPdo;
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        $pdo->beforeRollback = fn () => throw new RuntimeException('private rollback failure');
        try {
            $failure = $this->rootFailure(fn () => app(VenueOccupancyService::class)->withConflictTranslation(
                fn () => GameMatch::create($match->only(['round_id', 'venue_id', 'home_entry_id', 'away_entry_id', 'scheduled_date']) + ['status' => 'scheduled'])
            ));
            $this->assertSame('rollback_unconfirmed', $failure->outcome);
            $this->assertSame(1062, $failure->databaseError);
            $this->assertNotNull($failure->rollbackFailure);
            $request = $this->request();
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame(ScheduleMutationResponse::ROLLBACK_UNCONFIRMED, $request->session()->get('error'));
        } finally {
            $pdo->beforeRollback = null;
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $owner->setPdo($original)->setReadPdo($original);
        }
    }

    public function test_compensation_restoration_additional_causes_and_unattributed_errno_prevent_domain_recovery(): void
    {
        $cause = new VenueOccupancyConflictException;
        $private = new RuntimeException('private');
        foreach ([
            new CompetitionTransactionFailureException('rolled_back', 1062, $cause, compensationFailures: [
                ['connection' => 'mariadb', 'level' => 1, 'callback' => 0, 'exception' => $private],
            ], databaseErrorSource: 'e6_connection', operationFailures: [$cause]),
            new CompetitionTransactionFailureException('rolled_back', 1062, $cause, databaseErrorSource: 'e6_connection', operationFailures: [$cause, $private]),
            new CompetitionTransactionFailureException('rolled_back', 1062, $cause, databaseErrorSource: 'unattributed', operationFailures: [$cause]),
            new CompetitionTransactionFailureException('rolled_back', 1205, $cause, databaseErrorSource: 'unattributed', operationFailures: [$cause]),
        ] as $failure) {
            $request = $this->request();
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $this->assertSame(ScheduleMutationResponse::ROLLED_BACK, $request->session()->get('error'));
        }
    }

    public function test_known_type_with_unknown_private_message_or_sql_previous_is_not_disclosed(): void
    {
        foreach ([new \InvalidArgumentException('SQLSTATE /srv/private/file.php'),
            new ScheduleGenerationException('SQLSTATE private'),
            new ScheduleGenerationException('No existen semifinales.', previous: new \PDOException('SQLSTATE private')),
        ] as $cause) {
            $request = $this->request();
            app(ScheduleMutationResponse::class)->fromRootFailure($request, $cause, []);
            $this->assertSame(ScheduleMutationResponse::TECHNICAL, $request->session()->get('error'));
        }
    }

    public static function sportsMessages(): array
    {
        return array_map(fn ($message) => [$message], [
            'Define el género de la categoría antes de generar la Copa.',
            'No se pueden repartir puntos para un partido empatado.',
            'La categoría 42 debe tener entre 2 y 10 participantes aprobados para generar la liga.',
            'Clasifica el grupo de edad de la categoría 42 antes de generar la Copa.',
            'Clasifica el grupo de edad de la categoría 42 antes de generar la liga.',
            'Faltan pistas requeridas para la categoría 42: 1, 2. Configura sus números de pista.',
            'Falta la pista 2 obligatoria para la Final. Configura su número de pista.',
            'No hay pistas permitidas libres para Final (pistas 2, 3) en el viernes reservado de Copa. Revisa la ocupación y los números de pista.',
            'No hay pistas permitidas libres para semifinales en el viernes reservado de Copa. Revisa la ocupación y los números de pista.',
            'No hay pistas permitidas libres para 3º y 4º puesto en el viernes reservado de Copa. Revisa la ocupación y los números de pista.',
            'La retirada de Copa protege este partido y su historial.',
            'Jornada 3: No hay suficientes huecos libres para programar todas las categorías.',
        ]);
    }

    #[DataProvider('sportsMessages')]
    public function test_existing_parameterized_sports_feedback_is_preserved(string $message): void
    {
        $request = $this->request();
        app(ScheduleMutationResponse::class)->fromRootFailure($request, new ScheduleGenerationException($message), []);
        $this->assertSame($message, $request->session()->get('error'));
    }

    public function test_logger_failure_preserves_incident_and_safe_blade_fallback(): void
    {
        Log::shouldReceive('error')->once()->withArgs(function ($message, $context): bool {
            $this->assertSame('commit_uncertain', $context['outcome']);
            $this->assertArrayHasKey('operationFailures', $context);
            $this->assertArrayHasKey('cleanupFailures', $context);

            return true;
        })->andThrow(new RuntimeException('/private/log SQLSTATE'));
        $failure = new CompetitionTransactionFailureException('commit_uncertain', null, new RuntimeException('/private/source SQLSTATE'));
        $request = $this->request('https://evil.example/admin/secret');
        $log = tempnam(sys_get_temp_dir(), 'b1-logger-');
        $originalLog = ini_get('error_log');
        ini_set('error_log', $log);
        try {
            $response = app(ScheduleMutationResponse::class)->fromRootFailure($request, $failure, []);
            $fallback = file_get_contents($log);
            $this->assertStringContainsString('operationFailures', $fallback);
            $this->assertStringContainsString('cleanupFailures', $fallback);
            $this->assertStringContainsString('loggingFailure', $fallback);
            $this->assertStringContainsString($response->headers->get('X-Galotxas-Incident-Id'), $fallback);
            $this->assertStringNotContainsString('/private', $fallback);
            $this->assertStringNotContainsString('SQLSTATE', $fallback);
        } finally {
            ini_set('error_log', $originalLog);
            unlink($log);
        }
        $this->assertSame(route('admin.seasons.index'), $response->getTargetUrl());
        $this->assertSame(ScheduleMutationResponse::COMMIT_UNCERTAIN, $request->session()->get('error'));
        $this->assertSame($response->headers->get('X-Galotxas-Incident-Id'), $request->session()->get('schedule_mutation_diagnostic.incident_id'));
        $this->assertStringNotContainsString('SQLSTATE', json_encode($request->session()->all()));
    }
}
