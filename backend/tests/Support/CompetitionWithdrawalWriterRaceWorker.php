<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\CompetitionWriterActions;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
    // Deliberately establish a caller-owned RR snapshot before the other commit.
    if ($payload['operation'] !== 'admin' && $payload['operation'] !== 'cup') {
        DB::beginTransaction();
    }
    if ($payload['operation'] !== 'cup') {
        DB::table('category_entries')->get();
        DB::table('game_matches')->get();
        DB::table('match_reschedule_requests')->get();
    }
    CompetitionWriterActions::run($payload);
    if (DB::transactionLevel() > 0) {
        DB::commit();
    }
    $outcome = ['status' => 'ok'];
} catch (Throwable $exception) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $outcome = ['status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage()];
}

fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
