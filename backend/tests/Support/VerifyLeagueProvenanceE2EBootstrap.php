<?php

use App\Support\Migrations\LeagueProvenanceMigration;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('e2e')) {
    throw new RuntimeException('Verificación exclusiva del bootstrap E2E aislado.');
}
LeagueProvenanceMigration::assertAllowedConnection('e2e', DB::connection()->getConfig());
$pdo = DB::connection()->getPdo();
if ((int) DB::table('migrations')->where('migration', LeagueProvenanceMigration::MIGRATION)->count() !== 1) {
    throw new RuntimeException('Laravel Migrator no registró c2 exactamente una vez en E2E.');
}
$directory = config('league_provenance_migration.journal_directory');
$files = glob($directory.'/*.jsonl');
if (count($files) !== 1) {
    throw new RuntimeException('Se esperaba un journal propio del bootstrap E2E nuevo.');
}
$events = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($files[0], FILE_IGNORE_NEW_LINES));
if ($events[0]['state'] !== 'prepared' || end($events)['state'] !== 'schema_verified_awaiting_laravel_record'
    || $events[0]['target']['environment'] !== 'e2e' || $events[0]['target']['database'] !== 'galotxas_e2e'
    || $events[0]['ddl_sha256'] !== LeagueProvenanceMigration::SQL_SHA256
    || $events[0]['effective_sql_sha256'] !== LeagueProvenanceMigration::EFFECTIVE_SQL_SHA256) {
    throw new RuntimeException('Identidad/estados de journal E2E no corresponden al artefacto final.');
}
$hashes = [];
foreach (LeagueProvenanceMigration::TABLES as $table) {
    LeagueProvenanceMigration::verifyTable($pdo, $table, LeagueProvenanceMigration::MARKER.$events[0]['execution_token']);
    if ((int) DB::table($table)->count() !== 0) {
        throw new RuntimeException('Tabla de procedencia E2E inesperadamente poblada.');
    }
    $hashes[$table.'.sql'] = hash('sha256', LeagueProvenanceMigration::sql($table));
    $hashes[$table.'.effective.sql'] = hash_file('sha256', database_path('schema/league-provenance/'.$table.'.effective.sql'));
}
fwrite(STDOUT, 'B2.c2 E2E bootstrap PASS '.json_encode([
    'server' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
    'environment' => 'e2e',
    'database' => 'galotxas_e2e',
    'laravel_migration_rows' => 1,
    'empty_provenance_tables' => 3,
    'sql_sha256' => $hashes,
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
