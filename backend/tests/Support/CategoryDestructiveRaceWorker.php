<?php

declare(strict_types=1);

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\GameMatch;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\GenerateCupService;
use App\Services\MatchResultService;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultProtectedDeletionService;
use App\Services\ReopenCupResultService;
use App\Services\ReopenLeagueResultService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\CategoryConcurrencyPdo;
use Tests\Support\CompetitionWriterActions;
use Tests\Support\MonotonicDeadline;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Disposable MariaDB worker only');
}
$payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$directory = $payload['directory'];
$signal = static function (string $name, mixed $value) use ($directory): void {
    file_put_contents($directory.'/'.$name.'.tmp', json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    rename($directory.'/'.$name.'.tmp', $directory.'/'.$name);
};
$wait = static function (string $name) use ($directory): void {
    $deadline = MonotonicDeadline::start(20);
    while (! is_file($directory.'/'.$name)) {
        if ($deadline->isAtOrAfter()) {
            throw new RuntimeException('Bounded worker wait expired: '.$name);
        }
        usleep(10000);
    }
};
$pdo = new CategoryConcurrencyPdo;
DB::connection()->setPdo($pdo)->setReadPdo($pdo);
DB::statement('SET SESSION innodb_lock_wait_timeout=15');
$mediaDeletes = [];
config(['media.disk' => 'e6_race', 'filesystems.disks.e6_race' => ['driver' => 'local', 'root' => $payload['media_root'], 'throw' => true]]);
$real = Storage::disk('e6_race');
$disk = Mockery::mock($real)->makePartial();
$disk->shouldReceive('delete')->andReturnUsing(function ($key) use ($real, &$mediaDeletes) {
    $mediaDeletes[] = $key;

    return $real->delete($key);
});
Storage::set('e6_race', $disk);
$operationalDiagnostics = [];
$reportedExceptions = [];
Log::listen(static function ($event) use (&$operationalDiagnostics, &$reportedExceptions): void {
    $context = $event->context;
    if (($context['exception'] ?? null) instanceof Throwable) {
        $exception = $context['exception'];
        $reportedExceptions[] = ['class' => $exception::class, 'message' => $exception->getMessage(),
            'trace' => $exception->getTraceAsString(), 'previous_class' => $exception->getPrevious() ? $exception->getPrevious()::class : null];
    }
    if (isset($context['outcome'], $context['incident_id'])) {
        $operationalDiagnostics[] = [
            'incident_id' => $context['incident_id'], 'outcome' => $context['outcome'],
            'databaseError' => $context['databaseError'], 'databaseErrorSource' => $context['databaseErrorSource'],
            'operationFailures' => array_map(static fn ($e) => ['class' => $e::class, 'message' => $e->getMessage()], $context['operationFailures']),
            'compensationFailures' => count($context['compensationFailures']),
            'cleanupFailures' => count($context['cleanupFailures']),
            'rollbackFailure' => $context['rollbackFailure']?->getMessage(),
        ];
    }
});
$identity = AncestorConcurrencyPdo::identity($pdo);
$id = (int) $identity['connection'];
$held = false;
$pdo->afterStatement = static function ($sql) use ($payload, $signal, $wait, &$held): void {
    if (($payload['hold'] ?? false) && ! $held && ((str_contains($sql, 'from `'.($payload['barrier_table'] ?? 'categories').'`') && str_contains($sql, 'for update'))
        || ($payload['operation'] === 'foreign-fk' && str_starts_with($sql, 'update `game_matches`')))) {
        $held = true;
        $signal('holding', ['sql' => $sql]);
        $wait('release');
    }
};
$outcome = [];
$httpFailure = null;
// Observe the framework's final typed exception without changing its response.
app(ExceptionHandler::class)->respondUsing(static function ($response, $exception) use (&$httpFailure) {
    $missing = $exception instanceof ModelNotFoundException ? $exception : $exception->getPrevious();
    $httpFailure = ['class' => $exception::class,
        'missing_model' => $missing instanceof ModelNotFoundException ? $missing->getModel() : null,
        'missing_ids' => $missing instanceof ModelNotFoundException ? $missing->getIds() : []];

    return $response;
});
try {
    $signal('ready', $identity);
    $wait('start');
    if ($payload['operation'] === 'writer-http') {
        config(['app.debug' => false]);
        Auth::guard('web')->setUser(User::findOrFail($payload['user']));
        $request = Request::create($payload['route'], $payload['method'] ?? 'POST', $payload['data'] ?? [],
            server: ['HTTP_ACCEPT' => $payload['accept']]);
        $kernel = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $outcome = ['status' => 'http', 'http' => $response->getStatusCode(),
            'json' => json_decode($response->getContent(), true),
            'content_type' => $response->headers->get('Content-Type'),
            'leaks_sql_or_exception_details' => str_contains($response->getContent(), 'SQLSTATE')
                || str_contains($response->getContent(), 'QueryException')
                || str_contains($response->getContent(), 'ItemNotFoundException'),
            'flash' => $request->hasSession() ? $request->session()->all() : null];
    } elseif ($payload['operation'] === 'report-http') {
        config(['app.debug' => false]);
        Auth::guard('web')->setUser(User::findOrFail($payload['user']));
        $request = Request::create('/api/v1/matches/'.$payload['match'].'/submit-result', 'POST',
            ['home_score' => 10, 'away_score' => 0, 'confirmed' => true], server: ['HTTP_ACCEPT' => 'application/json']);
        $kernel = app(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $outcome = ['status' => 'http', 'http' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)];
    } elseif ($payload['operation'] === 'delete') {
        if (($payload['http'] ?? 'service') === 'service') {
            app(OfficialResultProtectedDeletionService::class)->deleteCategory(Category::findOrFail($payload['category']));
            $outcome = ['status' => 'ok'];
        } else {
            Auth::guard('web')->setUser(User::findOrFail($payload['admin']));
            $api = $payload['http'] === 'api';
            $request = Request::create(($api ? '/api/v1/admin/categories/' : '/admin/categories/').$payload['category'], 'DELETE', server: [
                'HTTP_ACCEPT' => $api ? 'application/json' : 'text/html',
            ]);
            $kernel = app(HttpKernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            $outcome = ['status' => 'http', 'http' => $response->getStatusCode(),
                'json' => $api ? json_decode($response->getContent(), true) : null,
                'flash' => $request->hasSession() ? $request->session()->all() : null];
        }
    } elseif ($payload['operation'] === 'withdraw') {
        $args = $payload['withdrawal'];
        $args['actor'] = User::findOrFail($args['actor']);
        app(CategoryEntryWithdrawalService::class)->confirm(...$args);
    } elseif ($payload['operation'] === 'reset') {
        $match = GameMatch::findOrFail($payload['match']);
        app(MatchResultService::class)->updateFromAdmin($match, $payload['category'], CarbonImmutable::parse('2027-07-02 17:00:00'),
            $payload['venue'], 'scheduled', null, null, User::findOrFail($payload['user']), $payload['write_precondition']);
    } elseif ($payload['operation'] === 'officialize') {
        app(OfficializeLeagueResultService::class)->officialize($payload['category'], User::findOrFail($payload['user']));
    } elseif ($payload['operation'] === 'officialize-cup') {
        app(OfficializeCupResultService::class)->officialize($payload['category'], User::findOrFail($payload['user']));
    } elseif (in_array($payload['operation'], ['reopen-league', 'reopen-cup'], true)) {
        $service = $payload['operation'] === 'reopen-league' ? ReopenLeagueResultService::class : ReopenCupResultService::class;
        app($service)->reopen($payload['category'], User::findOrFail($payload['user']), 'Reapertura solicitada por administración');
    } elseif ($payload['operation'] === 'cup-finals') {
        app(GenerateCupService::class)->generateFinals(Category::findOrFail($payload['category']));
    } elseif ($payload['operation'] === 'cup-delete') {
        app(GenerateCupService::class)->deleteCup(Category::findOrFail($payload['category']));
    } elseif (in_array($payload['operation'], ['cup-regenerate', 'cup-preparatory', 'cup-regenerate-preparatory', 'league-regenerate'], true)) {
        CompetitionWriterActions::run([...$payload, 'operation' => $payload['operation'] === 'league-regenerate' ? 'league' : 'cup']);
    } elseif ($payload['operation'] === 'foreign-fk') {
        DB::transaction(fn () => DB::table('game_matches')->where('id', $payload['foreign_match'])->update([$payload['column'] => $payload['entry']]));
    } else {
        CompetitionWriterActions::run($payload);
    }
    $outcome += ['status' => 'ok'];
} catch (Throwable $exception) {
    $errno = null;
    for ($cause = $exception; $cause; $cause = $cause->getPrevious()) {
        if ($cause instanceof PDOException && isset($cause->errorInfo[1])) {
            $errno = (int) $cause->errorInfo[1];
            break;
        }
    }
    $outcome = ['status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage(), 'errno' => $errno,
        'missing_model' => $exception instanceof ModelNotFoundException ? $exception->getModel() : null,
        'missing_ids' => $exception instanceof ModelNotFoundException ? $exception->getIds() : [],
        'decision' => $exception instanceof CategoryDeletionConflictException ? $exception->decision->value : null,
        'outcome' => $exception instanceof CompetitionTransactionFailureException ? $exception->outcome : null,
        'source' => $exception instanceof CompetitionTransactionFailureException ? $exception->databaseErrorSource : null];
} finally {
    $outcome['connection'] = $id;
    $outcome['http_failure'] = $httpFailure;
    $outcome['physical_active_on_exit'] = $pdo->inTransaction();
    $outcome['level_on_exit'] = DB::transactionLevel();
    $outcome['operational_diagnostics'] = $operationalDiagnostics;
    $outcome['reported_exceptions'] = $reportedExceptions;
    $outcome['pending_records'] = app('db.transactions')->getPendingTransactions()->count();
    $outcome['committed_records'] = app('db.transactions')->getCommittedTransactions()->count();
    // Explicit harness teardown only, never recovery/replay of production work.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $outcome += ['begins' => $pdo->begins, 'commits' => $pdo->commits, 'rollbacks' => $pdo->rollbacks,
        'committed_snapshots' => $pdo->committedSnapshots, 'sql' => $pdo->sql, 'media_deletes' => $mediaDeletes];
    $signal('outcome', $outcome);
    DB::disconnect();
    Mockery::close();
}
