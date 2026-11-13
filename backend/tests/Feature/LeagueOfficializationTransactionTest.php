<?php

namespace Tests\Feature;

use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Exceptions\OfficialResultTransactionInvalidatedException;
use App\Services\OfficializeLeagueResultService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class LeagueOfficializationTransactionTest extends TestCase
{
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    #[DataProvider('boundaries')]
    public function test_isolation_is_set_before_root_begin_and_never_inside_an_ambient_transaction(bool $ambient): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $default = DB::selectOne('SELECT @@tx_isolation AS value')->value;
        $levels = [];
        DB::connection()->beforeExecuting(function (string $sql) use (&$levels): void {
            if (str_starts_with($sql, 'SET TRANSACTION')) {
                $this->assertSame('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $sql);
                $levels[] = DB::transactionLevel();
            }
        });
        if ($ambient) {
            DB::beginTransaction();
        }
        app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
        $this->assertSame($ambient ? [] : [0], $levels);
        $this->assertSame($ambient ? 1 : 0, DB::transactionLevel());
        $this->assertSame($default, DB::selectOne('SELECT @@tx_isolation AS value')->value);
        if ($ambient) {
            DB::rollBack();
            $this->assertNoOfficialAggregate();
        }
    }

    public static function boundaries(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('conflicts')]
    public function test_conflicts_after_partial_inserts_are_controlled_in_root_and_invalidate_all_ambient_work(bool $ambient, int $code): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $name = $actor->name;
        if ($ambient) {
            DB::beginTransaction();
            DB::table('users')->where('id', $actor->id)->update(['name' => 'No debe persistir']);
        }
        $fired = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($code, &$fired): void {
            if (! $fired && str_starts_with($sql, 'insert into `category_official_result_match_snapshots`')) {
                $fired = true;
                $this->assertDatabaseCount('category_official_results', 1);
                $this->assertDatabaseCount('category_official_league_rows', 3);
                DB::statement("SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = {$code}, MESSAGE_TEXT = 'Concurrency failure'");
            }
        });
        $this->withoutExceptionHandling();
        try {
            $response = $this->actingAs($actor)->post(route('admin.categories.official-results.league.officialize', $fixture['category']));
            $this->assertFalse($ambient, 'La invalidación externa no debe convertirse en un redirect recuperable.');
            $response->assertRedirect(route('admin.categories.show', $fixture['category']))
                ->assertSessionHas('error', (new OfficialResultConcurrencyConflictException)->getMessage());
        } catch (OfficialResultTransactionInvalidatedException $exception) {
            $this->assertTrue($ambient);
            $this->assertInstanceOf(\RuntimeException::class, $exception);
        }
        $this->assertTrue($fired);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertSame($name, $actor->fresh()->name);
        $this->assertNoOfficialAggregate();
    }

    public static function conflicts(): array
    {
        return [[false, 1213], [false, 1205], [true, 1213], [true, 1205]];
    }

    #[DataProvider('boundaries')]
    public function test_real_category_lock_timeout_rolls_back_and_preserves_the_concurrency_contract(bool $ambient): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $blocker = DB::build(config('database.connections.'.config('database.default')));
        try {
            $blocker->beginTransaction();
            $blocker->table('categories')->where('id', $fixture['category']->id)->lockForUpdate()->get();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            if ($ambient) {
                DB::beginTransaction();
            }
            try {
                app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
                $this->fail('Se esperaba el timeout real de MariaDB.');
            } catch (OfficialResultConcurrencyConflictException|OfficialResultTransactionInvalidatedException $exception) {
                $this->assertSame($ambient ? OfficialResultTransactionInvalidatedException::class : OfficialResultConcurrencyConflictException::class, $exception::class);
                $cause = $exception->getPrevious();
                while ($cause !== null && ($cause->errorInfo[1] ?? null) !== 1205) {
                    $cause = $cause->getPrevious();
                }
                $this->assertNotNull($cause, 'Debe conservarse la causa MariaDB 1205, incluido su wrapper.');
            }
            $this->assertSame(0, DB::transactionLevel());
            $this->assertNoOfficialAggregate();
        } finally {
            $blocker->rollBack();
            $blocker->disconnect();
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    public function test_unrelated_sql_failure_is_propagated_and_the_aggregate_is_rolled_back(): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_starts_with($sql, 'insert into `category_official_result_match_snapshots`')) {
                DB::statement("SIGNAL SQLSTATE '23000' SET MYSQL_ERRNO = 1452, MESSAGE_TEXT = 'category_official_results_current_unique: unrelated integrity failure'");
            }
        });
        try {
            app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
            $this->fail('No debe ocultarse un error SQL ajeno a concurrencia.');
        } catch (QueryException $exception) {
            $this->assertSame(1452, $exception->errorInfo[1]);
        }
        $this->assertNoOfficialAggregate();
    }

    private function assertNoOfficialAggregate(): void
    {
        foreach (['category_official_results', 'category_official_league_rows', 'category_official_result_match_snapshots'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }
}
