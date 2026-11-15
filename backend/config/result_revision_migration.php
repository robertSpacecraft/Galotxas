<?php

return [
    // Independent durable journal; never fall back to ephemeral storage_path.
    'journal_directory' => env('RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY'),
];
