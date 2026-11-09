<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'category_entry_withdrawals',
        'category_entry_withdrawal_matches',
    ];

    private const MIGRATION_TABLE_MARKER = 'galotxas:g02a:entry-withdrawals';

    private const SAMPLE_SIZE = 10;

    /** @var list<string> */
    private array $tablesStartedByThisRun = [];

    private ?string $tableMarkerForThisRun = null;

    public function up(): void
    {
        $existingTables = collect(self::TABLES)
            ->filter(fn (string $table): bool => Schema::hasTable($table))
            ->values();

        if ($existingTables->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'No se puede crear la persistencia de retiradas: ya existen tablas incompatibles (%s).',
                $existingTables->implode(', ')
            ));
        }

        // A withdrawn entry needs exactly one withdrawal record. Rows that already
        // claim that status have no evidence to pair with, and are never repaired.
        $orphanIds = DB::table('category_entries')
            ->where('status', 'withdrawn')
            ->orderBy('id')
            ->limit(self::SAMPLE_SIZE)
            ->pluck('id');

        if ($orphanIds->isNotEmpty()) {
            throw new RuntimeException(sprintf(
                'No se puede crear la persistencia de retiradas: existen entradas con estado withdrawn sin evidencia '
                .'(ids=%s). La migración no repara ni elimina filas; corrígelas mediante un procedimiento autorizado.',
                $orphanIds->implode(',')
            ));
        }

        $this->tablesStartedByThisRun = [];
        $this->tableMarkerForThisRun = self::MIGRATION_TABLE_MARKER.':'.bin2hex(random_bytes(16));

        try {
            $this->tablesStartedByThisRun[] = 'category_entry_withdrawals';
            $this->createWithdrawalsTable();
            $this->tablesStartedByThisRun[] = 'category_entry_withdrawal_matches';
            $this->createWithdrawalMatchesTable();
            $this->addCheckConstraints();
        } catch (Throwable $exception) {
            // MariaDB DDL is not transactional: only tables created by this run are removed.
            try {
                foreach (array_reverse($this->tablesStartedByThisRun) as $table) {
                    if ($this->hasMigrationTableMarker($table)) {
                        Schema::drop($table);
                    }
                }
            } catch (Throwable $cleanupException) {
                throw new RuntimeException(
                    'Falló la limpieza de la migración de retiradas; se requiere recuperación manual autorizada. '
                    .$cleanupException->getMessage(),
                    previous: $exception,
                );
            }

            throw $exception;
        } finally {
            $this->tablesStartedByThisRun = [];
            $this->tableMarkerForThisRun = null;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('La evidencia de retiradas usa una migración forward-only.');
    }

    private function createWithdrawalsTable(): void
    {
        $this->createMarkedTable('category_entry_withdrawals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('category_entry_id')
                ->unique('category_entry_withdrawals_entry_unique')
                ->constrained('category_entries')
                ->cascadeOnDelete();
            $table->foreignId('actor_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('affected_player_id')
                ->nullable()
                ->constrained('players')
                ->restrictOnDelete();
            $table->text('reason');
            $table->char('confirmed_digest', 64);
            $table->dateTime('withdrawn_at');
        });
    }

    private function createWithdrawalMatchesTable(): void
    {
        $this->createMarkedTable('category_entry_withdrawal_matches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('withdrawal_id')
                ->constrained('category_entry_withdrawals')
                ->cascadeOnDelete();
            $table->foreignId('game_match_id')
                ->unique('category_entry_withdrawal_matches_match_unique')
                ->constrained('game_matches')
                ->cascadeOnDelete();
            $table->enum('action', ['not_played', 'legacy_annulled']);
            $table->enum('previous_status', [
                'scheduled',
                'submitted',
                'validated',
                'under_review',
                'postponed',
                'cancelled',
            ]);
            $table->integer('previous_home_score')->nullable();
            $table->integer('previous_away_score')->nullable();
            // The previous winner is a side of the same match, which already
            // cascades with its entries: the evidence follows the match.
            $table->foreignId('previous_winner_entry_id')
                ->nullable()
                ->constrained('category_entries', indexName: 'entry_withdrawal_matches_previous_winner_foreign')
                ->cascadeOnDelete();
            $table->foreignId('previous_submitted_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
            $table->foreignId('previous_validated_by')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();
        });
    }

    private function createMarkedTable(string $table, Closure $definition): void
    {
        $connection = Schema::getConnection();
        $blueprint = new Blueprint($connection, $table);
        $blueprint->create();
        $definition($blueprint);
        $statements = $blueprint->toSql();

        // Laravel's table->comment() emits a later ALTER. Attach this run's
        // trusted marker to CREATE itself, before any FK or index can fail.
        $statements[0] .= " comment = '{$this->tableMarkerForThisRun}'";

        foreach ($statements as $statement) {
            $connection->statement($statement);
        }
    }

    private function addCheckConstraints(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `category_entry_withdrawals`
                ADD CONSTRAINT `category_entry_withdrawals_reason_check`
                    CHECK (`reason` REGEXP '[^[:space:]]'),
                ADD CONSTRAINT `category_entry_withdrawals_digest_check`
                    CHECK (
                        CHAR_LENGTH(`confirmed_digest`) = 64
                        AND BINARY `confirmed_digest` REGEXP '^[0-9a-f]{64}$'
                    )
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE `category_entry_withdrawal_matches`
                ADD CONSTRAINT `category_entry_withdrawal_matches_action_check`
                    CHECK (
                        (
                            `action` = 'not_played'
                            AND `previous_status` IN ('scheduled', 'postponed')
                            AND `previous_home_score` IS NULL
                            AND `previous_away_score` IS NULL
                            AND `previous_winner_entry_id` IS NULL
                            AND `previous_submitted_by` IS NULL
                            AND `previous_validated_by` IS NULL
                        )
                        OR
                        (
                            `action` = 'legacy_annulled'
                            AND `previous_status` = 'validated'
                            AND `previous_home_score` IS NOT NULL
                            AND `previous_away_score` IS NOT NULL
                            AND `previous_home_score` <> `previous_away_score`
                            AND `previous_winner_entry_id` IS NOT NULL
                        )
                    )
            SQL);
    }

    private function hasMigrationTableMarker(string $table): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        $metadata = DB::selectOne(<<<'SQL'
            SELECT TABLE_COMMENT
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
            SQL, [$table]);

        return $this->tableMarkerForThisRun !== null
            && $metadata?->TABLE_COMMENT === $this->tableMarkerForThisRun;
    }
};
