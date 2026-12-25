<?php

namespace Tests\Feature;

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Http\Responses\CategoryDeletionResponse;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitionDatabaseManager;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\OfficialResultProtectedDeletionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\StatementPrepared;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Support\CategoryConcurrencyPdo;
use Tests\TestCase;

class CategoryDeletionDiagnosticsTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public static function entryFailures(): array
    {
        return [['prerequisites', 'not_started'], ['ambient', 'not_started'], ['stale', 'not_started'],
            ['capability', 'not_started'], ['connection', 'not_started'],
            ['begin-before', 'rollback_unconfirmed'], ['begin-after', 'rolled_back']];
    }

    #[DataProvider('entryFailures')]
    public function test_lifecycle_distinguishes_preflight_from_establishment(string $kind, string $expected): void
    {
        $category = Category::factory()->create();
        $probe = User::factory()->create(['name' => 'Before']);
        $owner = DB::connection();
        $original = $owner->getPdo();
        $dispatcher = $owner->getEventDispatcher();
        $copy = clone $dispatcher;
        $manager = app('db.transactions');
        $fault = new CategoryConcurrencyPdo;
        $originalFailure = new RuntimeException('controlled entry failure');
        if ($kind === 'ambient') {
            DB::beginTransaction();
            DB::table('users')->where('id', $probe->id)->update(['name' => 'Caller work']);
        } elseif ($kind === 'stale') {
            $manager->begin($owner->getName(), 1);
        } elseif ($kind === 'prerequisites') {
            $copy->listen(StatementPrepared::class, fn () => throw $originalFailure);
            $owner->setEventDispatcher($copy);
        } elseif ($kind === 'connection') {
            $owner->setPdo(static fn () => throw new PDOException('controlled connection capability unavailable'));
        } else {
            $owner->setPdo($fault)->setReadPdo($fault);
            if ($kind === 'capability') {
                $fault->exec('SET SESSION foreign_key_checks=0');
            } elseif ($kind === 'begin-before') {
                $fault->beforeBegin = static fn () => throw $originalFailure;
            } else {
                $fault->afterBegin = static fn () => throw $originalFailure;
            }
        }
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
            $this->fail('Expected typed rejection');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame($expected, $exception->outcome);
            $this->assertNotEmpty($exception->operationFailures);
            $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
            $this->assertSame(1, (int) $observer->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn());
            $this->assertSame('Before', $observer->query('SELECT name FROM users WHERE id='.(int) $probe->id)->fetchColumn());
            $this->assertSame($kind === 'begin-after' ? 1 : 0, $fault->rollbacks);
            if ($kind === 'ambient') {
                $this->assertTrue($original->inTransaction());
                $this->assertSame(1, $owner->transactionLevel());
            }
            if ($kind === 'stale') {
                $this->assertCount(1, $manager->getPendingTransactions());
            }
        } finally {
            if ($original->inTransaction()) {
                $owner->rollBack();
            }
            $fault->exec('SET SESSION foreign_key_checks=1');
            if ($fault->inTransaction()) {
                $fault->rollBack();
            }
            if ($kind === 'stale') {
                $manager->rollback($owner->getName(), 0);
            }
            $owner->setEventDispatcher($dispatcher);
            $owner->setPdo($original)->setReadPdo($original);
        }
        $this->assertSame(0, $fault->commits);
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
        $this->assertModelMissing($category);
    }

    public function test_classic_e6_preflight_api_remains_compatible(): void
    {
        DB::beginTransaction();
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn () => $this->fail('Must not enter'));
            $this->fail('Expected original InvalidArgumentException');
        } catch (\InvalidArgumentException $exception) {
            $this->assertTrue(DB::connection()->getPdo()->inTransaction());
        } finally {
            DB::rollBack();
        }
    }

    public function test_establishment_hook_with_autocommitted_effects_is_never_not_started(): void
    {
        $user = User::factory()->create(['name' => 'Before']);
        $owner = DB::connection();
        $owner->beforeStartingTransaction(function () use ($user): void {
            // Controlled violation of LC-9, blocked by category prerequisites.
            // A direct core caller cannot infer not_started from PDO=false.
            DB::table('users')->where('id', $user->id)->update(['name' => 'Autocommitted hook']);
            throw new RuntimeException('controlled establishment hook failure');
        });
        try {
            app(CompetitionDestructiveTransaction::class)->run(fn () => $this->fail('Must not enter'), reportPreflightFailure: true);
            $this->fail('Expected establishment failure');
        } catch (CompetitionTransactionFailureException $exception) {
            $this->assertSame('rollback_unconfirmed', $exception->outcome);
            $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
            $this->assertSame('Autocommitted hook', $observer->query('SELECT name FROM users WHERE id='.(int) $user->id)->fetchColumn());
        } finally {
            (function (): void {
                $this->beforeStartingTransaction = [];
            })->call($owner);
        }
    }

    public function test_real_preflight_http_feedback_does_not_suggest_a_completed_delete(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $category = Category::factory()->create();
        $owner = DB::connection();
        $original = $owner->getEventDispatcher();
        $dispatcher = clone $original;
        $dispatcher->listen(StatementPrepared::class, fn () => null);
        // Route binding also dispatches StatementPrepared, but the listener does
        // no work. The category prerequisite rejects before entering E6.
        $owner->setEventDispatcher($dispatcher);
        try {
            $response = $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertStatus(500)
                ->assertJsonPath('message', CategoryDeletionResponse::NOT_STARTED)
                ->assertJsonPath('data', null)->assertJsonPath('error.outcome', 'not_started')
                ->assertDontSee('Requiere revisión')->assertDontSee('SQLSTATE');
            $this->assertTrue(Str::isUuid($response->json('error.incident_id')));
        } finally {
            $owner->setEventDispatcher($original);
        }
        $this->assertModelExists($category);
    }

    public static function outcomes(): array
    {
        return array_map(fn ($state) => [$state], ['not_started', 'committed', 'commit_uncertain', 'rolled_back', 'rollback_unconfirmed']);
    }

    public function test_actual_e6_hydration_graph_has_only_the_two_guarded_models(): void
    {
        $empty = Category::factory()->create();
        $protected = Category::factory()->create();
        CategoryOfficialResult::factory()->create(['category_id' => $protected->id]);
        $owner = DB::connection();
        $original = $owner->getEventDispatcher();
        $originalModels = Model::getEventDispatcher();
        // Dispatch observation only, no listeners or callbacks inside E6.
        $audit = new class(app()) extends Dispatcher
        {
            public array $hydrated = [];

            public function dispatch($event, $payload = [], $halt = false)
            {
                if (is_string($event) && str_starts_with($event, 'eloquent.retrieved: ')
                    && DB::getFacadeRoot() instanceof CompetitionDatabaseManager) {
                    $this->hydrated[] = substr($event, strlen('eloquent.retrieved: '));
                }

                return parent::dispatch($event, $payload, $halt);
            }
        };
        $owner->setEventDispatcher($audit);
        Model::setEventDispatcher($audit);
        try {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory($empty);
            try {
                app(OfficialResultProtectedDeletionService::class)->deleteCategory($protected);
                $this->fail('Official evidence must reject');
            } catch (OfficialResultMutationBlockedException) {
                $models = array_values(array_unique($audit->hydrated));
                sort($models);
                $this->assertSame([Category::class, CategoryOfficialResult::class], $models);
                fwrite(STDERR, "\nC1.1-C hydrated E6 models=".json_encode($models)."\n");
            }
        } finally {
            $owner->setEventDispatcher($original);
            Model::setEventDispatcher($originalModels);
        }
        $this->assertModelExists($protected);
    }

    #[DataProvider('outcomes')]
    public function test_additive_machine_contract_and_log_correlation(string $outcome): void
    {
        $category = Category::factory()->create();
        $admin = User::factory()->admin()->create();
        $cause = new RuntimeException('secret SQLSTATE internal_table private_constraint');
        $failure = new CompetitionTransactionFailureException($outcome, null, $cause, operationFailures: [$cause]);
        $service = Mockery::mock(OfficialResultProtectedDeletionService::class);
        $service->shouldReceive('deleteCategory')->twice()->andThrow($failure);
        $this->app->instance(OfficialResultProtectedDeletionService::class, $service);
        Log::spy();
        Sanctum::actingAs($admin);
        $response = $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertStatus(500);
        $this->assertSame(['message', 'data', 'error'], array_keys($response->json()));
        $this->assertNull($response->json('data'));
        $operational = $response->json('error');
        $this->assertSame(['code', 'outcome', 'incident_id', 'retryable'], array_keys($operational));
        $this->assertSame('category_deletion_failed', $operational['code']);
        $this->assertSame($outcome, $operational['outcome']);
        $this->assertTrue(Str::isUuid($operational['incident_id']));
        $this->assertFalse($operational['retryable']);
        $response->assertDontSee('SQLSTATE')->assertDontSee('internal_table')->assertDontSee('private_constraint');
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $context['incident_id'] === $operational['incident_id'] && $context['exception'] === $failure
            && $context['outcome'] === $outcome && $context['operationFailures'] === [$cause]);
        $this->actingAs($admin, 'web')->delete(route('admin.categories.destroy', $category))
            ->assertHeader('X-Galotxas-Deletion-Outcome', $outcome)
            ->assertRedirect()->assertSessionHas('error')->assertSessionMissing('success')
            ->assertSessionHas('category_deletion_diagnostic', fn ($diagnostic) => $diagnostic['outcome'] === $outcome
                && Str::isUuid($diagnostic['incident_id']) && ! $diagnostic['retryable']);
    }
}
