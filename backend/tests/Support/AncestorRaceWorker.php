<?php

declare(strict_types=1);

use App\Exceptions\CompetitionTransactionFailureException;
use App\Exceptions\CupParticipationException;
use App\Http\Controllers\Admin\ChampionshipRegistrationController;
use App\Models\Category;
use App\Models\Championship;
use App\Models\ChampionshipRegistrationRequest;
use App\Models\GameMatch;
use App\Models\PublicIdentityAuthorization;
use App\Models\Season;
use App\Models\User;
use App\Services\CategoryArchiveService;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\CategoryMutationService;
use App\Services\ChampionshipMutationService;
use App\Services\ChampionshipRegistrationPaymentService;
use App\Services\ChampionshipRegistrationRequestService;
use App\Services\CupCompetition\CupRenunciationService;
use App\Services\CupCompetition\CupWithdrawalService;
use App\Services\CupCompetition\PersistCupOfficialResultV2;
use App\Services\CupCompetition\ReopenCupOfficialResultV2;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\LeagueCompetition\LoadLeagueCompetitionSource;
use App\Services\LeagueIncident\LeagueIncidentResolutionService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\OfficializeCupResultService;
use App\Services\OfficializeLeagueResultService;
use App\Services\OfficialResultProtectedDeletionService;
use App\Services\PublicIdentityAuthorizationService;
use App\Services\ReopenCupResultService;
use App\Services\ReopenLeagueResultService;
use App\Services\SeasonService;
use App\Services\UserAuthenticationRevocationService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\AncestorRaceState;
use Tests\Support\AncestorRaceTestCase;
use Tests\Support\CompetitionWriterActions;
use Tests\Support\RecordingNotificationDispatcher;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Disposable MariaDB worker only');
}
$payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$directory = $payload['directory'];
if ($payload['identity_enabled'] ?? false) {
    config(['public_identity.authorization_enabled' => true]);
}
$signal = static function (string $name, mixed $value) use ($directory): void {
    if (is_array($value)) {
        $value['signal_clock'] = ['monotonic_ns' => hrtime(true), 'wall_seconds' => microtime(true)];
    }
    file_put_contents($directory.'/'.$name.'.tmp', json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    rename($directory.'/'.$name.'.tmp', $directory.'/'.$name);
};
$waitTimings = [];
$wait = static function (string $name) use ($directory, $signal, &$waitTimings): void {
    $timing = [];
    $satisfied = AncestorRaceTestCase::pollUntil(fn () => is_file($directory.'/'.$name), 'worker signal '.$name, 18, 10000,
        static function (array $measurement) use ($signal, &$waitTimings, &$timing): void {
            $timing = $measurement;
            $waitTimings[] = $measurement;
            $signal('wait_timings', ['waits' => $waitTimings]);
        });
    if (! $satisfied) {
        throw new RuntimeException('Bounded worker wait expired: '.$name.'; monotonic='
            .$timing['monotonic_elapsed_seconds'].'s; wall='.$timing['wall_elapsed_seconds'].'s');
    }
};
$pdo = new AncestorConcurrencyPdo;
DB::connection()->setPdo($pdo)->setReadPdo($pdo);
DB::statement('SET SESSION innodb_lock_wait_timeout='.(int) ($payload['lock_timeout'] ?? 12));
// Real deliveries, recorded apart: the exact cardinality asserted by the races is the operation's own.
$notifications = new RecordingNotificationDispatcher($pdo);
app()->instance(NotificationDispatcher::class, $notifications);
config(['app.debug' => false, 'media.disk' => 'e6_ancestor_race', 'filesystems.disks.e6_ancestor_race' => [
    'driver' => 'local', 'root' => $payload['media_root'], 'throw' => true,
]]);
$realDisk = Storage::disk('e6_ancestor_race');
$mediaDeletes = [];
$disk = Mockery::mock($realDisk)->makePartial();
$disk->shouldReceive('delete')->andReturnUsing(function ($key) use ($realDisk, $pdo, &$mediaDeletes): bool {
    $mediaDeletes[] = ['key' => $key, 'commits' => $pdo->commits, 'physical' => $pdo->inTransaction(),
        'level' => DB::transactionLevel()];

    return $realDisk->delete($key);
});
Storage::set('e6_ancestor_race', $disk);
$diagnostics = $deliveryFailures = [];
Log::listen(static function ($event) use (&$diagnostics, &$deliveryFailures): void {
    $c = $event->context;
    if (isset($c['event_id'], $c['type'])) {
        $deliveryFailures[] = $c;
    }
    if (isset($c['incident_id'], $c['outcome'])) {
        $diagnostics[] = ['incident_id' => $c['incident_id'], 'outcome' => $c['outcome'],
            'errno' => $c['databaseError'] ?? null, 'source' => $c['databaseErrorSource'] ?? null];
    }
});
$httpFailure = null;
app(ExceptionHandler::class)->respondUsing(static function ($response, $exception) use (&$httpFailure) {
    $missing = $exception instanceof ModelNotFoundException ? $exception : $exception->getPrevious();
    $httpFailure = ['class' => $exception::class, 'missing_model' => $missing instanceof ModelNotFoundException ? $missing->getModel() : null,
        'missing_ids' => $missing instanceof ModelNotFoundException ? $missing->getIds() : []];

    return $response;
});
$held = 0;
$hook = static function (string $sql, ?array $params, AncestorConcurrencyPdo $pinned) use ($payload, $signal, $wait, &$held): void {
    $rules = $payload['barriers'] ?? [];
    if (! isset($rules[$held])) {
        return;
    }
    $rule = $rules[$held];
    if (! str_contains($sql, $rule['contains']) || (($rule['for_update'] ?? true) && ! str_contains($sql, 'for update'))) {
        return;
    }
    if (isset($rule['weight_categories'])) {
        // Test-only transaction weight. The actual slug update still requests
        // the FK lock and InnoDB chooses the victim of the real cycle.
        $ids = implode(',', array_map('intval', $rule['weight_categories']));
        if ($pinned->exec("UPDATE categories SET description = 'Test transaction weight' WHERE id IN ({$ids})")
            !== count($rule['weight_categories'])) {
            throw new RuntimeException('Unexpected fixture weight');
        }
    }
    $number = $held++;
    $signal('holding'.$number, ['sql' => $sql, 'params' => $params, 'physical' => $pinned->inTransaction(), 'level' => DB::transactionLevel()]);
    $wait('release'.$number);
};
$pdo->afterStatement = $hook;
$pdo->beforeStatement = static function ($sql, $params) use ($signal): void {
    $signal('current_sql', ['sql' => $sql, 'params' => $params]);
};
if ($payload['controlled_lost_ack'] ?? false) {
    $pdo->afterCommit = static fn () => throw new RuntimeException('Controlled lost COMMIT acknowledgment, not a network proof');
}
$identity = AncestorConcurrencyPdo::identity($pdo);
$connection = (int) $identity['connection'];
$performHttp = static function (string $uri, string $method, array $data, string $accept, bool $followError = true) use ($app): array {
    $request = Request::create($uri, $method, $data, server: ['HTTP_ACCEPT' => $accept]);
    $kernel = $app->make(HttpKernel::class);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $flash = $request->hasSession() ? $request->session()->all() : [];
    $result = ['status' => 'http', 'http' => $response->getStatusCode(), 'body' => $response->getContent(),
        'json' => json_decode($response->getContent(), true), 'location' => $response->headers->get('Location'),
        'flash' => $flash, 'headers' => $response->headers->all()];
    if ($followError && $response->isRedirect() && isset($flash['error'])) {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }
        $next = Request::create($result['location'], 'GET', cookies: $cookies, server: ['HTTP_ACCEPT' => 'text/html']);
        $page = $kernel->handle($next);
        $result['error_page_status'] = $page->getStatusCode();
        $result['visible_error'] = str_contains($page->getContent(), e($flash['error']));
        $kernel->terminate($next, $page);
    }

    return $result;
};
$outcome = [];
try {
    $signal('ready', ['connection' => $connection, 'pid' => getmypid(), 'php' => PHP_VERSION,
        'memory_limit' => ini_get('memory_limit'), 'server' => $identity['version'], 'identity' => $identity]);
    $wait('start');
    $signal('running', true);
    if (isset($payload['admin'])) {
        Auth::guard('web')->setUser(User::findOrFail($payload['admin']));
    }
    $operation = $payload['operation'];
    if ($operation === 'delete') {
        $kind = $payload['kind'];
        if (($payload['http'] ?? 'api') !== 'service') {
            $table = $kind === 'category' ? 'categories' : $kind.'s';
            $outcome = $performHttp(($payload['http'] === 'api' ? '/api/v1/admin/' : '/admin/').$table.'/'.$payload['root'],
                'DELETE', [], $payload['http'] === 'api' ? 'application/json' : 'text/html');
        } else {
            $model = match ($kind) {
                'season' => Season::class, 'championship' => Championship::class, default => Category::class
            };
            $root = $model::findOrFail($payload['root']);
            app(OfficialResultProtectedDeletionService::class)->{'delete'.ucfirst($kind)}($root);
        }
    } elseif ($operation === 'writer-http') {
        $outcome = $performHttp($payload['route'], $payload['method'] ?? 'POST', $payload['data'] ?? [], $payload['accept'] ?? 'text/html',
            $payload['follow_error'] ?? true);
    } elseif ($operation === 'payment') {
        $outcome = $performHttp('/admin/championships/'.$payload['championship'].'/registration-requests/'.$payload['request'].'/payment-status',
            'POST', ['payment_status' => $payload['payment_status']], 'application/json');
    } elseif ($operation === 'payment-controller') {
        $request = Request::create('/', 'PATCH', ['payment_status' => $payload['payment_status']]);
        $request->setLaravelSession(session()->driver());
        $response = app(ChampionshipRegistrationController::class)->updatePaymentStatus($request,
            Championship::findOrFail($payload['championship']), ChampionshipRegistrationRequest::findOrFail($payload['request']),
            app(ChampionshipRegistrationPaymentService::class));
        $outcome = ['status' => 'controller', 'http' => $response->getStatusCode(), 'flash' => session()->all()];
    } elseif ($operation === 'request-create') {
        $created = app(ChampionshipRegistrationRequestService::class)->submit(Championship::findOrFail($payload['championship']),
            User::findOrFail($payload['user']), $payload['suggestion'] ?? null);
        $outcome['created'] = $created->id;
    } elseif (in_array($operation, ['category-create', 'category-update', 'championship-create', 'championship-update', 'season-update'], true)) {
        $image = isset($payload['upload']) ? new UploadedFile($payload['upload'], 'cover.png', 'image/png', test: true) : null;
        $data = $payload['attributes'];
        $result = match ($operation) {
            'category-create' => app(CategoryMutationService::class)->create(Championship::findOrFail($payload['championship']), $data, $image),
            'category-update' => app(CategoryMutationService::class)->update(Category::findOrFail($payload['category']), $data, $image),
            'championship-create' => app(ChampionshipMutationService::class)->create($data, $image),
            'championship-update' => app(ChampionshipMutationService::class)->update(Championship::findOrFail($payload['championship']), $data, $image),
            'season-update' => app(SeasonService::class)->update(Season::findOrFail($payload['season']), $data, $image),
        };
        $outcome += ['created' => $result->id, 'image_path' => $result->image_path];
    } elseif (in_array($operation, ['archive', 'reactivate'], true)) {
        app(CategoryArchiveService::class)->confirm(
            Category::findOrFail($payload['category']),
            $operation === 'archive' ? 'archived' : 'reactivated',
            User::findOrFail($payload['user']),
            'Operación concurrente de archivo',
            $payload['digest'],
        );
    } elseif ($operation === 'withdraw') {
        $args = $payload['withdrawal'];
        $args['actor'] = User::findOrFail($args['actor']);
        app(CategoryEntryWithdrawalService::class)->confirm(...$args);
    } elseif ($operation === 'reset') {
        app(MatchResultService::class)->updateFromAdmin(GameMatch::findOrFail($payload['match']), $payload['category'],
            CarbonImmutable::parse('2027-07-02 17:00:00'), $payload['venue'], 'scheduled', null, null,
            User::findOrFail($payload['user']), $payload['write_precondition']);
    } elseif ($operation === 'correct-league-result') {
        $match = GameMatch::findOrFail($payload['match']);
        $homeWon = $match->winner_entry_id === $match->home_entry_id;
        app(MatchResultService::class)->updateFromAdmin($match, $payload['category'],
            CarbonImmutable::parse($match->scheduled_date), $match->venue_id, 'validated',
            $homeWon ? 10 : 9, $homeWon ? 9 : 10,
            User::findOrFail($payload['user']), $payload['write_precondition']);
    } elseif ($operation === 'revoke-public-identity') {
        app(PublicIdentityAuthorizationService::class)->revoke(
            PublicIdentityAuthorization::findOrFail($payload['authorization']), User::findOrFail($payload['user']),
        );
    } elseif ($operation === 'deactivate-actor') {
        DB::transaction(function () use ($payload): void {
            $actor = User::query()->lockForUpdate()->findOrFail($payload['user']);
            $actor->update(['active' => false]);
            app(UserAuthenticationRevocationService::class)->revokeAll($actor);
        });
    } elseif (in_array($operation, ['officialize', 'officialize-cup', 'reopen-league', 'reopen-cup'], true)) {
        $service = match ($operation) {
            'officialize' => OfficializeLeagueResultService::class, 'officialize-cup' => OfficializeCupResultService::class,
            'reopen-league' => ReopenLeagueResultService::class, default => ReopenCupResultService::class,
        };
        $user = User::findOrFail($payload['user']);
        str_starts_with($operation, 'reopen') ? app($service)->reopen($payload['category'], $user, 'Reapertura administrativa', $payload['expected_result'] ?? null)
            : app($service)->officialize($payload['category'], $user);
    } elseif ($operation === 'league-source') {
        $source = app(LoadLeagueCompetitionSource::class)->read($payload['category']);
        $outcome['source_status'] = $source->status;
        $outcome['source_manifest'] = $source->evidence['current_manifest']['id'] ?? null;
        $outcome['source_revision_count'] = array_sum(array_map('count', $source->evidence['revisions'] ?? []));
    } elseif ($operation === 'league-regenerate') {
        app(GenerateLeagueScheduleService::class)->generate(Category::findOrFail($payload['category'])->championship);
    } elseif ($operation === 'cup-official-draw') {
        app(GenerateCupService::class)->generateSemifinalsFromOfficialLeague(Category::findOrFail($payload['category']), User::findOrFail($payload['user']));
    } elseif ($operation === 'cup-renounce') {
        $stored = app(CupRenunciationService::class)->confirm($payload['category'], $payload['entry'],
            User::findOrFail($payload['user']), $payload['reason'] ?? 'Renuncia concurrente', $payload['digest'], $payload['affected_player'] ?? null);
        $outcome['renunciation'] = (int) $stored['id'];
    } elseif ($operation === 'cup-withdraw') {
        $stored = app(CupWithdrawalService::class)->confirm($payload['category'], $payload['entry'],
            User::findOrFail($payload['user']), 'Retirada concurrente', $payload['digest']);
        $outcome['cup_withdrawal'] = (int) $stored['id'];
    } elseif ($operation === 'cup-officialize-v2') {
        $outcome['official_result'] = app(PersistCupOfficialResultV2::class)->persist($payload['category'], User::findOrFail($payload['user']))->id;
    } elseif ($operation === 'cup-reopen-v2') {
        app(ReopenCupOfficialResultV2::class)->reopen($payload['category'], User::findOrFail($payload['user']),
            'Reapertura concurrente', $payload['expected_result'] ?? null);
    } elseif (in_array($operation, ['cup-report', 'cup-validate', 'cup-score', 'cup-reschedule'], true)) {
        $match = GameMatch::findOrFail($payload['match']);
        $user = User::findOrFail($payload['user']);
        match ($operation) {
            'cup-reschedule' => app(MatchRescheduleRequestService::class)->submitRequest($match, $user,
                $payload['date'], '20:00', $match->venue_id),
            'cup-report' => app(MatchResultReportService::class)->submitReport($match, $user, 10, 4, confirmed: true),
            'cup-validate' => app(MatchResultService::class)->validateExistingResult($match, $user, $payload['write_precondition']),
            'cup-score' => app(MatchResultService::class)->updateFromAdmin($match, $payload['category'],
                CarbonImmutable::parse($match->getRawOriginal('scheduled_date')), $match->venue_id, $payload['status'],
                $payload['status'] === 'validated' ? 10 : null, $payload['status'] === 'validated' ? 4 : null, $user,
                $payload['write_precondition']),
        };
    } elseif ($operation === 'league-incident-resolve') {
        $rows = app(LeagueIncidentResolutionService::class)->resolve($payload['category'], $payload['match'], $payload['type'],
            User::findOrFail($payload['user']), $payload['reason'] ?? 'Incidencia concurrente', $payload['digest'], $payload['evidence']);
        $outcome['resolutions'] = array_column($rows, 'id');
    } elseif (in_array($operation, ['league-reschedule-confirm', 'league-report-confirm'], true)) {
        $match = GameMatch::findOrFail($payload['match']);
        $user = User::findOrFail($payload['user']);
        $operation === 'league-reschedule-confirm'
            ? app(MatchRescheduleRequestService::class)->confirmRequest($match, $user)
            : app(MatchResultReportService::class)->submitReport($match, $user, null, null, null, confirmOpposite: true);
    } elseif (str_starts_with($operation, 'cup-')) {
        $category = Category::findOrFail($payload['category']);
        match ($operation) {
            'cup-accredited-finals' => app(GenerateCupService::class)->generateFinalsFromAccreditedDraw($category),
            'cup-finals' => app(GenerateCupService::class)->generateFinals($category),
            'cup-delete', 'cup-delete-history' => app(GenerateCupService::class)->deleteCup($category),
            default => app(GenerateCupService::class)->generateSemifinals($category),
        };
    } elseif ($operation === 'physical-entry-fk') {
        DB::transaction(fn () => DB::table('game_matches')->where('id', $payload['foreign_match'])
            ->update([$payload['column'] => $payload['entry']]));
    } elseif ($operation === 'physical-causal-fk') {
        DB::transaction(fn () => DB::table('category_entry_withdrawal_matches')->insert($payload['row']));
    } elseif ($operation === 'physical-request-transfer') {
        DB::transaction(function () use ($payload, $signal, $wait): void {
            DB::table('championship_registration_requests')->whereIn('id', $payload['weight_rows'])
                ->update(['comment' => 'Physical deadlock victim weight; no operational transfer endpoint']);
            DB::table('championship_registration_requests')->where('id', $payload['request'])->lockForUpdate()->first();
            $signal('transfer_locked', true);
            $wait('transfer_continue');
            DB::table('championship_registration_requests')->where('id', $payload['request'])
                ->update(['championship_id' => $payload['championship']]);
        });
    } else {
        CompetitionWriterActions::run($payload);
    }
    $outcome += ['status' => 'ok'];
} catch (Throwable $error) {
    $chain = [];
    $errno = null;
    for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
        $chain[] = ['class' => $cause::class, 'message' => $cause->getMessage()];
        if ($cause instanceof PDOException && isset($cause->errorInfo[1])) {
            $errno ??= (int) $cause->errorInfo[1];
        }
    }
    $outcome = ['status' => 'exception', 'class' => $error::class, 'errno' => $errno, 'chain' => $chain,
        'reason' => $error instanceof CupParticipationException ? $error->reason : null,
        'missing_model' => $error instanceof ModelNotFoundException ? $error->getModel() : null,
        'missing_ids' => $error instanceof ModelNotFoundException ? $error->getIds() : [],
        'outcome' => $error instanceof CompetitionTransactionFailureException ? $error->outcome : null];
} finally {
    $outcome += ['connection' => $connection, 'pid' => getmypid(), 'http_failure' => $httpFailure,
        'physical_active_on_exit' => $pdo->inTransaction(), 'level_on_exit' => DB::transactionLevel(),
        'begins' => $pdo->begins, 'commits' => $pdo->commits, 'rollbacks' => $pdo->rollbacks,
        'deliveries' => $notifications->deliveries, 'delivery_failures' => $deliveryFailures,
        'sql' => $pdo->sql, 'snapshots' => $pdo->snapshots, 'events' => $pdo->events, 'media_deletes' => $mediaDeletes,
        'diagnostics' => $diagnostics, 'files' => AncestorRaceState::files($payload['media_root']),
        'pending_records' => app('db.transactions')->getPendingTransactions()->count(),
        'committed_records' => app('db.transactions')->getCommittedTransactions()->count()];
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $signal('outcome', $outcome);
    DB::disconnect();
    Mockery::close();
}
