<?php

namespace Tests\Feature;

use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\ExecutionJournalException;
use App\Support\Migrations\GameMatchResultRevisionMigration as Migration;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Exception;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\ManagesResultRevisionSchema;
use Tests\Support\ResultRevisionFaultRunner;
use Tests\TestCase;
use Throwable;

class GameMatchResultRevisionMigrationTest extends TestCase
{
    use CreatesLeagueProvenanceFixtures;
    use CreatesOfficialLeagueFixture;
    use CreatesResultRevisionFixtures;
    use DatabaseTruncation;
    use ManagesResultRevisionSchema;

    private string $journalDirectory;

    private string $originalDirectory;

    private array $originalMigrationRow;

    private bool $schemaDirty = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertIsolatedResultRevisionDatabase();
        $this->originalDirectory = config('result_revision_migration.journal_directory');
        $this->journalDirectory = $this->originalDirectory.'/case-'.bin2hex(random_bytes(8));
        mkdir($this->journalDirectory, 0700);
        config(['result_revision_migration.journal_directory' => $this->journalDirectory]);
        $this->originalMigrationRow = (array) DB::table('migrations')->where('migration', Migration::MIGRATION)->sole();
    }

    protected function tearDown(): void
    {
        try {
            config(['result_revision_migration.journal_directory' => $this->originalDirectory]);
            if ($this->schemaDirty) {
                // Explicit disposal of deliberate disposable SQL fixtures, not
                // migration compensation or an operational recovery interface.
                Schema::dropIfExists('c2b_constraint_collision');
                Schema::dropIfExists(Migration::TABLES[0]);
                $this->restoreResultRevisionSchema();
            }
            DB::table('migrations')->where('migration', Migration::MIGRATION)->delete();
            DB::table('migrations')->insert($this->originalMigrationRow);
            static::$allTables = [];
            $this->truncateTablesForAllConnections();
        } catch (Throwable $restoration) {
            RefreshDatabaseState::$migrated = false;
            static::$allTables = [];
            throw new RuntimeException('Worker c2b no reutilizable; original: '.$this->status()->message().'; restauración: '.$restoration->getMessage(), previous: $restoration);
        } finally {
            foreach (glob($this->journalDirectory.'/*') as $file) {
                unlink($file);
            }
            rmdir($this->journalDirectory);
            parent::tearDown();
        }
    }

    private function removeSchema(): void
    {
        $this->schemaDirty = true;
        $this->suspendResultRevisionSchema();
    }

    private function runner(?ExecutionJournal $journal = null): ResultRevisionFaultRunner
    {
        return new ResultRevisionFaultRunner(Migration::connect(), $journal ?? new ExecutionJournal($this->journalDirectory));
    }

    private function events(): array
    {
        $files = glob($this->journalDirectory.'/*.jsonl');
        $this->assertCount(1, $files);

        return array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($files[0], FILE_IGNORE_NEW_LINES));
    }

    public function test_create_is_one_statement_with_durable_intent_and_preserves_all_historical_data_and_schema(): void
    {
        $fixture = $this->createReadySinglesLeague();
        $actor = $this->createActiveAdmin();
        $this->seedHistoricalLeagueResult($fixture['category'], $actor);
        $this->removeSchema();
        $before = $this->provenanceSnapshot();
        $schemas = $this->historicalSchemas();
        $runner = $this->runner();
        $runner->fault = function (string $state): void {
            if ($state === 'before_create') {
                $events = $this->events();
                $this->assertSame('prepared', $events[0]['state']);
                $this->assertSame('create_intent', end($events)['state']);
                $this->assertSame(Migration::SQL_SHA256, $events[0]['ddl_sha256']);
                $this->assertSame(Migration::EFFECTIVE_SQL_SHA256, $events[0]['effective_sql_sha256']);
                $this->assertSame(5, $events[0]['lock_wait_timeout']);
                $this->assertSame('galotxas_testing', $events[0]['target']['database']);
                $this->assertNotSame(config('league_provenance_migration.journal_directory'), $this->journalDirectory);
            }
        };
        $runner->up();
        $this->assertSame(1, $runner->createCalls);
        $this->assertCompleteResultRevisionSchema();
        $after = $this->provenanceSnapshot();
        unset($after[Migration::TABLES[0]]);
        $this->assertSame($before, $after);
        $this->assertSame($schemas, $this->historicalSchemas());
        $events = $this->events();
        $this->assertSame('schema_verified_awaiting_laravel_record', end($events)['state']);
        $this->assertSame(range(1, count($events)), array_column($events, 'sequence'));
        $this->assertSame(0600, fileperms(glob($this->journalDirectory.'/*.jsonl')[0]) & 0777);
    }

    #[DataProvider('boundaries')]
    public function test_failures_preserve_schema_and_block_retries_without_automatic_drop(string $point, bool $created): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = static function (string $state) use ($point): void {
            if ($state === $point) {
                throw new RuntimeException('Injected boundary failure');
            }
        };
        try {
            $runner->up();
            $this->fail('La frontera debía fallar.');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('recuperación manual autorizada', strtolower($failure->getMessage()));
        }
        $this->assertSame($created, Schema::hasTable(Migration::TABLES[0]));
        $this->assertSame((int) $created, $runner->createCalls);
        $events = $this->events();
        $this->assertSame('execution_failed', end($events)['state']);
        $this->assertSame([], array_filter($events, fn ($event) => str_starts_with($event['state'], 'drop')));
        $retry = $this->runner();
        try {
            $retry->up();
            $this->fail('Un journal fallido no permite retry.');
        } catch (ExecutionJournalException) {
            $this->assertSame(0, $retry->createCalls);
        }
    }

    public static function boundaries(): array
    {
        return [['before_create', false], ['after_create', true], ['before_return', true]];
    }

    #[DataProvider('connectionLoss')]
    public function test_real_connection_loss_before_or_after_ack_stops_without_ddl_replay(bool $acknowledged): void
    {
        $this->removeSchema();
        $reconnections = 0;
        DB::connection()->setReconnector(function () use (&$reconnections): void {
            $reconnections++;
            throw new RuntimeException('No Laravel reconnect allowed');
        });
        $runner = $this->runner();
        $runner->createFault = static function (string $sql, PDO $pdo) use ($acknowledged): void {
            if ($acknowledged) {
                $pdo->exec($sql);
            }
            $id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
            $killer = Migration::connect();
            $killer->exec('KILL CONNECTION '.$id);
            // After-ACK branch injects uncertainty at the wrapper boundary; it
            // does NOT simulate loss of the actual CREATE network ACK.
            if ($acknowledged) {
                $pdo->query('SELECT 1');
            } else {
                $pdo->exec($sql);
            }
        };
        try {
            $runner->up();
            $this->fail('La conexión perdida debía fallar.');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('resultado incierto', $failure->getMessage());
            $this->assertInstanceOf(PDOException::class, $failure->getPrevious());
        }
        $this->assertSame(1, $runner->createCalls);
        $this->assertSame(0, $reconnections);
        $this->assertSame($acknowledged, Schema::hasTable(Migration::TABLES[0]));
        $events = $this->events();
        $this->assertSame('outcome_unknown', end($events)['state']);
        $retry = $this->runner();
        try {
            $retry->up();
            $this->fail('No puede reintentarse una ejecución incierta.');
        } catch (ExecutionJournalException) {
            $this->assertSame(0, $retry->createCalls);
        }
    }

    public static function connectionLoss(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('journalFailurePoints')]
    public function test_journal_failures_allow_no_unjournaled_ddl_or_cleanup(string $point, bool $created): void
    {
        $this->removeSchema();
        $journal = new class($this->journalDirectory, $point) extends ExecutionJournal
        {
            public function __construct(string $directory, private readonly string $point)
            {
                parent::__construct($directory);
            }

            public function record(string $state, array $details = []): void
            {
                if ($state === $this->point) {
                    throw new ExecutionJournalException('Injected journal/fsync failure');
                }
                parent::record($state, $details);
            }
        };
        $runner = $this->runner($journal);
        try {
            $runner->up();
            $this->fail('El journal debía detenerse.');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertSame($created, Schema::hasTable(Migration::TABLES[0]));
        }
        $this->assertSame((int) $created, $runner->createCalls);
        $retry = $this->runner();
        try {
            $retry->up();
            $this->fail('El journal fallido/truncado debía bloquear.');
        } catch (ExecutionJournalException) {
            $this->assertSame(0, $retry->createCalls);
        }
    }

    public static function journalFailurePoints(): array
    {
        return [['prepared', false], ['create_intent', false], ['create_confirmed', true], ['schema_verified_awaiting_laravel_record', true]];
    }

    public function test_missing_journal_directory_fails_with_zero_creates(): void
    {
        $this->removeSchema();
        $runner = $this->runner(new ExecutionJournal($this->journalDirectory.'/absent'));
        $this->expectException(ExecutionJournalException::class);
        try {
            $runner->up();
        } finally {
            $this->assertSame(0, $runner->createCalls);
        }
    }

    public function test_late_foreign_table_is_never_adopted_or_cleaned(): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = static function (string $state): void {
            if ($state === 'before_create') {
                DB::statement("CREATE TABLE game_match_result_revisions (id BIGINT PRIMARY KEY, preserved VARCHAR(20)) COMMENT='foreign'");
                DB::table(Migration::TABLES[0])->insert(['id' => 1, 'preserved' => 'preserve-me']);
            }
        };
        try {
            $runner->up();
            $this->fail('Colisión esperada');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
        }
        $this->assertSame('preserve-me', DB::table(Migration::TABLES[0])->value('preserved'));
        $this->assertSame(1, $runner->createCalls);
    }

    public function test_inline_fk_collision_is_a_real_server_rejection_without_partial_table(): void
    {
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = static function (string $state): void {
            if ($state === 'before_create') {
                DB::statement('CREATE TABLE c2b_constraint_collision (category_id BIGINT UNSIGNED, CONSTRAINT fk_gmrr_category FOREIGN KEY (category_id) REFERENCES categories(id))');
            }
        };
        try {
            $runner->up();
            $this->fail('Colisión FK esperada');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertInstanceOf(PDOException::class, $failure->getPrevious());
            $this->assertSame(1005, (int) $failure->getPrevious()->errorInfo[1]);
        }
        $this->assertFalse(Schema::hasTable(Migration::TABLES[0]));
        $this->assertTrue(Schema::hasTable('c2b_constraint_collision'));
    }

    public function test_existing_table_and_populated_table_are_rejected_without_mutation(): void
    {
        $match = $this->revisionMatch();
        $this->insertRevision($match);
        $before = $this->provenanceSnapshot();
        try {
            $this->runner()->up();
            $this->fail('Tabla existente');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('ya existen', $failure->getMessage());
        }
        try {
            $this->suspendResultRevisionSchema();
            $this->fail('Tabla poblada');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('poblada', $failure->getMessage());
        }
        $this->assertSame($before, $this->provenanceSnapshot());
    }

    public function test_population_after_create_is_preserved_and_requires_manual_recovery(): void
    {
        $match = $this->revisionMatch();
        $row = $this->revisionRow($match);
        $this->removeSchema();
        $runner = $this->runner();
        $runner->fault = static function (string $state) use ($row): void {
            if ($state === 'after_create') {
                DB::table(Migration::TABLES[0])->insert($row);
            }
        };
        try {
            $runner->up();
            $this->fail('Tabla poblada');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('recuperación manual', strtolower($failure->getMessage()));
        }
        $this->assertSame(1, DB::table(Migration::TABLES[0])->count());
    }

    public function test_down_pretend_ambient_and_missing_configuration_are_non_destructive(): void
    {
        $before = $this->provenanceSnapshot();
        $migration = require database_path('migrations/'.Migration::MIGRATION.'.php');
        foreach (['down', 'pretend', 'ambient'] as $mode) {
            try {
                match ($mode) {
                    'down' => $migration->down(),
                    'pretend' => DB::connection()->pretend(fn () => $migration->up()),
                    'ambient' => DB::transaction(fn () => $migration->up()),
                };
                $this->fail('Modo prohibido');
            } catch (RuntimeException $failure) {
                $this->assertNotInstanceOf(Exception::class, $failure);
                $this->assertStringContainsString($mode === 'down' ? 'forward-only' : '--pretend', $failure->getMessage());
            }
        }
        $this->assertSame($before, $this->provenanceSnapshot());
        config(['result_revision_migration.journal_directory' => null]);
        $this->expectExceptionMessage('RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY');
        Migration::configured();
    }

    #[DataProvider('remoteEnvironments')]
    public function test_migrator_rejects_remote_labels_and_never_runs_later_migrations(string $environment): void
    {
        $this->removeSchema();
        DB::table('migrations')->where('migration', Migration::MIGRATION)->delete();
        $later = $this->journalDirectory.'/2099_01_01_000000_c2b_later_probe.php';
        file_put_contents($later, '<?php return new class extends \\Illuminate\\Database\\Migrations\\Migration { public function up(): void { throw new \\LogicException("Later must not run"); } };');
        $this->app->instance('env', $environment);
        try {
            app('migrator')->run([database_path('migrations/'.Migration::MIGRATION.'.php'), $later]);
            $this->fail('Remoto prohibido');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('entorno no autorizado', $failure->getMessage());
        } finally {
            $this->app->instance('env', 'testing');
        }
        $this->assertFalse(Schema::hasTable(Migration::TABLES[0]));
        $this->assertSame(0, DB::table('migrations')->where('migration', Migration::MIGRATION)->count());
        $this->assertSame([], glob($this->journalDirectory.'/*.jsonl'));
    }

    public static function remoteEnvironments(): array
    {
        return [['staging'], ['production']];
    }

    #[DataProvider('unsafeSessions')]
    public function test_preflight_requires_strict_sql_and_active_fk_and_check_constraints(string $setting): void
    {
        $this->removeSchema();
        $pdo = Migration::connect();
        $pdo->exec($setting);
        $runner = new ResultRevisionFaultRunner($pdo, new ExecutionJournal($this->journalDirectory));
        try {
            $runner->up();
            $this->fail('Sesión incompatible');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString(str_contains($setting, 'sql_mode') ? 'SQL estricto' : 'Sesión, timeout', $failure->getMessage());
        }
        $this->assertSame(0, $runner->createCalls);
        $this->assertFalse(Schema::hasTable(Migration::TABLES[0]));
        $this->assertSame([], glob($this->journalDirectory.'/*.jsonl'));
    }

    public static function unsafeSessions(): array
    {
        return [["SET SESSION sql_mode=''"], ['SET SESSION foreign_key_checks=0'], ['SET SESSION check_constraint_checks=0']];
    }

    public function test_dedicated_timeout_is_verified_without_changing_default_connection_or_using_its_ddl_path(): void
    {
        $this->removeSchema();
        $defaultId = DB::selectOne('SELECT CONNECTION_ID() AS id, @@SESSION.lock_wait_timeout AS timeout');
        $runner = $this->runner();
        $runner->createFault = function (string $sql, PDO $pdo) use ($defaultId): void {
            $state = $pdo->query('SELECT CONNECTION_ID() AS id, @@SESSION.lock_wait_timeout AS timeout')->fetch(PDO::FETCH_ASSOC);
            $this->assertNotSame((int) $defaultId->id, (int) $state['id']);
            $this->assertSame(5, (int) $state['timeout']);
            $pdo->exec($sql);
        };
        $runner->up();
        $this->assertSame((int) $defaultId->timeout, (int) DB::selectOne('SELECT @@SESSION.lock_wait_timeout AS timeout')->timeout);
        $this->assertSame(1, $runner->createCalls);
    }

    public function test_real_laravel_migrator_registers_once_after_successful_verification(): void
    {
        $this->removeSchema();
        DB::table('migrations')->where('migration', Migration::MIGRATION)->delete();
        app('migrator')->run([database_path('migrations/'.Migration::MIGRATION.'.php')]);
        $this->assertSame(1, DB::table('migrations')->where('migration', Migration::MIGRATION)->count());
        $this->assertCompleteResultRevisionSchema();
    }

    public function test_process_interruption_before_laravel_record_keeps_schema_and_refuses_adoption(): void
    {
        $this->removeSchema();
        DB::table('migrations')->where('migration', Migration::MIGRATION)->delete();
        $process = new Process([PHP_BINARY, base_path('tests/Support/ResultRevisionInterruptionWorker.php'), $this->journalDirectory], base_path());
        $process->setTimeout(20)->run();
        $this->assertSame(77, $process->getExitCode(), $process->getErrorOutput());
        $this->assertCompleteResultRevisionSchema();
        $this->assertSame(0, DB::table('migrations')->where('migration', Migration::MIGRATION)->count());
        $events = $this->events();
        $this->assertSame('schema_verified_awaiting_laravel_record', end($events)['state']);
        try {
            $this->runner()->up();
            $this->fail('No adoptar');
        } catch (RuntimeException $failure) {
            $this->assertNotInstanceOf(Exception::class, $failure);
            $this->assertStringContainsString('ya existen', $failure->getMessage());
        }
    }

    /** Mandatory gate of docs/37: the real CREATE against traffic on each parent. */
    #[DataProvider('metadataLockScenarios')]
    public function test_real_metadata_locks_on_each_parent_are_bounded_and_never_replayed(string $parent, string $mode): void
    {
        $this->removeSchema();
        $schemas = $this->historicalSchemas();
        $rows = DB::table('migrations')->orderBy('id')->get()->toJson();
        $open = fn (): PDO => new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $observer = $open();
        if (! (int) $observer->query("SELECT COUNT(*) FROM information_schema.PLUGINS WHERE PLUGIN_NAME='METADATA_LOCK_INFO'")->fetchColumn()) {
            $observer->exec("INSTALL SONAME 'metadata_lock_info'");
        }
        $blocker = $open();
        $process = new Process([PHP_BINARY, base_path('tests/Support/LeagueProvenanceMetadataWorker.php'), $this->journalDirectory, Migration::TABLES[0]], base_path());
        $process->setTimeout(20)->start();
        try {
            $this->until(fn (): bool => is_file($this->journalDirectory.'/ready'), $process);
            match ($mode) {
                'transaction_read' => $blocker->beginTransaction() && $blocker->query("SELECT id FROM `{$parent}` LIMIT 1")->fetchAll(),
                'transaction_write' => $blocker->beginTransaction() && $blocker->exec("UPDATE `{$parent}` SET id=id WHERE id=0"),
                'table_write_lock' => $blocker->exec("LOCK TABLES `{$parent}` WRITE"),
                'global_read_lock' => $blocker->exec('FLUSH TABLES WITH READ LOCK'),
            };
            $held = $observer->query("SELECT LOCK_MODE, LOCK_TYPE FROM information_schema.METADATA_LOCK_INFO
                WHERE THREAD_ID = {$this->connectionId($blocker)} ORDER BY LOCK_TYPE, LOCK_MODE")->fetchAll(PDO::FETCH_ASSOC);
            $this->assertNotEmpty($held);
            file_put_contents($this->journalDirectory.'/proceed', '1');

            $waiting = [];
            $this->until(function () use ($observer, $process, &$waiting): bool {
                $waiting = $observer->query("SELECT ID, STATE FROM information_schema.PROCESSLIST
                    WHERE STATE LIKE 'Waiting for%lock' AND INFO LIKE 'CREATE TABLE%'")->fetchAll(PDO::FETCH_ASSOC);

                return $waiting !== [] || ! $process->isRunning();
            });
            // Impact on another client while the CREATE waits, bounded on its own.
            $reader = 'sin espera';
            if ($waiting !== []) {
                $other = $open();
                $other->exec('SET SESSION lock_wait_timeout=1');
                try {
                    $other->query("SELECT id FROM `{$parent}` LIMIT 1")->fetchAll();
                    $reader = 'lee';
                } catch (PDOException $failure) {
                    $this->assertSame(1205, $failure->errorInfo[1]);
                    $reader = '1205';
                }
            }
            // The blocker is still held: the CREATE decides on its own timeout.
            $process->wait();
        } finally {
            if ($blocker->inTransaction()) {
                $blocker->rollBack();
            }
            $blocker->exec('UNLOCK TABLES');
            $process->stop(1);
        }
        $result = json_decode(file_get_contents($this->journalDirectory.'/result.json'), true, flags: JSON_THROW_ON_ERROR);
        fwrite(STDERR, 'B2.c2b MDL '.json_encode(compact('parent', 'mode', 'held', 'waiting', 'reader', 'result'), JSON_THROW_ON_ERROR)."\n");

        $this->assertSame(1, $result['create_calls'], 'Un único CREATE, sin replay');
        $this->assertSame($rows, DB::table('migrations')->orderBy('id')->get()->toJson());
        $events = $this->events();
        if ($result['outcome'] === 'created') {
            $this->assertLessThan(4.5, $result['elapsed']);
            $this->assertCompleteResultRevisionSchema();
            $this->assertSame('schema_verified_awaiting_laravel_record', end($events)['state']);
        } else {
            $this->assertNotEmpty($waiting);
            $this->assertSame(1205, $result['code'], $result['message']);
            $this->assertGreaterThanOrEqual(4.5, $result['elapsed']);
            $this->assertLessThan(8.0, $result['elapsed']);
            $this->assertFalse(Schema::hasTable(Migration::TABLES[0]));
            $this->assertSame('execution_failed', end($events)['state']);
            $runner = $this->runner();
            try {
                $runner->up();
                $this->fail('No reintentar');
            } catch (ExecutionJournalException $failure) {
                $this->assertStringContainsString('sin resolver', $failure->getMessage());
            }
            $this->assertSame(0, $runner->createCalls);
        }
        $this->assertSame($mode === 'global_read_lock' ? 'failed' : 'created', $result['outcome']);
        $this->assertSame($schemas, $this->historicalSchemas());
    }

    public static function metadataLockScenarios(): array
    {
        $cases = [];
        foreach (['categories', 'game_matches', 'league_generation_manifests', 'category_entry_withdrawals', 'category_entry_withdrawal_matches'] as $parent) {
            foreach (['transaction_read', 'transaction_write', 'table_write_lock', 'global_read_lock'] as $mode) {
                $cases[$parent.' '.$mode] = [$parent, $mode];
            }
        }

        return $cases;
    }

    private function connectionId(PDO $session): int
    {
        return (int) $session->query('SELECT CONNECTION_ID()')->fetchColumn();
    }

    private function until(\Closure $condition, ?Process $process = null): void
    {
        $deadline = microtime(true) + 10;
        while (! $condition()) {
            if (microtime(true) > $deadline || ($process !== null && ! $process->isRunning())) {
                $this->fail('No se alcanzó la barrera MDL: '.$process?->getErrorOutput());
            }
            usleep(5_000);
        }
    }

    private function historicalSchemas(): array
    {
        $schemas = [];
        foreach (DB::getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            if ($table !== Migration::TABLES[0]) {
                $schemas[$table] = DB::selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
            }
        }

        return $schemas;
    }
}
