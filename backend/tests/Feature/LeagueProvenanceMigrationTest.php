<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Services\OfficializeLeagueResultService;
use App\Services\ReopenLeagueResultService;
use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\ExecutionJournalException;
use App\Support\Migrations\LeagueProvenanceMigration;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Concerns\ManagesLeagueProvenanceSchema;
use Tests\Concerns\ManagesResultRevisionSchema;
use Tests\Support\LeagueProvenanceFaultRunner;
use Tests\TestCase;
use Throwable;

class LeagueProvenanceMigrationTest extends TestCase
{
    use CreatesLeagueProvenanceFixtures;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;
    use ManagesLeagueProvenanceSchema;
    use ManagesResultRevisionSchema;

    private bool $schemaDirty = false;

    private string $journalDirectory;

    private string $originalJournalDirectory;

    private array $originalMigrationRow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalJournalDirectory = config('league_provenance_migration.journal_directory');
        $this->originalMigrationRow = (array) DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->sole();
        $this->journalDirectory = $this->originalJournalDirectory.'/case-'.bin2hex(random_bytes(8));
        mkdir($this->journalDirectory, 0700);
        config(['league_provenance_migration.journal_directory' => $this->journalDirectory]);
    }

    protected function tearDown(): void
    {
        try {
            config(['league_provenance_migration.journal_directory' => $this->originalJournalDirectory]);
            if ($this->schemaDirty) {
                $this->assertIsolatedProvenanceDatabase();
                $this->suspendResultRevisionSchema();
                // Explicit fixture disposal, including deliberate foreign,
                // populated or corrupted schemas. Not migration compensation.
                Schema::dropIfExists('b2c2_external_consumer');
                Schema::dropIfExists('b2c2_constraint_collision');
                foreach (array_reverse(LeagueProvenanceMigration::TABLES) as $table) {
                    Schema::dropIfExists($table);
                }
                $this->restoreProvenanceSchema();
            }
            DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->delete();
            DB::table('migrations')->insert($this->originalMigrationRow);
            $this->restoreResultRevisionSchema();
            static::$allTables = [];
            $this->truncateTablesForAllConnections();
        } catch (Throwable $restoration) {
            RefreshDatabaseState::$migrated = false;
            static::$allTables = [];
            throw new RuntimeException('Worker no reutilizable: '.$this->status()->message().'; restauración: '.$restoration->getMessage(), previous: $restoration);
        } finally {
            if (getenv('KEEP_B2C2_TEST_JOURNALS') !== '1') {
                foreach (glob($this->journalDirectory.'/*') as $file) {
                    unlink($file);
                }
                rmdir($this->journalDirectory);
            }
            parent::tearDown();
        }
    }

    public function test_creation_preserves_all_existing_schema_data_official_bytes_and_migration_rows(): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
        app(ReopenLeagueResultService::class)->reopen($fixture['category'], $actor, 'Preservación v1 en migración CREATE-only');
        app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $actor);
        $this->removeSchema();
        $before = $this->provenanceSnapshot();
        $schemaBefore = $this->historicalSchemas();
        $runner = $this->runner();
        $runner->fault = function (string $state, ?string $table): void {
            if ($state === 'before_create') {
                $events = $this->events();
                $this->assertSame('prepared', $events[0]['state']);
                $this->assertSame('create_intent', end($events)['state']);
                $this->assertSame(LeagueProvenanceMigration::DESIGN_SHA256, $events[0]['approved_design_sha256']);
                $this->assertSame(LeagueProvenanceMigration::EFFECTIVE_SQL_SHA256, $events[0]['effective_sql_sha256']);
                $this->assertSame('galotxas_testing', $events[0]['target']['database']);
                $this->assertSame(5, $events[0]['lock_wait_timeout']);
                $this->assertSame($table, end($events)['details']['table']);
            }
        };
        $runner->up();
        $this->assertSame(3, $runner->createCalls);
        $this->assertCompleteProvenanceSchema();
        $after = $this->provenanceSnapshot();
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            unset($after[$table]);
        }
        $this->assertSame($before, $after);
        $this->assertSame($schemaBefore, $this->historicalSchemas());
        $events = $this->events();
        $this->assertSame('schema_verified_awaiting_laravel_record', end($events)['state']);
        $this->assertSame(range(1, count($events)), array_column($events, 'sequence'));
    }

    #[DataProvider('ddlBoundaries')]
    public function test_failure_before_and_after_every_create_compensates_only_confirmed_empty_tables(string $when, string $target, int $creates): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = static function (string $state, ?string $table) use ($when, $target): void {
            if ($state === $when && $table === $target) {
                throw new RuntimeException('Injected boundary failure');
            }
        };
        try {
            $runner->up();
            $this->fail('La inyección debía fallar.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Injected boundary failure', $failure->getMessage());
        }
        $this->assertSame($creates, $runner->createCalls);
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $events = $this->events();
        $this->assertSame('compensated', end($events)['state']);
        $this->assertSame($creates, count(array_filter($events, fn ($e) => $e['state'] === 'drop_confirmed')));
        $this->runner()->up();
        $this->assertCompleteProvenanceSchema();
    }

    public static function ddlBoundaries(): array
    {
        $cases = [];
        foreach (LeagueProvenanceMigration::TABLES as $i => $table) {
            $cases['before '.$table] = ['before_create', $table, $i];
            $cases['after '.$table] = ['after_create', $table, $i + 1];
        }

        return $cases;
    }

    public function test_failed_pre_ddl_journal_write_causes_zero_creates(): void
    {
        $this->removeSchema();
        $runner = new LeagueProvenanceFaultRunner(LeagueProvenanceMigration::connect(), new ExecutionJournal($this->journalDirectory.'/missing/path'));
        try {
            $runner->up();
            $this->fail('El journal debía fallar.');
        } catch (ExecutionJournalException $failure) {
            $this->assertStringContainsString('directorio', $failure->getMessage());
        }
        $this->assertSame(0, $runner->createCalls);
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
    }

    public function test_journal_failure_after_confirmed_create_preserves_schema_without_cleanup(): void
    {
        $this->removeSchema();
        $journal = new class($this->journalDirectory) extends ExecutionJournal
        {
            public function record(string $state, array $details = []): void
            {
                if ($state === 'create_confirmed') {
                    throw new ExecutionJournalException('Injected fsync failure');
                }
                parent::record($state, $details);
            }
        };
        $runner = new LeagueProvenanceFaultRunner(LeagueProvenanceMigration::connect(), $journal);
        try {
            $runner->up();
            $this->fail('El journal debía fallar.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('resultado incierto', $failure->getMessage());
        }
        $this->assertSame(1, $runner->createCalls);
        $this->assertTrue(Schema::hasTable(LeagueProvenanceMigration::TABLES[0]));
        $this->assertFalse(Schema::hasTable(LeagueProvenanceMigration::TABLES[1]));
        $events = $this->events();
        $this->assertSame('outcome_unknown', end($events)['state']);
    }

    public function test_failure_to_write_the_prepared_token_leaves_zero_creates_and_blocks_reuse_of_partial_journal(): void
    {
        $this->removeSchema();
        $journal = new class($this->journalDirectory) extends ExecutionJournal
        {
            public function record(string $state, array $details = []): void
            {
                throw new ExecutionJournalException('Injected prepared token write/fsync failure');
            }
        };
        $runner = new LeagueProvenanceFaultRunner(LeagueProvenanceMigration::connect(), $journal);
        try {
            $runner->up();
            $this->fail('El token no persistido debe impedir DDL.');
        } catch (ExecutionJournalException $failure) {
            $this->assertStringContainsString('token write/fsync', $failure->getMessage());
        }
        $this->assertSame(0, $runner->createCalls);
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->expectExceptionMessage('Journal vacío/ilegible');
        $this->runner()->up();
    }

    #[DataProvider('collisionTables')]
    public function test_preflight_preserves_any_existing_table_or_view(string $table, string $kind): void
    {
        $this->removeSchema();
        $pdo = DB::connection()->getPdo();
        $pdo->exec($kind === 'view' ? "CREATE VIEW `{$table}` AS SELECT 42 AS preserved" : "CREATE TABLE `{$table}` (preserved INT) COMMENT='foreign'");
        if ($kind === 'table') {
            DB::table($table)->insert(['preserved' => 42]);
        }
        $runner = $this->runner();
        try {
            $runner->up();
            $this->fail('El preflight debía rechazar la colisión.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('ya existen', $failure->getMessage());
        } finally {
            $this->assertSame(42, (int) DB::table($table)->value('preserved'));
            if ($kind === 'view') {
                $pdo->exec("DROP VIEW `{$table}`");
            }
        }
        $this->assertSame(0, $runner->createCalls);
        $this->assertSame([], glob($this->journalDirectory.'/*.jsonl'));
    }

    public static function collisionTables(): array
    {
        $cases = [];
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            foreach (['table', 'view'] as $kind) {
                $cases[$table.' '.$kind] = [$table, $kind];
            }
        }

        return $cases;
    }

    public function test_collision_after_preflight_never_drops_the_foreign_table(): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = function (string $state, ?string $table): void {
            if ($state === 'before_create' && $table === LeagueProvenanceMigration::TABLES[1]) {
                DB::statement("CREATE TABLE `{$table}` (preserved INT) COMMENT='foreign'");
                DB::table($table)->insert(['preserved' => 42]);
            }
        };
        try {
            $runner->up();
            $this->fail('MariaDB debía rechazar CREATE duplicado.');
        } catch (PDOException $failure) {
            $this->assertSame(1050, $failure->errorInfo[1]);
        }
        $this->assertFalse(Schema::hasTable(LeagueProvenanceMigration::TABLES[0]));
        $this->assertSame(42, (int) DB::table(LeagueProvenanceMigration::TABLES[1])->value('preserved'));
    }

    #[DataProvider('unsafeCleanup')]
    public function test_cleanup_failure_populated_foreign_or_consumed_table_requires_manual_recovery(string $mode): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = function (string $state, ?string $table) use ($mode): void {
            if ($state === 'after_create' && $table === LeagueProvenanceMigration::TABLES[0]) {
                if ($mode === 'populated') {
                    $this->genesis();
                } elseif ($mode === 'foreign marker') {
                    DB::statement("ALTER TABLE `{$table}` COMMENT='foreign'");
                } elseif ($mode === 'foreign consumer') {
                    DB::statement("CREATE TABLE b2c2_external_consumer (genesis_id BIGINT UNSIGNED, FOREIGN KEY (genesis_id) REFERENCES {$table}(id))");
                }
                throw new RuntimeException('Original boundary failure');
            }
            if ($state === 'before_cleanup' && $mode === 'cleanup failure') {
                throw new RuntimeException('Injected DROP failure');
            }
        };
        try {
            $runner->up();
            $this->fail('La recuperación automática debía rechazarse.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('recuperación manual autorizada', $failure->getMessage());
            $this->assertSame('Original boundary failure', $failure->getPrevious()->getMessage());
        }
        $this->assertTrue(Schema::hasTable(LeagueProvenanceMigration::TABLES[0]));
        $this->assertSame($mode === 'populated' ? 1 : 0, DB::table(LeagueProvenanceMigration::TABLES[0])->count());
        $this->expectExceptionMessage('recuperación manual autorizada');
        $this->runner()->up();
    }

    public static function unsafeCleanup(): array
    {
        return [['cleanup failure'], ['populated'], ['foreign marker'], ['foreign consumer']];
    }

    public function test_compensation_locks_out_inserts_between_its_empty_check_and_drop(): void
    {
        $this->removeSchema();
        $category = Category::factory()->create();
        $writer = LeagueProvenanceMigration::connect();
        $writer->exec('SET SESSION lock_wait_timeout=1');
        $runner = $this->runner();
        $blocked = false;
        $runner->fault = function (string $state) use ($category, $writer, &$blocked): void {
            if ($state === 'after_create') {
                throw new RuntimeException('Trigger compensation');
            }
            if ($state === 'before_drop') {
                try {
                    $writer->exec("INSERT INTO league_category_geneses (category_id,boundary_kind,boundary_origin,recorded_at,writer_version,actor_kind,actor_system_key,genesis_payload,genesis_digest) VALUES ({$category->id},'empty_instrumented','category_creation','2026-11-14 09:00:00','test','system','concurrent-test','{}','".str_repeat('a', 64)."')");
                    $this->fail('El writer debe esperar al lock de compensación.');
                } catch (PDOException $failure) {
                    $this->assertSame(1205, $failure->errorInfo[1]);
                    $blocked = true;
                }
            }
        };
        try {
            $runner->up();
            $this->fail('La frontera debía fallar.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Trigger compensation', $failure->getMessage());
        }
        $this->assertTrue($blocked);
        $this->assertFalse(Schema::hasTable(LeagueProvenanceMigration::TABLES[0]));
    }

    #[DataProvider('connectionLossPoints')]
    public function test_runner_stops_without_replay_when_killed_before_create_or_after_acknowledged_create(bool $createAcknowledged, int $index): void
    {
        $this->removeSchema();
        $reconnections = 0;
        DB::connection()->setReconnector(function () use (&$reconnections): void {
            $reconnections++;
            throw new RuntimeException('Laravel reconnector must not run');
        });
        $runner = $this->runner();
        $runner->createFault = static function (string $sql, PDO $pdo) use ($createAcknowledged, $index): void {
            if (! str_contains($sql, 'CREATE TABLE '.LeagueProvenanceMigration::TABLES[$index].' (')) {
                $pdo->exec($sql);

                return;
            }
            if ($createAcknowledged) {
                $pdo->exec($sql);
            }
            $id = $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
            $killer = LeagueProvenanceMigration::connect();
            $killer->exec('KILL CONNECTION '.(int) $id);
            // Real transport failure, injected at a wrapper boundary. In the
            // acknowledged branch exec(CREATE) ALREADY returned successfully;
            // SELECT 1 fails after KILL. This is not a real lost CREATE ACK or
            // an interruption during a running CREATE. runner->up() is called
            // directly here, without Laravel Migrator.
            if ($createAcknowledged) {
                $pdo->query('SELECT 1');
            } else {
                $pdo->exec($sql);
            }
        };
        try {
            $runner->up();
            $this->fail('La pérdida de conexión debía detener la migración.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('resultado incierto', $failure->getMessage());
            $this->assertInstanceOf(PDOException::class, $failure->getPrevious());
            $this->assertContains((int) $failure->getPrevious()->errorInfo[1], [2006, 2013]);
        }
        $this->assertSame($index + 1, $runner->createCalls);
        $this->assertSame(0, $reconnections);
        foreach (LeagueProvenanceMigration::TABLES as $i => $table) {
            $this->assertSame($i < $index || ($i === $index && $createAcknowledged), Schema::hasTable($table));
        }
        $events = $this->events();
        $this->assertSame('outcome_unknown', end($events)['state']);
        $this->assertSame($index + 1, count(array_filter($events, fn ($e) => $e['state'] === 'create_intent')));
        $this->assertSame(0, count(array_filter($events, fn ($e) => str_starts_with($e['state'], 'drop_'))));
        $retry = $this->runner();
        try {
            $retry->up();
            $this->fail('Un journal incierto exige recuperación incluso sin tablas visibles.');
        } catch (ExecutionJournalException $failure) {
            $this->assertStringContainsString('recuperación manual autorizada', $failure->getMessage());
        }
        $this->assertSame(0, $retry->createCalls);
    }

    public static function connectionLossPoints(): array
    {
        $cases = [];
        foreach (LeagueProvenanceMigration::TABLES as $index => $table) {
            $cases[$table.' killed before CREATE'] = [false, $index];
            $cases[$table.' killed after acknowledged CREATE; wrapper injects uncertainty'] = [true, $index];
        }

        return $cases;
    }

    #[DataProvider('inlineConstraintCollisions')]
    public function test_real_inline_constraint_failure_is_atomic_for_each_create(string $target, string $constraint, int $calls): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = static function (string $state, ?string $table) use ($target, $constraint): void {
            if ($state === 'before_create' && $table === $target) {
                DB::statement("CREATE TABLE b2c2_constraint_collision (category_id BIGINT UNSIGNED, CONSTRAINT {$constraint} FOREIGN KEY (category_id) REFERENCES categories(id))");
            }
        };
        try {
            $runner->up();
            $this->fail('MariaDB debía rechazar el nombre FK duplicado dentro del CREATE.');
        } catch (PDOException $failure) {
            $this->assertSame(1005, $failure->errorInfo[1]);
        }
        $this->assertSame($calls, $runner->createCalls);
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->assertTrue(Schema::hasTable('b2c2_constraint_collision'));
    }

    public static function inlineConstraintCollisions(): array
    {
        return [
            [LeagueProvenanceMigration::TABLES[0], 'fk_lcg_category', 1],
            [LeagueProvenanceMigration::TABLES[1], 'fk_lgm_category', 2],
            [LeagueProvenanceMigration::TABLES[2], 'fk_cewo_withdrawal', 3],
        ];
    }

    public function test_effective_timeout_overrides_an_unsafe_inherited_session_value(): void
    {
        $this->removeSchema();
        $pdo = LeagueProvenanceMigration::connect();
        $pdo->exec('SET SESSION lock_wait_timeout = 600');
        $runner = new LeagueProvenanceFaultRunner($pdo, new ExecutionJournal($this->journalDirectory));
        $runner->fault = function (string $state) use ($pdo): void {
            if ($state === 'before_create') {
                $this->assertSame(5, (int) $pdo->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn());
            }
        };
        $runner->up();
        $this->assertCompleteProvenanceSchema();
    }

    #[DataProvider('unsafeSessionSettings')]
    public function test_preflight_rejects_disabled_integrity_or_non_strict_session_before_creates(string $setting): void
    {
        $this->removeSchema();
        $pdo = LeagueProvenanceMigration::connect();
        $pdo->exec($setting);
        $runner = new LeagueProvenanceFaultRunner($pdo, new ExecutionJournal($this->journalDirectory));
        try {
            $runner->up();
            $this->fail('El preflight debía rechazar la sesión.');
        } catch (RuntimeException $failure) {
            $this->assertMatchesRegularExpression('/Se requieren SQL estricto|Sesión, timeout/', $failure->getMessage());
        }
        $this->assertSame(0, $runner->createCalls);
        $this->assertSame([], glob($this->journalDirectory.'/*.jsonl'));
    }

    public static function unsafeSessionSettings(): array
    {
        return [['SET SESSION foreign_key_checks=0'], ['SET SESSION check_constraint_checks=0'], ["SET SESSION sql_mode=''"]];
    }

    public function test_a_concurrent_cooperating_migrator_is_rejected_before_ddl(): void
    {
        $this->removeSchema();
        $holder = LeagueProvenanceMigration::connect();
        $lock = 'g03-b2c2:'.substr(hash('sha256', 'galotxas_testing'), 0, 40);
        $holder->query("SELECT GET_LOCK('{$lock}',0)")->fetchAll();
        $runner = $this->runner();
        try {
            $runner->up();
            $this->fail('El segundo migrador debía rechazarse.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('Otro migrador', $failure->getMessage());
        } finally {
            $holder->query("SELECT RELEASE_LOCK('{$lock}')")->fetchAll();
        }
        $this->assertSame(0, $runner->createCalls);
    }

    public function test_laravel_records_the_new_migration_once_and_status_remains_usable(): void
    {
        $this->assertSame(1, DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->count());
        $this->artisan('migrate:status')->assertExitCode(0);
        $this->assertCompleteProvenanceSchema();
    }

    #[DataProvider('metadataLockScenarios')]
    public function test_real_metadata_lock_modes_parent_traffic_and_session_timeout(string $parent, string $mode): void
    {
        $this->removeSchema();
        // Diagnostic privileges exist only on the disposable test server.
        // No grants, plugins or configuration of persistent databases change.
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $installed = (int) $observer->query("SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME='METADATA_LOCK_INFO'")->fetchColumn();
        if (! $installed) {
            $observer->exec("INSTALL SONAME 'metadata_lock_info'");
        }
        $blocker = $mode === 'global_read_lock'
            ? new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])
            : LeagueProvenanceMigration::connect();
        $target = $parent === 'categories' ? LeagueProvenanceMigration::TABLES[0] : LeagueProvenanceMigration::TABLES[2];
        $process = new Process([PHP_BINARY, base_path('tests/Support/LeagueProvenanceMetadataWorker.php'), $this->journalDirectory, $target], base_path());
        $process->setTimeout(15)->start();
        $deadline = microtime(true) + 10;
        while (! is_file($this->journalDirectory.'/ready')) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $this->fail('No se alcanzó la barrera MDL: '.$process->getErrorOutput());
            }
            usleep(10_000);
        }
        try {
            if ($mode === 'global_read_lock') {
                $blocker->exec('FLUSH TABLES WITH READ LOCK');
            } elseif ($mode === 'table_write_lock') {
                $blocker->exec("LOCK TABLES `{$parent}` WRITE");
            } else {
                $blocker->beginTransaction();
                if ($mode === 'transaction_write') {
                    $blocker->exec("UPDATE `{$parent}` SET id=id WHERE id=0");
                } else {
                    $blocker->query("SELECT id FROM `{$parent}` LIMIT 1")->fetchAll();
                }
            }
            $held = $observer->query("SELECT THREAD_ID, LOCK_MODE, LOCK_TYPE, TABLE_NAME FROM information_schema.METADATA_LOCK_INFO WHERE (TABLE_SCHEMA='galotxas_testing' AND TABLE_NAME='{$parent}') OR LOCK_TYPE='Global read lock'")->fetchAll(PDO::FETCH_ASSOC);
            if ($mode !== 'global_read_lock') {
                $this->assertNotEmpty($held);
            }
            file_put_contents($this->journalDirectory.'/proceed', '1');
            $waitDeadline = microtime(true) + 2;
            $waiting = [];
            do {
                $waiting = $observer->query("SELECT ID, STATE, LEFT(INFO, 100) AS INFO FROM information_schema.PROCESSLIST WHERE DB='galotxas_testing' AND STATE LIKE '%lock%' AND INFO LIKE 'CREATE TABLE%'")->fetchAll(PDO::FETCH_ASSOC);
                if ($waiting || ! $process->isRunning()) {
                    break;
                }
                usleep(10_000);
            } while (microtime(true) < $waitDeadline);

            $laterParentRead = 'not_queued';
            if ($waiting) {
                // A later parent reader can queue behind pending DDL. Bound it
                // independently; the migration's timeout is not a global limit.
                $reader = LeagueProvenanceMigration::connect();
                $reader->exec('SET SESSION lock_wait_timeout=1');
                try {
                    $reader->query("SELECT id FROM `{$parent}` LIMIT 1")->fetchAll();
                    $laterParentRead = 'compatible';
                } catch (PDOException $failure) {
                    $this->assertSame(1205, $failure->errorInfo[1]);
                    $laterParentRead = 'timeout_1205';
                }
            }
            if ($mode === 'global_read_lock') {
                // Keep the incompatible lock until CREATE has actually timed
                // out. Release before compensation, which also requires DDL.
                $failureDeadline = microtime(true) + 8;
                while (true) {
                    $files = glob($this->journalDirectory.'/*.jsonl');
                    $journal = $files ? file_get_contents($files[0]) : '';
                    if (str_contains($journal, '"state":"execution_failed"')) {
                        break;
                    }
                    if (! $process->isRunning() || microtime(true) > $failureDeadline) {
                        $this->fail('No se observó timeout CREATE: '.$process->getErrorOutput());
                    }
                    usleep(10_000);
                }
                $blocker->exec('UNLOCK TABLES');
            }
            $process->wait();
            $result = json_decode(file_get_contents($this->journalDirectory.'/result.json'), true, flags: JSON_THROW_ON_ERROR);
            fwrite(STDERR, 'B2.c2 MDL '.json_encode(compact('parent', 'mode', 'held', 'waiting', 'laterParentRead', 'result'), JSON_THROW_ON_ERROR)."\n");
            if ($result['outcome'] === 'failed') {
                $this->assertSame(1205, $result['code'], $result['message']);
                $this->assertGreaterThanOrEqual(4.5, $result['elapsed']);
                $this->assertLessThan(8.0, $result['elapsed']);
                $this->assertNotEmpty($waiting);
                foreach (LeagueProvenanceMigration::TABLES as $table) {
                    $this->assertFalse(Schema::hasTable($table));
                }
            } else {
                $this->assertSame('created', $result['outcome']);
                $this->assertLessThan(4.5, $result['elapsed']);
                $this->assertCompleteProvenanceSchema();
            }
            $this->assertSame($result['outcome'] === 'failed' && $parent === 'categories' ? 1 : 3, $result['create_calls']);
            if ($mode === 'global_read_lock') {
                $this->assertSame('failed', $result['outcome']);
            } else {
                $this->assertSame('created', $result['outcome']);
            }
        } finally {
            if ($blocker->inTransaction()) {
                $blocker->rollBack();
            }
            $blocker->exec('UNLOCK TABLES');
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
    }

    public static function metadataLockScenarios(): array
    {
        $cases = [];
        foreach (['categories', 'category_entry_withdrawals'] as $parent) {
            foreach (['transaction_read', 'transaction_write', 'table_write_lock', 'global_read_lock'] as $mode) {
                $cases[$parent.' '.$mode] = [$parent, $mode];
            }
        }

        return $cases;
    }

    #[DataProvider('manualRecoveryAlternatives')]
    public function test_process_interruption_after_third_create_requires_explicit_inspection_and_manual_a_or_b(string $alternative): void
    {
        $this->removeSchema();
        DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->delete();
        $beforeMigrations = DB::table('migrations')->orderBy('id')->get()->toJson();
        $process = new Process([PHP_BINARY, base_path('tests/Support/LeagueProvenanceInterruptionWorker.php'), $this->journalDirectory], base_path());
        $process->setTimeout(20)->run();
        $this->assertSame(77, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($beforeMigrations, DB::table('migrations')->orderBy('id')->get()->toJson());
        $events = $this->events();
        $this->assertSame('schema_verified_awaiting_laravel_record', end($events)['state']);
        $oldToken = $events[0]['execution_token'];
        $this->assertCompleteProvenanceSchema();
        try {
            $this->runner()->up();
            $this->fail('Nunca adoptar tablas de un proceso interrumpido.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('ya existen', $failure->getMessage());
        }

        // Manual recovery is exercised ONLY as an explicit test intervention.
        // No corresponding operational recovery command/API is implemented.
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            LeagueProvenanceMigration::verifyTable(DB::connection()->getPdo(), $table, LeagueProvenanceMigration::MARKER.$oldToken);
        }
        if ($alternative === 'A') {
            $this->assertSame(0, DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->count());
            app('migration.repository')->log(LeagueProvenanceMigration::MIGRATION, $this->originalMigrationRow['batch']);
            $this->assertSame(1, DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->count());
        } else {
            foreach (array_reverse(LeagueProvenanceMigration::TABLES) as $table) {
                DB::statement("DROP TABLE `{$table}`");
            }
            $oldPath = glob($this->journalDirectory.'/*.jsonl')[0];
            $this->runner()->up();
            $newPath = array_values(array_diff(glob($this->journalDirectory.'/*.jsonl'), [$oldPath]))[0];
            $newEvents = $this->readEvents($newPath);
            $this->assertNotSame($oldToken, $newEvents[0]['execution_token']);
        }
    }

    public static function manualRecoveryAlternatives(): array
    {
        return [['A'], ['B']];
    }

    public function test_down_and_pretend_are_non_destructive_and_missing_journal_configuration_fails_closed(): void
    {
        $before = $this->provenanceSnapshot();
        $migration = require database_path('migrations/'.LeagueProvenanceMigration::MIGRATION.'.php');
        try {
            $migration->down();
            $this->fail('down debía rechazarse.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('forward-only', $failure->getMessage());
        }
        try {
            DB::connection()->pretend(fn () => $migration->up());
            $this->fail('pretend debía rechazarse antes del PDO directo.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('--pretend', $failure->getMessage());
        }
        $this->assertSame($before, $this->provenanceSnapshot());
        config(['league_provenance_migration.journal_directory' => null]);
        $this->expectExceptionMessage('Configurar LEAGUE_PROVENANCE');
        LeagueProvenanceMigration::configured();
    }

    #[DataProvider('blockedMigratorEnvironments')]
    public function test_laravel_migrator_stops_at_c2_and_does_not_run_later_migrations_in_remote_environments(string $environment): void
    {
        $this->removeSchema();
        DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->delete();
        $later = $this->journalDirectory.'/2099_01_01_000000_b2c2_later_probe.php';
        file_put_contents($later, <<<'PHP'
            <?php
            return new class extends \Illuminate\Database\Migrations\Migration {
                public function up(): void {
                    file_put_contents(__DIR__.'/later-migration-ran', 'unexpected');
                }
            };
            PHP);
        // The ONLY connection remains the disposable PHPUnit database. Changing
        // the application label proves the remote gate without any remote I/O.
        app()->instance('env', $environment);
        try {
            app('migrator')->run([database_path('migrations/'.LeagueProvenanceMigration::MIGRATION.'.php'), $later]);
            $this->fail('El Migrator debe detenerse antes de ejecutar c2.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('entorno no autorizado', $failure->getMessage());
        } finally {
            app()->instance('env', 'testing');
        }
        $this->assertFileDoesNotExist($this->journalDirectory.'/later-migration-ran');
        $this->assertSame(0, DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->count());
        $this->assertSame([], glob($this->journalDirectory.'/*.jsonl'));
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
    }

    public static function blockedMigratorEnvironments(): array
    {
        return [['staging'], ['production']];
    }

    public function test_injected_pdo_must_match_the_verified_database_user(): void
    {
        $this->removeSchema();
        $pdo = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test');
        $runner = new LeagueProvenanceFaultRunner($pdo, new ExecutionJournal($this->journalDirectory));
        try {
            $runner->up();
            $this->fail('Una sesión ajena debe rechazarse antes del DDL.');
        } catch (RuntimeException $failure) {
            $this->assertStringContainsString('sesión PDO no corresponde', $failure->getMessage());
        }
        $this->assertSame(0, $runner->createCalls);
        $this->assertSame([], glob($this->journalDirectory.'/*.jsonl'));
    }

    #[DataProvider('effectiveSchemaTables')]
    public function test_a_changed_show_create_representation_fails_closed_with_patch_and_hash_diagnostics(string $table): void
    {
        // Simulate a patch changing SHOW formatting. No expected file or real
        // schema is edited: the strict comparison must reject even whitespace.
        $expected = file_get_contents(database_path('schema/league-provenance/'.$table.'.effective.sql'));
        $statement = $this->getMockBuilder(\PDOStatement::class)->disableOriginalConstructor()->getMock();
        $statement->method('fetch')->willReturn([$table, str_replace('CREATE TABLE', 'CREATE  TABLE', $expected)]);
        $pdo = $this->getMockBuilder(PDO::class)->disableOriginalConstructor()->getMock();
        $pdo->expects($this->once())->method('query')->willReturn($statement);
        $pdo->method('getAttribute')->willReturn('11.4.99-MariaDB-simulated');
        try {
            LeagueProvenanceMigration::verifyTable($pdo, $table);
            $this->fail('La representación cambiada debe rechazarse sin relajar normalización.');
        } catch (RuntimeException $failure) {
            foreach ([$table, '11.4.99-MariaDB-simulated', LeagueProvenanceMigration::EFFECTIVE_SQL_SHA256[$table], 'actual_schema_sha256=', 'cambio de patch'] as $detail) {
                $this->assertStringContainsString($detail, $failure->getMessage());
            }
        }
    }

    public static function effectiveSchemaTables(): array
    {
        return array_map(fn ($table) => [$table], LeagueProvenanceMigration::TABLES);
    }

    private function removeSchema(): void
    {
        $this->schemaDirty = true;
        $this->suspendResultRevisionSchema();
        $this->suspendProvenanceSchema();
    }

    private function runner(): LeagueProvenanceFaultRunner
    {
        return new LeagueProvenanceFaultRunner(LeagueProvenanceMigration::connect(), new ExecutionJournal($this->journalDirectory));
    }

    private function events(): array
    {
        $files = glob($this->journalDirectory.'/*.jsonl');
        $this->assertCount(1, $files);

        return $this->readEvents($files[0]);
    }

    private function readEvents(string $file): array
    {
        return array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($file, FILE_IGNORE_NEW_LINES));
    }

    private function historicalSchemas(): array
    {
        $schemas = [];
        foreach (DB::getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            if (! in_array($table, LeagueProvenanceMigration::TABLES, true)) {
                $schemas[$table] = DB::selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
            }
        }

        return $schemas;
    }
}
