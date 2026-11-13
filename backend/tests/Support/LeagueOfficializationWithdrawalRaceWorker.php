<?php

declare(strict_types=1);

use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Models\User;
use App\Services\OfficializeLeagueResultService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    DB::beginTransaction();
    // Establish the caller's RR snapshot before waiting on the real service's
    // category mutex. Every relevant withdrawal table is deliberately stale.
    foreach (['category_entries', 'game_matches', 'category_entry_withdrawals', 'category_entry_withdrawal_matches'] as $table) {
        DB::table($table)->get();
    }
    $actor = User::query()->findOrFail((int) $_SERVER['argv'][2]);
    $result = app(OfficializeLeagueResultService::class)->officialize((int) $_SERVER['argv'][1], $actor);
    DB::commit();
    $outcome = ['status' => 'ok', 'id' => $result->id];
} catch (Throwable $exception) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $outcome = [
        'status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage(),
        'codes' => $exception instanceof LeagueOfficializationNotReadyException ? $exception->reasonCodes() : [],
    ];
}

fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
