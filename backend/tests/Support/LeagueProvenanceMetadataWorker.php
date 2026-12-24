<?php

use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\GameMatchResultRevisionMigration;
use App\Support\Migrations\LeagueProvenanceMigration;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\LeagueProvenanceFaultRunner;
use Tests\Support\ResultRevisionFaultRunner;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Worker exclusivo del entorno de pruebas aislado.');
}
[, $directory, $target] = $argv;
$runner = in_array($target, GameMatchResultRevisionMigration::TABLES, true)
    ? new ResultRevisionFaultRunner(GameMatchResultRevisionMigration::connect(), new ExecutionJournal($directory))
    : new LeagueProvenanceFaultRunner(LeagueProvenanceMigration::connect(), new ExecutionJournal($directory));
$started = null;
$runner->fault = static function (string $state, ?string $table) use ($directory, $target, &$started): void {
    if ($state === 'before_create' && $table === $target) {
        file_put_contents($directory.'/ready', '1');
        $deadline = microtime(true) + 10;
        while (! is_file($directory.'/proceed')) {
            if (microtime(true) > $deadline) {
                throw new RuntimeException('Timeout de barrera MDL.');
            }
            usleep(10_000);
        }
        $started = microtime(true);
    }
};
try {
    $runner->up();
    $result = ['outcome' => 'created'];
} catch (Throwable $failure) {
    // c2b wraps the server rejection.
    $server = $failure instanceof PDOException ? $failure : $failure->getPrevious();
    $result = ['outcome' => 'failed', 'class' => $failure::class, 'code' => $server instanceof PDOException ? ($server->errorInfo[1] ?? null) : null, 'message' => $failure->getMessage()];
}
$result['elapsed'] = $started === null ? null : microtime(true) - $started;
$result['create_calls'] = $runner->createCalls;
file_put_contents($directory.'/result.json', json_encode($result, JSON_THROW_ON_ERROR));
