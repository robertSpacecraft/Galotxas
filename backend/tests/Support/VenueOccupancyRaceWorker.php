<?php

declare(strict_types=1);

use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Models\Championship;
use App\Models\GameMatch;
use App\Models\User;
use App\Models\Venue;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchRescheduleRequestService;
use App\Services\MatchResultService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\VenueDeletionService;
use App\Services\VenueOccupancyService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorConcurrencyPdo;
use Tests\Support\MonotonicDeadline;
use Tests\Support\RecordingNotificationDispatcher;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(ConsoleKernel::class)->bootstrap();

[, $action, $payloadJson, $barrierDirectory, $label, $holdAfterAction] = $_SERVER['argv'];
$payload = json_decode($payloadJson, true, flags: JSON_THROW_ON_ERROR);
// D07-D10 generators own their E6 root: no caller transaction or SET TRANSACTION.
$cupGeneration = in_array($action, ['generate_league', 'generate_cup', 'generate_cup_finals'], true);
$marker = static fn (string $name): string => $barrierDirectory.'/'.$label.'.'.$name;

$signal = static function (string $name) use ($marker): void {
    $path = $marker($name);
    $temporary = $path.'.'.getmypid().'.tmp';
    file_put_contents($temporary, '1', LOCK_EX);
    rename($temporary, $path);
};

$wait = static function (string $name) use ($marker): void {
    $deadline = MonotonicDeadline::start(20);
    $diagnostic = static function (string $status) use ($deadline, $name): string {
        try {
            $elapsed = $deadline->elapsedSeconds();
            $timing = $deadline->snapshot();
            fwrite(STDERR, "\nH2-WAIT ".json_encode(['signal' => $name, 'status' => $status, 'pid' => getmypid(),
                'php' => PHP_VERSION, 'memory_limit' => ini_get('memory_limit'), 'clock' => $timing], JSON_THROW_ON_ERROR)."\n");

            return '; monotonic='.$elapsed.'s; wall='.$timing['wall_elapsed_seconds'].'s';
        } catch (Throwable $failure) {
            try {
                @fwrite(STDERR, "\nH2-RECORDER-FAILURE ".$failure::class."\n");
            } catch (Throwable) {
                // Keep the original timeout visible if STDERR is unavailable.
            }

            return '';
        }
    };

    while (! is_file($marker($name))) {
        if ($deadline->isAtOrAfter()) {
            throw new RuntimeException("Timeout esperando la barrera {$name}.".$diagnostic('timed_out'));
        }

        usleep(10_000);
    }
    $diagnostic('released');
};

$outcome = null;

try {
    $signal('started');
    $signal('before_action');

    $runAction = function () use (
        $action,
        $payload,
        $holdAfterAction,
        $cupGeneration,
        $signal,
        $wait,
        &$outcome,
    ): void {
        try {
            $outcome = match ($action) {
                'admin_update' => (function () use ($payload): array {
                    $match = GameMatch::query()->findOrFail((int) $payload['match_id']);
                    $updated = app(MatchResultService::class)->updateFromAdmin(
                        $match,
                        (int) $payload['category_id'],
                        CarbonImmutable::parse($payload['scheduled_date']),
                        (int) $payload['venue_id'],
                        $payload['status'],
                        null,
                        null,
                        User::query()->findOrFail((int) $payload['admin_id']), writePrecondition: AdministrativeMatchPrecondition::for($match));

                    return ['status' => 'ok', 'match_id' => $updated->id];
                })(),
                'confirm_reschedule' => (function () use ($payload): array {
                    $request = app(MatchRescheduleRequestService::class)->confirmRequest(
                        GameMatch::query()->findOrFail((int) $payload['match_id']),
                        User::query()->findOrFail((int) $payload['user_id']),
                    );

                    return ['status' => 'ok', 'request_id' => $request->id];
                })(),
                'generate_league' => (function () use ($payload): array {
                    app(GenerateLeagueScheduleService::class)->generate(
                        Championship::query()->findOrFail((int) $payload['championship_id'])
                    );

                    return ['status' => 'ok'];
                })(),
                'generate_cup' => (function () use ($payload): array {
                    app(GenerateCupService::class)->generateSemifinals(
                        Category::query()->findOrFail((int) $payload['category_id'])
                    );

                    return ['status' => 'ok'];
                })(),
                'generate_cup_finals' => (function () use ($payload): array {
                    app(GenerateCupService::class)->generateFinals(
                        Category::query()->findOrFail((int) $payload['category_id'])
                    );

                    return ['status' => 'ok'];
                })(),
                'delete_venue' => [
                    'status' => 'ok',
                    'deleted' => app(VenueDeletionService::class)->deleteIfUnused(
                        Venue::query()->findOrFail((int) $payload['venue_id'])
                    ),
                ],
                'delete_venue_after_barrier' => (function () use ($payload, $signal, $wait): array {
                    $venue = Venue::query()
                        ->whereKey((int) $payload['venue_id'])
                        ->lockForUpdate()
                        ->firstOrFail();
                    $signal('venue_locked');
                    $wait('proceed');
                    $venue->delete();

                    return ['status' => 'ok', 'deleted' => true];
                })(),
                'lock_match' => [
                    'status' => 'ok',
                    'match_id' => GameMatch::query()
                        ->whereKey((int) $payload['match_id'])
                        ->lockForUpdate()
                        ->firstOrFail()
                        ->id,
                ],
                'lock_venues' => (function () use ($payload): array {
                    $ids = app(VenueOccupancyService::class)
                        ->lockVenues($payload['venue_ids'])
                        ->modelKeys();

                    return ['status' => 'ok', 'venue_ids' => $ids];
                })(),
                default => throw new InvalidArgumentException("Acción de carrera desconocida: {$action}"),
            };
        } catch (Throwable $exception) {
            $outcome = [
                'status' => 'exception',
                'class' => $exception::class,
                'message' => $exception->getMessage(),
            ];
            if ($cupGeneration && $exception instanceof CompetitionTransactionFailureException) {
                $outcome += ['transaction_outcome' => $exception->outcome, 'database_error' => $exception->databaseError,
                    'database_error_source' => $exception->databaseErrorSource,
                    'operation_failures' => array_map(static fn (Throwable $failure): string => $failure::class, $exception->operationFailures)];
            }
        }

        if (! $cupGeneration) {
            $signal('acted');
            if ($holdAfterAction === '1') {
                $wait('release');
            }
        }
    };

    if ($action === 'admin_update') {
        $held = false;
        DB::listen(function ($event) use (&$held, $signal, $wait, $holdAfterAction): void {
            if (! $held && str_starts_with($event->sql, 'update `game_matches`')) {
                $held = true;
                $signal('acted');
                if ($holdAfterAction === '1') {
                    $wait('release');
                }
            }
        });
        $runAction();
    } elseif ($cupGeneration || ($action === 'lock_venues' && ($payload['cup_barrier'] ?? false))) {
        $cupPdo = new AncestorConcurrencyPdo;
        DB::connection()->setPdo($cupPdo)->setReadPdo($cupPdo);
        // Real deliveries, recorded apart: the root counters stay those of the operation itself.
        $notifications = new RecordingNotificationDispatcher($cupPdo);
        app()->instance(NotificationDispatcher::class, $notifications);
        $deliveryFailures = [];
        Log::listen(static function ($event) use (&$deliveryFailures): void {
            if (isset($event->context['event_id'], $event->context['type'])) {
                $deliveryFailures[] = $event->context;
            }
        });
        $identity = AncestorConcurrencyPdo::identity($cupPdo);
        file_put_contents($marker('identity').'.tmp', json_encode($identity, JSON_THROW_ON_ERROR), LOCK_EX);
        rename($marker('identity').'.tmp', $marker('identity'));
        if ($cupGeneration) {
            // The generator owns its root. Hold it after a real INSERT, before COMMIT:
            // Copa after its second match, Liga after its first replacement match.
            $inserted = 0;
            $holdAt = $action === 'generate_league' ? 1 : 2;
            $cupPdo->afterStatement = static function (string $sql) use (&$inserted, $holdAt, $signal, $wait, $holdAfterAction): void {
                if ($holdAfterAction === '1' && str_starts_with($sql, 'insert into `game_matches`') && ++$inserted === $holdAt) {
                    $signal('acted');
                    $wait('release');
                }
            };
            $runAction();
        } else {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            DB::transaction($runAction);
        }
        $outcome['root'] = ['begins' => $cupPdo->begins, 'commits' => $cupPdo->commits,
            'rollbacks' => $cupPdo->rollbacks, 'physical_active' => $cupPdo->inTransaction(), 'level' => DB::transactionLevel()];
        $outcome['deliveries'] = $notifications->deliveries;
        $outcome['delivery_failures'] = $deliveryFailures;
        $outcome['identity'] = $identity;
        $outcome['events'] = $cupPdo->events;
        $outcome['locks'] = array_values(array_filter($cupPdo->sql, static fn ($row) => str_contains($row['sql'], 'for update')));
    } elseif ($action === 'delete_venue') {
        $runAction();
    } else {
        DB::transaction($runAction);
    }
} catch (Throwable $exception) {
    $outcome = [
        'status' => 'harness_error',
        'class' => $exception::class,
        'message' => $exception->getMessage(),
    ];
}

fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
