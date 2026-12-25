<?php

namespace Tests\Feature;

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Http\Responses\CategoryDeletionResponse;
use App\Models\Category;
use App\Models\Player;
use App\Models\User;
use App\Models\Venue;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\Media\MediaObjectKeyGenerator;
use App\Services\Media\MediaPurpose;
use App\Services\Media\ResponsiveMediaStorage;
use App\Services\OfficialResultProtectedDeletionService;
use Illuminate\Cache\RateLimiter;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\InteractsWithSpaSession;
use Tests\Support\CategoryDeletionFaultPdo;
use Tests\TestCase;

class CategoryProtectedDeletionHttpTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesResultRevisionFixtures;
    use DatabaseTruncation;
    use InteractsWithSpaSession;

    #[DataProvider('decisions')]
    public function test_actual_api_and_blade_conflicts_are_atomic_and_visible(string $signal, string $message): void
    {
        $admin = User::factory()->admin()->create();
        $match = $this->revisionMatch();
        if ($signal === 'request') {
            DB::table('match_reschedule_requests')->insert([
                'game_match_id' => $match->id, 'user_id' => $admin->id, 'player_id' => Player::factory()->create()->id,
                'side' => 'home', 'requested_scheduled_date' => '2027-07-03 17:00:00',
                'requested_venue_id' => Venue::factory()->create()->id, 'status' => 'submitted',
            ]);
        } else {
            $match->update($signal === 'score' ? ['home_score' => 0] : ['status' => $signal]);
        }
        $category = $match->round->category;
        $before = $this->databaseRows();
        Sanctum::actingAs($admin);
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)
            ->assertConflict()->assertExactJson(['message' => $message, 'data' => null]);
        $this->assertSame($before, $this->databaseRows());
        $this->actingAs($admin)->from(route('admin.categories.show', $category))
            ->delete(route('admin.categories.destroy', $category))
            ->assertRedirect(route('admin.championships.categories', $category->championship_id))
            ->assertSessionHas('error', $message)->assertSessionMissing('success');
        $this->get(route('admin.championships.categories', $category->championship_id))
            ->assertOk()->assertSee($message)->assertSee('alert-danger', false)->assertDontSee('Categoría eliminada');
        $this->assertSame($before, $this->databaseRows());
    }

    public static function decisions(): array
    {
        return [['score', CategoryDeletionConflictException::PROTECTED_MESSAGE],
            ['postponed', CategoryDeletionConflictException::DEFERRED_MESSAGE],
            ['cancelled', CategoryDeletionConflictException::DEFERRED_MESSAGE],
            ['request', CategoryDeletionConflictException::DEFERRED_MESSAGE]];
    }

    public function test_category_delete_does_not_delete_or_reclassify_surviving_payments(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        foreach (['pending', 'not_required', 'paid', 'refunded', 'failed', 'legacy_unknown', 'PAID'] as $status) {
            $category = Category::factory()->create();
            $id = DB::table('championship_registration_requests')->insertGetId([
                'championship_id' => $category->championship_id, 'suggested_category_id' => $category->id,
                'user_id' => User::factory()->create()->id, 'player_id' => Player::factory()->create()->id,
                'payment_status' => $status,
            ]);
            $before = DB::table('championship_registration_requests')->find($id);
            $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertNoContent();
            $before->suggested_category_id = null;
            $this->assertEquals($before, DB::table('championship_registration_requests')->find($id));
        }
    }

    public function test_selected_spa_requires_csrf_and_admin_before_entering_the_service(): void
    {
        $this->enableSpaSession();
        $category = Category::factory()->create();
        $admin = User::factory()->admin()->create();
        [$csrf, $cookie] = $this->loginSpa($admin->email);
        $this->spaJson('DELETE', '/api/v1/admin/categories/'.$category->id,
            cookies: [config('spa_session.cookie') => $cookie])->assertStatus(419);
        $this->assertModelExists($category);
        $user = User::factory()->create();
        [$csrf, $cookie] = $this->loginSpa($user->email);
        $this->spaJson('DELETE', '/api/v1/admin/categories/'.$category->id,
            cookies: [config('spa_session.cookie') => $cookie], headers: ['X-CSRF-TOKEN' => $csrf])->assertForbidden();
        $this->assertModelExists($category);
    }

    public function test_uncertain_blade_feedback_is_visible_without_success_after_real_delete(): void
    {
        $category = Category::factory()->create();
        $this->actingAs(User::factory()->admin()->create());
        $pdo = new CategoryDeletionFaultPdo;
        $pdo->afterCommit = static fn () => throw new RuntimeException('secret lost COMMIT ACK');
        $original = DB::connection()->getPdo();
        DB::connection()->setPdo($pdo)->setReadPdo($pdo);
        try {
            $response = $this->from(route('admin.categories.show', $category))
                ->delete(route('admin.categories.destroy', $category))
                ->assertRedirect(route('admin.championships.categories', $category->championship_id))
                ->assertSessionHas('error', CategoryDeletionResponse::COMMIT_UNCERTAIN)->assertSessionMissing('success');
        } finally {
            DB::connection()->setPdo($original)->setReadPdo($original);
        }
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSee(CategoryDeletionResponse::COMMIT_UNCERTAIN)->assertSee('alert-danger', false)
            ->assertDontSee('Categoría eliminada')->assertDontSee('secret lost');
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
        $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn());
    }

    #[DataProvider('acceptModes')]
    public function test_spa_session_modes_and_effective_accept_keep_the_existing_negotiation(bool $spa, ?string $accept, bool $ajax): void
    {
        $this->enableSpaSession();
        config()->set('cache.default', 'database');
        app('cache')->forgetDriver('database');
        (function ($cache): void {
            $this->cache = $cache;
        })->call(app(RateLimiter::class), app('cache')->store('database'));
        $admin = User::factory()->admin()->create();
        $match = $this->revisionMatch();
        $match->update(['status' => 'postponed']);
        $uri = '/api/v1/admin/categories/'.$match->round->category_id;
        $this->withServerVariables(['HTTP_ACCEPT' => null]);
        $headers = $accept === null ? [] : ['Accept' => $accept];
        if ($ajax) {
            $headers['X-Requested-With'] = 'XMLHttpRequest';
        }
        if ($spa) {
            [$csrf, $cookie] = $this->loginSpa($admin->email);
            // Use call(), not json(), so absent Accept is truly absent on entry.
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            $response = $this->withCookies([config('spa_session.cookie') => $cookie])
                ->withHeaders([...$headers, 'Origin' => self::SPA_ORIGIN,
                    'X-Galotxas-Auth-Mode' => 'session', 'X-CSRF-TOKEN' => $csrf])
                ->delete($uri);
        } else {
            Sanctum::actingAs($admin);
            $response = $this->withHeaders($headers)->delete($uri);
        }
        // Selected SPA mode supplies JSON only when Accept was absent/non-JSON.
        $json = $spa || $accept === 'application/json' || $ajax;
        if ($json) {
            $response->assertConflict()->assertExactJson([
                'message' => CategoryDeletionConflictException::DEFERRED_MESSAGE, 'data' => null,
            ]);
        } else {
            $response->assertRedirect()->assertSessionHas('error', CategoryDeletionConflictException::DEFERRED_MESSAGE)
                ->assertSessionMissing('success');
        }
        $this->assertDatabaseHas('categories', ['id' => $match->round->category_id]);
        $this->assertSame(0, DB::transactionLevel());
        $this->flushHeaders();
        // A second real unit must resolve restored facade/Eloquent/cache references.
        $empty = Category::factory()->create();
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($empty);
        $this->assertModelMissing($empty);
        if ($spa) {
            $this->assertGreaterThan(0, DB::table('sessions')->count());
            $this->spaJson('GET', '/api/v1/me', cookies: [config('spa_session.cookie') => $this->spaCookie($response) ?? $cookie])->assertOk();
        }
    }

    public static function acceptModes(): array
    {
        $cases = [];
        foreach ([false, true] as $spa) {
            foreach ([null, '*/*', 'text/html', 'application/json'] as $accept) {
                $cases[] = [$spa, $accept, false];
            }
            $cases[] = [$spa, null, true];
        }

        return $cases;
    }

    public function test_real_spa_and_blade_success_preserve_session_and_response_contracts(): void
    {
        $this->enableSpaSession();
        $admin = User::factory()->admin()->create();
        [$csrf, $cookie] = $this->loginSpa($admin->email);
        $category = Category::factory()->create();
        $response = $this->spaJson('DELETE', '/api/v1/admin/categories/'.$category->id,
            cookies: [config('spa_session.cookie') => $cookie], headers: ['X-CSRF-TOKEN' => $csrf])
            ->assertNoContent();
        $this->assertModelMissing($category);
        $this->spaJson('GET', '/api/v1/me', cookies: [config('spa_session.cookie') => $this->spaCookie($response)])->assertOk();
        $this->flushHeaders();
        $empty = Category::factory()->create();
        $this->app['auth']->shouldUse('web');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->actingAs($admin, 'web')->delete(route('admin.categories.destroy', $empty))
            ->assertRedirect(route('admin.championships.categories', $empty->championship_id))
            ->assertSessionHas('success', 'Categoría eliminada')->assertSessionMissing('error');
        $this->assertModelMissing($empty);
    }

    #[DataProvider('technicalOutcomes')]
    public function test_typed_diagnostics_are_mapped_without_sql_disclosure_or_message_parsing(string $outcome, string $message, string $diagnostic): void
    {
        $category = Category::factory()->create();
        Sanctum::actingAs(User::factory()->admin()->create());
        $original = new CategoryDeletionConflictException(CompetitiveHistoryOutcome::DEFER_PRODUCT);
        $secret = new RuntimeException('SQLSTATE[23000] 1451 secret_table private_constraint');
        $failure = new CompetitionTransactionFailureException(
            $outcome, $diagnostic === 'sql' ? 1451 : null, $original,
            cleanupFailures: $diagnostic === 'cleanup' ? ['step' => $secret] : [],
            compensationFailures: $diagnostic === 'compensation' ? [['connection' => 'mariadb', 'level' => 1, 'callback' => 0, 'exception' => $secret]] : [],
            rollbackFailure: $diagnostic === 'rollback' ? $secret : null,
            databaseErrorSource: $diagnostic === 'sql' ? 'e6_connection' : null,
            operationFailures: $diagnostic === 'distinct' ? [$original, $secret] : [$original],
        );
        $service = Mockery::mock(OfficialResultProtectedDeletionService::class);
        $service->shouldReceive('deleteCategory')->once()->with(Mockery::on(fn ($model) => $model->is($category)))->andThrow($failure);
        $this->app->instance(OfficialResultProtectedDeletionService::class, $service);
        Log::spy();
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)
            ->assertStatus(500)->assertJson(['message' => $message, 'data' => null, 'error' => ['outcome' => $outcome, 'retryable' => false]])
            ->assertDontSee('SQLSTATE')->assertDontSee('1451')->assertDontSee('secret_table')->assertDontSee('private_constraint');
        Log::shouldHaveReceived('error')->once()->withArgs(function ($label, $context) use ($failure): bool {
            foreach (['outcome', 'databaseError', 'databaseErrorSource', 'operationFailures',
                'compensationFailures', 'rollbackFailure', 'cleanupFailures'] as $field) {
                $this->assertSame($failure->{$field}, $context[$field]);
            }

            return $context['exception'] === $failure;
        });
    }

    public static function technicalOutcomes(): array
    {
        return [
            ['rolled_back', CategoryDeletionResponse::ROLLED_BACK, 'sql'],
            ['rolled_back', CategoryDeletionResponse::ROLLED_BACK, 'compensation'],
            ['rolled_back', CategoryDeletionResponse::ROLLED_BACK, 'cleanup'],
            ['rolled_back', CategoryDeletionResponse::ROLLED_BACK, 'distinct'],
            ['rollback_unconfirmed', CategoryDeletionResponse::ROLLBACK_UNCONFIRMED, 'rollback'],
            ['commit_uncertain', CategoryDeletionResponse::COMMIT_UNCERTAIN, 'distinct'],
            ['committed', CategoryDeletionResponse::COMMITTED, 'cleanup'],
        ];
    }

    public function test_logging_failure_cannot_replace_the_confirmed_commit_response(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $category = Category::factory()->create();
        $cause = new RuntimeException('controlled post-ACK failure');
        $service = Mockery::mock(OfficialResultProtectedDeletionService::class);
        $service->shouldReceive('deleteCategory')->once()->andThrow(new CompetitionTransactionFailureException(
            'committed', null, $cause, cleanupFailures: ['controlled' => $cause], operationFailures: [$cause],
        ));
        $this->app->instance(OfficialResultProtectedDeletionService::class, $service);
        Log::shouldReceive('error')->once()->andThrow(new RuntimeException('secret logging adapter failure'));
        $log = tempnam(sys_get_temp_dir(), 'e6-category-error-');
        $originalLog = ini_set('error_log', $log);
        try {
            $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertStatus(500)
                ->assertJson(['message' => CategoryDeletionResponse::COMMITTED, 'data' => null, 'error' => ['outcome' => 'committed', 'retryable' => false]])
                ->assertDontSee('secret logging');
            $diagnostics = file_get_contents($log);
            $this->assertStringContainsString('"outcome":"committed"', $diagnostics);
            $this->assertStringContainsString('controlled post-ACK failure', $diagnostics);
            $this->assertStringContainsString('secret logging adapter failure', $diagnostics);
            $this->assertLessThan(131072, strlen($diagnostics));
        } finally {
            ini_set('error_log', $originalLog);
            unlink($log);
        }
    }

    public function test_real_delete_rollback_and_lost_commit_ack_have_controlled_http_responses(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        foreach (['rollback', 'lost-ack'] as $fault) {
            $category = Category::factory()->create();
            $pdo = new CategoryDeletionFaultPdo;
            $original = DB::connection()->getPdo();
            if ($fault === 'rollback') {
                $pdo->afterDelete = static fn () => throw new RuntimeException('SQLSTATE private_table private_constraint');
            } else {
                $pdo->afterCommit = static fn () => throw new RuntimeException('COMMIT ACK lost injection');
            }
            DB::connection()->setPdo($pdo)->setReadPdo($pdo);
            try {
                $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertStatus(500)
                    ->assertJson(['message' => $fault === 'rollback' ? CategoryDeletionResponse::ROLLED_BACK : CategoryDeletionResponse::COMMIT_UNCERTAIN, 'data' => null, 'error' => ['outcome' => $fault === 'rollback' ? 'rolled_back' : 'commit_uncertain']]);
            } finally {
                DB::connection()->setPdo($original)->setReadPdo($original);
            }
            $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
            $this->assertSame($fault === 'rollback' ? 1 : 0, (int) $observer->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn());
            $this->assertSame(1, $pdo->deletes);
        }
    }

    public function test_acknowledged_delete_with_throwing_media_callback_reports_committed_without_retry(): void
    {
        config()->set('media.disk', 'media_local');
        Storage::fake('media_local');
        $category = Category::factory()->create(['image_path' => 'banners/'.str_repeat('a', 32).'.png']);
        // A managed legacy identity has a post-COMMIT deletion callback.
        $key = app(MediaObjectKeyGenerator::class)->generate(MediaPurpose::Banner, 'png');
        $category->update(['image_path' => $key]);
        Storage::disk('media_local')->put($key, 'cover');
        $media = Mockery::mock(ResponsiveMediaStorage::class);
        $media->shouldReceive('deleteSet')->once()->andThrow(new RuntimeException('controlled callback failure'));
        $this->app->instance(ResponsiveMediaStorage::class, $media);
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertStatus(500)
            ->assertJson(['message' => CategoryDeletionResponse::COMMITTED, 'data' => null, 'error' => ['outcome' => 'committed', 'retryable' => false]]);
        $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
        $this->assertSame(0, (int) $observer->query('SELECT COUNT(*) FROM categories WHERE id='.(int) $category->id)->fetchColumn());
        Storage::disk('media_local')->assertExists($key);
    }

    public function test_authoritative_disappearance_after_binding_is_http_404(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());
        $category = Category::factory()->create();
        $other = Category::factory()->create();
        Route::bind('category', function ($id) {
            $bound = Category::query()->findOrFail($id);
            $observer = new PDO('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test');
            $observer->exec('DELETE FROM categories WHERE id='.(int) $id);

            return $bound;
        });
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertNotFound();
        $this->assertModelExists($other);
    }

    private function databaseRows(): array
    {
        $tables = ['categories', 'rounds', 'game_matches', 'category_entries', 'category_registrations',
            'teams', 'match_result_reports', 'match_reschedule_requests', 'game_match_result_revisions'];
        $rows = [];
        foreach ($tables as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $rows;
    }
}
