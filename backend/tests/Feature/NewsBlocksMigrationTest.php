<?php

namespace Tests\Feature;

use App\Models\NewsArticle;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class NewsBlocksMigrationTest extends TestCase
{
    // MariaDB DDL commits implicitly.
    use DatabaseTruncation;

    public function test_migration_keeps_existing_articles_untouched_and_refuses_to_drop_blocks(): void
    {
        $migration = require database_path('migrations/2026_12_29_000000_add_block_content_to_news_articles.php');
        $published = NewsArticle::factory()->published()->create();
        $deleted = NewsArticle::factory()->create();
        $deleted->delete();
        $columns = array_diff(Schema::getColumnListing('news_articles'), ['content_format', 'edit_version']);
        $rows = fn (): array => DB::table('news_articles')->orderBy('id')->get($columns)->map(fn ($row): array => (array) $row)->all();
        $before = $rows();

        $migration->down();
        $this->assertFalse(Schema::hasTable('news_blocks'));
        $this->assertFalse(Schema::hasColumn('news_articles', 'content_format'));
        $this->assertSame($before, $rows());
        $this->travel(1)->day();
        $migration->up();

        $this->assertSame($before, $rows());
        $this->assertSame([['text', 1]], DB::table('news_articles')->get(['content_format', 'edit_version'])
            ->map(fn ($row): array => [$row->content_format, (int) $row->edit_version])->unique()->all());
        $this->assertTrue($published->fresh()->isEffectivelyPublished());

        NewsArticle::factory()->blocks()->create()->delete();
        try {
            $migration->down();
            $this->fail('Block content must not be dropped.');
        } catch (RuntimeException) {
            $this->assertTrue(Schema::hasTable('news_blocks'));
        }
    }
}
