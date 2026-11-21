<?php

declare(strict_types=1);

use App\Exceptions\CompetitionTransactionFailureException;
use App\Services\CompetitionHistory\CompetitionDestructionScope;
use App\Services\CompetitionHistory\CompetitionDestructiveTransaction;
use App\Services\CompetitionHistory\CompetitiveHistoryEvidenceReader;
use App\Services\CompetitionHistory\CompetitiveHistoryProtection;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Isolated test worker only.');
}
$payload = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$signal = static function (string $name, mixed $value) use ($payload): void {
    $file = $payload['directory'].'/'.$name;
    file_put_contents($file.'.tmp', json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    rename($file.'.tmp', $file);
};
$signal('connection', (int) DB::selectOne('SELECT CONNECTION_ID() id')->id);
try {
    $result = app(CompetitionDestructiveTransaction::class)->run(function ($tx) use ($payload, $signal) {
        if ($payload['action'] === 'evaluate') {
            $scope = ($payload['kind'] ?? 'category') === 'championship'
                ? CompetitionDestructionScope::championship($payload['category'])
                : CompetitionDestructionScope::category($payload['category']);

            return app(CompetitiveHistoryProtection::class)->evaluate($tx, app(CompetitiveHistoryEvidenceReader::class)->read($tx, $scope), $scope)->outcome->value;
        }
        if ($payload['action'] === 'deadlock') {
            $tx->connection->table('users')->where('id', $payload['first'])->update(['name' => 'Worker partial']);
            $signal('holding', true);
        }
        $tx->connection->statement($payload['sql'], $payload['bindings']);

        return 'ok';
    });
    $outcome = ['status' => 'ok', 'result' => $result];
} catch (Throwable $e) {
    $outcome = ['status' => 'exception', 'class' => $e::class,
        'outcome' => $e instanceof CompetitionTransactionFailureException ? $e->outcome : null,
        'cause' => $e->getPrevious()?->getMessage(),
        'errno' => $e instanceof CompetitionTransactionFailureException ? $e->databaseError : null];
}
$signal('outcome', $outcome);
fwrite(STDOUT, json_encode($outcome, JSON_THROW_ON_ERROR).PHP_EOL);
