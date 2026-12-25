<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultConcurrencyConflictException;
use App\Services\OfficializeLeagueResultService;
use App\Services\ReopenLeagueResultService;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\TestCase;

class LeagueOfficializationTransactionTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_read_committed_is_set_on_the_pinned_pdo_before_begin_and_leaves_session_default_intact(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $pdo = $this->instrument();
        $default = $pdo->query('SELECT @@tx_isolation')->fetchColumn();

        app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $this->createActiveAdmin());

        $this->assertSame('SET TRANSACTION ISOLATION LEVEL READ COMMITTED', $pdo->sql[$pdo->events[0]['sql_offset'] - 1]['sql']);
        $this->assertSame('begin', $pdo->events[0]['event']);
        $this->assertSame([1, 1, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame($pdo, DB::connection()->getPdo());
        $this->assertSame($default, $pdo->query('SELECT @@tx_isolation')->fetchColumn());
    }

    #[DataProvider('isolations')]
    public function test_emission_and_reopening_reject_ambient_transactions_without_touching_caller_work(string $isolation): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $actor = $this->createActiveAdmin();
        $pdo = $this->instrument();
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL '.$isolation);
        DB::beginTransaction();
        try {
            DB::table('users')->where('id', $actor->id)->update(['name' => 'Trabajo del propietario']);
            $before = $pdo->sql;
            foreach ([
                fn () => app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor),
                fn () => app(ReopenLeagueResultService::class)->reopen($fixture['category'], $actor, 'Reapertura'),
            ] as $call) {
                try {
                    $call();
                    $this->fail('Se admitió una transacción ajena.');
                } catch (InvalidArgumentException $error) {
                    $this->assertSame('La operación requiere una transacción raíz propia.', $error->getMessage());
                }
            }
            $this->assertSame($before, $pdo->sql);
            $this->assertSame(1, DB::transactionLevel());
            $this->assertTrue($pdo->inTransaction());
            $this->assertSame('Trabajo del propietario', $actor->fresh()->name);
            $this->assertSame([1, 0, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        } finally {
            DB::rollBack();
        }
        $this->assertSame($actor->name, $actor->fresh()->name);
        $this->assertNoOfficialAggregate();
    }

    public static function isolations(): array
    {
        return [['READ COMMITTED'], ['REPEATABLE READ']];
    }

    #[DataProvider('errors')]
    public function test_only_attributed_sql_conflicts_after_partial_writes_are_mapped(int $code, bool $conflict): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $pdo = $this->instrument();
        $injected = false;
        $pdo->afterStatement = function (string $sql) use ($code, &$injected): void {
            if (str_starts_with($sql, 'insert into `category_official_result_match_snapshots`')) {
                $injected = true;
                $this->assertDatabaseCount('category_official_result_participants', 3);
                DB::statement("SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = {$code}, MESSAGE_TEXT = 'Fallo SQL de prueba'");
            }
        };
        try {
            app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $this->createActiveAdmin());
            $this->fail('La emisión confirmó el agregado tras un fallo SQL.');
        } catch (CompetitionTransactionFailureException|OfficialResultConcurrencyConflictException $error) {
            $this->assertSame($conflict, $error instanceof OfficialResultConcurrencyConflictException);
            $failure = $conflict ? $error->getPrevious() : $error;
            $this->assertInstanceOf(CompetitionTransactionFailureException::class, $failure);
            $this->assertSame('rolled_back', $failure->outcome);
            $this->assertSame('e6_connection', $failure->databaseErrorSource);
            $this->assertSame($code, $failure->databaseError);
            $this->assertInstanceOf(QueryException::class, $failure->getPrevious());
        }
        $this->assertTrue($injected);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertNoOfficialAggregate();
    }

    public static function errors(): array
    {
        return [[1213, true], [1205, true], [1452, false], [1062, false]];
    }

    #[DataProvider('rootCollisions')]
    public function test_real_root_index_collisions_are_mapped_after_a_complete_rollback(string $index, array $state): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $actor = $this->createActiveAdmin();
        $pdo = $this->instrument();
        $inserted = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($fixture, $actor, $state, &$inserted): void {
            if ($inserted || ! str_starts_with($sql, 'insert into `category_official_results`')) {
                return;
            }
            $inserted = true;
            // Put a real conflicting row inside the same root after the version check.
            DB::table('category_official_results')->insert($state + [
                'category_id' => $fixture['category']->id, 'competition_part' => 'league',
                'officialized_at' => now(), 'officialized_by_user_id' => $actor->id,
                'officialized_by_name_snapshot' => 'Administrador de prueba', 'source_digest' => str_repeat('a', 64),
            ]);
        });
        try {
            app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
            $this->fail('Se admitió una colisión de índice.');
        } catch (OfficialResultConcurrencyConflictException $error) {
            $failure = $error->getPrevious();
            $this->assertSame('rolled_back', $failure->outcome);
            $this->assertSame('e6_connection', $failure->databaseErrorSource);
            $this->assertSame(1062, $failure->databaseError);
            $this->assertStringContainsString($index, $failure->getPrevious()->errorInfo[2]);
        }
        $this->assertTrue($inserted);
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertNoOfficialAggregate();
    }

    public static function rootCollisions(): array
    {
        return [
            'current-slot' => ['category_official_results_current_unique', ['version' => 2, 'status' => 'official']],
            'ordinal' => ['category_official_results_version_unique', ['version' => 1, 'status' => 'reopened',
                'reopened_at' => '2027-01-01 10:00:00', 'reopened_by_name_snapshot' => 'Administrador de prueba',
                'reopen_reason' => 'Reapertura de prueba']],
        ];
    }

    public function test_unattributed_sql_errno_is_never_translated_to_a_recoverable_conflict(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $pdo = $this->instrument();
        $fault = new PDOException('Fallo de preparación de prueba');
        $fault->errorInfo = ['40001', 1213, 'Fallo de prueba sin ejecución PDO'];
        $wroteSnapshots = false;
        $pdo->afterStatement = static function (string $sql) use (&$wroteSnapshots): void {
            if (str_starts_with($sql, 'insert into `category_official_result_match_snapshots`')) {
                $wroteSnapshots = true;
            }
        };
        Event::listen(StatementPrepared::class, function (StatementPrepared $event) use ($fault, &$wroteSnapshots): void {
            if ($wroteSnapshots && str_contains($event->statement->queryString, 'from `category_official_result_sources`')) {
                throw $fault;
            }
        });
        try {
            app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $this->createActiveAdmin());
            $this->fail('Se ocultó un error de preparación.');
        } catch (CompetitionTransactionFailureException $error) {
            $this->assertSame('rolled_back', $error->outcome);
            $this->assertSame('unattributed', $error->databaseErrorSource);
            $this->assertSame(1213, $error->databaseError);
        } finally {
            Event::forget(StatementPrepared::class);
        }
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertNoOfficialAggregate();
    }

    public function test_real_category_lock_timeout_rolls_back_and_preserves_the_concurrency_contract(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $actor = $this->createActiveAdmin();
        $blocker = DB::build(config('database.connections.'.config('database.default')));
        try {
            $blocker->beginTransaction();
            $blocker->table('categories')->where('id', $fixture['category']->id)->lockForUpdate()->get();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
                $this->fail('Se esperaba el timeout real de MariaDB.');
            } catch (OfficialResultConcurrencyConflictException $error) {
                $failure = $error->getPrevious();
                $this->assertSame('rolled_back', $failure->outcome);
                $this->assertSame('e6_connection', $failure->databaseErrorSource);
                $this->assertSame(1205, $failure->databaseError);
            }
            $this->assertNoOfficialAggregate();
        } finally {
            $blocker->rollBack();
            $blocker->disconnect();
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    public function test_lost_commit_ack_is_propagated_without_replay(): void
    {
        $fixture = $this->createReadySinglesLeague(instrumented: true);
        $pdo = $this->instrument();
        $pdo->afterCommit = static fn () => throw new RuntimeException('Fallo controlado al devolver el ACK');
        try {
            app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $this->createActiveAdmin());
            $this->fail('Se ocultó la incertidumbre del COMMIT.');
        } catch (CompetitionTransactionFailureException $error) {
            $this->assertSame('commit_uncertain', $error->outcome);
            $this->assertNull($error->databaseError);
        }
        $this->assertSame([1, 1, 0], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertDatabaseCount('category_official_results', 1);
        $this->assertDatabaseCount('category_official_result_sources', 1);
    }

    private function instrument(): AncestorConcurrencyPdo
    {
        $pdo = new AncestorConcurrencyPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);

        return $pdo;
    }

    private function assertNoOfficialAggregate(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        foreach (['category_official_results', 'category_official_result_sources', 'category_official_result_participants',
            'category_official_league_rows', 'category_official_result_match_snapshots'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }
}
