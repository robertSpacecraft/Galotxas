<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionScopeIntegrityException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\ScheduleMutationConflictException;
use App\Http\Responses\ScheduleMutationResponse;
use App\Models\Category;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\Round;
use App\Services\GenerateCupService;
use App\Services\Ranking\BuildCategoryRankingService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\ScheduleMutationFaultPdo;
use Tests\TestCase;
use Throwable;

class CupProtectedMutationHttpTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    public function test_d08_requires_official_league_and_never_uses_the_live_ranking(): void
    {
        $f = $this->writerFixture(withMatch: false);
        GameMatch::factory()->create([
            'round_id' => Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'league'])->id,
            'home_entry_id' => $f['entries'][0]->id, 'away_entry_id' => $f['entries'][1]->id,
            'status' => 'validated', 'home_score' => 7, 'away_score' => 7,
            'venue_id' => null, 'scheduled_date' => null,
        ]);
        $before = $this->writerSnapshot();
        $page = route('admin.categories.show', $f['category']);
        $message = 'La Copa se genera desde la clasificación oficial de Liga: oficializa antes la Liga.';
        $this->actingAs($f['admin'])->from($page)->post(route('admin.categories.generate-cup', $f['category']))
            ->assertRedirect($page)->assertSessionHas('error', $message)->assertSessionMissing('success');
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function actions(): array
    {
        return [['generateSemifinals'], ['deleteCup'], ['generateFinals']];
    }

    public static function absentRoots(): array
    {
        $cases = [];
        foreach (self::actions() as [$operation]) {
            foreach ([Category::class, Championship::class] as $model) {
                $cases[] = [$operation, $model];
            }
        }

        return $cases;
    }

    #[DataProvider('absentRoots')]
    public function test_original_absence_is_preserved_and_http_receipt_is_consumed_once(string $operation, string $model): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        DB::table($model === Category::class ? 'categories' : 'championships')
            ->where('id', $model === Category::class ? $category->id : $category->championship_id)->delete();
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $cup = app(GenerateCupService::class);
        $failure = $this->failure(fn () => $cup->$operation($category));
        $this->assertSame(ModelNotFoundException::class, $failure::class);
        $this->assertSame($model, $failure->getModel());
        $this->assertSame([$model === Category::class ? $category->id : $category->championship_id], $failure->getIds());
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertFalse($pdo->inTransaction());
        $this->assertSame(0, DB::transactionLevel());
        $request = Request::create('/admin/categories/'.$category->id.'/cup', 'DELETE');
        $roots = [Category::class => $category->id, Championship::class => $category->championship_id];
        try {
            app(ScheduleMutationResponse::class)->fromCupRootFailure($request, $failure, $roots, $cup);
            $this->fail('Certified absence did not propagate');
        } catch (ModelNotFoundException $httpFailure) {
            $this->assertSame($failure, $httpFailure);
        }
        $this->assertFalse($cup->consumeConfirmedRootAbsence($failure, $roots));
    }

    public function test_matching_model_and_id_from_ranking_do_not_prove_required_root_absence(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $missing = (new ModelNotFoundException)->setModel(Category::class, [$f['category']->id]);
        $this->mock(BuildCategoryRankingService::class)->shouldReceive('build')->once()->andThrow($missing);
        $cup = app(GenerateCupService::class);
        $actual = $this->failure(fn () => $cup->generateSemifinals($f['category']));
        $this->assertSame($missing, $actual, 'The internal caller retains the original object');
        $this->assertFalse($cup->consumeConfirmedRootAbsence($actual, [
            Category::class => $f['category']->id, Championship::class => $f['category']->championship_id,
        ]));
        $this->assertModelExists($f['category']);
    }

    public function test_callback_absence_with_exact_root_ids_cannot_forge_lookup_provenance(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $fake = (new ModelNotFoundException)->setModel(Category::class, [$f['category']->id]);
        $original = Model::getEventDispatcher();
        Model::setEventDispatcher(clone $original);
        $pdo = new AncestorConcurrencyPdo;
        $pdo->afterStatement = static function (string $sql) use ($pdo, $fake): void {
            if (str_contains($sql, 'from `categories`') && str_contains($sql, 'for update')) {
                $pdo->afterStatement = null;
                // Deliberate negative injection after preflight, never a bypass
                // admitted to the production graph.
                Category::retrieved(static fn () => throw $fake);
            }
        };
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $cup = app(GenerateCupService::class);
            $actual = $this->failure(fn () => $cup->deleteCup($f['category']));
            $this->assertSame($fake, $actual);
            $this->assertFalse($cup->consumeConfirmedRootAbsence($actual, [
                Category::class => $f['category']->id, Championship::class => $f['category']->championship_id,
            ]));
            $this->assertTrue(DB::table('categories')->where('id', $f['category']->id)->exists());
            $this->assertSame(1, $pdo->rollbacks);
        } finally {
            Model::setEventDispatcher($original);
        }
    }

    public function test_a_matching_but_different_exception_cannot_consume_provenance_as_a_404(): void
    {
        $f = $this->writerFixture(withMatch: false);
        DB::table('categories')->where('id', $f['category']->id)->delete();
        $cup = app(GenerateCupService::class);
        $actual = $this->failure(fn () => $cup->deleteCup($f['category']));
        $different = (new ModelNotFoundException)->setModel(Category::class, [$f['category']->id]);
        $roots = [Category::class => $f['category']->id, Championship::class => $f['category']->championship_id];
        $this->assertFalse($cup->consumeConfirmedRootAbsence($different, $roots));
        $this->assertFalse($cup->consumeConfirmedRootAbsence($actual, $roots));
    }

    public function test_rollback_failure_cannot_issue_an_absence_receipt(): void
    {
        $f = $this->writerFixture(withMatch: false);
        DB::table('categories')->where('id', $f['category']->id)->delete();
        $pdo = new ScheduleMutationFaultPdo;
        $pdo->beforeRollback = static fn () => throw new \RuntimeException('Controlled rollback failure');
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $cup = app(GenerateCupService::class);
            $failure = $this->failure(fn () => $cup->deleteCup($f['category']));
            $this->assertSame(CompetitionTransactionFailureException::class, $failure::class);
            $this->assertSame('rollback_unconfirmed', $failure->outcome);
            $this->assertFalse($cup->consumeConfirmedRootAbsence($failure, [
                Category::class => $f['category']->id, Championship::class => $f['category']->championship_id,
            ]));
        } finally {
            $pdo->beforeRollback = null;
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    #[DataProvider('actions')]
    public function test_all_cup_actions_preserve_authorization(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        [$method, $action] = $this->cupAction($operation, $f['category']);
        $before = $this->writerSnapshot();
        $this->$method($action)->assertRedirect(route('admin.login'));
        $this->actingAs($f['players'][0]->user)->$method($action)->assertForbidden();
        $f['admin']->update(['active' => false]);
        $this->actingAs($f['admin'])->$method($action)
            ->assertRedirect(route('admin.login'))->assertSessionHasErrors(['email' => 'Tu usuario está inactivo.']);
        $this->assertSame($before, $this->writerSnapshot());
    }

    #[DataProvider('actions')]
    public function test_absent_category_returns_a_real_404_before_and_after_binding(string $operation): void
    {
        $f = $this->writerFixture(withMatch: false);
        $category = $f['category'];
        [$method, $action] = $this->cupAction($operation, $category);
        $category->newQuery()->whereKey($category->id)->delete();
        $before = $this->writerSnapshot();
        $this->actingAs($f['admin'])->$method($action)->assertNotFound()->assertSessionMissing('success');

        // Supply the previously bound model so the real controller must handle its absence under the lock.
        Route::bind('category', static fn () => $category);
        $pdo = new ScheduleMutationFaultPdo;
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        $this->$method($action)->assertNotFound()->assertSessionMissing('success');
        $this->assertSame(1, $pdo->rollbacks);
        $this->assertSame(0, $pdo->commits);
        $this->assertSame([], array_filter($pdo->statements, fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
        $this->assertSame($before, $this->writerSnapshot());
    }

    public function test_d09_deletes_intact_cup_even_with_an_unrelated_withdrawal(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $this->withdraw($this->withdrawalPayload($f));
        $before = $this->writerSnapshot();
        $round = Round::factory()->create([
            'category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal',
        ]);
        GameMatch::factory()->create([
            'round_id' => $round->id, 'home_entry_id' => $f['entries'][1]->id, 'away_entry_id' => $f['entries'][2]->id,
            'status' => 'scheduled', 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null,
            'submitted_by' => null, 'validated_by' => null, 'venue_id' => null, 'scheduled_date' => null,
        ]);
        $page = route('admin.categories.show', $f['category']);
        $this->actingAs($f['admin'])->from($page)->delete(route('admin.categories.delete-cup', $f['category']))
            ->assertRedirect($page)->assertSessionHas('success', 'Copa eliminada correctamente.')->assertSessionMissing('error');
        $this->assertSame($before, $this->writerSnapshot());
    }

    private function cupAction(string $operation, Category $category): array
    {
        return match ($operation) {
            'generateSemifinals' => ['post', route('admin.categories.generate-cup', $category)],
            'generateFinals' => ['post', route('admin.categories.generate-finals', $category)],
            'deleteCup' => ['delete', route('admin.categories.delete-cup', $category)],
        };
    }

    public function test_stale_parent_membership_is_integrity_failure_and_never_certified_absence(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $other = Championship::factory()->create();
        DB::table('categories')->where('id', $f['category']->id)->update(['championship_id' => $other->id]);
        $cup = app(GenerateCupService::class);
        $failure = $this->failure(fn () => $cup->deleteCup($f['category']));
        $this->assertSame(CompetitionScopeIntegrityException::class, $failure::class);
        $this->assertFalse($cup->consumeConfirmedRootAbsence($failure, [
            Category::class => $f['category']->id, Championship::class => $f['category']->championship_id,
        ]));
        $this->assertSame($other->id, $f['category']->fresh()->championship_id);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_unaccredited_missing_root_marker_is_not_cup_absence_provenance(): void
    {
        $f = $this->writerFixture(withMatch: false);
        $failure = ScheduleMutationConflictException::missingRoot(Category::class, $f['category']->id);
        $this->mock(GenerateCupService::class, function ($mock) use ($failure): void {
            $mock->shouldReceive('generateSemifinalsFromOfficialLeague')->once()->andThrow($failure);
            $mock->shouldReceive('consumeConfirmedRootAbsence')->once()->andReturn(false);
        });
        $page = route('admin.categories.show', $f['category']);
        $this->actingAs($f['admin'])->from($page)->post(route('admin.categories.generate-cup', $f['category']))
            ->assertRedirect($page)->assertSessionHas('error', ScheduleMutationResponse::TECHNICAL)
            ->assertHeader('X-Galotxas-Schedule-Outcome', 'unknown')->assertSessionMissing('success');
        $this->assertModelExists($f['category']);
    }

    public static function rootOutcomes(): array
    {
        return [['not_started'], ['rolled_back'], ['rollback_unconfirmed'], ['commit_uncertain'], ['committed']];
    }

    #[DataProvider('rootOutcomes')]
    public function test_wrapped_absence_preserves_the_authoritative_outcome_without_a_false_404(string $outcome): void
    {
        $f = $this->writerFixture(withMatch: false);
        $missing = (new ModelNotFoundException)->setModel(Category::class, [$f['category']->id]);
        $failure = new CompetitionTransactionFailureException($outcome, null, $missing, operationFailures: [$missing]);
        $mock = $this->mock(GenerateCupService::class);
        $mock->shouldReceive('deleteCup')->once()->andThrow($failure);
        $mock->shouldReceive('consumeConfirmedRootAbsence')->once()->andReturn(false);
        $page = route('admin.categories.show', $f['category']);
        $this->actingAs($f['admin'])->from($page)->delete(route('admin.categories.delete-cup', $f['category']))
            ->assertRedirect($page)->assertSessionHas('error', ScheduleMutationResponse::message($outcome))
            ->assertHeader('X-Galotxas-Schedule-Outcome', $outcome)->assertSessionMissing('success');
        $this->assertModelExists($f['category']);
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
