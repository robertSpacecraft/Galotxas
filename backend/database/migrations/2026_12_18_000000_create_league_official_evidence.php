<?php

use App\Support\Migrations\LeagueOfficialEvidenceMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new LeagueOfficialEvidenceMigration)->up();
    }

    public function down(): void
    {
        throw new LogicException('La evidencia oficial de Liga usa una migración forward-only.');
    }
};
