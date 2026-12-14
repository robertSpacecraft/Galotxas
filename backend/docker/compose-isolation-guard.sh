#!/usr/bin/env bash

set -euo pipefail

if [[ "${2:-}" == b2 ]]; then
  printf '%s\n' 'El perfil B2 del host ha sido retirado.' >&2
  exit 64
fi

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
TEMP_CONFIG=""

cleanup_temp_config() {
  if [[ -n "${TEMP_CONFIG}" ]]; then
    rm -f -- "${TEMP_CONFIG}"
  fi
}

trap cleanup_temp_config EXIT

fail() {
  printf 'Compose isolation guard: %s\n' "$*" >&2
  exit 1
}

usage() {
  cat >&2 <<'EOF'
Usage:
  compose-isolation-guard.sh verify <test|e2e> <project> <compose-file>
  compose-isolation-guard.sh validate-config <test|e2e> <project> <resolved-config>
  compose-isolation-guard.sh local-daemon
  compose-isolation-guard.sh test-resources test galotxas-test <empty|ready|cleanup>
EOF
  exit 64
}

assert_local_daemon() {
  local endpoint

  if [[ -n "${DOCKER_CONTEXT:-}" || -z "${DOCKER_HOST:-}" ]]; then
    endpoint="$(docker context inspect --format '{{(index .Endpoints "docker").Host}}')" \
      || fail "cannot identify the Docker endpoint."
  else
    endpoint="${DOCKER_HOST}"
  fi
  [[ "${endpoint}" == unix:///* && -S "${endpoint#unix://}" ]] \
    || fail "backend testing requires a local Docker Unix socket."
}

validate_test_config() {
  /usr/bin/python3 -I -B - "$1" "${SCRIPT_DIR}/.." <<'PY'
import json
import os
from pathlib import Path
import sys

def require(condition, reason):
    if not condition:
        sys.exit(f"Compose isolation guard: {reason}.")

session = os.environ.get("GALOTXAS_TEST_STACK_SESSION", "")
root = Path(sys.argv[2]).resolve()
try:
    config = json.loads(Path(sys.argv[1]).read_text())
    services = config["services"]
    require(config.get("name") == "galotxas-test" and set(services) == {"test", "test-db"},
            "unexpected backend testing project or services")
    require(not any(config.get(key) for key in ("volumes", "secrets", "configs")),
            "backend testing cannot use persistent volumes, secrets or configs")
    networks = config["networks"]
    network = networks["test"]
    gateway = "com.docker.network.bridge.gateway_mode_ipv4"
    session_label = "org.galotxas.test.session"
    require(set(networks) == {"test"} and network.get("name") == "galotxas-test_test"
            and network.get("internal") is True and not network.get("external")
            and not network.get("enable_ipv6") and network.get("driver") == "bridge"
            and network.get("driver_opts") == {gateway: "isolated"}
            and network.get("labels", {}).get(session_label) == session,
            "backend testing requires its own internal bridge with an isolated gateway")

    for service in services.values():
        require(set(service["networks"]) == {"test"} and service["dns"] == ["127.0.0.1"]
                and service["sysctls"].get("net.ipv6.conf.all.disable_ipv6") == "1"
                and service["labels"].get(session_label) == session
                and service["logging"].get("driver") == "none"
                and all(service["environment"].get(key) == "" for key in (
                    "HTTP_PROXY", "HTTPS_PROXY", "ALL_PROXY", "NO_PROXY",
                    "http_proxy", "https_proxy", "all_proxy", "no_proxy",
                ))
                and not any(service.get(key) for key in (
                    "ports", "network_mode", "links", "external_links", "extra_hosts",
                    "privileged", "container_name", "devices", "device_cgroup_rules",
                    "cap_add", "pid", "ipc", "uts", "volumes_from", "env_file",
                    "configs", "secrets", "provider", "post_start", "pre_stop", "use_api_socket",
                )), "unsafe backend testing service configuration")

    db = services["test-db"]
    require(db.get("tmpfs") == ["/var/lib/mysql"] and not db.get("volumes"),
            "MariaDB must use only tmpfs for /var/lib/mysql")
    app = services["test"]
    expected_env = {
        "APP_ENV": "testing", "DB_CONNECTION": "mariadb", "DB_HOST": "test-db",
        "DB_PORT": "3306", "DB_DATABASE": "galotxas_testing", "DB_USERNAME": "galotxas_test",
        "DB_URL": "", "DB_SOCKET": "",
    }
    env = app["environment"]
    require(env.get("DB_DATABASE") == expected_env["DB_DATABASE"],
            "DB_DATABASE is not 'galotxas_testing'")
    require(all(env.get(key) == value for key, value in expected_env.items())
            and db["environment"].get("MARIADB_DATABASE") == expected_env["DB_DATABASE"]
            and db["environment"].get("MARIADB_USER") == expected_env["DB_USERNAME"]
            and env.get("DB_PASSWORD") and env["DB_PASSWORD"] == db["environment"].get("MARIADB_PASSWORD"),
            "unsafe backend testing database configuration")
    require(app.get("user") == "1000:1000" and app.get("read_only") is True
            and app.get("cap_drop") == ["ALL"]
            and app.get("security_opt") == ["no-new-privileges:true"]
            and app.get("working_dir") == "/var/www",
            "the backend testing process must have a read-only root and no capabilities")
    tmpfs_options = ":mode=0700,uid=1000,gid=1000,nosuid,nodev"
    require(set(app["tmpfs"]) == {
        path + tmpfs_options for path in ("/tmp", "/var/www/bootstrap/cache", "/var/www/storage")
    }, "unexpected backend testing write paths")

    sources = {
        ".env.testing", "app", "artisan", "bootstrap/app.php", "bootstrap/providers.php", "composer.json", "composer.lock",
        "config", "database", "Dockerfile", "docker/app/nginx/default.conf", "docker/production",
        "phpunit.xml", "public/css", "public/js", "railway.json", "resources", "routes", "tests", "vendor",
    }
    require(len(app["volumes"]) == len(sources), "unexpected backend testing mount count")
    for mount in app["volumes"]:
        target = mount["target"]
        relative = target.removeprefix("/var/www/")
        source = root / ("docker/phpunit.env" if relative == ".env.testing" else relative)
        require(target == f"/var/www/{relative}" and relative in sources
                and mount.get("type") == "bind" and mount.get("read_only") is True
                and mount.get("source") == str(source) and source.resolve(strict=True) == source
                and mount.get("bind", {}).get("create_host_path", False) is False,
                "unexpected or writable backend testing bind mount")
        if relative == ".env.testing":
            require(source.is_file() and source.stat().st_size == 0,
                    "the backend testing environment file must be empty")
        sources.remove(relative)
except (KeyError, OSError, TypeError, ValueError):
    sys.exit("Compose isolation guard: cannot validate resolved backend testing configuration.")
PY
}

test_resources() {
  # Print only immutable IDs for cleanup, or the verified MariaDB endpoint.
  /usr/bin/python3 -I -B - "$1" <<'PY'
import ipaddress
import json
import os
import re
import subprocess
import sys

def require(condition, reason):
    if not condition:
        sys.exit(f"Compose isolation guard: {reason}.")

def docker(*args):
    return subprocess.check_output(["docker", *args], text=True, stderr=subprocess.DEVNULL, timeout=30)

def rows(args, *fields):
    template = "[" + ",".join("{{json " + field + "}}" for field in fields) + "]"
    return [json.loads(line) for line in docker(*args, "--format", template).splitlines()]

def inspect(kind, object_id, *fields):
    row, = rows([kind, "inspect", object_id], *fields)
    return row

phase = sys.argv[1]
project = "galotxas-test"
network_name = project + "_test"
project_label = "com.docker.compose.project"
session_label = "org.galotxas.test.session"
session = os.environ.get("GALOTXAS_TEST_STACK_SESSION")

def belongs(name, label):
    return label == project or name.startswith((project + "-", project + "_"))

try:
    require(phase in ("empty", "ready", "cleanup") and session, "missing backend test session")
    label = f'(.Label "{project_label}")'
    containers = rows(["ps", "-a", "--no-trunc"], ".ID", ".Names", label, ".State")
    networks = rows(["network", "ls", "--no-trunc"], ".ID", ".Name", label)
    volumes = rows(["volume", "ls"], ".Name", label)
    require(not any(belongs(*row) for row in volumes), "unexpected backend testing volume")
    if phase != "cleanup":
        require(not any(label == "galotxas-e2e" and state not in ("exited", "dead")
                        for _, _, label, state in containers), "E2E is active")
    containers = [row for row in containers if belongs(row[1], row[2])]
    networks = [row for row in networks if belongs(row[1], row[2])]
    if phase == "empty":
        require(not containers and not networks, "backend test resources already exist; verify their ownership")
        sys.exit(0)

    require(len(networks) <= 1, "unexpected backend testing networks")
    known_ids = set()
    database = None
    for object_id, name, project_owner, _ in containers:
        require(re.fullmatch(r"[a-f0-9]{64}", object_id) and project_owner == project,
                "unattributed backend testing container")
        labels, = inspect("container", object_id, ".Config.Labels")
        service = labels.get("com.docker.compose.service")
        db = service == "test-db" and name == project + "-test-db-1"
        oneoff = service == "test" and re.fullmatch(project + r"-test-run-[a-f0-9]+", name)
        require((db or oneoff) and labels.get(project_label) == project
                and labels.get(session_label) == session, "container belongs to another or unknown run")
        known_ids.add(object_id)
        if db:
            database = object_id

    network_id = None
    if networks:
        network_id, name, project_owner = networks[0]
        require(re.fullmatch(r"[a-f0-9]{64}", network_id) and name == network_name
                and project_owner == project, "unattributed backend testing network")
        labels, internal, driver, ipv6, opts, members = inspect(
            "network", network_id, ".Labels", ".Internal", ".Driver", ".EnableIPv6", ".Options", ".Containers")
        require(labels.get(project_label) == project and labels.get("com.docker.compose.network") == "test"
                and labels.get(session_label) == session and set(members or {}) <= known_ids,
                "network belongs to another run or has an unknown endpoint")

    if phase == "cleanup":
        for object_id in sorted(known_ids):
            print("container", object_id)
        if network_id:
            print("network", network_id)
        sys.exit(0)

    require(network_id and database and known_ids == {database} and set(members or {}) == {database}
            and internal is True and driver == "bridge" and not ipv6
            and opts.get("com.docker.network.bridge.gateway_mode_ipv4") == "isolated",
            "MariaDB is not alone on the isolated backend testing bridge")
    healthy, mounts, ports, publication, attached, hostname = inspect(
        "container", database, ".State.Health.Status", ".Mounts", ".HostConfig.PortBindings",
        ".NetworkSettings.Ports", ".NetworkSettings.Networks", ".Config.Hostname")
    require(healthy == "healthy" and not ports and not any((publication or {}).values())
            and all(mount["Type"] == "tmpfs" and mount["Destination"] == "/var/lib/mysql" for mount in mounts)
            and set(attached) == {network_name} and attached[network_name]["NetworkID"] == network_id
            and docker("exec", database, "stat", "-f", "-c", "%T", "/var/lib/mysql").strip() == "tmpfs"
            and re.fullmatch(r"[a-f0-9]{12}", hostname), "unexpected live MariaDB configuration")
    print(ipaddress.IPv4Address(attached[network_name]["IPAddress"]), hostname)
except (AttributeError, KeyError, OSError, TypeError, ValueError, subprocess.SubprocessError):
    sys.exit("Compose isolation guard: live backend testing resources could not be verified.")
PY
}

configure_expectations() {
  local mode="$1"

  case "${mode}" in
    test)
      EXPECTED_PROJECT="galotxas-test"
      EXPECTED_COMPOSE_FILE="${SCRIPT_DIR}/docker-compose.test.yml"
      EXPECTED_APP_ENV="testing"
      EXPECTED_DATABASE="galotxas_testing"
      EXPECTED_DATABASE_SERVICE="test-db"
      EXPECTED_DATABASE_HOST="test-db"
      EXPECTED_DATABASE_USER="galotxas_test"
      ;;
    e2e)
      EXPECTED_PROJECT="galotxas-e2e"
      EXPECTED_COMPOSE_FILE="${SCRIPT_DIR}/docker-compose.e2e.yml"
      EXPECTED_APP_ENV="e2e"
      EXPECTED_DATABASE="galotxas_e2e"
      EXPECTED_DATABASE_SERVICE="db"
      EXPECTED_DATABASE_HOST="db"
      EXPECTED_DATABASE_USER="galotxas_e2e"
      ;;
    *)
      fail "unknown environment '${mode}'."
      ;;
  esac
}

assert_project() {
  local project="$1"

  [[ "${project}" == "${EXPECTED_PROJECT}" ]] \
    || fail "expected project '${EXPECTED_PROJECT}', received '${project}'."
  [[ "${project}" != "galotxas" ]] \
    || fail "the development project cannot be used for tests."
}

config_has_environment_value() {
  local config_file="$1"
  local key="$2"
  local expected="$3"

  awk -v key="${key}" -v expected="${expected}" '
    $1 == key ":" {
      found = 1
      value = $2
      gsub(/^["\047]|["\047]$/, "", value)
      if (value != expected) {
        invalid = 1
      }
    }
    END { exit(found && !invalid ? 0 : 1) }
  ' "${config_file}"
}

validate_resolved_config() {
  local project="$1"
  local config_file="$2"

  [[ -f "${config_file}" ]] || fail "resolved configuration was not found."
  assert_project "${project}"
  if [[ "${mode}" == test ]]; then
    validate_test_config "${config_file}"
    return
  fi

  awk -v expected="${project}" '
    $1 == "name:" {
      value = $2
      gsub(/^["\047]|["\047]$/, "", value)
      if (value == expected) {
        found = 1
      }
    }
    END { exit(found ? 0 : 1) }
  ' "${config_file}" \
    || fail "resolved Compose name is not '${project}'."

  config_has_environment_value "${config_file}" "APP_ENV" "${EXPECTED_APP_ENV}" \
    || fail "APP_ENV is not '${EXPECTED_APP_ENV}'."
  config_has_environment_value "${config_file}" "DB_DATABASE" "${EXPECTED_DATABASE}" \
    || fail "DB_DATABASE is not '${EXPECTED_DATABASE}'."
  config_has_environment_value "${config_file}" "MARIADB_DATABASE" "${EXPECTED_DATABASE}" \
    || fail "MARIADB_DATABASE is not '${EXPECTED_DATABASE}'."
  config_has_environment_value "${config_file}" "DB_HOST" "${EXPECTED_DATABASE_HOST}" \
    || fail "DB_HOST is not the isolated database service."
  config_has_environment_value "${config_file}" "DB_PORT" "3306" \
    || fail "DB_PORT is not the isolated database port."
  config_has_environment_value "${config_file}" "DB_USERNAME" "${EXPECTED_DATABASE_USER}" \
    || fail "DB_USERNAME is not the isolated database user."
  config_has_environment_value "${config_file}" "MARIADB_USER" "${EXPECTED_DATABASE_USER}" \
    || fail "MARIADB_USER is not the isolated database user."
  if [[ "${mode}" == "e2e" ]]; then
    config_has_environment_value "${config_file}" "DB_URL" "" \
      || fail "E2E must explicitly clear DB_URL before any migration."
    config_has_environment_value "${config_file}" "DB_SOCKET" "" \
      || fail "E2E must explicitly clear DB_SOCKET before any migration."
  fi

  if grep -Eq '(^|[^[:alnum:]_-])(docker_)?galotxas_db_data([^[:alnum:]_-]|$)' "${config_file}"; then
    fail "resolved configuration references the development database volume."
  fi

  if grep -Eq '^[[:space:]]*container_name:[[:space:]]*(galotxas_app|galotxas_web|galotxas_db)([[:space:]]|$)' "${config_file}"; then
    fail "resolved configuration contains a fixed development container name."
  fi

  if grep -Eq '^[[:space:]]*container_name:' "${config_file}"; then
    fail "test configurations must not use fixed container names."
  fi

  if grep -Eq '(^|[^[:alnum:]_-])galotxas_net([^[:alnum:]_-]|$)' "${config_file}"; then
    fail "resolved configuration references the development network."
  fi

  # A tmpfs on app (for example the E2E journal) says nothing about the
  # database. Require /var/lib/mysql on the database service itself, with no
  # bind/named-volume override of its data directory.
  awk -v service="${EXPECTED_DATABASE_SERVICE}" '
    /^  [[:alnum:]_-]+:/ { in_database = ($1 == service ":"); in_tmpfs = 0 }
    in_database && /^    [[:alnum:]_-]+:/ {
      in_tmpfs = ($1 == "tmpfs:")
      if ($1 == "volumes:") unsafe_volume = 1
    }
    in_database && in_tmpfs && $1 == "-" && $2 ~ /^\/var\/lib\/mysql(:|$)/ { mysql_tmpfs = 1 }
    END { exit(mysql_tmpfs && !unsafe_volume ? 0 : 1) }
  ' "${config_file}" \
    || fail "the isolated database service must use /var/lib/mysql tmpfs without persistent volumes."
}

assert_owned_resource_names() {
  local project="$1"
  local resource_type="$2"
  local names
  local name

  case "${resource_type}" in
    container)
      names="$(docker ps -a \
        --filter "label=com.docker.compose.project=${project}" \
        --format '{{.Names}}')"
      ;;
    network)
      names="$(docker network ls \
        --filter "label=com.docker.compose.project=${project}" \
        --format '{{.Name}}')"
      ;;
    volume)
      names="$(docker volume ls \
        --filter "label=com.docker.compose.project=${project}" \
        --format '{{.Name}}')"
      ;;
    *)
      fail "unsupported resource type '${resource_type}'."
      ;;
  esac

  while IFS= read -r name; do
    [[ -z "${name}" ]] && continue

    case "${name}" in
      "${project}-"*|"${project}_"*)
        ;;
      *)
        fail "${resource_type} '${name}' is labelled for '${project}' without its project prefix."
        ;;
    esac

    case "${name}" in
      galotxas-app-1|galotxas-web-1|galotxas-db-1|galotxas_app|galotxas_web|galotxas_db|docker_galotxas_db_data|galotxas_galotxas_db_data)
        fail "development ${resource_type} '${name}' must not belong to '${project}'."
        ;;
    esac
  done <<< "${names}"
}

verify_compose() {
  local mode="$1"
  local project="$2"
  local compose_file="$3"
  local expected_file
  local actual_file
  local resolved_config
  local server_version
  local server_major

  assert_project "${project}"
  [[ -f "${compose_file}" ]] || fail "Compose file '${compose_file}' was not found."

  expected_file="$(realpath -e "${EXPECTED_COMPOSE_FILE}")"
  actual_file="$(realpath -e "${compose_file}")"
  [[ "${actual_file}" == "${expected_file}" ]] \
    || fail "expected Compose file '${expected_file}', received '${actual_file}'."

  resolved_config="$(mktemp)"
  TEMP_CONFIG="${resolved_config}"

  if [[ "${mode}" == test ]]; then
    assert_local_daemon
    server_version="$(docker version --format '{{.Server.Version}}')" \
      || fail "cannot identify the local Docker Engine."
    server_major="${server_version%%.*}"
    [[ "${server_major}" =~ ^[0-9]+$ && "${server_major}" -ge 28 ]] \
      || fail "backend testing requires Docker Engine 28 or newer for the isolated gateway."
    docker compose --env-file /dev/null --project-name "${project}" --file "${actual_file}" \
      config --format json > "${resolved_config}"
    validate_resolved_config "${project}" "${resolved_config}"
    return
  fi

  docker compose \
    --project-name "${project}" \
    --file "${actual_file}" \
    config > "${resolved_config}"

  validate_resolved_config "${project}" "${resolved_config}"
  assert_owned_resource_names "${project}" container
  assert_owned_resource_names "${project}" network
  assert_owned_resource_names "${project}" volume

  rm -f -- "${resolved_config}"
  TEMP_CONFIG=""
}

command_name="${1:-}"
if [[ "${command_name}" == local-daemon && $# == 1 ]]; then
  assert_local_daemon
  exit
fi

mode="${2:-}"
project="${3:-}"
subject="${4:-}"

[[ -n "${command_name}" && -n "${mode}" && -n "${project}" && -n "${subject}" ]] || usage

configure_expectations "${mode}"

case "${command_name}" in
  verify)
    verify_compose "${mode}" "${project}" "${subject}"
    ;;
  validate-config)
    validate_resolved_config "${project}" "${subject}"
    ;;
  test-resources)
    [[ "${mode}" == test ]] || usage
    assert_project "${project}"
    assert_local_daemon
    test_resources "${subject}"
    ;;
  *)
    usage
    ;;
esac
