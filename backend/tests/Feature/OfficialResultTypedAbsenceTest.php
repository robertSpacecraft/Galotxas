<?php

namespace Tests\Feature;

use App\Exceptions\CupOfficializationNotReadyException;
use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Exceptions\NoCurrentCupOfficialResultException;
use App\Exceptions\NoCurrentLeagueOfficialResultException;
use App\Models\Category;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultLockService;
use App\Services\OfficialResultMutationGuard;
use App\Services\OfficialResultProtectedDeletionService;
use App\Services\ReopenCupResultService;
use App\Services\ReopenLeagueResultService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class OfficialResultTypedAbsenceTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public static function categoryIdentity(): array
    {
        return [['id'], ['bound-model']];
    }

    #[DataProvider('categoryIdentity')]
    public function test_deleted_category_identity_is_preserved_for_service_callers(string $identity): void
    {
        $category = Category::factory()->create();
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($category);
        try {
            DB::transaction(fn () => app(OfficialResultLockService::class)->lockCategoryAndCurrentOfficialResults(
                $identity === 'id' ? $category->id : $category,
            ));
            $this->fail('A missing category must throw the typed exception.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Category::class, $exception->getModel());
            $this->assertSame([$category->id], $exception->getIds());
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
    }

    public function test_existing_category_without_official_results_is_still_a_valid_lock_and_batch_skips_missing_ids(): void
    {
        $category = Category::factory()->create();
        DB::transaction(function () use ($category): void {
            $locks = app(OfficialResultLockService::class);
            $lock = $locks->lockCategoryAndCurrentOfficialResults($category);
            $this->assertSame($category->id, $lock->category->id);
            $this->assertTrue($lock->currentOfficialResults->isEmpty());
            $batch = $locks->lockCategoriesAndCurrentOfficialResults([$category->id + 1000, $category->id]);
            $this->assertSame([$category->id], $batch->map(fn ($item) => $item->category->id)->all());
        });
    }

    public function test_transaction_requirement_precedes_missing_category_detection(): void
    {
        $this->expectException(LogicException::class);
        app(OfficialResultLockService::class)->lockCategoryAndCurrentOfficialResults(999999);
    }

    public static function lifecycle(): array
    {
        return [
            [OfficializeLeagueResultService::class, LeagueOfficializationNotReadyException::class, 'officialize'],
            [OfficializeCupResultService::class, CupOfficializationNotReadyException::class, 'officialize'],
            [ReopenLeagueResultService::class, NoCurrentLeagueOfficialResultException::class, 'reopen'],
            [ReopenCupResultService::class, NoCurrentCupOfficialResultException::class, 'reopen'],
        ];
    }

    #[DataProvider('lifecycle')]
    public function test_existing_category_retains_its_legitimate_official_result_constraint(string $service, string $exception, string $method): void
    {
        $category = Category::factory()->create();
        $actor = User::factory()->admin()->create();
        $this->expectException($exception);
        app($service)->$method($category, $actor, 'Revisión administrativa');
    }

    public function test_unrelated_missing_match_is_not_mislabeled_as_a_missing_category(): void
    {
        try {
            DB::transaction(fn () => app(OfficialResultMutationGuard::class)->lockAndGuardMatch(999999));
            $this->fail('The match is absent.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(GameMatch::class, $exception->getModel());
            $this->assertSame([999999], $exception->getIds());
        }
    }

    public static function debugModes(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('debugModes')]
    public function test_category_not_found_json_retains_the_framework_response_in_both_debug_modes(bool $debug): void
    {
        config(['app.debug' => $debug]);
        $response = $this->actingAs(User::factory()->admin()->create())
            ->postJson('/api/v1/admin/categories/999999/entries', ['entry_type' => 'player', 'player_id' => 999999])
            ->assertNotFound();
        $message = 'No query results for model ['.Category::class.'] 999999';
        if ($debug) {
            $response->assertJsonPath('message', $message)
                ->assertJsonPath('exception', NotFoundHttpException::class)
                ->assertJsonStructure(['message', 'exception', 'file', 'line', 'trace']);
        } else {
            $response->assertExactJson(['message' => $message]);
        }
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('QueryException', $response->getContent());
    }
}
