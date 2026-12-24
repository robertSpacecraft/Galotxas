<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

final class CategoryArchiveMigration
{
    private const NAME = '2026_12_15_000000_add_category_administrative_archive';

    public function up(): void
    {
        $connection = DB::connection();
        if ($connection->pretending() || $connection->transactionLevel() !== 0) {
            throw new RuntimeException('DM-2 requiere DDL real fuera de una transacción.');
        }
        // Same local target admission and durable journal directory as c2b.
        $pdo = GameMatchResultRevisionMigration::connect();
        $session = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account, VERSION() AS version, CONNECTION_ID() AS id, @@foreign_key_checks AS fk, @@check_constraint_checks AS ck')->fetch(PDO::FETCH_ASSOC);
        $config = $connection->getConfig();
        if ($session['db'] !== $config['database'] || explode('@', $session['account'])[0] !== $config['username']
            || ! str_starts_with($session['version'], '11.4.') || ! str_contains($session['version'], 'MariaDB')
            || (int) $session['fk'] !== 1 || (int) $session['ck'] !== 1) {
            throw new RuntimeException('DM-2 requiere un destino admitido MariaDB 11.4 y restricciones activas.');
        }

        $name = 'dm2:'.substr(hash('sha256', $session['db']), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Otro migrador ejecuta DM-2.');
        }

        $directory = config('result_revision_migration.journal_directory');
        if (! is_string($directory) || $directory === '') {
            throw new RuntimeException('DM-2 requiere un directorio de journal durable.');
        }
        $journal = new ExecutionJournal($directory);
        $target = ['environment' => app()->environment(), 'database' => $session['db'], 'server_version' => $session['version']];
        $journal->assertNoUnresolvedExecution(self::NAME, $target);
        $pdo->exec('SET SESSION lock_wait_timeout = 5');
        $this->assertSchema($pdo, false);
        $steps = $this->steps();
        $journal->prepare([
            'migration' => self::NAME,
            'execution_token' => bin2hex(random_bytes(16)),
            'target' => $target,
            'connection_id' => (int) $session['id'],
            'ddl_sha256' => array_map(fn (string $sql) => hash('sha256', $sql), $steps),
        ]);

        foreach ($steps as $step => $sql) {
            $journal->record('ddl_in_flight', ['step' => $step]);
            $pdo->exec($sql);
            $journal->record('ddl_acknowledged', ['step' => $step]);
        }

        $this->assertSchema($pdo, true);
        $journal->record('schema_verified_awaiting_laravel_record');
        // This dedicated, non-persistent PDO owns the advisory lock.
        // On success or exception, closing it releases the lock without DDL replay.
    }

    private function assertSchema(PDO $pdo, bool $installed): void
    {
        $found = $pdo->query("SELECT
            (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'archived_at') AS projection,
            (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'archived_at'
                AND COLUMN_TYPE = 'datetime(6)' AND IS_NULLABLE = 'YES' AND COLUMN_DEFAULT = 'NULL') AS nullable_projection,
            (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME IN ('category_archive_events', 'category_archive_event_matches')) AS tables_found,
            (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
                AND EVENT_OBJECT_TABLE IN ('category_archive_events', 'category_archive_event_matches')) AS triggers_found")->fetch(PDO::FETCH_ASSOC);

        if (array_map('intval', $found) !== ($installed
            ? ['projection' => 1, 'nullable_projection' => 1, 'tables_found' => 2, 'triggers_found' => 4]
            : ['projection' => 0, 'nullable_projection' => 0, 'tables_found' => 0, 'triggers_found' => 0])) {
            throw new RuntimeException('El esquema DM-2 requiere inspección y recuperación manual autorizada. No se repite ni se revierte DDL.');
        }
    }

    private function steps(): array
    {
        $steps = [
            'events' => <<<'SQL'
                CREATE TABLE category_archive_events (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    category_id BIGINT UNSIGNED NOT NULL,
                    action VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    actor_user_id BIGINT UNSIGNED NOT NULL,
                    actor_name_snapshot VARCHAR(255) NOT NULL,
                    reason VARCHAR(1000) NOT NULL,
                    confirmed_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    recorded_at DATETIME(6) NOT NULL,
                    UNIQUE KEY uq_dm2_operation (operation_id),
                    KEY ix_dm2_history (category_id, id),
                    CONSTRAINT fk_dm2_category FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT ck_dm2_event CHECK (action IN ('archived', 'reactivated') AND actor_user_id > 0
                        AND actor_name_snapshot REGEXP '[^[:space:]]' AND reason REGEXP '[^[:space:]]'
                        AND confirmed_digest REGEXP '^[0-9a-f]{64}$')
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
                SQL,
            'matches' => <<<'SQL'
                CREATE TABLE category_archive_event_matches (
                    archive_event_id BIGINT UNSIGNED NOT NULL,
                    game_match_id BIGINT UNSIGNED NOT NULL,
                    previous_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    previous_scheduled_date DATETIME NOT NULL,
                    previous_venue_id BIGINT UNSIGNED NULL,
                    PRIMARY KEY (archive_event_id, game_match_id),
                    KEY ix_dm2_game_match (game_match_id),
                    CONSTRAINT fk_dm2_event FOREIGN KEY (archive_event_id) REFERENCES category_archive_events(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT fk_dm2_game_match FOREIGN KEY (game_match_id) REFERENCES game_matches(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    CONSTRAINT ck_dm2_match CHECK (previous_status = 'scheduled' AND (previous_venue_id IS NULL OR previous_venue_id > 0))
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin
                SQL,
        ];
        foreach (['events' => 'category_archive_events', 'matches' => 'category_archive_event_matches'] as $name => $table) {
            foreach (['UPDATE', 'DELETE'] as $mutation) {
                $trigger = 'dm2_'.$name.'_'.strtolower($mutation);
                $steps[$trigger] = "CREATE TRIGGER $trigger BEFORE $mutation ON $table FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La historia de archivo es inmutable'";
            }
        }
        $steps['projection'] = 'ALTER TABLE categories ADD COLUMN archived_at DATETIME(6) NULL DEFAULT NULL, ALGORITHM=INSTANT, LOCK=NONE';

        return $steps;
    }
}
