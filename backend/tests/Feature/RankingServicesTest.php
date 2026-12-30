<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\Season;
use App\Models\Team;
use App\Models\User;
use App\Services\Ranking\BuildAllTimeRankingService;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\Ranking\BuildChampionshipRankingService;
use App\Services\Ranking\BuildSeasonRankingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\LegacyResultFlow;
use Tests\TestCase;

class RankingServicesTest extends TestCase
{
    use CreatesWithdrawalWriterFixtures;
    use RefreshDatabase;

    public function test_basic_category_ranking_calculates_points_statistics_and_positions(): void
    {
        [$category, $round, $entries] = $this->createSinglesCategory(['Alba', 'Berta']);
        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 7);

        $ranking = $this->categoryRanking($category);

        $this->assertSame([$entries[0]->id, $entries[1]->id], $ranking->pluck('entry_id')->all());
        $this->assertSame([1, 2], $ranking->pluck('position')->all());
        $this->assertSame(3, $ranking[0]['points']);
        $this->assertSame(1, $ranking[0]['played']);
        $this->assertSame(1, $ranking[0]['wins']);
        $this->assertSame(0, $ranking[0]['losses']);
        $this->assertSame(3, $ranking[0]['games_diff']);
        $this->assertSame(0, $ranking[1]['points']);
    }

    public function test_category_ranking_applies_base_points_for_close_results_symmetrically(): void
    {
        $cases = [
            [10, 7, 3, 0],
            [10, 8, 2, 1],
            [10, 9, 2, 1],
            [7, 10, 0, 3],
            [8, 10, 1, 2],
            [9, 10, 1, 2],
        ];

        foreach ($cases as $index => [$homeScore, $awayScore, $homePoints, $awayPoints]) {
            [$category, $round, $entries] = $this->createSinglesCategory([
                "Local {$index}",
                "Visitante {$index}",
            ]);
            $this->createValidatedMatch($round, $entries[0], $entries[1], $homeScore, $awayScore);

            $ranking = $this->categoryRanking($category)->keyBy('entry_id');

            $this->assertSame($homePoints, $ranking[$entries[0]->id]['points']);
            $this->assertSame($awayPoints, $ranking[$entries[1]->id]['points']);
            $this->assertSame(3, $ranking->sum('points'));
        }
    }

    public function test_head_to_head_decides_when_exactly_two_entries_are_tied_on_points(): void
    {
        [$category, $round, $entries] = $this->createSinglesCategory(['A', 'B', 'C', 'D']);

        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 9);
        $this->createValidatedMatch($round, $entries[2], $entries[0], 10, 8);
        $this->createValidatedMatch($round, $entries[1], $entries[2], 10, 8);
        $this->createValidatedMatch($round, $entries[2], $entries[3], 10, 8);

        $ranking = $this->categoryRanking($category);

        $this->assertSame(3, $ranking->firstWhere('entry_id', $entries[0]->id)['points']);
        $this->assertSame(3, $ranking->firstWhere('entry_id', $entries[1]->id)['points']);
        $this->assertGreaterThan(
            $ranking->firstWhere('entry_id', $entries[0]->id)['games_diff'],
            $ranking->firstWhere('entry_id', $entries[1]->id)['games_diff']
        );
        $this->assertSame(
            [$entries[2]->id, $entries[0]->id, $entries[1]->id, $entries[3]->id],
            $ranking->pluck('entry_id')->all()
        );
    }

    public function test_three_way_cycle_uses_global_criteria_instead_of_pairwise_comparisons(): void
    {
        [$category, $round, $entries] = $this->createSinglesCategory(['Zulu', 'Alfa', 'Mike']);

        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 0);
        $this->createValidatedMatch($round, $entries[1], $entries[2], 10, 5);
        $this->createValidatedMatch($round, $entries[2], $entries[0], 10, 7);

        $firstCalculation = $this->categoryRanking($category);
        $secondCalculation = $this->categoryRanking($category);

        $expectedOrder = [$entries[0]->id, $entries[2]->id, $entries[1]->id];

        $this->assertSame([3, 3, 3], $firstCalculation->pluck('points')->all());
        $this->assertSame([7, -2, -5], $firstCalculation->pluck('games_diff')->all());
        $this->assertSame($expectedOrder, $firstCalculation->pluck('entry_id')->all());
        $this->assertSame($expectedOrder, $secondCalculation->pluck('entry_id')->all());
    }

    public function test_total_tie_uses_entry_id_as_final_stable_criterion(): void
    {
        [$category, $round, $entries] = $this->createSinglesCategory(['Igual 1', 'Igual 2', 'Igual 3']);

        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 0);
        $this->createValidatedMatch($round, $entries[1], $entries[2], 10, 0);
        $this->createValidatedMatch($round, $entries[2], $entries[0], 10, 0);

        $expectedOrder = collect($entries)->pluck('id')->sort()->values()->all();

        $this->assertSame($expectedOrder, $this->categoryRanking($category)->pluck('entry_id')->all());
        $this->assertSame($expectedOrder, $this->categoryRanking($category)->pluck('entry_id')->all());
    }

    public function test_entries_without_matches_have_valid_zero_statistics_and_stable_positions(): void
    {
        [$category, , $entries] = $this->createSinglesCategory([
            'Sin partidos 1',
            'Sin partidos 2',
            'Sin partidos 3',
        ]);

        $ranking = $this->categoryRanking($category);

        $this->assertSame(collect($entries)->pluck('id')->sort()->values()->all(), $ranking->pluck('entry_id')->all());

        foreach ($ranking as $row) {
            $this->assertSame(0, $row['played']);
            $this->assertSame(0, $row['wins']);
            $this->assertSame(0, $row['losses']);
            $this->assertSame(0, $row['points']);
            $this->assertSame(0, $row['games_diff']);
        }
    }

    public function test_doubles_ranking_identifies_and_orders_team_entries(): void
    {
        $championship = Championship::factory()->create(['type' => 'doubles']);
        $category = Category::factory()->create(['championship_id' => $championship->id]);
        $round = $this->createLeagueRound($category);
        $firstEntry = $this->createTeamEntry($category, 'Equip Roig');
        $secondEntry = $this->createTeamEntry($category, 'Equip Blau');

        $this->createValidatedMatch($round, $firstEntry, $secondEntry, 12, 8);

        $ranking = $this->categoryRanking($category);

        $this->assertSame([$firstEntry->id, $secondEntry->id], $ranking->pluck('entry_id')->all());
        $this->assertSame(['Equip Roig', 'Equip Blau'], $ranking->pluck('name')->all());
        $this->assertSame('team', $ranking[0]['entry']->entry_type);
        $this->assertSame(2, $ranking[0]['points']);
        $this->assertSame(1, $ranking[1]['points']);
    }

    public function test_category_ranking_uses_only_league_matches_for_all_statistics(): void
    {
        [$category, $leagueRound, $entries] = $this->createSinglesCategory(['Liga A', 'Liga B']);
        $cupRound = Round::factory()->create([
            'category_id' => $category->id,
            'type' => 'cup',
            'phase' => 'cup',
            'stage' => 'semifinal',
        ]);

        $this->createValidatedMatch($leagueRound, $entries[0], $entries[1], 10, 7);
        $this->createValidatedMatch($cupRound, $entries[1], $entries[0], 10, 8);

        $categoryRows = $this->categoryRanking($category)->keyBy('entry_id');

        $this->assertSame(3, $categoryRows[$entries[0]->id]['points']);
        $this->assertSame(1, $categoryRows[$entries[0]->id]['played']);
        $this->assertSame(1, $categoryRows[$entries[0]->id]['wins']);
        $this->assertSame(0, $categoryRows[$entries[0]->id]['losses']);
        $this->assertSame(10, $categoryRows[$entries[0]->id]['games_for']);
        $this->assertSame(7, $categoryRows[$entries[0]->id]['games_against']);
        $this->assertSame(3, $categoryRows[$entries[0]->id]['games_diff']);
        $this->assertSame(0, $categoryRows[$entries[1]->id]['points']);
        $this->assertSame(1, $categoryRows[$entries[1]->id]['played']);
        $this->assertSame(0, $categoryRows[$entries[1]->id]['wins']);
        $this->assertSame(1, $categoryRows[$entries[1]->id]['losses']);
        $this->assertSame(7, $categoryRows[$entries[1]->id]['games_for']);
        $this->assertSame(10, $categoryRows[$entries[1]->id]['games_against']);
        $this->assertSame(-3, $categoryRows[$entries[1]->id]['games_diff']);
    }

    public function test_championship_ranking_includes_validated_cup_matches_without_a_bonus(): void
    {
        [$category, $players] = $this->createValidatedCupRankingScenario();

        $rows = app(BuildChampionshipRankingService::class)
            ->build($category->championship)
            ->keyBy('player_id');

        $this->assertCupMatchRankingContribution($rows, $players);
    }

    public function test_season_ranking_includes_validated_cup_matches_without_a_bonus(): void
    {
        [$category, $players] = $this->createValidatedCupRankingScenario();

        $rows = app(BuildSeasonRankingService::class)
            ->build($category->championship->season)
            ->keyBy('player_id');

        $this->assertCupMatchRankingContribution($rows, $players);
    }

    public function test_all_time_ranking_includes_validated_cup_matches_without_a_bonus(): void
    {
        [, $players] = $this->createValidatedCupRankingScenario();

        $rows = app(BuildAllTimeRankingService::class)
            ->build()
            ->keyBy('player_id');

        $this->assertCupMatchRankingContribution($rows, $players);
    }

    public function test_all_time_win_rate_is_returned_on_zero_to_one_hundred_scale(): void
    {
        [$category, $round, $entries, $players] = $this->createSinglesCategory(
            ['Principal', 'Rival 1', 'Rival 2'],
            public: true
        );

        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 4);
        $this->createValidatedMatch($round, $entries[2], $entries[0], 10, 4);

        $serviceRow = app(BuildAllTimeRankingService::class)
            ->build()
            ->firstWhere('player_id', $players[0]->id);

        $this->assertNotNull($serviceRow);
        $this->assertSame(2, $serviceRow['played']);
        $this->assertSame(1, $serviceRow['wins']);
        $this->assertSame(50.0, $serviceRow['win_rate']);

        $response = $this->getJson('/api/v1/rankings/all-time')->assertOk();
        $resourceRow = collect($response->json('data'))
            ->firstWhere('public_display_name', 'Principal');

        $this->assertNotNull($resourceRow);
        $this->assertSame(50.0, (float) $resourceRow['win_rate']);
    }

    public function test_close_result_is_coherent_in_category_championship_season_and_all_time_rankings(): void
    {
        [$category, $round, $entries, $players] = $this->createSinglesCategory(['Agregada A', 'Agregada B']);
        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 8);

        $categoryRows = $this->categoryRanking($category)->keyBy('entry_id');
        $championshipRows = app(BuildChampionshipRankingService::class)
            ->build($category->championship)
            ->keyBy('player_id');
        $seasonRows = app(BuildSeasonRankingService::class)
            ->build($category->championship->season)
            ->keyBy('player_id');
        $allTimeRows = app(BuildAllTimeRankingService::class)
            ->build()
            ->keyBy('player_id');

        $this->assertSame(2, $categoryRows[$entries[0]->id]['points']);
        $this->assertSame(1, $categoryRows[$entries[1]->id]['points']);

        foreach ([$championshipRows, $seasonRows, $allTimeRows] as $rows) {
            $this->assertSame(2.0, $rows[$players[0]->id]['raw_points']);
            $this->assertSame(1.0, $rows[$players[1]->id]['raw_points']);
            $this->assertEqualsWithDelta(2.70, $rows[$players[0]->id]['weighted_points'], 0.00001);
            $this->assertEqualsWithDelta(1.35, $rows[$players[1]->id]['weighted_points'], 0.00001);
        }

        $this->assertSame(1, $championshipRows[$players[0]->id]['position']);
        $this->assertSame(2, $championshipRows[$players[1]->id]['position']);
        $this->assertSame(1, $seasonRows[$players[0]->id]['position']);
        $this->assertSame(2, $seasonRows[$players[1]->id]['position']);
        $this->assertEqualsWithDelta(2.70, $allTimeRows[$players[0]->id]['weighted_points_per_match'], 0.00001);
        $this->assertEqualsWithDelta(1.35, $allTimeRows[$players[1]->id]['weighted_points_per_match'], 0.00001);
        $this->assertNull($allTimeRows[$players[0]->id]['position']);
        $this->assertNull($allTimeRows[$players[1]->id]['position']);
    }

    public function test_doubles_base_points_are_split_by_role_before_level_weighting(): void
    {
        $championship = Championship::factory()->create(['type' => 'doubles']);
        $category = Category::factory()->create([
            'championship_id' => $championship->id,
            'level' => 2,
        ]);
        $round = $this->createLeagueRound($category);
        [$homeEntry, $homePlayers] = $this->createTeamEntryWithPlayers($category, 'Equip local');
        [$awayEntry, $awayPlayers] = $this->createTeamEntryWithPlayers($category, 'Equip visitant');

        $this->createValidatedMatch($round, $homeEntry, $awayEntry, 12, 8);

        $rows = app(BuildChampionshipRankingService::class)
            ->build($championship)
            ->keyBy('player_id');

        $this->assertEqualsWithDelta(0.50, $rows[$homePlayers[0]->id]['raw_points'], 0.00001);
        $this->assertEqualsWithDelta(1.50, $rows[$homePlayers[1]->id]['raw_points'], 0.00001);
        $this->assertEqualsWithDelta(0.25, $rows[$awayPlayers[0]->id]['raw_points'], 0.00001);
        $this->assertEqualsWithDelta(0.75, $rows[$awayPlayers[1]->id]['raw_points'], 0.00001);
        $this->assertEqualsWithDelta(0.675, $rows[$homePlayers[0]->id]['weighted_points'], 0.00001);
        $this->assertEqualsWithDelta(2.025, $rows[$homePlayers[1]->id]['weighted_points'], 0.00001);
        $this->assertEqualsWithDelta(0.3375, $rows[$awayPlayers[0]->id]['weighted_points'], 0.00001);
        $this->assertEqualsWithDelta(1.0125, $rows[$awayPlayers[1]->id]['weighted_points'], 0.00001);
    }

    public function test_exact_ties_round_up_for_display_without_changing_internal_values_or_order(): void
    {
        $championship = Championship::factory()->publiclyVisible()->create([
            'season_id' => Season::factory()->publiclyVisible()->create()->id,
            'type' => 'doubles',
        ]);
        $category = Category::factory()->publiclyVisible()->create(['championship_id' => $championship->id, 'level' => 3]);
        $round = $this->createLeagueRound($category);
        $teams = [];
        foreach (['A', 'B', 'C', 'D'] as $name) {
            [$entry, $players] = $this->createTeamEntryWithPlayers($category, $name);
            foreach (['front', 'back'] as $index => $role) {
                $players[$index]->update(['nickname' => $name.' '.$role, 'birth_date' => '1990-01-01']);
            }
            $teams[$name] = $entry;
        }
        // A beats B twice in five matches and C beats D three times in ten: always 3-0 in base points.
        foreach ([['A', 'B', 2, 5], ['C', 'D', 3, 10]] as [$home, $away, $wins, $played]) {
            for ($match = 0; $match < $played; $match++) {
                $this->createValidatedMatch($round, $teams[$home], $teams[$away], $match < $wins ? 12 : 6, $match < $wins ? 6 : 12);
            }
        }

        $internal = app(BuildChampionshipRankingService::class)->build($championship)->pluck('weighted_points', 'name');
        // Unrounded sums, exact values: 1.725 and 7.7625.
        $this->assertSame((3 * 1.15) * 0.25 + (3 * 1.15) * 0.25, $internal['A front']);
        $this->assertLessThan(1.725, $internal['A front']);
        $this->assertEqualsWithDelta(7.7625, $internal['C back'], 1e-9);

        $order = ['D back', 'B back', 'C back', 'D front', 'A back', 'B front', 'C front', 'A front'];
        $weighted = [18.11, 7.76, 7.76, 6.04, 5.18, 2.59, 2.59, 1.73];
        $season = '/api/v1/seasons/'.$championship->season_id.'/ranking';
        foreach (['/api/v1/championships/'.$championship->id.'/ranking', $season] as $url) {
            $rows = $this->getJson($url)->assertOk()->json('data');
            $this->assertSame($order, array_column($rows, 'public_display_name'));
            $this->assertSame(range(1, 8), array_column($rows, 'position'));
            $this->assertSame($weighted, array_column($rows, 'weighted_points'));
        }

        $allTime = collect($this->getJson('/api/v1/rankings/all-time')->assertOk()->json('data'))->keyBy('public_display_name');
        $this->assertSame([1, 7.76, 0.7763, 30], [
            $allTime['D back']['position'], $allTime['C back']['weighted_points'],
            $allTime['C back']['weighted_points_per_match'], $allTime['C back']['win_rate'],
        ]);
        $this->assertSame([1.73, 0.345, 40], [
            $allTime['A front']['weighted_points'], $allTime['A front']['weighted_points_per_match'], $allTime['A front']['win_rate'],
        ]);

        $this->actingAs(User::factory()->admin()->create(['active' => true]));
        $this->get('/admin/championships/'.$championship->id)->assertOk()
            ->assertSeeInOrder(['A front', '<td>1,50</td>', '<td>1,73</td>'], false);
        $this->get('/admin/seasons/'.$championship->season_id)->assertOk()
            ->assertSeeInOrder(['A front', '<td>1,50</td>', '<td>1,73</td>'], false);
        $this->get(route('admin.rankings.history'))->assertOk()
            ->assertSeeInOrder(['C back', '<td>30,00%</td>', '<td>6,75</td>', '<td>7,76</td>', '<td>0,78</td>'], false)
            ->assertSeeInOrder(['A front', '<td>40,00%</td>', '<td>1,50</td>', '<td>1,73</td>', '<td>0,35</td>'], false);
    }

    public function test_championship_ranking_accumulates_matches_by_id_so_float_ties_are_stable(): void
    {
        $championship = Championship::factory()->create(['type' => 'singles']);
        $players = collect(['Alba', 'Berta', 'Rival'])
            ->mapWithKeys(fn (string $name): array => [$name => Player::factory()->create(['nickname' => $name])]);
        $multipliers = [1 => 1.60, 3 => 1.15];
        $rounds = [];
        $entries = [];
        foreach (array_keys($multipliers) as $level) {
            $category = Category::factory()->create(['championship_id' => $championship->id, 'level' => $level]);
            $rounds[$level] = $this->createLeagueRound($category);
            foreach ($players as $name => $player) {
                $entries[$level][$name] = CategoryEntry::factory()->playerEntry()
                    ->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
            }
        }

        // Both players win the same three matches, created in opposite order and interleaved between categories.
        $matches = [
            ['Alba', 1, 0, 3], ['Berta', 1, 8, 2],
            ['Alba', 3, 0, 3], ['Berta', 3, 0, 3],
            ['Alba', 1, 8, 2], ['Berta', 1, 0, 3],
        ];
        $expectedIds = [];
        $points = ['Alba' => 0.0, 'Berta' => 0.0];
        foreach ($matches as [$name, $level, $rivalScore, $basePoints]) {
            $expectedIds[] = $this->createValidatedMatch(
                $rounds[$level], $entries[$level][$name], $entries[$level]['Rival'], 10, $rivalScore
            )->id;
            $points[$name] += $basePoints * $multipliers[$level];
        }
        // Equal in exact arithmetic; by ID, the rounding places Berta first. In a tie, the name would place Alba.
        $this->assertEqualsWithDelta($points['Alba'], $points['Berta'], 1e-9);
        $this->assertGreaterThan($points['Alba'], $points['Berta']);

        $retrieved = [];
        GameMatch::retrieved(function (GameMatch $match) use (&$retrieved): void {
            $retrieved[] = $match->id;
        });
        DB::enableQueryLog();
        $ranking = app(BuildChampionshipRankingService::class)->build($championship);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame($expectedIds, $retrieved);
        $this->assertSame(['Berta', 'Alba', 'Rival'], $ranking->pluck('name')->all());
        $this->assertSame([$points['Berta'], $points['Alba']], $ranking->take(2)->pluck('weighted_points')->all());
        // The retrieval order above may match by chance under another plan: the query must request it.
        $matchQueries = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select * from `game_matches`')));
        $this->assertCount(1, $matchQueries);
        $this->assertStringEndsWith('order by `game_matches`.`id` asc', $matchQueries[0]);
    }

    public function test_my_panel_ranking_keeps_its_private_contract(): void
    {
        [$category, $round, $entries, $players] = $this->createSinglesCategory(['Mi jugador', 'Rival']);
        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 8);
        $cupRound = Round::factory()->create([
            'category_id' => $category->id,
            'type' => 'cup',
            'phase' => 'cup',
            'stage' => 'final',
        ]);
        $this->createValidatedMatch($cupRound, $entries[1], $entries[0], 10, 0);
        Sanctum::actingAs($players[0]->user);

        $this->getJson('/api/v1/me/rankings')
            ->assertOk()
            ->assertJsonPath('data.0.category.id', $category->id)
            ->assertJsonPath('data.0.entry_type', 'player')
            ->assertJsonPath('data.0.entry_name', 'Mi jugador')
            ->assertJsonPath('data.0.position', 1)
            ->assertJsonPath('data.0.played', 1)
            ->assertJsonPath('data.0.wins', 1)
            ->assertJsonPath('data.0.losses', 0)
            ->assertJsonPath('data.0.points', 2)
            ->assertJsonPath('data.0.games_for', 10)
            ->assertJsonPath('data.0.games_against', 8)
            ->assertJsonPath('data.0.games_diff', 2)
            ->assertJsonMissingPath('data.0.entry');

        Sanctum::actingAs($players[1]->user);

        $this->getJson('/api/v1/me/rankings')
            ->assertOk()
            ->assertJsonPath('data.0.position', 2)
            ->assertJsonPath('data.0.played', 1)
            ->assertJsonPath('data.0.wins', 0)
            ->assertJsonPath('data.0.losses', 1)
            ->assertJsonPath('data.0.points', 1)
            ->assertJsonPath('data.0.games_for', 8)
            ->assertJsonPath('data.0.games_against', 10)
            ->assertJsonPath('data.0.games_diff', -2);
    }

    #[DataProvider('withdrawnRankingParticipants')]
    public function test_withdrawal_excludes_the_whole_match_only_from_competitive_rankings(string $type, bool $withdrawnHome, int $loserScore): void
    {
        $f = $this->writerFixture($type);
        $target = $type === 'doubles' ? 12 : 10;
        $home = $withdrawnHome ? 0 : 1;
        $away = $withdrawnHome ? 1 : 0;
        $f['match']->update(['home_entry_id' => $f['entries'][$home]->id, 'away_entry_id' => $f['entries'][$away]->id]);
        $this->createValidatedMatch($f['match']->round, $f['entries'][1], $f['entries'][2], $target, 8);
        $expectedCategory = $this->rankingValues($this->categoryRanking($f['category'])
            ->reject(fn (array $row): bool => $row['entry_id'] === $f['entries'][0]->id)
            ->values()->map(function (array $row, int $index): array {
                $row['position'] = $index + 1;

                return $row;
            }));
        $expectedChampionship = $this->rankingValues(app(BuildChampionshipRankingService::class)->build($f['category']->championship));

        LegacyResultFlow::report($f['match'], $f['players'][$home]->user, $target, $loserScore);
        LegacyResultFlow::report($f['match'], $f['players'][$away]->user, $target, $loserScore);
        $genuineResult = $f['match']->fresh()->getRawOriginal();
        $season = $this->rankingValues(app(BuildSeasonRankingService::class)->build($f['category']->championship->season));
        $allTime = $this->rankingValues(app(BuildAllTimeRankingService::class)->build());

        $this->withdraw($this->withdrawalPayload($f));
        $beforeReads = $this->writerSnapshot();

        $this->assertSame($expectedCategory, $this->rankingValues($this->categoryRanking($f['category'])));
        $this->assertSame($expectedChampionship, $this->rankingValues(app(BuildChampionshipRankingService::class)->build($f['category']->championship)));
        $this->assertSame($season, $this->rankingValues(app(BuildSeasonRankingService::class)->build($f['category']->championship->season)));
        $this->assertSame($allTime, $this->rankingValues(app(BuildAllTimeRankingService::class)->build()));
        $this->assertSame($genuineResult, $f['match']->fresh()->getRawOriginal());
        $this->assertSame($beforeReads, $this->writerSnapshot());
        $this->assertSame(2, $f['match']->resultReports()->count());
    }

    public static function withdrawnRankingParticipants(): array
    {
        $cases = [];
        foreach (['singles', 'doubles'] as $type) {
            foreach ([true, false] as $home) {
                foreach ([7, 8] as $score) {
                    $cases[$type.' '.($home ? 'home' : 'away').' loser '.$score] = [$type, $home, $score];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('inconsistentRankingWithdrawals')]
    public function test_inconsistent_withdrawal_is_excluded_without_repairing_history(string $type, bool $withdrawnHome, string $inconsistency): void
    {
        $f = $this->writerFixture($type);
        if (! $withdrawnHome) {
            $f['match']->update(['home_entry_id' => $f['entries'][1]->id, 'away_entry_id' => $f['entries'][0]->id]);
        }
        $target = $type === 'doubles' ? 12 : 10;
        $home = $withdrawnHome ? 0 : 1;
        $away = $withdrawnHome ? 1 : 0;
        LegacyResultFlow::report($f['match'], $f['players'][$home]->user, $target, 8);
        LegacyResultFlow::report($f['match'], $f['players'][$away]->user, $target, 8);
        $season = $this->rankingValues(app(BuildSeasonRankingService::class)->build($f['category']->championship->season));
        $allTime = $this->rankingValues(app(BuildAllTimeRankingService::class)->build());
        $this->withdraw($this->withdrawalPayload($f));
        if ($inconsistency === 'record_only') {
            $f['entries'][0]->update(['status' => 'approved']);
        } else {
            // Deliberately break the live projection in the synthetic database,
            // bypassing the application route that protects this evidence.
            $withdrawalId = $f['entries'][0]->withdrawal()->sole()->id;
            DB::table('category_entry_withdrawal_observations')->where('withdrawal_id', $withdrawalId)->delete();
            DB::table('category_entry_withdrawal_confirmation_versions')->where('withdrawal_id', $withdrawalId)->delete();
            $f['entries'][0]->withdrawal()->delete();
        }
        $before = $this->writerSnapshot();

        $categoryRows = $this->categoryRanking($f['category']);
        $this->assertFalse($categoryRows->contains('entry_id', $f['entries'][0]->id));
        $this->assertCount(3, $categoryRows);
        foreach (['played', 'wins', 'losses', 'points', 'games_for', 'games_against', 'games_diff'] as $field) {
            $this->assertSame(0, $categoryRows->sum($field));
        }
        $this->assertTrue(app(BuildChampionshipRankingService::class)->build($f['category']->championship)->isEmpty());
        $this->assertSame($season, $this->rankingValues(app(BuildSeasonRankingService::class)->build($f['category']->championship->season)));
        $this->assertSame($allTime, $this->rankingValues(app(BuildAllTimeRankingService::class)->build()));
        $this->assertSame($before, $this->writerSnapshot());
    }

    public static function inconsistentRankingWithdrawals(): array
    {
        $cases = [];
        foreach (['singles', 'doubles'] as $type) {
            foreach ([true, false] as $home) {
                foreach (['record_only', 'status_only'] as $inconsistency) {
                    $cases[$type.' '.($home ? 'home' : 'away').' '.$inconsistency] = [$type, $home, $inconsistency];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('cancelledRankingFixtures')]
    public function test_withdrawal_cancelled_and_explicitly_annulled_fixtures_never_contribute(string $type, bool $legacy): void
    {
        $f = $this->writerFixture($type);
        if ($legacy) {
            $target = $type === 'doubles' ? 12 : 10;
            LegacyResultFlow::report($f['match'], $f['players'][0]->user, $target, 0);
            LegacyResultFlow::report($f['match'], $f['players'][1]->user, $target, 0);
        }
        $this->withdraw($this->withdrawalPayload($f, $legacy ? [$f['match']->id] : []));
        $before = $this->writerSnapshot();

        $categoryRows = $this->categoryRanking($f['category']);
        $this->assertCount(3, $categoryRows);
        foreach (['played', 'wins', 'losses', 'points', 'games_for', 'games_against', 'games_diff'] as $field) {
            $this->assertSame(0, $categoryRows->sum($field));
        }
        $this->assertTrue(app(BuildChampionshipRankingService::class)->build($f['category']->championship)->isEmpty());
        $this->assertTrue(app(BuildSeasonRankingService::class)->build($f['category']->championship->season)->isEmpty());
        $this->assertTrue(app(BuildAllTimeRankingService::class)->build()->isEmpty());
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame($legacy ? 'legacy_annulled' : 'not_played', $f['entries'][0]->withdrawal->matches->sole()->action);
    }

    public static function cancelledRankingFixtures(): array
    {
        return [['singles', false], ['singles', true], ['doubles', false], ['doubles', true]];
    }

    public function test_withdrawal_filter_preserves_other_entry_status_rules(): void
    {
        foreach (['pending', 'rejected'] as $status) {
            [$category, $round, $entries] = $this->createSinglesCategory(['No aprobada '.$status, 'Aprobada '.$status]);
            $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 8);
            $entries[0]->update(['status' => $status]);

            $categoryRows = $this->categoryRanking($category);
            $this->assertSame([$entries[1]->id], $categoryRows->pluck('entry_id')->all());
            $this->assertSame(0, $categoryRows->sole()['played']);
            $championshipRows = app(BuildChampionshipRankingService::class)->build($category->championship);
            $this->assertCount(2, $championshipRows);
            $this->assertSame(2, $championshipRows->sum('played'));
            $this->assertSame(3.0, $championshipRows->sum('raw_points'));
        }
    }

    #[DataProvider('rankingLevelMultipliers')]
    public function test_unrelated_doubles_keep_fallback_weights_and_level_multipliers_after_withdrawal(int $level, float $multiplier): void
    {
        $f = $this->writerFixture('doubles', withMatch: false);
        $f['category']->update(['level' => $level]);
        $this->withdraw($this->withdrawalPayload($f));
        // Legacy nullable roles retain the established 0.50 contribution.
        DB::table('team_members')->whereIn('team_id', [$f['entries'][2]->team_id, $f['entries'][3]->team_id])
            ->update(['role_in_team' => null]);
        $this->createValidatedMatch($this->createLeagueRound($f['category']), $f['entries'][2], $f['entries'][3], 12, 8);

        $rankings = [
            app(BuildChampionshipRankingService::class)->build($f['category']->championship),
            app(BuildSeasonRankingService::class)->build($f['category']->championship->season),
            app(BuildAllTimeRankingService::class)->build(),
        ];
        foreach ($rankings as $ranking) {
            $this->assertCount(4, $ranking);
            foreach ($ranking as $row) {
                $won = $row['wins'] === 1;
                $raw = $won ? 1.0 : 0.5;
                $this->assertSame(1, $row['played']);
                $this->assertSame($won ? 0 : 1, $row['losses']);
                $this->assertSame($raw, $row['raw_points']);
                $this->assertEqualsWithDelta($raw * $multiplier, $row['weighted_points'], 0.00001);
                $this->assertSame($won ? 6.0 : 4.0, $row['games_for']);
                $this->assertSame($won ? 4.0 : 6.0, $row['games_against']);
            }
        }
    }

    public static function rankingLevelMultipliers(): array
    {
        return [[1, 1.60], [2, 1.35], [3, 1.15], [4, 1.00]];
    }

    public function test_championship_consumers_keep_contracts_and_unrelated_rankings_after_withdrawal(): void
    {
        [$category, $round, $entries, $players] = $this->createSinglesCategory(['Retirada', 'Rival', 'Activa'], public: true);
        $this->createValidatedMatch($round, $entries[0], $entries[1], 10, 8);
        $this->createValidatedMatch($round, $entries[1], $entries[2], 10, 7);
        $unrelatedCategory = Category::factory()->publiclyVisible()->create(['championship_id' => $category->championship_id]);
        $unrelatedEntries = CategoryEntry::factory()->playerEntry()->count(2)->create(['category_id' => $unrelatedCategory->id, 'status' => 'approved']);
        $this->createValidatedMatch($this->createLeagueRound($unrelatedCategory), $unrelatedEntries[0], $unrelatedEntries[1], 10, 8);
        [$otherCategory, $otherRound, $otherEntries] = $this->createSinglesCategory(['Otra A', 'Otra B'], public: true);
        $this->createValidatedMatch($otherRound, $otherEntries[0], $otherEntries[1], 10, 8);
        $unrelatedRanking = $this->rankingValues($this->categoryRanking($unrelatedCategory));
        $otherRanking = $this->rankingValues(app(BuildChampionshipRankingService::class)->build($otherCategory->championship));
        // Deliberately inconsistent evidence: the read policy must also cover it.
        $entries[0]->withdrawal()->create([
            'actor_user_id' => User::factory()->admin()->create(['active' => true])->id,
            'reason' => 'Retirada con estado incoherente',
            'confirmed_digest' => str_repeat('a', 64),
            'withdrawn_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/championships/'.$category->championship_id.'/ranking')
            ->assertOk()->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.public_display_name', 'Rival')
            ->assertJsonPath('data.0.raw_points', 3)
            ->assertJsonPath('data.0.weighted_points', 4.05)
            ->assertJsonPath('data.0.games_for', 10)
            ->assertJsonPath('data.0.games_against', 7);
        $this->assertSame(['message', 'data'], array_keys($response->json()));
        foreach ($response->json('data') as $row) {
            $this->assertSame([
                'position', 'public_display_name', 'played', 'wins', 'losses', 'raw_points', 'weighted_points',
                'games_for', 'games_against', 'games_diff', 'categories_played_count', 'categories_played_list',
            ], array_keys($row));
            $this->assertSame(1, $row['played']);
        }
        $this->assertSame([1, 2, 3, 4], array_column($response->json('data'), 'position'));
        $this->assertNotContains('Retirada', array_column($response->json('data'), 'public_display_name'));
        $this->getJson('/api/v1/categories/'.$category->id.'/standings')->assertOk()->assertJsonCount(2, 'data');
        Sanctum::actingAs($players[0]->user);
        $this->getJson('/api/v1/me/rankings')->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($players[1]->user);
        $this->getJson('/api/v1/me/rankings')->assertOk()->assertJsonPath('data.0.played', 1)->assertJsonPath('data.0.points', 3);

        $expected = $this->rankingValues(app(BuildChampionshipRankingService::class)->build($category->championship));
        $this->actingAs(User::factory()->admin()->create(['active' => true]))
            ->get('/admin/championships/'.$category->championship_id)
            ->assertOk()->assertViewHas('championshipRanking', fn ($ranking): bool => $this->rankingValues($ranking) === $expected);
        $this->assertSame($unrelatedRanking, $this->rankingValues($this->categoryRanking($unrelatedCategory)));
        $this->assertSame($otherRanking, $this->rankingValues(app(BuildChampionshipRankingService::class)->build($otherCategory->championship)));
    }

    private function rankingValues(Collection $ranking): array
    {
        return $ranking->map(function (array $row): array {
            unset($row['entry'], $row['player']);

            return $row;
        })->all();
    }

    /**
     * @return array{Category, array<int, Player>}
     */
    private function createValidatedCupRankingScenario(): array
    {
        [$category, , $entries, $players] = $this->createSinglesCategory(['Copa A', 'Copa B']);
        $cupRound = Round::factory()->create([
            'category_id' => $category->id,
            'type' => 'cup',
            'phase' => 'cup',
            'stage' => 'final',
        ]);

        $this->createValidatedMatch($cupRound, $entries[0], $entries[1], 8, 10);

        return [$category, $players];
    }

    private function assertCupMatchRankingContribution($rows, array $players): void
    {
        $this->assertSame(1, $rows[$players[0]->id]['played']);
        $this->assertSame(0, $rows[$players[0]->id]['wins']);
        $this->assertSame(1, $rows[$players[0]->id]['losses']);
        $this->assertSame(1.0, $rows[$players[0]->id]['raw_points']);
        $this->assertSame(8.0, $rows[$players[0]->id]['games_for']);
        $this->assertSame(10.0, $rows[$players[0]->id]['games_against']);
        $this->assertSame(-2.0, $rows[$players[0]->id]['games_diff']);
        $this->assertEqualsWithDelta(1.35, $rows[$players[0]->id]['weighted_points'], 0.00001);

        $this->assertSame(1, $rows[$players[1]->id]['played']);
        $this->assertSame(1, $rows[$players[1]->id]['wins']);
        $this->assertSame(0, $rows[$players[1]->id]['losses']);
        $this->assertSame(2.0, $rows[$players[1]->id]['raw_points']);
        $this->assertSame(10.0, $rows[$players[1]->id]['games_for']);
        $this->assertSame(8.0, $rows[$players[1]->id]['games_against']);
        $this->assertSame(2.0, $rows[$players[1]->id]['games_diff']);
        $this->assertEqualsWithDelta(2.70, $rows[$players[1]->id]['weighted_points'], 0.00001);
    }

    /**
     * @return array{Category, Round, array<int, CategoryEntry>, array<int, Player>}
     */
    private function createSinglesCategory(array $nicknames, bool $public = false): array
    {
        $seasonFactory = $public
            ? Season::factory()->publiclyVisible()
            : Season::factory()->privatelyVisible();
        $season = $seasonFactory->create();
        $championshipFactory = $public
            ? Championship::factory()->publiclyVisible()
            : Championship::factory()->privatelyVisible();
        $championship = $championshipFactory->create([
            'season_id' => $season->id,
            'type' => 'singles',
        ]);
        $categoryFactory = $public
            ? Category::factory()->publiclyVisible()
            : Category::factory()->privatelyVisible();
        $category = $categoryFactory->create([
            'championship_id' => $championship->id,
            'level' => 2,
        ]);
        $round = $this->createLeagueRound($category);
        $entries = [];
        $players = [];

        foreach ($nicknames as $nickname) {
            $player = Player::factory()->create([
                'nickname' => $nickname,
                'birth_date' => '1990-01-01',
            ]);
            $entry = CategoryEntry::query()->create([
                'category_id' => $category->id,
                'entry_type' => 'player',
                'player_id' => $player->id,
                'team_id' => null,
                'status' => 'approved',
            ]);

            $players[] = $player;
            $entries[] = $entry;
        }

        return [$category, $round, $entries, $players];
    }

    private function createLeagueRound(Category $category): Round
    {
        return Round::factory()->create([
            'category_id' => $category->id,
            'type' => 'league',
            'phase' => 'league',
            'stage' => 'matchday',
        ]);
    }

    private function createTeamEntry(Category $category, string $name): CategoryEntry
    {
        return $this->createTeamEntryWithPlayers($category, $name)[0];
    }

    /**
     * @return array{CategoryEntry, array<int, Player>}
     */
    private function createTeamEntryWithPlayers(Category $category, string $name): array
    {
        $team = Team::factory()->create([
            'category_id' => $category->id,
            'name' => $name,
        ]);
        $players = Player::factory()->count(2)->create()->values();

        $team->players()->attach($players[0]->id, ['role_in_team' => 'front']);
        $team->players()->attach($players[1]->id, ['role_in_team' => 'back']);

        $entry = CategoryEntry::query()->create([
            'category_id' => $category->id,
            'entry_type' => 'team',
            'player_id' => null,
            'team_id' => $team->id,
            'status' => 'approved',
        ]);

        return [$entry, $players->all()];
    }

    private function createValidatedMatch(
        Round $round,
        CategoryEntry $homeEntry,
        CategoryEntry $awayEntry,
        int $homeScore,
        int $awayScore
    ): GameMatch {
        return GameMatch::factory()->create([
            'round_id' => $round->id,
            'venue_id' => null,
            'home_entry_id' => $homeEntry->id,
            'away_entry_id' => $awayEntry->id,
            'status' => 'validated',
            'home_score' => $homeScore,
            'away_score' => $awayScore,
        ]);
    }

    private function categoryRanking(Category $category)
    {
        return app(BuildCategoryRankingService::class)->build($category);
    }
}
