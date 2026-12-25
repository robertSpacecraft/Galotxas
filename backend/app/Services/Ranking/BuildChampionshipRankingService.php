<?php

namespace App\Services\Ranking;

use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Services\PublicPlayerIdentityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BuildChampionshipRankingService
{
    public function __construct(
        private readonly ResolveEntryPlayerContributionsService $contributionsService,
        private readonly ResolveMatchBasePointsService $basePointsService,
        private readonly PublicPlayerIdentityService $publicIdentityService,
        private readonly CompetitiveRankingEligibilityService $eligibility,
    ) {}

    public function build(Championship $championship, bool $publicOnly = false): Collection
    {
        $matchesQuery = GameMatch::query()
            ->whereHas('round.category', function ($query) use ($championship) {
                $query->where('championship_id', $championship->id);
            })
            ->where('status', 'validated')
            ->whereNotNull('home_score')
            ->whereNotNull('away_score')
            ->whereHas('homeEntry', fn (Builder $query) => $this->eligibility->excludeWithdrawnEntries($query))
            ->whereHas('awayEntry', fn (Builder $query) => $this->eligibility->excludeWithdrawnEntries($query));

        if ($publicOnly) {
            $matchesQuery->effectivelyPublic();
        }

        $matches = $matchesQuery
            ->with([
                'round.category',
                'homeEntry.player.user',
                'homeEntry.player.publicIdentityAuthorizations',
                'homeEntry.team.players.user',
                'homeEntry.team.players.publicIdentityAuthorizations',
                'awayEntry.player.user',
                'awayEntry.player.publicIdentityAuthorizations',
                'awayEntry.team.players.user',
                'awayEntry.team.players.publicIdentityAuthorizations',
            ])
            // Float accumulation depends on the order, and its last digits can decide a tie.
            ->orderBy('game_matches.id')
            ->get();

        $table = collect();

        foreach ($matches as $match) {
            $category = $match->round?->category;

            if (! $category) {
                continue;
            }

            $levelMultiplier = $this->levelMultiplier((int) $category->level);

            $homeScore = (int) $match->home_score;
            $awayScore = (int) $match->away_score;

            $homeContributions = $this->contributionsService->resolve($match->homeEntry);
            $awayContributions = $this->contributionsService->resolve($match->awayEntry);

            if ($homeContributions->isEmpty() || $awayContributions->isEmpty()) {
                continue;
            }

            $homeWon = $homeScore > $awayScore;
            $basePoints = $this->basePointsService->resolve($homeScore, $awayScore);
            $homeRawPoints = $basePoints['home_points'];
            $awayRawPoints = $basePoints['away_points'];

            foreach ($homeContributions as $contribution) {
                /** @var Player $player */
                $player = $contribution['player'];
                $weight = (float) $contribution['weight'];

                $row = $this->getOrCreateRow($table, $player, $publicOnly);

                $row['played']++;
                $row['wins'] += $homeWon ? 1 : 0;
                $row['losses'] += $homeWon ? 0 : 1;
                $row['raw_points'] += $homeRawPoints * $weight;
                $row['weighted_points'] += ($homeRawPoints * $levelMultiplier) * $weight;
                $row['games_for'] += $homeScore * $weight;
                $row['games_against'] += $awayScore * $weight;
                $row['categories_played'][$category->id] = $category->name;

                $table->put($player->id, $row);
            }

            foreach ($awayContributions as $contribution) {
                /** @var Player $player */
                $player = $contribution['player'];
                $weight = (float) $contribution['weight'];

                $row = $this->getOrCreateRow($table, $player, $publicOnly);

                $row['played']++;
                $row['wins'] += $homeWon ? 0 : 1;
                $row['losses'] += $homeWon ? 1 : 0;
                $row['raw_points'] += $awayRawPoints * $weight;
                $row['weighted_points'] += ($awayRawPoints * $levelMultiplier) * $weight;
                $row['games_for'] += $awayScore * $weight;
                $row['games_against'] += $homeScore * $weight;
                $row['categories_played'][$category->id] = $category->name;

                $table->put($player->id, $row);
            }
        }

        $table = $table->map(function (array $row) {
            $row['games_diff'] = $row['games_for'] - $row['games_against'];
            $row['categories_played_count'] = count($row['categories_played']);
            $row['categories_played_list'] = array_values($row['categories_played']);
            unset($row['categories_played']);

            return $row;
        });

        $sorted = $table->sort(function (array $a, array $b) {
            if ($a['weighted_points'] !== $b['weighted_points']) {
                return $b['weighted_points'] <=> $a['weighted_points'];
            }

            if ($a['wins'] !== $b['wins']) {
                return $b['wins'] <=> $a['wins'];
            }

            if ($a['games_diff'] !== $b['games_diff']) {
                return $b['games_diff'] <=> $a['games_diff'];
            }

            if ($a['games_for'] !== $b['games_for']) {
                return $b['games_for'] <=> $a['games_for'];
            }

            $nameComparison = strcmp($a['name'], $b['name']);

            return $nameComparison !== 0
                ? $nameComparison
                : $a['player_id'] <=> $b['player_id'];
        })->values();

        return $sorted->map(function (array $row, int $index) {
            $row['position'] = $index + 1;

            return $row;
        });
    }

    private function getOrCreateRow(Collection $table, Player $player, bool $publicOnly): array
    {
        $name = $publicOnly
            ? $this->publicIdentityService->displayName($player)
            : ($player->nickname ?: trim(($player->user->name ?? '').' '.($player->user->lastname ?? '')));

        return $table->get($player->id, [
            'player_id' => $player->id,
            'player' => $player,
            'name' => $name,
            'public_display_name' => $publicOnly ? $name : null,
            'played' => 0,
            'wins' => 0,
            'losses' => 0,
            'raw_points' => 0.0,
            'weighted_points' => 0.0,
            'games_for' => 0.0,
            'games_against' => 0.0,
            'games_diff' => 0.0,
            'categories_played' => [],
        ]);
    }

    private function levelMultiplier(int $level): float
    {
        return match ($level) {
            1 => 1.60,
            2 => 1.35,
            3 => 1.15,
            default => 1.00,
        };
    }
}
