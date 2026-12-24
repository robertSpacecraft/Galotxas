<?php

use App\Support\Migrations\CupWithdrawalEvidenceMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new CupWithdrawalEvidenceMigration)->up();
    }

    public function down(): void
    {
        throw new LogicException('La evidencia de retirada de Copa usa una migración forward-only.');
    }
};
