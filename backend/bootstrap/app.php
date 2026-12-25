<?php

use App\Exceptions\CategoryArchivedException;
use App\Exceptions\CategoryEntryIntegrityException;
use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultHistoryDeletionBlockedException;
use App\Exceptions\OfficialResultMutationBlockedException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Http\Controllers\LivenessController;
use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\RejectLegacyBearer;
use App\Http\Middleware\SpaSessionMode;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$trustedProxiesValue = trim((string) env('TRUSTED_PROXIES', ''));
$trustedProxies = in_array($trustedProxiesValue, ['*', '**'], true)
    ? $trustedProxiesValue
    : array_values(array_filter(array_map(
        static fn (string $proxy): string => trim($proxy),
        explode(',', $trustedProxiesValue)
    )));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        then: static function (): void {
            Route::get('/up', LivenessController::class)
                ->name('liveness');
        },
    )
    ->withMiddleware(function (Middleware $middleware) use ($trustedProxies): void {
        $middleware->trimStrings(except: ['write_precondition']);
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->append(AddSecurityHeaders::class);
        $middleware->api(prepend: [SpaSessionMode::class]);
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: RejectLegacyBearer::class,
        );
        $middleware->preventRequestsDuringMaintenance(except: ['up']);

        if ($trustedProxies !== '' && $trustedProxies !== []) {
            $middleware->trustProxies(
                at: $trustedProxies,
                headers: Request::HEADER_X_FORWARDED_TRAEFIK,
            );
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ResultRevisionIntegrityException $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage(), 'data' => null], 409);
            }
            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                return response()->view('admin.errors.result-revision-integrity', ['message' => $exception->getMessage()], 409);
            }

            return back()->with('error', $exception->getMessage());
        });
        $exceptions->render(function (
            CategoryArchivedException|OfficialResultMutationBlockedException|OfficialResultHistoryDeletionBlockedException|CompetitiveHistoryDeletionBlockedException $exception,
            Request $request
        ) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'data' => null,
                ], 409);
            }

            return back()->with('error', $exception->getMessage());
        });

        $exceptions->render(function (CategoryEntryIntegrityException $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'errors' => [$exception->field => [$exception->getMessage()]],
                ], 422);
            }

            return back()->with('error', $exception->getMessage());
        });
    })->create();
