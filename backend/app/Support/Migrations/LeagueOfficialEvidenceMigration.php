<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

class LeagueOfficialEvidenceMigration
{
    private const NAME = '2026_12_18_000000_create_league_official_evidence';

    private const SQL = [
        'category_official_result_sources' => '19e28df99a09d75b1b2413b8f7277691eeb71794689a81116084d491967398c4',
        'category_official_result_participants' => 'bf3497ad9a21dd5cb70b5e2d6b94233a43e439f780a594015c89f9d96f8f77d8',
        'immutability' => 'cc9421595402ed13619e8acf54fdff0cc26283c06ded383178044b8d36094d75',
    ];

    private const EFFECTIVE = [
        'category_official_result_sources' => '006565a2cc0f712c2820be8532ec03c15f5cbdbd0717d556f1f8cee304fd6a75',
        'category_official_result_participants' => '3c221a02112813ab9b51e688ad65ba4035f295f9128060ff547423df7f4f1d9d',
    ];

    public function __construct(private readonly ?ExecutionJournal $journal = null) {}

    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->pretending() || $connection->transactionLevel() !== 0) {
            throw new RuntimeException('c5 requiere DDL real fuera de una transacción.');
        }

        $pdo = GameMatchResultRevisionMigration::connect();
        $session = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account, VERSION() AS version,
            CONNECTION_ID() AS id, @@foreign_key_checks AS fk, @@check_constraint_checks AS ck, @@sql_mode AS mode')->fetch(PDO::FETCH_ASSOC);
        $config = $connection->getConfig();
        if ($session['db'] !== $config['database'] || explode('@', $session['account'])[0] !== $config['username']
            || ! preg_match('/^11\.4\.[0-9]+-MariaDB/', $session['version'])
            || (int) $session['fk'] !== 1 || (int) $session['ck'] !== 1
            || ! preg_match('/\bSTRICT_(ALL|TRANS)_TABLES\b/', $session['mode']) || $pdo->inTransaction()) {
            throw new RuntimeException('c5 requiere un destino admitido MariaDB 11.4 y restricciones activas.');
        }

        $lock = 'g03-b2c5:'.substr(hash('sha256', $session['db']), 0, 40);
        if ((int) $this->query($pdo, 'SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) {
            throw new RuntimeException('Otro migrador ejecuta c5.');
        }

        try {
            $directory = config('result_revision_migration.journal_directory');
            if (! is_string($directory) || $directory === '') {
                throw new RuntimeException('c5 requiere un directorio de journal durable.');
            }
            $journal = $this->journal ?? new ExecutionJournal($directory);
            $target = ['environment' => app()->environment(), 'database' => $session['db'], 'server_version' => $session['version']];
            $journal->assertNoUnresolvedExecution(self::NAME, $target);
            $pdo->exec('SET SESSION lock_wait_timeout = 5');
            $token = bin2hex(random_bytes(16));
            $ddl = self::statements($token);
            $this->preflight($pdo, $ddl);
            $journal->prepare([
                'migration' => self::NAME, 'execution_token' => $token, 'target' => $target,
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
            // Release promptly even if a caught failure retains the PDO in its trace.
            // A lost connection already releases its mutex on the server.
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

    public static function statements(string $token): array
    {
        if (! preg_match('/^[0-9a-f]{32}$/D', $token)) {
            throw new RuntimeException('Token DDL no válido.');
        }
        $ddl = [];
        foreach (self::SQL as $name => $digest) {
            $sql = file_get_contents(database_path('schema/league-official-v2/'.$name.'.sql'));
            if ($sql === false || hash('sha256', $sql) !== $digest) {
                throw new RuntimeException('El DDL literal de c5 no coincide: '.$name);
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
            if (isset(self::EFFECTIVE[$name])) {
                self::effective($name);
            }
            $exists = str_starts_with($sql, 'CREATE TABLE')
                ? $this->query($pdo, 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$name])
                : $this->query($pdo, 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?', [$name]);
            preg_match_all('/CONSTRAINT (\w+)/', $sql, $constraints);
            if ((int) $exists->fetchColumn() !== 0) {
                throw new RuntimeException('Colisión DDL de c5: '.$name);
            }
            foreach ($constraints[1] as $constraint) {
                if ((int) $this->query($pdo, 'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                    WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME=?', [$constraint])->fetchColumn() !== 0) {
                    throw new RuntimeException('Colisión de constraint de c5: '.$constraint);
                }
            }
        }
        $parent = $this->query($pdo, "SELECT t.ENGINE, c.COLUMN_TYPE, c.COLUMN_KEY
            FROM information_schema.TABLES t JOIN information_schema.COLUMNS c
            ON c.TABLE_SCHEMA=t.TABLE_SCHEMA AND c.TABLE_NAME=t.TABLE_NAME
            WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='category_official_results' AND c.COLUMN_NAME='id'")->fetch(PDO::FETCH_NUM);
        if ($parent !== ['InnoDB', 'bigint(20) unsigned', 'PRI']
            || (int) $this->query($pdo, 'SELECT COUNT(*) FROM migrations WHERE migration = ?', [
                '2026_09_03_000000_create_category_official_results_tables',
            ])->fetchColumn() !== 1) {
            throw new RuntimeException('La raíz oficial existente no coincide con el preflight de c5.');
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
                    throw new RuntimeException('Trigger c5 incompatible: '.$name);
                }

                continue;
            }

            preg_match_all('/^    ([a-z_]+) [A-Z]/m', $sql, $columns);
            $actual = $this->query($pdo, 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME=? ORDER BY ORDINAL_POSITION', [$name])->fetchAll(PDO::FETCH_COLUMN);
            $fk = $this->query($pdo, 'SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                r.DELETE_RULE, r.UPDATE_RULE FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA=k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME=k.CONSTRAINT_NAME AND r.TABLE_NAME=k.TABLE_NAME
                WHERE k.TABLE_SCHEMA=DATABASE() AND k.TABLE_NAME=?', [$name])->fetchAll(PDO::FETCH_NUM);
            $create = $pdo->query("SHOW CREATE TABLE `{$name}`")->fetch(PDO::FETCH_NUM)[1];
            $normalized = str_replace("c5:{$token}'", "c5:TOKEN'", $create);
            if ($actual !== $columns[1] || $fk !== [['official_result_id', 'category_official_results', 'id', 'RESTRICT', 'RESTRICT']]
                || ! str_contains($create, "COMMENT='galotxas:g03-b2c5:{$token}'")
                || $normalized !== rtrim(self::effective($name), "\n")
                || (int) $pdo->query("SELECT COUNT(*) FROM `{$name}`")->fetchColumn() !== 0) {
                throw new RuntimeException('Esquema de fuente de Liga incompatible: '.$name);
            }
            preg_match_all('/(?:CONSTRAINT|KEY) (\w+) /', $sql, $objects);
            foreach ($objects[1] as $object) {
                if (! str_contains($create, "`{$object}`")) {
                    throw new RuntimeException('Índice o restricción c5 ausente: '.$object);
                }
            }
        }
    }

    private static function effective(string $table): string
    {
        $sql = file_get_contents(database_path('schema/league-official-v2/'.$table.'.effective.sql'));
        if ($sql === false || hash('sha256', $sql) !== self::EFFECTIVE[$table]) {
            throw new RuntimeException('Artefacto SHOW CREATE TABLE de c5 modificado: '.$table);
        }

        return $sql;
    }

    private function assertSession(PDO $pdo, string $lock, int $id): void
    {
        $current = $this->query($pdo, 'SELECT CONNECTION_ID(), IS_USED_LOCK(?)', [$lock])->fetch(PDO::FETCH_NUM);
        if (array_map('intval', $current) !== [$id, $id] || $pdo->inTransaction()) {
            throw new RuntimeException('Sesión de DDL c5 incierta. Recuperación manual requerida.');
        }
    }

    private function query(PDO $pdo, string $sql, array $parameters = []): \PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement;
    }
}
