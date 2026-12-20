<?php

namespace Tests\Feature;

use App\Exceptions\OfficialResultMutationBlockedException;
use App\Models\Category;
use App\Models\CategoryRegistration;
use App\Models\GameMatch;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\GenerateCupService;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchResultService;
use App\Services\Ranking\BuildAllTimeRankingService;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\Ranking\BuildChampionshipRankingService;
use App\Services\Ranking\BuildSeasonRankingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\TestCase;

/**
 * G0.3-B5: one synthetic championship crosses B1 -> B3 -> B4.1 -> B4.2 -> B4.3.
 * Each block owns its focal coverage; this case proves the chain composes.
 */
final class CompetitiveWithdrawalJourneyTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_league_withdrawal_official_v2_and_cup_with_renunciation_and_withdrawal_preserve_history(): void
    {
        $league = $this->createReadySinglesLeague(6, instrumented: true, completed: false);
        $category = $league['category'];
        $entries = $league['entries']->values();
        $admin = $this->createActiveAdmin();
        $retired = $entries[0]->id;
        foreach ($league['players'] as $player) {
            CategoryRegistration::factory()->create(['category_id' => $category->id, 'player_id' => $player->id, 'status' => 'approved']);
        }

        // B1/B3: the strongest entry wins one genuine match and then withdraws.
        $genuine = GameMatch::query()->whereIn('id', $league['matches']->modelKeys())
            ->where(fn ($query) => $query->where('home_entry_id', $retired)->orWhere('away_entry_id', $retired))
            ->orderBy('id')->firstOrFail();
        $this->validateLeagueMatch($category, $genuine, $admin);
        foreach ($this->scheduledLeagueMatches($league) as $match) {
            if (! in_array($retired, [$match->home_entry_id, $match->away_entry_id], true)) {
                $this->validateLeagueMatch($category, $match, $admin);
            }
        }
        $genuineRow = $genuine->fresh()->getRawOriginal();
        $broad = fn (): array => [
            app(BuildSeasonRankingService::class)->build($category->championship->season)->toJson(JSON_THROW_ON_ERROR),
            app(BuildAllTimeRankingService::class)->build()->toJson(JSON_THROW_ON_ERROR),
        ];
        $broadBefore = $broad();

        $withdrawals = app(CategoryEntryWithdrawalService::class);
        $preview = $withdrawals->preview($category->id, $retired);
        $notPlayed = array_column($preview['proposed_not_played'], 'id');
        $this->assertCount(4, $notPlayed);
        $this->assertNotContains($genuine->id, $notPlayed);
        $withdrawals->confirm($category->id, $retired, $admin, 'Lesión de larga duración', $preview['digest'],
            true, $notPlayed, attestPastOrUndatedNotPlayed: true);
        $withdrawalRows = $this->withdrawalEvidence();

        $this->assertSame($genuineRow, $genuine->fresh()->getRawOriginal());
        $this->assertSame($broadBefore, $broad(), 'Temporada y general conservan el resultado genuino.');
        $categoryRanking = app(BuildCategoryRankingService::class)->build($category);
        $eligible = $entries->slice(1)->pluck('id')->all();
        $this->assertSame($eligible, $categoryRanking->pluck('entry_id')->all());
        $this->assertSame([4, 4, 4, 4, 4], $categoryRanking->pluck('played')->all());
        $this->assertNotContains($league['players'][0]->id, app(BuildChampionshipRankingService::class)
            ->build($category->championship)->pluck('player_id')->all());

        // B3: Blade issues League v2 with the withdrawn entry as a non-eligible participant.
        $this->actingAs($admin);
        $this->post(route('admin.categories.official-results.league.officialize', $category))->assertSessionHas('success');
        $leagueResult = $category->officialResults()->league()->official()->sole();
        $leagueVerifier = app(VerifyLeagueOfficialResult::class);
        $leagueEvidence = $leagueVerifier->verify($leagueResult->id, LeagueOfficialSourceV2::SCHEMA);
        $participants = array_column($leagueEvidence['payload']['participants'], 'eligible', 'id');
        $this->assertFalse($participants[$retired]);
        $this->assertSame($eligible, array_column($leagueEvidence['payload']['classification'], 'entry_id'));
        $this->assertSame([1, 2, 3, 4, 5], array_column($leagueEvidence['payload']['classification'], 'position'));

        // B4.1: League position 1 renounces; the fifth takes the vacant place and the retired entry never enters.
        $renunciations = app(CupRenunciationService::class);
        $renunciation = $renunciations->preview($category->id, $entries[1]->id);
        $renunciations->confirm($category->id, $entries[1]->id, $admin, 'Renuncia a la Copa', $renunciation['digest']);
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('success');
        [$semiOne, $semiTwo] = $this->cupFixtures($category, 'semifinal');
        $this->assertSame([$entries[2]->id, $entries[5]->id], [$semiOne->home_entry_id, $semiOne->away_entry_id]);
        $this->assertSame([$entries[3]->id, $entries[4]->id], [$semiTwo->home_entry_id, $semiTwo->away_entry_id]);

        // E4 frontier: the current official League refuses a later League withdrawal before the Cup check runs.
        try {
            $withdrawals->preview($category->id, $entries[3]->id);
            $this->fail('La retirada de Liga debía rechazarse con Liga oficial y Copa generada.');
        } catch (OfficialResultMutationBlockedException) {
            $this->assertSame($withdrawalRows, $this->withdrawalEvidence());
        }

        // B4.2: Cup withdrawal in a semifinal leaves League rankings and broad rankings untouched.
        $categoryJson = fn (): string => app(BuildCategoryRankingService::class)->build($category)->toJson(JSON_THROW_ON_ERROR);
        $categoryBefore = $categoryJson();
        $this->cupResult($category, $semiTwo, $admin);
        $broadBeforeCupWithdrawal = $broad();
        $this->confirmCupWithdrawal($category, $admin, $semiOne->home_entry_id);
        $this->assertSame($broadBeforeCupWithdrawal, $broad(), 'Una resolución de Copa no aporta puntos.');
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        $this->cupResult($category, $final, $admin);

        // B4.3: Blade issues Cup v2 bound to the League version and the frozen selection.
        $this->post(route('admin.categories.official-results.cup.officialize', $category))->assertSessionHas('success');
        $cupResult = $category->officialResults()->cup()->official()->sole();
        $cup = app(VerifyCupOfficialResult::class)->verify($cupResult->id)['payload'];
        $this->assertEquals(['official_result_id' => $leagueResult->id, 'version' => 1, 'source_schema' => LeagueOfficialSourceV2::SCHEMA,
            'source_digest' => $leagueResult->source_digest], $cup['league']);
        $this->assertSame([2, 3, 4, 5], array_column($cup['selection'], 'league_position'));
        $this->assertSame([$entries[1]->id], array_column(DB::table('cup_renunciations')->get()->map(fn ($row) => (array) $row)->all(), 'category_entry_id'));
        $this->assertCount(1, $cup['renunciations']);
        $this->assertCount(1, $cup['withdrawals']);
        $this->assertSame(['played', 'played', 'walkover', 'walkover'], array_column($cup['positions'], 'source'));
        $final = $final->fresh();
        $this->assertSame([$final->home_entry_id, $final->away_entry_id], array_slice(array_column($cup['positions'], 'entry_id'), 0, 2));
        $this->assertNotContains($retired, array_column($cup['positions'], 'entry_id'));
        $this->assertNotContains($entries[1]->id, array_column($cup['positions'], 'entry_id'));

        // Historical evidence and genuine results survive the whole chain.
        $after = $leagueVerifier->verify($leagueResult->id, LeagueOfficialSourceV2::SCHEMA);
        $this->assertSame($leagueEvidence['payload'], $after['payload']);
        $this->assertSame($leagueEvidence['participants'], $after['participants']);
        $this->assertSame($withdrawalRows, $this->withdrawalEvidence());
        $this->assertSame($genuineRow, $genuine->fresh()->getRawOriginal());
        $this->assertSame($categoryBefore, $categoryJson());

        $category->championship->season->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->forceFill(['is_public' => true])->save();
        $this->getJson("/api/v1/categories/{$category->id}/official-results")->assertOk()
            ->assertJsonPath('data.league.version', 1)->assertJsonCount(5, 'data.league.ranking')
            ->assertJsonPath('data.cup.version', 1)->assertJsonPath('data.cup.source_schema', 'cup-source-v2')
            ->assertJsonCount(4, 'data.cup.positions')->assertDontSee('Lesión de larga duración');
    }

    /** @return list<GameMatch> */
    private function scheduledLeagueMatches(array $league): array
    {
        return GameMatch::query()->whereIn('id', $league['matches']->modelKeys())->where('status', 'scheduled')->orderBy('id')->get()->all();
    }

    private function validateLeagueMatch(Category $category, GameMatch $match, $admin): void
    {
        $homeWins = $match->home_entry_id < $match->away_entry_id;
        app(MatchResultService::class)->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date),
            $match->venue_id, 'validated', $homeWins ? 10 : 6, $homeWins ? 6 : 10, $admin, AdministrativeMatchPrecondition::for($match));
    }

    private function withdrawalEvidence(): array
    {
        // Some evidence tables are keyed by withdrawal_id: order canonically by the whole row.
        return array_map(fn (string $table): array => DB::table($table)->get()->map(fn ($row): string => json_encode($row, JSON_THROW_ON_ERROR))
            ->sort()->values()->all(), [
            'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'category_entry_withdrawal_observations',
            'category_entry_withdrawal_confirmation_versions',
        ]);
    }
}
