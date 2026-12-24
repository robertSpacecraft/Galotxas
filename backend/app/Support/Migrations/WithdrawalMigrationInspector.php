<?php

namespace App\Support\Migrations;

use App\Services\DeploymentReadinessService;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Read-only observations around the ten withdrawal migrations. It never decides
 * a recovery: anything it cannot recognise exactly is reported as a blocker.
 */
class WithdrawalMigrationInspector
{
    private const READINESS_MIGRATIONS = 'Migraciones';

    /** The maintenance flag, sessions and locks are infrastructure, not history. */
    private const VOLATILE = ['cache', 'cache_locks', 'sessions'];

    private const PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', 'REFERENCES', 'LOCK TABLES', 'TRIGGER'];

    public function __construct(
        private readonly Application $app,
        private readonly DeploymentReadinessService $readiness,
    ) {}

    /** @return array<string, string> technical identity, without credentials */
    public function target(): array
    {
        $config = DB::connection()->getConfig();
        $server = $this->row('SELECT VERSION() AS version, @@hostname AS hostname, DATABASE() AS db, CURRENT_USER() AS account');

        return array_filter([
            'Entorno' => $this->app->environment(),
            'API' => (string) config('app.url'),
            'Destino' => sprintf('%s@%s:%s/%s', $config['username'] ?? '', $config['host'] ?? '', $config['port'] ?? '', $config['database'] ?? ''),
            'Servidor' => $server['hostname'].' · MariaDB '.$server['version'],
            'Sesión' => $server['account'].' · '.$server['db'],
            'Railway' => implode(' / ', array_filter(array_map(fn (string $name): string => (string) getenv($name),
                ['RAILWAY_PROJECT_NAME', 'RAILWAY_ENVIRONMENT_NAME', 'RAILWAY_SERVICE_NAME']))),
            'Commit' => (string) getenv('RAILWAY_GIT_COMMIT_SHA'),
        ]);
    }

    /** @return list<string> */
    public function applied(): array
    {
        return DB::table('migrations')->orderBy('id')->pluck('migration')->all();
    }

    /** @return list<string> */
    public function pending(): array
    {
        return array_values(array_diff(array_keys(WithdrawalMigrationPlan::MIGRATIONS), $this->applied()));
    }

    /**
     * Everything that must hold before the first DDL of the whole plan.
     *
     * @param  array{execution: string, provenance: string, revisions: string}  $journals
     * @param  string|null  $reference  history() recorded before the first migration
     * @return list<array{string, bool, string}>
     */
    public function preflight(bool $resume, array $journals, ?string $reference): array
    {
        $checks = [];
        $check = function (string $name, Closure $probe) use (&$checks): void {
            try {
                $problem = $probe();
            } catch (Throwable $failure) {
                // The class is enough: a driver message may carry connection data.
                $problem = $failure instanceof RuntimeException && ! $failure instanceof \PDOException
                    ? $failure->getMessage() : 'comprobación no concluyente ('.class_basename($failure).')';
            }
            $checks[] = [$name, $problem === null, $problem ?? 'conforme'];
        };

        $check('Entorno y configuración de despliegue', $this->deployment(...));
        $check('Destino admitido por las dos guardas', $this->admission(...));
        $check('Mantenimiento persistente activo', $this->maintenance(...));
        $check('Lista de migraciones', fn (): ?string => $this->plan($resume));
        $check('Objetos de cada migración', $this->objects(...));
        $check('DDL revisado y nombres libres', $this->artifacts(...));
        $check('Journals sin ejecuciones pendientes de resolver', fn (): ?string => $this->journals(array_values($journals)));
        $check('Referencia histórica original', fn (): ?string => $this->reference($resume, $journals['execution'], $reference));
        $check('Servidor MariaDB', $this->server(...));
        $check('Privilegios de la cuenta', $this->privileges(...));
        $check('Datos incompatibles', fn (): ?string => DB::table('category_entries')->where('status', 'withdrawn')->exists()
            && in_array(array_key_first(WithdrawalMigrationPlan::MIGRATIONS), $this->pending(), true)
            ? 'hay inscripciones withdrawn sin evidencia' : null);
        $check('Sin otras conexiones ni transacciones', $this->quiet(...));

        return $checks;
    }

    /**
     * @param  array<string, string>|null  $before
     * @return list<array{string, bool, string}>
     */
    public function postflight(?array $before, ?string $reference): array
    {
        $applied = $this->applied();
        $plan = array_keys(WithdrawalMigrationPlan::MIGRATIONS);
        $problems = $this->schemaProblems();
        $filled = $this->filled();
        $checks = [
            ['Diez migraciones registradas en orden', array_slice($applied, -count($plan)) === $plan, count($applied).' en total'],
            ['Dieciocho tablas, 22 triggers y archived_at conformes', $problems === [], $problems === [] ? 'conforme' : implode('; ', $problems)],
            ['Tablas nuevas sin filas', $filled === [], $filled === [] ? 'el código anterior puede leer; no debe volver a escribir' : 'con datos: '.implode(', ', $filled)],
        ];
        if ($before !== null) {
            $after = $this->fingerprint();
            $changed = array_keys(array_diff_assoc($before, $after) + array_diff_assoc($after, $before));
            $checks[] = ['Histórico idéntico', $changed === [], $changed === [] ? count($before).' tablas' : 'cambios en: '.implode(', ', $changed)];
        }
        if ($reference !== null) {
            $same = $this->history() === $reference;
            $checks[] = ['Referencia histórica original', $same, $same ? 'conforme' : 'el histórico no coincide con la referencia indicada'];
        }
        $readiness = $this->readinessFailures(false);
        $checks[] = ['deploy:check', $readiness === [], $readiness === [] ? 'conforme' : implode(', ', $readiness)];

        return $checks;
    }

    /** @return list<string> new tables that already hold rows: the previous release must not write again */
    public function filled(): array
    {
        return array_values(array_filter($this->existing(), fn (string $table): bool => DB::table($table)->exists()));
    }

    /** One value to keep outside the container: it does not depend on how many migrations are applied. */
    public function history(): string
    {
        return hash('sha256', json_encode($this->fingerprint(), JSON_THROW_ON_ERROR));
    }

    /**
     * Rows, values and definition of every previous table. Values never leave
     * the server: each row is reduced to a digest before aggregation.
     *
     * @return array<string, string>
     */
    public function fingerprint(): array
    {
        $columns = [];
        foreach (DB::select('SELECT c.TABLE_NAME AS t, c.COLUMN_NAME AS c FROM information_schema.COLUMNS c
            JOIN information_schema.TABLES b ON b.TABLE_SCHEMA = c.TABLE_SCHEMA AND b.TABLE_NAME = c.TABLE_NAME
            WHERE c.TABLE_SCHEMA = DATABASE() AND b.TABLE_TYPE = \'BASE TABLE\' ORDER BY c.TABLE_NAME, c.ORDINAL_POSITION') as $column) {
            if (! in_array($column->t, [...WithdrawalMigrationPlan::tables(), ...self::VOLATILE], true)
                && [$column->t, $column->c] !== ['categories', 'archived_at']) {
                $columns[$column->t][] = $column->c;
            }
        }
        $result = [];
        foreach ($columns as $table => $names) {
            $row = implode(',', array_map(fn (string $name): string => "COALESCE(HEX(CAST(`{$name}` AS BINARY)), 'NULL')", $names));
            $where = $table === 'migrations'
                ? " WHERE migration NOT IN ('".implode("','", array_keys(WithdrawalMigrationPlan::MIGRATIONS))."')" : '';
            $data = $this->row("SELECT COUNT(*) AS n, COALESCE(BIT_XOR(CAST(CONV(SUBSTR(h, 1, 16), 16, 10) AS UNSIGNED)), 0) AS a,
                COALESCE(BIT_XOR(CAST(CONV(SUBSTR(h, 17, 16), 16, 10) AS UNSIGNED)), 0) AS b
                FROM (SELECT SHA2(CONCAT_WS(',', {$row}), 256) AS h FROM `{$table}`{$where}) digests");
            $result[$table] = hash('sha256', implode('|', $data).$this->ddl($table));
        }

        return $result;
    }

    private function deployment(): ?string
    {
        $failures = $this->readinessFailures(true);
        $urls = config('app.url').' '.config('app.frontend_url');
        $production = str_contains($urls, '//api.galotxesmonover.es') || str_contains($urls, '//galotxesmonover.es');
        if ($this->app->environment() !== config('app.env') || $production !== ($this->app->environment() === 'production')) {
            $failures[] = 'las URL no corresponden al entorno';
        }

        return $failures === [] ? null : implode(', ', $failures);
    }

    /** @return list<string> */
    private function readinessFailures(bool $beforeMigrating): array
    {
        return collect($this->readiness->check(true))
            ->reject(fn (array $check): bool => $check['passed'] || ($beforeMigrating && $check['name'] === self::READINESS_MIGRATIONS))
            ->pluck('name')->values()->all();
    }

    private function admission(): ?string
    {
        $config = DB::connection()->getConfig();
        $environment = $this->app->environment();
        RemoteMigrationWindow::run($environment, $config, static fn () => null, static function () use ($environment, $config): void {
            LeagueProvenanceMigration::assertAllowedConnection($environment, $config);
            GameMatchResultRevisionMigration::assertAllowedConnection($environment, $config);
        });

        return null;
    }

    private function maintenance(): ?string
    {
        // Only the shared database store survives replacing the container.
        if (config('app.maintenance.driver') !== 'cache' || config('app.maintenance.store') !== 'database'
            || config('cache.stores.database.driver') !== 'database') {
            return 'se requiere APP_MAINTENANCE_DRIVER=cache y APP_MAINTENANCE_STORE=database';
        }

        return $this->app->maintenanceMode()->active() ? null : 'la aplicación está abierta';
    }

    private function plan(bool $resume): ?string
    {
        $files = array_map(fn (string $path): string => basename($path, '.php'), glob(database_path('migrations/*.php')) ?: []);
        sort($files);
        $plan = array_keys(WithdrawalMigrationPlan::MIGRATIONS);
        $previous = array_values(array_diff($files, $plan));
        $applied = $this->applied();
        $done = array_values(array_intersect($applied, $plan));
        if (array_slice($files, -count($plan)) !== $plan || end($previous) !== WithdrawalMigrationPlan::BASELINE) {
            return 'los archivos desplegados no son los del plan';
        }
        if (array_diff($applied, $files) !== [] || array_diff($previous, $applied) !== [] || count($applied) !== count(array_unique($applied))) {
            return 'el registro anterior no coincide con el código desplegado';
        }
        if ($done !== array_slice($plan, 0, count($done)) || ($done !== [] && array_slice($applied, -count($done)) !== $done)) {
            return 'las migraciones aplicadas no son un tramo inicial del plan';
        }
        if (count($done) === count($plan)) {
            return 'no queda ninguna migración pendiente';
        }
        if ($resume !== ($done !== [])) {
            return $resume ? 'no hay ninguna ejecución parcial que reanudar'
                : count($done).' ya aplicadas: exige diagnóstico y --resume';
        }

        return null;
    }

    /** A pending migration may already have executed DDL: absence is proved, never assumed. */
    private function objects(): ?string
    {
        $problems = $this->schemaProblems();

        return $problems === [] ? (($filled = $this->filled()) === [] ? null : 'tablas nuevas con filas: '.implode(', ', $filled))
            : implode('; ', $problems);
    }

    /** @return list<string> */
    private function schemaProblems(): array
    {
        $existing = $this->existing();
        $pending = $this->pending();
        $account = $this->row('SELECT CURRENT_USER() AS account')['account'];
        $problems = [];
        foreach (WithdrawalMigrationPlan::MIGRATIONS as $migration => $tables) {
            $found = array_values(array_intersect($tables, $existing));
            if (in_array($migration, $pending, true)) {
                if ($found !== []) {
                    $problems[] = "{$migration}: sin registrar, pero existen ".implode(', ', $found);
                }

                continue;
            }
            foreach (array_diff($tables, $found) as $table) {
                $problems[] = "{$migration}: registrada, pero falta {$table}";
            }
            foreach ($found as $table) {
                if ($this->definition($table, $account) !== WithdrawalMigrationPlan::SCHEMA_SHA256[$table]) {
                    $problems[] = "definición, triggers o propietario no conformes: {$table}";
                }
            }
        }
        $archived = $this->count("SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'archived_at'");
        if ($archived !== (int) ! in_array(WithdrawalMigrationPlan::ARCHIVE, $pending, true)
            || ($archived === 1 && substr_count($this->ddl('categories', false), WithdrawalMigrationPlan::ARCHIVED_AT) !== 1)) {
            $problems[] = 'categories.archived_at no corresponde al registro';
        }
        $new = "'".implode("','", WithdrawalMigrationPlan::tables())."'";
        if ($this->count("SELECT COUNT(*) AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE NOT IN ({$new})") !== 0) {
            $problems[] = 'hay triggers ajenos al plan';
        }
        if ($pending === [] && $this->count('SELECT COUNT(*) AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()') !== WithdrawalMigrationPlan::TRIGGERS) {
            $problems[] = 'número de triggers distinto del previsto';
        }

        return $problems;
    }

    /** Checks every reviewed DDL artifact and name before the first statement of the plan. */
    private function artifacts(): ?string
    {
        $token = str_repeat('0', 32);
        $statements = [
            '2026_11_14_000000_create_league_provenance_tables' => array_map(LeagueProvenanceMigration::sql(...), LeagueProvenanceMigration::TABLES),
            '2026_11_15_000000_create_game_match_result_revisions_table' => array_map(GameMatchResultRevisionMigration::sql(...), GameMatchResultRevisionMigration::TABLES),
            '2026_12_18_000000_create_league_official_evidence' => LeagueOfficialEvidenceMigration::statements($token),
            CupDrawEvidenceMigration::NAME => CupDrawEvidenceMigration::statements($token),
            CupWithdrawalEvidenceMigration::NAME => CupWithdrawalEvidenceMigration::statements($token),
            CupOfficialEvidenceMigration::NAME => CupOfficialEvidenceMigration::statements($token),
            LeagueIncidentResolutionMigration::NAME => LeagueIncidentResolutionMigration::statements($token),
        ];
        $names = [];
        foreach (array_intersect_key($statements, array_flip($this->pending())) as $list) {
            preg_match_all('/CONSTRAINT `?(\w+)/', implode("\n", $list), $found);
            $names = [...$names, ...$found[1]];
        }
        $taken = $names === [] ? [] : DB::table('information_schema.TABLE_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->whereIn('CONSTRAINT_NAME', $names)->pluck('CONSTRAINT_NAME')->all();

        return $taken === [] ? null : 'nombres ya utilizados: '.implode(', ', $taken);
    }

    /** @param list<string> $directories */
    private function journals(array $directories): ?string
    {
        $target = ['environment' => $this->app->environment(), 'database' => DB::connection()->getDatabaseName()];
        // A new container has no directories yet: objects() still proves the schema.
        foreach (array_filter($directories, is_dir(...)) as $directory) {
            foreach ($this->pending() as $migration) {
                (new ExecutionJournal($directory))->assertNoUnresolvedExecution($migration, $target);
            }
        }

        return null;
    }

    /** A reference taken after a failure would certify whatever the failure left. */
    private function reference(bool $resume, string $directory, ?string $reference): ?string
    {
        if ($reference === null) {
            return $resume ? 'indica con --history-sha256 la registrada antes de la primera migración' : null;
        }
        foreach (glob($directory.'/*.jsonl') ?: [] as $file) {
            $recorded = json_decode((string) strtok((string) file_get_contents($file), "\n"), true)['history_sha256'] ?? null;
            if ($recorded !== $reference) {
                return 'no coincide con la del journal de una ejecución anterior';
            }
        }

        return $this->history() === $reference ? null : 'el histórico ha cambiado desde que se registró';
    }

    private function server(): ?string
    {
        $state = $this->row('SELECT VERSION() AS version, @@SESSION.sql_mode AS mode, @@SESSION.foreign_key_checks AS fk,
            @@SESSION.check_constraint_checks AS ck, @@event_scheduler AS events');
        if (! preg_match('/^(11\.4\.\d+)-MariaDB/', $state['version'], $match) || ! in_array($match[1], WithdrawalMigrationPlan::REVIEWED_VERSIONS, true)) {
            return "versión sin ensayo registrado: {$state['version']}";
        }

        return preg_match('/\bSTRICT_(ALL|TRANS)_TABLES\b/', $state['mode']) && (int) $state['fk'] === 1 && (int) $state['ck'] === 1
            && $state['events'] !== 'ON' ? null : 'se requieren SQL estricto, restricciones activas y event_scheduler desactivado';
    }

    private function privileges(): ?string
    {
        $granted = ['*' => [], 'db' => []];
        $database = DB::connection()->getDatabaseName();
        foreach (DB::select('SHOW GRANTS') as $row) {
            if (! preg_match('/^GRANT (.+?) ON (\*|`(?:[^`]|``)+`)\.\* TO /', (string) array_values((array) $row)[0], $match)) {
                continue;
            }
            if ($match[2] === '*' || self::grantedDatabase($match[2]) === $database) {
                $key = $match[2] === '*' ? '*' : 'db';
                $granted[$key] = [...$granted[$key], ...explode(', ', $match[1])];
            }
        }
        $root = in_array('ALL PRIVILEGES', $granted['*'], true);
        $missing = $root || in_array('ALL PRIVILEGES', $granted['db'], true) ? []
            : array_values(array_diff(self::PRIVILEGES, $granted['*'], $granted['db']));
        if (! $this->seesOtherSessions()) {
            $missing[] = 'PROCESS';
        }
        $log = $this->row('SELECT @@log_bin AS enabled, @@log_bin_trust_function_creators AS trusted');
        if (! $root && (int) $log['enabled'] === 1 && (int) $log['trusted'] !== 1) {
            $missing[] = 'creación de triggers con log binario activo';
        }

        return $missing === [] ? null : 'faltan: '.implode(', ', $missing);
    }

    /**
     * A database scope is a pattern: \_ and \% are literal, _ and % match
     * other databases. Returns the only database it can name, or null.
     */
    public static function grantedDatabase(string $scope): ?string
    {
        $pattern = str_replace('``', '`', substr($scope, 1, -1));

        return preg_match('/^(?:[^\\\\_%]|\\\\[_%])+$/D', $pattern) === 1 ? preg_replace('/\\\\([_%])/', '$1', $pattern) : null;
    }

    private function quiet(): ?string
    {
        if (! $this->seesOtherSessions()) {
            return 'no concluyente: sin PROCESS las sesiones de otras cuentas son invisibles';
        }
        // Requests answered with 503 open short connections: tolerate those, not a session.
        for ($attempt = 1; ; $attempt++) {
            // Any client counts: one without a database can also hold locks.
            $state = $this->row("SELECT (SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()
                    AND USER NOT IN ('system user', 'event_scheduler') AND COMMAND <> 'Daemon') AS connections,
                (SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_mysql_thread_id <> CONNECTION_ID()) AS transactions");
            if ((int) $state['connections'] === 0 && (int) $state['transactions'] === 0) {
                return null;
            }
            if ($attempt === 10) {
                return "conexiones: {$state['connections']}; transacciones: {$state['transactions']}";
            }
            usleep(200_000);
        }
    }

    private function seesOtherSessions(): bool
    {
        foreach (DB::select('SHOW GRANTS') as $row) {
            if (preg_match('/^GRANT (.+?) ON \*\.\* TO /', (string) array_values((array) $row)[0], $match)
                && array_intersect(['PROCESS', 'ALL PRIVILEGES'], explode(', ', $match[1])) !== []) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function existing(): array
    {
        return DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->whereIn('TABLE_NAME', WithdrawalMigrationPlan::tables())->pluck('TABLE_NAME')->all();
    }

    private function ddl(string $table, bool $previous = true): string
    {
        $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) array_values($this->row("SHOW CREATE TABLE `{$table}`"))[1]);

        return $previous && $table === 'categories' ? str_replace(WithdrawalMigrationPlan::ARCHIVED_AT, '', $sql) : $sql;
    }

    /** Same representation as schema_hashes() in scripts/acceptance-db.py, with the owner checked apart. */
    private function definition(string $table, string $account): string
    {
        $escape = fn (string $value): string => strtr($value, ['\\' => '\\\\', "\n" => '\\n', "\t" => '\\t', "\0" => '\\0']);
        $encode = fn (string $value): string => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sql = preg_replace("/(COMMENT='galotxas:[\\w:.-]+:)[0-9a-f]{32}'/", "$1TOKEN'", $this->ddl($table));
        if ($table === 'category_entry_withdrawal_confirmation_versions') {
            $base = $this->row('SELECT @@character_set_database AS c, @@collation_database AS l');
            $sql = str_replace("DEFAULT CHARSET={$base['c']} COLLATE={$base['l']}", 'DEFAULT CHARSET=DATABASE', $sql);
        }
        $triggers = [];
        foreach (DB::select('SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORIENTATION, DEFINER, ACTION_STATEMENT
            FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = ? ORDER BY TRIGGER_NAME', [$table]) as $trigger) {
            $row = (array) $trigger;
            $row['DEFINER'] = $row['DEFINER'] === $account ? 'galotxas@%' : 'otro propietario';
            $triggers[] = '['.implode(', ', array_map(fn ($value): string => $encode($escape((string) $value)), $row)).']';
        }

        return hash('sha256', '['.$encode($table."\t".$escape($sql)).', ['.implode(', ', $triggers).']]');
    }

    private function row(string $sql): array
    {
        return (array) (DB::selectOne($sql) ?? throw new RuntimeException('Consulta de comprobación sin resultado.'));
    }

    private function count(string $sql): int
    {
        return (int) $this->row($sql)['n'];
    }
}
