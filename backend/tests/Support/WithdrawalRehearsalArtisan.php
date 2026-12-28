<?php

declare(strict_types=1);

use Symfony\Component\Console\Input\ArgvInput;

// The real artisan entry point over the migration files of the rehearsed release.
define('LARAVEL_START', microtime(true));
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->useDatabasePath((string) getenv('REHEARSAL_DATABASE_PATH'));

exit($app->handleCommand(new ArgvInput));
