<?php

namespace Tests\Unit;

use App\Services\Ranking\BuildAllTimeRankingService;
use App\Services\Ranking\BuildChampionshipRankingService;
use App\Services\Ranking\BuildSeasonRankingService;
use App\Services\Ranking\RankingDisplayRounding;
use App\Services\Ranking\ResolveEntryPlayerContributionsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/** Expected values are decimal literals worked out by hand, never derived from the implementation. */
class RankingDisplayRoundingTest extends TestCase
{
    #[DataProvider('weightedPoints')]
    public function test_weighted_points_round_to_two_decimals_with_exact_ties_up(float $points, float $expected): void
    {
        $this->assertSame($expected, RankingDisplayRounding::weightedPoints($points));
    }

    public static function weightedPoints(): array
    {
        return [
            'zero' => [0.0, 0.0],
            'smallest unit' => [0.0025, 0.0],
            'smallest tie' => [0.005, 0.01],
            '1.7225, below the tie' => [1.7225, 1.72],
            '1.725 accumulated just under the tie' => [1.5 * 1.15, 1.73],
            '1.725 as the nearest float' => [1.725, 1.73],
            '1.7275, above the tie' => [1.7275, 1.73],
            '5.1725, below the tie' => [5.1725, 5.17],
            '5.175 accumulated' => [4.5 * 1.15, 5.18],
            '5.1775, above the tie' => [5.1775, 5.18],
            'integer total' => [12.0, 12.0],
            'large tie' => [1234.565, 1234.57],
        ];
    }

    #[DataProvider('weightedPointsPerMatch')]
    public function test_points_per_match_round_once_from_the_exact_total(float $points, int $played, float $fourDecimals, float $twoDecimals): void
    {
        $this->assertSame($fourDecimals, RankingDisplayRounding::weightedPointsPerMatch($points, $played, 4));
        $this->assertSame($twoDecimals, RankingDisplayRounding::weightedPointsPerMatch($points, $played, 2));
    }

    public static function weightedPointsPerMatch(): array
    {
        return [
            'no matches' => [0.0, 0, 0.0, 0.0],
            'no points' => [0.0, 7, 0.0, 0.0],
            '0.776, below the tie' => [7.76, 10, 0.776, 0.78],
            '0.77625 from an accumulated total' => [6.75 * 1.15, 10, 0.7763, 0.78],
            '0.7765, above the tie' => [7.765, 10, 0.7765, 0.78],
            '2.15609375, below the tie' => [34.4975, 16, 2.1561, 2.16],
            '2.15625, tie' => [34.5, 16, 2.1563, 2.16],
            '2.15640625, above the tie' => [34.5025, 16, 2.1564, 2.16],
            '2.32875, tie' => [18.63, 8, 2.3288, 2.33],
            '0.345, tie only with two decimals' => [1.5 * 1.15, 5, 0.345, 0.35],
            // 0.34498…: rounding the four-decimal value again would give 0.35.
            'no double rounding' => [36.9125, 107, 0.345, 0.34],
            'recurring quotient' => [0.2875, 7, 0.0411, 0.04],
        ];
    }

    #[DataProvider('winRates')]
    public function test_win_rate_rounds_the_match_counters_to_two_decimals(int $wins, int $played, float $expected): void
    {
        $this->assertSame($expected, RankingDisplayRounding::winRate($wins, $played));
    }

    public static function winRates(): array
    {
        return [
            'no matches' => [0, 0, 0.0],
            'none won' => [0, 5, 0.0],
            'all won' => [5, 5, 100.0],
            'half' => [1, 2, 50.0],
            'one third' => [1, 3, 33.33],
            'two thirds' => [2, 3, 66.67],
            '3.125 tie' => [1, 32, 3.13],
            '14.375 tie' => [23, 160, 14.38],
            '13.75, no tie' => [22, 160, 13.75],
        ];
    }

    public function test_accumulated_binary_error_never_reaches_the_displayed_value(): void
    {
        $points = 0.0;
        for ($match = 0; $match < 99999; $match++) {
            $points += (3 * 1.15) * 0.25;
        }

        // 99,999 × 0.8625 = 86,249.1375, far beyond any real career.
        $this->assertNotSame(86249.1375, $points);
        $this->assertSame(86249.14, RankingDisplayRounding::weightedPoints($points));
        $this->assertSame(0.8625, RankingDisplayRounding::weightedPointsPerMatch($points, 99999, 4));
    }

    /** A factor with finer decimals would need another scale: this must fail before it is published. */
    public function test_scale_represents_exactly_every_current_multiplier_and_weight(): void
    {
        $hundredths = [0 => 100, 1 => 160, 2 => 135, 3 => 115, 4 => 100];
        foreach ([BuildChampionshipRankingService::class, BuildSeasonRankingService::class, BuildAllTimeRankingService::class] as $service) {
            $instance = (new ReflectionClass($service))->newInstanceWithoutConstructor();
            $multiplier = new ReflectionMethod($service, 'levelMultiplier');
            foreach ($hundredths as $level => $expected) {
                $this->assertSame($expected / 100.0, $multiplier->invoke($instance, $level), $service.' level '.$level);
            }
        }

        $weight = new ReflectionMethod(ResolveEntryPlayerContributionsService::class, 'resolveRoleWeight');
        $quarters = ['back' => 3, 'front' => 1, '' => 2];
        foreach ($quarters as $role => $expected) {
            $this->assertSame($expected / 4.0, $weight->invoke(new ResolveEntryPlayerContributionsService, $role ?: null));
        }

        // Hundredths by quarters: one base point always is a whole number of units.
        $this->assertSame(100 * 4, RankingDisplayRounding::UNITS_PER_POINT);
    }

    #[DataProvider('singleMatchContributions')]
    public function test_every_multiplier_and_weight_displays_its_exact_contribution(float $multiplier, float $weight, float $onePoint, float $twoPoints, float $threePoints): void
    {
        foreach ([1 => $onePoint, 2 => $twoPoints, 3 => $threePoints] as $base => $expected) {
            $this->assertSame($expected, RankingDisplayRounding::weightedPoints(($base * $multiplier) * $weight));
        }
    }

    public static function singleMatchContributions(): array
    {
        return [
            'level 1, singles' => [1.60, 1.0, 1.6, 3.2, 4.8],
            'level 1, back' => [1.60, 0.75, 1.2, 2.4, 3.6],
            'level 1, fallback' => [1.60, 0.50, 0.8, 1.6, 2.4],
            'level 1, front' => [1.60, 0.25, 0.4, 0.8, 1.2],
            'level 2, singles' => [1.35, 1.0, 1.35, 2.7, 4.05],
            'level 2, back' => [1.35, 0.75, 1.01, 2.03, 3.04],
            'level 2, fallback' => [1.35, 0.50, 0.68, 1.35, 2.03],
            'level 2, front' => [1.35, 0.25, 0.34, 0.68, 1.01],
            'level 3, singles' => [1.15, 1.0, 1.15, 2.3, 3.45],
            'level 3, back' => [1.15, 0.75, 0.86, 1.73, 2.59],
            'level 3, fallback' => [1.15, 0.50, 0.58, 1.15, 1.73],
            'level 3, front' => [1.15, 0.25, 0.29, 0.58, 0.86],
            'other levels, singles' => [1.00, 1.0, 1.0, 2.0, 3.0],
            'other levels, back' => [1.00, 0.75, 0.75, 1.5, 2.25],
            'other levels, fallback' => [1.00, 0.50, 0.5, 1.0, 1.5],
            'other levels, front' => [1.00, 0.25, 0.25, 0.5, 0.75],
        ];
    }
}
