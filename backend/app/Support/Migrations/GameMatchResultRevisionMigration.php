<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** CREATE-only result-revision schema; no operational writers or historical mutations. */
class GameMatchResultRevisionMigration
{
    public const MIGRATION = '2026_11_15_000000_create_game_match_result_revisions_table';

    public const BASELINE_COMMIT = 'd62626dbea94ce7bf3dde405ed75ba7de726f61b';

    public const MARKER = 'galotxas:g03-b2c2b:';

    public const TABLES = ['game_match_result_revisions'];

    public const SQL_SHA256 = [
        'game_match_result_revisions' => 'b04827db884619602e1b8b8872c91317af36572f62af06d7c173d3e8ee4624a2',
    ];

    public const EFFECTIVE_SQL_SHA256 = [
        'game_match_result_revisions' => '8a479328068426b2e9fb371f57cd4a67e5c4043d196da2a5e0d826a2d1938e0d',
    ];

    public function __construct(protected ?PDO $pdo, protected readonly ExecutionJournal $journal) {}

    public static function connect(): PDO
    {
        $config = DB::connection()->getConfig();
        self::assertAllowedConnection(app()->environment(), $config);
        // A dedicated physical session. Resolve once; all subsequent SQL uses
        // this PDO directly, never Connection::run/statement or its retry path.
        $config['options'][PDO::ATTR_PERSISTENT] = false;
        $connection = app('db.factory')->make($config, 'result-revisions-ddl');
        $pdo = $connection->getPdo();
        // The grammar retains its Connection in a cycle. Detach PDO explicitly
        // so garbage collection cannot keep the dedicated session/lock alive.
        $connection->disconnect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /** Configuration gate before opening any dedicated database session. */
    public static function assertAllowedConnection(string $environment, array $config): void
    {
        $targets = match ($environment) {
            'local' => [['db', '3306', 'galotxas', 'galotxas'], ['127.0.0.1', '3307', 'galotxas', 'galotxas'], ['localhost', '3307', 'galotxas', 'galotxas']],
            'testing' => [['test-db', '3306', 'galotxas_testing', 'galotxas_test']],
            'e2e' => [['db', '3306', 'galotxas_e2e', 'galotxas_e2e']],
            // Only the explicit withdrawals:migrate process opens this window.
            default => RemoteMigrationWindow::targets($environment)
                ?? throw new RuntimeException('B2.c2b bloqueado: entorno no autorizado; staging/production requieren un procedimiento remoto revisado y autorizado. Sin bypass.'),
        };
        $target = [$config['host'] ?? null, (string) ($config['port'] ?? ''), $config['database'] ?? null, $config['username'] ?? null];
        if (($config['driver'] ?? null) !== 'mariadb' || ($config['prefix'] ?? '') !== ''
            || ! empty($config['url']) || ! empty($config['unix_socket']) || ! empty($config['read']) || ! empty($config['write'])
            || ! in_array($target, $targets, true)) {
            throw new RuntimeException('B2.c2b bloqueado: conexión ajena al destino local/aislado autorizado. No se permite usar bases persistentes de desarrollo como testing/e2e ni destinos remotos.');
        }
    }

    public static function configured(): self
    {
        $directory = config('result_revision_migration.journal_directory');
        if (! is_string($directory) || $directory === '') {
            throw new RuntimeException('Configurar RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY antes de migrar.');
        }

        return new self(self::connect(), new ExecutionJournal($directory));
    }

    public function up(): void
    {
        $config = DB::connection()->getConfig();
        self::assertAllowedConnection(app()->environment(), $config);
        $lock = null;
        $lockAcquired = false;
        $uncertain = false;
        $prepared = false;
        $inFlight = false;
        $confirmed = [];
        $token = bin2hex(random_bytes(16));

        try {
            if (DB::connection()->pretending() || DB::connection()->transactionLevel() !== 0) {
                throw new RuntimeException('B2.c2b requiere ejecución real sin transacción; no admite --pretend.');
            }
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $session = $this->row('SELECT DATABASE() AS db, CURRENT_USER() AS authenticated_user, CONNECTION_ID() AS connection_id, VERSION() AS version');
            if ($session['db'] !== $config['database'] || explode('@', $session['authenticated_user'])[0] !== $config['username']) {
                throw new RuntimeException('B2.c2b bloqueado: la sesión PDO no corresponde a la base/usuario del entorno verificado.');
            }
            $lock = 'g03-b2c2b:'.substr(hash('sha256', $session['db']), 0, 40);
            if ((int) $this->scalar('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
                throw new RuntimeException('Otro migrador mantiene el lock B2.c2b.');
            }
            $lockAcquired = true;
            $this->pdo->exec('SET SESSION lock_wait_timeout = 5');
            $this->verifySession($session['connection_id'], $lock);
            $this->journal->assertNoUnresolvedExecution(self::MIGRATION, ['environment' => app()->environment(), 'database' => $session['db']]);
            $this->preflight($session);
            $path = $this->journal->prepare([
                'migration' => self::MIGRATION,
                'execution_token' => $token,
                'target' => ['environment' => app()->environment(), 'database' => $session['db'], 'server_version' => $session['version']],
                'baseline_commit' => self::BASELINE_COMMIT,
                'ddl_sha256' => self::SQL_SHA256,
                'effective_sql_sha256' => self::EFFECTIVE_SQL_SHA256,
                'migration_sha256' => hash_file('sha256', database_path('migrations/'.self::MIGRATION.'.php')),
                'executor_sha256' => hash_file('sha256', __FILE__),
                'connection_id' => (int) $session['connection_id'],
                'lock_wait_timeout' => 5,
                'migrator_lock' => $lock,
            ]);
            $prepared = true;
            // STDERR is informational; durability comes from the journal fsync.
            if (defined('STDERR')) {
                fwrite(STDERR, "B2.c2b server={$session['version']} token={$token} journal={$path}\n");
            }

            foreach (self::TABLES as $table) {
                $this->verifySession($session['connection_id'], $lock);
                $this->journal->record('create_intent', ['table' => $table]);
                $this->checkpoint('before_create', $table);
                $inFlight = true;
                $this->executeCreate(str_replace(self::MARKER.str_repeat('0', 32), self::MARKER.$token, self::sql($table)));
                $inFlight = false;
                $confirmed[] = $table;
                $this->journal->record('create_confirmed', ['table' => $table]);
                $this->checkpoint('after_create', $table);
            }
            foreach (self::TABLES as $table) {
                self::verifyTable($this->pdo, $table, self::MARKER.$token);
                if ((int) $this->scalar("SELECT COUNT(*) FROM `{$table}`") !== 0) {
                    throw new RuntimeException('Tabla nueva poblada; se requiere recuperación manual autorizada.');
                }
            }
            // up() cannot attest to Migrator::log(), which runs after it returns.
            $this->journal->record('schema_verified_awaiting_laravel_record');
            $this->checkpoint('before_return', null);
        } catch (Throwable $failure) {
            // No compensation, adoption or retry. Even a confirmed empty CREATE
            // requires separately authorized recovery after a later failure.
            $knownRejection = $failure instanceof PDOException
                && in_array((int) ($failure->errorInfo[1] ?? 0), [1005, 1050, 1064, 1205, 1215, 1826], true);
            $uncertain = $failure instanceof ExecutionJournalException
                || ($inFlight && ! $knownRejection)
                || ($failure instanceof PDOException && ! $knownRejection);
            if ($prepared) {
                try {
                    $this->journal->record($uncertain ? 'outcome_unknown' : 'execution_failed', [
                        'confirmed_tables' => $confirmed,
                        'sqlstate' => $failure instanceof PDOException ? ($failure->errorInfo[0] ?? null) : null,
                        'driver_code' => $failure instanceof PDOException ? ($failure->errorInfo[1] ?? null) : null,
                    ]);
                } catch (Throwable $journalFailure) {
                    $uncertain = true;
                    throw new RuntimeException('B2.c2b: fallo de journal; detener sin SQL adicional y exigir recuperación manual autorizada.', previous: $journalFailure);
                }
                throw new RuntimeException(
                    $uncertain
                        ? 'B2.c2b: resultado incierto; detener e inspeccionar con recuperación manual autorizada. Sin replay.'
                        : 'B2.c2b: ejecución fallida; esquema conservado, sin DROP automático. Recuperación manual autorizada requerida.',
                    previous: $failure,
                );
            }
            throw $failure;
        } finally {
            try {
                if (! $uncertain && $lockAcquired) {
                    // No query whatsoever on an uncertain/lost connection.
                    $this->scalar('SELECT RELEASE_LOCK(?)', [$lock]);
                }
            } finally {
                // Also release the owned session on journal/cleanup failures;
                // exception traces can otherwise retain this runner in tests.
                $this->pdo = null;
            }
        }
    }

    protected function executeCreate(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /** Fault injection seam; never configured by an operational caller. */
    protected function checkpoint(string $state, ?string $table): void {}

    private function preflight(array $session): void
    {
        if (! preg_match('/^11\.4\.[0-9]+-MariaDB/', $session['version']) || $this->pdo->inTransaction()) {
            throw new RuntimeException('B2.c2b requiere MariaDB 11.4 y una sesión dedicada sin transacción.');
        }
        $settings = $this->row('SELECT @@SESSION.sql_mode AS mode, @@SESSION.foreign_key_checks AS fk, @@SESSION.check_constraint_checks AS checks');
        if (! preg_match('/\bSTRICT_(ALL|TRANS)_TABLES\b/', $settings['mode']) || (int) $settings['fk'] !== 1 || (int) $settings['checks'] !== 1) {
            throw new RuntimeException('Se requieren SQL estricto, foreign_key_checks=1 y check_constraint_checks=1.');
        }
        foreach (self::TABLES as $table) {
            self::sql($table); // Verify all artifact bytes before any CREATE.
            self::effectiveSql($table);
            if ($this->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])) {
                throw new RuntimeException('B2.c2b: ya existen tablas/vistas incompatibles; inspección y recuperación manual autorizada requeridas.');
            }
        }
        foreach (['categories', 'game_matches', 'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'league_generation_manifests'] as $parent) {
            $column = $this->row("SELECT t.ENGINE, c.COLUMN_TYPE, c.COLUMN_KEY FROM information_schema.TABLES t JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=? AND c.COLUMN_NAME='id'", [$parent]);
            if ($column['ENGINE'] !== 'InnoDB' || $column['COLUMN_TYPE'] !== 'bigint(20) unsigned' || $column['COLUMN_KEY'] !== 'PRI') {
                throw new RuntimeException('Padre histórico incompatible: '.$parent);
            }
        }
        foreach (['2026_11_08_000000_create_category_entry_withdrawals_tables', '2026_11_14_000000_create_league_provenance_tables'] as $migration) {
            if ((int) $this->scalar('SELECT COUNT(*) FROM migrations WHERE migration = ?', [$migration]) !== 1) {
                throw new RuntimeException('Falta la migración previa única: '.$migration);
            }
        }
        $this->verifyCandidateKey('category_entry_withdrawal_matches', 'category_entry_withdrawal_matches_match_unique', ['game_match_id']);
        $this->verifyCandidateKey('league_generation_manifests', 'uq_lgm_identity_category_digest', ['id', 'category_id', 'manifest_digest']);
        foreach ([['category_entry_withdrawal_matches', 'game_match_id'], ['league_generation_manifests', 'category_id']] as [$table, $column]) {
            if ($this->scalar('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?', [$table, $column]) !== 'bigint(20) unsigned') {
                throw new RuntimeException('Columna de FK incompatible: '.$table.'.'.$column);
            }
        }
        $digest = $this->row("SELECT COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='league_generation_manifests' AND COLUMN_NAME='manifest_digest'");
        if ($digest !== ['COLUMN_TYPE' => 'char(64)', 'CHARACTER_SET_NAME' => 'ascii', 'COLLATION_NAME' => 'ascii_bin']) {
            throw new RuntimeException('Digest padre incompatible.');
        }
        foreach (self::TABLES as $table) {
            preg_match_all('/CONSTRAINT (\w+)/', self::sql($table), $names);
            foreach ($names[1] as $name) {
                if ($this->scalar('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?', [$name])) {
                    throw new RuntimeException('Colisión de nombre de constraint: '.$name);
                }
            }
        }
    }

    private function verifyCandidateKey(string $table, string $index, array $columns): void
    {
        $statement = $this->pdo->prepare('SELECT COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? ORDER BY SEQ_IN_INDEX');
        $statement->execute([$table, $index]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (array_column($rows, 'COLUMN_NAME') !== $columns
            || array_filter($rows, static fn (array $row): bool => (int) $row['NON_UNIQUE'] !== 0 || $row['SUB_PART'] !== null)) {
            throw new RuntimeException('Clave candidata padre incompatible: '.$table.'.'.$index);
        }
    }

    private function verifySession(int|string $connectionId, string $lock): void
    {
        $state = $this->row('SELECT CONNECTION_ID() AS id, @@SESSION.lock_wait_timeout AS timeout, @@SESSION.foreign_key_checks AS fk, @@SESSION.check_constraint_checks AS checks, IS_USED_LOCK(?) AS owner', [$lock]);
        if ((int) $state['id'] !== (int) $connectionId || (int) $state['timeout'] !== 5
            || (int) $state['fk'] !== 1 || (int) $state['checks'] !== 1 || (int) $state['owner'] !== (int) $connectionId) {
            throw new RuntimeException('Sesión, timeout o exclusión de migrador inválidos; detener.');
        }
    }

    public static function sql(string $table): string
    {
        if (! isset(self::SQL_SHA256[$table])) {
            throw new RuntimeException('Tabla ajena a B2.c2b.');
        }
        $sql = file_get_contents(database_path('schema/result-revisions/'.$table.'.sql'));
        if (hash('sha256', $sql) !== self::SQL_SHA256[$table]) {
            throw new RuntimeException('El DDL no coincide con el artefacto revisado: '.$table);
        }

        return $sql;
    }

    public static function verifyTable(PDO $pdo, string $table, ?string $marker = null): void
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new RuntimeException('Tabla ajena a B2.c2b.');
        }
        $actual = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
        $expected = self::effectiveSql($table);
        if (self::normalizeSchema($actual) !== self::normalizeSchema($expected)
            || ($marker !== null && ! str_contains($actual, "COMMENT='{$marker}'"))) {
            throw new RuntimeException(sprintf(
                'Esquema/marcador B2.c2b no reconocido: %s; MariaDB=%s; effective_file_sha256=%s; expected_schema_sha256=%s; actual_schema_sha256=%s. Revisar diferencias SHOW CREATE TABLE, incluido cambio de patch; no se acepta ni normaliza automáticamente otra representación.',
                $table, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), self::EFFECTIVE_SQL_SHA256[$table],
                hash('sha256', self::normalizeSchema($expected)), hash('sha256', self::normalizeSchema($actual)),
            ));
        }
    }

    private static function effectiveSql(string $table): string
    {
        $sql = file_get_contents(database_path('schema/result-revisions/'.$table.'.effective.sql'));
        if (hash('sha256', $sql) !== self::EFFECTIVE_SQL_SHA256[$table]) {
            throw new RuntimeException('Artefacto SHOW CREATE TABLE modificado sin revisión/verificación: '.$table);
        }

        return $sql;
    }

    public static function normalizeSchema(string $sql): string
    {
        $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
        $sql = preg_replace("/COMMENT='galotxas:g03-b2c2b:[0-9a-f]{32}'/", "COMMENT='galotxas:g03-b2c2b:TOKEN'", $sql);

        return trim($sql, ";\r\n ");
    }

    private function row(string $sql, array $bindings = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($bindings);

        return $statement->fetch(PDO::FETCH_ASSOC) ?: throw new RuntimeException('Preflight sin resultado.');
    }

    private function scalar(string $sql, array $bindings = []): mixed
    {
        return array_values($this->row($sql, $bindings))[0];
    }
}
