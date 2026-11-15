<?php

namespace Tests\Concerns;

use App\Support\Migrations\GameMatchResultRevisionMigration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Disposable DDL fixtures only. Never used by migration recovery or domain code. */
trait ManagesResultRevisionSchema
{
    private bool $resultRevisionSuspended = false;

    protected function assertIsolatedResultRevisionDatabase(): void
    {
        if (! app()->environment('testing') || DB::connection()->getConfig('host') !== 'test-db'
            || DB::connection()->getDatabaseName() !== 'galotxas_testing' || DB::transactionLevel() !== 0) {
            throw new RuntimeException('El harness de revisiones sólo admite MariaDB aislada sin transacción.');
        }
    }

    protected function suspendResultRevisionSchema(): void
    {
        $this->assertIsolatedResultRevisionDatabase();
        $table = GameMatchResultRevisionMigration::TABLES[0];
        if ($this->resultRevisionSuspended && ! Schema::hasTable($table)) {
            return;
        }
        $pdo = DB::connection()->getPdo();
        GameMatchResultRevisionMigration::verifyTable($pdo, $table);
        // LOCK closes the empty-check/DROP race; no FK checks are disabled.
        $pdo->exec("LOCK TABLES `{$table}` WRITE");
        try {
            GameMatchResultRevisionMigration::verifyTable($pdo, $table);
            if ((int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn() !== 0) {
                throw new RuntimeException('El harness no retira una tabla de revisiones poblada.');
            }
            $this->resultRevisionSuspended = true;
            $pdo->exec("DROP TABLE `{$table}`");
        } finally {
            $pdo->exec('UNLOCK TABLES');
        }
        static::$allTables = [];
    }

    protected function restoreResultRevisionSchema(): void
    {
        $this->assertIsolatedResultRevisionDatabase();
        if (! $this->resultRevisionSuspended) {
            return;
        }
        (require database_path('migrations/'.GameMatchResultRevisionMigration::MIGRATION.'.php'))->up();
        $this->assertCompleteResultRevisionSchema();
        $this->resultRevisionSuspended = false;
        static::$allTables = [];
    }

    protected function assertCompleteResultRevisionSchema(): void
    {
        foreach (GameMatchResultRevisionMigration::TABLES as $table) {
            GameMatchResultRevisionMigration::verifyTable(DB::connection()->getPdo(), $table);
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }
}
