<?php

use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\GameMatchResultRevisionMigration;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\ResultRevisionFaultRunner;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Worker exclusivo del entorno de pruebas aislado.');
}
$runner = new ResultRevisionFaultRunner(GameMatchResultRevisionMigration::connect(), new ExecutionJournal($argv[1]));
$runner->fault = static function (string $state): void {
    if ($state === 'before_return') {
        // Simulate process death: bypass catch/finally and Laravel's log().
        exit(77);
    }
};
$runner->up();
