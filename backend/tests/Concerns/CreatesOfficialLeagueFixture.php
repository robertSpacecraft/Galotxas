<?php

namespace Tests\Concerns;

use App\Models\Category;
use App\Models\CategoryEntry;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\Round;
use App\Models\Team;
use App\Models\User;
use App\Models\Venue;
use App\Services\EvaluateLegacyLeagueOfficializationReadinessService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchResultService;
use App\Services\OfficialResultActorSnapshotService;
use App\Services\OfficialResultIdentitySnapshotService;
use App\Services\OfficialResultSourceDigestService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\Support\AdministrativeMatchPrecondition;

trait CreatesOfficialLeagueFixture
{
    /**
     * @return array{
     *     category: Category,
     *     entries: Collection<int, CategoryEntry>,
     *     players: Collection<int, Player>,
     *     rounds: Collection<int, Round>,
     *     matches: Collection<int, GameMatch>
     * }
     */
    protected function createReadySinglesLeague(
        int $entryCount = 3,
        bool $legacyRounds = false,
        bool $instrumented = false,
        bool $completed = true,
    ): array {
        $championship = Championship::factory()->create(['type' => 'singles']);
        $category = Category::factory()->create(['championship_id' => $championship->id]);
        $players = collect();
        $entries = collect();

        for ($index = 0; $index < $entryCount; $index++) {
            $user = User::factory()->create([
                'name' => 'Jugador '.($index + 1),
                'lastname' => 'Apellido '.($index + 1),
            ]);
            $player = Player::factory()->create([
                'user_id' => $user->id,
                'nickname' => 'Alias '.$category->id.'-'.($index + 1),
                'birth_date' => '1990-01-01',
                'active' => true,
            ]);
            $players->push($player);
            $entries->push(CategoryEntry::factory()->playerEntry()->create([
                'category_id' => $category->id,
                'player_id' => $player->id,
                'status' => 'approved',
            ]));
        }

        [$rounds, $matches] = $instrumented
            ? $this->generateOfficialLeagueCalendar($category, 10, $completed)
            : ($completed ? $this->createRoundRobin($category, $entries, 10, $legacyRounds) : [collect(), collect()]);

        return compact('category', 'entries', 'players', 'rounds', 'matches');
    }

    /**
     * @return array{
     *     category: Category,
     *     entries: Collection<int, CategoryEntry>,
     *     teams: Collection<int, Team>,
     *     players: Collection<int, Player>,
     *     rounds: Collection<int, Round>,
     *     matches: Collection<int, GameMatch>
     * }
     */
    protected function createReadyDoublesLeague(int $entryCount = 3, bool $instrumented = false): array
    {
        $championship = Championship::factory()->create(['type' => 'doubles']);
        $category = Category::factory()->create(['championship_id' => $championship->id]);
        $entries = collect();
        $teams = collect();
        $players = collect();

        for ($index = 0; $index < $entryCount; $index++) {
            $team = Team::factory()->create([
                'category_id' => $category->id,
                'name' => 'Equipo '.($index + 1),
            ]);
            $front = Player::factory()->create([
                'nickname' => 'Delante '.$category->id.'-'.($index + 1),
                'birth_date' => '1990-01-01',
                'active' => true,
            ]);
            $back = Player::factory()->create([
                'nickname' => 'Zaguero '.$category->id.'-'.($index + 1),
                'birth_date' => '1990-01-01',
                'active' => true,
            ]);
            $team->players()->attach($front->id, ['role_in_team' => 'front']);
            $team->players()->attach($back->id, ['role_in_team' => 'back']);

            $teams->push($team);
            $players->push($front, $back);
            $entries->push(CategoryEntry::factory()->teamEntry()->create([
                'category_id' => $category->id,
                'team_id' => $team->id,
                'status' => 'approved',
            ]));
        }

        [$rounds, $matches] = $instrumented
            ? $this->generateOfficialLeagueCalendar($category, 12, true)
            : $this->createRoundRobin($category, $entries, 12);

        return compact('category', 'entries', 'teams', 'players', 'rounds', 'matches');
    }

    /** New fixtures record the real D07 calendar and result revisions. */
    protected function generateOfficialLeagueCalendar(Category $category, int $target, bool $completed): array
    {
        $category->update(['age_group' => 'open', 'gender' => 'female', 'level' => 2]);
        $category->championship->update(['start_date' => '2027-07-02', 'end_date' => '2027-09-10']);
        foreach ([2, 3] as $court) {
            if (! Venue::query()->where('court_number', $court)->exists()) {
                Venue::factory()->create(['court_number' => $court]);
            }
        }
        $actor = $this->createActiveAdmin();
        app(GenerateLeagueScheduleService::class)->generate($category->championship, $actor);
        $rounds = Round::query()->where('category_id', $category->id)->where('type', 'league')->orderBy('id')->get();
        $matches = GameMatch::query()->whereIn('round_id', $rounds->modelKeys())->orderBy('id')->get();
        if ($completed) {
            foreach ($matches as $index => $match) {
                $homeWins = $match->home_entry_id < $match->away_entry_id;
                $loser = ($index % 6) + 2;
                app(MatchResultService::class)->updateFromAdmin($match, $category->id,
                    CarbonImmutable::parse($match->scheduled_date), $match->venue_id, 'validated',
                    $homeWins ? $target : $loser, $homeWins ? $loser : $target, $actor,
                    AdministrativeMatchPrecondition::for($match));
            }
            $matches = $matches->map(fn (GameMatch $match) => $match->fresh());
        }

        return [$rounds, $matches];
    }

    /** Seed the pre-B3 shape for compatibility tests that own a historical v1 source. */
    protected function seedHistoricalLeagueResult(Category $category, User $actor, int $version = 1): CategoryOfficialResult
    {
        $readiness = app(EvaluateLegacyLeagueOfficializationReadinessService::class)->evaluate($category);
        $this->assertTrue($readiness->isReady(), json_encode($readiness->safeIssues()));
        $source = $readiness->source;
        $now = CarbonImmutable::now();
        $result = CategoryOfficialResult::query()->create([
            'category_id' => $category->id, 'competition_part' => 'league', 'version' => $version, 'status' => 'official',
            'officialized_at' => $now, 'officialized_by_user_id' => $actor->id,
            'officialized_by_name_snapshot' => app(OfficialResultActorSnapshotService::class)->snapshot($actor),
            'source_digest' => app(OfficialResultSourceDigestService::class)->leagueDigest($source),
        ]);
        $entries = $source->entryModels->load(['player.user', 'player.publicIdentityAuthorizations', 'team'])->keyBy('id');
        $entrySources = array_column($source->entries, null, 'source_entry_id');
        foreach ($source->ranking as $row) {
            $id = $row['source_entry_id'];
            $identity = app(OfficialResultIdentitySnapshotService::class)->snapshot($entries->get($id), $now);
            $result->leagueRows()->create($row + array_intersect_key($entrySources[$id], array_flip([
                'entry_type', 'source_player_id', 'source_team_id',
            ])) + [
                'identity_projection' => $identity->projection->value, 'display_name_snapshot' => $identity->displayName,
                'public_display_name' => $identity->publicDisplayName, 'public_anonymized_at' => null,
            ]);
        }
        $result->matchSnapshots()->createMany($source->matches);

        return $result->refresh();
    }

    protected function createActiveAdmin(array $attributes = []): User
    {
        return User::factory()->admin()->create(array_merge([
            'name' => '  Ada  ',
            'lastname' => '  Administradora  ',
            'active' => true,
        ], $attributes));
    }

    /**
     * @param  Collection<int, CategoryEntry>  $entries
     * @return array{Collection<int, Round>, Collection<int, GameMatch>}
     */
    private function createRoundRobin(
        Category $category,
        Collection $entries,
        int $targetScore,
        bool $legacyRounds = false,
    ): array {
        $slots = $entries->values()->all();
        if (count($slots) % 2 !== 0) {
            $slots[] = null;
        }

        $roundCount = count($slots) - 1;
        $half = intdiv(count($slots), 2);
        $rounds = collect();
        $matches = collect();
        $lossScore = 2;

        for ($roundIndex = 0; $roundIndex < $roundCount; $roundIndex++) {
            $round = Round::factory()->create([
                'category_id' => $category->id,
                'name' => 'Jornada '.($roundIndex + 1),
                'order' => $roundIndex + 1,
                'type' => 'league',
                'phase' => $legacyRounds ? null : 'league',
                'stage' => $legacyRounds ? null : 'matchday',
            ]);
            $rounds->push($round);

            for ($pairIndex = 0; $pairIndex < $half; $pairIndex++) {
                $home = $slots[$pairIndex];
                $away = $slots[count($slots) - 1 - $pairIndex];

                if ($home === null || $away === null) {
                    continue;
                }

                $homeWins = $home->id < $away->id;
                $homeScore = $homeWins ? $targetScore : $lossScore;
                $awayScore = $homeWins ? $lossScore : $targetScore;
                $matches->push(GameMatch::factory()->create([
                    'round_id' => $round->id,
                    'home_entry_id' => $home->id,
                    'away_entry_id' => $away->id,
                    'status' => 'validated',
                    'home_score' => $homeScore,
                    'away_score' => $awayScore,
                    'winner_entry_id' => $homeWins ? $home->id : $away->id,
                ]));
                $lossScore++;
            }

            $fixed = array_shift($slots);
            $last = array_pop($slots);
            array_unshift($slots, $fixed);
            array_splice($slots, 1, 0, [$last]);
        }

        return [$rounds, $matches];
    }
}
