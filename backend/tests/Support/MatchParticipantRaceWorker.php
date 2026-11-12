<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CompetitionWriterActions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$emit = static function (array $event): void {
    fwrite(STDOUT, json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    fflush(STDOUT);
};

try {
    $payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
    DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
    $mode = $payload['mode'] ?? 'root';
    if ($mode !== 'root') {
        DB::statement('SET TRANSACTION ISOLATION LEVEL '.($mode === 'ambient-rc' ? 'READ COMMITTED' : 'REPEATABLE READ'));
        DB::beginTransaction();
        // Caller work must survive success and disappear on an aborted transaction.
        DB::table('users')->where('id', $payload['marker_user'])->update(['name' => 'Trabajo externo']);
        DB::table('match_result_reports')->get();
        DB::table('match_reschedule_requests')->get();
    }

    $table = match ($payload['operation']) {
        'register' => 'category_entries',
        'report' => 'match_result_reports',
        default => 'match_reschedule_requests',
    };
    $paused = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($table, $emit, &$paused): void {
        if ($paused || ! str_starts_with($sql, 'insert into `'.$table.'`')) {
            return;
        }
        $paused = true;
        // The real service has finished both locking side reads. Hold every
        // acquired lock until the parent explicitly releases this INSERT.
        $emit(['event' => 'before_insert']);
        $read = [STDIN];
        $write = $except = [];
        if (stream_select($read, $write, $except, 15) !== 1 || trim((string) fgets(STDIN)) !== 'go') {
            throw new RuntimeException('No se recibió la liberación de la barrera de INSERT.');
        }
    });

    CompetitionWriterActions::run($payload);
    if ($mode !== 'root') {
        if ($payload['rollback'] ?? false) {
            DB::rollBack();
        } else {
            DB::commit();
        }
    }
    $outcome = ['status' => 'ok', 'level' => DB::transactionLevel()];
} catch (Throwable $exception) {
    $codes = [];
    for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
        if ($cause instanceof QueryException) {
            $codes[] = $cause->errorInfo[1] ?? null;
        }
    }
    $outcome = [
        'status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage(),
        'codes' => $codes, 'level' => DB::transactionLevel(),
    ];
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

$emit(['event' => 'outcome'] + $outcome);
