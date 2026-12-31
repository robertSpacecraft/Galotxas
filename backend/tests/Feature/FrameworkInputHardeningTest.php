<?php

namespace Tests\Feature;

use App\Http\Requests\LeagueWithdrawalRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithSpaSession;
use Tests\TestCase;

/** Entradas hostiles que Laravel 12.69.0 no acotaba y que alcanzan rutas de Galotxas (ADR-069). */
class FrameworkInputHardeningTest extends TestCase
{
    use InteractsWithSpaSession;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    public function test_deeply_nested_json_keys_are_rejected_before_authentication(): void
    {
        // Algo más de 1 MB de cuerpo, cuyos prefijos de clave acumulados superarían 300 MB.
        $key = str_repeat('k', 2500);
        $body = str_repeat('{"'.$key.'":', 500).'1'.str_repeat('}', 500);
        $started = hrtime(true);
        $this->call('POST', '/api/v1/auth/login', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body)
            ->assertStatus(413);
        $this->assertBounded($started);
    }

    public static function emailRoutes(): array
    {
        return [
            ['/api/v1/auth/session/login'], ['/api/v1/auth/session/register'],
            ['/api/v1/auth/forgot-password'], ['/api/v1/contact-requests'],
        ];
    }

    #[DataProvider('emailRoutes')]
    public function test_oversized_unicode_email_is_a_bounded_validation_error(string $route): void
    {
        $this->enableSpaSession();
        config()->set('contact.form_enabled', true);
        config()->set('contact.notification', ['to' => 'contacto@example.test', 'from' => 'no-reply@example.test'] + config('contact.notification'));
        [$csrf, $session] = $this->bootstrapSpaSession();
        $started = hrtime(true);
        $this->spaJson('POST', $route, ['email' => 'a@'.str_repeat('ñ', 1_000_000).'.es'],
            [config('spa_session.cookie') => $session], ['X-CSRF-TOKEN' => $csrf])
            ->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertBounded($started);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_extreme_exponent_is_bounded_and_writes_nothing(): void
    {
        // Laravel corta el cálculo con MathException (500) en lugar de devolver un error de validación.
        // Solo es alcanzable con una petición manipulada desde administración.
        $this->actingAs(User::factory()->admin()->create(['active' => true]));
        $started = hrtime(true);
        $this->post(route('admin.school.levels.store'), ['minimum_age' => '1e999999999', 'maximum_age' => '1e-999999999'])
            ->assertSessionMissing('success');
        $this->assertBounded($started);
        $this->assertDatabaseCount('school_levels', 0);
    }

    public function test_large_or_malformed_id_lists_are_bounded_and_still_detect_duplicates(): void
    {
        $request = new LeagueWithdrawalRequest;
        $request->setRouteResolver(static fn () => null);
        $rules = ['legacy_annulled_ids.*' => $request->rules()['legacy_annulled_ids.*']];
        $started = hrtime(true);
        $this->assertTrue(Validator::make(['legacy_annulled_ids' => array_fill(0, 3000, 'x')], $rules)->fails());
        $this->assertTrue(Validator::make(['legacy_annulled_ids' => range(1, 3000)], $rules)->passes());
        $this->assertBounded($started);
        $this->assertTrue(Validator::make(['legacy_annulled_ids' => [7, '7']], $rules)->fails());
        $this->assertTrue(Validator::make(['legacy_annulled_ids' => ["\xff" => 7, "\xfe" => 7]], $rules)->fails());
        $this->assertTrue(Validator::make(['legacy_annulled_ids' => ['' => 'x']], $rules)->fails());
    }

    public function test_text_cannot_hide_an_uploaded_file_with_the_same_name(): void
    {
        $user = User::factory()->create(['active' => true]);
        Sanctum::actingAs($user);
        $this->call('POST', '/api/v1/me/profile-photo', ['photo' => 'texto'], [],
            ['photo' => UploadedFile::fake()->image('a.jpg', 600, 600)], ['HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('photo');
    }

    public function test_trusted_proxy_keeps_https_and_discards_a_hostile_prefix(): void
    {
        // Misma configuración que bootstrap/app.php con TRUSTED_PROXIES=*.
        TrustProxies::at('*');
        TrustProxies::withHeaders(Request::HEADER_X_FORWARDED_TRAEFIK);
        Route::get('/_proxy', static fn (Request $request) => [$request->isSecure(), url('/admin/login')]);
        $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'api.example.test', 'X-Forwarded-Port' => '443'];
        $expected = [true, 'https://api.example.test/admin/login'];
        $this->withHeaders($headers)->getJson('/_proxy')->assertExactJson($expected);
        foreach (['//evil.example', '/x"><script>', 'https://evil.example', "/a\tb"] as $prefix) {
            $this->withHeaders([...$headers, 'X-Forwarded-Prefix' => $prefix])->getJson('/_proxy')->assertExactJson($expected);
        }
    }

    private function assertBounded(int $started): void
    {
        $this->assertLessThan(5.0, (hrtime(true) - $started) / 1e9);
    }
}
