<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionTransactionContext;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\CupCompetition\LoadCupOfficialSourceV2;
use App\Services\CupCompetition\PrepareCupOfficialEvidenceV2;
use App\Services\CupCompetition\VerifyCupOfficialSourceV2;
use App\Services\GenerateCupService;
use App\Services\MatchResultReportService;
use App\Services\PublicPlayerIdentityService;
use App\Services\ResultRevisionCanonicalJson as Json;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialCupFixture;
use Tests\TestCase;

class CupOfficialSourceV2Test extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialCupFixture;
    use DatabaseTruncation;

    private const DIGESTS = [
        'played' => 'c65a90426f44cb5f05e99859f8c06c385c634b17080c38a8d49c120a90b33d8c',
        'renunciation' => 'b4fbc74299bca7244ffaef706c77a47fb7b31794e400e4ec7fa75eeb884569d7',
        'semi' => '989e12cc1e918f7b56d05cab199ed690ddfafa2fc2a59e3f9c46391027306da8',
        'later' => '9a1464ca3340d8a7d4187fce27c0fd6e91bfa10b021192ec371259c2a28fcf3f',
    ];

    public static function draws(): array
    {
        return [
            'singles' => [false, 'played', 4, ['played', 'played', 'played', 'played']],
            'renunciation' => [false, 'renunciation', 5, ['played', 'played', 'played', 'played']],
            'semi withdrawal' => [false, 'semi', 4, ['played', 'played', 'walkover', 'walkover']],
            'doubles with final and third-place withdrawals' => [true, 'later', 4, ['walkover', 'walkover', 'walkover', 'walkover']],
        ];
    }

    #[DataProvider('draws')]
    public function test_reconstructs_four_positions_from_accredited_draw_and_journal(bool $doubles, string $scenario, int $count, array $outcomes): void
    {
        $reset = ['seasons', 'championships', 'categories', 'category_entries', 'players', 'users', 'teams', 'team_members',
            'venues', 'rounds', 'game_matches', 'game_match_result_revisions', 'match_result_reports',
            'category_official_results', 'category_official_result_sources', 'cup_draw_sources', 'cup_renunciations',
            'cup_withdrawals', 'cup_withdrawal_resolutions', 'league_category_geneses', 'league_generation_manifests'];
        DB::connection()->getSchemaBuilder()->withoutForeignKeyConstraints(function () use ($reset): void {
            foreach ($reset as $table) {
                DB::table($table)->truncate();
            }
        });
        $this->travelTo(CarbonImmutable::parse('2026-12-19 10:00:00', 'UTC'));
        $counter = 0;
        Str::createUuidsUsing(static function () use (&$counter) {
            return Uuid::fromString(sprintf('43000000-0000-4000-8000-%012d', ++$counter));
        });
        try {
            [$category, $admin, $entries, $league] = $this->accreditedCup($doubles, $count, draw: false);
            if ($scenario === 'renunciation') {
                $entry = $league->leagueRows()->where('position', 1)->sole()->source_entry_id;
                $renunciations = app(CupRenunciationService::class);
                $preview = $renunciations->preview($category->id, $entry);
                $renunciations->confirm($category->id, $entry, $admin, 'Renuncia de prueba', $preview['digest']);
            }
            app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague($category, $admin);
            [$first, $second] = $this->cupFixtures($category, 'semifinal');
            $target = $doubles ? 12 : 10;
            if ($scenario === 'semi') {
                $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id);
            } else {
                $this->cupResult($category, $first, $admin, target: $target);
                if ($scenario === 'later') {
                    // After a genuine semifinal but before the final is generated.
                    $player = $first->homeEntry->team->players()->orderBy('players.id')->firstOrFail();
                    $this->confirmCupWithdrawal($category, $admin, $first->home_entry_id, $player->id);
                }
            }
            $this->cupResult($category, $second, $admin, target: $target);
            app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
            [$final] = $this->cupFixtures($category, 'final');
            [$third] = $this->cupFixtures($category, 'third_place');
            if ($scenario === 'later') {
                $this->confirmCupWithdrawal($category, $admin, $third->away_entry_id);
            } else {
                $this->cupResult($category, $final, $admin, target: $target);
            }
            if (! in_array($scenario, ['semi', 'later'], true)) {
                $this->cupResult($category, $third, $admin, target: $target);
            }

            $minor = null;
            if ($scenario === 'played') {
                $minor = $entries->first()->player;
                $minor->update(['birth_date' => '2012-01-01']);
            }
            $candidate = $this->prepare($category, $admin);
            $payload = $candidate['verified']['payload'];
            $bytes = $candidate['bytes'];
            $digest = $candidate['digest'];
            $this->assertSame(hash('sha256', $bytes), $digest);
            $this->assertSame($admin->id, $candidate['actor_id']);
            if ($minor !== null) {
                $identity = array_column($payload['identities'], null, 'entry_id')[$entries->first()->id];
                $this->assertSame('anonymous', $identity['identity_projection']);
                $this->assertSame(PublicPlayerIdentityService::NEUTRAL_LABEL, $identity['public_display_name']);
                // Neither a changed identity nor revisions appended after preparation
                // can alter the reconstructed bytes and projections.
                $minor->update(['nickname' => 'Nuevo alias de prueba']);
                $this->cupResult($category, $third, $admin, 'scheduled');
            }
            $verifier = app(VerifyCupOfficialSourceV2::class);
            DB::enableQueryLog();
            try {
                $reconstructed = $verifier->verify($bytes, $digest);
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
            $this->assertSame([1, 2, 3, 4], array_column($payload['positions'], 'position'));
            $this->assertSame($outcomes, array_column($payload['positions'], 'source'));
            $this->assertCount(4, $reconstructed['participants']);
            $this->assertCount($scenario === 'later' ? 2 : ($scenario === 'semi' ? 2 : 4), $reconstructed['match_snapshots']);
            $this->assertSame($payload, $reconstructed['payload']);
            foreach ($queries as $query) {
                $this->assertDoesNotMatchRegularExpression('/`(?:categories|category_entries|game_matches|rounds|players|teams|team_members|users|match_result_reports)`/', $query['query']);
            }

            $path = base_path('tests/Fixtures/official-results/cup-source-v2-'.$scenario.'.json');
            $this->assertSame(file_get_contents($path), $bytes);
            $this->assertSame(self::DIGESTS[$scenario], $digest);

            $mutated = $payload;
            $mutated['positions'][2]['entry_id'] = $payload['positions'][3]['entry_id'];
            $this->rejects($mutated, 'trayectorias');
            $mutated = $payload;
            $mutated['fixtures'][0]['state']['home_entry_id'] = $payload['fixtures'][1]['state']['home_entry_id'];
            $this->rejects($mutated, 'emparejamiento original');
            $mutated = $payload;
            $mutated['fixtures'][1]['revisions'] = [];
            $this->rejects($mutated, 'Revisiones históricas');
            $mutated = $payload;
            $mutated['league']['version']++;
            $this->rejects($mutated, 'del cuadro');
            if ($scenario === 'renunciation') {
                $mutated = $payload;
                $mutated['renunciations'] = [];
                $this->rejects($mutated, 'renuncias');
                $this->assertSame([2, 3, 4, 5], array_column($payload['selection'], 'league_position'));
            }
            if (in_array($scenario, ['semi', 'later'], true)) {
                $mutated = $payload;
                array_pop($mutated['resolutions']);
                $this->rejects($mutated, 'resoluciones');
                $this->assertStringNotContainsString('Lesión', $bytes);
            }
        } finally {
            Str::createUuidsNormally();
            $this->travelBack();
        }
    }

    public function test_readiness_distinguishes_pending_report_from_double_withdrawal_in_third_place(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $loader = app(LoadCupOfficialSourceV2::class);
        $this->cupResult($category, $first, $admin);
        $this->cupResult($category, $second, $admin, 'submitted');
        $this->assertSame(['resolve_pending_report', 'cup_classification_incomplete'], array_column($loader->issues($category->id), 'code'));
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        [$final] = $this->cupFixtures($category, 'final');
        [$third] = $this->cupFixtures($category, 'third_place');
        $this->cupResult($category, $final, $admin);
        $this->confirmCupWithdrawal($category, $admin, $third->home_entry_id);
        $this->assertSame([], $loader->issues($category->id));
        $this->confirmCupWithdrawal($category, $admin, $third->away_entry_id);
        $issues = $loader->issues($category->id);
        $this->assertSame(['double_withdrawal', 'cup_classification_incomplete'], array_column($issues, 'code'));
        $this->assertSame(['stage' => 'third_place', 'match_id' => $third->id], $issues[0]->context);
    }

    public function test_preparation_rejects_an_ambient_transaction(): void
    {
        [$category] = $this->accreditedCup();
        $this->expectException(CompetitionTransactionFailureException::class);
        DB::transaction(fn () => app(LoadCupOfficialSourceV2::class)->issues($category->id));
    }

    public function test_reconstructs_a_result_validated_by_matching_reports(): void
    {
        [$category, $admin, $first, $second] = $this->accreditedCup();
        $reports = app(MatchResultReportService::class);
        $reports->submitReport($first, $first->homeEntry->player->user, 10, 4);
        $reports->submitReport($first->fresh(), $first->awayEntry->player->user, 10, 4);
        $this->cupResult($category, $second, $admin);
        app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category);
        $this->cupResult($category, $this->cupFixtures($category, 'final')[0], $admin);
        $this->cupResult($category, $this->cupFixtures($category, 'third_place')[0], $admin);
        $issued = $this->prepare($category, $admin);
        $payload = $issued['verified']['payload'];
        $historical = $payload['fixtures'][0];
        $this->assertSame('validated', $historical['state']['status']);
        $this->assertSame(['home', 'away'], array_column($historical['state']['reports'], 'side'));
        $this->assertCount(2, $historical['revisions']);

        $payload['fixtures'][0]['state']['reports'][0]['player_id'] = $historical['state']['reports'][1]['player_id'];
        $this->rejects($payload, 'Revisiones históricas');
    }

    private function prepare(Category $category, User $admin): array
    {
        return app(LoadCupOfficialSourceV2::class)->withLockedSource($category->id,
            function (?array $state, array $issues, CompetitionTransactionContext $tx) use ($admin): array {
                $this->assertSame([], $issues);
                $this->assertNotNull($state);

                return app(PrepareCupOfficialEvidenceV2::class)->prepare($state, $admin, $tx);
            });
    }

    private function rejects(array $payload, string $field): void
    {
        try {
            $bytes = Json::encode($payload);
            app(VerifyCupOfficialSourceV2::class)->verify($bytes, hash('sha256', $bytes));
            $this->fail('Se aceptó una alteración semántica con digest recalculado.');
        } catch (OfficialResultSourceIntegrityException $exception) {
            $this->assertStringContainsString($field, $exception->getMessage());
        }
    }
}
