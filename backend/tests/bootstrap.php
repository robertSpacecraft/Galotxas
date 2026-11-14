<?php

require dirname(__DIR__).'/vendor/autoload.php';

// Every PHPUnit process owns a different directory, including the first
// migrate:fresh and direct up() calls in historical migration harnesses.
$journalDirectory = sys_get_temp_dir().'/galotxas-b2c2-tests-'.getmypid().'-'.bin2hex(random_bytes(12));
if (! mkdir($journalDirectory, 0700)) {
    throw new RuntimeException('No se puede aislar el journal de pruebas.');
}
putenv('LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY='.$journalDirectory);
$_ENV['LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY'] = $journalDirectory;
$_SERVER['LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY'] = $journalDirectory;

register_shutdown_function(static function () use ($journalDirectory): void {
    // Retain failed-test journals alongside that run's log when requested.
    if (getenv('KEEP_B2C2_TEST_JOURNALS') === '1') {
        fwrite(STDERR, 'B2.c2 test journals retained: '.$journalDirectory."\n");

        return;
    }
    foreach (glob($journalDirectory.'/*.jsonl') as $file) {
        unlink($file);
    }
    rmdir($journalDirectory);
});
