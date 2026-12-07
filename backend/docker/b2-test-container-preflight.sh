#!/bin/sh
# Invoked only by the fixed B2 entrypoint. No test/command arguments.
# LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.
set -eu
umask 077
[ "$#" -eq 0 ] || exit 78
[ "$(id -u)" = 1000 ] && [ "$(id -g)" = 1000 ] || exit 78

# Check the actual kernel mounts BEFORE PHP, Laravel or a write probe.
# The synthetic suite extracts this exact awk program; no production path
# or environment override exists for mountinfo.
awk '
  function option(list, name) { return index("," list ",", "," name ",") > 0 }
  $5 == "/var/www" { code++; code_id=$1; if (!option($6,"ro")) bad=1 }
  $5 == "/var/www/storage/logs" { logs++; logs_id=$1; if (!option($6,"rw")) bad=1 }
  $5 ~ /^\/var\/www\// && $5 != "/var/www/storage/logs" { bad=1 }
  $5 == "/tmp" {
    scratch++;
    for (i=7; i<=NF; i++) if ($i=="-" && $(i+1)!="tmpfs") bad=1;
    if (!option($6,"rw")) bad=1
  }
  END { exit !(code==1 && logs==1 && scratch==1 && code_id!=logs_id && !bad) }
' /proc/self/mountinfo || exit 78

for path in /var/www /var/www/storage /var/www/storage/logs /var/www/vendor /tmp; do
  [ ! -L "$path" ] || exit 78
done

php <<'PHP'
<?php
// This phase deliberately does not load vendor or bootstrap Laravel.
function insist(bool $ok): void {
    if (! $ok) {
        throw new RuntimeException('B2 isolated preflight rejected');
    }
}
function privateFile(string $path): void {
    $s = lstat($path);
    insist($s !== false && ($s['mode'] & 0170000) === 0100000
        && ($s['mode'] & 0777) === 0600 && $s['uid'] === 1000
        && $s['gid'] === 1000 && $s['nlink'] === 1 && ! is_link($path));
}
try {
    umask(0077);
    insist(function_exists('posix_geteuid') && posix_geteuid() === 1000 && posix_getegid() === 1000);
    insist(getenv('LARAVEL_STORAGE_PATH') === false);
    $session = getenv('GALOTXAS_TEST_STACK_SESSION');
    insist(is_string($session) && preg_match('/\A[0-9a-f]{32}\z/', $session) === 1);
    $logs = '/var/www/storage/logs';
    $s = lstat($logs);
    insist($s !== false && ($s['mode'] & 0777) === 0700 && $s['uid'] === 1000 && $s['gid'] === 1000);
    privateFile($logs.'/nonce');
    privateFile($logs.'/permit.json');
    insist(file_get_contents($logs.'/nonce') === $session."\n");
    $permit = json_decode(file_get_contents($logs.'/permit.json'), true, flags: JSON_THROW_ON_ERROR);
    insist($permit['session'] === $session && in_array($permit['mode'], ['preflight', 'first-case'], true));
    $expected = [
        'APP_ENV' => 'testing', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'mariadb',
        'DB_HOST' => 'test-db', 'DB_PORT' => '3306', 'DB_DATABASE' => 'galotxas_testing',
        'DB_USERNAME' => 'galotxas_test', 'DB_PASSWORD' => 'galotxas_test', 'DB_URL' => '', 'DB_SOCKET' => '',
        'LOG_CHANNEL' => 'single', 'LOG_STACK' => 'single', 'LOG_LEVEL' => 'debug',
        'LOG_DEPRECATIONS_CHANNEL' => 'null', 'FILESYSTEM_DISK' => 'local',
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'SPA_SESSION_AUTH_ENABLED' => 'false',
    ];
    foreach (['CONFIG', 'ROUTES', 'EVENTS', 'SERVICES', 'PACKAGES'] as $name) {
        $expected['APP_'.$name.'_CACHE'] = '/tmp/b2/'.strtolower($name).'.php';
    }
    foreach ($expected as $name => $value) {
        insist(getenv($name) === $value);
    }
    foreach (['.env', '.env.testing', '.env.testing.encrypted'] as $file) {
        insist(! file_exists('/var/www/'.$file) && ! is_link('/var/www/'.$file));
    }
    foreach (['config', 'routes', 'events', 'services', 'packages'] as $name) {
        insist(! file_exists('/tmp/b2/'.$name.'.php'));
    }
    insist(! file_exists('/tmp/b2') && mkdir('/tmp/b2', 0700));
    foreach (['views', 'composer', 'composer-cache'] as $directory) {
        insist(mkdir('/tmp/b2/'.$directory, 0700));
    }
    // A permissions failure is insufficient: require the kernel RO failure.
    setlocale(LC_ALL, 'C');
    error_clear_last();
    $probe = @fopen('/var/www/storage/framework/.b2-'.$session, 'x');
    $error = error_get_last();
    insist($probe === false && str_contains($error['message'] ?? '', 'Read-only file system'));
    $canary = fopen($logs.'/canary', 'x');
    insist($canary !== false && fwrite($canary, $session) === strlen($session));
    insist(fflush($canary) && fsync($canary));
    fclose($canary);
    privateFile($logs.'/canary');
    $addresses = gethostbynamel('test-db');
    insist(is_array($addresses) && count($addresses) === 1 && $addresses[0] === $permit['database_ip']);
    $pdo = new PDO('mysql:host=test-db;port=3306;dbname=galotxas_testing;charset=utf8mb4',
        'galotxas_test', 'galotxas_test', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    $identity = $pdo->query('SELECT @@hostname AS host, DATABASE() AS db, CURRENT_USER() AS user, VERSION() AS version')->fetch(PDO::FETCH_ASSOC);
    insist($identity['host'] === $permit['database_hostname'] && $identity['db'] === 'galotxas_testing'
        && $identity['user'] === 'galotxas_test@%' && str_starts_with($identity['version'], '11.4.')
        && str_contains($identity['version'], 'MariaDB'));
    insist((int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'galotxas_testing'")->fetchColumn() === 0);
    $pdo = null;
} catch (Throwable $failure) {
    fwrite(STDERR, "B2: isolated preflight rejected before Laravel\n");
    exit(78);
}
PHP

# Composer is already in the image. No install, update, plugins or scripts.
# Validate the lock against composer.json and check every locked requirement.
composer --no-interaction --no-plugins --no-scripts validate --no-check-publish
composer --no-interaction --no-plugins --no-scripts check-platform-reqs --lock

mode="$(php <<'PHP'
<?php
function insist(bool $ok): void {
    if (! $ok) {
        throw new RuntimeException('B2 Laravel preflight rejected');
    }
}
try {
    umask(0077);
    $session = getenv('GALOTXAS_TEST_STACK_SESSION');
    $logs = '/var/www/storage/logs';
    $permit = json_decode(file_get_contents($logs.'/permit.json'), true, flags: JSON_THROW_ON_ERROR);
    require '/var/www/vendor/autoload.php';
    $packages = Composer\InstalledVersions::getInstalledPackages();
    $root = Composer\InstalledVersions::getRootPackage()['name'];
    $packages = array_values(array_filter($packages, static fn ($p) => $p !== $root
        && Composer\InstalledVersions::getPrettyVersion($p) !== null));
    sort($packages);
    $expected = array_keys($permit['packages']);
    sort($expected);
    insist($packages === $expected);
    foreach ($permit['packages'] as $name => [$version, $source, $dist]) {
        insist(Composer\InstalledVersions::getPrettyVersion($name) === $version
            && Composer\InstalledVersions::getReference($name) === ($source ?? $dist));
    }
    $app = require '/var/www/bootstrap/app.php';
    insist(! $app->configurationIsCached());
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    insist(! $app->configurationIsCached() && $app->storagePath() === '/var/www/storage');
    foreach (['Config', 'Routes', 'Events', 'Services', 'Packages'] as $name) {
        $method = 'getCached'.$name.'Path';
        insist($app->$method() === '/tmp/b2/'.strtolower($name).'.php');
    }
    $config = $app->make('config');
    foreach (['database.default' => 'mariadb', 'logging.default' => 'single',
        'logging.channels.single.path' => $logs.'/laravel.log',
        'logging.channels.emergency.path' => $logs.'/laravel.log',
        'filesystems.default' => 'local', 'cache.default' => 'array',
        'session.driver' => 'array', 'queue.default' => 'sync', 'view.compiled' => '/tmp/b2/views'] as $key => $value) {
        insist($config->get($key) === $value);
    }
    $connection = $app->make('db')->connection();
    foreach (['driver' => 'mariadb', 'host' => 'test-db', 'port' => '3306',
        'database' => 'galotxas_testing', 'username' => 'galotxas_test'] as $key => $value) {
        insist((string) $connection->getConfig($key) === $value);
    }
    insist(! $connection->getConfig('url') && ! $connection->getConfig('unix_socket')
        && ! $connection->getConfig('read') && ! $connection->getConfig('write'));
    $pdo = $connection->getPdo(); // The actual write PDO used before migrate:fresh.
    $row = $pdo->query('SELECT @@hostname AS host, DATABASE() AS db, CURRENT_USER() AS user')->fetch(PDO::FETCH_ASSOC);
    insist($row['host'] === $permit['database_hostname'] && $row['db'] === 'galotxas_testing'
        && $row['user'] === 'galotxas_test@%' && ! $pdo->inTransaction());
    insist((int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'galotxas_testing'")->fetchColumn() === 0);
    $receipt = fopen($logs.'/preflight-ok.json', 'x');
    insist($receipt !== false);
    $data = json_encode(['session' => $session, 'mode' => $permit['mode']], JSON_THROW_ON_ERROR);
    insist(fwrite($receipt, $data) === strlen($data) && fflush($receipt) && fsync($receipt));
    fclose($receipt);
    echo $permit['mode'];
} catch (Throwable $failure) {
    fwrite(STDERR, "B2: dependency/Laravel/destination preflight rejected\n");
    exit(78);
}
PHP
)"

case "$mode" in
  preflight) exit 0 ;;
  first-case)
    exec php artisan test --do-not-cache-result \
      --log-junit /var/www/storage/logs/junit.xml \
      --filter '/^Tests\\Feature\\CupProtectedMutationTest::test_pure_cup_builder_deletes_have_exact_physical_counts$/' \
      tests/Feature/CupProtectedMutationTest.php
    ;;
  *) exit 78 ;;
esac
