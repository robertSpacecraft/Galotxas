<?php

use App\Support\Migrations\CategoryArchiveMigration;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        (new CategoryArchiveMigration)->up();
    }

    public function down(): void
    {
        throw new RuntimeException('El archivo administrativo usa una migración forward-only.');
    }
};
