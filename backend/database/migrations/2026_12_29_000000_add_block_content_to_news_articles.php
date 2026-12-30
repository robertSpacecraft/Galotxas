<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing rows take the defaults: no content is read, converted or rewritten.
        Schema::table('news_articles', function (Blueprint $table) {
            $table->enum('content_format', ['text', 'blocks'])->default('text')->after('body');
            $table->unsignedInteger('edit_version')->default(1)->after('content_format');
        });

        Schema::create('news_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('news_article_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->unsignedSmallInteger('sort_order');
            $table->json('data');
            $table->timestamps();

            $table->unique(['news_article_id', 'sort_order']);
        });

        Schema::create('news_article_images', function (Blueprint $table) {
            $table->id();
            // Restricted: these rows are the only reference to the stored objects.
            $table->foreignId('news_article_id')->constrained()->restrictOnDelete();
            $table->string('image_key', 64)->unique();
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->string('alt')->nullable();
            $table->string('credit')->nullable();
            $table->string('source', 500)->nullable();
            $table->dateTime('rights_confirmed_at')->nullable();
            $table->foreignId('rights_confirmed_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('news_articles')->where('content_format', 'blocks')->exists()) {
            throw new RuntimeException(
                'No se puede revertir: hay noticias por bloques y se perdería su contenido.'
            );
        }

        Schema::dropIfExists('news_article_images');
        Schema::dropIfExists('news_blocks');
        Schema::table('news_articles', function (Blueprint $table) {
            $table->dropColumn(['content_format', 'edit_version']);
        });
    }
};
