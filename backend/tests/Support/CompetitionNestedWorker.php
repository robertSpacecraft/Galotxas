<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.connections.mariadb.host') !== 'test-db'
    || config('database.connections.mariadb.database') !== 'galotxas_testing') {
    throw new RuntimeException('Isolated test worker only.');
}
$input = json_decode($_SERVER['argv'][1], true, flags: JSON_THROW_ON_ERROR);
$pdo = DB::connection()->getPdo();
file_put_contents($input['directory'].'/connection', (string) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn());
try {
    $pdo->beginTransaction();
    $update = $pdo->prepare('UPDATE users SET name = ? WHERE id = ?');
    // A much heavier transaction makes the E6 root the deterministic InnoDB victim.
    foreach ($input['heavy'] as $id) {
        $update->execute(['Other transaction', $id]);
    }
    $update->execute(['Other survivor', $input['wait']]);
    $pdo->commit();
    fwrite(STDOUT, "survivor committed\n");
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage());
    exit(1);
}
