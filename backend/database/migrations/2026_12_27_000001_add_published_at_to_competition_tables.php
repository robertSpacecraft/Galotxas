<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * First publication of championships and categories. Existing rows keep NULL:
 * their real date is unknown and must not be invented (ADR-066).
 */
return new class extends Migration
{
    private const TABLES = ['championships', 'categories'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->timestamp('published_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('published_at');
            });
        }
    }
};
