<?php

use App\Support\Migrations\CupDrawEvidenceMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new CupDrawEvidenceMigration)->up();
    }

    public function down(): void
    {
        throw new LogicException('La evidencia del cuadro de Copa usa una migración forward-only.');
    }
};
