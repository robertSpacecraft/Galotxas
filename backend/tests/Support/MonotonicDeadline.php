<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use InvalidArgumentException;
use LogicException;
use OverflowException;
use UnexpectedValueException;

/** Local test clock only: callers retain their loops, predicates and protocols. */
final class MonotonicDeadline
{
    private readonly int $startNs;

    private readonly int $deadlineNs;

    private readonly float $startWall;

    private int $endNs;

    private float $endWall;

    private float $maxDelta = 0.0;

    private int $decisions = 0;

    private ?string $lastOperator = null;

    private function __construct(
        private readonly int|float $seconds,
        private readonly int $budgetNs,
        private readonly Closure $monotonicNs,
        private readonly Closure $wallSeconds,
    ) {
        $this->startNs = $this->readMonotonic();
        if ($budgetNs > PHP_INT_MAX - $this->startNs) {
            throw new OverflowException('Monotonic deadline exceeds the integer range.');
        }
        $this->deadlineNs = $this->startNs + $budgetNs;
        $this->endNs = $this->startNs;
        $this->startWall = $this->readWall();
        $this->endWall = $this->startWall;
    }

    /** Finite nonnegative seconds, rounded to the nearest nanosecond (halves up). */
    public static function start(int|float $seconds, ?Closure $monotonicNs = null, ?Closure $wallSeconds = null): self
    {
        if (PHP_INT_SIZE !== 8) {
            throw new LogicException('Monotonic deadlines require 64-bit integers.');
        }
        if (! is_finite((float) $seconds) || $seconds < 0) {
            throw new InvalidArgumentException('Deadline seconds must be finite and nonnegative.');
        }
        if (is_int($seconds)) {
            if ($seconds > intdiv(PHP_INT_MAX, 1_000_000_000)) {
                throw new OverflowException('Deadline budget exceeds the integer nanosecond range.');
            }
            $budgetNs = $seconds * 1_000_000_000;
        } else {
            $rounded = round($seconds * 1_000_000_000);
            // On 64-bit PHP, (float) PHP_INT_MAX rounds UP to 2^63.
            // Reject that boundary before casting; it would wrap to PHP_INT_MIN.
            if (! is_finite($rounded) || $rounded >= (float) PHP_INT_MAX) {
                throw new OverflowException('Deadline budget exceeds the integer nanosecond range.');
            }
            $budgetNs = (int) $rounded;
        }

        return new self($seconds, $budgetNs,
            $monotonicNs ?? static fn () => hrtime(true),
            $wallSeconds ?? static fn () => microtime(true));
    }

    public function isBefore(): bool
    {
        return $this->decision('<') < $this->deadlineNs;
    }

    public function isAtOrAfter(): bool
    {
        return $this->decision('>=') >= $this->deadlineNs;
    }

    public function isAfter(): bool
    {
        return $this->decision('>') > $this->deadlineNs;
    }

    public function elapsedNanoseconds(): int
    {
        return $this->sample() - $this->startNs;
    }

    public function elapsedSeconds(): float
    {
        return $this->elapsedNanoseconds() / 1_000_000_000;
    }

    /** Cached observations only: no clock calls or changes to decision state. */
    public function snapshot(): array
    {
        $elapsedNs = $this->endNs - $this->startNs;
        $elapsed = $elapsedNs / 1_000_000_000;
        $wallElapsed = $this->endWall - $this->startWall;

        return [
            'timeout_seconds' => $this->seconds,
            'timeout_nanoseconds' => $this->budgetNs,
            'monotonic_start_ns' => $this->startNs,
            'monotonic_deadline_ns' => $this->deadlineNs,
            'monotonic_end_ns' => $this->endNs,
            'monotonic_elapsed_ns' => $elapsedNs,
            'monotonic_elapsed_seconds' => $elapsed,
            'wall_start_seconds' => $this->startWall,
            'wall_end_seconds' => $this->endWall,
            'wall_elapsed_seconds' => $wallElapsed,
            'clock_delta_seconds' => $wallElapsed - $elapsed,
            'max_clock_delta_seconds' => $this->maxDelta,
            'decisions' => $this->decisions,
            'last_operator' => $this->lastOperator,
        ];
    }

    private function decision(string $operator): int
    {
        $now = $this->sample();
        $this->decisions++;
        $this->lastOperator = $operator;

        return $now;
    }

    /** All observations sample each provider once; wall values never decide expiry. */
    private function sample(): int
    {
        $now = $this->readMonotonic();
        if ($now < $this->endNs) {
            throw new UnexpectedValueException('Monotonic clock must not move backwards.');
        }
        $wall = $this->readWall();
        $delta = ($wall - $this->startWall) - ($now - $this->startNs) / 1_000_000_000;
        if (! is_finite($delta)) {
            throw new OverflowException('Wall clock diagnostic difference is not finite.');
        }
        $this->endNs = $now;
        $this->endWall = $wall;
        if (abs($delta) > abs($this->maxDelta)) {
            $this->maxDelta = $delta;
        }

        return $now;
    }

    private function readMonotonic(): int
    {
        $now = ($this->monotonicNs)();
        if (! is_int($now) || $now < 0) {
            throw new UnexpectedValueException('Monotonic clock must return a nonnegative integer nanosecond value.');
        }

        return $now;
    }

    private function readWall(): float
    {
        $wall = ($this->wallSeconds)();
        if ((! is_int($wall) && ! is_float($wall)) || ! is_finite((float) $wall)) {
            throw new UnexpectedValueException('Wall clock must return finite numeric seconds.');
        }

        return (float) $wall;
    }
}
