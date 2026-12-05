#!/usr/bin/python3
"""Synthetic tests only. Run /usr/bin/python3 -I -B this-file --work-root DIR.

All executable doubles/copies live in DIR. No real Docker or Galotxas PHP runs.
The production CLI has no alternate home, lock path, observer or qualified mode.
"""

import sys

if not sys.flags.isolated or not sys.dont_write_bytecode:
    sys.exit(78)

import argparse
import ast
import contextlib
import ctypes
import hashlib
import io
import importlib.util
import json
import os
import pty
import select
import shlex
import shutil
import signal
import subprocess
import tempfile
import termios
import time
import unittest
from pathlib import Path
from unittest import mock


ROOT = Path(__file__).resolve().parents[2]
GATE = ROOT / "backend/docker/test-stack-gate.py"
PYTHON = ["/usr/bin/python3", "-I", "-B"]
WORK = None
OBSERVED = []
SIGNAL_OBSERVED = []


def load_gate():
    spec = importlib.util.spec_from_file_location("gate_under_test", GATE)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


gate = load_gate()


BASELINE_RUNNER = '''#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd -- "${SCRIPT_DIR}/../.." && pwd)"
COMPOSE_FILE="${PROJECT_ROOT}/backend/docker/docker-compose.test.yml"
COMPOSE_PROJECT_NAME="${BACKEND_TEST_COMPOSE_PROJECT_NAME:-galotxas-test}"
GUARD="${PROJECT_ROOT}/backend/docker/compose-isolation-guard.sh"
SAFE_DOWN="${PROJECT_ROOT}/backend/docker/safe-compose-down.sh"
COMPOSE=(docker compose --project-name "${COMPOSE_PROJECT_NAME}" --file "${COMPOSE_FILE}")
cleanup() {
 local status=$?
 trap - EXIT
 if ! "${SAFE_DOWN}" test "${COMPOSE_PROJECT_NAME}" "${COMPOSE_FILE}"; then
  if [[ ${status} -eq 0 ]]; then status=1; fi
 fi
 exit "${status}"
}
trap cleanup EXIT
"${GUARD}" verify test "${COMPOSE_PROJECT_NAME}" "${COMPOSE_FILE}"
"${SAFE_DOWN}" test "${COMPOSE_PROJECT_NAME}" "${COMPOSE_FILE}" >/dev/null
"${COMPOSE[@]}" run --rm --build test php artisan test "$@"
'''
BASELINE_HELPER = '''#!/usr/bin/env bash
set -euo pipefail
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
MODE="${1:-}"
PROJECT_NAME="${2:-}"
COMPOSE_FILE="${3:-}"
if [[ -z "${MODE}" || -z "${PROJECT_NAME}" || -z "${COMPOSE_FILE}" ]]; then
 printf 'Safe Compose cleanup requires an environment, explicit project and explicit Compose file.\\n' >&2
 exit 64
fi
"${SCRIPT_DIR}/compose-isolation-guard.sh" verify "${MODE}" "${PROJECT_NAME}" "${COMPOSE_FILE}"
docker compose --project-name "${PROJECT_NAME}" --file "${COMPOSE_FILE}" down --volumes --remove-orphans
'''


FAKE = r'''
import ctypes,json,os,sys,termios
from pathlib import Path
BASE=Path(__file__).parent
cfg=json.loads((BASE/'config.json').read_text())
args=sys.argv[1:]
fd=os.environ.get('GALOTXAS_TEST_STACK_FD')
locked=bool(fd and 'FLOCK  ADVISORY  WRITE' in Path('/proc/self/fdinfo/'+fd).read_text())
if args and args[0]=='compose':
    op='config' if 'config' in args else 'down' if 'down' in args else 'run'
else:
    op='observe_'+('container' if args[0]=='ps' else args[0])
log=BASE/'events.jsonl'
prior=log.read_text().splitlines() if log.exists() else []
count=sum(json.loads(s)['op']==op for s in prior)+1
event={'op':op,'locked':locked,'pid':os.getpid()}
if op=='run': event['args']=args[args.index('test',args.index('run'))+1:]
out=os.open(log,os.O_WRONLY|os.O_CREAT|os.O_APPEND,0o600)
os.write(out,(json.dumps(event)+'\n').encode());os.close(out)
if op in {'run','down'} and not locked:
    sys.stderr.write('DOUBLE_FD_MISSING\n');sys.exit(97)
if cfg.get('observe_fail') and op.startswith('observe_'): sys.exit(9)
if op.startswith('observe_'):
    kind=op.removeprefix('observe_')
    rows=cfg.get('resources',{}).get(kind,[])
    if any('"id"' in a for a in args):
        after_cleanup=sum(json.loads(s)['op']=='down' for s in prior)>=2
        if after_cleanup and cfg.get('fail_final_inventory'): sys.exit(9)
        if after_cleanup and 'final_resources' in cfg:
            rows=cfg['final_resources'].get(kind,[])
        for r in rows: print(json.dumps(r))
    else:
        for r in rows:
            if r['project'] in str(args): print(r['name'])
    sys.exit(0)
if cfg.get('block_op')==op and cfg.get('block_n',1)==count:
    ctypes.CDLL(None).prctl(15,b'docker',0,0,0)
    f=os.open(BASE/'ready',os.O_WRONLY)
    os.write(f,(json.dumps({'pid':os.getpid(),'locked':locked,
                         'pgid':os.getpgrp(),'sid':os.getsid(0)})+'\n').encode());os.close(f)
    f=os.open(BASE/'release',os.O_RDONLY);os.read(f,1);os.close(f)
if op=='config':
    if cfg.get('config_fail'): sys.exit(7)
    project=args[args.index('--project-name')+1]
    e2e=project=='galotxas-e2e'
    db='galotxas_e2e' if e2e else 'galotxas_testing'
    host='db' if e2e else 'test-db'
    user='galotxas_e2e' if e2e else 'galotxas_test'
    env='e2e' if e2e else 'testing'
    print(f"""name: {project}
services:
  {host}:
    environment:
      MARIADB_DATABASE: {db}
      MARIADB_USER: {user}
    tmpfs:
      - /var/lib/mysql
  app:
    environment:
      APP_ENV: {env}
      DB_DATABASE: {db}
      DB_HOST: {host}
      DB_PORT: 3306
      DB_USERNAME: {user}
      DB_URL: ""
      DB_SOCKET: ""
""")
elif op=='down':
    sys.exit(cfg.get('down_codes',{}).get(str(count),0))
else:
    if cfg.get('tty'):
        if not all(os.isatty(n) for n in (0,1,2)): sys.exit(96)
        termios.tcsetattr(0,termios.TCSANOW,termios.tcgetattr(0))
        print('TTY_READY',flush=True)
        try: line=sys.stdin.readline()
        except KeyboardInterrupt: sys.exit(130)
        if line.strip()!='synthetic': sys.exit(95)
        print('TTY_OK',flush=True)
        print('STDERR_OK',file=sys.stderr,flush=True)
    if cfg.get('stdin'):
        if sys.stdin.readline().strip()!='synthetic': sys.exit(95)
        print('PIPE_OK')
    sys.exit(cfg.get('run_code',0))
'''


class Rig:
    def __init__(self):
        self.path = Path(tempfile.mkdtemp(prefix="gate-", dir=WORK))
        self.home = self.path / "home"
        self.home.mkdir(mode=0o700)
        self.repo = self.path / "checkout"
        self.bin = self.path / "bin"
        self.bin.mkdir()
        self.processes = []
        self.orphans = []
        self.config = {}
        for name in ["backend/scripts/run-tests.sh", "backend/docker/safe-compose-down.sh",
                     "backend/docker/compose-isolation-guard.sh",
                     "backend/docker/test-compose-isolation-guard.sh",
                     "backend/docker/docker-compose.test.yml", "backend/docker/docker-compose.e2e.yml",
                     "frontend/scripts/run-e2e.sh"]:
            dest = self.repo / name
            dest.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(ROOT / name, dest)
        shim = (
            "import importlib.util,sys\nfrom pathlib import Path\n"
            f"s=importlib.util.spec_from_file_location('real_gate',{str(GATE)!r})\n"
            "m=importlib.util.module_from_spec(s);s.loader.exec_module(m)\n"
            f"sys.exit(m.main(home=Path({str(self.home)!r}),repository=Path({str(self.repo)!r})))\n")
        self.shim = self.repo / "backend/docker/test-stack-gate.py"
        self.shim.write_text(shim)
        (self.bin / "double.py").write_text(FAKE)
        (self.bin / "docker").write_text(
            '#!/usr/bin/env bash\nexec /usr/bin/python3 -I -B "$(dirname "$0")/double.py" "$@"\n')
        (self.bin / "docker").chmod(0o700)
        for name in ("ready", "release"):
            os.mkfifo(self.bin / name, 0o600)
        self.ready = os.open(self.bin / "ready", os.O_RDWR | os.O_NONBLOCK)
        self.release = os.open(self.bin / "release", os.O_RDWR | os.O_NONBLOCK)
        self.env = dict(os.environ, PATH=str(self.bin) + ":/usr/bin:/bin", TMPDIR=str(self.path))
        self.env.pop(gate.FD_ENV, None)
        self.env.pop(gate.SESSION_ENV, None)
        self.set_config()

    def set_config(self, **items):
        self.config.update(items)
        (self.bin / "config.json").write_text(json.dumps(self.config))

    def command(self, which="runner", *args):
        if which == "runner":
            return ["bash", str(self.repo / "backend/scripts/run-tests.sh"), *args]
        if which == "helper":
            return [str(self.repo / "backend/docker/safe-compose-down.sh"), "test", gate.PROJECT,
                    str(self.repo / "backend/docker/docker-compose.test.yml"), *args]
        return [*PYTHON, str(self.shim), which, *args]

    def run(self, which="runner", *args, env=None, **kw):
        p = subprocess.run(self.command(which, *args), env=env or self.env, text=True,
                           capture_output=True, timeout=15, **kw)
        OBSERVED.append({"entry": which, "code": p.returncode,
                         "diagnostics": [s for s in p.stderr.splitlines()
                                         if s.startswith("test-stack-gate:")]})
        return p

    def start(self, which="runner", *args, **kw):
        p = subprocess.Popen(self.command(which, *args), env=self.env, text=True,
                             stdout=subprocess.PIPE, stderr=subprocess.PIPE, **kw)
        self.processes.append(p)
        return p

    def barrier(self):
        if not select.select([self.ready], [], [], 10)[0]:
            raise AssertionError("BARRIER_NOT_REACHED")
        return json.loads(os.read(self.ready, 4096))

    def unblock(self):
        os.write(self.release, b"x")

    def events(self):
        p = self.bin / "events.jsonl"
        return [json.loads(s) for s in p.read_text().splitlines()] if p.exists() else []

    def state(self):
        return json.loads((self.home / ".local/state/galotxas-test-stack-control/state.json").read_text())

    def control(self):
        c = gate.Control(self.home, create=True)
        c.open_lock(create=True)
        return c

    def fixture_state(self, **updates):
        c = self.control()
        c.acquire()
        s = dict(gate.initial(), **updates)
        c.write(s)
        c.close()

    def use_validated_fixture_home(self):
        # Test-only passwd mapping. Exercise the real effective_home(), openat,
        # ownership and permission checks without ever reaching the user's home.
        source = self.shim.read_text().replace(
            "import importlib.util,sys\n", "import importlib.util,sys,types\n")
        source = source.replace(
            f"sys.exit(m.main(home=Path({str(self.home)!r}),repository=Path({str(self.repo)!r})))",
            f"m.pwd.getpwuid=lambda uid: types.SimpleNamespace(pw_dir={str(self.home)!r})\n"
            f"sys.exit(m.main(repository=Path({str(self.repo)!r})))")
        self.shim.write_text(source)
        self.env["HOME"] = str(self.home)

    def state_fixture(self, kind):
        if kind == "absent":
            return
        self.fixture_state(status="INCOMPLETE" if kind == "incomplete" else "COMPLETED")
        if kind == "corrupt":
            path = self.home / ".local/state/galotxas-test-stack-control/state.json"
            path.write_text('{"schema":999}')

    def state_snapshot(self):
        path = self.home / ".local/state/galotxas-test-stack-control/state.json"
        if not path.exists():
            return None
        s = path.stat()
        return (path.read_bytes(), s.st_ino, s.st_mtime_ns, s.st_mode, s.st_uid, s.st_gid)

    def close(self):
        for p in self.processes:
            if p.poll() is None:
                p.kill()
        for pid in self.orphans:
            try:
                os.kill(pid, signal.SIGKILL)
            except ProcessLookupError:
                pass
        for p in self.processes:
            p.communicate(timeout=10)
        for pid in self.orphans:
            try:
                os.waitpid(pid, 0)
            except ChildProcessError:
                pass
        os.close(self.ready)
        os.close(self.release)
        shutil.rmtree(self.path)


class GateTests(unittest.TestCase):
    def setUp(self):
        self.rig = Rig()
        self.addCleanup(self.rig.close)

    def expect(self, p, code, diagnostic=None):
        self.assertEqual(p.returncode, code, "EXIT_CODE_MISMATCH")
        if diagnostic is not None:
            self.assertEqual(p.stderr.strip(), diagnostic, "DIAGNOSTIC_MISMATCH")

    def positive(self):
        self.expect(self.rig.run(), 0, "")

    def test_M1_CPython_entry_ignores_exec_signals(self):
        probe = ('import json,signal;'
                 'print(json.dumps({n:int(signal.getsignal(getattr(signal,n))) '
                 'for n in ("SIGPIPE","SIGXFZ","SIGXFSZ") if hasattr(signal,n)}))')
        p = subprocess.run([*PYTHON, "-c", probe], capture_output=True, text=True, timeout=10)
        self.expect(p, 0, "")
        observed = json.loads(p.stdout)
        self.assertIn("SIGPIPE", observed)
        self.assertTrue(all(v == int(signal.SIG_IGN) for v in observed.values()))
        SIGNAL_OBSERVED.append({"stage": "CPYTHON_ENTRY", "signals": observed})
        # subprocess already restores CPython's ignored signals by default;
        # this measures the ordinary Bash disposition expected at gate exec.
        shell_probe = ('while IFS=: read -r key value; do '
                       'if [[ "$key" == SigIgn ]]; then printf "%s\\n" "$value"; fi; '
                       'done < /proc/$$/status')
        baseline = subprocess.run(["/usr/bin/bash", "-c", shell_probe],
                                  capture_output=True, text=True, timeout=10)
        self.expect(baseline, 0, "")
        baseline_mask = int(baseline.stdout.strip(), 16)
        restored = sum(1 << (getattr(signal, name) - 1) for name in observed)
        self.assertEqual(baseline_mask & restored, 0)
        SIGNAL_OBSERVED.append({"stage": "BASH_BASELINE", "sigign": baseline_mask,
                                "restored_mask": restored})

    def test_M1_post_exec_body_and_mutating_client_dispositions(self):
        mask = sum(1 << (getattr(signal, name) - 1)
                   for name in ("SIGPIPE", "SIGXFZ", "SIGXFSZ") if hasattr(signal, name))
        for role in ("runner", "helper"):
            with self.subTest(role=role):
                r = Rig()
                try:
                    body = r.path / "body-sigign"
                    clients = r.path / "client-sigign"
                    script = r.repo / ("backend/scripts/run-tests.sh" if role == "runner"
                                       else "backend/docker/safe-compose-down.sh")
                    # Bash builtins read the kernel's disposition AFTER exec.
                    # A Python probe here would itself re-ignore the signals.
                    read_mask = ('while IFS=: read -r key value; do\n'
                                 '  if [[ "$key" == SigIgn ]]; then\n'
                                 '    printf "%%s\\n" "$value" %s %s\n'
                                 '  fi\n'
                                 'done < /proc/$$/status\n')
                    capture = ('if [[ ${GALOTXAS_TEST_STACK_FD+x} ]]; then\n'
                               + read_mask % (">", shlex.quote(str(body))) + 'fi\n')
                    source = script.read_text()
                    script.write_text(source.replace('set -euo pipefail\n',
                                                      'set -euo pipefail\n' + capture, 1))
                    client_capture = ('mutating=false\n'
                                      'for arg in "$@"; do\n'
                                      '  if [[ "$arg" == run || "$arg" == down ]]; then mutating=true; fi\n'
                                      'done\n'
                                      'if $mutating; then\n'
                                      + read_mask % (">>", shlex.quote(str(clients))) + 'fi\n')
                    wrapper = r.bin / "docker"
                    wrapper.write_text(wrapper.read_text().replace('#!/usr/bin/env bash\n',
                                                                  '#!/usr/bin/env bash\n' + client_capture, 1))
                    self.expect(r.run(role), 0, "")
                    body_mask = int(body.read_text().strip(), 16)
                    client_masks = [int(x, 16) for x in clients.read_text().splitlines()]
                    self.assertGreaterEqual(len(client_masks), 3 if role == "runner" else 1)
                    self.assertEqual(body_mask & mask, 0)
                    self.assertTrue(all(value & mask == 0 for value in client_masks))
                    SIGNAL_OBSERVED.append({"stage": "POST_EXEC", "role": role,
                                            "body_sigign": body_mask, "client_sigign": client_masks,
                                            "restored_mask": mask})
                finally:
                    r.close()

    def test_M2_interruption_clean_empty_inventory_readmits(self):
        for code in (129, 130, 143):
            with self.subTest(result=code):
                r = Rig()
                try:
                    r.set_config(run_code=code)
                    self.expect(r.run(), code, "")
                    self.assertEqual((r.state()["status"], r.state()["result"],
                                      r.state()["cleanup"], r.state()["reason"]),
                                     ("COMPLETED", code, 0, "INTERRUPTED"))
                    r.set_config(run_code=0)
                    self.expect(r.run(), 0, "")  # no reconcile and no state deletion
                finally:
                    r.close()

    def test_M2_interruption_failed_cleanup_stays_closed(self):
        self.rig.set_config(run_code=130, down_codes={"2": 8})
        self.expect(self.rig.run(), 130, "")
        self.assertEqual((self.rig.state()["status"], self.rig.state()["result"],
                          self.rig.state()["cleanup"], self.rig.state()["reason"]),
                         ("INCOMPLETE", 130, 8, "CLEANUP_FAILED"))
        self.expect(self.rig.run(), 76, "test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION")

    def test_M2_interruption_unknown_inventory_even_with_cleanup_zero(self):
        self.rig.set_config(run_code=130, fail_final_inventory=True)
        self.expect(self.rig.run(), 130,
                    "test-stack-gate: OBSERVATION_UNAVAILABLE phase=OBSERVATION")
        self.assertEqual((self.rig.state()["status"], self.rig.state()["result"],
                          self.rig.state()["cleanup"], self.rig.state()["reason"]),
                         ("ERROR", 130, 0, "OBSERVATION_FAILED"))
        self.expect(self.rig.run(), 76, "test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION")

    def test_M2_interruption_remaining_resources_even_with_cleanup_zero(self):
        self.rig.set_config(run_code=130, final_resources={"container": [self.resource()]})
        self.expect(self.rig.run(), 130, "test-stack-gate: RECOVERY_REQUIRED phase=FINISH")
        self.assertEqual((self.rig.state()["status"], self.rig.state()["result"],
                          self.rig.state()["cleanup"]), ("INCOMPLETE", 130, 0))
        self.expect(self.rig.run(), 76, "test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION")

    def test_RG01_order_nested_and_ordinary_success(self):
        self.positive()
        events = self.rig.events()
        self.assertEqual([x["op"] for x in events if x["op"] in {"down", "run"}],
                         ["down", "run", "down"])
        self.assertTrue(all(x["locked"] for x in events))
        self.assertEqual(self.rig.state()["status"], "COMPLETED")

    def test_RG13_RG17_exit_codes_and_argument_vector(self):
        for code in (0, 1, 2, 64, 75, 127, 130, 143):
            with self.subTest(code=code):
                self.rig.set_config(run_code=code)
                args = ("", "with spaces", "--parallel", "--filter=synthetic")
                self.expect(self.rig.run("runner", *args), code, "")
                run = [e for e in self.rig.events() if e["op"] == "run"][-1]
                self.assertEqual(run["args"], ["php", "artisan", "test", *args])

    def test_RG14_helper_independent(self):
        self.expect(self.rig.run("helper"), 0, "")
        self.assertEqual([x["op"] for x in self.rig.events() if x["op"] == "down"], ["down"])
        self.assertEqual(self.rig.state()["mode"], "helper")

    def test_RG31_two_ordinary_runners_and_helper_conflict(self):
        self.rig.set_config(block_op="run")
        first = self.rig.start()
        self.assertTrue(self.rig.barrier()["locked"])
        count = len(self.rig.events())
        for entry in ("runner", "helper", "reconcile"):
            self.expect(self.rig.run(entry), 75, "test-stack-gate: LOCK_BUSY phase=ADMISSION")
            self.assertEqual(len(self.rig.events()), count)
        # A future qualified caller uses this same primitive; no production
        # qualified launcher is implemented to perform this synthetic conflict.
        c = self.rig.control()
        try:
            with self.assertRaises(gate.Rejected) as error:
                c.acquire()
            self.assertEqual((error.exception.code, error.exception.category), (75, "LOCK_BUSY"))
        finally:
            c.close()
        self.rig.unblock()
        _, err = first.communicate(timeout=10)
        self.assertEqual((first.returncode, err), (0, ""))

    def test_RG10_lock_retained_during_final_cleanup(self):
        self.rig.set_config(block_op="down", block_n=2)
        first = self.rig.start()
        self.rig.barrier()
        self.assertEqual(self.rig.state()["status"], "CLEANING")
        self.expect(self.rig.run(), 75, "test-stack-gate: LOCK_BUSY phase=ADMISSION")
        self.rig.unblock()
        first.communicate(timeout=10)
        self.assertEqual(first.returncode, 0)

    def test_RG31_different_checkouts_share_one_user_lock(self):
        self.rig.set_config(block_op="run")
        first = self.rig.start()
        self.rig.barrier()
        other = Rig()
        try:
            old_home = other.home
            other.shim.write_text(other.shim.read_text().replace(repr(str(old_home)),
                                                               repr(str(self.rig.home))))
            other.home = self.rig.home
            self.expect(other.run(), 75, "test-stack-gate: LOCK_BUSY phase=ADMISSION")
            self.assertEqual(other.events(), [])
        finally:
            other.close()
        self.rig.unblock()
        first.communicate(timeout=10)
        self.assertEqual(first.returncode, 0)

    def test_RG18_guard_failure_never_cleans(self):
        self.positive()
        self.rig.set_config(config_fail=True)
        before = len(self.rig.events())
        self.expect(self.rig.run(), 7, "")
        self.assertFalse(any(x["op"] in {"down", "run"} for x in self.rig.events()[before:]))
        self.assertEqual(self.rig.state()["status"], "COMPLETED")

    def test_RG33_project_rejected_before_down(self):
        self.positive()
        for project in ("galotxas", "galotxas-a0r-" + "a" * 32, ""):
            with self.subTest(project=bool(project)):
                env = dict(self.rig.env, BACKEND_TEST_COMPOSE_PROJECT_NAME=project)
                before = len(self.rig.events())
                reason = (f"Compose isolation guard: expected project 'galotxas-test', received '{project}'."
                          if project else "test-stack-gate: PROJECT_INVALID phase=GUARD")
                self.expect(self.rig.run(env=env), 1, reason)
                self.assertFalse(any(e["op"] in {"run", "down"} for e in self.rig.events()[before:]))

    def test_RG37_initial_partial_cleanup_requires_reconcile(self):
        self.rig.set_config(down_codes={"1": 8})
        self.expect(self.rig.run(), 8, "")
        self.assertEqual(self.rig.state()["status"], "INCOMPLETE")
        self.assertEqual([e["op"] for e in self.rig.events() if e["op"] in {"down", "run"}], ["down"])
        self.expect(self.rig.run(), 76, "test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION")
        self.expect(self.rig.run("reconcile"), 0)
        self.expect(self.rig.run(), 0, "")

    def test_RG13_final_cleanup_failure_preserves_exit(self):
        for result in (0, 2):
            with self.subTest(result=result):
                r = Rig()
                try:
                    r.set_config(run_code=result, down_codes={"2": 8})
                    self.expect(r.run(), result or 1, "")
                    self.assertEqual((r.state()["status"], r.state()["cleanup"]), ("INCOMPLETE", 8))
                finally:
                    r.close()

    def test_RG25_daemon_failure_is_closed(self):
        self.positive()
        before = len(self.rig.events())
        self.rig.set_config(observe_fail=True)
        self.expect(self.rig.run(), 76, "test-stack-gate: OBSERVATION_UNAVAILABLE phase=OBSERVATION")
        self.assertFalse(any(e["op"] in {"run", "down"} for e in self.rig.events()[before:]))

    def test_RG19_residual_lock_is_not_a_marker(self):
        c = self.rig.control()
        c.close()
        self.positive()

    def test_RG38_reconcile_dead_owner(self):
        self.rig.fixture_state(status="RUNNING", owner={"pid": 99999999, "start": 1,
                               "boot": gate.identity(os.getpid())["boot"]})
        self.expect(self.rig.run(), 76, "test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION")
        self.assertEqual(self.rig.state()["status"], "ORPHANED")
        before = len(self.rig.events())
        self.expect(self.rig.run("reconcile"), 0)
        self.assertEqual(self.rig.state()["status"], "IDLE")
        self.assertTrue(all(e["op"].startswith("observe_") for e in self.rig.events()[before:]))
        self.positive()

    def test_RG38_reconcile_live_owner_rejects(self):
        self.rig.fixture_state(status="RUNNING", owner=gate.identity(os.getpid()))
        self.expect(self.rig.run("reconcile"), 76,
                    "test-stack-gate: OWNER_OR_QUALIFIED_PENDING phase=RECONCILE")

    def resource(self, project=gate.PROJECT, status="running", name=None):
        return {"id": "a" * 64, "name": name or project + "-test-1",
                "project": project, "status": status}

    def test_RG07_live_ordinary_container_blocks_without_cleanup(self):
        self.positive()
        self.rig.set_config(resources={"container": [self.resource()]})
        self.expect(self.rig.run(), 76, "test-stack-gate: ORDINARY_RESOURCES_ACTIVE phase=ADMISSION")
        self.expect(self.rig.run("reconcile"), 76,
                    "test-stack-gate: ORDINARY_RESOURCES_ACTIVE phase=RECONCILE")

    def test_RG38_stopped_ordinary_can_reconcile_without_down(self):
        self.rig.fixture_state(status="INCOMPLETE", reason="CLEANUP_FAILED")
        self.rig.set_config(resources={"container": [self.resource(status="exited")]})
        self.expect(self.rig.run("reconcile"), 0)
        self.assertTrue(all(x["op"].startswith("observe_") for x in self.rig.events()))
        self.assertEqual(self.rig.state()["status"], "IDLE")

    def test_RG07_qualified_resources_are_never_reconciled(self):
        self.positive()
        qualified = "galotxas-a0r-" + "b" * 32
        self.rig.set_config(resources={"container": [self.resource(qualified, "exited")]})
        self.expect(self.rig.run("reconcile"), 76,
                    "test-stack-gate: QUALIFIED_RECOVERY_REQUIRED phase=RECONCILE")
        self.expect(self.rig.run(), 76, "test-stack-gate: QUALIFIED_RECOVERY_REQUIRED phase=ADMISSION")

    def test_RG22_wrong_resource_attribution_never_destroys(self):
        self.positive()
        self.rig.set_config(resources={"container": [self.resource("unknown", name="galotxas-test-test-1")]})
        before = len(self.rig.events())
        self.expect(self.rig.run(), 76, "test-stack-gate: ATTRIBUTION_UNKNOWN phase=ADMISSION")
        self.assertFalse(any(e["op"] in {"down", "run"} for e in self.rig.events()[before:]))

    def test_RG22_foreign_project_is_not_touched(self):
        self.rig.set_config(resources={"container": [self.resource("unrelated-project")]})
        self.positive()
        self.assertTrue(all(e["locked"] for e in self.rig.events()))

    def test_RG38_inspect_has_no_state_or_resource_side_effects(self):
        self.expect(self.rig.run("inspect"), 0, "")
        self.assertFalse((self.rig.home / ".local").exists())
        self.positive()
        path = self.rig.home / ".local/state/galotxas-test-stack-control"
        before = {p.name: (p.read_bytes(), p.stat().st_mtime_ns) for p in path.iterdir()}
        p = self.rig.run("inspect")
        self.expect(p, 0, "")
        self.assertEqual(json.loads(p.stdout)["assessment"], "IDLE")
        self.assertEqual(before, {p.name: (p.read_bytes(), p.stat().st_mtime_ns) for p in path.iterdir()})

    def test_RG19_invalid_state_cannot_be_overwritten(self):
        self.positive()
        p = self.rig.home / ".local/state/galotxas-test-stack-control/state.json"
        p.write_text('{"schema":999}')
        for command in ("runner", "inspect", "reconcile"):
            self.expect(self.rig.run(command), 78, "test-stack-gate: STATE_INVALID phase=STATE")
        self.assertEqual(p.read_text(), '{"schema":999}')

    def test_RG19_atomic_partial_write_controlled_recovery(self):
        self.positive()
        pending = self.rig.home / ".local/state/galotxas-test-stack-control/state.json.next"
        pending.write_text('{')
        pending.chmod(0o600)
        self.expect(self.rig.run(), 76, "test-stack-gate: ATOMIC_PENDING phase=ADMISSION")
        self.expect(self.rig.run("reconcile"), 0)
        self.assertFalse(pending.exists())
        self.positive()

    def test_RG12_unsafe_directory_and_lock(self):
        self.positive()
        p = self.rig.home / ".local/state/galotxas-test-stack-control"
        p.chmod(0o755)
        self.expect(self.rig.run(), 73, "test-stack-gate: DIRECTORY_UNSAFE phase=PATH")
        p.chmod(0o700)
        (p / "stack.lock").chmod(0o644)
        self.expect(self.rig.run(), 73, "test-stack-gate: FILE_UNSAFE phase=PATH")
        (p / "stack.lock").chmod(0o600)
        self.positive()

    def test_RG12_lock_symlink_and_hardlink_reject(self):
        c = self.rig.control()
        c.close()
        p = self.rig.home / ".local/state/galotxas-test-stack-control/stack.lock"
        other = self.rig.path / "other"
        other.write_text("")
        other.chmod(0o600)
        p.unlink()  # synthetic fixture only, never production recovery
        p.symlink_to(other)
        self.expect(self.rig.run(), 73, "test-stack-gate: CONTROL_IO_ERROR phase=CONTROL")
        p.unlink()
        os.link(other, p)
        self.expect(self.rig.run(), 73, "test-stack-gate: FILE_UNSAFE phase=PATH")

    def test_RG12_home_symlink_and_intermediate_permissions(self):
        self.positive()
        local = self.rig.home / ".local"
        local.chmod(0o777)
        self.expect(self.rig.run(), 73, "test-stack-gate: DIRECTORY_UNSAFE phase=PATH")
        local.chmod(0o700)
        other = self.rig.path / "moved-local"
        local.rename(other)
        local.symlink_to(other, target_is_directory=True)
        self.expect(self.rig.run(), 73, "test-stack-gate: CONTROL_IO_ERROR phase=CONTROL")

    def test_RG12_filesystem_and_lock_inode_checked(self):
        with mock.patch.object(gate, "local_filesystem", return_value=False):
            with self.assertRaises(gate.Rejected) as error:
                gate.Control(self.rig.home, create=True)
        self.assertEqual((error.exception.code, error.exception.category), (73, "FILESYSTEM_UNSUPPORTED"))
        c = self.rig.control()
        try:
            c.acquire()
            directory = self.rig.home / ".local/state/galotxas-test-stack-control"
            (directory / "stack.lock").rename(directory / "old-fixture-lock")
            fd = os.open(directory / "stack.lock", os.O_CREAT | os.O_EXCL | os.O_RDWR, 0o600)
            os.close(fd)
            with self.assertRaises(gate.Rejected) as replaced:
                c.stable(c.lock)
            self.assertEqual((replaced.exception.code, replaced.exception.category), (73, "LOCK_REPLACED"))
        finally:
            c.close()

    def test_RG08_HOME_and_no_arbitrary_cli_path(self):
        self.rig.use_validated_fixture_home()
        env = dict(self.rig.env, HOME=str(self.rig.path / "wrong-home"))
        p = self.rig.run("inspect", env=env)
        self.expect(p, 73, "test-stack-gate: HOME_INVALID phase=PATH")
        self.expect(self.rig.run("--lock-path", str(self.rig.path)), 64,
                    "test-stack-gate: USAGE phase=STARTUP")

    def test_RG08_real_HOME_and_XDG_do_not_select_another_lock(self):
        # Retain the original case ID; "real" now means real validation of a
        # private fixture, never the operational passwd home/state.
        for kind in ("absent", "completed", "incomplete", "corrupt"):
            with self.subTest(state=kind):
                r = Rig()
                try:
                    r.use_validated_fixture_home()
                    r.state_fixture(kind)
                    before = r.state_snapshot()
                    env = dict(r.env, XDG_STATE_HOME=str(r.path / "ignored"))
                    p = r.run("inspect", env=env)
                    if kind == "corrupt":
                        self.expect(p, 78, "test-stack-gate: STATE_INVALID phase=STATE")
                    else:
                        self.expect(p, 0, "")
                        persistent = json.loads(p.stdout)["persistent"]
                        self.assertEqual(persistent, None if before is None else json.loads(before[0]))
                    self.assertEqual(before, r.state_snapshot())
                    self.assertFalse((r.path / "ignored").exists())
                    if kind == "absent":
                        self.assertFalse((r.home / ".local").exists())
                finally:
                    r.close()

    def test_RG16_closed_descriptor_rejects_before_Docker(self):
        self.positive()
        before = len(self.rig.events())
        env = dict(self.rig.env, GALOTXAS_TEST_STACK_FD="99999", GALOTXAS_TEST_STACK_SESSION="a" * 32)
        self.expect(self.rig.run(env=env), 78, "test-stack-gate: CAPABILITY_INVALID phase=CAPABILITY")
        self.assertEqual(len(self.rig.events()), before)

    def test_RG39_verifier_never_acquires_and_reopened_fd_rejects(self):
        c = self.rig.control()
        original = c.lock
        self.addCleanup(c.close)
        c.acquire()
        s = dict(gate.initial(), status="ACQUIRED", owner=gate.identity(os.getpid()))
        c.write(s)
        env = {gate.FD_ENV: str(original), gate.SESSION_ENV: s["session"]}
        with mock.patch.dict(os.environ, env), mock.patch.object(
                gate.fcntl, "flock", side_effect=AssertionError("VERIFIER_FLOCK_FORBIDDEN")):
            gate.verify(c)
        os.close(original)
        reopened = os.open(self.rig.home / ".local/state/galotxas-test-stack-control/stack.lock", os.O_RDWR)
        self.addCleanup(os.close, reopened)
        with mock.patch.dict(os.environ, {**env, gate.FD_ENV: str(reopened)}):
            with self.assertRaises(gate.Rejected) as error:
                gate.verify(c)
        self.assertEqual((error.exception.code, error.exception.category), (78, "CAPABILITY_INVALID"))

    def test_RG39_wrong_inode_and_false_session(self):
        c = self.rig.control()
        self.addCleanup(c.close)
        c.acquire()
        s = dict(gate.initial(), status="ACQUIRED", owner=gate.identity(os.getpid()))
        c.write(s)
        other = os.open(self.rig.path / "unrelated-fd", os.O_CREAT | os.O_EXCL | os.O_RDWR, 0o600)
        self.addCleanup(os.close, other)
        with mock.patch.dict(os.environ, {gate.FD_ENV: str(other), gate.SESSION_ENV: s["session"]}):
            with self.assertRaises(gate.Rejected) as error:
                gate.verify(c)
        self.assertEqual((error.exception.code, error.exception.category), (73, "LOCK_REPLACED"))
        with mock.patch.dict(os.environ, {gate.FD_ENV: str(c.lock), gate.SESSION_ENV: "f" * 32}):
            with self.assertRaises(gate.Rejected) as error:
                gate.verify(c)
        self.assertEqual((error.exception.code, error.exception.category), (78, "CAPABILITY_INVALID"))
        self.assertTrue(gate.owns_description(c.lock, c.stable(c.lock)))

    def test_RG23_failed_atomic_replace_keeps_old_state(self):
        c = self.rig.control()
        try:
            c.acquire()
            s = gate.initial()
            c.write(s)
            with mock.patch.object(gate.os, "replace", side_effect=OSError("synthetic")):
                with self.assertRaises(OSError):
                    gate.change(c, s, "ACQUIRED", "ADMITTED", owner=gate.identity(os.getpid()))
            self.assertEqual(c.read(), s)
            self.assertTrue(c.pending())
        finally:
            c.close()
        self.expect(self.rig.run(), 76, "test-stack-gate: ATOMIC_PENDING phase=ADMISSION")

    def test_RG09_failure_after_acquire_does_not_clean(self):
        # A valid gate admission whose body disappeared. Bash cannot run it;
        # there is no body trap to clean. Durable ACQUIRED is recovered later.
        runner = self.rig.repo / "backend/scripts/run-tests.sh"
        runner.unlink()
        p = self.rig.run("enter", "runner", "--")
        self.expect(p, 127)
        self.assertTrue(all(e["op"].startswith("observe_") for e in self.rig.events()))
        self.assertEqual(self.rig.state()["status"], "ACQUIRED")
        self.expect(self.rig.run("reconcile"), 0)

    def test_RG19_new_atomic_state_can_reconcile_after_owner_died(self):
        c = self.rig.control()
        c.close()
        s = dict(gate.initial(), status="ACQUIRED", owner={"pid": 99999999, "start": 1,
                 "boot": gate.identity(os.getpid())["boot"]})
        pending = self.rig.home / ".local/state/galotxas-test-stack-control/state.json.next"
        pending.write_text(json.dumps(s))
        pending.chmod(0o600)
        self.expect(self.rig.run("reconcile"), 0)
        self.assertEqual(self.rig.state()["status"], "IDLE")

    def test_RG38_unknown_project_and_state_are_rejected(self):
        self.positive()
        path = self.rig.home / ".local/state/galotxas-test-stack-control/state.json"
        original = self.rig.state()
        for updates in ({"status": "UNKNOWN"}, {"project": "unknown"}, {"schema": 2}):
            path.write_text(json.dumps(dict(original, **updates)))
            self.expect(self.rig.run("reconcile"), 78, "test-stack-gate: STATE_INVALID phase=STATE")

    def test_RG38_inspect_active_resources_and_incomplete_attribution(self):
        self.rig.set_config(resources={"container": [self.resource()]})
        p = self.rig.run("inspect")
        self.expect(p, 0, "")
        view = json.loads(p.stdout)
        self.assertEqual((view["ordinary_resources"], view["assessment"]),
                         (1, "ORDINARY_RESOURCES_ACTIVE"))
        self.assertFalse((self.rig.home / ".local").exists())

    def test_RG06_TERM_HUP_wait_for_client_then_record_incomplete(self):
        for entry, sig in (("runner", signal.SIGTERM), ("helper", signal.SIGHUP)):
            with self.subTest(entry=entry):
                r = Rig()
                try:
                    r.set_config(block_op="run" if entry == "runner" else "down")
                    p = r.start(entry)
                    info = r.barrier()
                    self.assertTrue(info["locked"])
                    os.kill(p.pid, sig)
                    self.expect(r.run(), 75, "test-stack-gate: LOCK_BUSY phase=ADMISSION")
                    r.unblock()
                    _, err = p.communicate(timeout=10)
                    self.assertEqual((p.returncode, err), (128 + sig, ""))
                    if entry == "runner":
                        self.assertEqual((r.state()["status"], r.state()["reason"]),
                                         ("COMPLETED", "INTERRUPTED"))
                        self.expect(r.run(), 0, "")
                    else:
                        # Direct-helper cleanup result is not independently
                        # known to be zero (RGI-L3); retain fail-closed behavior.
                        self.assertEqual(r.state()["status"], "INCOMPLETE")
                        self.expect(r.run("reconcile"), 0)
                finally:
                    r.close()

    def test_RG38_qualified_state_even_without_resources_never_auto_recovers(self):
        self.rig.fixture_state(mode="qualified", project="galotxas-a0r-" + "a" * 32,
                               status="ORPHANED")
        self.expect(self.rig.run("reconcile"), 76,
                    "test-stack-gate: OWNER_OR_QUALIFIED_PENDING phase=RECONCILE")
        self.assertEqual(self.rig.state()["status"], "ORPHANED")

    def test_RG35_python_hostile_environment_is_ignored(self):
        poison = self.rig.path / "poison"
        poison.mkdir()
        marker = poison / "executed"
        for name in ("sitecustomize.py", "usercustomize.py", "startup.py"):
            (poison / name).write_text(f"open({str(marker)!r},'w').write('bad')\n")
        env = dict(self.rig.env, PYTHONPATH=str(poison), PYTHONHOME=str(poison),
                   PYTHONSTARTUP=str(poison / "startup.py"), XDG_STATE_HOME=str(poison))
        self.expect(self.rig.run(env=env), 0, "")
        self.assertFalse(marker.exists())
        self.assertFalse(list(self.rig.path.rglob("__pycache__")))

    def test_RG21_17_original_guard_checks_and_two_new_exact_negatives(self):
        p = subprocess.run(["bash", str(self.rig.repo / "backend/docker/test-compose-isolation-guard.sh")],
                           env=self.rig.env, capture_output=True, text=True, timeout=15)
        self.expect(p, 0, "")
        self.assertIn("19 isolation guard checks passed.", p.stdout)

    def test_RG22_helper_e2e_branch_preserved(self):
        # E2E is deliberately outside this gate. A read/config/down-only double
        # allows that branch without claiming that e2e holds the test-stack lock.
        source = (self.rig.bin / "double.py").read_text().replace(
            "if op in {'run','down'} and not locked:", "if False:")
        (self.rig.bin / "double.py").write_text(source)
        p = subprocess.run([str(self.rig.repo / "backend/docker/safe-compose-down.sh"), "e2e",
                            "galotxas-e2e", str(self.rig.repo / "backend/docker/docker-compose.e2e.yml")],
                           env=self.rig.env, capture_output=True, text=True, timeout=10)
        self.expect(p, 0, "")
        self.assertFalse((self.rig.home / ".local").exists())

    def test_RG36_killed_supervisor_client_still_holds_lock(self):
        self.rig.set_config(block_op="run")
        first = self.rig.start()
        client = self.rig.barrier()["pid"]
        self.rig.orphans.append(client)
        first.kill()
        first.wait(timeout=10)
        before = len(self.rig.events())
        self.expect(self.rig.run(), 75, "test-stack-gate: LOCK_BUSY phase=ADMISSION")
        self.assertEqual(len(self.rig.events()), before)
        p = self.rig.run("inspect")
        self.expect(p, 0, "")
        view = json.loads(p.stdout)
        self.assertTrue(view["lock_retained"])
        self.assertFalse(view["supervisor_exists"])
        self.assertGreaterEqual(view["docker_client_holders"], 1)
        self.rig.unblock()
        os.waitpid(client, 0)
        self.rig.orphans.remove(client)
        first.communicate(timeout=10)
        self.expect(self.rig.run(), 76, "test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION")
        self.expect(self.rig.run("reconcile"), 0)
        self.positive()

    def test_RG03_RG05_RG32_simulated_qualification_uses_same_lock(self):
        # A fixture holds the primitive and reserved metadata. There is NO
        # qualified launcher or mount/preflight contract in the production CLI.
        c = self.rig.control()
        c.acquire()
        s = dict(gate.initial(), mode="qualified", project="galotxas-a0r-" + "a" * 32,
                 status="RUNNING", owner=gate.identity(os.getpid()))
        c.write(s)
        before = len(self.rig.events())
        for command in ("runner", "helper"):
            self.expect(self.rig.run(command), 75, "test-stack-gate: LOCK_BUSY phase=ADMISSION")
        other = self.rig.control()
        with self.assertRaises(gate.Rejected) as error:
            other.acquire()
        self.assertEqual((error.exception.code, error.exception.category), (75, "LOCK_BUSY"))
        other.close()
        self.assertEqual(len(self.rig.events()), before)
        c.close()
        self.expect(self.rig.run("reconcile"), 76,
                    "test-stack-gate: OWNER_OR_QUALIFIED_PENDING phase=RECONCILE")

    def test_RG27_real_control_location_fdinfo_no_Docker(self):
        # Original case ID preserved. The real kernel/OFD operations now use
        # only independent fixtures, including preexisting/corrupt state.
        for kind in ("absent", "completed", "incomplete", "corrupt"):
            with self.subTest(state=kind):
                r = Rig()
                c = None
                try:
                    r.state_fixture(kind)
                    before = r.state_snapshot()
                    c = r.control()
                    c.acquire()
                    self.assertTrue(gate.owns_description(c.lock, c.stable(c.lock)))
                    reopened = os.open("stack.lock", os.O_RDWR, dir_fd=c.directory)
                    try:
                        self.assertFalse(gate.owns_description(reopened, c.stable(c.lock)))
                    finally:
                        os.close(reopened)
                    probe = ('import sys;from pathlib import Path;'
                             'print("FLOCK  ADVISORY  WRITE" in '
                             'Path("/proc/self/fdinfo/"+sys.argv[1]).read_text())')
                    p = subprocess.run([*PYTHON, "-c", probe, str(c.lock)], pass_fds=(c.lock,),
                                       capture_output=True, text=True, timeout=10)
                    self.assertEqual((p.returncode, p.stdout.strip()), (0, "True"))
                    if kind == "corrupt":
                        with self.assertRaises(gate.Rejected) as error:
                            c.read()
                        self.assertEqual((error.exception.code, error.exception.category,
                                          error.exception.phase), (78, "STATE_INVALID", "STATE"))
                    else:
                        self.assertEqual(c.read(), None if before is None else json.loads(before[0]))
                    self.assertEqual(before, r.state_snapshot())
                finally:
                    if c is not None:
                        c.close()
                    r.close()

    def tty_session(self, interrupt=False):
        self.rig.set_config(tty=True)
        pid, fd = pty.fork()
        if pid == 0:
            attrs = termios.tcgetattr(0)
            attrs[3] |= termios.TOSTOP
            termios.tcsetattr(0, termios.TCSANOW, attrs)
            os.execve("/usr/bin/bash", self.rig.command(), self.rig.env)
        data = b""
        reaped = False
        try:
            for _ in range(20):
                if not select.select([fd], [], [], 1)[0]:
                    continue
                data += os.read(fd, 4096)
                if b"TTY_READY" in data:
                    break
            self.assertIn(b"TTY_READY", data, "TTY_READY_MISSING")
            os.write(fd, b"\x03" if interrupt else b"synthetic\n")
            for _ in range(20):
                if select.select([fd], [], [], 1)[0]:
                    try:
                        more = os.read(fd, 4096)
                    except OSError:
                        break
                    if not more:
                        break
                    data += more
            waited, status = os.waitpid(pid, os.WNOHANG)
            self.assertEqual(waited, pid, "TTY_PROCESS_STUCK")
            reaped = True
            return os.waitstatus_to_exitcode(status), data
        finally:
            if not reaped:
                try:
                    os.kill(pid, signal.SIGKILL)
                    os.waitpid(pid, 0)
                except (ProcessLookupError, ChildProcessError):
                    pass
            os.close(fd)

    def test_RG34_tty_stdin_stdout_stderr_and_terminal_attributes(self):
        code, data = self.tty_session()
        self.assertEqual(code, 0)
        self.assertIn(b"TTY_OK", data)
        self.assertIn(b"STDERR_OK", data)

    def test_RG06_RG34_tty_Ctrl_C(self):
        code, _ = self.tty_session(interrupt=True)
        self.assertEqual(code, 130)
        self.assertEqual((self.rig.state()["status"], self.rig.state()["result"],
                          self.rig.state()["reason"]), ("COMPLETED", 130, "INTERRUPTED"))
        self.rig.set_config(tty=False)
        self.expect(self.rig.run(), 0, "")

    def test_RG34_noninteractive_stdin_preserved(self):
        self.rig.set_config(stdin=True)
        p = self.rig.run(input="synthetic\n")
        self.expect(p, 0, "")
        self.assertEqual(p.stdout, "PIPE_OK\n")

    def test_RG24_baseline_and_new_Ctrl_C_status_match(self):
        runner = self.rig.repo / "backend/scripts/run-tests.sh"
        helper = self.rig.repo / "backend/docker/safe-compose-down.sh"
        current_runner, current_helper = runner.read_text(), helper.read_text()
        fake = (self.rig.bin / "double.py").read_text()
        runner.write_text(BASELINE_RUNNER)
        helper.write_text(BASELINE_HELPER)
        (self.rig.bin / "double.py").write_text(fake.replace(
            "if op in {'run','down'} and not locked:", "if False:"))
        baseline_code, _ = self.tty_session(interrupt=True)
        runner.write_text(current_runner)
        helper.write_text(current_helper)
        (self.rig.bin / "double.py").write_text(fake)
        current_code, _ = self.tty_session(interrupt=True)
        self.assertEqual((baseline_code, current_code), (130, 130))

    def scoped_fixture(self):
        owner = dict(pid=99999999, start=1,
                     boot=Path('/proc/sys/kernel/random/boot_id').read_text().strip())
        self.rig.fixture_state(status='INCOMPLETE', owner=owner)
        state = self.rig.state()
        return {key: state[key] for key in ('session', 'owner', 'mode', 'project')}

    def recovery_snapshot(self):
        directory = self.rig.home / '.local/state/galotxas-test-stack-control'
        result = {}
        for name in ('state.json', 'state.json.next'):
            path = directory / name
            if path.exists():
                s = path.stat()
                result[name] = (path.read_bytes(), s.st_ino, s.st_mtime_ns, s.st_ctime_ns, s.st_mode)
        return result

    def scoped_reject(self, proof, code, category):
        before = self.recovery_snapshot()
        self.expect(self.rig.run('reconcile', '--expected', json.dumps(proof)), code,
                    f'test-stack-gate: {category} phase=RECONCILE')
        self.assertEqual(before, self.recovery_snapshot())

    def pending_fixture(self, **updates):
        state = self.rig.state()
        state.update(sequence=state['sequence'] + 1, **updates)
        path = self.rig.home / '.local/state/galotxas-test-stack-control/state.json.next'
        path.write_text(json.dumps(state)); path.chmod(0o600)
        return path

    def test_S1C_01_matching_session_reconciles(self):
        proof = self.scoped_fixture()
        result = self.rig.run('reconcile', '--expected', json.dumps(proof))
        self.expect(result, 0, '')
        self.assertEqual(result.stdout, 'test-stack-gate: RECONCILED phase=RECONCILE\n')
        self.assertEqual((self.rig.state()['session'], self.rig.state()['status']),
                         (proof['session'], 'IDLE'))

    def test_S1C_02_foreign_session_unchanged(self):
        proof = self.scoped_fixture(); proof['session'] = 'f' * 32
        self.scoped_reject(proof, 76, 'RECOVERY_SESSION_MISMATCH')

    def test_S1C_03_replacement_at_lock_acquisition(self):
        proof = self.scoped_fixture()
        acquire = gate.Control.acquire
        after_replacement = []
        def raced(control):
            other = self.rig.control()
            try:
                acquire(other)
                state = other.read(); state['session'] = 'f' * 32
                other.write(state)
            finally: other.close()
            after_replacement.append(self.recovery_snapshot())
            acquire(control)
        with mock.patch.object(gate.Control, 'acquire', raced), contextlib.redirect_stderr(io.StringIO()) as err:
            code = gate.main(['reconcile', '--expected', json.dumps(proof)], home=self.rig.home)
        self.assertEqual((code, err.getvalue()),
                         (76, 'test-stack-gate: RECOVERY_SESSION_MISMATCH phase=RECONCILE\n'))
        self.assertEqual(after_replacement[0], self.recovery_snapshot())

    def test_S1C_04_missing_state_not_initialized(self):
        proof = self.scoped_fixture()
        (self.rig.home / '.local/state/galotxas-test-stack-control/state.json').unlink()
        self.scoped_reject(proof, 76, 'RECOVERY_STATE_MISSING')

    def test_S1C_05_corrupt_state_preserved(self):
        proof = self.scoped_fixture()
        (self.rig.home / '.local/state/galotxas-test-stack-control/state.json').write_text('{')
        before = self.recovery_snapshot()
        self.expect(self.rig.run('reconcile', '--expected', json.dumps(proof)), 78,
                    'test-stack-gate: STATE_INVALID phase=STATE')
        self.assertEqual(before, self.recovery_snapshot())

    def test_S1C_06_owned_successor_removed(self):
        proof = self.scoped_fixture(); path = self.pending_fixture()
        result = self.rig.run('reconcile', '--expected', json.dumps(proof))
        self.expect(result, 0, '')
        self.assertEqual(result.stdout, 'test-stack-gate: RECONCILED phase=RECONCILE\n')
        self.assertFalse(path.exists())

    def test_S1C_07_foreign_transient_preserved(self):
        proof = self.scoped_fixture(); self.pending_fixture(session='f' * 32)
        self.scoped_reject(proof, 76, 'RECOVERY_TRANSIENT_MISMATCH')

    def test_S1C_08_corrupt_transient_preserved(self):
        proof = self.scoped_fixture(); self.pending_fixture().write_text('{')
        before = self.recovery_snapshot()
        self.expect(self.rig.run('reconcile', '--expected', json.dumps(proof)), 78,
                    'test-stack-gate: STATE_INVALID phase=STATE')
        self.assertEqual(before, self.recovery_snapshot())

    def test_S1C_09_live_owner_preserved(self):
        proof = self.scoped_fixture()
        self.rig.fixture_state(status='INCOMPLETE', owner=gate.identity(os.getpid()))
        proof = {key: self.rig.state()[key] for key in proof}
        self.scoped_reject(proof, 76, 'OWNER_OR_QUALIFIED_PENDING')

    def test_S1C_10_unknown_resources_preserve_both_files(self):
        proof = self.scoped_fixture(); self.pending_fixture()
        self.rig.set_config(resources={'container': [self.resource('other', name='galotxas-test-unknown')]})
        self.scoped_reject(proof, 76, 'ATTRIBUTION_UNKNOWN')

    def test_S1C_11_qualified_state_preserved(self):
        proof = self.scoped_fixture()
        self.rig.fixture_state(mode='qualified', project='galotxas-a0r-' + 'a' * 32,
                               status='INCOMPLETE', owner=proof['owner'])
        self.scoped_reject(proof, 76, 'RECOVERY_SESSION_MISMATCH')

    def test_S1C_12_qualified_transient_preserved(self):
        proof = self.scoped_fixture()
        self.pending_fixture(mode='qualified', project='galotxas-a0r-' + 'a' * 32)
        self.scoped_reject(proof, 76, 'RECOVERY_TRANSIENT_MISMATCH')

    def test_S1C_13_wrong_successor_sequence_preserved(self):
        proof = self.scoped_fixture(); path = self.pending_fixture()
        value = json.loads(path.read_text()); value['sequence'] += 10; path.write_text(json.dumps(value))
        self.scoped_reject(proof, 76, 'RECOVERY_TRANSIENT_MISMATCH')

    def test_S1C_14_scoped_recovery_requires_lock(self):
        proof = self.scoped_fixture(); control = self.rig.control(); control.acquire()
        before = self.recovery_snapshot()
        try:
            self.expect(self.rig.run('reconcile', '--expected', json.dumps(proof)), 75,
                        'test-stack-gate: LOCK_BUSY phase=ADMISSION')
        finally: control.close()
        self.assertEqual(before, self.recovery_snapshot())

    def test_S1C_15_stopped_resources_are_not_empty(self):
        proof = self.scoped_fixture()
        self.rig.set_config(resources={'container': [self.resource(gate.PROJECT, status='exited')]})
        self.scoped_reject(proof, 76, 'RECOVERY_RESOURCES_REMAIN')

    def test_S1C_16_incomplete_proof_preserved(self):
        proof = self.scoped_fixture(); del proof['owner']
        self.scoped_reject(proof, 78, 'RECOVERY_EXPECTATION_INVALID')

    def fake_auxiliary(self, identities, *, gone=False, survives=False):
        process = mock.Mock(pid=123, stdin=None, stdout=None, stderr=None, returncode=-15)
        timeout = subprocess.TimeoutExpired(['synthetic-docker-query'], .1)
        process.communicate.side_effect = [timeout, timeout if survives else (b'', b'')]
        process.poll.return_value = 0 if gone else None
        patches = contextlib.ExitStack()
        patches.enter_context(mock.patch.object(gate.subprocess, 'Popen', return_value=process))
        patches.enter_context(mock.patch.object(gate, 'identity', side_effect=identities))
        patches.enter_context(mock.patch.object(gate.os, 'pidfd_open', return_value=456))
        patches.enter_context(mock.patch.object(gate.os, 'close'))
        sender = patches.enter_context(mock.patch.object(gate.signal, 'pidfd_send_signal'))
        self.addCleanup(patches.close)
        self.addCleanup(gate.PENDING_CHILDREN.clear)
        return process, timeout, sender

    def test_S1C_17_auxiliary_normal_completion(self):
        p = gate.bounded_run([*PYTHON, '-c', 'print("NORMAL")'], timeout=3, capture_output=True)
        self.assertEqual((p.returncode, p.stdout), (0, b'NORMAL\n'))
        self.assertFalse(gate.PENDING_CHILDREN)

    def test_S1C_18_timeout_terms_only_own_pidfd_and_preserves_error(self):
        receipt = dict(pid=123, start=7, boot='a' * 36)
        process, timeout, sender = self.fake_auxiliary([receipt] * 3)
        with self.assertRaises(subprocess.TimeoutExpired) as caught:
            gate.bounded_run(['synthetic-docker-query'], timeout=.1)
        self.assertIs(caught.exception, timeout)
        sender.assert_called_once_with(456, signal.SIGTERM)
        process.kill.assert_not_called(); process.send_signal.assert_not_called()

    def test_S1C_19_reused_pid_never_signalled(self):
        receipt = dict(pid=123, start=7, boot='a' * 36)
        process, timeout, sender = self.fake_auxiliary([receipt, receipt, dict(receipt, start=8)])
        with self.assertRaises(gate.Rejected) as caught:
            gate.bounded_run(['synthetic-docker-query'], timeout=.1)
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'AUXILIARY_IDENTITY_UNVERIFIED', 'OBSERVATION'))
        sender.assert_not_called(); process.kill.assert_not_called()
        self.assertEqual(caught.exception.pending[0]['identity'], receipt)

    def test_S1C_20_disappeared_child_not_signalled(self):
        process, timeout, sender = self.fake_auxiliary([None], gone=True)
        with self.assertRaises(subprocess.TimeoutExpired) as caught:
            gate.bounded_run(['synthetic-docker-query'], timeout=.1)
        self.assertIs(caught.exception, timeout)
        sender.assert_not_called(); process.kill.assert_not_called()

    def test_S1C_21_survivor_blocks_further_queries(self):
        receipt = dict(pid=123, start=7, boot='a' * 36)
        process, timeout, sender = self.fake_auxiliary([receipt] * 3, survives=True)
        with self.assertRaises(gate.Rejected) as caught:
            gate.bounded_run(['synthetic-docker-query'], timeout=.1, term_timeout=.1)
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'AUXILIARY_SURVIVED', 'OBSERVATION'))
        with self.assertRaises(gate.Rejected) as blocked:
            gate.bounded_run(['must-not-launch'], timeout=.1)
        self.assertEqual((blocked.exception.code, blocked.exception.category, blocked.exception.phase),
                         (76, 'AUXILIARY_PENDING', 'OBSERVATION'))
        self.assertEqual(blocked.exception.pending, caught.exception.pending)
        process.kill.assert_not_called(); sender.assert_called_once_with(456, signal.SIGTERM)

    def test_S1C_22_real_survivor_retains_inherited_lock(self):
        control = self.rig.control(); control.acquire()
        read_fd, write_fd = os.pipe()
        ready = self.rig.path / 'auxiliary.ready'
        program = ('import os,signal; from pathlib import Path; '
                   'signal.signal(signal.SIGTERM,signal.SIG_IGN); '
                   f'Path({str(ready)!r}).touch(); os.read({read_fd},1)')
        try:
            with self.assertRaises(gate.Rejected) as caught:
                gate.bounded_run([*PYTHON, '-c', program], timeout=.5, term_timeout=.1,
                                 pass_fds=(control.lock, read_fd), capture_output=True)
            self.assertTrue(ready.exists())
            self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                             (76, 'AUXILIARY_SURVIVED', 'OBSERVATION'))
            self.assertEqual(len(caught.exception.pending), 1)
            control.close()
            other = self.rig.control()
            try:
                with self.assertRaises(gate.Rejected) as locked: other.acquire()
                self.assertEqual((locked.exception.code, locked.exception.category, locked.exception.phase),
                                 (75, 'LOCK_BUSY', 'ADMISSION'))
            finally: other.close()
        finally:
            os.write(write_fd, b'x')
            for process, receipt, fd, reason in gate.PENDING_CHILDREN:
                process.communicate(timeout=3)
                if fd is not None: os.close(fd)
                for stream in (process.stdout, process.stderr):
                    if stream: stream.close()
            gate.PENDING_CHILDREN.clear()
            control.close(); os.close(read_fd); os.close(write_fd)
        other = self.rig.control()
        try: other.acquire()
        finally: other.close()

    def test_S1C_23_production_has_no_implicit_kill_calls(self):
        for path in (GATE, GATE.with_name('qualify-test-stack-gate.py')):
            tree = ast.parse(path.read_bytes())
            forbidden = [n for n in ast.walk(tree) if isinstance(n, ast.Call)
                         and isinstance(n.func, ast.Attribute)
                         and (n.func.attr in {'kill', 'killpg'}
                              or (isinstance(n.func.value, ast.Name)
                                  and n.func.value.id == 'subprocess' and n.func.attr == 'run'))]
            self.assertEqual(forbidden, [], str(path))

    def test_S1C_24_absent_control_not_created(self):
        proof = dict(session='a' * 32, owner=dict(pid=99999999, start=1,
                     boot=Path('/proc/sys/kernel/random/boot_id').read_text().strip()),
                     mode='runner', project=gate.PROJECT)
        before = list(self.rig.home.rglob('*'))
        self.scoped_reject(proof, 76, 'RECOVERY_CONTROL_MISSING')
        self.assertEqual(before, list(self.rig.home.rglob('*')))

    def test_S1C_25_nested_survivor_report_preserved_without_adoption(self):
        receipt = dict(pid=123, start=7, boot='a' * 36)
        process, timeout, sender = self.fake_auxiliary([receipt] * 3, survives=True)
        nested = {'pid': 789, 'identity': dict(receipt, pid=789), 'reason': 'AUXILIARY_SURVIVED'}
        timeout.output = json.dumps({'pending_processes': [nested]}).encode()
        with self.assertRaises(gate.Rejected) as caught:
            gate.bounded_run(['synthetic-gate-child'], timeout=.1)
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'AUXILIARY_SURVIVED', 'OBSERVATION'))
        self.assertIn(nested, caught.exception.pending)
        sender.assert_called_once_with(456, signal.SIGTERM)
        process.kill.assert_not_called()

    def test_S1C_26_identity_read_failure_keeps_auxiliary_pending(self):
        process, timeout, sender = self.fake_auxiliary([OSError('synthetic identity unavailable')])
        with self.assertRaises(gate.Rejected) as caught:
            gate.bounded_run(['synthetic-docker-query'], timeout=.1)
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'AUXILIARY_IDENTITY_UNVERIFIED', 'OBSERVATION'))
        self.assertEqual(caught.exception.pending[0]['pid'], 123)
        sender.assert_not_called(); process.kill.assert_not_called()


class QuietResult(unittest.TextTestResult):
    """Keep diagnostics bounded; never render tracebacks or command payloads."""
    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self.records = []

    def addSuccess(self, test):
        self.records.append({"test": test.id().split(".")[-1], "status": "PASS"})
        super().addSuccess(test)

    def addFailure(self, test, err):
        self.records.append({"test": test.id().split(".")[-1], "status": "FAIL"})
        super().addFailure(test, err)

    def addError(self, test, err):
        self.records.append({"test": test.id().split(".")[-1], "status": "ERROR"})
        super().addError(test, err)


    def printErrors(self):
        for test, detail in [*self.failures, *self.errors]:
            lines = detail.strip().splitlines()
            self.stream.writeln(f"FAILED {test.id()}: {lines[-1][:160] if lines else 'ERROR'}")


def run_tests():
    global WORK
    parser = argparse.ArgumentParser()
    parser.add_argument("--work-root", required=True)
    parser.add_argument("--results")
    parser.add_argument("--order", choices=("normal", "reverse"), default="normal")
    args = parser.parse_args()
    WORK = Path(args.work_root).resolve(strict=True)
    if not WORK.is_dir() or WORK.stat().st_uid != os.geteuid():
        return 73
    os.umask(0o077)
    # Reap only descendants created by these tests after a deliberate SIGKILL.
    if ctypes.CDLL(None).prctl(36, 1, 0, 0, 0) != 0:
        return 78
    names = unittest.defaultTestLoader.getTestCaseNames(GateTests)
    if args.order == "reverse":
        names.reverse()
    suite = unittest.TestSuite(GateTests(name) for name in names)
    result = unittest.TextTestRunner(verbosity=2, resultclass=QuietResult).run(suite)
    if args.results:
        failed = {t.id() for t, _ in [*result.errors, *result.failures]}
        report = {"kind": "synthetic_and_local_kernel_no_Docker", "tests_run": result.testsRun,
                  "failures": len(result.failures), "errors": len(result.errors),
                  "skipped": len(result.skipped), "process_exits": OBSERVED,
                  "failed_tests": sorted(failed), "real_docker_invocations": 0}
        report["source_hashes"] = {str(p): hashlib.sha256(p.read_bytes()).hexdigest()
                                   for p in (GATE, Path(__file__))}
        report["tests"] = result.records
        report["signal_observations"] = SIGNAL_OBSERVED
        report["order"] = args.order
        fd = os.open(args.results, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
        with os.fdopen(fd, "w") as f:
            json.dump(report, f, indent=2)
            f.write("\n")
    return 0 if result.wasSuccessful() else 1


if __name__ == "__main__":
    try:
        exit_code = run_tests()
    except (OSError, ValueError):
        print("test-stack-tests: OUTPUT_IO_ERROR", file=sys.stderr)
        exit_code = 73
    except Exception:
        print("test-stack-tests: INTERNAL_ERROR", file=sys.stderr)
        exit_code = 70
    sys.exit(exit_code)
