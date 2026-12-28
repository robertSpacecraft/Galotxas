<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One reference per account that has consulted the club updates: the date of
 * the newest one it was shown. No row means it never did; nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('club_update_views', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            // Same precision as the dates of the updates. DATETIME never updates itself.
            $table->dateTime('seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('club_update_views');
    }
};
