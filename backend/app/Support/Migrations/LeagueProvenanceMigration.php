<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/** Infrastructure for B2.c2 only; never writes provenance or historical data. */
class LeagueProvenanceMigration
{
    public const MIGRATION = '2026_11_14_000000_create_league_provenance_tables';

    public const DESIGN_SHA256 = 'c6b948c90fddd3152e3114ec05d29ee16d0375bd67ff6a0c8e6015bbe8013a84';

    public const BASELINE_COMMIT = '3a3669381f17f6d270736b5c3b07800a1592cf1f';

    public const MARKER = 'galotxas:g03-b2c2:';

    public const TABLES = [
        'league_category_geneses',
        'league_generation_manifests',
        'category_entry_withdrawal_observations',
    ];

    public const SQL_SHA256 = [
        'league_category_geneses' => 'cd3c8de4bf3a922d19f9e65c78ba9d455dcb1bb621e6966348ea53f0d50fd68a',
        'league_generation_manifests' => 'f7ea570504726050a08ea314825b6e6f0a3de836351969692856646c0efb2714',
        'category_entry_withdrawal_observations' => 'ab14df5b745f2640a041139dd6764030186789986a555b427a2a2e966052e1ea',
    ];

    public const EFFECTIVE_SQL_SHA256 = [
        'league_category_geneses' => '6d243c16905a79b5ee8ad9f32c40eebe592561ffdcaa281006e72e7782db38c1',
        'league_generation_manifests' => 'ee516d4089ab2d77b255d3785de23a99f34c72f30ad5f98f9c6ae058efb689d3',
        'category_entry_withdrawal_observations' => 'db4965cfe696d79466b6eed00fa91de156c8024c2c5928423455f0be322b9210',
    ];

    public function __construct(protected ?PDO $pdo, protected readonly ExecutionJournal $journal) {}

    public static function connect(): PDO
    {
        $config = DB::connection()->getConfig();
        self::assertAllowedConnection(app()->environment(), $config);
        // A dedicated physical session. Resolve once; all subsequent SQL uses
        // this PDO directly, never Connection::run/statement or its retry path.
        $config['options'][PDO::ATTR_PERSISTENT] = false;
        $connection = app('db.factory')->make($config, 'league-provenance-ddl');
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
                ?? throw new RuntimeException('B2.c2 bloqueado: entorno no autorizado; staging/production requieren un procedimiento remoto revisado y autorizado. Sin bypass.'),
        };
        $target = [$config['host'] ?? null, (string) ($config['port'] ?? ''), $config['database'] ?? null, $config['username'] ?? null];
        if (($config['driver'] ?? null) !== 'mariadb' || ($config['prefix'] ?? '') !== ''
            || ! empty($config['url']) || ! empty($config['unix_socket']) || ! empty($config['read']) || ! empty($config['write'])
            || ! in_array($target, $targets, true)) {
            throw new RuntimeException('B2.c2 bloqueado: conexión ajena al destino local/aislado autorizado. No se permite usar bases persistentes de desarrollo como testing/e2e ni destinos remotos.');
        }
    }

    public static function configured(): self
    {
        $directory = config('league_provenance_migration.journal_directory');
        if (! is_string($directory) || $directory === '') {
            throw new RuntimeException('Configurar LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY antes de migrar.');
        }

        return new self(self::connect(), new ExecutionJournal($directory));
    }

    public function up(): void
    {
        $config = DB::connection()->getConfig();
        self::assertAllowedConnection(app()->environment(), $config);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $session = $this->row('SELECT DATABASE() AS db, CURRENT_USER() AS authenticated_user, CONNECTION_ID() AS connection_id, VERSION() AS version');
        if ($session['db'] !== $config['database'] || explode('@', $session['authenticated_user'])[0] !== $config['username']) {
            throw new RuntimeException('B2.c2 bloqueado: la sesión PDO no corresponde a la base/usuario del entorno verificado.');
        }
        $lock = 'g03-b2c2:'.substr(hash('sha256', $session['db']), 0, 40);
        if ((int) $this->scalar('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) {
            throw new RuntimeException('Otro migrador mantiene el lock B2.c2.');
        }
        $uncertain = false;
        $prepared = false;
        $inFlight = false;
        $confirmed = [];
        $token = bin2hex(random_bytes(16));

        try {
            $this->pdo->exec('SET SESSION lock_wait_timeout = 5');
            $this->verifySession($session['connection_id'], $lock);
            $this->journal->assertNoUnresolvedExecution(self::MIGRATION, ['environment' => app()->environment(), 'database' => $session['db']]);
            $this->preflight($session);
            $path = $this->journal->prepare([
                'migration' => self::MIGRATION,
                'execution_token' => $token,
                'target' => ['environment' => app()->environment(), 'database' => $session['db'], 'server_version' => $session['version']],
                'approved_design_sha256' => self::DESIGN_SHA256,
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
                fwrite(STDERR, "B2.c2 server={$session['version']} token={$token} journal={$path}\n");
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
            // Only explicit server rejections have a known no-effect outcome.
            // Any transport failure, cancellation or unclassified PDO error is
            // uncertain: no probes, reconnect, compensation or statement replay.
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
                    if (! $uncertain) {
                        $this->compensate($confirmed, $token);
                        $this->journal->record('compensated');
                    }
                } catch (Throwable $cleanup) {
                    // Journal I/O failure also stops ALL mutation. Preserve the
                    // last durable intent rather than proceeding without a log.
                    $uncertain = true;
                    try {
                        $this->journal->record('recovery_required', ['confirmed_tables' => $confirmed, 'reason_type' => $cleanup::class]);
                    } catch (Throwable) {
                        // The last fsynced intent remains the recovery record.
                    }
                    throw new RuntimeException('B2.c2: recuperación manual autorizada requerida; fallo de journal/cleanup: '.$cleanup->getMessage(), previous: $failure);
                }
            }
            if ($uncertain && $prepared) {
                throw new RuntimeException('B2.c2: resultado incierto; detener, inspeccionar esquema y journal y exigir recuperación manual autorizada. Sin replay.', previous: $failure);
            }
            throw $failure;
        } finally {
            try {
                if (! $uncertain) {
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
            throw new RuntimeException('B2.c2 requiere MariaDB 11.4 y una sesión dedicada sin transacción.');
        }
        $settings = $this->row('SELECT @@SESSION.sql_mode AS mode, @@SESSION.foreign_key_checks AS fk, @@SESSION.check_constraint_checks AS checks');
        if (! preg_match('/\bSTRICT_(ALL|TRANS)_TABLES\b/', $settings['mode']) || (int) $settings['fk'] !== 1 || (int) $settings['checks'] !== 1) {
            throw new RuntimeException('Se requieren SQL estricto, foreign_key_checks=1 y check_constraint_checks=1.');
        }
        foreach (self::TABLES as $table) {
            self::sql($table); // Verify all artifact bytes before any CREATE.
            self::effectiveSql($table);
            if ($this->scalar('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table])) {
                throw new RuntimeException('B2.c2: ya existen tablas/vistas incompatibles; inspección y recuperación manual autorizada requeridas.');
            }
        }
        foreach (['categories', 'category_entry_withdrawals'] as $parent) {
            $column = $this->row('SELECT t.ENGINE, c.COLUMN_TYPE, c.COLUMN_KEY FROM information_schema.TABLES t JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=? AND c.COLUMN_NAME=\'id\'', [$parent]);
            if ($column['ENGINE'] !== 'InnoDB' || $column['COLUMN_TYPE'] !== 'bigint(20) unsigned' || $column['COLUMN_KEY'] !== 'PRI') {
                throw new RuntimeException('Padre histórico incompatible: '.$parent);
            }
        }
        if (! $this->scalar('SELECT COUNT(*) FROM migrations WHERE migration = ?', ['2026_11_08_000000_create_category_entry_withdrawals_tables'])) {
            throw new RuntimeException('Falta la migración histórica de retirada.');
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

    private function verifySession(int|string $connectionId, string $lock): void
    {
        $state = $this->row('SELECT CONNECTION_ID() AS id, @@SESSION.lock_wait_timeout AS timeout, @@SESSION.foreign_key_checks AS fk, @@SESSION.check_constraint_checks AS checks, IS_USED_LOCK(?) AS owner', [$lock]);
        if ((int) $state['id'] !== (int) $connectionId || (int) $state['timeout'] !== 5
            || (int) $state['fk'] !== 1 || (int) $state['checks'] !== 1 || (int) $state['owner'] !== (int) $connectionId) {
            throw new RuntimeException('Sesión, timeout o exclusión de migrador inválidos; detener.');
        }
    }

    private function compensate(array $confirmed, string $token): void
    {
        foreach (array_reverse($confirmed) as $table) {
            $this->checkpoint('before_cleanup', $table);
            // Close the empty-check/DROP race even against non-cooperating
            // local SQL writers. A failure exits to manual recovery and closes
            // the session; never send an UNLOCK on an uncertain connection.
            $this->journal->record('cleanup_lock_intent', ['table' => $table]);
            $this->pdo->exec("LOCK TABLES `{$table}` WRITE");
            self::verifyTable($this->pdo, $table, self::MARKER.$token);
            if ((int) $this->scalar("SELECT COUNT(*) FROM `{$table}`") !== 0
                || $this->scalar('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=? AND TABLE_NAME<>?', [$table, $table])) {
                throw new RuntimeException('Tabla poblada o con dependencias no retiradas: '.$table);
            }
            $this->journal->record('drop_intent', ['table' => $table]);
            $this->checkpoint('before_drop', $table);
            $this->pdo->exec("DROP TABLE `{$table}`");
            $this->journal->record('drop_confirmed', ['table' => $table]);
            $this->pdo->exec('UNLOCK TABLES');
        }
    }

    public static function sql(string $table): string
    {
        if (! isset(self::SQL_SHA256[$table])) {
            throw new RuntimeException('Tabla ajena a B2.c2.');
        }
        $sql = file_get_contents(database_path('schema/league-provenance/'.$table.'.sql'));
        if (hash('sha256', $sql) !== self::SQL_SHA256[$table]) {
            throw new RuntimeException('El DDL no coincide con el artefacto revisado: '.$table);
        }

        return $sql;
    }

    public static function verifyTable(PDO $pdo, string $table, ?string $marker = null): void
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new RuntimeException('Tabla ajena a B2.c2.');
        }
        $actual = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
        $expected = self::effectiveSql($table);
        if (self::normalizeSchema($actual) !== self::normalizeSchema($expected)
            || ($marker !== null && ! str_contains($actual, "COMMENT='{$marker}'"))) {
            throw new RuntimeException(sprintf(
                'Esquema/marcador B2.c2 no reconocido: %s; MariaDB=%s; effective_file_sha256=%s; expected_schema_sha256=%s; actual_schema_sha256=%s. Revisar diferencias SHOW CREATE TABLE, incluido cambio de patch; no se acepta ni normaliza automáticamente otra representación.',
                $table, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), self::EFFECTIVE_SQL_SHA256[$table],
                hash('sha256', self::normalizeSchema($expected)), hash('sha256', self::normalizeSchema($actual)),
            ));
        }
    }

    private static function effectiveSql(string $table): string
    {
        $sql = file_get_contents(database_path('schema/league-provenance/'.$table.'.effective.sql'));
        if (hash('sha256', $sql) !== self::EFFECTIVE_SQL_SHA256[$table]) {
            throw new RuntimeException('Artefacto SHOW CREATE TABLE modificado sin revisión/verificación: '.$table);
        }

        return $sql;
    }

    public static function normalizeSchema(string $sql): string
    {
        $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $sql);
        $sql = preg_replace("/COMMENT='galotxas:g03-b2c2:[0-9a-f]{32}'/", "COMMENT='galotxas:g03-b2c2:TOKEN'", $sql);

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
