<?php

namespace Tests\Feature;

use App\Exceptions\AncestorDeletionConflictException;
use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Http\Responses\AncestorDeletionResponse;
use App\Models\CategoryOfficialResult;
use App\Models\Championship;
use App\Models\User;
use App\Services\CompetitionHistory\CompetitiveHistoryOutcome;
use App\Services\Media\ResponsiveMediaStorage;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAncestorDeletionFixtures;
use Tests\Concerns\CreatesResultRevisionFixtures;
use Tests\Concerns\InteractsWithSpaSession;
use Tests\Support\AncestorDeletionFaultPdo;
use Tests\TestCase;

class AncestorProtectedDeletionHttpTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAncestorDeletionFixtures;
    use CreatesResultRevisionFixtures;
    use DatabaseTruncation;
    use InteractsWithSpaSession;

    public static function routes(): array
    {
        return [['championship', 'api'], ['championship', 'blade'], ['season', 'api'], ['season', 'blade']];
    }

    private function uri(string $kind, string $channel, int $id): string
    {
        return ($channel === 'api' ? '/api/v1/admin/' : '/admin/').($kind === 'season' ? 'seasons' : 'championships').'/'.$id;
    }

    #[DataProvider('routes')]
    public function test_success_and_missing_binding_keep_the_current_four_endpoint_contracts(string $kind, string $channel): void
    {
        $f = $this->ancestorFixture($kind);
        $this->actingAs(User::factory()->admin()->create());
        $uri = $this->uri($kind, $channel, $f['root']->id);
        $response = $channel === 'api' ? $this->deleteJson($uri) : $this->delete($uri);
        if ($channel === 'api') {
            $response->assertNoContent();
            $this->assertSame('', $response->getContent());
        } else {
            $response->assertRedirect($kind === 'season' ? route('admin.seasons.index') : route('admin.seasons.championships', $f['season']->id))
                ->assertSessionHas('success', $kind === 'season' ? 'Temporada eliminada.' : 'Campeonato eliminado correctamente.');
        }
        $this->assertModelMissing($f['root']);
        ($channel === 'api' ? $this->deleteJson($uri) : $this->delete($uri))->assertNotFound();
    }

    #[DataProvider('routes')]
    public function test_missing_root_after_binding_keeps_standard_typed_404(string $kind, string $channel): void
    {
        config(['app.debug' => false]);
        $f = $this->ancestorFixture($kind);
        $this->actingAs(User::factory()->admin()->create());
        $observer = $this->ancestorObserver();
        $pdo = new AncestorDeletionFaultPdo;
        $pdo->afterBegin = static function () use ($observer, $f): void {
            // Controlled committed disappearance after HTTP binding, before root X.
            $observer->exec('DELETE FROM '.$f['root']->getTable().' WHERE id='.$f['root']->id);
        };
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        try {
            $uri = $this->uri($kind, $channel, $f['root']->id);
            $response = $channel === 'api' ? $this->deleteJson($uri) : $this->delete($uri);
            $response->assertNotFound();
            if ($channel === 'api') {
                $response->assertExactJson(['message' => 'No query results for model ['.$f['root']::class.'] '.$f['root']->id]);
            }
            $this->assertSame(0, $pdo->deletes);
            $this->assertSame(0, $pdo->commits);
            $this->assertSame(1, $pdo->rollbacks);
        } finally {
            $owner->setPdo($original)->setReadPdo($original);
        }
    }

    #[DataProvider('routes')]
    public function test_authentication_role_and_activity_are_required(string $kind, string $channel): void
    {
        $f = $this->ancestorFixture($kind);
        $uri = $this->uri($kind, $channel, $f['root']->id);
        if ($channel === 'api') {
            $this->deleteJson($uri)->assertUnauthorized();
        } else {
            $this->delete($uri)->assertRedirect(route('admin.login'));
        }
        $this->actingAs(User::factory()->create());
        ($channel === 'api' ? $this->deleteJson($uri) : $this->delete($uri))->assertForbidden();
        $this->actingAs(User::factory()->admin()->create(['active' => false]));
        if ($channel === 'api') {
            $this->deleteJson($uri)->assertForbidden();
        } else {
            $this->delete($uri)->assertRedirect(route('admin.login'));
        }
        $this->assertModelExists($f['root']);
    }

    public static function conflicts(): array
    {
        $cases = [];
        foreach (self::routes() as [$kind, $channel]) {
            foreach (['protected', 'deferred', 'payment', 'official', 'reopened'] as $signal) {
                $cases[] = [$kind, $channel, $signal];
            }
        }

        return $cases;
    }

    #[DataProvider('conflicts')]
    public function test_conflicts_are_atomic_sanitized_and_visible_in_blade(string $kind, string $channel, string $signal): void
    {
        $f = $this->ancestorFixture($kind);
        $this->actingAs(User::factory()->admin()->create());
        if ($signal === 'protected') {
            $this->revisionMatch($f['category'])->update(['home_score' => 0]);
            $message = (new AncestorDeletionConflictException(CompetitiveHistoryOutcome::DENY_PROTECTED, $kind))->getMessage();
        } elseif ($signal === 'deferred') {
            $this->revisionMatch($f['category'])->update(['status' => 'postponed']);
            $message = CategoryDeletionConflictException::DEFERRED_MESSAGE;
        } elseif ($signal === 'payment') {
            $this->registrationRequest($f['championship']->id, 'legacy_unknown');
            $message = CategoryDeletionConflictException::DEFERRED_MESSAGE;
        } else {
            ($signal === 'reopened' ? CategoryOfficialResult::factory()->reopened() : CategoryOfficialResult::factory())
                ->create(['category_id' => $f['category']->id]);
            $message = ($signal === 'official' ? new OfficialResultMutationBlockedException : new OfficialResultHistoryDeletionBlockedException)->getMessage();
        }
        $before = $this->ancestorSnapshot();
        $uri = $this->uri($kind, $channel, $f['root']->id);
        $response = $channel === 'api' ? $this->deleteJson($uri) : $this->from($uri)->delete($uri);
        if ($channel === 'api') {
            $response->assertConflict()->assertExactJson(['message' => $message, 'data' => null]);
        } else {
            $destination = $kind === 'season' ? route('admin.seasons.index') : route('admin.seasons.championships', $f['season']->id);
            $response->assertRedirect($destination)->assertSessionHas('error', $message)->assertSessionMissing('success');
            $this->get($destination)->assertOk()->assertSee($message)->assertSee('alert-danger', false);
        }
        $this->assertSame($before, $this->ancestorSnapshot());
        $this->assertStringNotContainsString('legacy_unknown', $response->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    public static function acceptModes(): array
    {
        $cases = [];
        foreach (['championship', 'season'] as $kind) {
            foreach ([false, true] as $spa) {
                foreach ([null, '*/*', 'text/html', 'application/json'] as $accept) {
                    $cases[] = [$kind, $spa, $accept];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('acceptModes')]
    public function test_effective_accept_and_selected_spa_negotiation_are_preserved(string $kind, bool $spa, ?string $accept): void
    {
        $this->enableSpaSession();
        $f = $this->ancestorFixture($kind);
        $this->registrationRequest($f['championship']->id, 'paid');
        $admin = User::factory()->admin()->create();
        $headers = $accept === null ? [] : ['Accept' => $accept];
        $this->withServerVariables(['HTTP_ACCEPT' => null]);
        if ($spa) {
            [$csrf, $cookie] = $this->loginSpa($admin->email);
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $this->app['session']->forgetDrivers();
            $this->app->forgetInstance('session.store');
            $this->withCookies([config('spa_session.cookie') => $cookie])
                ->withHeaders([...$headers, 'Origin' => self::SPA_ORIGIN, 'X-Galotxas-Auth-Mode' => 'session', 'X-CSRF-TOKEN' => $csrf]);
        } else {
            Sanctum::actingAs($admin);
            $this->withHeaders($headers);
        }
        $response = $this->delete($this->uri($kind, 'api', $f['root']->id));
        if ($spa || $accept === 'application/json') {
            $response->assertConflict()->assertExactJson(['message' => CategoryDeletionConflictException::DEFERRED_MESSAGE, 'data' => null]);
        } else {
            $response->assertRedirect()->assertSessionHas('error', CategoryDeletionConflictException::DEFERRED_MESSAGE)->assertSessionMissing('success');
        }
        $this->assertModelExists($f['root']);
        $this->assertSame(0, DB::transactionLevel());
    }

    #[DataProvider('ancestors')]
    public function test_spa_success_csrf_and_authorization_gates(string $kind): void
    {
        $this->enableSpaSession();
        $f = $this->ancestorFixture($kind);
        $uri = $this->uri($kind, 'api', $f['root']->id);
        $admin = User::factory()->admin()->create();
        [$csrf, $cookie] = $this->loginSpa($admin->email);
        $this->spaJson('DELETE', $uri, cookies: [config('spa_session.cookie') => $cookie])->assertStatus(419);
        $this->assertModelExists($f['root']);
        $response = $this->spaJson('DELETE', $uri, cookies: [config('spa_session.cookie') => $cookie], headers: ['X-CSRF-TOKEN' => $csrf])->assertNoContent();
        $this->spaJson('GET', '/api/v1/me', cookies: [config('spa_session.cookie') => $this->spaCookie($response)])->assertOk();
        $other = $this->ancestorFixture($kind);
        $user = User::factory()->create();
        [$csrf, $cookie] = $this->loginSpa($user->email);
        $this->spaJson('DELETE', $this->uri($kind, 'api', $other['root']->id), cookies: [config('spa_session.cookie') => $cookie], headers: ['X-CSRF-TOKEN' => $csrf])->assertForbidden();
        $this->assertModelExists($other['root']);
    }

    public static function technicalCases(): array
    {
        $cases = [];
        foreach (self::routes() as [$kind, $channel]) {
            foreach (['not_started', 'rolled_back', 'rollback_unconfirmed', 'commit_uncertain', 'committed'] as $outcome) {
                $cases[] = [$kind, $channel, $outcome];
            }
        }

        return $cases;
    }

    #[DataProvider('technicalCases')]
    public function test_all_five_diagnostics_follow_the_real_transaction_outcome(string $kind, string $channel, string $outcome): void
    {
        config(['app.debug' => false, 'media.disk' => 'media_local']);
        Storage::fake('media_local');
        $f = $this->ancestorFixture($kind);
        $key = $this->ancestorCover($f['root']);
        $this->actingAs(User::factory()->admin()->create());
        $pdo = new AncestorDeletionFaultPdo;
        $private = static fn () => throw new RuntimeException('private failure SQLSTATE not for client');
        if ($outcome === 'rolled_back' || $outcome === 'rollback_unconfirmed') {
            $pdo->afterDelete = $private;
        }
        if ($outcome === 'rollback_unconfirmed') {
            $pdo->beforeRollback = $private;
        }
        if ($outcome === 'commit_uncertain') {
            $pdo->afterCommit = $private;
        }
        if ($outcome === 'committed') {
            $storage = Mockery::mock(app(ResponsiveMediaStorage::class))->makePartial();
            $storage->shouldReceive('deleteSet')->once()->andReturnUsing($private);
            app()->instance(ResponsiveMediaStorage::class, $storage);
            Log::shouldReceive('error')->once()->andThrow(new RuntimeException('private logging failure'));
        }
        $owner = DB::connection();
        $original = $owner->getPdo();
        $owner->setPdo($pdo)->setReadPdo($pdo);
        if ($outcome === 'not_started') {
            DB::beginTransaction();
        }
        try {
            $uri = $this->uri($kind, $channel, $f['root']->id);
            $response = $channel === 'api' ? $this->deleteJson($uri) : $this->delete($uri);
        } finally {
            $pdo->beforeRollback = null;
            if ($outcome === 'not_started') {
                DB::rollBack();
            } elseif ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $owner->setPdo($original)->setReadPdo($original);
        }
        if ($channel === 'api') {
            $response->assertStatus(500)->assertJsonPath('message', AncestorDeletionResponse::message($kind, $outcome))
                ->assertJsonPath('data', null)->assertJsonPath('error.code', $kind.'_deletion_failed')
                ->assertJsonPath('error.outcome', $outcome)->assertJsonPath('error.retryable', false);
            $this->assertTrue(Str::isUuid($response->json('error.incident_id')));
        } else {
            $response->assertRedirect()->assertSessionHas('ancestor_deletion_diagnostic.outcome', $outcome)
                ->assertSessionHas('ancestor_deletion_diagnostic.code', $kind.'_deletion_failed')->assertSessionMissing('success');
            $this->assertSame($outcome, $response->headers->get('X-Galotxas-Deletion-Outcome'));
            $this->get($response->headers->get('Location'))->assertOk()->assertSee(AncestorDeletionResponse::message($kind, $outcome));
        }
        $this->assertStringNotContainsString('private failure', $response->getContent());
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $deleted = in_array($outcome, ['commit_uncertain', 'committed'], true);
        $this->assertSame($deleted ? 0 : 1, (int) $this->ancestorObserver()->query('SELECT COUNT(*) FROM '.$f['root']->getTable().' WHERE id='.$f['root']->id)->fetchColumn());
        Storage::disk('media_local')->assertExists($key);
        $this->assertLessThanOrEqual(1, $pdo->deletes);
    }

    public function test_committed_failure_with_parent_absent_uses_safe_existing_blade_destination(): void
    {
        config(['media.disk' => 'media_local']);
        Storage::fake('media_local');
        $root = Championship::factory()->create();
        $this->ancestorCover($root);
        $this->actingAs(User::factory()->admin()->create());
        $storage = Mockery::mock(app(ResponsiveMediaStorage::class))->makePartial();
        $storage->shouldReceive('deleteSet')->once()->andReturnUsing(function () use ($root): void {
            // Controlled post-ACK callback, no new production event/listener.
            DB::table('seasons')->where('id', $root->season_id)->delete();
            throw new RuntimeException('private post-commit failure');
        });
        app()->instance(ResponsiveMediaStorage::class, $storage);
        $this->delete($this->uri('championship', 'blade', $root->id))->assertRedirect(route('admin.seasons.index'))
            ->assertSessionHas('ancestor_deletion_diagnostic.outcome', 'committed')->assertSessionMissing('success');
        $this->get(route('admin.seasons.index'))->assertOk()->assertSee(AncestorDeletionResponse::message('championship', 'committed'));
    }
}
