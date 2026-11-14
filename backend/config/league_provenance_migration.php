<?php

return [
    // No implicit storage_path fallback: a container filesystem is not durable.
    // The isolated test bootstrap supplies its own temporary directory.
    'journal_directory' => env('LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY'),
];
