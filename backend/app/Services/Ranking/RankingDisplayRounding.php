<?php

namespace App\Services\Ranking;

/**
 * Rounds aggregated ranking values for display only: nearest value, exact ties up.
 *
 * Base points are integers, level multipliers have two decimals and player weights are
 * quarters, so every weighted total is a whole number of 1/400 points. Recovering that
 * integer discards the binary error of the accumulated float, and integer arithmetic
 * decides the ties. Never sort by these values: the services order by the unrounded ones.
 */
final class RankingDisplayRounding
{
    public const UNITS_PER_POINT = 400;

    public static function weightedPoints(float $points): float
    {
        return self::divide(self::units($points), self::UNITS_PER_POINT, 2);
    }

    public static function weightedPointsPerMatch(float $points, int $played, int $decimals): float
    {
        return $played > 0 ? self::divide(self::units($points), self::UNITS_PER_POINT * $played, $decimals) : 0.0;
    }

    /** Percentage on the 0–100 scale, from the match counters. */
    public static function winRate(int $wins, int $played): float
    {
        return $played > 0 ? self::divide(100 * $wins, $played, 2) : 0.0;
    }

    private static function units(float $points): int
    {
        return (int) round($points * self::UNITS_PER_POINT);
    }

    /** Non-negative quotient rounded half up with integers; only the result becomes a float. */
    private static function divide(int $numerator, int $denominator, int $decimals): float
    {
        $scale = 10 ** $decimals;

        return intdiv(2 * $numerator * $scale + $denominator, 2 * $denominator) / (float) $scale;
    }
}
