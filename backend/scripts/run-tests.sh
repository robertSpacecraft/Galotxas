#!/usr/bin/env bash

set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
GATE="${SCRIPT_DIR}/../docker/test-stack-gate.py"

# B2 is a closed selector, parsed BEFORE the gate's first Docker inventory.
# No arbitrary PHPUnit arguments or ambient daemon selection may enter B2.
B2_MODE=""
for argument in "$@"; do
  if [[ "${argument}" == --b2* ]]; then
    if [[ $# -eq 1 && "$1" == --b2-first-case ]]; then
      B2_MODE=first-case
    elif [[ $# -eq 2 && "$1" == --b2-first-case && "$2" == --preflight-only ]]; then
      B2_MODE=preflight
    else
      printf 'B2: only --b2-first-case [--preflight-only] is accepted.\n' >&2
      exit 64
    fi
  fi
done
if [[ -n "${B2_MODE}" && ! ${GALOTXAS_TEST_STACK_FD+x} ]]; then
  /usr/bin/python3 -I -B "${SCRIPT_DIR}/../docker/b2-test-host-preflight.py" admission
fi

# The variable is only an FD pointer. The gate verifies the inherited OFD in
# fdinfo; a forged, closed or reopened descriptor never authorizes reentry.
if [[ ! ${GALOTXAS_TEST_STACK_FD+x} ]]; then
  exec /usr/bin/python3 -I -B "${GATE}" enter runner -- "$@"
fi
/usr/bin/python3 -I -B "${GATE}" verify runner >/dev/null

if [[ -n "${B2_MODE}" ]]; then
  B2_DOCKER_DIR="$(cd -- "${SCRIPT_DIR}/../docker" && pwd -P)"
  B2_HOST="${B2_DOCKER_DIR}/b2-test-host-preflight.py"
  B2_RUN="${HOME}/.local/state/galotxas-b2-runs/${GALOTXAS_TEST_STACK_SESSION}"
  B2_STAGE=pre-mutation
  B2_INTERRUPTED=false
  umask 077

  b2_finish() {
    local status=$?
    local cleanup_status=1
    local gate_status=0
    local disposition=78
    trap - EXIT
    trap '' INT TERM HUP
    # Conservatively reserve all exits above 128 for possible signals, even
    # when only host Python exited. A receipt cannot recover its lost memory;
    # the exit convention alone does not prove that a signal occurred.
    if [[ ${status} -gt 128 ]]; then B2_INTERRUPTED=true; fi
    # Functional result and safe retirement are independent. Never retry a
    # mutation or recover unknown/interrupted state. finish does its own census.
    if ! ${B2_INTERRUPTED} && [[ ${status} -ne 79 ]]; then
      if /usr/bin/python3 -I -B "${B2_HOST}" local-disposition "${B2_RUN}"; then
        disposition=0
      else
        disposition=$?
      fi
      if [[ ${disposition} -eq 20 && ${B2_STAGE} == resources-possible ]]; then
        if /usr/bin/python3 -I -B "${B2_HOST}" disposition "${B2_RUN}"; then
          disposition=0
        else
          disposition=$?
        fi
      fi
      if [[ ${disposition} -eq 10 ]]; then
        # No Docker mutation attempted, not a failed cleanup. The original
        # finish still rejects remaining resources or an uncertain observation.
        cleanup_status=0
      elif [[ ${disposition} -eq 0 && ${B2_STAGE} == resources-possible ]]; then
        if "${B2_DOCKER_DIR}/safe-compose-down.sh" b2 galotxas-test \
          "${B2_DOCKER_DIR}/docker-compose.test.yml" \
          "${B2_DOCKER_DIR}/docker-compose.test-b2.yml" "${B2_RUN}"; then
          cleanup_status=0
        else
          cleanup_status=$?
        fi
      fi
    fi
    if [[ ${cleanup_status} -ne 0 && ${status} -eq 0 ]]; then status=1; fi
    if /usr/bin/python3 -I -B "${GATE}" finish "${status}" "${cleanup_status}"; then
      :
    else
      gate_status=$?
      if [[ ${status} -eq 0 ]]; then status=${gate_status}; fi
    fi
    printf 'B2: evidence %s; result=%s cleanup=%s; no automatic retry.\n' \
      "${B2_RUN}" "${status}" "${cleanup_status}" >&2
    exit "${status}"
  }
  trap b2_finish EXIT
  trap 'B2_INTERRUPTED=true; exit 130' INT
  trap 'B2_INTERRUPTED=true; exit 143' TERM
  trap 'B2_INTERRUPTED=true; exit 129' HUP
  /usr/bin/python3 -I -B "${B2_HOST}" prepare >/dev/null
  /usr/bin/python3 -I -B "${GATE}" phase RUNNING
  B2_STAGE=resources-possible
  /usr/bin/python3 -I -B "${B2_HOST}" execute "${B2_RUN}" "${B2_MODE}"
  exit 0
fi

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
