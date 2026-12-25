<?php

namespace Tests\Feature;

use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Services\CategoryEntryService;
use Closure;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Concerns\CreatesCategoryParticipantFixtures;
use Tests\TestCase;

class CompetitiveParticipantDeletionConcurrencyTest extends TestCase
{
    use CreatesCategoryParticipantFixtures;
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        try {
            $this->truncateTablesForAllConnections();
        } finally {
            parent::tearDown();
        }
    }

    public function test_match_committed_after_category_discovery_is_preserved(): void
    {
        $category = $this->categoryOfType('singles');
        $player = $this->registeredPlayer($category);
        $entry = CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id, 'player_id' => $player->id]);
        $match = null;

        $outcome = $this->race($player, function () use ($category, $entry, &$match): void {
            DB::transaction(function () use ($category, $entry, &$match): void {
                app(CategoryEntryService::class)->lockForParticipantMutation($category);
                $match = $this->createMatch($category, $entry);
            });
        });

        $this->assertSame(['status' => 'blocked', 'message' => CompetitiveHistoryDeletionBlockedException::MESSAGE], $outcome);
        $this->assertModelExists($player);
        $this->assertModelExists($entry);
        $this->assertModelExists($match);
    }

    public function test_new_category_committed_after_discovery_aborts_without_reverse_locks(): void
    {
        $player = Player::factory()->create();
        $entry = null;
        $match = null;

        $outcome = $this->race($player, function () use ($player, &$entry, &$match): void {
            $category = $this->categoryOfType('singles');
            DB::transaction(function () use ($category, $player, &$entry, &$match): void {
                $entries = app(CategoryEntryService::class);
                $lock = $entries->lockForParticipantMutation($category);
                $category->registrations()->create(['player_id' => $player->id, 'status' => 'approved']);
                $entry = $entries->createForPlayer($lock, $player->id);
                $match = $this->createMatch($category, $entry);
            });
        });

        $this->assertSame('blocked', $outcome['status']);
        $this->assertSame('La participación del jugador ha cambiado durante la operación. Vuelve a intentarlo.', $outcome['message']);
        $this->assertModelExists($player);
        $this->assertModelExists($entry);
        $this->assertModelExists($match);
    }

    public function test_report_committed_after_discovery_is_preserved_without_current_membership(): void
    {
        $player = Player::factory()->create();
        $match = GameMatch::factory()->create();
        $outcome = $this->race($player, function () use ($player, $match): void {
            DB::table('match_result_reports')->insert([
                'game_match_id' => $match->id,
                'player_id' => $player->id,
                'user_id' => $player->user_id,
                'side' => 'home',
                'home_score' => 10,
                'away_score' => 2,
                'status' => 'submitted',
            ]);
        });

        $this->assertSame(['status' => 'blocked', 'message' => CompetitiveHistoryDeletionBlockedException::MESSAGE], $outcome);
        $this->assertModelExists($player);
        $this->assertDatabaseHas('match_result_reports', ['game_match_id' => $match->id, 'player_id' => $player->id]);
    }

    private function createMatch(Category $category, CategoryEntry $entry): GameMatch
    {
        return GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $category->id])->id,
            'home_entry_id' => $entry->id,
            'away_entry_id' => CategoryEntry::factory()->playerEntry()->create(['category_id' => $category->id])->id,
        ]);
    }

    private function race(Player $player, Closure $writer): array
    {
        $directory = sys_get_temp_dir().'/galotxas-participant-deletion-'.Str::uuid();
        File::makeDirectory($directory, 0700, true);
        $worker = new Process([
            PHP_BINARY, base_path('tests/Support/ParticipantDeletionRaceWorker.php'), (string) $player->id, $directory,
        ], base_path(), timeout: 35);

        try {
            $worker->start();
            $deadline = microtime(true) + 20;
            while (! is_file($directory.'/discovered')) {
                if (! $worker->isRunning() || microtime(true) >= $deadline) {
                    $this->fail('El borrado no alcanzó la barrera: '.$worker->getOutput().$worker->getErrorOutput());
                }
                usleep(10_000);
            }

            $writer();
            touch($directory.'/proceed');
            $worker->wait();
            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
            $outcome = json_decode(trim($worker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            $this->assertNotSame('harness_error', $outcome['status'], $worker->getOutput());

            return $outcome;
        } finally {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
            File::deleteDirectory($directory);
        }
    }
}
