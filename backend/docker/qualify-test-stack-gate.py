#!/usr/bin/python3
"""Opt-in A0-RG probes; stdlib only. Always invoke with python3 -I -B.

The production gate owns locks, capabilities, state and its resource inventory.
This controller owns the restricted workload, receipts, deadlines and assertions.
No gate/daemon substitutes are selectable through the operational CLI. The
private Runtime injection is for the synthetic suite, never an environment flag.
An implementation PASS is not Docker qualification or permission to operate.
"""

import sys

if not sys.flags.isolated or not sys.dont_write_bytecode:
    sys.exit(78)

import argparse
import ctypes
import datetime as dt
import fcntl
import gzip
import hashlib
import io
import json
import os
import pty
import pwd
import re
import runpy
import secrets
import select
import shlex
import signal
import shutil
import stat
import subprocess
import tarfile
import tempfile
import termios
import time
from dataclasses import dataclass
from pathlib import Path


HERE = Path(__file__).resolve()
REPOSITORY = HERE.parents[2]
GATE = HERE.with_name("test-stack-gate.py")
GATE_SHA256 = "f1e722cd605a14138f14d8aa4b99ef759b64cdaeadf6d1364a4af7e11dcab2c2"
PYTHON = ("/usr/bin/python3", "-I", "-B")
PROJECT = "galotxas-test"
RUN_LABEL = "org.galotxas.a0rg.o1.run"
CASE_LABEL = "org.galotxas.a0rg.o1.case"
PROC_CASES = frozenset({"inheritance", "supervisor-kill", "recovery"})
# This Windows service launch is independent of the namespace being evaluated.
# No operational argument/environment variable can change the reference launcher.
WSL_LAUNCHER = "/mnt/c/Windows/System32/wsl.exe"
WSL_DISTRIBUTION = "Ubuntu"
ID_RE = re.compile(r"[0-9a-f]{64}")
IMAGE_RE = re.compile(r"sha256:[0-9a-f]{64}")
GATE_ERROR = re.compile(r"test-stack-gate: ([A-Z0-9_]+) phase=([A-Z]+)\n?")
SCENARIOS = {
    "exclusion": {
        "preconditions": ["terminal_gate", "empty_namespace", "exclusive_window"],
        "resources": ["ordinary_session", "inert_runner", "inert_helper"],
        "expected": "second admission rejected before Docker; paired admission succeeds",
        "codes": [0, 75],
        "evidence": ["gate_state", "fdinfo", "launch_audit", "paired_exit_codes"],
        "stop": ["unexpected_admission", "unknown_resource", "owner_changed"],
        "recovery": "release own body; inspect; reconcile only own nonterminal session",
    },
    "inheritance": {
        "preconditions": ["terminal_gate", "empty_namespace", "readable_proc"],
        "resources": ["one_new_container", "foreground_docker_client"],
        "expected": "real client retains OFD; contender=75; no final holders",
        "codes": [0, 75],
        "evidence": ["client_generation", "fdinfo", "container_receipt", "final_inspect"],
        "stop": ["fd_not_observed", "premature_unlock", "unknown_holder"],
        "recovery": "wait bounded client; stop/remove receipted ID only; inspect",
    },
    "supervisor-kill": {
        "preconditions": ["inheritance_observed", "signal_permission", "recovery_ready"],
        "resources": ["own_supervisor", "own_clients", "one_new_container"],
        "expected": "SIGKILL supervisor; 75 while client lives; ORPHANED/76 afterwards",
        "codes": [-9, 75, 76, 0],
        "evidence": ["pidfd_signal", "client_generation", "retained_lock", "orphan_state"],
        "stop": ["ambiguous_generation", "unobserved_client", "inventory_failed"],
        "recovery": "stop/remove receipted container; real gate reconcile",
    },
    "survivors": {
        "preconditions": ["terminal_gate", "empty_namespace", "recovery_ready"],
        "resources": ["one_new_retained_container"],
        "expected": "finish 0 0 observes real remainder and persists INCOMPLETE/76",
        "codes": [76, 0],
        "evidence": ["finish_code", "persistent_state", "independent_container_state"],
        "stop": ["completed_with_remainder", "unknown_resource"],
        "recovery": "remove own stopped ID; reconcile, never delete state files",
    },
    "tty": {
        "preconditions": ["dedicated_pty", "recovery_ready", "terminal_gate"],
        "resources": ["one_container_per_paired_trial", "dedicated_pty"],
        "expected": "input barrier and Ctrl-C=130 in baseline and gated body",
        "codes": [130, 0],
        "evidence": ["termios", "foreground_group", "input_marker", "interrupted_state"],
        "stop": ["watchdog_143", "unexpected_signal", "terminal_not_restored"],
        "recovery": "restore own pty; recover receipted ID and real gate session",
    },
    "recovery": {
        "preconditions": ["recovery_ready", "same_daemon", "known_owner"],
        "resources": ["own_session", "one_new_container"],
        "expected": "inspect nonmutating; reconcile 75/76 while unsafe; then IDLE/0",
        "codes": [75, 76, 0],
        "evidence": ["inspect_fingerprints", "container_vs_client", "reconcile_codes"],
        "stop": ["unknown_owner", "permission_error", "unknown_resource"],
        "recovery": "no forced recovery: keep pending evidence if facts incomplete",
    },
}

NORMAL = """trap 'exit 130' INT
trap 'exit 143' TERM
printf '%s\\n' O1_READY
printf '%s\\n' O1_STDERR >&2
i=0
while [ "$i" -lt 20 ]; do
 /bin/sleep 1 &
 wait "$!" || :
 i=$((i + 1))
done
exit 0
"""
INTERACTIVE = """trap 'exit 130' INT
trap 'exit 143' TERM
(/bin/sleep 20; kill -TERM "$$") &
printf '%s\\n' O1_READY
IFS= read -r value
[ "$value" = o1 ] || exit 65
printf '%s\\n' O1_INPUT
wait
"""


class Rejected(Exception):
    def __init__(self, code, category, phase, pending=(), context=None):
        self.code, self.category, self.phase = code, category, phase
        self.pending = list(pending)
        self.context = context or {}

    def diagnostic(self):
        return f"operational-gate-probe: {self.category} phase={self.phase}"


def fail(category, phase="PREFLIGHT", code=2, pending=(), context=None):
    raise Rejected(code, category, phase, pending, context)


def require(condition, category, phase="PREFLIGHT", code=2):
    if not condition:
        fail(category, phase, code)


def digest(path):
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


_GATE_API = None


def gate_api():
    global _GATE_API
    require(digest(GATE) == GATE_SHA256, "GATE_SOURCE_CHANGED")
    if _GATE_API is None:
        _GATE_API = runpy.run_path(str(GATE), run_name="original_gate")
    return _GATE_API


def bounded_run(*args, **kwargs):
    original = gate_api()
    try:
        return original["bounded_run"](*args, **kwargs)
    except original["Rejected"] as exc:
        fail(exc.category, exc.phase, exc.code, exc.pending)


def pending_output(data):
    """Only technical receipts emitted by an original gate failure."""
    if not data.strip():
        return []
    value = json.loads(data)
    require(isinstance(value, dict) and set(value) == {"pending_processes"}
            and isinstance(value["pending_processes"], list), "GATE_OUTPUT_INVALID", "GATE", 3)
    return value["pending_processes"]


def pending_body_output(data):
    """Merged Bash/gate diagnostics may precede a technical pending receipt.

    Reports carried by a body are evidence only; never add their PIDs to the
    set of children that this controller is allowed to signal.
    """
    result = []
    for line in data.splitlines():
        try:
            value = json.loads(line)
        except (ValueError, UnicodeError):
            continue
        if (isinstance(value, dict) and set(value) == {"pending_processes"}
                and isinstance(value["pending_processes"], list)):
            result.extend(value["pending_processes"])
    return result


def namespace_facts():
    def ns(kind):
        s = os.stat("/proc/self/ns/" + kind)
        return [s.st_dev, s.st_ino]
    return {"pid": ns("pid"), "user": ns("user"),
            "boot": Path("/proc/sys/kernel/random/boot_id").read_text().strip(),
            "machine": digest("/etc/machine-id"),
            "uid_map": Path("/proc/self/uid_map").read_text().split(),
            "kernel": os.uname().release}


def namespace_policy(local, reference):
    require(reference == local and local["uid_map"] == ["0", "0", "4294967295"]
            and "microsoft" in local["kernel"].lower(),
            "OPERATIONAL_NAMESPACE_UNVERIFIED", "PREFLIGHT", 78)


def operational_namespace():
    """Fail closed if Windows interop/reference is unavailable; self-vs-PID1 is no proof.

    Trust boundary: installed Windows WSL service + reference Ubuntu distribution,
    not resistance to a malicious Windows administrator or same-UID code edits.
    The constant reference program only reads kernel/distribution metadata.
    """
    code = ("import os,json,hashlib; from pathlib import Path; "
            "ns=lambda k:[os.stat('/proc/self/ns/'+k).st_dev,"
            "os.stat('/proc/self/ns/'+k).st_ino]; "
            "print(json.dumps(dict(pid=ns('pid'),user=ns('user'),"
            "boot=Path('/proc/sys/kernel/random/boot_id').read_text().strip(),"
            "machine=hashlib.sha256(Path('/etc/machine-id').read_bytes()).hexdigest(),"
            "uid_map=Path('/proc/self/uid_map').read_text().split(),"
            "kernel=os.uname().release)))")
    try:
        p = bounded_run([WSL_LAUNCHER, "--distribution", WSL_DISTRIBUTION,
                            "--exec", *PYTHON, "-c", code], capture_output=True,
                           timeout=15, env={"PATH": "/usr/bin:/bin"})
        require(p.returncode == 0 and len(p.stdout) < 4096,
                "OPERATIONAL_NAMESPACE_UNVERIFIED", "PREFLIGHT", 78)
        reference = json.loads(p.stdout)
        namespace_policy(namespace_facts(), reference)
        return reference
    except Rejected:
        raise
    except Exception:
        fail("OPERATIONAL_NAMESPACE_UNVERIFIED", "PREFLIGHT", 78)


def docker_selection():
    require(not any(k in os.environ for k in ("DOCKER_HOST", "DOCKER_CONTEXT",
                "DOCKER_TLS_VERIFY", "DOCKER_CERT_PATH", "DOCKER_CONFIG")),
            "DOCKER_SELECTION_AMBIGUOUS")


def read_json(path, limit=65536):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    try:
        s = os.fstat(fd)
        require(stat.S_ISREG(s.st_mode) and s.st_nlink == 1 and s.st_size <= limit,
                "ARTIFACT_UNSAFE")
        return json.loads(os.read(fd, limit + 1), object_pairs_hook=unique)
    finally:
        os.close(fd)


def unique(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            fail("JSON_DUPLICATE")
        result[key] = value
    return result


def private_directory(path):
    """Validate host artifact paths, not the gate's independently checked paths."""
    path = Path(path)
    require(path.is_absolute() and path == Path(os.path.normpath(path)), "ROOT_INVALID")
    require(path != REPOSITORY and REPOSITORY not in path.parents, "ROOT_IN_REPOSITORY")
    for home in (pwd.getpwuid(os.geteuid()).pw_dir, os.environ.get("HOME", "/nonexistent")):
        operational = Path(home) / ".local/state/galotxas-test-stack-control"
        require(path != operational and operational not in path.parents, "ROOT_IN_CONTROL")
    for part in [*reversed(path.parents), path]:
        s = part.lstat()
        require(stat.S_ISDIR(s.st_mode) and not s.st_mode & 0o022, "ROOT_UNSAFE")
    s = path.stat()
    require(s.st_uid == os.geteuid() and stat.S_IMODE(s.st_mode) == 0o700,
            "ROOT_UNSAFE")
    return path


def exclusive(path, value, *, text=False):
    data = value.encode() if text else (json.dumps(value, sort_keys=True) + "\n").encode()
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, "wb") as stream:
        stream.write(data)
        stream.flush()
        os.fsync(stream.fileno())


@dataclass(frozen=True)
class Settings:
    context: str
    endpoint: str
    daemon_id: str
    image_id: str
    root: Path
    case: str
    client: str

    def validate(self):
        require(self.case in SCENARIOS, "SCENARIO_UNKNOWN", "USAGE", 64)
        require(self.client in {"docker", "compose"}, "CLIENT_UNKNOWN", "USAGE", 64)
        require(re.fullmatch(r"[a-zA-Z0-9_.-]{1,80}", self.context), "CONTEXT_INVALID")
        require(re.fullmatch(r"[a-zA-Z0-9:_-]{1,128}", self.daemon_id), "DAEMON_ID_INVALID")
        require(IMAGE_RE.fullmatch(self.image_id), "IMAGE_ID_INVALID")
        require(self.endpoint.startswith("unix:///"), "ENDPOINT_INVALID")
        socket_path = self.endpoint[7:]
        require(socket_path == os.path.normpath(socket_path) and "\x00" not in socket_path,
                "ENDPOINT_INVALID")
        private_directory(self.root)


def authorization(value, settings):
    fields = {"schema", "context", "endpoint", "daemon_id", "image_id", "gate_sha256",
              "cases", "expires_utc", "boundary", "boundary_evidence_sha256", "image_files",
              "allow_signals", "allow_reconcile", "allow_stop_remove", "controller_sha256",
              "repository_head", "root"}
    require(isinstance(value, dict) and set(value) == fields, "AUTH_SCHEMA_INVALID")
    require(type(value["schema"]) is int and value["schema"] == 1, "AUTH_SCHEMA_INVALID")
    for key, expected in (("context", settings.context), ("endpoint", settings.endpoint),
                          ("daemon_id", settings.daemon_id), ("image_id", settings.image_id),
                          ("gate_sha256", GATE_SHA256), ("root", str(settings.root))):
        require(value[key] == expected, "AUTH_IDENTITY_MISMATCH")
    require(isinstance(value["cases"], list) and settings.case in value["cases"]
            and all(isinstance(c, str) and c in SCENARIOS for c in value["cases"]),
            "AUTH_SCENARIO_DENIED")
    require(value["controller_sha256"] == digest(HERE), "CONTROLLER_SOURCE_CHANGED")
    require(isinstance(value["repository_head"], str)
            and re.fullmatch(r"[0-9a-f]{40}", value["repository_head"]), "AUTH_SCHEMA_INVALID")
    require(isinstance(value["expires_utc"], str), "AUTH_SCHEMA_INVALID")
    try:
        expiry = dt.datetime.fromisoformat(value["expires_utc"].replace("Z", "+00:00"))
    except ValueError:
        fail("AUTH_SCHEMA_INVALID")
    require(expiry.tzinfo is not None and expiry > dt.datetime.now(dt.timezone.utc),
            "AUTH_EXPIRED")
    require(value["boundary"] in {"reserved-namespace", "dedicated-daemon"}
            and isinstance(value["boundary_evidence_sha256"], str)
            and ID_RE.fullmatch(value["boundary_evidence_sha256"]), "BOUNDARY_UNVERIFIED")
    require(value["allow_reconcile"] is True and value["allow_stop_remove"] is True,
            "RECOVERY_NOT_AUTHORIZED")
    needed = {"SIGTERM"}  # Targeted emergency interruption of our own supervisor.
    needed |= {"SIGKILL"} if settings.case in {"supervisor-kill", "recovery"} else set()
    needed |= {"SIGINT"} if settings.case == "tty" else set()
    require(isinstance(value["allow_signals"], list)
            and all(isinstance(v, str) for v in value["allow_signals"])
            and set(value["allow_signals"]) <= {"SIGINT", "SIGTERM", "SIGKILL"}
            and needed <= set(value["allow_signals"]), "SIGNAL_NOT_AUTHORIZED")
    require(isinstance(value["image_files"], dict)
            and set(value["image_files"]) == {"bin/busybox", "lib/ld-musl-x86_64.so.1"}
            and all(isinstance(v, str) and ID_RE.fullmatch(v)
                    for v in value["image_files"].values()), "IMAGE_PROOF_MISSING")
    return value


class Journal:
    """Only new, numbered records; never overwrites a previous receipt."""
    def __init__(self, root):
        self.path = private_directory(root) / ("probe-" + secrets.token_hex(16))
        self.path.mkdir(mode=0o700)
        self.sequence = 0

    def record(self, event, **data):
        self.sequence += 1
        exclusive(self.path / f"event-{self.sequence:05}.json",
                  {"event": event, "monotonic_ns": time.monotonic_ns(), **data})


class Runtime:
    """Private in-process test seam. CLI always constructs Runtime() unchanged."""
    def __init__(self, *, fixture_home=None, docker="/usr/bin/docker", path="/usr/bin:/bin",
                 baseline=False):
        require(digest(GATE) == GATE_SHA256, "GATE_SOURCE_CHANGED")
        self.fixture_home = None if fixture_home is None else str(fixture_home)
        self.docker = str(docker)
        self.path = path
        self.baseline = baseline
        self.proc_observation = None
        self.gate = gate_api()

    def validate_environment(self):
        if self.fixture_home is None:
            operational_namespace()
            docker_selection()
        self.validate_home()

    def validate_home(self):
        if self.fixture_home is None:
            try:
                self.gate["effective_home"]()
            except self.gate["Rejected"] as exc:
                fail(exc.category, exc.phase, exc.code)

    def proc_capability(self, root):
        """Exercise the *original* attribution on a private genuinely held OFD.

        No operational lock/state is opened. Merely seeing /proc or an idle
        inspect result does not establish this capability. Any unreadable
        same-UID process makes the gate's attribution incomplete.
        """
        home = Path(tempfile.mkdtemp(prefix="proc-capability-", dir=root))
        control = None
        try:
            control = self.gate["Control"](home, create=True)
            control.open_lock(create=True)
            control.acquire()
            expected = os.fstat(control.lock)
            holders, complete = self.gate["holders"](expected)
            own = self.identity(os.getpid())
            self.proc_observation = {"complete": complete, "self": own,
                "holders": holders, "uid": os.geteuid(),
                "self_fdinfo_verified": self.gate["owns_description"](control.lock, expected),
                "pid_namespace": os.readlink("/proc/self/ns/pid"),
                "scope": "current UID; real gate holders and fdinfo"}
            require(complete and own is not None
                    and any(all(h[k] == own[k] for k in own) for h in holders)
                    and self.gate["owns_description"](control.lock, expected),
                    "PROC_ATTRIBUTION_INCOMPLETE")
            return self.proc_observation
        except self.gate["Rejected"] as exc:
            fail(exc.category, exc.phase, exc.code)
        except (OSError, ValueError):
            fail("PROC_ATTRIBUTION_INCOMPLETE")
        finally:
            if control is not None:
                control.close()
            shutil.rmtree(home)

    def environment(self, settings):
        env = {"PATH": self.path, "HOME": os.environ.get("HOME", ""),
               "DOCKER_HOST": settings.endpoint, "LANG": "C.UTF-8"}
        # Only the existing gate pointers are propagated to body-side helpers.
        for key in (self.gate["FD_ENV"], self.gate["SESSION_ENV"]):
            if key in os.environ:
                env[key] = os.environ[key]
        return env

    def inherited_fds(self):
        raw = os.environ.get(self.gate["FD_ENV"])
        if raw is None:
            return ()
        control = self.gate["Control"](Path(self.fixture_home) if self.fixture_home
                                        else self.gate["effective_home"]())
        try:
            if self.baseline:
                # Direct-client TTY baseline: genuine gate primitive, no fake session.
                expected = control.stable(int(raw))
                require(self.gate["owns_description"](int(raw), expected),
                        "BASELINE_CAPABILITY_INVALID", "GATE", 78)
            else:
                self.gate["verify"](control)
            return (int(raw),)
        finally:
            control.close()

    def expression(self, *, baseline=False):
        return (f"Runtime(fixture_home={self.fixture_home!r},"
                f"docker={self.docker!r},path={self.path!r},baseline={baseline!r})")

    def controller_command(self, expression):
        return [*PYTHON, "-c", "import runpy; m=runpy.run_path(" + repr(str(HERE))
                + ",run_name='probe_api'); " + expression.replace("Runtime(", "m['Runtime'](")]

    def gate_command(self, args, *, fixture=None, audit=None):
        code = ("import runpy,sys,os; from pathlib import Path; "
                f"g=runpy.run_path({str(GATE)!r},run_name='original_gate'); ")
        if audit is not None:
            # An audit observer, never a replacement of subprocess or inventory.
            code += (f"f=os.open({str(audit)!r},os.O_WRONLY|os.O_APPEND|os.O_NOFOLLOW); "
                     "sys.addaudithook(lambda e,a: os.write(f,(e+'\\n').encode()) "
                     "if e in ('subprocess.Popen','os.exec') else None); ")
        kwargs = []
        if fixture is not None:
            kwargs.append(f"repository=Path({str(fixture)!r})")
        if self.fixture_home is not None:
            kwargs.append(f"home=Path({self.fixture_home!r})")
        code += "sys.exit(g['main'](sys.argv[1:]" + ("," + ",".join(kwargs) if kwargs else "") + "))"
        return [*PYTHON, "-c", code, *args]

    def invoke_gate(self, settings, args):
        p = bounded_run(self.gate_command(args), env=self.environment(settings),
                           capture_output=True, timeout=70)
        error = GATE_ERROR.fullmatch(p.stderr.decode(errors="replace")) if p.stderr else None
        category = error[1] if error else None
        phase = error[2] if error else None
        if p.returncode and error is None:
            fail("GATE_OUTPUT_INVALID", "GATE", 3)
        value = None
        if not p.returncode and args == ["inspect"]:
            value = json.loads(p.stdout)
        if not p.returncode and args[:1] == ["reconcile"]:
            require(p.stdout == b"test-stack-gate: RECONCILED phase=RECONCILE\n",
                    "GATE_OUTPUT_INVALID", "GATE", 3)
        result = {"code": p.returncode, "category": category, "phase": phase, "value": value}
        if p.returncode and p.stdout.strip():
            result["pending"] = pending_output(p.stdout)
        return result

    def inventory(self, settings):
        code = (f"import runpy,json,os,sys\ng=runpy.run_path({str(GATE)!r},run_name='original_gate')\n"
                "fd=os.environ.get(g['FD_ENV'])\ntry:\n"
                " print(json.dumps(g['inventory'](None if fd is None else int(fd))))\n"
                "except g['Rejected'] as exc:\n"
                " print('test-stack-gate: '+exc.category+' phase='+exc.phase,file=sys.stderr)\n"
                " g['emit_pending'](exc)\n"
                " sys.exit(exc.code)\n")
        p = bounded_run([*PYTHON, "-c", code], env=self.environment(settings),
                           capture_output=True, timeout=70, pass_fds=self.inherited_fds())
        if p.returncode:
            match = GATE_ERROR.fullmatch(p.stderr.decode(errors="replace"))
            require(match is not None, "GATE_OUTPUT_INVALID", "GATE", 3)
            fail(match[1], match[2], p.returncode, pending_output(p.stdout))
        return json.loads(p.stdout)

    def fingerprint(self):
        """Original path/schema/file validation, followed only by read-only metadata/hash."""
        try:
            control = self.gate["Control"](Path(self.fixture_home) if self.fixture_home
                                            else self.gate["effective_home"]())
        except FileNotFoundError:
            return None
        try:
            state = control.read()
            if state is None:
                return {"persistent": None, "pending": control.pending()}
            fd = os.open("state.json", os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK,
                         dir_fd=control.directory)
            try:
                s = self.gate["checked_file"](fd)
                return {"dev": s.st_dev, "inode": s.st_ino, "mtime_ns": s.st_mtime_ns,
                        "ctime_ns": s.st_ctime_ns, "mode": s.st_mode,
                        "sha256": hashlib.sha256(os.read(fd, 8193)).hexdigest(),
                        "pending": control.pending()}
            finally:
                os.close(fd)
        finally:
            control.close()

    def subreaper(self):
        require(ctypes.CDLL(None).prctl(36, 1, 0, 0, 0) == 0,
                "SUBREAPER_UNAVAILABLE")

    def identity(self, pid):
        return self.gate["identity"](pid)

    def signal(self, receipt, number):
        require(self.fixture_home is not None or number == signal.SIGTERM,
                "SIGNAL_NOT_AUTHORIZED", "STOP", 3)
        require(self.identity(receipt["pid"]) == receipt, "PROCESS_IDENTITY_CHANGED", "STOP", 3)
        fd = os.pidfd_open(receipt["pid"])
        try:
            require(self.identity(receipt["pid"]) == receipt, "PROCESS_IDENTITY_CHANGED", "STOP", 3)
            signal.pidfd_send_signal(fd, number)
        finally:
            os.close(fd)


# Only allowlisted fields are read, never Config.Env, command lines or logs.
CONTAINER_FORMAT = ('{"id":{{json .Id}},"name":{{json .Name}},"image":{{json .Image}},'
    '"created":{{json .Created}},"status":{{json .State.Status}},'
    '"mount_count":{{len .Mounts}},"user":{{json (index .Config "User")}},'
    '"project":{{json (index .Config.Labels "com.docker.compose.project")}},'
    '"run":{{json (index .Config.Labels "' + RUN_LABEL + '")}},'
    '"case":{{json (index .Config.Labels "' + CASE_LABEL + '")}},'
    '"network":{{json .HostConfig.NetworkMode}},"readonly":{{json .HostConfig.ReadonlyRootfs}},'
    '"privileged":{{json .HostConfig.Privileged}},"caps_add":{{json .HostConfig.CapAdd}},'
    '"caps_drop":{{json .HostConfig.CapDrop}},"security":{{json .HostConfig.SecurityOpt}},'
    '"ports":{{json .HostConfig.PortBindings}},"devices":{{json .HostConfig.Devices}},'
    '"memory":{{json .HostConfig.Memory}},"swap":{{json .HostConfig.MemorySwap}},'
    '"pids":{{json .HostConfig.PidsLimit}},"cpus":{{json .HostConfig.NanoCpus}},'
    '"restart":{{json .HostConfig.RestartPolicy.Name}},'
    '"logging":{{json .HostConfig.LogConfig.Type}}}')
IMAGE_FORMAT = ('{"id":{{json .Id}},"os":{{json .Os}},"arch":{{json .Architecture}},'
                '"size":{{json .Size}},'
                '"volumes":{{json (index .Config "Volumes")}},'
                '"healthcheck":{{json (index .Config "Healthcheck")}},'
                '"layers":{{json .RootFS.Layers}}}')


class Daemon:
    def __init__(self, settings, runtime):
        self.settings, self.runtime = settings, runtime

    def query(self, args, *, binary=False, fds=(), context_only=False):
        command = [self.runtime.docker, *([] if context_only else ["--host", self.settings.endpoint]), *args]
        env = self.runtime.environment(self.settings)
        if context_only:
            env.pop("DOCKER_HOST", None)
        p = bounded_run(command, env=env,
                           capture_output=True, timeout=25, pass_fds=fds)
        require(p.returncode == 0, "DAEMON_QUERY_FAILED", "OBSERVATION", 3)
        require(len(p.stdout) <= (160_000_000 if binary else 4_000_000),
                "DAEMON_OUTPUT_LIMIT", "OBSERVATION", 3)
        return p.stdout if binary else p.stdout.decode()

    def identity(self):
        context = self.query(["context", "show"], context_only=True).strip()
        require(context == self.settings.context, "CONTEXT_MISMATCH")
        endpoint = self.query(["context", "inspect", self.settings.context,
                               "--format", "{{.Endpoints.docker.Host}}"], context_only=True).strip()
        require(endpoint == self.settings.endpoint, "ENDPOINT_MISMATCH")
        info = json.loads(self.query(["info", "--format",
                                     '{"id":{{json .ID}},"os":{{json .OSType}},'
                                     '"version":{{json .ServerVersion}}}']))
        require(info.get("id") == self.settings.daemon_id and info.get("os") == "linux"
                and isinstance(info.get("version"), str), "DAEMON_MISMATCH")
        return info

    def census(self):
        """Supplementary foreign-ID sentinel, not a second gate classifier."""
        formats = ((["ps", "-a", "--no-trunc", "--format", "{{.ID}}"], "container"),
                   (["network", "ls", "--no-trunc", "--format", "{{.ID}}"], "network"),
                   (["volume", "ls", "--format", "{{.Name}}"], "volume"))
        return {kind: sorted(self.query(args).splitlines()) for args, kind in formats}

    def inspect(self, identifier):
        require(bool(ID_RE.fullmatch(identifier)), "RESOURCE_ID_INVALID", "OWNERSHIP", 3)
        return json.loads(self.query(["inspect", "--type", "container", "--format",
                                     CONTAINER_FORMAT, identifier]))


def image_proof(daemon, approved):
    value = json.loads(daemon.query(["image", "inspect", "--format", IMAGE_FORMAT,
                                    daemon.settings.image_id]))
    require(value["id"] == daemon.settings.image_id and value["os"] == "linux"
            and value["arch"] == "amd64" and not value["volumes"]
            and not value["healthcheck"], "IMAGE_REJECTED")
    require(type(value["size"]) is int and 0 < value["size"] <= 128_000_000,
            "IMAGE_SIZE_LIMIT")
    data = daemon.query(["image", "save", daemon.settings.image_id], binary=True)
    outer = tarfile.open(fileobj=io.BytesIO(data), mode="r:*")
    manifest = json.load(outer.extractfile("manifest.json"))
    require(len(manifest) == 1, "IMAGE_MANIFEST_AMBIGUOUS")
    selected, diffids = {}, []
    wanted = {"bin/sh", "bin/sleep", *approved}
    for layer_name in manifest[0]["Layers"]:
        raw = outer.extractfile(layer_name).read(160_000_001)
        if raw.startswith(b"\x1f\x8b"):
            with gzip.GzipFile(fileobj=io.BytesIO(raw)) as zipped:
                raw = zipped.read(160_000_001)
        require(len(raw) <= 160_000_000, "IMAGE_LAYER_LIMIT")
        diffids.append("sha256:" + hashlib.sha256(raw).hexdigest())
        with tarfile.open(fileobj=io.BytesIO(raw), mode="r:*") as layer:
            for entry in layer:
                name = os.path.normpath(entry.name).lstrip("/")
                parent, leaf = os.path.split(name)
                if leaf == ".wh..wh..opq":
                    selected = {k: v for k, v in selected.items() if not k.startswith(parent + "/")}
                elif leaf.startswith(".wh."):
                    erased = os.path.join(parent, leaf[4:])
                    selected = {k: v for k, v in selected.items()
                                if k != erased and not k.startswith(erased + "/")}
                elif name in wanted:
                    body = layer.extractfile(entry).read(2_000_001) if entry.isfile() else b""
                    require(len(body) <= 2_000_000, "IMAGE_EXECUTABLE_LIMIT")
                    selected[name] = {"link": entry.linkname if entry.issym() else None,
                                      "executable": bool(entry.mode & 0o111),
                                      "elf": body[:4] == b"\x7fELF",
                                      "sha256": hashlib.sha256(body).hexdigest()}
    require(diffids == value["layers"], "IMAGE_LAYERS_MISMATCH")
    for name in ("bin/sh", "bin/sleep"):
        require(selected.get(name, {}).get("link") == "/bin/busybox", "IMAGE_TOOLS_MISSING")
    for name, sha in approved.items():
        item = selected.get(name, {})
        require(item.get("elf") and item.get("executable") and item.get("sha256") == sha,
                "IMAGE_EXECUTABLE_MISMATCH")
    return {"id": value["id"], "files": approved, "kind": "STATIC_ONLY"}


def resource_policy(value):
    require(value["mount_count"] == 0, "MOUNTS_FORBIDDEN", "OWNERSHIP", 3)
    require(not value["ports"], "PORTS_FORBIDDEN", "OWNERSHIP", 3)
    require(value["network"] == "none" and value["readonly"] is True
            and value["user"] == "65534:65534" and value["privileged"] is False
            and not value["caps_add"] and value["caps_drop"] == ["ALL"]
            and "no-new-privileges:true" in value["security"] and not value["devices"],
            "CONTAINER_POLICY_INVALID", "OWNERSHIP", 3)
    require(value["memory"] == 64 * 1024 * 1024 and value["swap"] == 64 * 1024 * 1024
            and value["pids"] == 16 and value["cpus"] == 250_000_000
            and value["restart"] == "no" and value["logging"] == "none",
            "RESOURCE_LIMITS_INVALID", "OWNERSHIP", 3)


def expected_resource(spec, value):
    require(value["name"] == "/" + spec["name"] and value["project"] == PROJECT
            and value["run"] == spec["nonce"] and value["case"] == spec["case"]
            and value["image"] == spec["image_id"], "RESOURCE_IDENTITY_MISMATCH", "OWNERSHIP", 3)
    require(ID_RE.fullmatch(value["id"]) and value["id"] not in spec["baseline"]["container"],
            "RESOURCE_PREEXISTING", "OWNERSHIP", 3)
    created = dt.datetime.fromisoformat(value["created"].replace("Z", "+00:00"))
    # Daemon and host clocks are independent. Freshness follows ID exclusion
    # from the baseline + creation receipt + exact nonce/name/image, not time.
    require(created.tzinfo is not None, "RESOURCE_IDENTITY_MISMATCH", "OWNERSHIP", 3)
    resource_policy(value)
    return value["id"]


def launch_argv(spec, runtime):
    """Closed workload; no command, mount, option or environment supplied by CLI."""
    base = [runtime.docker, "--host", spec["endpoint"]]
    labels = ["--label", f"{RUN_LABEL}={spec['nonce']}",
              "--label", f"{CASE_LABEL}={spec['case']}"]
    program = INTERACTIVE if spec["case"] == "tty" else NORMAL
    if spec["client"] == "compose":
        return [*base, "compose", "--ansi", "never", "--project-name", PROJECT,
                "--file", str(Path(spec["directory"]) / "compose.yml"), "run", "--no-deps",
                "--no-build", "--pull", "never", *( ["--interactive"] if spec["case"] == "tty" else ["-T"]),
                "--name", spec["name"], *labels, "--entrypoint", "/bin/sh", "probe", "-c", program]
    return [*base, "run", "--pull=never", "--restart=no", "--name", spec["name"],
            "--cidfile", str(Path(spec["directory"]) / "cid"), "--label",
            "com.docker.compose.project=" + PROJECT, *labels, "--network=none", "--read-only",
            "--user=65534:65534", "--cap-drop=ALL", "--security-opt=no-new-privileges:true",
            "--pids-limit=16", "--memory=64m", "--memory-swap=64m", "--cpus=0.25",
            "--shm-size=1m", "--ulimit", "nofile=64:64", "--log-driver=none", "--no-healthcheck",
            *( ["--interactive", "--tty"] if spec["case"] == "tty" else []),
            "--entrypoint", "/bin/sh", spec["image_id"], "-c", program]


def compose_text(spec):
    tty = "    tty: true\n    stdin_open: true\n" if spec["case"] == "tty" else ""
    return ("name: galotxas-test\nservices:\n  probe:\n"
            f"    image: {spec['image_id']}\n    pull_policy: never\n"
            "    entrypoint: [\"/bin/sh\"]\n    restart: \"no\"\n    network_mode: none\n"
            "    read_only: true\n    user: \"65534:65534\"\n    cap_drop: [ALL]\n"
            "    security_opt: [\"no-new-privileges:true\"]\n    pids_limit: 16\n"
            "    mem_limit: 64m\n    memswap_limit: 64m\n    cpus: 0.25\n    shm_size: 1m\n"
            "    ulimits:\n      nofile:\n        soft: 64\n        hard: 64\n"
            "    logging:\n      driver: none\n" + tty)


def settings_from(spec):
    return Settings(spec["context"], spec["endpoint"], spec["daemon_id"], spec["image_id"],
                    Path(spec["root"]), spec["case"], spec["client"])


def assert_census(daemon, baseline, own=()):
    current = daemon.census()
    current["container"] = sorted(set(current["container"]) - set(own))
    require(current == baseline, "FOREIGN_RESOURCES_CHANGED", "OBSERVATION", 3)


def assert_scoped_inventory(runtime, settings, own=()):
    value = runtime.inventory(settings)  # Original gate's classifier, unchanged.
    require(not value["qualified"] and not value["unknown"], "UNATTRIBUTED_RESOURCES",
            "OBSERVATION", 3)
    require(all(r["kind"] == "container" and r["id"] in own for r in value["ordinary"]),
            "UNEXPECTED_ORDINARY_RESOURCE", "OBSERVATION", 3)
    return value


def claim(spec, daemon, identifier, *, ready=False):
    """A returned cidfile or observed successful attach is required, not name matching."""
    require(bool(ID_RE.fullmatch(identifier)), "RESOURCE_ID_INVALID", "OWNERSHIP", 3)
    directory = Path(spec["directory"])
    proof = directory / "cid"
    from_cid = (spec["client"] == "docker" and proof.exists()
                and proof.read_text().strip() == identifier)
    require(from_cid or ready, "CREATION_RECEIPT_MISSING", "OWNERSHIP", 3)
    value = daemon.inspect(identifier)
    expected_resource(spec, value)
    receipt = {"id": identifier, "name": spec["name"], "nonce": spec["nonce"],
               "case": spec["case"], "image_id": spec["image_id"],
               "daemon_id": spec["daemon_id"], "created": value["created"]}
    try:
        exclusive(directory / "receipt.json", receipt)
    except FileExistsError:
        require(read_json(directory / "receipt.json") == receipt,
                "RECEIPT_CHANGED", "OWNERSHIP", 3)
    return receipt


def owned(spec, daemon):
    directory = Path(spec["directory"])
    if not (directory / "receipt.json").exists():
        require(spec["client"] == "docker" and (directory / "cid").exists(),
                "CREATION_RECEIPT_MISSING", "OWNERSHIP", 3)
        identifier = (directory / "cid").read_text().strip()
        return claim(spec, daemon, identifier)
    receipt = read_json(directory / "receipt.json")
    value = daemon.inspect(receipt["id"])
    require(expected_resource(spec, value) == receipt["id"]
            and value["created"] == receipt["created"]
            and receipt["daemon_id"] == spec["daemon_id"],
            "RECEIPT_CHANGED", "OWNERSHIP", 3)
    return receipt


def cleanup(spec, runtime):
    """No arbitrary mutation arguments: only stop/rm of a revalidated receipt."""
    if not spec["payload"]:
        return 0
    daemon = Daemon(settings_from(spec), runtime)
    daemon.identity()
    receipt_path = Path(spec["directory"]) / "receipt.json"
    if receipt_path.exists():
        prior = read_json(receipt_path)
        require(isinstance(prior.get("id"), str) and ID_RE.fullmatch(prior["id"])
                and prior.get("name") == spec["name"] and prior.get("nonce") == spec["nonce"]
                and prior.get("case") == spec["case"] and prior.get("image_id") == spec["image_id"]
                and prior.get("daemon_id") == spec["daemon_id"],
                "RECEIPT_CHANGED", "OWNERSHIP", 3)
        census = daemon.census()
        if prior["id"] not in census["container"]:
            require(census == spec["baseline"], "FOREIGN_RESOURCES_CHANGED", "OBSERVATION", 3)
            assert_scoped_inventory(runtime, daemon.settings)
            exclusive(Path(spec["directory"]) / ("removed-" + secrets.token_hex(4) + ".json"),
                      {"id": prior["id"], "observed_absent": True, "already_absent": True})
            return 0
    receipt = owned(spec, daemon)
    assert_scoped_inventory(runtime, daemon.settings, [receipt["id"]])
    assert_census(daemon, spec["baseline"], [receipt["id"]])
    value = daemon.inspect(receipt["id"])
    if value["status"] not in {"exited", "dead"}:
        daemon.identity()
        owned(spec, daemon)
        daemon.query(["container", "stop", "--timeout", "5", receipt["id"]],
                     fds=runtime.inherited_fds())
    deadline = time.monotonic() + 10
    while daemon.inspect(receipt["id"])["status"] not in {"exited", "dead"}:
        require(time.monotonic() < deadline, "CONTAINER_STOP_TIMEOUT", "STOP", 3)
        time.sleep(0.02)
    daemon.identity()
    owned(spec, daemon)
    assert_census(daemon, spec["baseline"], [receipt["id"]])
    daemon.query(["container", "rm", receipt["id"]], fds=runtime.inherited_fds())
    assert_census(daemon, spec["baseline"])
    assert_scoped_inventory(runtime, daemon.settings)
    exclusive(Path(spec["directory"]) / ("removed-" + secrets.token_hex(4) + ".json"),
              {"id": receipt["id"], "observed_absent": True})
    return 0


def guard_creation(spec, runtime):
    settings = settings_from(spec)
    authorization(spec["authorization"], settings)  # Expiry checked at the operation boundary.
    daemon = Daemon(settings, runtime)
    daemon.identity()
    names = daemon.query(["ps", "-a", "--no-trunc", "--filter", "name=^/" + spec["name"] + "$",
                          "--format", "{{.ID}}"])
    require(not names.strip(), "NAME_COLLISION")
    assert_census(daemon, spec["baseline"])
    assert_scoped_inventory(runtime, settings)
    require(not (Path(spec["directory"]) / "cid").exists(), "CIDFILE_COLLISION")
    if spec["client"] == "compose":
        config = json.loads(daemon.query(["compose", "--project-name", PROJECT, "--file",
                                          str(Path(spec["directory"]) / "compose.yml"),
                                          "config", "--format", "json"]))
        require(config.get("name") == PROJECT and set(config.get("services", {})) == {"probe"},
                "COMPOSE_CONFIG_REJECTED")
        service = config["services"]["probe"]
        require(service.get("image") == spec["image_id"] and service.get("pull_policy") == "never"
                and service.get("network_mode") == "none" and service.get("read_only") is True
                and service.get("user") == "65534:65534"
                and not any(service.get(k) for k in ("build", "volumes", "ports", "devices",
                                                     "privileged", "cap_add", "environment", "env_file"))
                and not config.get("volumes") and not config.get("networks"),
                "COMPOSE_CONFIG_REJECTED")
    return 0


def helper_entry(spec_path, runtime, action):
    """Called by fixed generated Bash, not an operational CLI command executor."""
    try:
        spec = read_json(spec_path)
        require(action in {"guard", "cleanup"}, "ACTION_INVALID", "USAGE", 64)
        return guard_creation(spec, runtime) if action == "guard" else cleanup(spec, runtime)
    except Rejected as exc:
        print(exc.diagnostic(), file=sys.stderr)
        return exc.code
    except Exception:
        print("operational-gate-probe: HELPER_FAILED phase=RECOVERY", file=sys.stderr)
        return 3


def shell_line(args):
    return shlex.join([str(v) for v in args])


def prepare_body(spec, runtime, role, *, baseline=False):
    directory = Path(spec["directory"])
    fixture = directory / ("baseline-fixture" if baseline else "fixture")
    target = fixture / ("backend/scripts/run-tests.sh" if role == "runner"
                        else "backend/docker/safe-compose-down.sh")
    target.parent.mkdir(parents=True, mode=0o700, exist_ok=True)
    gate = lambda args: shell_line(runtime.gate_command(args))
    helper = lambda action: shell_line(runtime.controller_command(
        "sys=__import__('sys'); sys.exit(m['helper_entry']("
        + repr(str(directory / "spec.json")) + "," + runtime.expression(baseline=baseline)
        + "," + repr(action) + "))"))
    # All substituted words are generated paths/constants. No user-supplied shell code.
    verify = ":" if baseline else gate(["verify", role]) + " >/dev/null"
    phase = ":" if baseline else gate(["phase", "RUNNING" if role == "runner" else "CLEANING"])
    finish = ":" if baseline else (gate(["finish"]) + ' "$r" "$c" || g=$?')
    # One cleaner per trial. Body owns normal cleanup; recovery may take over
    # only if no body attempt exists AND the owner and inherited OFD have gone.
    clean = ":" if spec["retain"] or not spec["payload"] else (
        'printf "%s\\n" body > ' + shlex.quote(str(directory / "body-cleanup.started"))
        + "\n" + helper("cleanup") + ' || c=$?\n'
        + 'printf "%s\\n" "$c" > ' + shlex.quote(str(directory / "body-cleanup.result")))
    client = shell_line(launch_argv(spec, runtime))
    pid_file = shlex.quote(str(directory / "client.pid"))
    launch = ("/usr/bin/bash -c " + shlex.quote(
        'set -C; printf "%s\\n" "$$" > "$1"; shift; exec "$@"')
        + " probe " + pid_file + " " + client)
    workload = launch if spec["payload"] else ":"
    hold = ('printf "%s\\n" READY > ' + shlex.quote(str(directory / "body.ready")) + "\n"
            'IFS= read -r -t 25 release < ' + shlex.quote(str(directory / "release"))) if spec["hold"] else ":"
    script = ("#!/usr/bin/bash\nset -euo pipefail\n" + verify + "\n"
              "close_case() {\n local r=$? c=0 g=0\n trap - EXIT\n"
              + clean + " || c=$?\n" + finish + "\n"
              ' if [[ "$r" -eq 0 && "$c" -ne 0 ]]; then r=1; fi\n'
              ' if [[ "$r" -eq 0 && "$g" -ne 0 ]]; then r=$g; fi\n'
              ' exit "$r"\n}\ntrap close_case EXIT\n'
              "trap 'exit 130' INT\ntrap 'exit 143' TERM\ntrap 'exit 129' HUP\n"
              + phase + "\n" + hold + "\n")
    if spec["payload"]:
        script += helper("guard") + "\n"
    if spec["payload"]:
        script += ("set +e\n" + workload + "\nr=$?\n"
                   'printf "%s\\n" "$r" > ' + shlex.quote(str(directory / "client.exit"))
                   + '\nexit "$r"\n')
    else:
        script += workload + "\n"
    exclusive(target, script, text=True)
    return fixture


def baseline_command(runtime, fixture, settings):
    home = (f"Path({runtime.fixture_home!r})" if runtime.fixture_home
            else "g['effective_home']()")
    script = str(fixture / "backend/scripts/run-tests.sh")
    code = ("import os,runpy; from pathlib import Path; "
            f"g=runpy.run_path({str(GATE)!r},run_name='original_gate'); "
            f"c=g['Control']({home}); c.open_lock(); c.acquire(); "
            "os.set_inheritable(c.lock,True); env=dict(os.environ); "
            # Baseline uses genuine Control/OFD, without a fabricated session capability.
            "env[g['FD_ENV']]=str(c.lock); env.pop(g['SESSION_ENV'],None); "
            f"os.execve('/usr/bin/bash',['bash',{script!r}],env)")
    return [*PYTHON, "-c", code]


class Child:
    def __init__(self, command, env, *, terminal=False):
        self.terminal = terminal
        self.buffer = b""
        self.returncode = None
        self.closed = False
        self.terminal_restored = None
        self.terminal_unchanged = None
        if terminal:
            self.fd, slave = pty.openpty()
            self.saved_terminal = termios.tcgetattr(slave)  # Before child can change it.
            self.pid = os.fork()
            if self.pid == 0:
                try:
                    os.close(self.fd)
                    os.setsid()
                    fcntl.ioctl(slave, termios.TIOCSCTTY, 0)
                    os.tcsetpgrp(slave, os.getpgrp())
                    for fd in (0, 1, 2):
                        os.dup2(slave, fd)
                    if slave > 2:
                        os.close(slave)
                    os.execve(command[0], command, env)
                except BaseException:
                    os._exit(127)
            os.close(slave)
            self.process = None
        else:
            self.process = subprocess.Popen(command, env=env, stdout=subprocess.PIPE,
                                            stderr=subprocess.STDOUT, start_new_session=True)
            self.pid, self.fd = self.process.pid, self.process.stdout.fileno()

    def poll(self):
        if self.process is not None:
            self.returncode = self.process.poll()
        elif self.returncode is None:
            pid, status = os.waitpid(self.pid, os.WNOHANG)
            if pid:
                self.returncode = os.waitstatus_to_exitcode(status)
        return self.returncode

    def pump(self, timeout=0.02):
        if select.select([self.fd], [], [], timeout)[0]:
            try:
                data = os.read(self.fd, 4096)
            except OSError:
                data = b""
            self.buffer = (self.buffer + data)[-32768:]

    def until(self, predicate, *, seconds=10, category="BARRIER_TIMEOUT"):
        deadline = time.monotonic() + seconds
        while not predicate():
            self.pump()
            require(time.monotonic() < deadline, category, "SCENARIO", 1)
            require(self.poll() is None or predicate(), "CLIENT_ENDED_BEFORE_BARRIER", "SCENARIO", 1)

    def wait(self, seconds=45):
        deadline = time.monotonic() + seconds
        while self.poll() is None:
            self.pump()
            require(time.monotonic() < deadline, "CLIENT_TIMEOUT", "SCENARIO", 1)
        if not self.closed:
            self.pump(0)
        return self.returncode

    def close(self):
        if self.closed:
            return
        if self.terminal:
            try:
                self.terminal_unchanged = termios.tcgetattr(self.fd) == self.saved_terminal
                termios.tcsetattr(self.fd, termios.TCSANOW, self.saved_terminal)
                self.terminal_restored = termios.tcgetattr(self.fd) == self.saved_terminal
            except termios.error:
                self.terminal_restored = False
            os.close(self.fd)
        elif self.process is not None:
            self.process.stdout.close()
        self.closed = True


class Probe:
    def __init__(self, settings, approval, *, runtime=None):
        self.settings = settings
        self.runtime = runtime or Runtime()
        self.runtime.validate_environment()
        self.approval = authorization(approval, settings)
        self.daemon = Daemon(settings, self.runtime)
        self.journal = None
        self.specs, self.children, self.process_receipts = [], [], []
        self.session = None
        self.owned_sessions = {}
        self.recovering = False
        self.deferred_signals = []

    def interruption(self, number, frame):
        if self.recovering:
            self.deferred_signals.append(number)
            return  # Do not let a second Ctrl-C erase the recovery receipt.
        fail("CONTROLLER_INTERRUPTED", "CONTROL", 128 + number)

    def record(self, event, **data):
        if self.journal is not None:
            self.journal.record(event, **data)

    def inspect(self):
        result = self.runtime.invoke_gate(self.settings, ["inspect"])
        if result["code"]:
            fail(result["category"], result["phase"], result["code"], result.get("pending", ()))
        self.record("gate_inspect", observation=result["value"])
        return result["value"]

    def preflight(self):
        self.settings.validate()
        authorization(self.approval, self.settings)
        require(digest(GATE) == GATE_SHA256, "GATE_SOURCE_CHANGED")
        require(hasattr(os, "pidfd_open") and hasattr(signal, "pidfd_send_signal"),
                "PIDFD_UNAVAILABLE")
        for path in ("/usr/bin/bash", "/usr/bin/python3", self.runtime.docker):
            require(os.access(path, os.X_OK), "TOOL_UNAVAILABLE")
        engine = self.daemon.identity()
        self.runtime.subreaper()
        state = self.inspect()
        require(state["assessment"] in {"IDLE", "UNINITIALIZED"}
                and not state["lock_retained"] and not state["supervisor_exists"]
                and not state["atomic_pending"] and state["holder_attribution_complete"],
                "GATE_NOT_IDLE")
        require(not any(state[k] for k in ("ordinary_resources", "qualified_resources",
                                         "unattributed_resources")), "NAMESPACE_NOT_EMPTY")
        require(not any(self.runtime.inventory(self.settings).values()), "NAMESPACE_NOT_EMPTY")
        baseline = self.daemon.census()
        proof = image_proof(self.daemon, self.approval["image_files"])
        proc = {"required": False, "complete": "NOT_REQUIRED"}
        if self.settings.case in PROC_CASES:
            try:
                proc = self.runtime.proc_capability(self.settings.root)
            except Rejected:
                self.record("proc_preflight_rejected", observation=self.runtime.proc_observation)
                raise
        self.record("proc_preflight", case=self.settings.case, observation=proc)
        # Only the no-container smoke is a candidate for later authorization.
        # The fixture API exercises all contracts, but cannot grant an op GO.
        if self.runtime.fixture_home is None:
            operational_case(self.settings.case, self.settings.client)
        self.record("preflight", baseline=baseline, image=proof,
                    engine=engine,
                    compose_version=(self.daemon.query(["compose", "version", "--short"]).strip()
                                     if self.settings.client == "compose" else "NOT_EXERCISED"),
                    boundary=self.approval["boundary"],
                    boundary_evidence_sha256=self.approval["boundary_evidence_sha256"],
                    boundary_is_external_attestation=True)
        return baseline

    def prepare(self, baseline, *, payload=True, hold=False, retain=False, baseline_trial=False):
        directory = self.journal.path / ("trial-" + secrets.token_hex(8))
        directory.mkdir(mode=0o700)
        nonce = secrets.token_hex(16)
        spec = {"context": self.settings.context, "endpoint": self.settings.endpoint,
                "daemon_id": self.settings.daemon_id, "image_id": self.settings.image_id,
                "root": str(self.settings.root), "case": self.settings.case,
                "client": self.settings.client, "baseline": baseline,
                "nonce": nonce, "name": f"{PROJECT}-o1-{nonce}-{self.settings.case}",
                "created_utc": dt.datetime.now(dt.timezone.utc).isoformat(),
                "directory": str(directory), "payload": payload, "hold": hold,
                "retain": retain, "baseline_trial": baseline_trial, "authorization": self.approval}
        exclusive(directory / "spec.json", spec)
        if self.settings.client == "compose":
            exclusive(directory / "compose.yml", compose_text(spec), text=True)
        if hold:
            os.mkfifo(directory / "release", 0o600)
        self.specs.append(spec)
        self.record("trial_prepared", name=spec["name"], nonce=nonce, payload=payload,
                    retain=retain, baseline_trial=baseline_trial)
        return spec

    def spawn(self, spec, *, role="runner", terminal=False, baseline=False):
        fixture = prepare_body(spec, self.runtime, role, baseline=baseline)
        trace = Path(spec["directory"]) / ("launch-" + secrets.token_hex(4) + ".txt")
        exclusive(trace, "", text=True)
        command = (baseline_command(self.runtime, fixture, self.settings) if baseline
                   else self.runtime.gate_command(["enter", role, "--"], fixture=fixture, audit=trace))
        child = Child(command, self.runtime.environment(self.settings), terminal=terminal)
        self.children.append(child)
        identity = self.runtime.identity(child.pid)
        child.receipt, child.role = identity, role
        if identity:
            self.process_receipts.append(identity)
        self.record("supervisor_started", identity=identity, role=role, baseline=baseline)
        return child, trace

    def capture_session(self, child):
        """Never turn an unowned snapshot into authority to recover a session."""
        receipt = getattr(child, "receipt", None)
        require(child in self.children and isinstance(receipt, dict)
                and set(receipt) == {"pid", "start", "boot"}
                and type(receipt["pid"]) is int and receipt["pid"] == child.pid
                and type(receipt["start"]) is int and receipt["start"] > 0
                and isinstance(receipt["boot"], str)
                and re.fullmatch(r"[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}", receipt["boot"])
                and child.poll() is None
                and self.runtime.identity(child.pid) == receipt,
                "SESSION_OWNERSHIP_UNVERIFIED", "RECOVERY", 3)
        state = self.inspect()["persistent"]
        require(isinstance(state, dict) and state.get("owner") == receipt
                and state.get("project") == PROJECT and state.get("mode") == child.role
                and state.get("status") in {"ACQUIRED", "RUNNING", "CLEANING"}
                and isinstance(state.get("session"), str)
                and re.fullmatch(r"[0-9a-f]{32}", state["session"])
                and child.poll() is None and self.runtime.identity(child.pid) == receipt,
                "SESSION_OWNERSHIP_UNVERIFIED", "RECOVERY", 3)
        expected = {key: state[key] for key in ("session", "owner", "mode", "project")}
        self.owned_sessions[state["session"]] = expected
        self.session = state["session"]
        self.record("session_attested", expected=expected)
        return state

    def ready(self, spec, child):
        child.until(lambda: b"O1_READY" in child.buffer)
        directory = Path(spec["directory"])
        child.until(lambda: (directory / "client.pid").exists())
        client = self.runtime.identity(int((directory / "client.pid").read_text()))
        require(client is not None, "CLIENT_IDENTITY_UNAVAILABLE", "SCENARIO", 1)
        self.process_receipts.append(client)
        self.record("client_started", identity=client)
        # A cidfile is a direct creation receipt. Compose instead requires the
        # successful attached workload marker plus exact creation/identity checks.
        if spec["client"] == "docker":
            identifier = (directory / "cid").read_text().strip()
        else:
            raw = self.daemon.query(["ps", "-a", "--no-trunc", "--filter",
                                     "name=^/" + spec["name"] + "$", "--format", "{{.ID}}"])
            require(len(raw.splitlines()) == 1, "CREATION_RECEIPT_MISSING", "OWNERSHIP", 3)
            identifier = raw.strip()
        receipt = claim(spec, self.daemon, identifier, ready=True)
        self.record("resource_created", receipt=receipt)
        assert_census(self.daemon, spec["baseline"], [receipt["id"]])
        state = self.inspect()
        if not spec.get("baseline_trial"):
            self.capture_session(child)
        return receipt, client

    def contender(self, baseline, expected=75, role="runner"):
        spec = self.prepare(baseline, payload=False)
        child, trace = self.spawn(spec, role=role)
        actual = child.wait(10)
        self.record("contender_exit", code=actual, expected=expected, role=role,
                    launches=trace.read_text().splitlines())
        require(actual == expected, "CONTENDER_CODE_MISMATCH", "SCENARIO", 1)
        if expected == 75:
            require(not trace.read_bytes(), "BUSY_CONTENDER_LAUNCHED_PROCESS", "SCENARIO", 1)
            require(b"test-stack-gate: LOCK_BUSY phase=ADMISSION" in child.buffer,
                    "CONTENDER_REASON_MISMATCH", "SCENARIO", 1)
        elif expected == 76:
            require(b"test-stack-gate: RECOVERY_REQUIRED phase=ADMISSION" in child.buffer,
                    "CONTENDER_REASON_MISMATCH", "SCENARIO", 1)

    def observe_inheritance(self, child, client):
        state = self.inspect()
        require(state["lock_retained"] and state["holder_attribution_complete"],
                "HOLDER_OBSERVATION_INCOMPLETE", "SCENARIO", 1)
        holders = state["holders"]
        require(any(h["pid"] == client["pid"] and h["start"] == client["start"]
                    for h in holders), "CLIENT_FD_NOT_OBSERVED", "SCENARIO", 1)
        observed = []
        for holder in holders:
            if holder["pid"] == child.pid:
                continue
            comm = Path(f"/proc/{holder['pid']}/comm").read_text().strip()
            if comm in {"docker", "docker-compose"}:
                receipt = {k: holder[k] for k in ("pid", "start", "boot")}
                self.process_receipts.append(receipt)
                observed.append({"identity": receipt, "comm": comm})
        require(observed, "DOCKER_FD_NOT_OBSERVED", "SCENARIO", 1)
        if self.settings.client == "compose":
            require(any(h["comm"] == "docker-compose" for h in observed),
                    "COMPOSE_FD_NOT_OBSERVED", "SCENARIO", 1)
        self.record("inheritance", clients=observed, buildx="NOT_EXERCISED",
                    credential_helpers="NOT_EXERCISED")
        return [v["identity"] for v in observed]

    def reconcile(self, *, expected=0, category=None):
        proof = self.owned_sessions.get(self.session)
        require(proof is not None and proof["session"] == self.session,
                "RECOVERY_SESSION_UNKNOWN", "RECOVERY", 3)
        self.daemon.identity()
        result = self.runtime.invoke_gate(self.settings,
            ["reconcile", "--expected", json.dumps(proof, sort_keys=True)])
        try:
            self.record("reconcile", operation="reconcile --expected",
                        expected_session=proof["session"],
                        outcome="REJECTED" if result["code"] else "RECONCILED", **result)
        except OSError as journal_error:
            # The gate result is already known. Do not lose its rejection to
            # an audit IO failure, or report successful recovery without audit.
            fail(result["category"] or "JOURNAL_WRITE_FAILED", result["phase"] or "CONTROL",
                 result["code"] or 3, result.get("pending", ()),
                 context={"operation": "reconcile --expected", "expected_session": proof["session"],
                          "gate_result": {key: result[key] for key in ("code", "category", "phase")},
                          "journal_error": type(journal_error).__name__})
        if result.get("pending") or (expected == 0 and result["code"]):
            fail(result["category"], result["phase"], result["code"], result.get("pending", ()))
        phase = "ADMISSION" if expected == 75 else "RECONCILE" if expected == 76 else None
        require(result["code"] == expected and result["category"] == category
                and result["phase"] == phase,
                "RECONCILE_RESULT_MISMATCH", "SCENARIO", 1)
        return result

    def observer_cleanup(self, spec):
        directory = Path(spec["directory"])
        marker = directory / "observer-cleanup.started"
        if marker.exists():
            assert_census(self.daemon, spec["baseline"])
            assert_scoped_inventory(self.runtime, self.settings)
            return  # Only observe; do not retry an uncertain mutation.
        exclusive(marker, {"owner": "observer"})
        cleanup(spec, self.runtime)

    def recover(self):
        """Exception path is restrictive too; no adoption of unknown Compose leftovers."""
        for child in self.children:
            identity = next((p for p in self.process_receipts if p["pid"] == child.pid), None)
            if child.poll() is None and identity and self.runtime.identity(child.pid) == identity:
                self.runtime.signal(identity, signal.SIGTERM)
        # Body cleanup runs under the inherited gate capability. NEVER race it.
        for child in self.children:
            child.wait(40)
        pending = [receipt for child in self.children
                   for receipt in pending_body_output(child.buffer)]
        if pending:
            fail("AUXILIARY_SURVIVED", "OBSERVATION", 76, pending)
        state = self.inspect()
        require(not state["lock_retained"] and not state["supervisor_exists"],
                "CLIENT_OR_OWNER_REMAINS", "RECOVERY", 3)
        for spec in self.specs:
            if not spec["payload"]:
                continue
            directory = Path(spec["directory"])
            if list(directory.glob("removed-*.json")):
                continue
            if (directory / "body-cleanup.started").exists():
                # A failed/partial attempt is not permission for another cleaner.
                # Read-only absence verification may establish safe reconciliation
                # while the original client/cleanup failure remains an error.
                assert_census(self.daemon, spec["baseline"])
                assert_scoped_inventory(self.runtime, self.settings)
                self.record("body_cleanup_not_retried", trial=directory.name,
                            result=(directory / "body-cleanup.result").read_text().strip()
                            if (directory / "body-cleanup.result").exists() else "UNKNOWN")
                continue
            if (directory / "receipt.json").exists() or (directory / "cid").exists():
                self.observer_cleanup(spec)
            else:
                require(not any(self.runtime.inventory(self.settings).values()),
                        "UNRECEIPTED_RESOURCE_REMAINS", "RECOVERY", 3)
        state = self.inspect()
        require(not state["lock_retained"] and not state["supervisor_exists"],
                "CLIENT_OR_OWNER_REMAINS", "RECOVERY", 3)
        if state["persistent"] and state["persistent"]["status"] not in {"IDLE", "COMPLETED"}:
            require(self.session is not None and state["persistent"]["session"] == self.session,
                    "RECOVERY_SESSION_UNKNOWN", "RECOVERY", 3)
            self.reconcile()

    def execute(self):
        self.settings.validate()
        self.journal = Journal(self.settings.root)
        self.record("scenario_start", case=self.settings.case, contract=SCENARIOS[self.settings.case],
                    source_hashes={"gate": digest(GATE), "controller": digest(HERE)},
                    environment={"kernel": os.uname().release, "uid": os.geteuid(),
                                 "python": sys.version.split()[0],
                                 "pid_namespace": os.readlink("/proc/self/ns/pid")},
                    synthetic=self.runtime.fixture_home is not None)
        previous = {s: signal.getsignal(s) for s in (signal.SIGINT, signal.SIGTERM)}
        for s in previous:
            signal.signal(s, self.interruption)
        try:
            baseline = self.preflight()  # Never a cached GO from another invocation.
        except Rejected as exc:
            self.record("preflight_aborted", code=exc.code, category=exc.category, phase=exc.phase)
            for s, handler in previous.items():
                signal.signal(s, handler)
            raise
        except BaseException:
            for s, handler in previous.items():
                signal.signal(s, handler)
            raise
        try:
            self.run_case(baseline)
            state = self.inspect()
            require(not state["lock_retained"] and not state["supervisor_exists"]
                    and state["assessment"] == "IDLE", "FINAL_GATE_NOT_IDLE", "SCENARIO", 1)
            assert_scoped_inventory(self.runtime, self.settings)
            assert_census(self.daemon, baseline)
            self.record("scenario_end", result="PASS_SYNTHETIC" if self.runtime.fixture_home else "PASS",
                        code=0)
            return 0
        except BaseException as exc:
            self.record("scenario_failure", code=exc.code if isinstance(exc, Rejected) else None,
                        category=exc.category if isinstance(exc, Rejected) else "INTERRUPTED_OR_INTERNAL",
                        phase=exc.phase if isinstance(exc, Rejected) else "CONTROL",
                        pending_processes=getattr(exc, "pending", []))
            try:
                self.recovering = True
                self.recover()
                self.record("scenario_error", recovery="OBSERVED_SAFE", deferred_signals=self.deferred_signals)
            except BaseException as recovery_error:
                pending = getattr(exc, "pending", []) + getattr(recovery_error, "pending", [])
                cause = {"code": getattr(recovery_error, "code", None),
                         "category": getattr(recovery_error, "category", "INTERRUPTED_OR_INTERNAL"),
                         "phase": getattr(recovery_error, "phase", "CONTROL")}
                context = {"recovery_error": cause,
                           "recovery_diagnostic": getattr(recovery_error, "context", {})}
                try:
                    self.record("scenario_error", recovery="PENDING", deferred_signals=self.deferred_signals,
                                pending_processes=pending, **context)
                except OSError as journal_error:
                    context["journal_error"] = type(journal_error).__name__
                fail("RECOVERY_PENDING", "RECOVERY", 3, pending, context)
            raise
        finally:
            self.recovering = False
            for s, handler in previous.items():
                signal.signal(s, handler)
            for child in self.children:
                if child.poll() is not None:
                    child.close()
            for spec in self.specs:
                path = Path(spec["directory"]) / "client.exit"
                if path.exists():
                    value = path.read_text().strip()
                    self.record("client_exit", trial=Path(spec["directory"]).name,
                                observed=True, code=int(value) if re.fullmatch(r"\d{1,3}", value) else None)
                elif spec["payload"]:
                    self.record("client_exit", trial=Path(spec["directory"]).name,
                                observed=False, code=None)


    def run_case(self, baseline):
        case = self.settings.case
        if case == "exclusion":
            spec = self.prepare(baseline, payload=False, hold=True)
            release = os.open(Path(spec["directory"]) / "release", os.O_RDWR | os.O_NONBLOCK)
            try:
                child, _ = self.spawn(spec)
                child.until(lambda: (Path(spec["directory"]) / "body.ready").exists())
                before = self.capture_session(child)
                self.contender(baseline)
                self.contender(baseline, role="helper")
                require(self.inspect()["persistent"] == before, "BUSY_STATE_CHANGED", "SCENARIO", 1)
                os.write(release, b"release\n")
                require(child.wait() == 0, "OWNER_EXIT_MISMATCH", "SCENARIO", 1)
            finally:
                os.close(release)
            self.contender(baseline, expected=0)
            self.contender(baseline, expected=0, role="helper")
            return
        if case == "tty":
            for is_baseline in (True, False):
                spec = self.prepare(baseline, baseline_trial=is_baseline)
                spec["baseline_trial"] = is_baseline
                child, _ = self.spawn(spec, terminal=True, baseline=is_baseline)
                self.ready(spec, child)
                os.write(child.fd, b"o1\n")
                child.until(lambda: b"O1_INPUT" in child.buffer)
                os.write(child.fd, b"\x03")
                result = child.wait()
                child.close()
                self.record("tty_exit", baseline=is_baseline, code=result,
                            termios_unchanged_before_restore=child.terminal_unchanged,
                            termios_restored=child.terminal_restored)
                require(child.terminal_restored, "TERMINAL_NOT_RESTORED", "SCENARIO", 1)
                require(child.terminal_unchanged, "TERMINAL_CHANGED_BY_CLIENT", "SCENARIO", 1)
                require(result == 130, "TTY_EXIT_MISMATCH", "SCENARIO", 1)
            persistent = self.inspect()["persistent"]
            require(persistent["status"] == "COMPLETED" and persistent["result"] == 130
                    and persistent["reason"] == "INTERRUPTED", "TTY_STATE_MISMATCH", "SCENARIO", 1)
            return
        spec = self.prepare(baseline, retain=case == "survivors")
        child, _ = self.spawn(spec)
        receipt, client = self.ready(spec, child)
        if case in {"inheritance", "supervisor-kill", "recovery"}:
            clients = self.observe_inheritance(child, client)
            self.contender(baseline)
        if case in {"supervisor-kill", "recovery"}:
            if case == "recovery":
                before = self.runtime.fingerprint()
                self.inspect()
                require(self.runtime.fingerprint() == before,
                        "INSPECT_MUTATED_STATE", "SCENARIO", 1)
                self.record("inspect_fingerprint", before=before, after=self.runtime.fingerprint())
                self.reconcile(expected=75, category="LOCK_BUSY")
                require(self.runtime.fingerprint() == before,
                        "INSPECT_MUTATED_STATE", "SCENARIO", 1)
            owner = self.runtime.identity(child.pid)
            require(owner is not None, "OWNER_LOST_EARLY", "SCENARIO", 1)
            self.runtime.signal(owner, signal.SIGKILL)
            require(child.wait(5) == -9, "KILL_EXIT_MISMATCH", "SCENARIO", 1)
            state = self.inspect()
            require(state["lock_retained"] and not state["supervisor_exists"],
                    "CLIENT_DID_NOT_RETAIN_LOCK", "SCENARIO", 1)
            self.contender(baseline)
            for process in clients:
                if self.runtime.identity(process["pid"]) == process:
                    self.runtime.signal(process, signal.SIGKILL)
            deadline = time.monotonic() + 5
            while self.inspect()["lock_retained"]:
                require(time.monotonic() < deadline, "CLIENT_LOCK_REMAINS", "SCENARIO", 1)
                time.sleep(0.02)
            self.contender(baseline, expected=76)
            require(self.inspect()["persistent"]["status"] == "ORPHANED",
                    "ORPHAN_NOT_RECORDED", "SCENARIO", 1)
            require(self.daemon.inspect(receipt["id"])["status"] == "running",
                    "CONTAINER_DID_NOT_SURVIVE", "SCENARIO", 1)
            self.reconcile(expected=76, category="ORDINARY_RESOURCES_ACTIVE")
            self.observer_cleanup(spec)
            self.reconcile()
        elif case == "survivors":
            require(child.wait() == 76, "SURVIVOR_EXIT_MISMATCH", "SCENARIO", 1)
            state = self.inspect()["persistent"]
            require(state["status"] == "INCOMPLETE" and state["reason"] == "RESOURCES_REMAIN"
                    and state["result"] == 0 and state["cleanup"] == 0,
                    "SURVIVOR_STATE_MISMATCH", "SCENARIO", 1)
            self.record("deliberate_cleanup_omission", supplied_cleanup=0,
                        real_helper_tested=False, container=self.daemon.inspect(receipt["id"])["status"])
            self.observer_cleanup(spec)
            self.reconcile()
        else:
            require(child.wait() == 0, "CLIENT_EXIT_MISMATCH", "SCENARIO", 1)


def operational_case(case, client):
    require(case == "exclusion" and client == "docker",
            "SCENARIO_NOT_QUALIFIED")


def repository_policy(snapshot, expected_head):
    require(snapshot["branch"] == "develop" and snapshot["head"] == expected_head,
            "REPOSITORY_IDENTITY_MISMATCH")
    require(not snapshot["status"], "REPOSITORY_NOT_READY")


def repository_snapshot():
    """Operational CLI boundary. Fixture API tests do not impersonate a Git checkout."""
    env = {"PATH": "/usr/bin:/bin", "HOME": os.environ.get("HOME", ""),
           "GIT_OPTIONAL_LOCKS": "0", "GIT_CONFIG_NOSYSTEM": "1", "GIT_CONFIG_GLOBAL": "/dev/null"}
    def query(args):
        p = bounded_run(["/usr/bin/git", "-c", "core.fsmonitor=false", "-c",
                            "core.untrackedCache=false", "-C", str(REPOSITORY), *args], env=env,
                           capture_output=True, timeout=5)
        require(p.returncode == 0, "REPOSITORY_NOT_READY")
        return p.stdout.decode().strip()
    return {"branch": query(["branch", "--show-current"]),
            "head": query(["rev-parse", "HEAD"]),
            "status": query(["status", "--porcelain=v1", "--untracked-files=all"])}


def repository_preflight(expected_head):
    repository_policy(repository_snapshot(), expected_head)


class Parser(argparse.ArgumentParser):
    def error(self, message):
        fail("ARGUMENTS_INVALID", "USAGE", 64)


def main(argv=None):
    try:
        parser = Parser(description=__doc__)
        action = parser.add_mutually_exclusive_group(required=True)
        action.add_argument("--describe", action="store_true")
        action.add_argument("--preflight-only", action="store_true")
        action.add_argument("--execute", action="store_true")
        parser.add_argument("--case")
        parser.add_argument("--client", default="docker")
        parser.add_argument("--expected-context")
        parser.add_argument("--endpoint")
        parser.add_argument("--expected-daemon-id")
        parser.add_argument("--image-id")
        parser.add_argument("--root", type=Path)
        parser.add_argument("--authorization", type=Path)
        args = parser.parse_args(argv)
        if args.case is not None:
            require(args.case in SCENARIOS, "SCENARIO_UNKNOWN", "USAGE", 64)
        if args.describe:
            print(json.dumps({"scenarios": SCENARIOS, "docker": "NOT_RUN",
                              "gate_guarantees": ["flock", "OFD", "state", "inventory", "reconcile"],
                              "controller_guarantees": ["recipe", "receipts", "deadlines", "assertions"]},
                             sort_keys=True))
            return 0
        require(all(v is not None for v in (args.case, args.expected_context, args.endpoint,
                args.expected_daemon_id, args.image_id, args.root, args.authorization)),
                "ARGUMENTS_MISSING", "USAGE", 64)
        require("GALOTXAS_TEST_STACK_FD" not in os.environ
                and "GALOTXAS_TEST_STACK_SESSION" not in os.environ,
                "INHERITED_CAPABILITY_FORBIDDEN", "USAGE", 78)
        operational_namespace()  # Before any daemon/state operation or artifact creation.
        settings = Settings(args.expected_context, args.endpoint, args.expected_daemon_id,
                            args.image_id, args.root, args.case, args.client)
        settings.validate()
        auth_stat = args.authorization.lstat()
        private_directory(args.authorization.parent)
        require(stat.S_ISREG(auth_stat.st_mode) and auth_stat.st_uid == os.geteuid()
                and stat.S_IMODE(auth_stat.st_mode) == 0o600, "AUTH_FILE_UNSAFE")
        approved = authorization(read_json(args.authorization), settings)
        repository_preflight(approved["repository_head"])
        probe = Probe(settings, approved)
        if args.preflight_only:
            probe.journal = Journal(settings.root)
            probe.preflight()
            probe.record("preflight_end", result="READY_SNAPSHOT_ONLY")
            return 0
        return probe.execute()
    except Rejected as exc:
        print(exc.diagnostic(), file=sys.stderr)
        evidence = {}
        if exc.pending:
            evidence["pending_processes"] = exc.pending
        if exc.context:
            evidence["diagnostic_context"] = exc.context
        if evidence:
            print(json.dumps(evidence, sort_keys=True), flush=True)
        return exc.code
    except KeyboardInterrupt:
        print("operational-gate-probe: INTERRUPTED phase=CONTROL", file=sys.stderr)
        return 130
    except Exception:
        print("operational-gate-probe: OBSERVATION_OR_ARTIFACT_FAILED phase=CONTROL", file=sys.stderr)
        return 3


if __name__ == "__main__":
    sys.exit(main())
