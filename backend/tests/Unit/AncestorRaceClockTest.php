<?php

namespace Tests\Unit;

use PDO;
use PDOStatement;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\AncestorRaceTestCase;

class AncestorRaceClockTest extends TestCase
{
    private function clock(float|array $jump = 0, int $step = 150_000_000): object
    {
        return new class($jump, $step)
        {
            public int $monotonic = 1_000_000_000;

            public float $wall = 1000;

            public array $sleeps = [];

            public function __construct(private float|array $jump, private int $step) {}

            public function sleep(int $microseconds): void
            {
                $this->sleeps[] = $microseconds;
                $this->monotonic += $this->step;
                $this->wall += $this->step / 1_000_000_000;
                if (is_array($this->jump)) {
                    $this->wall += $this->jump[count($this->sleeps) - 1] ?? 0;
                } elseif (count($this->sleeps) === 1) {
                    $this->wall += $this->jump;
                }
            }
        };
    }

    private function runWait(object $clock, callable $predicate, array &$timing, float $seconds = 8, int $interval = 150000,
        ?callable $afterMiss = null): bool
    {
        return AncestorRaceTestCase::pollUntil($predicate, $this->nameWithDataSet(), $seconds, $interval,
            static function (array $measurement) use (&$timing): void {
                $timing = $measurement;
                fwrite(STDERR, "\nH1 deterministic timing ".json_encode($measurement, JSON_THROW_ON_ERROR)."\n");
            }, $afterMiss, fn () => $clock->monotonic, fn () => $clock->wall, fn ($us) => $clock->sleep($us));
    }

    public function test_forward_wall_jump_does_not_expire_eight_second_deadline(): void
    {
        $clock = $this->clock(12);
        $polls = 0;
        $timing = [];
        $this->assertTrue($this->runWait($clock, function () use (&$polls): bool {
            return ++$polls === 3;
        }, $timing));
        $this->assertSame('satisfied', $timing['result']);
        $this->assertSame(3, $timing['polls']);
        $this->assertTrue($timing['last_predicate_result']);
        $this->assertSame(0.3, $timing['monotonic_elapsed_seconds']);
        $this->assertEqualsWithDelta(12.3, $timing['wall_elapsed_seconds'], 0.00001);
        $this->assertEqualsWithDelta(12, $timing['clock_delta_seconds'], 0.00001);
        $this->assertTrue($timing['clock_discontinuity']);
        $this->assertSame([150000, 150000], $clock->sleeps);
    }

    public function test_backward_wall_jump_does_not_extend_deadline(): void
    {
        $clock = $this->clock(-12, 1_000_000_000);
        $timing = [];
        $this->assertFalse($this->runWait($clock, fn () => false, $timing));
        $this->assertSame(8, $timing['polls']);
        $this->assertSame(8, $timing['monotonic_elapsed_seconds']);
        $this->assertSame(-4.0, $timing['wall_elapsed_seconds']);
        $this->assertSame(-12.0, $timing['clock_delta_seconds']);
        $this->assertTrue($timing['clock_discontinuity']);
        $this->assertSame('timed_out', $timing['result']);
        $this->assertFalse($timing['last_predicate_result']);
    }

    public function test_real_monotonic_advance_past_eight_seconds_expires(): void
    {
        $clock = $this->clock(0, 1_010_000_000);
        $timing = [];
        $this->assertFalse($this->runWait($clock, fn () => false, $timing));
        $this->assertSame('timed_out', $timing['result']);
        $this->assertSame(8.08, $timing['monotonic_elapsed_seconds']);
        $this->assertSame(8, $timing['polls']);
        $this->assertFalse($timing['clock_discontinuity']);
        $this->assertFalse($timing['last_predicate_result']);
    }

    public function test_satisfied_predicate_finishes_before_deadline(): void
    {
        $clock = $this->clock();
        $polls = 0;
        $timing = [];
        $this->assertTrue($this->runWait($clock, function () use (&$polls): bool {
            return ++$polls === 2;
        }, $timing));
        $this->assertSame(0.15, $timing['monotonic_elapsed_seconds']);
        $this->assertSame(2, $timing['polls']);
        $this->assertFalse($timing['clock_discontinuity']);
        $this->assertSame('satisfied', $timing['result']);
    }

    public static function jumps(): array
    {
        return ['forward' => [12.0], 'backward' => [-12.0], 'none' => [0.0]];
    }

    #[DataProvider('jumps')]
    public function test_unfulfilled_predicate_always_times_out_despite_clock_discontinuity(float $jump): void
    {
        $clock = $this->clock($jump, 2_000_000_000);
        $timing = [];
        // Isolated predicate contract: no fabricated InnoDB evidence or domain result.
        $proof = [];
        $this->assertFalse($this->runWait($clock, fn () => $proof !== [], $timing));
        $this->assertSame([], $proof);
        $this->assertSame('timed_out', $timing['result']);
        $this->assertSame(8, $timing['monotonic_elapsed_seconds']);
        $this->assertFalse($timing['last_predicate_result']);
        $this->assertSame($jump !== 0.0, $timing['clock_discontinuity']);
    }

    #[DataProvider('jumps')]
    public function test_discontinuity_preserves_success_only_when_predicate_is_fulfilled(float $jump): void
    {
        $clock = $this->clock($jump);
        $timing = [];
        $proof = false;
        $polls = 0;
        $this->assertTrue($this->runWait($clock, function () use (&$proof, &$polls): bool {
            if (++$polls === 3) {
                $proof = true;
            }

            return $proof;
        }, $timing));
        $this->assertTrue($proof);
        $this->assertTrue($timing['last_predicate_result']);
        $this->assertSame('satisfied', $timing['result']);
        $this->assertSame($jump !== 0.0, $timing['clock_discontinuity']);
    }

    public static function otherDeadlines(): array
    {
        return ['cleanup' => [2], 'worker' => [18]];
    }

    #[DataProvider('otherDeadlines')]
    public function test_cleanup_and_worker_durations_remain_exact(int $seconds): void
    {
        $clock = $this->clock(12, 1_000_000_000);
        $timing = [];
        $this->assertFalse($this->runWait($clock, fn () => false, $timing, $seconds, 10000));
        $this->assertSame((float) $seconds, $timing['timeout_seconds']);
        $this->assertSame($seconds, $timing['monotonic_elapsed_seconds']);
        $this->assertSame(array_fill(0, $seconds, 10000), $clock->sleeps);
    }

    public function test_injected_clocks_do_not_contaminate_next_invocation(): void
    {
        $clock = $this->clock(12);
        $fake = [];
        $polls = 0;
        $this->runWait($clock, function () use (&$polls): bool {
            return ++$polls === 2;
        }, $fake);
        $real = [];
        $before = hrtime(true);
        $this->assertTrue(AncestorRaceTestCase::pollUntil(fn () => true, 'independent real clock', 8, 150000,
            static function (array $measurement) use (&$real): void {
                $real = $measurement;
            }));
        $this->assertGreaterThanOrEqual($before, $real['monotonic_start_ns']);
        $this->assertLessThanOrEqual(hrtime(true), $real['monotonic_end_ns']);
        $this->assertGreaterThan(1_000_000_000, $real['wall_start_seconds']);
        $this->assertSame(1, $real['polls']);
        $this->assertSame('satisfied', $real['result']);
        $this->assertTrue($fake['clock_discontinuity']);
    }

    public function test_transient_wall_jump_is_recorded_even_when_wall_clock_returns(): void
    {
        $clock = $this->clock([12, -12], 1_000_000_000);
        $polls = 0;
        $timing = [];
        $this->assertTrue($this->runWait($clock, function () use (&$polls): bool {
            return ++$polls === 3;
        }, $timing));
        $this->assertSame(0.0, $timing['clock_delta_seconds']);
        $this->assertSame(12.0, $timing['max_clock_delta_seconds']);
        $this->assertTrue($timing['clock_discontinuity']);
        $this->assertSame('satisfied', $timing['result']);
    }

    public function test_interrupted_wait_still_records_last_predicate_and_clocks(): void
    {
        $clock = $this->clock();
        $timing = [];
        try {
            $this->runWait($clock, fn () => false, $timing, afterMiss: fn () => throw new RuntimeException('premature outcome'));
            $this->fail('Interrupted wait must propagate');
        } catch (RuntimeException $error) {
            $this->assertSame('premature outcome', $error->getMessage());
        }
        $this->assertSame('interrupted', $timing['result']);
        $this->assertSame(1, $timing['polls']);
        $this->assertFalse($timing['last_predicate_result']);
        $this->assertSame($timing['monotonic_start_ns'], $timing['monotonic_end_ns']);
    }

    public static function discrepancyThresholds(): array
    {
        return ['one forward' => [1.0, false], 'one backward' => [-1.0, false],
            'two forward' => [2.0, true], 'two backward' => [-2.0, true]];
    }

    #[DataProvider('discrepancyThresholds')]
    public function test_discontinuity_diagnostic_requires_more_than_one_second(float $jump, bool $expected): void
    {
        $clock = $this->clock($jump, 1_000_000_000);
        $timing = [];
        $polls = 0;
        $this->assertTrue($this->runWait($clock, function () use (&$polls): bool {
            return ++$polls === 2;
        }, $timing));
        $this->assertSame($expected, $timing['clock_discontinuity']);
    }

    public function test_actual_until_keeps_eight_seconds_and_records_immediate_success(): void
    {
        $probe = new AncestorClockProbe('unused');
        $probe->runUntil(fn () => true);
        $this->assertSame(8.0, $probe->timings()[0]['timeout_seconds']);
        $this->assertSame('satisfied', $probe->timings()[0]['result']);
        $this->assertTrue($probe->timings()[0]['last_predicate_result']);
    }

    public function test_actual_until_timeout_reports_both_durations_and_keeps_observer_queries(): void
    {
        $rows = $this->createStub(PDOStatement::class);
        $rows->method('fetchAll')->willReturn([]);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->exactly(4))->method('query')->willReturnCallback(function (string $sql) use ($rows): PDOStatement {
            $this->assertContains($sql, ['SHOW FULL PROCESSLIST', 'SELECT * FROM information_schema.INNODB_TRX',
                'SELECT * FROM information_schema.INNODB_LOCK_WAITS', 'SELECT * FROM information_schema.INNODB_LOCKS']);

            return $rows;
        });
        $probe = new AncestorClockProbe('unused');
        $probe->diagnostic = $pdo;
        try {
            $probe->runUntil(fn () => false, 0);
            $this->fail('Timeout must fail the actual harness');
        } catch (AssertionFailedError $error) {
            $this->assertStringContainsString('Bounded wait expired: clock probe; monotonic=', $error->getMessage());
            $this->assertStringContainsString('s; wall=', $error->getMessage());
        }
        $this->assertSame('timed_out', $probe->timings()[0]['result']);
        $this->assertFalse($probe->timings()[0]['last_predicate_result']);
    }
}

/** Isolated probe: no application boot, database truncation or process launch. */
class AncestorClockProbe extends AncestorRaceTestCase
{
    public PDO $diagnostic;

    public function runUntil(callable $predicate, ?float $seconds = null): void
    {
        if ($seconds === null) {
            $this->until($predicate, 'clock probe', '/nonexistent-h1-clock-probe');
        } else {
            $this->until($predicate, 'clock probe', '/nonexistent-h1-clock-probe', $seconds);
        }
    }

    public function timings(): array
    {
        return $this->evidence['timings'];
    }

    protected function observer(bool $root = true): PDO
    {
        return $this->diagnostic;
    }
}
