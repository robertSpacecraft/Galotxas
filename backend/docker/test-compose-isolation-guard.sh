#!/usr/bin/env bash

set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/../.." && pwd)"
GUARD="${SCRIPT_DIR}/compose-isolation-guard.sh"
SAFE_DOWN="${SCRIPT_DIR}/safe-compose-down.sh"
E2E_COMPOSE="${SCRIPT_DIR}/docker-compose.e2e.yml"
TEST_COMPOSE="${SCRIPT_DIR}/docker-compose.test.yml"
E2E_RUNNER="${PROJECT_ROOT}/frontend/scripts/run-e2e.sh"
TEST_RUNNER="${PROJECT_ROOT}/backend/scripts/run-tests.sh"
TEMP_DIR="$(mktemp -d)"

cleanup() {
  rm -rf -- "${TEMP_DIR}"
}

trap cleanup EXIT

# Baseline: 17 checks (2 positives, 13 exact negatives, 2 static checks).
# Two additional negatives below exercise the existing test-mode contract.
pass_count=0

expect_pass() {
  local description="$1"

  shift
  if ! "$@" >/dev/null 2>&1; then
    printf 'FAIL: %s\n' "${description}" >&2
    exit 1
  fi

  printf 'PASS: %s\n' "${description}"
  pass_count=$((pass_count + 1))
}

expect_fail() {
  local description="$1"
  local expected_code="$2"
  local expected_reason="$3"
  local actual_code=0

  shift 3
  if "$@" >/dev/null 2>"${TEMP_DIR}/negative.stderr"; then
    actual_code=0
  else
    actual_code=$?
  fi
  if [[ ${actual_code} -ne ${expected_code} ]] \
    || [[ "$(cat "${TEMP_DIR}/negative.stderr")" != "${expected_reason}" ]]; then
    printf 'FAIL: %s (unexpected code or reason)\n' "${description}" >&2
    exit 1
  fi

  printf 'PASS: %s\n' "${description}"
  pass_count=$((pass_count + 1))
}

docker compose \
  --project-name galotxas-e2e \
  --file "${E2E_COMPOSE}" \
  config > "${TEMP_DIR}/e2e.yml"
docker compose \
  --env-file /dev/null \
  --project-name galotxas-test \
  --file "${TEST_COMPOSE}" \
  config --format json > "${TEMP_DIR}/test.json"

expect_pass \
  "the resolved E2E configuration is isolated" \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/e2e.yml"
expect_pass \
  "the resolved backend-test configuration is isolated" \
  "${GUARD}" validate-config test galotxas-test "${TEMP_DIR}/test.json"

expect_fail \
  "E2E rejects the development project name" \
  1 "Compose isolation guard: expected project 'galotxas-e2e', received 'galotxas'." \
  "${GUARD}" validate-config e2e galotxas "${TEMP_DIR}/e2e.yml"

cp "${TEMP_DIR}/e2e.yml" "${TEMP_DIR}/development-volume.yml"
printf '\nunsafe_reference: docker_galotxas_db_data\n' >> "${TEMP_DIR}/development-volume.yml"
expect_fail \
  "E2E rejects a development-volume reference" \
  1 "Compose isolation guard: resolved configuration references the development database volume." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/development-volume.yml"

sed 's/DB_DATABASE: galotxas_e2e/DB_DATABASE: galotxas/' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/development-database.yml"
expect_fail \
  "E2E rejects a non-E2E database" \
  1 "Compose isolation guard: DB_DATABASE is not 'galotxas_e2e'." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/development-database.yml"

sed 's/APP_ENV: e2e/APP_ENV: local/' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/development-environment.yml"
expect_fail \
  "E2E rejects a non-E2E application environment" \
  1 "Compose isolation guard: APP_ENV is not 'e2e'." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/development-environment.yml"

sed 's/DB_HOST: db/DB_HOST: unapproved.invalid/' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/remote-host.yml"
expect_fail \
  "E2E rejects a remote host before migrations begin" \
  1 "Compose isolation guard: DB_HOST is not the isolated database service." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/remote-host.yml"

sed 's/DB_USERNAME: galotxas_e2e/DB_USERNAME: root/' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/unsafe-user.yml"
expect_fail \
  "E2E rejects a non-isolated database user" \
  1 "Compose isolation guard: DB_USERNAME is not the isolated database user." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/unsafe-user.yml"

awk '$1 == "DB_URL:" { print "      DB_URL: mariadb://unapproved.invalid/galotxas_e2e"; next } { print }' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/unsafe-url.yml"
expect_fail \
  "E2E rejects a URL override before migrations begin" \
  1 "Compose isolation guard: E2E must explicitly clear DB_URL before any migration." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/unsafe-url.yml"

awk '$1 == "DB_SOCKET:" { print "      DB_SOCKET: /run/mysqld/mysqld.sock"; next } { print }' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/unsafe-socket.yml"
expect_fail \
  "E2E rejects a socket override before migrations begin" \
  1 "Compose isolation guard: E2E must explicitly clear DB_SOCKET before any migration." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/unsafe-socket.yml"

sed 's@- /var/lib/mysql@- /var/lib/not-mysql@' \
  "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/wrong-db-tmpfs.yml"
expect_fail \
  "an app journal tmpfs does not replace the database tmpfs" \
  1 "Compose isolation guard: the isolated database service must use /var/lib/mysql tmpfs without persistent volumes." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/wrong-db-tmpfs.yml"

awk '
  /^  db:/ { in_db = 1 }
  in_db && /^  [[:alnum:]_-]+:/ && $1 != "db:" { in_db = 0 }
  in_db && /^    tmpfs:/ {
    print "    volumes:"
    print "      - type: volume"
    print "        source: unsafe_e2e_database"
    print "        target: /var/lib/mysql"
  }
  { print }
' "${TEMP_DIR}/e2e.yml" > "${TEMP_DIR}/persistent-e2e-database.yml"
expect_fail \
  "E2E rejects an arbitrary persistent database volume even with a journal tmpfs" \
  1 "Compose isolation guard: the isolated database service must use /var/lib/mysql tmpfs without persistent volumes." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/persistent-e2e-database.yml"

cp "${TEMP_DIR}/e2e.yml" "${TEMP_DIR}/fixed-development-container.yml"
printf '\ncontainer_name: galotxas_app\n' >> "${TEMP_DIR}/fixed-development-container.yml"
expect_fail \
  "E2E rejects fixed development container names" \
  1 "Compose isolation guard: resolved configuration contains a fixed development container name." \
  "${GUARD}" validate-config e2e galotxas-e2e "${TEMP_DIR}/fixed-development-container.yml"

expect_fail \
  "cleanup rejects a missing explicit project" \
  64 "Safe Compose cleanup requires an environment, explicit project and explicit Compose file." \
  "${SAFE_DOWN}" e2e
expect_fail \
  "E2E rejects an unexpected Compose file" \
  1 "Compose isolation guard: expected Compose file '${E2E_COMPOSE}', received '${TEST_COMPOSE}'." \
  "${GUARD}" verify e2e galotxas-e2e "${TEST_COMPOSE}"

expect_fail \
  "backend tests reject the development project" \
  1 "Compose isolation guard: expected project 'galotxas-test', received 'galotxas'." \
  "${GUARD}" validate-config test galotxas "${TEMP_DIR}/test.json"

sed 's/"DB_DATABASE": "galotxas_testing"/"DB_DATABASE": "galotxas"/' \
  "${TEMP_DIR}/test.json" > "${TEMP_DIR}/unsafe-test-database.json"
expect_fail \
  "backend tests reject a development database" \
  1 "Compose isolation guard: DB_DATABASE is not 'galotxas_testing'." \
  "${GUARD}" validate-config test galotxas-test "${TEMP_DIR}/unsafe-test-database.json"

if grep -Eq '(^|[[:space:]])(docker compose|"?\\$\\{?COMPOSE[^[:space:]]*)[^#]*[[:space:]]down([[:space:]]|$)' \
  "${E2E_RUNNER}" "${TEST_RUNNER}"; then
  printf 'FAIL: a runner bypasses safe-compose-down.sh.\n' >&2
  exit 1
fi
printf 'PASS: runners do not invoke Compose down directly\n'
pass_count=$((pass_count + 1))

grep -Fq -- '--project-name "${PROJECT_NAME}"' "${SAFE_DOWN}" \
  || {
    printf 'FAIL: safe cleanup does not pass an explicit project.\n' >&2
    exit 1
  }
printf 'PASS: safe cleanup always passes an explicit project\n'
pass_count=$((pass_count + 1))

printf '%d isolation guard checks passed.\n' "${pass_count}"
