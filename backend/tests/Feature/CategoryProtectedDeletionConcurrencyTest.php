<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Models\Category;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\MonotonicDeadline;
use Tests\TestCase;

/** Basic DELETE atomicity only, not the C1.1-C D01/D02 writer matrix. */
class CategoryProtectedDeletionConcurrencyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesResultRevisionFixtures;
    use DatabaseTruncation;

    private array $workers = [];

    private array $directories = [];

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        foreach ($this->directories as $directory) {
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        parent::tearDown();
    }

    #[DataProvider('beforeLockActions')]
    public function test_locked_authoritative_read_observes_a_concurrent_commit(string $action): void
    {
        $match = $this->revisionMatch();
        $category = $match->round->category;
        $monitor = $this->monitor();
        DB::beginTransaction();
        DB::table('categories')->where('id', $category->id)->lockForUpdate()->first();
        $blocker = (int) DB::selectOne('SELECT CONNECTION_ID() id')->id;
        [$worker, $directory, $requester] = $this->start(['action' => 'delete', 'category' => $category->id]);
        try {
            $this->waiting($monitor, $requester, $blocker, $category->id);
            if ($action === 'evidence') {
                // Controlled competing SQL writer, not the full Stage 2 race matrix.
                DB::table('game_matches')->where('id', $match->id)->update(['home_score' => 0]);
            } else {
                // Simulates disappearance after the worker bound the model.
                DB::table('categories')->where('id', $category->id)->delete();
            }
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $result = $this->outcome($worker, $directory);
        $this->assertSame($action === 'evidence' ? CategoryDeletionConflictException::class : ModelNotFoundException::class, $result['class']);
        $this->assertSame($action === 'evidence' ? 1 : 0, (int) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn());
        if ($action === 'evidence') {
            $this->assertSame('DENY_PROTECTED', $result['decision']);
            $this->assertSame(0, (int) $monitor->query('SELECT home_score FROM game_matches WHERE id='.(int) $match->id)->fetchColumn());
        }
    }

    public static function beforeLockActions(): array
    {
        return [['evidence'], ['disappearance']];
    }

    public function test_real_delete_holds_parent_lock_until_commit_and_rejects_late_fk_child(): void
    {
        $category = Category::factory()->create();
        $monitor = $this->monitor();
        [$deletion, $deletionDirectory, $blocker] = $this->start([
            'action' => 'delete', 'category' => $category->id, 'hold_after_delete' => true,
        ]);
        $this->until(fn () => is_file($deletionDirectory.'/holding'), 'DELETE holding locks');
        $this->assertSame(1, (int) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn(), 'Uncommitted DELETE is invisible to observer');
        [$insertion, $insertionDirectory, $requester] = $this->start([
            'action' => 'sql', 'sql' => 'INSERT INTO rounds (category_id, name, type, phase, stage) VALUES (?, ?, ?, ?, ?)',
            'bindings' => [$category->id, 'Late round', 'league', 'league', 'matchday'],
        ]);
        $this->waiting($monitor, $requester, $blocker, $category->id);
        file_put_contents($deletionDirectory.'/release', '1');
        $this->assertSame(['status' => 'ok'], $this->outcome($deletion, $deletionDirectory));
        $result = $this->outcome($insertion, $insertionDirectory);
        $this->assertSame(1452, $result['errno']);
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn());
        $this->assertSame(0, (int) $monitor->query('SELECT COUNT(*) FROM rounds WHERE category_id='.(int) $category->id)->fetchColumn());
    }

    private function monitor(): PDO
    {
        return new PDO('mysql:host=test-db;dbname=galotxas_testing', 'root', 'root_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private function start(array $payload): array
    {
        $directory = sys_get_temp_dir().'/e6-category-delete-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->directories[] = $directory;
        $worker = new Process([PHP_BINARY, base_path('tests/Support/CategoryDeletionWorker.php'),
            json_encode([...$payload, 'directory' => $directory], JSON_THROW_ON_ERROR)], base_path());
        $worker->setTimeout(25);
        $worker->start();
        $this->workers[] = $worker;
        $this->until(fn () => is_file($directory.'/connection'), 'worker connection');

        return [$worker, $directory, (int) json_decode(file_get_contents($directory.'/connection'))];
    }

    private function waiting(PDO $monitor, int $requester, int $blocker, int $category): void
    {
        $this->assertNotSame($requester, $blocker);
        $this->assertNotContains((int) $monitor->query('SELECT CONNECTION_ID()')->fetchColumn(), [$requester, $blocker]);
        $locks = [];
        $this->until(function () use ($monitor, $requester, $blocker, &$locks): bool {
            $locks = AncestorConcurrencyPdo::lockWaits($monitor, $requester, $blocker);

            return $locks !== [];
        }, "InnoDB wait {$requester} -> {$blocker}");
        $lock = $locks[0];
        $this->assertSame('`galotxas_testing`.`categories`', $lock['lock_table']);
        $this->assertSame('PRIMARY', $lock['lock_index']);
        $this->assertSame((string) $category, $lock['lock_data']);
        $this->assertSame($lock['lock_data'], $lock['blocking_data']);
        fwrite(STDERR, "\nC1.1-B verified DELETE wait ".json_encode($lock, JSON_THROW_ON_ERROR)."\n");
    }

    private function until(callable $condition, string $description): void
    {
        $deadline = MonotonicDeadline::start(12);
        do {
            if ($condition()) {
                return;
            }
            usleep(150000);
        } while ($deadline->isBefore());
        $this->fail('Timeout: '.$description);
    }

    private function outcome(Process $worker, string $directory): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());

        return json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
    }
}
