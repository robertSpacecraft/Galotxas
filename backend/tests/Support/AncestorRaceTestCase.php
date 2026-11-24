<?php

namespace Tests\Support;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Storage;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\TestCase;

abstract class AncestorRaceTestCase extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialCupFixture;
    use CreatesWithdrawalWriterFixtures {
        writerFixture as protected;
        writerPayload as protected;
        withdrawalPayload as protected;
    }
    use DatabaseTruncation;

    protected string $directory;

    protected array $workers = [];

    protected array $waits = [];

    protected array $evidence = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/e6-c12c-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        config(['media.disk' => 'e6_ancestor_race', 'filesystems.disks.e6_ancestor_race' => [
            'driver' => 'local', 'root' => $this->directory.'/media', 'throw' => true,
        ]]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->workers as [$process, $directory]) {
                foreach (['start', 'release0', 'release1', 'release2'] as $signal) {
                    $this->release($directory, $signal);
                }
            }
            foreach ($this->workers as [$process, $directory]) {
                $deadline = microtime(true) + 2;
                while ($process->isRunning() && microtime(true) < $deadline) {
                    usleep(10000);
                }
                if ($process->isRunning()) {
                    $process->stop(1);
                }
                $this->evidence['workers'][basename($directory)] = [
                    'command' => $process->getCommandLine(),
                    'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput(),
                    'exit' => $process->getExitCode(),
                    'files' => array_map(static fn ($file) => ['name' => basename($file), 'bytes' => file_get_contents($file)], glob($directory.'/*')),
                ];
            }
            $this->evidence += ['scenario' => static::class.'::'.$this->nameWithDataSet(), 'waits' => $this->waits,
                'files_final' => AncestorRaceState::files($this->directory.'/media'), 'phpunit_status' => $this->status()->asString()];
            // Stream a complete recoverable copy to the persistent host recorder
            // BEFORE deleting transient worker files or destroying the container.
            fwrite(STDERR, "\nE6-C1.2-C evidence ".base64_encode(gzencode(json_encode($this->evidence, JSON_THROW_ON_ERROR)))."\n");
            app('files')->deleteDirectory($this->directory);
        } finally {
            parent::tearDown();
        }
    }

    protected function observer(bool $root = true): PDO
    {
        return new PDO('mysql:host=test-db;dbname=galotxas_testing', $root ? 'root' : 'galotxas_test',
            $root ? 'root_test' : 'galotxas_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    protected function snapshot(PDO $pdo): array
    {
        return AncestorRaceState::snapshot($pdo);
    }

    protected function cover(Season|Championship|Category $model, ?string $key = null): string
    {
        $key ??= app(MediaObjectKeyGenerator::class)->generate(MediaPurpose::Banner, 'png');
        $model->update(['image_path' => $key]);
        Storage::disk('e6_ancestor_race')->put($key, 'existing local object');

        return $key;
    }

    protected function hierarchy(string $kind, Category $category, bool $siblingInChampionship = true): array
    {
        // First Championship is created before the target is attached. Its ID
        // need not be first globally, so explicitly assert the ordered fixture.
        $season = Season::factory()->create();
        $championship = $category->championship;
        $first = Championship::factory()->create(['season_id' => $season->id]);
        // Give the protected target the second deterministic ID under this root.
        $championship->update(['season_id' => $season->id]);
        if ($kind === 'season' && $first->id > $championship->id) {
            $first->update(['season_id' => Season::factory()->create()->id]);
            $newTarget = Championship::factory()->create(array_merge($championship->only(['type', 'start_date', 'end_date']), ['season_id' => $season->id]));
            $category->update(['championship_id' => $newTarget->id]);
            $championship->update(['season_id' => $season->id]);
            $first = $championship;
            $championship = $newTarget;
        }
        $sibling = Category::factory()->create(['championship_id' => $kind === 'championship' && $siblingInChampionship ? $championship->id : $first->id]);
        $category->refresh()->unsetRelation('championship');
        $championship->refresh();
        $root = $kind === 'season' ? $season : $championship;
        if ($kind === 'season') {
            $this->assertLessThan($championship->id, $first->id);
        }

        return compact('root', 'season', 'championship', 'first', 'sibling');
    }

    protected function start(array $payload): array
    {
        $directory = $this->directory.'/worker-'.count($this->workers);
        mkdir($directory, 0700);
        $this->evidence['payloads'][basename($directory)] = $payload;
        $process = new Process([PHP_BINARY, base_path('tests/Support/AncestorRaceWorker.php'), json_encode([
            ...$payload, 'directory' => $directory, 'media_root' => $this->directory.'/media',
        ], JSON_THROW_ON_ERROR)], base_path());
        $process->setTimeout(30);
        $process->start();
        $this->workers[] = [$process, $directory];
        $this->until(fn () => is_file($directory.'/ready'), 'worker ready', $directory);
        $ready = json_decode(file_get_contents($directory.'/ready'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('256M', $ready['memory_limit']);

        return [$process, $directory, $ready['connection']];
    }

    protected function release(string $directory, string $name): void
    {
        file_put_contents($directory.'/'.$name, '1');
    }

    protected function until(callable $predicate, string $description, string $directory, float $seconds = 8): void
    {
        $deadline = microtime(true) + $seconds;
        do {
            if ($predicate()) {
                return;
            }
            if (is_file($directory.'/outcome')) {
                $outcome = json_decode(file_get_contents($directory.'/outcome'), true);
                unset($outcome['snapshots'], $outcome['sql'], $outcome['body']);
                $this->fail($description.': premature result '.json_encode($outcome));
            }
            // Allow MariaDB's INFORMATION_SCHEMA transaction cache to refresh;
            // observing it continuously at 20ms can keep an older snapshot.
            usleep(150000);
        } while (microtime(true) < $deadline);
        $diagnostic = $this->observer();
        foreach (['SHOW FULL PROCESSLIST', 'SELECT * FROM information_schema.INNODB_TRX',
            'SELECT * FROM information_schema.INNODB_LOCK_WAITS', 'SELECT * FROM information_schema.INNODB_LOCKS'] as $sql) {
            $this->evidence['timeout_diagnostics'][$sql] = $diagnostic->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        }
        $this->fail('Bounded wait expired: '.$description);
    }

    protected function held(string $directory, int $number = 0): array
    {
        $this->until(fn () => is_file($directory.'/holding'.$number), 'production lock boundary', $directory);
        $held = json_decode(file_get_contents($directory.'/holding'.$number), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($held['physical']);
        $this->assertGreaterThan(0, $held['level']);

        return $held;
    }

    protected function waiting(PDO $pdo, int $requester, int $blocker, string $directory, ?string $table = null): array
    {
        $this->assertNotSame($requester, $blocker);
        $rows = [];
        $this->until(function () use ($pdo, $requester, $blocker, &$rows): bool {
            $query = $pdo->prepare('SELECT r.trx_mysql_thread_id requester,b.trx_mysql_thread_id blocker,r.trx_id requesting_trx,b.trx_id blocking_trx,r.trx_isolation_level requester_isolation,b.trx_isolation_level blocker_isolation,r.trx_query,rl.lock_table,rl.lock_index,rl.lock_mode,rl.lock_data,bl.lock_mode blocking_mode FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX r ON r.trx_id=w.requesting_trx_id JOIN information_schema.INNODB_TRX b ON b.trx_id=w.blocking_trx_id JOIN information_schema.INNODB_LOCKS rl ON rl.lock_id=w.requested_lock_id JOIN information_schema.INNODB_LOCKS bl ON bl.lock_id=w.blocking_lock_id WHERE r.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
            $query->execute([$requester, $blocker]);
            $rows = $query->fetchAll(PDO::FETCH_ASSOC);

            return $rows !== [];
        }, "InnoDB wait {$requester} -> {$blocker}", $directory);
        if ($table !== null) {
            $this->assertStringContainsString('`'.$table.'`', $rows[0]['lock_table']);
        }
        $this->waits[] = $rows;
        fwrite(STDERR, "\nE6-C1.2-C verified wait ".json_encode($rows, JSON_THROW_ON_ERROR)."\n");

        return $rows;
    }

    protected function outcome(Process $process, string $directory): array
    {
        $this->assertSame(0, $process->wait(), $process->getErrorOutput());
        $this->assertFileExists($directory.'/outcome');
        $result = json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($result['physical_active_on_exit']);
        $this->assertSame(0, $result['level_on_exit']);
        $this->assertSame(0, $result['pending_records']);
        $this->assertSame(0, $result['committed_records']);

        return $result;
    }

    protected function race(array $firstPayload, array $secondPayload, string $holdingTable, ?string $waitingTable = null): array
    {
        $pdo = $this->observer();
        $before = $this->snapshot($pdo);
        $this->evidence['initial'] = $before;
        [$a, $ad, $aid] = $this->start([...$firstPayload, 'barriers' => $firstPayload['barriers'] ?? [['contains' => 'from `'.$holdingTable.'`']]]);
        $this->release($ad, 'start');
        $held = $this->held($ad);
        [$b, $bd, $bid] = $this->start($secondPayload);
        $this->release($bd, 'start');
        $locks = $this->waiting($pdo, $bid, $aid, $bd, $waitingTable);
        if ($firstPayload['operation'] === 'delete') {
            $this->assertSame('READ COMMITTED', $locks[0]['blocker_isolation']);
            $this->assertSame(1, $held['level'], 'Exactly one exclusive E6 root');
        }
        if ($secondPayload['operation'] === 'delete') {
            $this->assertSame('READ COMMITTED', $locks[0]['requester_isolation']);
        }
        $this->evidence['files_during_wait'] = AncestorRaceState::files($this->directory.'/media');
        $this->assertSame($before, $this->snapshot($pdo), 'No premature publication');
        $this->release($ad, 'release0');
        $first = $this->outcome($a, $ad);
        $second = $this->outcome($b, $bd);
        $after = $this->snapshot($pdo);
        $this->evidence += ['held' => $held, 'final' => $after, 'first' => $first, 'second' => $second];

        return [$first, $second, $before, $after, $locks];
    }

    protected function assertDelete(array $result, bool $deleted, string $http, ?string $decisionMessage = null): void
    {
        $diagnostic = json_encode(array_diff_key($result, array_flip(['sql', 'snapshots', 'body'])));
        $this->assertSame('http', $result['status'], $diagnostic);
        if ($http === 'api') {
            $this->assertSame($deleted ? 204 : 409, $result['http'], $diagnostic);
            if ($deleted) {
                $this->assertSame('', $result['body']);
            } else {
                $this->assertNull($result['json']['data']);
                $this->assertArrayNotHasKey('error', $result['json']);
                if ($decisionMessage !== null) {
                    $this->assertSame($decisionMessage, $result['json']['message']);
                }
            }
        } else {
            $this->assertSame(302, $result['http'], $diagnostic);
            $this->assertArrayHasKey($deleted ? 'success' : 'error', $result['flash']);
            $this->assertArrayNotHasKey($deleted ? 'error' : 'success', $result['flash']);
            if (! $deleted) {
                $this->assertSame(200, $result['error_page_status']);
                $this->assertTrue($result['visible_error']);
            }
        }
        $this->assertSame(1, $result['begins']);
        $this->assertSame($deleted ? 1 : 0, $result['commits']);
        $this->assertSame($deleted ? 0 : 1, $result['rollbacks']);
        foreach ($result['media_deletes'] as $cleanup) {
            $this->assertSame(1, $cleanup['commits']);
            $this->assertFalse($cleanup['physical']);
            $this->assertSame(0, $cleanup['level']);
        }
    }
}
