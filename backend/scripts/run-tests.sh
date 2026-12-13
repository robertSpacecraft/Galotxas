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

# The variable is only an FD pointer. The gate verifies the inherited OFD in
# fdinfo; a forged, closed or reopened descriptor never authorizes reentry.
if [[ ! ${GALOTXAS_TEST_STACK_FD+x} ]]; then
  exec /usr/bin/python3 -I -B "${GATE}" enter runner -- "$@"
fi
/usr/bin/python3 -I -B "${GATE}" verify runner >/dev/null

PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/../.." && pwd)"
COMPOSE_FILE="${PROJECT_ROOT}/backend/docker/docker-compose.test.yml"
COMPOSE_PROJECT_NAME="${BACKEND_TEST_COMPOSE_PROJECT_NAME-galotxas-test}"
GUARD="${PROJECT_ROOT}/backend/docker/compose-isolation-guard.sh"
SAFE_DOWN="${PROJECT_ROOT}/backend/docker/safe-compose-down.sh"
COMPOSE=(
  docker compose
  --project-name "${COMPOSE_PROJECT_NAME}"
  --file "${COMPOSE_FILE}"
)
cleanup_armed=false

cleanup() {
  local status=$?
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

  if /usr/bin/python3 -I -B "${GATE}" finish "${status}" "${cleanup_status}"; then
    :
  else
    gate_status=$?
    if [[ ${status} -eq 0 ]]; then
      status=${gate_status}
    fi
  fi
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
if "${SAFE_DOWN}" test "${COMPOSE_PROJECT_NAME}" "${COMPOSE_FILE}" >/dev/null; then
  :
else
  initial_cleanup_status=$?
  # Record a partial initial cleanup. Do not retry it from the EXIT trap.
  /usr/bin/python3 -I -B "${GATE}" finish "${initial_cleanup_status}" "${initial_cleanup_status}" || :
  trap - EXIT
  exit "${initial_cleanup_status}"
fi
cleanup_armed=true
/usr/bin/python3 -I -B "${GATE}" phase RUNNING
"${COMPOSE[@]}" run --rm --build test php artisan test "$@"
