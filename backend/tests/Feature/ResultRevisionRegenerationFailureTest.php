<?php

namespace Tests\Feature;

use App\Exceptions\ScheduleGenerationException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Responses\ScheduleMutationResponse;
use App\Models\Category;
use App\Models\GameMatch;
use App\Models\Round;
use App\Models\Venue;
use App\Services\CupSchedulePolicy;
use App\Services\GenerateCupService;
use App\Services\LeagueWeekendAllocator;
use App\Services\MatchResultService;
use App\Services\OfficializeLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;

class ResultRevisionRegenerationFailureTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesOfficialLeagueFixture;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    #[DataProvider('operations')]
    public function test_fk_rejection_is_not_disclosed_and_rolls_back_regeneration_or_deletion(string $operation): void
    {
        $f = $operation === 'cup' ? $this->officialCupInput() : $this->writerFixture(withMatch: false);
        foreach (range(1, 6) as $court) {
            if (! Venue::where('court_number', $court)->exists()) {
                Venue::factory()->create(['court_number' => $court]);
            }
        }
        if (in_array($operation, ['finals', 'delete-cup'], true)) {
            // Genuine legacy league fixtures provide the four actual Cup seeds.
            $round = $this->round($f, 'league', 'matchday');
            for ($home = 0; $home < 4; $home++) {
                for ($away = $home + 1; $away < 4; $away++) {
                    $this->match($f, $round, $home, $away, true);
                }
            }
        }
        if ($operation === 'finals') {
            $semifinal = $this->round($f, 'cup', 'semifinal');
            $this->match($f, $semifinal, 0, 1, true);
            $this->match($f, $semifinal, 2, 3, true);
        }
        $type = $operation === 'league' ? 'league' : 'cup';
        $stage = match ($operation) {
            'league' => 'matchday', 'finals' => 'final', default => 'semifinal'
        };
        // The spare must survive: Copa and Liga (D07) reject before any DML.
        $spare = $this->match($f, $this->round($f, $type, $stage), 2, 3);
        $f['match'] = $this->match($f, $this->round($f, $type, $stage), 0, 1);
        $service = app(MatchResultService::class);
        $revisionDate = CarbonImmutable::parse($operation === 'cup' ? '2027-09-09 17:00:00' : '2027-07-02 17:00:00');
        foreach (['validated', 'scheduled'] as $status) {
            $service->updateFromAdmin($f['match'], $f['category']->id, $revisionDate,
                $f['venue']->id, $status, $status === 'validated' ? 10 : null, $status === 'validated' ? 0 : null,
                $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
        }
        $this->assertDatabaseCount('game_match_result_revisions', $operation === 'cup' ? 8 : 2);
        $before = $this->snapshot();
        // PDO capture without application listeners: DB::listen is not admitted by the E6 preflight.
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        Exceptions::fake([QueryException::class]);
        $page = $operation === 'league' ? route('admin.championships.show', $f['category']->championship) : route('admin.categories.show', $f['category']);
        $action = match ($operation) {
            'league' => route('admin.championships.generate-league', $f['category']->championship),
            'cup' => route('admin.categories.generate-cup', $f['category']),
            'finals' => route('admin.categories.generate-finals', $f['category']),
            default => route('admin.categories.delete-cup', $f['category']),
        };
        $response = $operation === 'delete-cup'
            ? $this->actingAs($f['admin'])->from($page)->delete($action)
            : $this->actingAs($f['admin'])->from($page)->post($action);
        $message = $operation === 'delete-cup' ? ScheduleMutationConflictException::PROTECTED_CUP : ScheduleMutationConflictException::PROTECTED_CALENDAR;
        $response->assertRedirect($page)->assertSessionHas('error', $message)->assertSessionMissing('success');
        Exceptions::assertNotReported(QueryException::class);
        $this->assertSame([], array_filter($pdo->statements, fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
        $this->assertSame([], $pdo->errors);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertDatabaseHas('game_matches', ['id' => $spare->id]);
        $this->get($page)->assertOk()->assertSee($message)
            ->assertDontSee('SQLSTATE')->assertDontSee('fk_gmrr_match')->assertDontSee('1451')->assertDontSee('Stack trace');
    }

    public static function operations(): array
    {
        return [['league'], ['cup'], ['delete-cup'], ['finals']];
    }

    #[DataProvider('calendarValidationFailures')]
    public function test_calendar_validation_messages_are_visible_without_partial_generation(string $operation, array $championshipChanges, array $categoryChanges, string $message): void
    {
        $f = $operation === 'cup' ? $this->officialCupInput() : $this->writerFixture();
        $f['category']->championship->update($championshipChanges);
        if (array_key_exists('gender', $categoryChanges) && $categoryChanges['gender'] === null) {
            // The persisted column is NOT NULL. Exercise the policy's missing
            // gender boundary through the real controller without weakening it.
            unset($categoryChanges['gender']);
            $this->mock(CupSchedulePolicy::class)->shouldReceive('finalHour')->once()
                ->andReturnUsing(function (Category $category): int {
                    $category->gender = null;

                    return (new CupSchedulePolicy)->finalHour($category);
                });
        }
        $f['category']->update($categoryChanges);
        if ($operation === 'cup') {
            $this->match($f, $this->round($f, 'cup', 'semifinal'), 0, 1);
        }
        $message = sprintf($message, $f['category']->id);
        $before = $this->snapshot();
        $page = $operation === 'league' ? route('admin.championships.show', $f['category']->championship) : route('admin.categories.show', $f['category']);
        $action = $operation === 'league' ? route('admin.championships.generate-league', $f['category']->championship) : route('admin.categories.generate-cup', $f['category']);

        $this->actingAs($f['admin'])->from($page)->post($action)
            ->assertRedirect($page)->assertSessionHas('error', $message)
            ->assertSessionMissing('success')->assertSessionHasNoErrors();
        $this->get($page)->assertOk()->assertSee($message)
            ->assertDontSee(CategoryController::SCHEDULE_FAILURE_MESSAGE)
            ->assertDontSee('SQLSTATE')->assertDontSee('Stack trace')->assertDontSee('fk_gmrr_match');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function calendarValidationFailures(): array
    {
        $dates = 'Define las fechas de inicio y fin del campeonato antes de generar el calendario.';
        $window = 'La fecha de fin del campeonato es menor que la duración requerida. Revisa la fecha de fin del campeonato y ten en cuenta las dos semanas reservadas para la Copa.';

        return [
            'league missing start' => ['league', ['start_date' => null], [], $dates],
            'league missing end' => ['league', ['end_date' => null], [], $dates],
            'league missing both dates' => ['league', ['start_date' => null, 'end_date' => null], [], $dates],
            'league insufficient window' => ['league', ['end_date' => '2027-07-09'], [], $window],
            'league reversed window' => ['league', ['end_date' => '2027-06-25'], [], $window],
            'cup missing age group' => ['cup', [], ['age_group' => null], 'Clasifica el grupo de edad de la categoría %d antes de generar la Copa.'],
            'cup missing required gender' => ['cup', [], ['gender' => null], 'Define el género de la categoría antes de generar la Copa.'],
        ];
    }

    #[DataProvider('allocatorFailures')]
    public function test_league_allocator_exposes_only_expected_validation_failures(string $kind): void
    {
        $f = $this->writerFixture();
        $failure = match ($kind) {
            'expected' => new ScheduleGenerationException('No hay suficientes huecos libres para programar todas las categorías.'),
            'runtime' => new \RuntimeException('SQLSTATE private_table private_constraint stack details'),
            'pdo' => new \PDOException('SQLSTATE private_table private_constraint stack details'),
            default => new \Error('SQLSTATE private_table private_constraint stack details'),
        };
        $this->mock(LeagueWeekendAllocator::class)->shouldReceive('allocate')->once()->andThrow($failure);
        Exceptions::fake();
        $page = route('admin.championships.show', $f['category']->championship);
        $before = $this->snapshot();
        // D07 uses the E6 Blade adapter: unexpected causes are technical, logged server-side, never retried.
        $message = $kind === 'expected' ? 'Jornada 1: '.$failure->getMessage() : ScheduleMutationResponse::TECHNICAL;

        $this->actingAs($f['admin'])->from($page)->post(route('admin.championships.generate-league', $f['category']->championship))
            ->assertRedirect($page)->assertSessionHas('error', $message)->assertSessionMissing('success')
            ->assertHeader('X-Galotxas-Schedule-Outcome', $kind === 'expected' ? 'rolled_back' : 'unknown');
        $this->get($page)->assertOk()->assertSee($message)
            ->assertDontSee('SQLSTATE')->assertDontSee('private_table')->assertDontSee('private_constraint')->assertDontSee('stack details');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function allocatorFailures(): array
    {
        return [['expected'], ['runtime'], ['pdo'], ['error']];
    }

    #[DataProvider('generationActions')]
    public function test_generation_authorization_still_rejects_guests_and_participants(string $operation): void
    {
        $f = $this->writerFixture();
        $action = $operation === 'league' ? route('admin.championships.generate-league', $f['category']->championship) : route('admin.categories.generate-cup', $f['category']);
        $before = $this->snapshot();

        $this->post($action)->assertRedirect(route('admin.login'));
        $this->actingAs($f['players'][0]->user)->post($action)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public static function generationActions(): array
    {
        return [['league'], ['cup']];
    }

    public function test_unrelated_1451_and_unexpected_failures_receive_generic_feedback_not_an_e6_classification(): void
    {
        $f = $this->writerFixture();
        $page = route('admin.categories.show', $f['category']);
        $pdo = new \PDOException('SQLSTATE private_table other_constraint stack details');
        $pdo->errorInfo = ['23000', 1451, 'other_constraint'];
        $query = new QueryException('mariadb', 'delete from private_table', [], $pdo);
        foreach ([$query, new \RuntimeException('private stack details'), new ScheduleGenerationException('private wrapped SQL', previous: $query)] as $failure) {
            Exceptions::fake();
            $mock = $this->mock(GenerateCupService::class);
            $mock->shouldReceive('deleteCup')->once()->andThrow($failure);
            $mock->shouldReceive('consumeConfirmedRootAbsence')->once()->andReturn(false);
            $this->actingAs($f['admin'])->from($page)->delete(route('admin.categories.delete-cup', $f['category']))
                ->assertRedirect($page)->assertSessionHas('error', ScheduleMutationResponse::TECHNICAL);
            $this->get($page)->assertOk()->assertSee(ScheduleMutationResponse::TECHNICAL)
                ->assertDontSee('private_table')->assertDontSee('other_constraint')->assertDontSee('private stack');
        }
    }

    private function round(array $f, string $type, string $stage): Round
    {
        return Round::factory()->create(['category_id' => $f['category']->id, 'type' => $type, 'phase' => $type, 'stage' => $stage]);
    }

    private function officialCupInput(): array
    {
        $fixture = $this->createReadySinglesLeague(4, instrumented: true);
        $fixture['admin'] = $this->createActiveAdmin();
        $fixture['venue'] = Venue::query()->where('court_number', 2)->firstOrFail();
        app(OfficializeLeagueResultService::class)->officialize($fixture['category'], $fixture['admin']);

        return $fixture;
    }

    private function match(array $f, Round $round, int $home, int $away, bool $validated = false): GameMatch
    {
        return GameMatch::factory()->create([
            'round_id' => $round->id, 'home_entry_id' => $f['entries'][$home]->id, 'away_entry_id' => $f['entries'][$away]->id,
            'scheduled_date' => null, 'venue_id' => null, 'status' => $validated ? 'validated' : 'scheduled',
            'home_score' => $validated ? 10 : null, 'away_score' => $validated ? 0 : null,
            'winner_entry_id' => $validated ? $f['entries'][$home]->id : null,
        ]);
    }

    private function snapshot(): array
    {
        return [...$this->writerSnapshot(), 'revisions' => DB::table('game_match_result_revisions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()];
    }
}
