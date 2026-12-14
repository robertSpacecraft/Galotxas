#!/usr/bin/env bash

set -euo pipefail

for argument in "$@"; do
  if [[ "${argument}" == --b2* ]]; then
    printf '%s\n' 'El perfil B2 del host ha sido retirado.' >&2
    exit 64
  fi
done

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
GATE="${SCRIPT_DIR}/../docker/test-stack-gate.py"
GUARD="${SCRIPT_DIR}/../docker/compose-isolation-guard.sh"

# The variable is only an FD pointer. The gate verifies the inherited OFD in
# fdinfo; a forged, closed or reopened descriptor never authorizes reentry.
if [[ ! ${GALOTXAS_TEST_STACK_FD+x} ]]; then
  "${GUARD}" local-daemon
  exec /usr/bin/python3 -I -B "${GATE}" enter runner -- "$@"
fi
/usr/bin/python3 -I -B "${GATE}" verify runner >/dev/null

PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/../.." && pwd)"
COMPOSE_FILE="${PROJECT_ROOT}/backend/docker/docker-compose.test.yml"
COMPOSE_PROJECT_NAME="${BACKEND_TEST_COMPOSE_PROJECT_NAME-galotxas-test}"
SAFE_DOWN="${PROJECT_ROOT}/backend/docker/safe-compose-down.sh"
export COMPOSE_COMPATIBILITY=false COMPOSE_REMOVE_ORPHANS=false
COMPOSE=(
  docker compose
  --env-file /dev/null
  --project-name "${COMPOSE_PROJECT_NAME}"
  --file "${COMPOSE_FILE}"
)
cleanup_armed=false

cleanup() {
  local result=$?
  local status=${result}
  local cleanup_status=0
  local gate_status=0

  trap - EXIT

  if ${cleanup_armed}; then
    if "${SAFE_DOWN}" test "${COMPOSE_PROJECT_NAME}" "${COMPOSE_FILE}"; then
      :
    else
      cleanup_status=$?
      if [[ ${status} -eq 0 ]]; then
        status=1
      fi
    fi
  fi

  if /usr/bin/python3 -I -B "${GATE}" finish "${result}" "${cleanup_status}"; then
    :
  else
    gate_status=$?
    if [[ ${status} -eq 0 ]]; then
      status=${gate_status}
    fi
  fi
  printf 'test-stack-gate: result=%s cleanup=%s gate=%s\n' "${result}" "${cleanup_status}" "${gate_status}" >&2
  exit "${status}"
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

if [[ -z "${COMPOSE_PROJECT_NAME}" ]]; then
  printf 'test-stack-gate: PROJECT_INVALID phase=GUARD\n' >&2
  exit 1
fi
"${GUARD}" verify test "${COMPOSE_PROJECT_NAME}" "${COMPOSE_FILE}"
"${GUARD}" test-resources test "${COMPOSE_PROJECT_NAME}" empty
"${COMPOSE[@]}" build test
cleanup_armed=true
/usr/bin/python3 -I -B "${GATE}" phase RUNNING
"${COMPOSE[@]}" up --wait --wait-timeout 90 --no-deps --no-recreate test-db
endpoint="$("${GUARD}" test-resources test "${COMPOSE_PROJECT_NAME}" ready)"
read -r db_address db_hostname <<< "${endpoint}"

# This runs in the same container as PHPUnit, before Laravel can migrate or truncate.
read -r -d '' preflight <<'PHP' || :
function verifyTestRun(bool $condition, string $step): void
{
    if (!$condition) {
        fwrite(STDERR, "Verificación previa de PHPUnit fallida: $step.\n");
        exit(1);
    }
}

$step = 'aislamiento de la red';
try {
    $address = getenv('GALOTXAS_TEST_DB_ADDRESS');
    $routes = file('/proc/net/route', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    verifyTestRun(is_array($routes) && count($routes) === 2, $step);
    $route = preg_split('/\s+/', trim($routes[1]));
    $ip = unpack('V', inet_pton($address))[1];
    verifyTestRun($route[0] === 'eth0' && $route[1] !== '00000000' && $route[2] === '00000000'
        && ($ip & hexdec($route[7])) === hexdec($route[1])
        && trim(file_get_contents('/proc/sys/net/ipv6/conf/all/disable_ipv6')) === '1'
        && gethostbynamel('test-db') === [$address], $step);

    $step = 'montajes de PHPUnit';
    $mounts = [];
    foreach (file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES) as $line) {
        [$mount, $filesystem] = explode(' - ', $line, 2);
        $fields = explode(' ', $mount);
        $mounts[$fields[4]] = [explode(',', $fields[5]), explode(' ', $filesystem)[0]];
    }
    foreach (['/', '/var/www/.env.testing', '/var/www/app', '/var/www/config', '/var/www/tests', '/var/www/vendor'] as $path) {
        verifyTestRun(in_array('ro', $mounts[$path][0] ?? [], true), $step);
    }
    foreach (['/tmp', '/var/www/bootstrap/cache', '/var/www/storage'] as $path) {
        verifyTestRun(($mounts[$path][1] ?? null) === 'tmpfs' && (fileperms($path) & 0777) === 0700, $step);
    }

    $step = 'dependencias de Composer';
    $lock = json_decode(file_get_contents('composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    $installed = json_decode(file_get_contents('vendor/composer/installed.json'), true, flags: JSON_THROW_ON_ERROR);
    $inventory = static function (array $packages): array {
        $inventory = [];
        foreach ($packages as $package) {
            $inventory[$package['name']] = [
                $package['version'], $package['source']['reference'] ?? null, $package['dist']['reference'] ?? null,
            ];
        }
        ksort($inventory);

        return $inventory;
    };
    verifyTestRun($installed['dev'] === true
        && $inventory($installed['packages']) === $inventory([...$lock['packages'], ...$lock['packages-dev']]), $step);

    $step = 'carga de la aplicación Laravel';
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';

    $step = 'archivos de entorno de Laravel';
    $testingEnv = $app->environmentPath().'/.env.testing';
    verifyTestRun(glob($app->environmentPath().'/.env*') === [$testingEnv]
        && is_file($testingEnv) && filesize($testingEnv) === 0, $step);
    $step = 'caché de configuración de Laravel';
    verifyTestRun(!$app->configurationIsCached(), $step);
    $step = 'caché de rutas de Laravel';
    // The files service used by routesAreCached() is registered during bootstrap.
    verifyTestRun(!file_exists($app->getCachedRoutesPath()), $step);

    $step = 'arranque del kernel de Laravel';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $step = 'archivo de entorno efectivo de Laravel';
    verifyTestRun($app->environmentFilePath() === $testingEnv, $step);
    $step = 'entorno efectivo de Laravel';
    verifyTestRun($app->environment('testing'), $step);
    $step = 'conexión predeterminada de Laravel';
    verifyTestRun($app['config']['database.default'] === 'mariadb', $step);

    foreach (['DB_URL', 'DB_SOCKET'] as $name) {
        $step = "variable de proceso {$name}";
        $value = getenv($name);
        verifyTestRun($value !== false, "{$name} ausente del entorno del proceso");
        verifyTestRun($value === '', "{$name} debe estar explícitamente vacía en el proceso");
    }

    $step = 'resolución de la conexión MariaDB de Laravel';
    $db = $app['db']->connection();
    verifyTestRun($db->getDriverName() === 'mariadb', 'driver efectivo de Laravel');
    verifyTestRun($db->getConfig('host') === 'test-db', 'host efectivo de Laravel');
    verifyTestRun((string) $db->getConfig('port') === '3306', 'puerto efectivo de Laravel');
    verifyTestRun($db->getDatabaseName() === 'galotxas_testing', 'base efectiva de Laravel');
    verifyTestRun($db->getConfig('username') === 'galotxas_test', 'usuario efectivo de Laravel');
    verifyTestRun(!$db->getConfig('url'), 'URL efectiva de Laravel');
    verifyTestRun(!$db->getConfig('unix_socket'), 'socket efectivo de Laravel');
    verifyTestRun($db->getTablePrefix() === '', 'prefijo de tablas de Laravel');
    verifyTestRun(!$db->getConfig('read'), 'configuración de lectura alternativa de Laravel');
    verifyTestRun(!$db->getConfig('write'), 'configuración de escritura alternativa de Laravel');

    $step = 'identidad MariaDB de Laravel y del PDO de Copa';
    $query = 'SELECT DATABASE(), CURRENT_USER(), @@hostname, VERSION()';
    $write = $db->getPdo();
    $identity = $write->query($query)->fetch(PDO::FETCH_NUM);
    verifyTestRun(is_array($identity) && $identity[0] === 'galotxas_testing'
        && explode('@', $identity[1], 2)[0] === 'galotxas_test'
        && $identity[2] === getenv('GALOTXAS_TEST_DB_HOSTNAME')
        && preg_match('/^11\.4\..*MariaDB/i', $identity[3]) === 1
        && $db->getReadPdo()->query($query)->fetch(PDO::FETCH_NUM) === $identity
        && (new Tests\Support\ScheduleMutationFaultPdo)->query($query)->fetch(PDO::FETCH_NUM) === $identity, $step);

    $step = 'esquema inicialmente vacío';
    verifyTestRun((int) $write->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')
        ->fetchColumn() === 0, $step);
} catch (Throwable) {
    verifyTestRun(false, $step);
}
fwrite(STDOUT, "MariaDB aislada verificada para Laravel y el PDO de Copa: {$identity[3]}.\n");
PHP

"${COMPOSE[@]}" run --rm --no-deps \
  -e "GALOTXAS_TEST_DB_ADDRESS=${db_address}" -e "GALOTXAS_TEST_DB_HOSTNAME=${db_hostname}" \
  test sh -ec '
    umask 077
    mkdir -p storage/app/private storage/app/public storage/app/media storage/logs \
      storage/framework/cache/data storage/framework/sessions storage/framework/testing storage/framework/views
    php -d display_errors=0 -d log_errors=0 -r "$1"
    shift
    exec php artisan test "$@"
  ' sh "${preflight}" "$@"
