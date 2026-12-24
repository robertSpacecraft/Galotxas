<?php

namespace Tests\Feature;

use App\Console\Commands\MigrateWithdrawals;
use App\Support\Migrations\WithdrawalMigrationPlan as Plan;
use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Concerns\ConfiguresDeploymentReadiness;
use Tests\TestCase;

/**
 * Rehearses the remote procedure on its own disposable database, starting from
 * the 54 migrations that staging and production really have.
 */
class WithdrawalMigrationCommandTest extends TestCase
{
    use ConfiguresDeploymentReadiness;

    private const DATABASE = 'galotxas_remote_rehearsal';

    private const PHRASE = 'MIGRAR staging '.self::DATABASE.'@test-db';

    private const FIRST = '2026_11_08_000000_create_category_entry_withdrawals_tables';

    private const SECOND = '2026_11_14_000000_create_league_provenance_tables';

    private const THIRD = '2026_11_15_000000_create_game_match_result_revisions_table';

    private PDO $root;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('test-db', config('database.connections.mariadb.host'));
        $this->root = new PDO('mysql:host=test-db', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->root->exec('DROP DATABASE IF EXISTS '.self::DATABASE);
        $this->root->exec('CREATE DATABASE '.self::DATABASE.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->root->exec('GRANT ALL PRIVILEGES ON '.self::DATABASE.".* TO 'galotxas_test'@'%'");
        $this->root->exec("GRANT PROCESS ON *.* TO 'galotxas_test'@'%'");

        $this->configureValidStaging();
        config(['database.connections.mariadb.password' => 'galotxas_test', 'database.connections.mariadb.database' => self::DATABASE,
            'app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'database']);
        DB::purge('mariadb');
        $this->storage = sys_get_temp_dir().'/withdrawals-'.bin2hex(random_bytes(6));
        mkdir($this->storage, 0700);
        $this->app->useStoragePath($this->storage);

        $previous = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path): bool => basename($path, '.php') <= Plan::BASELINE));
        $this->assertCount(54, $previous);
        $this->kernel()->call('migrate', ['--force' => true, '--realpath' => true, '--path' => $previous]);
        $this->app->instance('env', 'staging');
        $season = DB::table('seasons')->insertGetId(['name' => 'Sintética']);
        $championship = DB::table('championships')->insertGetId(['season_id' => $season, 'name' => 'C', 'slug' => 'c', 'type' => 'singles']);
        DB::table('categories')->insert(['championship_id' => $championship, 'name' => 'K', 'slug' => 'k', 'gender' => 'male']);
        $this->kernel()->call('down');
    }

    protected function tearDown(): void
    {
        DB::purge('mariadb');
        $this->root->exec('UNLOCK TABLES');
        $this->root->exec('DROP DATABASE IF EXISTS '.self::DATABASE);
        $this->root->exec("REVOKE PROCESS ON *.* FROM 'galotxas_test'@'%'");
        $this->root->exec('REVOKE ALL PRIVILEGES ON '.self::DATABASE.".* FROM 'galotxas_test'@'%'");
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    private function kernel(): Kernel
    {
        return $this->app->make(Kernel::class);
    }

    /** @return array{int, string} */
    private function command(array $options = [], string|Closure|null $answer = self::PHRASE, bool $terminal = true): array
    {
        $this->withoutMockingConsoleOutput();
        $this->kernel()->registerCommand(new class($answer, $terminal) extends MigrateWithdrawals
        {
            public function __construct(private readonly string|Closure|null $answer, private readonly bool $terminal)
            {
                parent::__construct();
            }

            public function ask($question, $default = null)
            {
                return $this->answer instanceof Closure ? ($this->answer)() : $this->answer;
            }

            protected function hasTerminal(): bool
            {
                return $this->terminal;
            }
        });
        $status = $this->kernel()->call('withdrawals:migrate', $options + ['--backup-sha256' => str_repeat('a', 64)]);

        return [$status, $this->kernel()->output()];
    }

    private function applied(): array
    {
        return DB::table('migrations')->orderBy('id')->pluck('migration')->slice(54)->values()->all();
    }

    private function newTables(): array
    {
        return array_values(array_filter(Plan::tables(), fn (string $table): bool => Schema::hasTable($table)));
    }

    private function assertUntouched(): void
    {
        $this->assertSame([], $this->applied());
        $this->assertSame([], $this->newTables());
        $this->assertFalse(Schema::hasColumn('categories', 'archived_at'));
    }

    public function test_check_is_read_only_and_the_full_procedure_is_verified(): void
    {
        [$status, $output] = $this->command(['--check' => true]);
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('BLOQUEO', $output);
        $this->assertUntouched();
        $this->assertDirectoryDoesNotExist($this->storage.'/app');

        [$status, $output] = $this->command();
        $this->assertSame(0, $status, $output);
        $this->assertSame(array_keys(Plan::MIGRATIONS), $this->applied());
        $this->assertSame(1, DB::table('migrations')->whereIn('migration', array_keys(Plan::MIGRATIONS))->distinct()->count('batch'));
        $this->assertCount(18, $this->newTables());
        $this->assertStringContainsString('OK      Histórico idéntico', $output);
        $this->assertTrue($this->app->maintenanceMode()->active());

        // The operator's copy is the durable journal, line by line.
        preg_match_all('/^JOURNAL (.+)$/m', $output, $echoed);
        $stored = [];
        foreach (File::allFiles($this->storage.'/app/withdrawal-migration-journal') as $file) {
            $stored = [...$stored, ...file($file->getPathname(), FILE_IGNORE_NEW_LINES)];
        }
        $this->assertEqualsCanonicalizing($stored, $echoed[1]);
        $events = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $echoed[1]);
        $this->assertCount(10, array_filter($events, fn (array $event): bool => $event['state'] === 'migration_started'));
        $this->assertCount(10, array_filter($events, fn (array $event): bool => $event['state'] === 'migration_returned_awaiting_laravel_record'));
        $this->assertCount(8, array_filter($events, fn (array $event): bool => $event['state'] === 'schema_verified_awaiting_laravel_record'));
        $this->assertSame('migrations_registered', end($events)['state']);
        foreach (['re_test_deployment_secret', (string) config('app.key'), 'password'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }

        // Applied: only the postflight remains, and new rows are reported.
        [$status, $output] = $this->command();
        $this->assertSame(0, $status, $output);
        $this->assertStringNotContainsString('JOURNAL', $output);
        DB::table('category_archive_events')->getConnection()->statement('SET SESSION check_constraint_checks = 0');
        $this->root->exec('DROP TRIGGER '.self::DATABASE.'.'.DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')->value('TRIGGER_NAME'));
        [$status, $output] = $this->command(['--check' => true]);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('definición, triggers o propietario no conformes', $output);
    }

    #[DataProvider('blockedStates')]
    public function test_any_unmet_condition_stops_before_the_first_ddl(string $state, string $message): void
    {
        $options = [];
        match ($state) {
            'open' => $this->kernel()->call('up'),
            'file maintenance' => config(['app.maintenance.driver' => 'file']),
            'production url' => config(['app.url' => 'https://api.galotxesmonover.es']),
            'missing' => DB::table('migrations')->where('migration', Plan::BASELINE)->delete(),
            'unknown' => DB::table('migrations')->insert(['migration' => '2027_01_01_000000_other', 'batch' => 9]),
            'gap' => DB::table('migrations')->insert(['migration' => self::SECOND, 'batch' => 9]),
            'orphan table' => DB::statement('CREATE TABLE cup_renunciations (id INT)'),
            'orphan column' => DB::statement('ALTER TABLE categories ADD archived_at DATETIME(6) NULL'),
            'constraint' => DB::statement('CREATE TABLE other (id INT, CONSTRAINT ck_cewo_actor CHECK (id > 0))'),
            'trigger' => DB::statement('CREATE TRIGGER other BEFORE DELETE ON seasons FOR EACH ROW SET @x = 1'),
            'process' => $this->root->exec("REVOKE PROCESS ON *.* FROM 'galotxas_test'@'%'"),
            'session' => $this->root->exec('USE '.self::DATABASE),
            'resume' => $options = ['--resume' => true],
            'backup' => $options = ['--backup-sha256' => 'x'],
        };
        // Global grants apply to new sessions. Same Connection: no second session.
        DB::reconnect('mariadb');
        [$status, $output] = $this->command($options);
        if ($state === 'process') {
            $this->root->exec("GRANT PROCESS ON *.* TO 'galotxas_test'@'%'");
        }
        $this->assertSame(1, $status, $output);
        $this->assertTrue(str_contains($output, $message), $output);
        $this->assertStringNotContainsString('JOURNAL', $output);
        $this->assertFalse(Schema::hasTable('category_entry_withdrawals'));
    }

    public static function blockedStates(): array
    {
        return array_map(null, ...[[
            'open', 'file maintenance', 'production url', 'missing', 'unknown', 'gap', 'orphan table', 'orphan column',
            'constraint', 'trigger', 'process', 'session', 'resume', 'backup',
        ], [
            'la aplicación está abierta', 'APP_MAINTENANCE_DRIVER=cache', 'las URL no corresponden', 'el registro anterior', 'el registro anterior',
            'no son un tramo inicial', 'sin registrar, pero existen cup_renunciations', 'archived_at no corresponde',
            'nombres ya utilizados', 'triggers ajenos', 'faltan: PROCESS', 'conexiones: 1', 'ninguna ejecución parcial', '--backup-sha256',
        ]]);
    }

    public function test_a_person_must_confirm_the_exact_destination(): void
    {
        foreach ([[[], 'si', true], [[], null, true], [[], str_replace('staging', 'production', self::PHRASE), true], [[], self::PHRASE, false]] as $arguments) {
            [$status, $output] = $this->command(...$arguments);
            $this->assertSame(1, $status, $output);
        }
        $this->app->instance('env', 'testing');
        $this->assertSame(1, $this->command()[0]);
        $this->app->instance('env', 'staging');
        // Reopened while the question was waiting for its answer.
        [$status, $output] = $this->command(answer: function (): string {
            $this->app->maintenanceMode()->deactivate();

            return self::PHRASE;
        });
        $this->assertSame(1, $status);
        $this->assertStringContainsString('El estado ha cambiado', $output);
        $this->assertUntouched();
    }

    public function test_plain_migrate_outside_the_procedure_applies_the_first_migration_and_stops(): void
    {
        $this->withoutMockingConsoleOutput();
        try {
            $this->kernel()->call('migrate', ['--force' => true]);
            $this->fail('El segundo paso debía rechazarse.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('Sin bypass', $failure->getMessage());
        }
        // Not absolute protection: the first migration has no guard.
        $this->assertSame([self::FIRST], $this->applied());
        $this->assertSame(['category_entry_withdrawals', 'category_entry_withdrawal_matches'], $this->newTables());

        [$status, $output] = $this->command();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('1 ya aplicadas: exige diagnóstico y --resume', $output);
        [$status, $output] = $this->command(['--resume' => true]);
        $this->assertSame(1, $status, 'La frase de reanudación es distinta');
        [$status, $output] = $this->command(['--resume' => true], str_replace('MIGRAR', 'REANUDAR', self::PHRASE));
        $this->assertSame(0, $status, $output);
        $this->assertSame(array_keys(Plan::MIGRATIONS), $this->applied());
    }

    public function test_failure_in_the_middle_is_partial_and_never_recovered_automatically(): void
    {
        $count = 0;
        Event::listen(MigrationStarted::class, function () use (&$count): void {
            if (++$count === 3) {
                $this->root->exec('CREATE TABLE '.self::DATABASE.'.game_match_result_revisions (id INT)');
            }
        });
        [$status, $output] = $this->command();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('DETENIDO', $output);
        $this->assertStringContainsString('"state":"stopped"', $output);
        $this->assertSame([self::FIRST, self::SECOND], $this->applied());
        foreach ([[], ['--resume' => true]] as $options) {
            [$status, $output] = $this->command($options, str_replace('MIGRAR', $options ? 'REANUDAR' : 'MIGRAR', self::PHRASE));
            $this->assertSame(1, $status);
            $this->assertStringContainsString(self::THIRD.': sin registrar, pero existen', $output);
            $this->assertStringContainsString('Ejecución anterior: stopped', $output);
        }
        $this->assertSame([self::FIRST, self::SECOND], $this->applied());
    }

    /**
     * First migration, without a journal of its own: its CREATE waits on a lock
     * while the process is interrupted. Later one: a frozen terminal stops the
     * process between its statements, and then it is interrupted.
     */
    #[DataProvider('interruptions')]
    public function test_interrupted_process_leaves_a_detectable_state(int $signal, bool $release, bool $later): void
    {
        DB::disconnect('mariadb');
        $process = $this->process();
        $input = new InputStream;
        $process->setInput($input)->start();
        $this->waitFor($process, 'Escribe exactamente');
        $input->write(self::PHRASE."\n");
        $this->waitFor($process, $later ? '"migration_returned_awaiting_laravel_record"' : 'JOURNAL');
        if ($later) {
            $this->waitForServerState("COMMAND = 'Sleep' AND TIME >= 1", 2);
        } else {
            $this->root->exec('LOCK TABLES '.self::DATABASE.'.categories WRITE');
            $this->waitForServerState("STATE = 'Waiting for table metadata lock'", 1, $process);
        }
        $process->signal($signal);
        if ($release) {
            $this->root->exec('UNLOCK TABLES');
        }
        $process->wait();
        $this->assertFalse($process->isSuccessful());
        // What the operator's terminal already received survives the container.
        $this->assertStringContainsString('"state":"migration_started"', $process->getOutput());
        $this->root->exec('UNLOCK TABLES');
        $this->waitForServer();

        $applied = $this->applied();
        $plan = array_keys(Plan::MIGRATIONS);
        $current = $plan[count($applied)];
        $this->assertSame(array_slice($plan, 0, count($applied)), $applied);
        $this->assertSame($later, $applied !== []);
        $resume = $later ? ['--resume' => true] : [];
        $tables = array_values(array_intersect(Plan::MIGRATIONS[$current], $this->newTables()));
        [$status, $check] = $this->command(['--check' => true] + $resume);
        $this->assertStringContainsString('Ejecución anterior: migration_started '.$current, $check);
        $unresolved = str_contains($check, 'BLOQUEO Journals');
        $this->assertSame($tables === [] && ! $unresolved ? 0 : 1, $status, $check);

        // Container gone: only the schema can tell. A pending migration may
        // have executed DDL, even after its client died.
        File::deleteDirectory($this->storage.'/app');
        [$status, $check] = $this->command(['--check' => true] + $resume);
        $this->assertSame($tables === [] ? 0 : 1, $status, $check);
        if ($tables !== []) {
            $this->assertStringContainsString($current.': sin registrar, pero existen '.$tables[0], $check);
        }
        $this->assertSame($applied, $this->applied());
    }

    public static function interruptions(): array
    {
        // Numbers: like production, the image has no pcntl constants.
        return [
            'primera, SIGKILL' => [9, true, false],
            'primera, SIGHUP al cerrar la consola' => [1, false, false],
            'primera, SIGINT con Ctrl+C' => [2, false, false],
            'posterior, SIGKILL con la terminal detenida' => [9, false, true],
            'posterior, SIGHUP con la terminal detenida' => [1, false, true],
        ];
    }

    /** Without $process its terminal is left unread, so it fills up and stops the command. */
    private function waitForServerState(string $condition, int $sessions, ?Process $process = null): void
    {
        for ($attempt = 0; $attempt < 1000; $attempt++) {
            $process?->getOutput();
            if ((int) $this->root->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = '".self::DATABASE."' AND {$condition}")->fetchColumn() === $sessions) {
                return;
            }
            usleep(5_000);
        }
        $this->fail('No se ha alcanzado el punto de interrupción.');
    }

    private function process(): Process
    {
        $process = new Process([PHP_BINARY, 'artisan', 'withdrawals:migrate', '--backup-sha256='.str_repeat('a', 64)], base_path(), [
            'APP_ENV' => 'staging', 'APP_DEBUG' => 'false', 'APP_KEY' => config('app.key'), 'APP_URL' => config('app.url'),
            'FRONTEND_URL' => config('app.frontend_url'), 'CORS_ALLOWED_ORIGINS' => config('app.frontend_url'), 'TRUSTED_PROXIES' => '*',
            'APP_MAINTENANCE_DRIVER' => 'cache', 'APP_MAINTENANCE_STORE' => 'database', 'LOG_CHANNEL' => 'stderr',
            'DB_CONNECTION' => 'mariadb', 'DB_HOST' => 'test-db', 'DB_PORT' => '3306', 'DB_DATABASE' => self::DATABASE,
            'DB_USERNAME' => 'galotxas_test', 'DB_PASSWORD' => 'galotxas_test', 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'database', 'SESSION_SECURE_COOKIE' => 'true', 'FILESYSTEM_DISK' => 'local', 'MAIL_MAILER' => 'array',
            'MAIL_FROM_ADDRESS' => 'no-reply@staging.invalid', 'MAIL_FROM_NAME' => 'staging', 'RESEND_API_KEY' => '',
            'CONTACT_FORM_ENABLED' => 'false', 'CONTACT_NOTIFICATION_ENABLED' => 'false', 'SCHOOL_ENROLLMENT_ENABLED' => 'false',
            'PUBLIC_IDENTITY_AUTHORIZATION_ENABLED' => 'false', 'PUBLIC_IDENTITY_NOTIFICATION_ENABLED' => 'false',
            'DEPLOYMENT_SCHEDULER_ENABLED' => 'false', 'SPA_SESSION_AUTH_ENABLED' => 'false',
            'LARAVEL_STORAGE_PATH' => $this->storage,
        ]);

        return $process->setPty(true)->setTimeout(60);
    }

    private function waitFor(Process $process, string $text): void
    {
        $deadline = microtime(true) + 40;
        while (! str_contains($process->getOutput(), $text)) {
            if (! $process->isRunning() || microtime(true) > $deadline) {
                $this->fail("Sin «{$text}»: ".$process->getOutput());
            }
            usleep(2_000);
        }
    }

    private function waitForServer(): void
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if ((int) $this->root->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = 'galotxas_test' AND DB = '".self::DATABASE."' AND ID <> "
                .(int) DB::scalar('SELECT CONNECTION_ID()'))->fetchColumn() === 0) {
                return;
            }
            usleep(100_000);
        }
        $this->fail('El servidor conserva la sesión interrumpida.');
    }
}
