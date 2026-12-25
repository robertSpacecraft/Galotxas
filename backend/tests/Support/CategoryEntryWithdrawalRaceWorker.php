<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
    $payload['actor'] = User::query()->findOrFail($payload['actor']);
    // Optional ambient snapshot predates the first writer's commit. Competition
    // reads in confirm must nevertheless be current, including the retry record.
    if ($_SERVER['argv'][2] === 'ambient') {
        DB::beginTransaction();
        DB::table('category_entries')->get();
    }
    $withdrawal = app(CategoryEntryWithdrawalService::class)->confirm(...$payload);
    if (DB::transactionLevel() > 0) {
        DB::commit();
    }
    $outcome = ['status' => 'ok', 'id' => $withdrawal->id];
} catch (Throwable $exception) {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    $outcome = ['status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage()];
}

fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
