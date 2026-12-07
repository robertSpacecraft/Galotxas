#!/usr/bin/env bash

set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"

# B2 never admits a new helper session and never takes the ordinary down path.
# The fixed pair, immutable receipt and exact census are rechecked by the same
# recipe that creates the resources. No orphan/volume removal is permitted.
if [[ "${1:-}" == "b2" ]]; then
  [[ $# -eq 5 ]] || exit 64
  trap '' INT TERM HUP
  /usr/bin/python3 -I -B "${SCRIPT_DIR}/test-stack-gate.py" verify helper >/dev/null
  "${SCRIPT_DIR}/compose-isolation-guard.sh" verify b2 "$2" "$3" "$4" "$5"
  /usr/bin/python3 -I -B "${SCRIPT_DIR}/test-stack-gate.py" phase CLEANING
  exec /usr/bin/python3 -I -B "${SCRIPT_DIR}/b2-test-host-preflight.py" \
    cleanup "$2" "$3" "$4" "$5"
fi

MODE="${1:-}"
PROJECT_NAME="${2:-}"
COMPOSE_FILE="${3:-}"

if [[ -z "${MODE}" || -z "${PROJECT_NAME}" || -z "${COMPOSE_FILE}" ]]; then
  printf 'Safe Compose cleanup requires an environment, explicit project and explicit Compose file.\n' >&2
  exit 64
fi

if [[ "${MODE}" == "test" ]]; then
  GATE="${SCRIPT_DIR}/test-stack-gate.py"
  if [[ ! ${GALOTXAS_TEST_STACK_FD+x} ]]; then
    exec /usr/bin/python3 -I -B "${GATE}" enter helper -- "$@"
  fi
  gate_role="$(/usr/bin/python3 -I -B "${GATE}" verify helper)"

  finish_direct_helper() {
    local status=$?
    local gate_status=0
    trap - EXIT
    if [[ "${gate_role}" == "OWNER" ]]; then
      if /usr/bin/python3 -I -B "${GATE}" finish "${status}" "${status}"; then
        :
      else
        gate_status=$?
        if [[ ${status} -eq 0 ]]; then
          status=${gate_status}
        fi
      fi
    fi
    exit "${status}"
  }
  trap finish_direct_helper EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  trap 'exit 129' HUP
fi

"${SCRIPT_DIR}/compose-isolation-guard.sh" \
  verify \
  "${MODE}" \
  "${PROJECT_NAME}" \
  "${COMPOSE_FILE}"

if [[ "${MODE}" == "test" ]]; then
  /usr/bin/python3 -I -B "${GATE}" phase CLEANING
fi

docker compose \
  --project-name "${PROJECT_NAME}" \
  --file "${COMPOSE_FILE}" \
  down \
  --volumes \
  --remove-orphans
