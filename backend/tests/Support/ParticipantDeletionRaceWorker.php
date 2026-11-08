<?php

declare(strict_types=1);

use App\Exceptions\CompetitiveHistoryDeletionBlockedException;
use App\Http\Controllers\Admin\PlayerController;
use App\Models\Player;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
[, $playerId, $directory] = $_SERVER['argv'];

// Pause after the discovery SELECT has executed, with the deletion transaction
// open. The other process commits history before deletion acquires its locks.
$discovered = false;
DB::listen(function (QueryExecuted $query) use ($directory, &$discovered): void {
    if ($discovered || ! str_contains($query->sql, 'from `categories`')) {
        return;
    }
    $discovered = true;
    touch($directory.'/discovered');
    $deadline = microtime(true) + 20;
    while (! is_file($directory.'/proceed')) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timeout esperando el writer concurrente.');
        }
        usleep(10_000);
    }
});

try {
    $app->call([app(PlayerController::class), 'destroy'], [
        'player' => Player::query()->findOrFail((int) $playerId),
    ]);
    $outcome = ['status' => 'deleted'];
} catch (CompetitiveHistoryDeletionBlockedException $exception) {
    $outcome = ['status' => 'blocked', 'message' => $exception->getMessage()];
} catch (Throwable $exception) {
    $outcome = ['status' => 'harness_error', 'message' => $exception->getMessage()];
}

echo json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL;
