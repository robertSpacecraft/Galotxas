<?php

use App\Support\Migrations\LeagueIncidentResolutionMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new LeagueIncidentResolutionMigration)->up();
    }

    public function down(): void
    {
        throw new LogicException('Las resoluciones de incidencias de Liga usan una migración forward-only.');
    }
};
