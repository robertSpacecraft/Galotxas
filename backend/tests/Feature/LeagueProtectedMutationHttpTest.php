<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Http\Responses\ScheduleMutationResponse;
use App\Models\Category;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;
use Throwable;

/** D07 Blade adapter: outcome first, certified Championship absence only. */
class LeagueProtectedMutationHttpTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesLeagueProvenanceFixtures;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    public function test_success_keeps_the_existing_redirect_and_flash(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $page = route('admin.championships.show', $f['category']->championship_id);
        $this->actingAs($f['admin'])->from($page)->post($this->action($f))
            ->assertRedirect($page)->assertSessionHas('success', 'Calendario de liga del campeonato generado correctamente.')
            ->assertSessionMissing('error');
        $this->assertSame(6, GameMatch::count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function rejections(): array
    {
        return [
            'protected history' => ['revision', ScheduleMutationConflictException::PROTECTED_CALENDAR],
            'league provenance' => ['corrupt manifest', ScheduleMutationConflictException::LEAGUE_PROVENANCE],
            'existing sports message' => ['report', 'No se puede regenerar la liga: hay informes de resultado o solicitudes de reprogramación.'],
        ];
    }

    #[DataProvider('rejections')]
    public function test_domain_rejections_are_visible_after_confirmed_rollback_without_leak(string $kind, string $message): void
    {
        $f = $this->writerFixture(withMatch: false);
        app(GenerateLeagueScheduleService::class)->generate($f['category']->championship);
        $match = GameMatch::orderBy('id')->firstOrFail();
        if ($kind === 'revision') {
            foreach (['validated', 'scheduled'] as $status) {
                app(MatchResultService::class)->updateFromAdmin($match->fresh(), $f['category']->id,
                    CarbonImmutable::parse($match->scheduled_date), $match->venue_id, $status,
                    $status === 'validated' ? 10 : null, $status === 'validated' ? 0 : null, $f['admin'],
                    AdministrativeMatchPrecondition::for($match->fresh()));
            }
        } elseif ($kind === 'corrupt manifest') {
            DB::table('league_generation_manifests')->where('category_id', $f['category']->id)
                ->update(['manifest_digest' => str_repeat('c', 64)]);
        } else {
            DB::table('match_result_reports')->insert([
                'game_match_id' => $match->id, 'player_id' => $match->homeEntry->player_id,
                'user_id' => $match->homeEntry->player->user_id, 'side' => 'home', 'status' => 'submitted',
                'home_score' => 10, 'away_score' => 0,
            ]);
        }
        $before = $this->state();
        $page = route('admin.championships.show', $f['category']->championship_id);
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $this->actingAs($f['admin'])->from($page)->post($this->action($f))
            ->assertRedirect($page)->assertSessionHas('error', $message)->assertSessionMissing('success')
            ->assertHeader('X-Galotxas-Schedule-Outcome', 'rolled_back');
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame([], array_values(array_filter($pdo->statements, fn ($s) => preg_match('/^(delete|insert|update) /i', $s['sql']))));
        $this->assertSame($before, $this->state());
        $this->get($page)->assertOk()->assertSee($message)
            ->assertDontSee('SQLSTATE')->assertDontSee('Stack trace')->assertDontSee('league_category_geneses');
    }

    public function test_unexpected_failure_is_technical_and_never_shows_private_details(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->mock(GenerateLeagueScheduleService::class, function ($mock): void {
            $mock->shouldReceive('generate')->once()->andThrow(new \RuntimeException('SQLSTATE private_table stack details'));
            $mock->shouldReceive('consumeConfirmedRootAbsence')->once()->andReturn(false);
        });
        $page = route('admin.championships.show', $f['category']->championship_id);
        $this->actingAs($f['admin'])->from($page)->post($this->action($f))
            ->assertRedirect($page)->assertSessionHas('error', ScheduleMutationResponse::TECHNICAL)
            ->assertHeader('X-Galotxas-Schedule-Outcome', 'unknown')->assertSessionMissing('success');
        $this->get($page)->assertOk()->assertSee(ScheduleMutationResponse::TECHNICAL)
            ->assertDontSee('private_table')->assertDontSee('stack details');
    }

    public static function rootOutcomes(): array
    {
        return [['not_started'], ['rolled_back'], ['rollback_unconfirmed'], ['commit_uncertain'], ['committed']];
    }

    #[DataProvider('rootOutcomes')]
    public function test_wrapped_absence_or_domain_cause_keeps_the_authoritative_outcome(string $outcome): void
    {
        $f = $this->writerFixture(withMatch: false);
        $missing = (new ModelNotFoundException)->setModel(Championship::class, [$f['category']->championship_id]);
        $failure = new CompetitionTransactionFailureException($outcome, null, $missing, operationFailures: [$missing]);
        $this->mock(GenerateLeagueScheduleService::class, function ($mock) use ($failure): void {
            $mock->shouldReceive('generate')->once()->andThrow($failure);
            $mock->shouldReceive('consumeConfirmedRootAbsence')->once()->andReturn(false);
        });
        $page = route('admin.championships.show', $f['category']->championship_id);
        $this->actingAs($f['admin'])->from($page)->post($this->action($f))
            ->assertRedirect($page)->assertSessionHas('error', ScheduleMutationResponse::message($outcome))
            ->assertHeader('X-Galotxas-Schedule-Outcome', $outcome)->assertSessionMissing('success');
        $this->assertModelExists($f['category']->championship);
    }

    public function test_absent_championship_returns_a_real_404_before_and_after_binding(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $championship = $f['category']->championship;
        $action = $this->action($f);
        DB::table('championships')->where('id', $championship->id)->delete();
        $before = $this->state();
        $this->actingAs($f['admin'])->post($action)->assertNotFound()->assertSessionMissing('success');

        // Supply the previously bound model so the controller meets the absence under the lock.
        Route::bind('championship', static fn () => $championship);
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $this->post($action)->assertNotFound()->assertSessionMissing('success');
        $this->assertSame([1, 0, 1], [$pdo->begins, $pdo->commits, $pdo->rollbacks]);
        $this->assertSame([], array_values(array_filter($pdo->statements, fn ($s) => preg_match('/^(delete|insert|update) /i', $s['sql']))));
        $this->assertSame($before, $this->state());
    }

    public function test_receipt_is_bound_to_the_same_object_and_consumed_once(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $championship = $f['category']->championship;
        DB::table('championships')->where('id', $championship->id)->delete();
        $service = app(GenerateLeagueScheduleService::class);
        $failure = $this->failure(fn () => $service->generate($championship));
        $roots = [Championship::class => $championship->id];
        $request = Request::create('/admin/championships/'.$championship->id.'/generate-league', 'POST');
        try {
            app(ScheduleMutationResponse::class)->fromLeagueRootFailure($request, $failure, $roots, $service);
            $this->fail('Certified absence did not propagate');
        } catch (ModelNotFoundException $httpFailure) {
            $this->assertSame($failure, $httpFailure);
        }
        $this->assertFalse($service->consumeConfirmedRootAbsence($failure, $roots));
    }

    public function test_callback_absence_with_exact_root_id_cannot_forge_lookup_provenance(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $championship = $f['category']->championship;
        $fake = (new ModelNotFoundException)->setModel(Championship::class, [$championship->id]);
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        $pdo = new AncestorConcurrencyPdo;
        $pdo->afterStatement = static function (string $sql) use ($pdo, $fake): void {
            if (str_contains($sql, 'select CONNECTION_ID()') || ! str_contains($sql, 'for update')) {
                return;
            }
            $pdo->afterStatement = null;
            // Deliberate negative injection after preflight, never an admitted listener.
            Championship::retrieved(static fn () => throw $fake);
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $service = app(GenerateLeagueScheduleService::class);
            $actual = $this->failure(fn () => $service->generate($championship));
            $this->assertSame($fake, $actual);
            $this->assertFalse($service->consumeConfirmedRootAbsence($actual, [Championship::class => $championship->id]));
            $this->assertTrue(DB::table('championships')->where('id', $championship->id)->exists());
            $this->assertSame(1, $pdo->rollbacks);
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    public function test_rollback_failure_cannot_issue_an_absence_receipt(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $championship = $f['category']->championship;
        DB::table('championships')->where('id', $championship->id)->delete();
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->beforeRollback = static fn () => throw new \RuntimeException('Controlled rollback failure');
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $service = app(GenerateLeagueScheduleService::class);
            $failure = $this->failure(fn () => $service->generate($championship));
            $this->assertSame(CompetitionTransactionFailureException::class, $failure::class);
            $this->assertSame('rollback_unconfirmed', $failure->outcome);
            $this->assertFalse($service->consumeConfirmedRootAbsence($failure, [Championship::class => $championship->id]));
        } finally {
            $pdo->beforeRollback = null;
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function test_category_absence_markers_never_become_a_league_404(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $marker = ScheduleMutationConflictException::missingRoot(Category::class, $f['category']->id);
        $this->mock(GenerateLeagueScheduleService::class, function ($mock) use ($marker): void {
            $mock->shouldReceive('generate')->once()->andThrow($marker);
            $mock->shouldReceive('consumeConfirmedRootAbsence')->once()->andReturn(false);
        });
        $page = route('admin.championships.show', $f['category']->championship_id);
        $this->actingAs($f['admin'])->from($page)->post($this->action($f))
            ->assertRedirect($page)->assertSessionHas('error', ScheduleMutationResponse::TECHNICAL)
            ->assertHeader('X-Galotxas-Schedule-Outcome', 'unknown');
    }

    public function test_authorization_is_preserved_for_guests_participants_and_inactive_admins(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $action = $this->action($f);
        $before = $this->state();
        $this->post($action)->assertRedirect(route('admin.login'));
        $this->actingAs($f['players'][0]->user)->post($action)->assertForbidden();
        $f['admin']->update(['active' => false]);
        $this->actingAs($f['admin'])->post($action)
            ->assertRedirect(route('admin.login'))->assertSessionHasErrors(['email' => 'Tu usuario está inactivo.']);
        $this->assertSame($before, $this->state());
    }

    private function action(array $f): string
    {
        return route('admin.championships.generate-league', $f['category']->championship_id);
    }

    private function state(): array
    {
        $state = [];
        foreach (['championships', 'categories', 'category_entries', 'rounds', 'game_matches', 'match_result_reports',
            'game_match_result_revisions', 'league_category_geneses', 'league_generation_manifests'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    }

    private function failure(callable $operation): Throwable
    {
        try {
            $operation();
        } catch (Throwable $failure) {
            return $failure;
        }
        $this->fail('Expected failure');
    }
}
