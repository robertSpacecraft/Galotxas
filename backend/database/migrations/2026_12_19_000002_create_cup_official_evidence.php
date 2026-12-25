<?php

use App\Support\Migrations\CupOfficialEvidenceMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new CupOfficialEvidenceMigration)->up();
    }

    public function down(): void
    {
        throw new LogicException('La evidencia oficial de Copa v2 usa una migración forward-only.');
    }
};
