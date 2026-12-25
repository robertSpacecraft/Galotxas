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

// B2.c2b has a separate journal identity and directory, including historical DDL tests.
$revisionJournalDirectory = sys_get_temp_dir().'/galotxas-b2c2b-tests-'.getmypid().'-'.bin2hex(random_bytes(12));
if (! mkdir($revisionJournalDirectory, 0700)) {
    throw new RuntimeException('No se puede aislar el journal de revisiones de pruebas.');
}
putenv('RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY='.$revisionJournalDirectory);
$_ENV['RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY'] = $revisionJournalDirectory;
$_SERVER['RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY'] = $revisionJournalDirectory;
register_shutdown_function(static function () use ($revisionJournalDirectory): void {
    if (getenv('KEEP_B2C2B_TEST_JOURNALS') === '1') {
        fwrite(STDERR, 'B2.c2b test journals retained: '.$revisionJournalDirectory."\n");

        return;
    }
    foreach (glob($revisionJournalDirectory.'/*.jsonl') as $file) {
        unlink($file);
    }
    rmdir($revisionJournalDirectory);
});
