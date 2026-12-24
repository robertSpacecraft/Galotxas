<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** CREATE-only Cup evidence migrations with the c5 journal discipline. */
class CupDrawEvidenceMigration
{
    public const NAME = '2026_12_19_000000_create_cup_draw_evidence';

    public const TABLES = ['cup_renunciations', 'cup_draw_sources'];

    protected const LABEL = 'B4.1';

    protected const TAG = 'b4-1';

    protected const DIRECTORY = 'cup-draw';

    protected const SQL = [
        'cup_renunciations' => '0c919f304a9a7aebc9891b1df807cdf8a4667d0c9e12ff24b3b94b3323b14109',
        'cup_draw_sources' => '60e212ab4c97392843b116cd176c16580e805f94fb833bbb30cff9ba1e7e5bf8',
        'immutability' => '69b36095d1813341e5f2d9f8bec437d6650f068245443b7d175d55bf69798b64',
    ];

    protected const EFFECTIVE = [
        'cup_renunciations' => '26e6665a78b41a822168b7bf44584bc4baaa3a9c07e3f6e88709bab47ec8fc75',
        'cup_draw_sources' => 'e2f64d5c98ffa4c6e7df641dcd6be249f2dc9319f8ff88d87161932082f43d0f',
    ];

    protected const FOREIGN_KEYS = [
        'cup_renunciations' => [
            ['category_entry_id', 'category_entries', 'id', 'RESTRICT', 'RESTRICT'],
            ['category_id', 'categories', 'id', 'RESTRICT', 'RESTRICT'],
            ['league_official_result_id', 'category_official_results', 'id', 'RESTRICT', 'RESTRICT'],
        ],
        'cup_draw_sources' => [
            ['category_id', 'categories', 'id', 'RESTRICT', 'RESTRICT'],
            ['league_official_result_id', 'category_official_results', 'id', 'RESTRICT', 'RESTRICT'],
        ],
    ];

    protected const PARENTS = ['categories', 'category_entries', 'category_official_results'];

    protected const PREDECESSOR = '2026_12_18_000000_create_league_official_evidence';

    public function __construct(private readonly ?ExecutionJournal $journal = null) {}

    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->pretending() || $connection->transactionLevel() !== 0) {
            throw new RuntimeException(static::LABEL.' requiere DDL real fuera de una transacción.');
        }

        $pdo = GameMatchResultRevisionMigration::connect();
        $session = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account, VERSION() AS version,
            CONNECTION_ID() AS id, @@foreign_key_checks AS fk, @@check_constraint_checks AS ck, @@sql_mode AS mode')->fetch(PDO::FETCH_ASSOC);
        $config = $connection->getConfig();
        if ($session['db'] !== $config['database'] || explode('@', $session['account'])[0] !== $config['username']
            || ! preg_match('/^11\.4\.[0-9]+-MariaDB/', $session['version'])
            || (int) $session['fk'] !== 1 || (int) $session['ck'] !== 1
            || ! preg_match('/\bSTRICT_(ALL|TRANS)_TABLES\b/', $session['mode']) || $pdo->inTransaction()) {
            throw new RuntimeException(static::LABEL.' requiere un destino admitido MariaDB 11.4 y restricciones activas.');
        }

        $lock = 'g03-'.static::TAG.':'.substr(hash('sha256', $session['db']), 0, 40);
        if ((int) $this->query($pdo, 'SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) {
            throw new RuntimeException('Otro migrador ejecuta '.static::LABEL.'.');
        }

        try {
            $directory = config('result_revision_migration.journal_directory');
            if (! is_string($directory) || $directory === '') {
                throw new RuntimeException(static::LABEL.' requiere un directorio de journal durable.');
            }
            $journal = $this->journal ?? new ExecutionJournal($directory);
            $target = ['environment' => app()->environment(), 'database' => $session['db'], 'server_version' => $session['version']];
            $journal->assertNoUnresolvedExecution(static::NAME, $target);
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
            $token = bin2hex(random_bytes(16));
            $ddl = self::statements($token);
            $this->preflight($pdo, $ddl);
            $journal->prepare([
                'migration' => static::NAME, 'execution_token' => $token, 'target' => $target,
                'connection_id' => (int) $session['id'], 'ddl_sha256' => array_map(fn ($sql) => hash('sha256', $sql), $ddl),
            ]);

            foreach ($ddl as $object => $sql) {
                $this->assertSession($pdo, $lock, (int) $session['id']);
                $journal->record('ddl_in_flight', ['object' => $object]);
                $this->executeCreate($pdo, $sql);
                $journal->record('ddl_acknowledged', ['object' => $object]);
            }

            $this->assertSession($pdo, $lock, (int) $session['id']);
            $this->assertSchema($pdo, $ddl, $token);
            $journal->record('schema_verified_awaiting_laravel_record');
        } finally {
            try {
                $this->query($pdo, 'SELECT RELEASE_LOCK(?)', [$lock])->closeCursor();
            } catch (\PDOException) {
                // Preserve the original outcome and its durable journal.
            }
        }
    }

    protected function executeCreate(PDO $pdo, string $sql): void
    {
        $pdo->exec($sql);
    }

    /** @return array<string, string> */
    public static function statements(string $token): array
    {
        if (! preg_match('/^[0-9a-f]{32}$/D', $token)) {
            throw new RuntimeException('Token DDL no válido.');
        }
        $ddl = [];
        foreach (static::SQL as $name => $digest) {
            $sql = file_get_contents(database_path('schema/'.static::DIRECTORY.'/'.$name.'.sql'));
            if ($sql === false || hash('sha256', $sql) !== $digest) {
                throw new RuntimeException('El DDL literal de '.static::LABEL.' no coincide: '.$name);
            }
            if ($name !== 'immutability') {
                $ddl[$name] = str_replace('TOKEN', $token, $sql);

                continue;
            }
            foreach (explode("\n", trim($sql)) as $line) {
                preg_match('/^CREATE TRIGGER (\w+) /', $line, $match);
                $ddl[$match[1]] = rtrim($line, ';');
            }
        }

        return $ddl;
    }

    private function preflight(PDO $pdo, array $ddl): void
    {
        foreach ($ddl as $name => $sql) {
            if (isset(static::EFFECTIVE[$name])) {
                self::effective($name);
            }
            $exists = str_starts_with($sql, 'CREATE TABLE')
                ? $this->query($pdo, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$name])
                : $this->query($pdo, 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?', [$name]);
            preg_match_all('/CONSTRAINT (\w+)/', $sql, $constraints);
            if ((int) $exists->fetchColumn() !== 0) {
                throw new RuntimeException('Colisión DDL de '.static::LABEL.': '.$name);
            }
            foreach ($constraints[1] as $constraint) {
                if ((int) $this->query($pdo, 'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                    WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?', [$constraint])->fetchColumn() !== 0) {
                    throw new RuntimeException('Colisión de constraint de '.static::LABEL.': '.$constraint);
                }
            }
        }
        foreach (static::PARENTS as $parent) {
            $row = $this->query($pdo, "SELECT t.ENGINE, c.COLUMN_TYPE, c.COLUMN_KEY
                FROM information_schema.TABLES t JOIN information_schema.COLUMNS c
                ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
                WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=? AND c.COLUMN_NAME='id'", [$parent])->fetch(PDO::FETCH_NUM);
            if ($row !== ['InnoDB', 'bigint(20) unsigned', 'PRI']) {
                throw new RuntimeException('La tabla padre no coincide con el preflight de '.static::LABEL.': '.$parent);
            }
        }
        if ((int) $this->query($pdo, 'SELECT COUNT(*) FROM migrations WHERE migration = ?', [static::PREDECESSOR])->fetchColumn() !== 1) {
            throw new RuntimeException(static::LABEL.' requiere su migración predecesora registrada.');
        }
    }

    private function assertSchema(PDO $pdo, array $ddl, string $token): void
    {
        foreach ($ddl as $name => $sql) {
            if (str_starts_with($sql, 'CREATE TRIGGER')) {
                preg_match('/^CREATE TRIGGER \w+ BEFORE (UPDATE|DELETE) ON (\w+) FOR EACH ROW (.*)$/', $sql, $expected);
                $actual = $this->query($pdo, 'SELECT EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_STATEMENT,
                    ACTION_TIMING, ACTION_ORIENTATION FROM information_schema.TRIGGERS
                    WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME=?', [$name])->fetch(PDO::FETCH_NUM);
                if ($actual !== [$expected[1], $expected[2], $expected[3], 'BEFORE', 'ROW']) {
                    throw new RuntimeException('Trigger '.static::LABEL.' incompatible: '.$name);
                }

                continue;
            }

            preg_match_all('/^    ([a-z_]+) [A-Z]/m', $sql, $columns);
            $actual = $this->query($pdo, 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$name])->fetchAll(PDO::FETCH_COLUMN);
            $fk = $this->query($pdo, 'SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=? ORDER BY k.COLUMN_NAME', [$name])->fetchAll(PDO::FETCH_NUM);
            $create = $pdo->query("SHOW CREATE TABLE `{$name}`")->fetch(PDO::FETCH_NUM)[1];
            $tag = static::TAG;
            $normalized = str_replace("{$tag}:{$token}'", "{$tag}:TOKEN'", $create);
            if ($actual !== $columns[1] || $fk !== static::FOREIGN_KEYS[$name]
                || ! str_contains($create, "COMMENT='galotxas:g03-{$tag}:{$token}'")
                || $normalized !== rtrim(self::effective($name), "\n")
                || (int) $pdo->query("SELECT COUNT(*) FROM `{$name}`")->fetchColumn() !== 0) {
                throw new RuntimeException('Esquema de evidencia de Copa incompatible: '.$name);
            }
            preg_match_all('/(?:CONSTRAINT|KEY) (\w+) /', $sql, $objects);
            foreach ($objects[1] as $object) {
                if (! str_contains($create, "`{$object}`")) {
                    throw new RuntimeException('Índice o restricción '.static::LABEL.' ausente: '.$object);
                }
            }
        }
    }

    private static function effective(string $table): string
    {
        $sql = file_get_contents(database_path('schema/'.static::DIRECTORY.'/'.$table.'.effective.sql'));
        if ($sql === false || hash('sha256', $sql) !== static::EFFECTIVE[$table]) {
            throw new RuntimeException('Artefacto SHOW CREATE TABLE de '.static::LABEL.' modificado: '.$table);
        }

        return $sql;
    }

    private function assertSession(PDO $pdo, string $lock, int $id): void
    {
        $current = $this->query($pdo, 'SELECT CONNECTION_ID(), IS_USED_LOCK(?)', [$lock])->fetch(PDO::FETCH_NUM);
        if (array_map('intval', $current) !== [$id, $id] || $pdo->inTransaction()) {
            throw new RuntimeException('Sesión de DDL '.static::LABEL.' incierta. Recuperación manual requerida.');
        }
    }

    private function query(PDO $pdo, string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }
}
