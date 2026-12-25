<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\GameMatch;
use App\Models\Player;
use App\Models\PublicIdentityAuthorization;
use App\Models\User;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use App\Services\MatchWritePrecondition;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\PublicIdentityAuthorizationService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

/**
 * G0.5b-FIX H01: a frozen official identity is published only while the
 * effective public identity rules still allow that exact identity. The
 * persisted evidence never changes and no newer identity is substituted.
 */
final class OfficialResultPublicIdentityTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialCupFixture;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    private const ALIAS = 'Alias menor oficial';

    private const EVIDENCE = ['category_official_results', 'category_official_league_rows', 'category_official_cup_winners',
        'category_official_result_sources', 'category_official_result_participants', 'category_official_result_match_snapshots',
        'cup_official_sources', 'cup_official_participants'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['public_identity.authorization_enabled' => true]);
    }

    public function test_league_and_cup_v2_hide_a_revoked_minor_together_and_keep_their_evidence(): void
    {
        $f = $this->createReadySinglesLeague(4, instrumented: true);
        $category = $f['category'];
        $admin = $this->createActiveAdmin();
        [$minor, $authorization] = $this->authorizedMinor($f['players']->first());
        $adult = $f['players']->last()->nickname;
        $this->actingAs($admin);
        $this->post(route('admin.categories.official-results.league.officialize', $category))->assertSessionHas('success');
        $this->post(route('admin.categories.generate-cup', $category))->assertSessionHas('success');
        foreach ($this->cupFixtures($category, 'semifinal') as $match) {
            $this->validateThroughBlade($category, $match);
        }
        $this->post(route('admin.categories.generate-finals', $category))->assertSessionHas('success');
        foreach (['final', 'third_place'] as $stage) {
            $this->validateThroughBlade($category, $this->cupFixtures($category, $stage)[0]);
        }
        $this->post(route('admin.categories.official-results.cup.officialize', $category))->assertSessionHas('success');
        $this->publish($category);

        $api = "/api/v1/categories/{$category->id}/official-results";
        $before = $this->getJson($api)->assertOk()->assertJsonPath('data.cup.source_schema', 'cup-source-v2')->json('data');
        $this->assertContains(self::ALIAS, array_column($before['league']['ranking'], 'public_display_name'));
        $this->assertContains(self::ALIAS, array_column($before['cup']['positions'], 'public_display_name'));
        $evidence = $this->evidence();
        $verified = $this->verified($category);

        app(PublicIdentityAuthorizationService::class)->revoke($authorization, $admin);
        $after = $this->getJson($api)->assertOk()->assertDontSee(self::ALIAS)->json('data');
        $this->assertSame($this->neutralized($before), $after, 'Solo cambia el nombre del menor; la estructura y el contrato deportivo se conservan.');
        $this->assertContains($adult, array_column($after['league']['ranking'], 'public_display_name'));
        $this->assertSame($evidence, $this->evidence(), 'La evidencia persistida no cambia.');
        $this->assertSame($verified, $this->verified($category));
        $this->assertSame(self::ALIAS, DB::table('category_official_league_rows')->where('source_player_id', $minor->id)->value('public_display_name'));
    }

    #[DataProvider('ineffectiveAuthorizations')]
    public function test_league_v2_hides_the_frozen_minor_when_the_authorization_stops_being_effective(string $case): void
    {
        $f = $this->createReadySinglesLeague(4, instrumented: true);
        $category = $f['category'];
        $admin = $this->createActiveAdmin();
        [$minor, $authorization] = $this->authorizedMinor($f['players']->first());
        app(OfficializeLeagueResultService::class)->officialize($category, $admin);
        $this->publish($category);
        $api = "/api/v1/categories/{$category->id}/official-results";
        $before = $this->getJson($api)->assertOk()->assertSee(self::ALIAS)->json('data');
        $evidence = $this->evidence();

        match ($case) {
            'expired' => DB::table('public_identity_authorizations')->where('id', $authorization->id)
                ->update(['expires_at' => now()->subMinute()]),
            'authorization disabled' => config(['public_identity.authorization_enabled' => false]),
            'replaced by another mode' => $this->replace($authorization, $admin, $minor),
        };

        $this->assertSame($this->neutralized($before), $this->getJson($api)->assertOk()->assertDontSee(self::ALIAS)
            ->assertDontSee('Menor O.')->json('data'));
        $this->assertSame($evidence, $this->evidence());
    }

    public static function ineffectiveAuthorizations(): array
    {
        return ['expired' => ['expired'], 'authorization disabled' => ['authorization disabled'],
            'replaced by another mode' => ['replaced by another mode']];
    }

    public function test_v1_league_and_cup_readers_apply_the_same_gate_without_replacing_history(): void
    {
        $f = $this->createReadySinglesCup();
        $category = $f['category'];
        $admin = $this->createActiveAdmin();
        [, $authorization] = $this->authorizedMinor($f['seed'][0]->player);
        $renamed = $f['seed'][1]->player;
        $unknownAge = $f['seed'][2]->player;
        $frozen = [$renamed->nickname, $unknownAge->nickname];
        $this->seedHistoricalLeagueResult($category, $admin);
        app(OfficializeCupResultService::class)->officialize($category, $admin);
        $this->publish($category);
        $api = "/api/v1/categories/{$category->id}/official-results";
        $this->getJson($api)->assertOk()->assertJsonPath('data.cup.champion.public_display_name', self::ALIAS)
            ->assertJsonMissingPath('data.cup.positions')->assertSee($frozen[1]);
        $evidence = $this->evidence();

        // An adult's later identity never replaces the historical one; an unknown age is not published.
        $renamed->update(['nickname' => 'Alias posterior']);
        $unknownAge->forceFill(['birth_date' => null])->save();
        app(PublicIdentityAuthorizationService::class)->revoke($authorization, $admin);

        $data = $this->getJson($api)->assertOk()->assertDontSee(self::ALIAS)->assertDontSee('Alias posterior')
            ->assertDontSee($frozen[1])->assertJsonPath('data.cup.champion.public_display_name', 'Participante')->json('data');
        $names = array_column($data['league']['ranking'], 'public_display_name');
        $this->assertContains($frozen[0], $names);
        $this->assertSame(2, count(array_keys($names, 'Participante', true)));
        $this->assertSame(['entry_type', 'public_display_name'], array_keys($data['cup']['champion']));
        $this->assertSame($evidence, $this->evidence());
    }

    /** @return array{Player, PublicIdentityAuthorization} */
    private function authorizedMinor(Player $player): array
    {
        $player->update(['birth_date' => now()->subYears(13)->format('Y-m-d'), 'nickname' => self::ALIAS]);
        $player->user->update(['name' => 'Menor', 'lastname' => 'Oficial']);

        return [$player->fresh(), PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $player->id, 'mode' => 'alias'])];
    }

    private function replace(PublicIdentityAuthorization $authorization, User $admin, Player $minor): void
    {
        app(PublicIdentityAuthorizationService::class)->revoke($authorization, $admin);
        PublicIdentityAuthorization::factory()->approved()->create(['player_id' => $minor->id, 'mode' => 'name_initial']);
    }

    private function neutralized(array $data): array
    {
        array_walk_recursive($data, function (&$value, $key): void {
            if ($key === 'public_display_name' && $value === self::ALIAS) {
                $value = 'Participante';
            }
        });

        return $data;
    }

    private function evidence(): array
    {
        return array_combine(self::EVIDENCE, array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn ($row): array => (array) $row)->all(), self::EVIDENCE));
    }

    private function verified(Category $category): array
    {
        $league = $category->officialResults()->league()->official()->sole();
        $cup = $category->officialResults()->cup()->official()->sole();

        return [app(VerifyLeagueOfficialResult::class)->verifyStored($league->id), app(VerifyCupOfficialResult::class)->verify($cup->id)];
    }

    private function validateThroughBlade(Category $category, GameMatch $match): void
    {
        $this->patch(route('admin.categories.matches.update', [$category, $match]), [
            'write_precondition' => app(MatchWritePrecondition::class)->token($match, false),
            'scheduled_date' => $match->scheduled_date->format('Y-m-d'),
            'scheduled_time' => $match->scheduled_date->format('H:i'),
            'venue_id' => $match->venue_id,
            'status' => 'validated',
            'home_score' => 10,
            'away_score' => 4,
        ])->assertSessionHas('success');
    }

    private function publish(Category $category): void
    {
        $category->championship->season->forceFill(['is_public' => true])->save();
        $category->championship->forceFill(['is_public' => true])->save();
        $category->forceFill(['is_public' => true])->save();
    }
}
