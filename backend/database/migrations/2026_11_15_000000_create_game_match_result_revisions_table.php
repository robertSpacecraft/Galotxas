<?php

use App\Support\Migrations\GameMatchResultRevisionMigration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::connection()->pretending() || DB::connection()->transactionLevel() !== 0) {
            throw new RuntimeException('B2.c2b requiere ejecución real explícita fuera de una transacción; no admite --pretend.');
        }
        GameMatchResultRevisionMigration::configured()->up();
    }

    public function down(): void
    {
        throw new RuntimeException('La persistencia de revisiones de resultado usa una migración forward-only.');
    }
};
