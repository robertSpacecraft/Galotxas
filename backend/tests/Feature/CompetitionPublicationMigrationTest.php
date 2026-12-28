<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Championship;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompetitionPublicationMigrationTest extends TestCase
{
    use RefreshDatabase;

    // MariaDB DDL commits implicitly; restore the schema and fixture explicitly.
    protected $connectionsToTransact = [];

    public function test_it_is_additive_dates_nobody_and_can_be_reverted_and_applied_again(): void
    {
        $this->assertSame('galotxas_testing', DB::connection()->getDatabaseName());
        $migration = require database_path('migrations/2026_12_27_000001_add_published_at_to_competition_tables.php');
        $category = null;

        try {
            $migration->down();
            $this->assertFalse(Schema::hasColumn('championships', 'published_at') || Schema::hasColumn('categories', 'published_at'));
            $category = Category::factory()->publiclyVisible()->create();
            $championship = $category->championship;
            $rows = fn (): array => [$championship->fresh()->getAttributes(), $category->fresh()->getAttributes()];
            $before = $rows();

            foreach ([1, 2] as $application) {
                $migration->up();
                $this->assertSame(array_map(fn (array $row): array => [...$row, 'published_at' => null], $before), $rows());
                Championship::query()->whereKey($championship->id)->toBase()->update(['published_at' => '2026-10-01 10:00:00']);
                $migration->down();
                $this->assertSame($before, $rows());
            }
        } finally {
            if (! Schema::hasColumn('categories', 'published_at')) {
                $migration->up();
            }
            if ($category !== null) {
                DB::table('categories')->where('id', $category->id)->delete();
                DB::table('championships')->where('id', $category->championship_id)->delete();
                DB::table('seasons')->where('id', $category->championship->season_id)->delete();
            }
        }
    }
}
