<?php

namespace Tests\Feature;

use App\Console\Commands\MigrateWithdrawals;
use App\Support\Migrations\WithdrawalMigrationInspector;
use App\Support\Migrations\WithdrawalMigrationPlan as Plan;
use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\MigrationsStarted;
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

    /** As Railway declares it: an unescaped _ would match other databases. */
    private const SCOPE = '`galotxas\_remote\_rehearsal`';

    private const PHRASE = 'MIGRAR staging '.self::DATABASE.'@test-db';

    private const RESUME = 'REANUDAR staging '.self::DATABASE.'@test-db';

    private const FIRST = '2026_11_08_000000_create_category_entry_withdrawals_tables';

    private const SECOND = '2026_11_14_000000_create_league_provenance_tables';

    private const THIRD = '2026_11_15_000000_create_game_match_result_revisions_table';

    /** Any other client blocks the command, so this one is closed before each run. */
    private ?PDO $root = null;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('test-db', config('database.connections.mariadb.host'));
        // Earlier test classes may leave a session open, and any session blocks the command.
        foreach ($this->root()->query("SELECT ID FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND USER IN ('root', 'galotxas_test')")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $this->root()->exec('KILL '.(int) $id);
        }
        $this->root()->exec('DROP DATABASE IF EXISTS '.self::DATABASE);
        $this->root()->exec('CREATE DATABASE '.self::DATABASE.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $this->root()->exec('GRANT ALL PRIVILEGES ON '.self::SCOPE.".* TO 'galotxas_test'@'%'");
        $this->root()->exec("GRANT PROCESS ON *.* TO 'galotxas_test'@'%'");

        $this->configureValidStaging();
        config(['database.connections.mariadb.password' => 'galotxas_test', 'database.connections.mariadb.database' => self::DATABASE,
            'app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'database']);
        DB::purge('mariadb');
        $this->storage = sys_get_temp_dir().'/withdrawals-'.bin2hex(random_bytes(6));
        mkdir($this->storage, 0700);
        $this->app->useStoragePath($this->storage);
        $this->useReleaseMigrations();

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
        $this->root()->exec('UNLOCK TABLES');
        $this->root()->exec('DROP DATABASE IF EXISTS '.self::DATABASE);
        $this->root()->exec("REVOKE PROCESS ON *.* FROM 'galotxas_test'@'%'");
        $this->root()->exec('REVOKE ALL PRIVILEGES ON '.self::SCOPE.".* FROM 'galotxas_test'@'%'");
        $this->root = null;
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /**
     * The procedure is closed over the release it deployed, and it blocks when
     * any later migration exists. The rehearsal keeps that release's files.
     */
    private function useReleaseMigrations(): void
    {
        $source = database_path();
        $release = $this->storage.'/release-database';
        mkdir($release.'/migrations', 0700, true);
        symlink($source.'/schema', $release.'/schema');
        foreach (glob($source.'/migrations/*.php') as $path) {
            if (basename($path, '.php') <= array_key_last(Plan::MIGRATIONS)) {
                symlink($path, $release.'/migrations/'.basename($path));
            }
        }
        $this->app->useDatabasePath($release);
    }

    private function root(): PDO
    {
        return $this->root ??= $this->client('root', 'root_test');
    }

    private function client(string $user, string $password): PDO
    {
        return new PDO('mysql:host=test-db', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function kernel(): Kernel
    {
        return $this->app->make(Kernel::class);
    }

    public function test_a_later_migration_keeps_the_closed_procedure_blocked(): void
    {
        touch(database_path('migrations/2026_12_27_000000_later_release.php'));
        [$status, $output] = $this->command(['--check' => true]);
        $this->assertSame(1, $status, $output);
        $this->assertStringContainsString('los archivos desplegados no son los del plan', $output);
        $this->assertStringContainsString('No se ha ejecutado ningún DDL.', $output);
    }

    /** @return array{int, string} */
    private function command(array $options = [], string|Closure|null $answer = self::PHRASE, bool $terminal = true): array
    {
        $this->root = null;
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

    /** What the operator keeps from --check, before the first migration. */
    private function reference(array $options = []): string
    {
        [$status, $output] = $this->command(['--check' => true] + $options);
        $this->assertSame(0, $status, $output);
        $this->assertSame(1, preg_match('/^Referencia histórica .*: ([0-9a-f]{64})$/m', $output, $match));

        return $match[1];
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
        $this->root()->exec('DROP TRIGGER '.self::DATABASE.'.'.DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')->value('TRIGGER_NAME'));
        [$status, $output] = $this->command(['--check' => true]);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('definición, triggers o propietario no conformes', $output);
    }

    #[DataProvider('blockedStates')]
    public function test_any_unmet_condition_stops_before_the_first_ddl(string $state, string $message): void
    {
        $options = [];
        $held = null;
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
            'process' => $this->root()->exec("REVOKE PROCESS ON *.* FROM 'galotxas_test'@'%'"),
            'session' => ($held = $this->client('root', 'root_test'))->exec('USE '.self::DATABASE),
            'session without database' => $held = $this->client('root', 'root_test'),
            'other account' => $held = $this->otherAccount(),
            'wildcard scope' => $this->root()->exec('REVOKE ALL PRIVILEGES ON '.self::SCOPE.".* FROM 'galotxas_test'@'%'")
                + $this->root()->exec('GRANT ALL PRIVILEGES ON `'.self::DATABASE."`.* TO 'galotxas_test'@'%'"),
            'changed history' => $options = ['--history-sha256' => str_repeat('0', 64)],
            'resume' => $options = ['--resume' => true],
            'backup' => $options = ['--backup-sha256' => 'x'],
        };
        // Global grants apply to new sessions. Same Connection: no second session.
        DB::reconnect('mariadb');
        [$status, $output] = $this->command($options);
        $held = null;
        $this->root()->exec("GRANT PROCESS ON *.* TO 'galotxas_test'@'%'");
        if ($state === 'process') {
            // Never reported as quiet: other accounts were simply invisible.
            $this->assertStringContainsString('BLOQUEO Sin otras conexiones ni transacciones: no concluyente', $output);
        }
        if ($state === 'other account') {
            $this->root()->exec("DROP USER 'other_rehearsal'@'%'");
        }
        if ($state === 'wildcard scope') {
            $this->root()->exec('REVOKE ALL PRIVILEGES ON `'.self::DATABASE."`.* FROM 'galotxas_test'@'%'");
            $this->root()->exec('GRANT ALL PRIVILEGES ON '.self::SCOPE.".* TO 'galotxas_test'@'%'");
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
            'constraint', 'trigger', 'process', 'session', 'session without database', 'other account', 'wildcard scope', 'changed history', 'resume', 'backup',
        ], [
            'la aplicación está abierta', 'APP_MAINTENANCE_DRIVER=cache', 'las URL no corresponden', 'el registro anterior', 'el registro anterior',
            'no son un tramo inicial', 'sin registrar, pero existen cup_renunciations', 'archived_at no corresponde',
            'nombres ya utilizados', 'triggers ajenos', 'faltan: PROCESS', 'conexiones: 1', 'conexiones: 1', 'conexiones: 1', 'faltan: SELECT', 'el histórico ha cambiado', 'ninguna ejecución parcial', '--backup-sha256',
        ]]);
    }

    private function otherAccount(): PDO
    {
        $this->root()->exec("CREATE USER 'other_rehearsal'@'%' IDENTIFIED BY 'other'");

        return $this->client('other_rehearsal', 'other');
    }

    #[DataProvider('grantedScopes')]
    public function test_a_grant_scope_names_a_database_only_when_it_is_literal(string $scope, ?string $database): void
    {
        $this->assertSame($database, WithdrawalMigrationInspector::grantedDatabase($scope));
    }

    public static function grantedScopes(): array
    {
        return [
            'staging' => ['`galotxas\\_staging`', 'galotxas_staging'], 'production' => ['`galotxas`', 'galotxas'],
            'wildcard _' => ['`galotxas_staging`', null], 'wildcard %' => ['`galotxas%`', null], 'all' => ['`%`', null],
            'mixed' => ['`galotxas\\_stagin_`', null], 'literal %' => ['`a\\%b`', 'a%b'], 'backtick' => ['`a``b`', 'a`b'], 'dangling' => ['`a\\`', null],
        ];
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
        $history = $this->reference();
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
        $this->assertSame(1, $status);
        $this->assertStringContainsString('registrada antes de la primera migración', $output);
        $resume = ['--resume' => true, '--history-sha256' => $history];
        $this->assertSame(1, $this->command($resume)[0], 'La frase de reanudación es distinta');
        [$status, $output] = $this->command($resume, self::RESUME);
        $this->assertSame(0, $status, $output);
        $this->assertSame(array_keys(Plan::MIGRATIONS), $this->applied());
    }

    public function test_failure_in_the_middle_is_partial_and_never_recovered_automatically(): void
    {
        $count = 0;
        Event::listen(MigrationStarted::class, function () use (&$count): void {
            if (++$count === 3) {
                $this->root()->exec('CREATE TABLE '.self::DATABASE.'.game_match_result_revisions (id INT)');
            }
        });
        [$status, $output] = $this->command();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('DETENIDO', $output);
        $this->assertStringContainsString('"state":"stopped"', $output);
        $this->assertSame([self::FIRST, self::SECOND], $this->applied());
        foreach ([[], ['--resume' => true]] as $options) {
            [$status, $output] = $this->command($options, $options ? self::RESUME : self::PHRASE);
            $this->assertSame(1, $status);
            $this->assertStringContainsString(self::THIRD.': sin registrar, pero existen', $output);
            $this->assertStringContainsString('Ejecución anterior: stopped', $output);
        }
        $this->assertSame([self::FIRST, self::SECOND], $this->applied());
    }

    /** Two migrations registered, nothing else created: the only state that can continue. */
    private function interruptBetweenMigrations(): string
    {
        $history = $this->reference();
        $count = 0;
        Event::listen(MigrationStarted::class, function () use (&$count): void {
            if (++$count === 3) {
                throw new \RuntimeException('Interrupción sintética');
            }
        });
        $this->assertSame(1, $this->command()[0]);
        $this->assertSame([self::FIRST, self::SECOND], $this->applied());
        $this->assertCount(5, $this->newTables());

        return $history;
    }

    public function test_an_exact_initial_section_resumes_against_the_original_reference(): void
    {
        $history = $this->interruptBetweenMigrations();
        // The reference does not move with the applied migrations.
        $this->assertSame($history, $this->reference(['--resume' => true, '--history-sha256' => $history]));
        [$status, $output] = $this->command(['--resume' => true, '--history-sha256' => $history], self::RESUME);
        $this->assertSame(0, $status, $output);
        $this->assertSame(array_keys(Plan::MIGRATIONS), $this->applied());
        $this->assertStringContainsString('"history_sha256":"'.$history.'"', $output);
        $this->assertStringContainsString('"backup_sha256_declared"', $output);
        $this->assertStringContainsString('OK      Referencia histórica original', $output);
        // After losing the terminal, the postflight still compares with it.
        $this->assertSame(0, $this->command(['--check' => true, '--history-sha256' => $history])[0]);
        DB::table('seasons')->update(['name' => 'Alterada']);
        [$status, $output] = $this->command(['--check' => true, '--history-sha256' => $history]);
        $this->assertSame(1, $status);
        $this->assertStringContainsString('BLOQUEO Referencia histórica original', $output);
    }

    #[DataProvider('ambiguousStates')]
    public function test_an_ambiguous_state_never_resumes(string $state, string $message): void
    {
        $history = $this->interruptBetweenMigrations();
        $journals = $this->storage.'/app/withdrawal-migration-journal';
        $execution = glob($journals.'/execution/*.jsonl')[0];
        match ($state) {
            'history changed after the failure' => DB::table('seasons')->update(['name' => 'Alterada']),
            'other reference' => $history = str_repeat('0', 64),
            'truncated journal' => file_put_contents($execution, substr(file_get_contents($execution), 0, -20)),
            'empty journal' => file_put_contents($journals.'/provenance/x.jsonl', ''),
            'registered table missing' => DB::statement('DROP TABLE category_entry_withdrawal_matches'),
            'registered table altered' => DB::statement('ALTER TABLE league_category_geneses ADD extra INT NULL'),
            'index missing' => DB::statement('ALTER TABLE category_entry_withdrawals DROP CONSTRAINT category_entry_withdrawals_reason_check'),
            'row in a new table' => DB::table('category_entry_withdrawals')->insert($this->withdrawal()),
            'unregistered table' => DB::statement('CREATE TABLE game_match_result_revisions (id INT)'),
            'registered without its tables' => DB::table('migrations')->insert(['migration' => self::THIRD, 'batch' => 99]),
        };
        [$status, $output] = $this->command(['--resume' => true, '--history-sha256' => $history], self::RESUME);
        $this->assertSame(1, $status, $output);
        $this->assertTrue(str_contains($output, $message), $output);
        $this->assertStringNotContainsString('JOURNAL', $output);
    }

    public static function ambiguousStates(): array
    {
        return [
            ['history changed after the failure', 'el histórico ha cambiado'], ['other reference', 'no coincide con la del journal'],
            ['truncated journal', 'Journal incompleto'], ['empty journal', 'Journal vacío'],
            ['registered table missing', 'registrada, pero falta'], ['registered table altered', 'no conformes: league_category_geneses'],
            ['index missing', 'no conformes: category_entry_withdrawals'], ['row in a new table', 'tablas nuevas con filas'],
            ['unregistered table', 'sin registrar, pero existen'], ['registered without its tables', 'registrada, pero falta'],
        ];
    }

    private function withdrawal(): array
    {
        $category = DB::table('categories')->value('id');
        $user = DB::table('users')->insertGetId(['name' => 'S', 'email' => 's@example.test', 'password' => 'x']);
        $player = DB::table('players')->insertGetId(['user_id' => $user, 'slug' => 's', 'nickname' => 's', 'birth_date' => '1990-01-01', 'gender' => 'male']);
        $entry = DB::table('category_entries')->insertGetId(['category_id' => $category, 'entry_type' => 'player', 'player_id' => $player]);

        return ['category_entry_id' => $entry, 'affected_player_id' => $player, 'actor_user_id' => $user, 'reason' => 'x',
            'confirmed_digest' => str_repeat('a', 64), 'withdrawn_at' => now()];
    }

    public function test_interruption_before_the_first_ddl_leaves_nothing_and_can_start_again(): void
    {
        DB::disconnect('mariadb');
        $process = $this->process();
        $process->setInput(new InputStream)->start();
        $this->waitFor($process, 'Escribe exactamente');
        $process->signal(9);
        $process->wait();
        $this->assertUntouched();
        $this->assertDirectoryDoesNotExist($this->storage.'/app');

        $interrupt = true;
        Event::listen(MigrationsStarted::class, function () use (&$interrupt): void {
            if ($interrupt) {
                throw new \RuntimeException('Interrupción sintética');
            }
        });
        [$status, $output] = $this->command();
        $this->assertSame(1, $status);
        $this->assertStringContainsString('Detenido antes de la primera migración', $output);
        $this->assertUntouched();
        $interrupt = false;
        [$status, $output] = $this->command();
        $this->assertSame(0, $status, $output);
    }

    /**
     * First migration, without a journal of its own: its CREATE waits on a lock
     * while the process is interrupted. Later one: a frozen terminal stops the
     * process between its statements, and then it is interrupted.
     */
    #[DataProvider('interruptions')]
    public function test_interrupted_process_leaves_a_detectable_state(int $signal, bool $release, bool $later): void
    {
        $history = $this->reference();
        DB::disconnect('mariadb');
        $this->root = null;
        $process = $this->process();
        $input = new InputStream;
        $process->setInput($input)->start();
        $this->waitFor($process, 'Escribe exactamente');
        $input->write(self::PHRASE."\n");
        $this->waitFor($process, $later ? '"migration_returned_awaiting_laravel_record"' : 'JOURNAL');
        if ($later) {
            $this->waitForServerState("COMMAND = 'Sleep' AND TIME >= 1", 2);
        } else {
            $this->root()->exec('LOCK TABLES '.self::DATABASE.'.categories WRITE');
            $this->waitForServerState("STATE = 'Waiting for table metadata lock'", 1, $process);
        }
        $process->signal($signal);
        if ($release) {
            $this->root()->exec('UNLOCK TABLES');
        }
        $process->wait();
        $this->assertFalse($process->isSuccessful());
        // What the operator's terminal already received survives the container.
        $this->assertStringContainsString('"state":"migration_started"', $process->getOutput());
        $this->root()->exec('UNLOCK TABLES');
        $this->waitForServer();

        $applied = $this->applied();
        $plan = array_keys(Plan::MIGRATIONS);
        $current = $plan[count($applied)];
        $this->assertSame(array_slice($plan, 0, count($applied)), $applied);
        $this->assertSame($later, $applied !== []);
        $resume = $later ? ['--resume' => true, '--history-sha256' => $history] : [];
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
            if ((int) $this->root()->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = '".self::DATABASE."' AND {$condition}")->fetchColumn() === $sessions) {
                return;
            }
            usleep(5_000);
        }
        $this->fail('No se ha alcanzado el punto de interrupción.');
    }

    private function process(): Process
    {
        $this->root = null;
        $process = new Process([PHP_BINARY, 'tests/Support/WithdrawalRehearsalArtisan.php', 'withdrawals:migrate', '--backup-sha256='.str_repeat('a', 64)], base_path(), [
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
            'LARAVEL_STORAGE_PATH' => $this->storage, 'REHEARSAL_DATABASE_PATH' => database_path(),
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
            if ((int) $this->root()->query("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE USER = 'galotxas_test' AND DB = '".self::DATABASE."' AND ID <> "
                .(int) DB::scalar('SELECT CONNECTION_ID()'))->fetchColumn() === 0) {
                return;
            }
            usleep(100_000);
        }
        $this->fail('El servidor conserva la sesión interrumpida.');
    }
}
