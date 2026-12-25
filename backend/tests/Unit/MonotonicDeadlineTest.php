<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use OverflowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\Support\MonotonicDeadline;
use TypeError;
use UnexpectedValueException;

class MonotonicDeadlineTest extends TestCase
{
    private function clock(int $start = 1_000_000_000): object
    {
        return new class($start)
        {
            public mixed $wall = 1000.0;

            public int $monotonicReads = 0;

            public int $wallReads = 0;

            public function __construct(public mixed $monotonic) {}

            public function monotonic(): mixed
            {
                $this->monotonicReads++;

                return $this->monotonic;
            }

            public function wall(): mixed
            {
                $this->wallReads++;

                return $this->wall;
            }
        };
    }

    private function start(object $clock, int|float $seconds = 8): MonotonicDeadline
    {
        return MonotonicDeadline::start($seconds, $clock->monotonic(...), $clock->wall(...));
    }

    public static function boundaries(): iterable
    {
        yield 'before: deadline minus 1 ns' => ['isBefore', '<', -1, true];
        yield 'before: exact deadline' => ['isBefore', '<', 0, false];
        yield 'before: deadline plus 1 ns' => ['isBefore', '<', 1, false];
        yield 'at or after: deadline minus 1 ns' => ['isAtOrAfter', '>=', -1, false];
        yield 'at or after: exact deadline' => ['isAtOrAfter', '>=', 0, true];
        yield 'at or after: deadline plus 1 ns' => ['isAtOrAfter', '>=', 1, true];
        yield 'after: deadline minus 1 ns' => ['isAfter', '>', -1, false];
        yield 'after: exact deadline' => ['isAfter', '>', 0, false];
        yield 'after: deadline plus 1 ns' => ['isAfter', '>', 1, true];
    }

    #[DataProvider('boundaries')]
    public function test_literal_comparators_at_nanosecond_boundaries(string $method, string $operator, int $offset, bool $expected): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $clock->monotonic = 9_000_000_000 + $offset;
        $this->assertSame($expected, $deadline->$method());
        $snapshot = $deadline->snapshot();
        $this->assertSame(9_000_000_000, $snapshot['monotonic_deadline_ns']);
        $this->assertSame($clock->monotonic, $snapshot['monotonic_end_ns']);
        $this->assertSame(1, $snapshot['decisions']);
        $this->assertSame($operator, $snapshot['last_operator']);
        $this->assertSame(2, $clock->monotonicReads, 'One initial sample and exactly one decision sample.');
        $this->assertSame(2, $clock->wallReads);
    }

    public static function budgetsAndJumps(): iterable
    {
        foreach ([2, 8, 10, 12, 15, 20] as $seconds) {
            foreach ([12, -12, 0] as $jump) {
                yield $seconds.' seconds, wall jump '.$jump => [$seconds, $jump];
            }
        }
    }

    #[DataProvider('budgetsAndJumps')]
    public function test_wall_jumps_cannot_advance_or_extend_the_original_budgets(int $seconds, int $jump): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock, $seconds);
        // Even a 20-second budget must remain valid with only 1 ns left.
        $clock->monotonic += $seconds * 1_000_000_000 - 1;
        $clock->wall += $seconds - 0.000000001 + $jump;
        $this->assertTrue($deadline->isBefore());
        $clock->monotonic++;
        $this->assertFalse($deadline->isBefore());
        $this->assertTrue($deadline->isAtOrAfter());
        $this->assertFalse($deadline->isAfter());
        $clock->monotonic++;
        $this->assertTrue($deadline->isAfter());
        $snapshot = $deadline->snapshot();
        $this->assertSame($seconds, $snapshot['timeout_seconds']);
        $this->assertSame($seconds * 1_000_000_000, $snapshot['timeout_nanoseconds']);
        $this->assertSame(5, $snapshot['decisions']);
        $this->assertEqualsWithDelta($jump, $snapshot['clock_delta_seconds'], 0.00000001);
    }

    public function test_wall_time_alone_never_expires_a_deadline(): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock, 2);
        foreach ([1012.0, 988.0, 1000.0] as $wall) {
            $clock->wall = $wall;
            $this->assertTrue($deadline->isBefore());
            $this->assertFalse($deadline->isAtOrAfter());
            $this->assertFalse($deadline->isAfter());
        }
        $clock->monotonic = 3_000_000_000;
        $this->assertTrue($deadline->isAtOrAfter());
        $this->assertSame(2_000_000_000, $deadline->snapshot()['monotonic_elapsed_ns']);
    }

    public function test_snapshot_is_cached_and_cannot_consume_clock_samples_or_decisions(): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $initial = $deadline->snapshot();
        $clock->monotonic = 9_000_000_000;
        $clock->wall = new stdClass;
        $this->assertSame($initial, $deadline->snapshot());
        $this->assertSame($initial, $deadline->snapshot());
        $this->assertSame(1, $clock->monotonicReads);
        $this->assertSame(1, $clock->wallReads);
        $this->assertSame(0, $initial['decisions']);
        $this->assertNull($initial['last_operator']);
        $this->assertSame(0, $initial['monotonic_elapsed_ns']);
        $this->assertSame(0.0, $initial['clock_delta_seconds']);
        $clock->wall = 1008.0;
        $this->assertFalse($deadline->isBefore());
        $copy = $deadline->snapshot();
        $copy['monotonic_deadline_ns'] = 0;
        $copy['decisions'] = 100;
        $this->assertTrue($deadline->isAtOrAfter());
        $this->assertFalse($deadline->isAfter());
        $this->assertSame(3, $deadline->snapshot()['decisions']);
        $this->assertSame('>', $deadline->snapshot()['last_operator']);
        $this->assertSame(9_000_000_000, $deadline->snapshot()['monotonic_deadline_ns']);
        $this->assertSame(4, $clock->monotonicReads);
    }

    public function test_elapsed_accessors_sample_once_without_counting_as_decisions(): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $this->assertTrue($deadline->isBefore());
        $clock->monotonic += 1_234_567_890;
        $clock->wall += 1.23456789;
        $this->assertSame(1_234_567_890, $deadline->elapsedNanoseconds());
        $this->assertSame(3, $clock->monotonicReads);
        $this->assertSame(1.23456789, $deadline->elapsedSeconds());
        $this->assertSame(4, $clock->monotonicReads);
        $snapshot = $deadline->snapshot();
        $this->assertSame(1_234_567_890, $snapshot['monotonic_elapsed_ns']);
        $this->assertSame(1.23456789, $snapshot['monotonic_elapsed_seconds']);
        $this->assertSame(1000.0, $snapshot['wall_start_seconds']);
        $this->assertSame($clock->wall, $snapshot['wall_end_seconds']);
        $this->assertEqualsWithDelta(1.23456789, $snapshot['wall_elapsed_seconds'], 0.000000001);
        $this->assertEqualsWithDelta(0.0, $snapshot['clock_delta_seconds'], 0.000000001);
        $this->assertSame(1, $snapshot['decisions']);
        $this->assertSame('<', $snapshot['last_operator']);
    }

    public function test_maximum_sampled_discrepancy_survives_a_reverted_jump(): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $clock->monotonic += 1_000_000_000;
        $clock->wall += 13;
        $this->assertTrue($deadline->isBefore());
        $this->assertSame(12.0, $deadline->snapshot()['max_clock_delta_seconds']);
        $clock->monotonic += 1_000_000_000;
        $clock->wall -= 11;
        $this->assertTrue($deadline->isBefore());
        $this->assertSame(0.0, $deadline->snapshot()['clock_delta_seconds']);
        $this->assertSame(12.0, $deadline->snapshot()['max_clock_delta_seconds']);
        $clock->wall -= 13;
        $this->assertTrue($deadline->isBefore());
        $this->assertSame(-13.0, $deadline->snapshot()['max_clock_delta_seconds']);
    }

    public function test_instances_have_independent_budgets_counts_and_diagnostics(): void
    {
        $a = $this->clock();
        $b = $this->clock(50_000_000_000);
        $first = $this->start($a, 2);
        $second = $this->start($b, 20);
        $bInitial = $second->snapshot();
        $a->monotonic = 3_000_000_000;
        $a->wall += 14;
        $this->assertTrue($first->isAtOrAfter());
        $this->assertSame($bInitial, $second->snapshot());
        $this->assertTrue($second->isBefore());
        $this->assertSame(12.0, $first->snapshot()['max_clock_delta_seconds']);
        $this->assertSame(0.0, $second->snapshot()['max_clock_delta_seconds']);
        $this->assertSame('<', $second->snapshot()['last_operator']);
        // A new phase may share a provider, but starts a fresh full budget.
        $next = $this->start($a, 2);
        $this->assertTrue($next->isBefore());
        $this->assertSame(5_000_000_000, $next->snapshot()['monotonic_deadline_ns']);
        $this->assertSame(0.0, $next->snapshot()['max_clock_delta_seconds']);
        $this->assertSame(1, $first->snapshot()['decisions']);
    }

    public static function roundedBudgets(): iterable
    {
        yield 'zero integer' => [0, 0];
        yield 'zero float' => [0.0, 0];
        yield 'negative zero' => [-0.0, 0];
        yield 'below half ns' => [0.0000000004, 0];
        yield 'half ns rounds up' => [0.0000000005, 1];
        yield 'one ns' => [0.000000001, 1];
        yield 'one and a half ns' => [0.0000000015, 2];
        yield 'fractional seconds' => [1.25, 1_250_000_000];
        yield 'whole float seconds' => [20.0, 20_000_000_000];
    }

    #[DataProvider('roundedBudgets')]
    public function test_nonnegative_budgets_round_to_integer_nanoseconds(int|float $seconds, int $expectedNs): void
    {
        $clock = $this->clock(0);
        $deadline = $this->start($clock, $seconds);
        $this->assertSame($seconds, $deadline->snapshot()['timeout_seconds']);
        $this->assertSame($expectedNs, $deadline->snapshot()['timeout_nanoseconds']);
        $this->assertSame($expectedNs, $deadline->snapshot()['monotonic_deadline_ns']);
        $this->assertSame($expectedNs > 0, $deadline->isBefore());
        $this->assertSame($expectedNs === 0, $deadline->isAtOrAfter());
        $this->assertFalse($deadline->isAfter());
    }

    public static function invalidBudgets(): iterable
    {
        yield 'negative integer' => [-1];
        yield 'negative fraction' => [-0.0000000001];
        yield 'minimum integer' => [PHP_INT_MIN];
        yield 'positive infinity' => [INF];
        yield 'negative infinity' => [-INF];
        yield 'not a number' => [NAN];
    }

    #[DataProvider('invalidBudgets')]
    public function test_invalid_budgets_are_rejected_before_reading_any_clock(int|float $seconds): void
    {
        $unread = static fn () => throw new RuntimeException('A rejected budget must not read a clock.');
        $this->expectException(InvalidArgumentException::class);
        MonotonicDeadline::start($seconds, $unread, $unread);
    }

    public static function overflowingBudgets(): iterable
    {
        yield 'maximum integer seconds' => [PHP_INT_MAX];
        yield 'first overflowing whole second' => [intdiv(PHP_INT_MAX, 1_000_000_000) + 1];
        yield 'float rounds to 2^63 ns' => [9_223_372_036.854776];
        yield 'product overflows float' => [PHP_FLOAT_MAX];
    }

    #[DataProvider('overflowingBudgets')]
    public function test_conversion_overflow_is_rejected_before_an_integer_cast_or_clock_read(int|float $seconds): void
    {
        $unread = static fn () => throw new RuntimeException('Overflow must be detected before reading a clock.');
        $this->expectException(OverflowException::class);
        MonotonicDeadline::start($seconds, $unread, $unread);
    }

    public function test_integer_addition_can_reach_the_exact_maximum_without_float_precision_loss(): void
    {
        $seconds = intdiv(PHP_INT_MAX, 1_000_000_000);
        $clock = $this->clock(PHP_INT_MAX - $seconds * 1_000_000_000);
        $deadline = $this->start($clock, $seconds);
        $this->assertSame(PHP_INT_MAX, $deadline->snapshot()['monotonic_deadline_ns']);
        $clock->monotonic = PHP_INT_MAX - 1;
        $this->assertTrue($deadline->isBefore());
        $clock->monotonic++;
        $this->assertFalse($deadline->isBefore());
        $this->assertTrue($deadline->isAtOrAfter());
        $this->assertFalse($deadline->isAfter());
        $this->assertSame($seconds * 1_000_000_000, $deadline->elapsedNanoseconds());
    }

    public function test_a_representable_large_float_budget_is_accepted(): void
    {
        $clock = $this->clock(0);
        $deadline = $this->start($clock, 9_223_372_036.854774);
        $budget = $deadline->snapshot()['timeout_nanoseconds'];
        $this->assertIsInt($budget);
        $this->assertGreaterThan(9_223_372_036_000_000_000, $budget);
        $this->assertLessThan(PHP_INT_MAX, $budget);
        $clock->monotonic = $budget;
        $this->assertTrue($deadline->isAtOrAfter());
        $this->assertFalse($deadline->isAfter());
    }

    public function test_zero_budget_is_valid_at_the_maximum_clock_origin(): void
    {
        $clock = $this->clock(PHP_INT_MAX);
        $deadline = $this->start($clock, 0);
        $this->assertFalse($deadline->isBefore());
        $this->assertTrue($deadline->isAtOrAfter());
        $this->assertFalse($deadline->isAfter());
        $this->assertSame(0, $deadline->elapsedNanoseconds());
    }

    public function test_deadline_addition_overflow_is_rejected(): void
    {
        $clock = $this->clock(PHP_INT_MAX - 1_000_000_000 + 1);
        $this->expectException(OverflowException::class);
        $this->start($clock, 1);
    }

    public static function incompatibleMonotonicValues(): iterable
    {
        yield 'float integer' => [1.0];
        yield 'numeric string' => ['1'];
        yield 'true' => [true];
        yield 'false' => [false];
        yield 'null' => [null];
        yield 'array' => [[]];
        yield 'object' => [new stdClass];
        yield 'negative integer' => [-1];
        yield 'minimum integer' => [PHP_INT_MIN];
        yield 'infinity' => [INF];
        yield 'not a number' => [NAN];
    }

    #[DataProvider('incompatibleMonotonicValues')]
    public function test_incompatible_monotonic_provider_is_rejected_at_start(mixed $value): void
    {
        $this->expectException(UnexpectedValueException::class);
        MonotonicDeadline::start(8, static fn () => $value, static fn () => 1000.0);
    }

    #[DataProvider('incompatibleMonotonicValues')]
    public function test_incompatible_monotonic_sample_does_not_commit_a_decision(mixed $value): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $before = $deadline->snapshot();
        $clock->monotonic = $value;
        try {
            $deadline->isBefore();
            $this->fail('An incompatible clock must not be coerced or replaced by wall time.');
        } catch (UnexpectedValueException) {
            $this->assertSame($before, $deadline->snapshot());
            $this->assertSame(2, $clock->monotonicReads);
            $this->assertSame(1, $clock->wallReads);
        }
    }

    public function test_monotonic_regression_is_rejected_without_changing_the_last_observation(): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $clock->monotonic += 5;
        $this->assertTrue($deadline->isBefore());
        $before = $deadline->snapshot();
        $clock->monotonic--;
        try {
            $deadline->elapsedNanoseconds();
            $this->fail('A regressing monotonic provider must be rejected.');
        } catch (UnexpectedValueException) {
            $this->assertSame($before, $deadline->snapshot());
        }
    }

    public static function incompatibleWallValues(): iterable
    {
        yield 'string' => ['1000'];
        yield 'null' => [null];
        yield 'boolean' => [true];
        yield 'infinity' => [INF];
        yield 'not a number' => [NAN];
    }

    #[DataProvider('incompatibleWallValues')]
    public function test_invalid_diagnostic_provider_is_rejected_without_committing_observations(mixed $value): void
    {
        $clock = $this->clock();
        $deadline = $this->start($clock);
        $before = $deadline->snapshot();
        $clock->wall = $value;
        try {
            $deadline->isAfter();
            $this->fail('Diagnostic samples must remain finite numeric values.');
        } catch (UnexpectedValueException) {
            $this->assertSame($before, $deadline->snapshot());
        }
    }

    public function test_diagnostic_difference_overflow_does_not_commit_nonfinite_data(): void
    {
        $clock = $this->clock();
        $clock->wall = -PHP_FLOAT_MAX;
        $deadline = $this->start($clock);
        $before = $deadline->snapshot();
        $clock->wall = PHP_FLOAT_MAX;
        try {
            $deadline->isBefore();
            $this->fail('An overflowing diagnostic difference must not enter the snapshot.');
        } catch (OverflowException) {
            $this->assertSame($before, $deadline->snapshot());
        }
    }

    public function test_provider_exceptions_propagate_without_a_wall_time_fallback(): void
    {
        $failure = new RuntimeException('clock unavailable');
        try {
            MonotonicDeadline::start(8, static fn () => throw $failure, static fn () => 1000.0);
            $this->fail('Clock failure must propagate.');
        } catch (RuntimeException $caught) {
            $this->assertSame($failure, $caught);
        }
    }

    public function test_the_seconds_parameter_rejects_non_numeric_types(): void
    {
        $this->expectException(TypeError::class);
        MonotonicDeadline::start('8');
    }

    public function test_default_providers_use_the_real_runtime_without_waiting(): void
    {
        $this->assertSame(8, PHP_INT_SIZE, 'The supported runtime must provide 64-bit integer clocks.');
        $this->assertSame('256M', ini_get('memory_limit'), 'Use the official unchanged test runtime.');
        $before = hrtime(true);
        $deadline = MonotonicDeadline::start(20);
        $after = hrtime(true);
        $snapshot = $deadline->snapshot();
        $this->assertGreaterThanOrEqual($before, $snapshot['monotonic_start_ns']);
        $this->assertLessThanOrEqual($after, $snapshot['monotonic_start_ns']);
        $this->assertSame(20_000_000_000, $snapshot['monotonic_deadline_ns'] - $snapshot['monotonic_start_ns']);
        $this->assertIsFloat($snapshot['wall_start_seconds']);
        $this->assertTrue(is_finite($snapshot['wall_start_seconds']));
        fwrite(STDERR, '\nH2-0 runtime '.json_encode([
            'php' => PHP_VERSION, 'integer_bytes' => PHP_INT_SIZE, 'memory_limit' => ini_get('memory_limit'),
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
