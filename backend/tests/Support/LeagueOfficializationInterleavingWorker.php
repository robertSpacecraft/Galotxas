<?php

declare(strict_types=1);

use App\Exceptions\LeagueOfficializationNotReadyException;
use App\Models\User;
use App\Services\CategoryEntryWithdrawalService;
use App\Services\OfficializeLeagueResultService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\MonotonicDeadline;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$marker = fn (string $point): string => $input['directory'].'/'.$input['label'].'.'.$point;
$signal = function (string $point, string $value = '1') use ($marker): void {
    file_put_contents($marker($point).'.tmp', $value, LOCK_EX);
    rename($marker($point).'.tmp', $marker($point));
};
$wait = function (string $point) use ($marker): void {
    $deadline = MonotonicDeadline::start(12);
    while (! is_file($marker($point))) {
        if ($deadline->isAfter()) {
            throw new RuntimeException('Timeout de barrera '.$point);
        }
        usleep(10_000);
    }
};

try {
    DB::statement('SET SESSION innodb_lock_wait_timeout = 5');
    $signal('connection', (string) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
    $actor = User::findOrFail($input['actor']);
    if ($input['ambient'] ?? false) {
        DB::beginTransaction();
        if (isset($input['prior_user'])) {
            DB::table('users')->where('id', $input['prior_user'])->update(['name' => 'Trabajo externo que debe revertirse']);
        }
    }
    if ($input['weight_users'] ?? []) {
        DB::beginTransaction();
        foreach ($input['weight_users'] as $id) {
            DB::table('users')->where('id', $id)->update(['name' => 'Trabajo externo de prueba']);
        }
    }
    $seen = [];
    DB::connection()->beforeExecuting(function (string $sql) use ($input, $signal, $wait, &$seen): void {
        $point = match (true) {
            str_contains($sql, 'from `players`') && str_contains($sql, 'for update') => 'guard',
            str_starts_with($sql, 'insert into `category_official_results`') => 'official_insert',
            str_starts_with($sql, 'insert into `category_entry_withdrawals`') => 'withdrawal_insert',
            default => null,
        };
        if ($point !== null && ! isset($seen[$point])) {
            $seen[$point] = true;
            $signal($point);
            if (($input['pause'] ?? '') === $point) {
                $wait('release');
            }
        }
    });
    if ($input['action'] === 'officialize') {
        $result = app(OfficializeLeagueResultService::class)->officialize($input['category'], $actor);
    } else {
        $payload = $input['payload'];
        $payload['actor'] = $actor;
        $result = app(CategoryEntryWithdrawalService::class)->confirm(...$payload);
    }
    while (DB::transactionLevel() > 0) {
        DB::commit();
    }
    $outcome = ['status' => 'ok', 'id' => $result->id];
} catch (Throwable $exception) {
    $codes = [];
    for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
        if ($cause instanceof PDOException) {
            $codes[] = $cause->errorInfo[1] ?? null;
        }
    }
    $outcome = [
        'status' => 'exception', 'class' => $exception::class, 'message' => $exception->getMessage(),
        'codes' => $codes, 'transaction_level' => DB::transactionLevel(),
        'pdo_transaction' => DB::connection()->getPdo()->inTransaction(),
        'reasons' => $exception instanceof LeagueOfficializationNotReadyException ? $exception->reasonCodes() : [],
    ];
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
$signal('done');
