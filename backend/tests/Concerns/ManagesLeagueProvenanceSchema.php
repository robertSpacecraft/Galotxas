<?php

namespace Tests\Concerns;

use App\Support\Migrations\LeagueProvenanceMigration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

trait ManagesLeagueProvenanceSchema
{
    private bool $provenanceSuspended = false;

    protected function assertIsolatedProvenanceDatabase(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'galotxas_testing'
            || DB::connection()->getConfig('host') !== 'test-db') {
            throw new RuntimeException('El harness DDL sólo admite MariaDB de pruebas aislada.');
        }
    }

    protected function suspendProvenanceSchema(): void
    {
        $this->assertIsolatedProvenanceDatabase();
        if (! $this->provenanceSuspended) {
            // Check the complete known schema before the first DROP. In
            // particular, truncation alone cannot remove incoming FK metadata.
            $this->assertCompleteProvenanceSchema();
            $this->provenanceSuspended = true;
        }
        foreach (array_reverse(LeagueProvenanceMigration::TABLES) as $table) {
            if (Schema::hasTable($table)) {
                LeagueProvenanceMigration::verifyTable(DB::connection()->getPdo(), $table);
                if (DB::table($table)->exists()) {
                    throw new RuntimeException('El harness no retira procedencia poblada: '.$table);
                }
                Schema::drop($table);
            }
        }
        static::$allTables = [];
    }

    protected function restoreProvenanceSchema(): void
    {
        (require database_path('migrations/'.LeagueProvenanceMigration::MIGRATION.'.php'))->up();
        $this->assertCompleteProvenanceSchema();
        static::$allTables = [];
    }

    protected function assertCompleteProvenanceSchema(): void
    {
        foreach (LeagueProvenanceMigration::TABLES as $table) {
            LeagueProvenanceMigration::verifyTable(DB::connection()->getPdo(), $table);
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
    }
}
