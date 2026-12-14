<?php

declare(strict_types=1);

use App\Exceptions\CategoryDeletionConflictException;
use App\Exceptions\CompetitionTransactionFailureException;
use App\Models\Category;
use App\Services\OfficialResultProtectedDeletionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CategoryDeletionFaultPdo;
use Tests\Support\MonotonicDeadline;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Isolated category deletion test worker only.');
}
$payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$signal = static function (string $name, mixed $value) use ($payload): void {
    $file = $payload['directory'].'/'.$name;
    file_put_contents($file.'.tmp', json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    rename($file.'.tmp', $file);
};
if ($payload['hold_after_delete'] ?? false) {
    $pdo = new CategoryDeletionFaultPdo;
    $pdo->afterDelete = static function () use ($signal, $payload): void {
        $signal('holding', true);
        $deadline = MonotonicDeadline::start(15);
        while (! is_file($payload['directory'].'/release')) {
            if ($deadline->isAtOrAfter()) {
                throw new RuntimeException('Timed out waiting for test release');
            }
            usleep(10000);
        }
    };
    DB::connection()->setPdo($pdo)->setReadPdo($pdo);
}
$signal('connection', (int) DB::selectOne('SELECT CONNECTION_ID() id')->id);
try {
    if ($payload['action'] === 'delete') {
        $bound = Category::query()->findOrFail($payload['category']);
        app(OfficialResultProtectedDeletionService::class)->deleteCategory($bound);
    } else {
        DB::statement($payload['sql'], $payload['bindings']);
    }
    $outcome = ['status' => 'ok'];
} catch (Throwable $exception) {
    $outcome = ['status' => 'exception', 'class' => $exception::class,
        'decision' => $exception instanceof CategoryDeletionConflictException ? $exception->decision->value : null,
        'outcome' => $exception instanceof CompetitionTransactionFailureException ? $exception->outcome : null,
        'errno' => $exception instanceof QueryException ? (int) $exception->errorInfo[1] : null];
}
$signal('outcome', $outcome);
fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL);
