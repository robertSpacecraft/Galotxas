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
                self::pollUntil(fn () => ! $process->isRunning(), 'worker cleanup '.basename($directory), 2, 10000,
                    fn (array $timing) => $this->recordTiming($timing));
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

    protected function hierarchy(string $kind, Category $category, bool $siblingInChampionship = true, ?\Closure $prepareTarget = null): array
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
        $category->refresh()->unsetRelation('championship');
        $championship->refresh();
        $prepareTarget?->__invoke($category);
        $sibling = Category::factory()->create(['championship_id' => $kind === 'championship' && $siblingInChampionship ? $championship->id : $first->id]);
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
        $this->assertDatabaseIdentity($ready['identity'], 'galotxas_test');

        return [$process, $directory, $ready['connection']];
    }

    protected function assertDatabaseIdentity(array $identity, string $user): void
    {
        $this->assertSame('galotxas_testing', $identity['db']);
        $this->assertSame($user, explode('@', $identity['account'], 2)[0]);
        $this->assertSame(getenv('GALOTXAS_TEST_DB_HOSTNAME'), $identity['server']);
        $this->assertSame(3306, (int) $identity['port']);
        $this->assertMatchesRegularExpression('/^11\.4\..*MariaDB/i', $identity['version']);
    }

    protected function release(string $directory, string $name): void
    {
        file_put_contents($directory.'/'.$name, '1');
    }

    protected function until(callable $predicate, string $description, string $directory, float $seconds = 8): void
    {
        $timing = [];
        $satisfied = self::pollUntil($predicate, $description, $seconds, 150000,
            function (array $measurement) use (&$timing): void {
                $timing = $measurement;
                $this->recordTiming($measurement);
            }, function () use ($directory, $description): void {
                if (is_file($directory.'/outcome')) {
                    $outcome = json_decode(file_get_contents($directory.'/outcome'), true);
                    unset($outcome['snapshots'], $outcome['sql'], $outcome['body']);
                    $this->fail($description.': premature result '.json_encode($outcome));
                }
            });
        if ($satisfied) {
            return;
        }
        $diagnostic = $this->observer();
        foreach (['SHOW FULL PROCESSLIST', 'SELECT * FROM information_schema.INNODB_TRX',
            'SELECT * FROM information_schema.INNODB_LOCK_WAITS', 'SELECT * FROM information_schema.INNODB_LOCKS'] as $sql) {
            $this->evidence['timeout_diagnostics'][$sql] = $diagnostic->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        }
        $this->fail('Bounded wait expired: '.$description.'; monotonic='
            .$timing['monotonic_elapsed_seconds'].'s; wall='.$timing['wall_elapsed_seconds'].'s');
    }

    protected function recordTiming(array $timing): void
    {
        $this->evidence['timings'][] = $timing;
    }

    /**
     * Shared only by this harness and its worker. Clock injection is local to
     * one invocation: no global clock, Carbon state or framework timer changes.
     * Wall time is evidence only; every expiration decision uses nanoseconds.
     */
    public static function pollUntil(callable $predicate, string $description, float $seconds, int $pollMicroseconds,
        callable $record, ?callable $afterMiss = null, ?callable $monotonic = null, ?callable $wall = null, ?callable $sleep = null): bool
    {
        $monotonic ??= static fn (): int => hrtime(true);
        $wall ??= static fn (): float => microtime(true);
        $sleep ??= static fn (int $microseconds) => usleep($microseconds);
        $startMonotonic = $monotonic();
        $startWall = $wall();
        $deadline = $startMonotonic + (int) round($seconds * 1_000_000_000);
        $polls = 0;
        $last = null;
        $result = 'interrupted';
        $endMonotonic = $startMonotonic;
        $endWall = $startWall;
        $maxDelta = 0.0;
        $sampleClocks = static function () use ($monotonic, $wall, $startMonotonic, $startWall, &$endMonotonic, &$endWall, &$maxDelta): int {
            $endMonotonic = $monotonic();
            $endWall = $wall();
            $delta = ($endWall - $startWall) - ($endMonotonic - $startMonotonic) / 1_000_000_000;
            if (abs($delta) > abs($maxDelta)) {
                $maxDelta = $delta;
            }

            return $endMonotonic;
        };
        try {
            do {
                $polls++;
                $last = (bool) $predicate();
                if ($last) {
                    $result = 'satisfied';

                    return true;
                }
                if ($afterMiss !== null) {
                    $afterMiss();
                }
                // Preserve the observer's 150ms cache-refresh interval and
                // the worker/cleanup 10ms polling intervals supplied by callers.
                $sleep($pollMicroseconds);
            } while ($sampleClocks() < $deadline);
            $result = 'timed_out';

            return false;
        } finally {
            $sampleClocks();
            $elapsed = ($endMonotonic - $startMonotonic) / 1_000_000_000;
            $wallElapsed = $endWall - $startWall;
            $delta = $wallElapsed - $elapsed;
            $record(['description' => $description, 'timeout_seconds' => $seconds,
                'monotonic_start_ns' => $startMonotonic, 'monotonic_end_ns' => $endMonotonic,
                'monotonic_elapsed_seconds' => $elapsed, 'wall_start_seconds' => $startWall,
                'wall_end_seconds' => $endWall, 'wall_elapsed_seconds' => $wallElapsed,
                'polls' => $polls, 'last_predicate_result' => $last, 'result' => $result,
                'clock_delta_seconds' => $delta, 'max_clock_delta_seconds' => $maxDelta,
                'clock_discontinuity' => abs($maxDelta) > 1]);
        }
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
            $rows = AncestorConcurrencyPdo::lockWaits($pdo, $requester, $blocker);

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
        $this->assertFalse($process->isRunning());
        $this->assertFileExists($directory.'/outcome');
        $result = json_decode(file_get_contents($directory.'/outcome'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($result['physical_active_on_exit']);
        $this->assertSame(0, $result['level_on_exit']);
        $this->assertSame(0, $result['pending_records']);
        $this->assertSame(0, $result['committed_records']);
        $this->assertSame([], $result['delivery_failures']);
        foreach ($result['deliveries'] as $delivery) {
            // ADR-065 A3: only after the operation's own physical COMMIT, and complete. Without
            // recorded failures, a rollback is a notice that this account already had.
            $this->assertFalse($delivery['physical_on_start']);
            $this->assertSame('commit_ack', $delivery['previous_event']);
            $this->assertSame($delivery['begins'], $delivery['commits'] + $delivery['rollbacks']);
        }

        return $result;
    }

    protected function assertWaitedRecord(array $lock, string $table, int $id): void
    {
        $this->assertSame('`galotxas_testing`.`'.$table.'`', $lock['lock_table']);
        $this->assertSame($lock['lock_table'], $lock['blocking_table']);
        $this->assertSame('PRIMARY', $lock['lock_index']);
        $this->assertSame('PRIMARY', $lock['blocking_index']);
        $this->assertSame('RECORD', $lock['lock_type']);
        $this->assertSame((string) $id, $lock['lock_data']);
        $this->assertSame($lock['lock_data'], $lock['blocking_data']);
        $this->assertNotSame($lock['requesting_trx'], $lock['blocking_trx']);
        $this->assertStringStartsWith('X', $lock['blocking_mode']);
    }

    protected function race(array $firstPayload, array $secondPayload, string $holdingTable, ?string $waitingTable = null, ?int $waitingId = null): array
    {
        $pdo = $this->observer();
        $observer = AncestorConcurrencyPdo::identity($pdo);
        $this->assertDatabaseIdentity($observer, 'root');
        $this->evidence['observer'] = $observer;
        $before = $this->snapshot($pdo);
        $this->evidence['initial'] = $before;
        [$a, $ad, $aid] = $this->start([...$firstPayload, 'barriers' => $firstPayload['barriers'] ?? [['contains' => 'from `'.$holdingTable.'`']]]);
        $this->release($ad, 'start');
        $held = $this->held($ad);
        [$b, $bd, $bid] = $this->start($secondPayload);
        $this->release($bd, 'start');
        $locks = $this->waiting($pdo, $bid, $aid, $bd, $waitingTable);
        $observed = hrtime(true);
        $this->assertNotContains((int) $observer['connection'], [$aid, $bid]);
        if ($waitingId !== null) {
            $this->assertWaitedRecord($locks[0], $waitingTable, $waitingId);
        }
        if ($this->isE6Root($firstPayload['operation'])) {
            $this->assertSame('READ COMMITTED', $locks[0]['blocker_isolation']);
            $this->assertSame(1, $held['level'], 'Exactly one exclusive E6 root');
        }
        if ($this->isE6Root($secondPayload['operation'])) {
            $this->assertSame('READ COMMITTED', $locks[0]['requester_isolation']);
        }
        $this->evidence['files_during_wait'] = AncestorRaceState::files($this->directory.'/media');
        $this->assertSame($before, $this->snapshot($pdo), 'No premature publication');
        $this->release($ad, 'release0');
        $first = $this->outcome($a, $ad);
        $second = $this->outcome($b, $bd);
        $this->assertSame($aid, $first['connection']);
        $this->assertSame($bid, $second['connection']);
        $this->assertNotSame($first['pid'], $second['pid']);
        if ($waitingId !== null) {
            $resolved = array_values(array_filter($first['events'], static fn ($event) => in_array($event['event'], ['commit_ack', 'rollback_ack'], true)));
            $this->assertCount(1, $resolved);
            $this->assertFalse($resolved[0]['physical']);
            $this->assertGreaterThan($observed, $resolved[0]['sent_ns']);
            $request = array_values(array_filter($second['sql'], static fn ($row) => isset($row['sent_ns'], $row['ack_ns'])
                && $row['sent_ns'] <= $observed && $row['ack_ns'] >= $resolved[0]['sent_ns']));
            $this->assertCount(1, $request);
            $this->assertStringContainsString('from `'.$waitingTable.'`', $request[0]['sql']);
            $this->assertStringContainsString('for update', $request[0]['sql']);
        }
        $after = $this->snapshot($pdo);
        $this->evidence += ['held' => $held, 'wait_observed_ns' => $observed, 'final' => $after, 'first' => $first, 'second' => $second];

        return [$first, $second, $before, $after, $locks];
    }

    /**
     * G0.5b-FIX L02: exact transactional cardinality of one worker. Counts the
     * recorded events (not merely their kinds) and the physical PDO counters:
     * one BEGIN and one terminal COMMIT or ROLLBACK, in that order, with the
     * connection closed at exit. The C-L1 slug retry after a physical 1213 is
     * a documented exception asserted only by the protected-mutation matrices.
     */
    protected function assertSingleTransaction(array $worker): void
    {
        $diagnostic = json_encode($worker['chain'] ?? $worker['status'] ?? null);
        $events = array_column($worker['events'], 'event');
        $count = static fn (string $event): int => count(array_keys($events, $event, true));
        $this->assertSame(1, $count('begin'), $diagnostic);
        $this->assertSame(1, $count('commit_ack') + $count('rollback_ack'), $diagnostic);
        $this->assertSame(['begin', $count('commit_ack') === 1 ? 'commit_ack' : 'rollback_ack'], $events, $diagnostic);
        $this->assertSame([1, $count('commit_ack'), $count('rollback_ack')],
            [$worker['begins'], $worker['commits'], $worker['rollbacks']], $diagnostic);
        $this->assertFalse($worker['physical_active_on_exit']);
        $this->assertSame(0, $worker['level_on_exit']);
    }

    protected function isE6Root(string $operation): bool
    {
        return in_array($operation, ['delete', 'league', 'league-regenerate', 'league-source', 'archive', 'reactivate', 'officialize', 'reopen-league', 'correct-league-result'], true) || str_starts_with($operation, 'cup-');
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
