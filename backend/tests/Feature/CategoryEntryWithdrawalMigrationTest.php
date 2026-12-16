<?php

namespace Tests\Feature;

use App\Models\CategoryEntry;
use App\Services\CategoryEntryService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\ManagesLeagueProvenanceSchema;
use Tests\Concerns\ManagesResultRevisionSchema;
use Tests\TestCase;
use Throwable;

class CategoryEntryWithdrawalMigrationTest extends TestCase
{
    use DatabaseTruncation;
    use ManagesLeagueProvenanceSchema;
    use ManagesResultRevisionSchema;

    private const MIGRATION = '2026_11_08_000000_create_category_entry_withdrawals_tables.php';

    private const TABLES = ['category_entry_withdrawal_matches', 'category_entry_withdrawals'];

    private bool $restoreSchema = false;

    /**
     * The migration is DDL and forward-only, so these tests run without a wrapping
     * transaction and restore the schema themselves.
     */
    protected function tearDown(): void
    {
        try {
            if ($this->restoreSchema) {
                $this->dropTables();
                DB::table('category_entries')
                    ->where('status', CategoryEntryService::WITHDRAWN)
                    ->update(['status' => CategoryEntryService::APPROVED]);
                $this->migration()->up();
                $this->restoreProvenanceSchema();
                $this->restoreResultRevisionSchema();
                $versions = require database_path('migrations/2026_12_16_000000_create_withdrawal_confirmation_versions.php');
                $versions->up();
            }

            static::$allTables = [];
            $this->truncateTablesForAllConnections();
        } catch (Throwable $restoration) {
            // A later test must rebuild rather than reuse a partial schema.
            RefreshDatabaseState::$migrated = false;
            static::$allTables = [];
            throw new RuntimeException(
                'Worker con schema incompleto; restauración fallida. Estado original: '
                .$this->status()->message().'; restauración: '.$restoration->getMessage(),
                previous: $restoration,
            );
        } finally {
            parent::tearDown();
        }
    }

    public function test_schema_has_the_expected_keys_unique_indexes_and_checks(): void
    {
        $rules = collect(DB::select(
            'SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE '
            .'FROM information_schema.REFERENTIAL_CONSTRAINTS '
            .'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?) ORDER BY TABLE_NAME, CONSTRAINT_NAME',
            self::TABLES
        ))->map(fn ($rule): string => "{$rule->TABLE_NAME}.{$rule->CONSTRAINT_NAME} -> {$rule->REFERENCED_TABLE_NAME} {$rule->DELETE_RULE}")
            ->sort()->values()->all();

        $this->assertSame([
            'category_entry_withdrawal_matches.category_entry_withdrawal_matches_game_match_id_foreign -> game_matches CASCADE',
            'category_entry_withdrawal_matches.category_entry_withdrawal_matches_previous_submitted_by_foreign -> users RESTRICT',
            'category_entry_withdrawal_matches.category_entry_withdrawal_matches_previous_validated_by_foreign -> users RESTRICT',
            'category_entry_withdrawal_matches.category_entry_withdrawal_matches_withdrawal_id_foreign -> category_entry_withdrawals CASCADE',
            'category_entry_withdrawal_matches.entry_withdrawal_matches_previous_winner_foreign -> category_entries CASCADE',
            'category_entry_withdrawals.category_entry_withdrawals_actor_user_id_foreign -> users RESTRICT',
            'category_entry_withdrawals.category_entry_withdrawals_affected_player_id_foreign -> players RESTRICT',
            'category_entry_withdrawals.category_entry_withdrawals_category_entry_id_foreign -> category_entries CASCADE',
        ], $rules);

        foreach ([
            'category_entry_withdrawals' => ['category_entry_withdrawals_entry_unique', 'category_entry_id'],
            'category_entry_withdrawal_matches' => ['category_entry_withdrawal_matches_match_unique', 'game_match_id'],
        ] as $table => [$name, $column]) {
            $index = collect(DB::select("SHOW INDEX FROM {$table} WHERE Key_name = ?", [$name]));
            $this->assertSame([$column], $index->pluck('Column_name')->all(), $name);
            $this->assertSame(0, (int) $index->first()->Non_unique);
        }

        $checks = collect(DB::select(
            'SELECT CONSTRAINT_NAME FROM information_schema.CHECK_CONSTRAINTS '
            .'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?) ORDER BY CONSTRAINT_NAME',
            self::TABLES
        ))->pluck('CONSTRAINT_NAME')->sort()->values()->all();

        $this->assertSame([
            'category_entry_withdrawal_matches_action_check',
            'category_entry_withdrawals_digest_check',
            'category_entry_withdrawals_reason_check',
        ], $checks);

        // No withdrawal timestamp is duplicated on the entry and GameMatch keeps its statuses.
        $this->assertFalse(Schema::hasColumn('category_entries', 'withdrawn_at'));
        $this->assertFalse(Schema::hasColumn('game_matches', 'withdrawal_id'));
    }

    public function test_preflight_rejects_withdrawn_entries_without_evidence_and_repairs_nothing(): void
    {
        $this->dropTables();
        $approved = CategoryEntry::factory()->playerEntry()->create(['status' => CategoryEntryService::APPROVED]);
        $orphan = CategoryEntry::factory()->playerEntry()->create(['status' => CategoryEntryService::WITHDRAWN]);
        $before = DB::table('category_entries')->orderBy('id')->get();

        try {
            $this->migration()->up();
            $this->fail('El preflight debía abortar.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("(ids={$orphan->id})", $exception->getMessage());
        }

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertEquals($before, DB::table('category_entries')->orderBy('id')->get());
    }

    public function test_existing_entries_are_preserved_when_the_tables_are_created(): void
    {
        $this->dropTables();
        foreach (['approved', 'pending'] as $status) {
            CategoryEntry::factory()->playerEntry()->create(['status' => $status]);
        }
        $before = DB::table('category_entries')->orderBy('id')->get();

        $this->migration()->up();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertEquals($before, DB::table('category_entries')->orderBy('id')->get());
    }

    public function test_existing_tables_abort_and_rollback_is_refused(): void
    {
        try {
            $this->migration()->up();
            $this->fail('Una segunda ejecución debía abortar.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ya existen tablas incompatibles', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('forward-only');
        $this->migration()->down();
    }

    public function test_each_create_has_its_ownership_marker_before_any_later_statement(): void
    {
        $this->dropTables();
        $observed = [];
        DB::listen(function (QueryExecuted $query) use (&$observed): void {
            if (preg_match('/^create table `(category_entry_withdrawals|category_entry_withdrawal_matches)`/i', $query->sql, $match)) {
                // The event runs immediately after real MariaDB CREATE, before any ALTER.
                $observed[$match[1]] = $this->tableComment($match[1]);
                $this->assertStringContainsString(" comment = '{$observed[$match[1]]}'", $query->sql);
            }
        });

        $this->migration()->up();

        $this->assertCount(2, $observed);
        $this->assertMatchesRegularExpression('/^galotxas:g02a:entry-withdrawals:[0-9a-f]{32}$/', $observed['category_entry_withdrawals']);
        $this->assertSame($observed['category_entry_withdrawals'], $observed['category_entry_withdrawal_matches']);
    }

    #[DataProvider('failurePoints')]
    public function test_injected_statement_failures_clean_owned_ddl_and_allow_retry(string $statement, array $existingTables): void
    {
        $this->dropTables();
        $before = DB::table('category_entries')->orderBy('id')->get();
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use ($statement, $existingTables, &$armed): void {
            if (! $armed || ! str_starts_with($sql, $statement)) {
                return;
            }
            $armed = false;
            $this->assertEqualsCanonicalizing($existingTables, array_values(array_filter(self::TABLES, Schema::hasTable(...))));
            throw new RuntimeException('Fallo de sentencia simulado.');
        });

        $migration = $this->migration();
        try {
            $migration->up();
            $this->fail('La inyección debía interrumpir la migración.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Fallo de sentencia simulado.', $exception->getMessage());
        } finally {
            $armed = false;
        }

        foreach (self::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $migration->up();
        $this->test_schema_has_the_expected_keys_unique_indexes_and_checks();
        $this->assertEquals($before, DB::table('category_entries')->orderBy('id')->get());
    }

    public static function failurePoints(): array
    {
        return [
            'before first CREATE' => ['create table `category_entry_withdrawals`', []],
            'first FK after first CREATE' => ['alter table `category_entry_withdrawals` add constraint', ['category_entry_withdrawals']],
            'first CHECK after both CREATEs' => ['ALTER TABLE `category_entry_withdrawals`', self::TABLES],
            'second CHECK after first CHECK succeeds' => ['ALTER TABLE `category_entry_withdrawal_matches`', self::TABLES],
        ];
    }

    public function test_real_mariadb_foreign_key_failure_cleans_both_tables_and_allows_retry(): void
    {
        $this->dropTables();
        // MariaDB 11.4 FK names are unique within the schema. This is a real DDL
        // failure during the second table's constraints, not a simulated exception.
        Schema::create('withdrawal_migration_failure_fixture', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('entry_id');
            $table->foreign('entry_id', 'entry_withdrawal_matches_previous_winner_foreign')
                ->references('id')->on('category_entries')->cascadeOnDelete();
        });

        try {
            try {
                $this->migration()->up();
                $this->fail('MariaDB debía rechazar el nombre de FK duplicado.');
            } catch (QueryException $exception) {
                $this->assertSame(1005, $exception->errorInfo[1]);
                $this->assertStringContainsString('entry_withdrawal_matches_previous_winner_foreign', $exception->getSql());
            }
            foreach (self::TABLES as $table) {
                $this->assertFalse(Schema::hasTable($table), $table);
            }
            $this->assertTrue(Schema::hasTable('withdrawal_migration_failure_fixture'));
        } finally {
            Schema::dropIfExists('withdrawal_migration_failure_fixture');
        }

        $this->migration()->up();
        $this->test_schema_has_the_expected_keys_unique_indexes_and_checks();
    }

    #[DataProvider('foreignTables')]
    public function test_a_table_created_after_preflight_by_another_writer_is_never_cleaned(string $table, string $marker): void
    {
        $this->dropTables();
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use ($table, $marker, &$armed): void {
            if (! $armed || ! str_starts_with($sql, "create table `{$table}`")) {
                return;
            }
            $armed = false;
            // Simulated timing of another writer; the colliding table and CREATE
            // failure are real MariaDB DDL. Never copy this run's ownership token.
            DB::statement("CREATE TABLE `{$table}` (`id` BIGINT PRIMARY KEY, `preserved` VARCHAR(30)) COMMENT = '{$marker}'");
            DB::table($table)->insert(['id' => 1, 'preserved' => 'preserve-me']);
        });

        try {
            $this->migration()->up();
            $this->fail('El CREATE debía colisionar con la tabla ajena.');
        } catch (QueryException $exception) {
            $this->assertSame(1050, $exception->errorInfo[1]);
        } finally {
            $armed = false;
        }

        $this->assertSame($marker, $this->tableComment($table));
        $this->assertSame('preserve-me', DB::table($table)->sole()->preserved);
        foreach (array_diff(self::TABLES, [$table]) as $other) {
            $this->assertFalse(Schema::hasTable($other), $other);
        }

        $this->expectExceptionMessage('ya existen tablas incompatibles');
        $this->migration()->up();
    }

    public static function foreignTables(): array
    {
        $cases = [];
        foreach (self::TABLES as $table) {
            $cases[$table.' unmarked'] = [$table, ''];
            $cases[$table.' another run'] = [$table, 'galotxas:g02a:entry-withdrawals:'.str_repeat('0', 32)];
        }

        return $cases;
    }

    public function test_preflight_preserves_an_unmarked_existing_table_and_its_rows(): void
    {
        $this->dropTables();
        Schema::create('category_entry_withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->string('preserved');
        });
        DB::table('category_entry_withdrawals')->insert(['preserved' => 'preserve-me']);

        try {
            $this->migration()->up();
            $this->fail('El preflight debía rechazar la tabla preexistente.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ya existen tablas incompatibles', $exception->getMessage());
        }

        $this->assertSame('', $this->tableComment('category_entry_withdrawals'));
        $this->assertSame('preserve-me', DB::table('category_entry_withdrawals')->sole()->preserved);
        $this->assertFalse(Schema::hasTable('category_entry_withdrawal_matches'));
    }

    public function test_failed_cleanup_preserves_partial_tables_and_requires_manual_recovery(): void
    {
        $this->dropTables();
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_starts_with($sql, 'ALTER TABLE `category_entry_withdrawals`')) {
                throw new RuntimeException('Fallo de CHECK simulado.');
            }
            if ($armed && str_starts_with($sql, 'drop table')) {
                throw new RuntimeException('Fallo de DROP simulado.');
            }
        });

        try {
            $this->migration()->up();
            $this->fail('La limpieza debía fallar.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('recuperación manual autorizada', $exception->getMessage());
            $this->assertStringContainsString('Fallo de DROP simulado.', $exception->getMessage());
            $this->assertSame('Fallo de CHECK simulado.', $exception->getPrevious()->getMessage());
        } finally {
            $armed = false;
        }

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->expectExceptionMessage('ya existen tablas incompatibles');
        $this->migration()->up();
    }

    private function tableComment(string $table): string
    {
        return DB::selectOne(
            'SELECT TABLE_COMMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        )->TABLE_COMMENT;
    }

    private function dropTables(): void
    {
        $this->restoreSchema = true;
        $this->suspendResultRevisionSchema();
        $this->suspendProvenanceSchema();
        Schema::dropIfExists('category_entry_withdrawal_confirmation_versions');
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION);
    }
}
