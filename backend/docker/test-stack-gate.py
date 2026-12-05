#!/usr/bin/python3
"""Cooperative, local test-stack control. Invoke with /usr/bin/python3 -I -B.

The admitted Bash process replaces this process (same PID and foreground group).
Its descendants, including Docker clients, inherit the locked open description.
No qualified launcher, destructive recovery or alternate CLI lock path exists.
"""

import sys

if not sys.flags.isolated or not sys.dont_write_bytecode:
    print("test-stack-gate: PYTHON_ISOLATION_REQUIRED phase=STARTUP", file=sys.stderr)
    sys.exit(78)

import fcntl
import json
import os
import pwd
import re
import signal
import stat
import subprocess
import uuid
from pathlib import Path


FD_ENV = "GALOTXAS_TEST_STACK_FD"
SESSION_ENV = "GALOTXAS_TEST_STACK_SESSION"
PROJECT = "galotxas-test"
STATES = {"IDLE", "ACQUIRED", "RUNNING", "CLEANING", "COMPLETED",
          "INCOMPLETE", "ORPHANED", "ERROR"}
ACTIVE = {"ACQUIRED", "RUNNING", "CLEANING"}
TERMINAL = {"IDLE", "COMPLETED"}
FIELDS = {"schema", "status", "mode", "project", "session", "owner",
          "result", "cleanup", "reason", "sequence"}
REASONS = {"NONE", "ADMITTED", "EXECUTION", "CLEANUP", "FINISHED",
           "INTERRUPTED", "CLEANUP_FAILED", "RESOURCES_REMAIN",
           "OWNER_LOST", "RECONCILED", "OBSERVATION_FAILED"}


class Rejected(Exception):
    def __init__(self, code, category, phase, pending=()):
        self.code, self.category, self.phase = code, category, phase
        self.pending = list(pending)


def reject(code, category, phase):
    raise Rejected(code, category, phase)


def identity(pid):
    """No cmdline or environment reads; PID generation includes boot identity."""
    try:
        value = Path(f"/proc/{pid}/stat").read_text()
        rest = value[value.rindex(")") + 2:].split()
        if rest[0] == "Z":
            return None
        return {"pid": pid, "start": int(rest[19]),
                "boot": Path("/proc/sys/kernel/random/boot_id").read_text().strip()}
    except (FileNotFoundError, ProcessLookupError):
        return None


def alive(owner):
    return owner is not None and identity(owner["pid"]) == owner


# Keep unreaped auxiliaries, their pipes and pidfds reachable until process exit.
# No timeout, exception or finalizer in this module calls Popen.kill().
PENDING_CHILDREN = []


def pending_receipts():
    result = []
    for process, receipt, fd, reason in PENDING_CHILDREN:
        result.append({"pid": process.pid, "identity": receipt, "reason": reason})
        result.extend(getattr(process, "reported_pending", []))
    return result


def emit_pending(exc):
    if exc.pending:
        print(json.dumps({"pending_processes": exc.pending}, sort_keys=True), flush=True)


def bounded_run(command, *, timeout, term_timeout=2, capture_output=False, check=False, **kwargs):
    """Bounded communication; TERM only, pinned to our own direct child's generation.

    A survivor retains its inherited OFDs. Report it and stop; never claim that
    timeout or the direct parent's exit proves all descendants have terminated.
    """
    if PENDING_CHILDREN:
        raise Rejected(76, "AUXILIARY_PENDING", "OBSERVATION", pending_receipts())
    if capture_output:
        kwargs.update(stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    process = subprocess.Popen(command, **kwargs)
    receipt, fd, retained = None, None, False

    def retain(reason, partial=None):
        nonlocal retained
        retained = True
        # A gate child can exit after reporting a surviving query whose copies
        # of stdout/stderr keep communicate() open. Preserve that report too;
        # these reported identities are evidence, never authority to signal.
        process.reported_pending = []
        output = getattr(partial, "output", None)
        if output:
            try:
                value = json.loads(output)
                if (isinstance(value, dict) and set(value) == {"pending_processes"}
                        and isinstance(value["pending_processes"], list)
                        and all(isinstance(p, dict) and set(p) == {"pid", "identity", "reason"}
                                for p in value["pending_processes"])):
                    process.reported_pending = value["pending_processes"]
            except (ValueError, UnicodeError):
                pass
        PENDING_CHILDREN.append((process, receipt, fd, reason))
        raise Rejected(76, reason, "OBSERVATION", pending_receipts())

    try:
        try:
            try:
                receipt = identity(process.pid)
                if receipt is not None:
                    fd = os.pidfd_open(process.pid)
                    if identity(process.pid) != receipt:
                        os.close(fd)
                        fd = None
            except ProcessLookupError:
                pass
            except OSError:
                # Normal completion is safe; on failure, no unproved signal.
                receipt = None
            stdout, stderr = process.communicate(timeout=timeout)
        except BaseException:
            try:
                running = process.poll() is None
                verified = (not running or (receipt is not None and fd is not None
                                           and identity(process.pid) == receipt))
            except BaseException:
                retain("AUXILIARY_IDENTITY_UNVERIFIED")
            if running:
                if not verified:
                    retain("AUXILIARY_IDENTITY_UNVERIFIED")
                try:
                    signal.pidfd_send_signal(fd, signal.SIGTERM)
                except ProcessLookupError:
                    pass
                except BaseException:
                    retain("AUXILIARY_SIGNAL_FAILED")
            try:
                process.communicate(timeout=term_timeout)
            except BaseException as partial:
                # This also covers inherited output pipes held by a descendant
                # after the direct child has exited. No descendant is adopted.
                retain("AUXILIARY_SURVIVED", partial)
            raise
        result = subprocess.CompletedProcess(command, process.returncode, stdout, stderr)
        if check:
            result.check_returncode()
        return result
    finally:
        if not retained:
            if fd is not None:
                os.close(fd)
            for stream in (process.stdin, process.stdout, process.stderr):
                if stream is not None:
                    stream.close()


def effective_home():
    expected = pwd.getpwuid(os.geteuid()).pw_dir
    supplied = os.environ.get("HOME")
    if (not supplied or not os.path.isabs(supplied) or supplied != expected
            or os.path.normpath(supplied) != supplied):
        reject(73, "HOME_INVALID", "PATH")
    return Path(expected)


def local_filesystem(path):
    best = (0, None)
    for line in Path("/proc/self/mountinfo").read_text().splitlines():
        left, right = line.split(" - ", 1)
        mount = left.split()[4]
        for encoded, decoded in (("\\040", " "), ("\\011", "\t"),
                                 ("\\012", "\n"), ("\\134", "\\")):
            mount = mount.replace(encoded, decoded)
        if str(path) == mount or str(path).startswith(mount.rstrip("/") + "/"):
            if len(mount) > best[0]:
                best = (len(mount), right.split()[0])
    return best[1] in {"ext2", "ext3", "ext4", "xfs", "btrfs", "tmpfs", "overlay"}


def checked_file(fd):
    s = os.fstat(fd)
    if (not stat.S_ISREG(s.st_mode) or s.st_nlink != 1
            or s.st_uid != os.geteuid() or stat.S_IMODE(s.st_mode) != 0o600):
        reject(73, "FILE_UNSAFE", "PATH")
    return s


def owns_description(fd, expected, owner_pid=None):
    """Observe the kernel's OFD-specific record; NEVER flock the supplied FD."""
    try:
        s = checked_file(fd)
        if (s.st_dev, s.st_ino) != (expected.st_dev, expected.st_ino):
            return False
        for line in Path(f"/proc/self/fdinfo/{fd}").read_text().splitlines():
            m = re.fullmatch(
                r"lock:\s+\d+: FLOCK\s+ADVISORY\s+WRITE\s+(-?\d+) "
                r"([0-9a-f]+):([0-9a-f]+):(\d+) 0 EOF", line)
            if m and (int(m[2], 16), int(m[3], 16), int(m[4])) == (
                    os.major(s.st_dev), os.minor(s.st_dev), s.st_ino) and (
                    owner_pid is None or int(m[1]) == owner_pid):
                return True
        return False
    except (OSError, ValueError):
        return False


class Control:
    """All production paths use effective_home(); home injection is test API only."""

    def __init__(self, home, create=False):
        self.directory = None
        self.lock = None
        self.home = Path(home)
        if not self.home.is_absolute() or str(self.home) != os.path.normpath(self.home):
            reject(73, "HOME_INVALID", "PATH")
        fd = os.open("/", os.O_RDONLY | os.O_DIRECTORY)
        root_uid = os.fstat(fd).st_uid  # also supports a mapped, read-only root
        parts = [*self.home.parts[1:], ".local", "state", "galotxas-test-stack-control"]
        home_index = len(self.home.parts) - 2
        try:
            for index, name in enumerate(parts):
                try:
                    child = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW,
                                    dir_fd=fd)
                except FileNotFoundError:
                    if not create or index <= home_index:
                        raise
                    try:
                        os.mkdir(name, 0o700, dir_fd=fd)
                        os.fsync(fd)
                    except FileExistsError:
                        pass
                    child = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW,
                                    dir_fd=fd)
                s = os.fstat(child)
                expected_owners = {os.geteuid()} if index >= home_index else {root_uid, os.geteuid()}
                if s.st_uid not in expected_owners or s.st_mode & 0o022:
                    os.close(child)
                    reject(73, "DIRECTORY_UNSAFE", "PATH")
                if index == len(parts) - 1 and stat.S_IMODE(s.st_mode) != 0o700:
                    os.close(child)
                    reject(73, "DIRECTORY_UNSAFE", "PATH")
                os.close(fd)
                fd = child
            self.directory = fd
            if not local_filesystem(self.home / ".local/state/galotxas-test-stack-control"):
                self.directory = None
                reject(73, "FILESYSTEM_UNSUPPORTED", "PATH")
        except BaseException:
            os.close(fd)
            raise

    def close(self):
        for fd in (self.lock, self.directory):
            if fd is not None:
                os.close(fd)
        self.lock = self.directory = None

    def open_lock(self, create=False):
        flags = os.O_RDWR | os.O_NOFOLLOW | os.O_NONBLOCK
        if create:
            try:
                self.lock = os.open("stack.lock", flags | os.O_CREAT | os.O_EXCL,
                                    0o600, dir_fd=self.directory)
                os.fsync(self.directory)
            except FileExistsError:
                self.lock = os.open("stack.lock", flags, dir_fd=self.directory)
        else:
            self.lock = os.open("stack.lock", flags, dir_fd=self.directory)
        checked_file(self.lock)

    def stable(self, fd):
        s = checked_file(fd)
        p = os.stat("stack.lock", dir_fd=self.directory, follow_symlinks=False)
        if (s.st_dev, s.st_ino) != (p.st_dev, p.st_ino):
            reject(73, "LOCK_REPLACED", "PATH")
        return p

    def acquire(self):
        try:
            fcntl.flock(self.lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            reject(75, "LOCK_BUSY", "ADMISSION")
        self.stable(self.lock)  # required AFTER acquisition
        if not owns_description(self.lock, os.fstat(self.lock)):
            reject(78, "FDINFO_UNSUPPORTED", "ADMISSION")

    def pending(self):
        try:
            s = os.stat("state.json.next", dir_fd=self.directory, follow_symlinks=False)
        except FileNotFoundError:
            return False
        if (not stat.S_ISREG(s.st_mode) or s.st_uid != os.geteuid()
                or s.st_nlink != 1 or stat.S_IMODE(s.st_mode) != 0o600):
            reject(73, "FILE_UNSAFE", "STATE")
        return True

    def read(self, name="state.json"):
        try:
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK,
                         dir_fd=self.directory)
        except FileNotFoundError:
            return None
        try:
            s = checked_file(fd)
            if s.st_size > 8192:
                reject(78, "STATE_INVALID", "STATE")
            raw = os.read(fd, 8193)
            value = json.loads(raw, object_pairs_hook=unique_object)
            validate_state(value)
            return value
        except (ValueError, UnicodeError, KeyError, TypeError):
            reject(78, "STATE_INVALID", "STATE")
        finally:
            os.close(fd)

    def write(self, value):
        validate_state(value)
        if not owns_description(self.lock, self.stable(self.lock)):
            reject(78, "CAPABILITY_INVALID", "STATE")
        self.read()  # do not replace an incompatible current file
        fd = os.open("state.json.next", os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                     0o600, dir_fd=self.directory)
        try:
            data = (json.dumps(value, sort_keys=True) + "\n").encode()
            with os.fdopen(fd, "wb", closefd=False) as stream:
                stream.write(data)
                stream.flush()
                os.fsync(fd)
        finally:
            os.close(fd)
        os.replace("state.json.next", "state.json", src_dir_fd=self.directory,
                   dst_dir_fd=self.directory)
        os.fsync(self.directory)


def unique_object(pairs):
    value = {}
    for key, item in pairs:
        if key in value:
            raise ValueError("duplicate key")
        value[key] = item
    return value


def validate_state(s):
    try:
        assert isinstance(s, dict) and set(s) == FIELDS
        assert type(s["schema"]) is int and s["schema"] == 1
        assert s["status"] in STATES and s["mode"] in {"runner", "helper", "qualified"}
        assert isinstance(s["project"], str)
        assert (s["project"] == PROJECT if s["mode"] != "qualified"
                else re.fullmatch(r"galotxas-a0r-[0-9a-f]{32}", s["project"]))
        assert isinstance(s["session"], str) and re.fullmatch(r"[0-9a-f]{32}", s["session"])
        assert type(s["sequence"]) is int and s["sequence"] >= 0
        assert s["reason"] in REASONS
        assert all(s[k] is None or (type(s[k]) is int and 0 <= s[k] <= 255)
                   for k in ("result", "cleanup"))
        owner = s["owner"]
        if owner is not None:
            assert isinstance(owner, dict) and set(owner) == {"pid", "start", "boot"}
            assert type(owner["pid"]) is int and owner["pid"] > 0
            assert type(owner["start"]) is int and owner["start"] > 0
            assert isinstance(owner["boot"], str) and re.fullmatch(
                r"[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}", owner["boot"])
        assert s["status"] not in ACTIVE or owner is not None
    except (AssertionError, KeyError, TypeError):
        reject(78, "STATE_INVALID", "STATE")


def initial(mode="runner"):
    return {"schema": 1, "status": "IDLE", "mode": mode, "project": PROJECT,
            "session": uuid.uuid4().hex, "owner": None, "result": None,
            "cleanup": None, "reason": "NONE", "sequence": 0}


def change(control, state, status, reason, **updates):
    value = dict(state, status=status, reason=reason, sequence=state["sequence"] + 1,
                 **updates)
    control.write(value)
    return value


def inventory(fd=None):
    """Read only projections: no inspect of env, credentials, logs or cmdline."""
    collected = {"ordinary": [], "qualified": [], "unknown": []}
    formats = {
        "container": ('ps', '-a', '--no-trunc', '--format',
                      '{"id":"{{.ID}}","name":"{{.Names}}",'
                      '"project":"{{.Label "com.docker.compose.project"}}",'
                      '"status":"{{.State}}"}'),
        "network": ('network', 'ls', '--no-trunc', '--format',
                    '{"id":"{{.ID}}","name":"{{.Name}}",'
                    '"project":"{{.Label "com.docker.compose.project"}}","status":""}'),
        "volume": ('volume', 'ls', '--format',
                   '{"id":"{{.Name}}","name":"{{.Name}}",'
                   '"project":"{{.Label "com.docker.compose.project"}}","status":""}'),
    }
    for kind, args in formats.items():
        client_env = dict(os.environ)
        if fd is None:
            client_env.pop(FD_ENV, None)
        else:
            client_env[FD_ENV] = str(fd)
        try:
            p = bounded_run(["docker", *args], stdout=subprocess.PIPE,
                               stderr=subprocess.DEVNULL, stdin=subprocess.DEVNULL,
                               pass_fds=(() if fd is None else (fd,)), timeout=20,
                               check=False, env=client_env)
        except (OSError, subprocess.TimeoutExpired):
            reject(76, "OBSERVATION_UNAVAILABLE", "OBSERVATION")
        if p.returncode != 0 or len(p.stdout) > 4_000_000:
            reject(76, "OBSERVATION_UNAVAILABLE", "OBSERVATION")
        try:
            for line in p.stdout.splitlines():
                r = json.loads(line, object_pairs_hook=unique_object)
                if set(r) != {"id", "name", "project", "status"} or not all(
                        isinstance(v, str) for v in r.values()):
                    raise ValueError()
                project, name = r["project"], r["name"]
                ordinary = project == PROJECT
                qualified = project.startswith("galotxas-a0r-")
                suspicious = (name.startswith((PROJECT + "-", PROJECT + "_", "galotxas-a0r-"))
                              or project.startswith(PROJECT))
                if not (ordinary or qualified or suspicious):
                    continue
                if not re.fullmatch(r"[a-zA-Z0-9_.-]+", name):
                    raise ValueError()
                if kind != "volume" and not re.fullmatch(r"[0-9a-f]{64}", r["id"]):
                    raise ValueError()
                if kind == "container" and r["status"] not in {
                        "created", "running", "paused", "restarting", "removing", "exited", "dead"}:
                    raise ValueError()
                target = "ordinary" if ordinary else "qualified" if qualified else "unknown"
                if ordinary and not name.startswith((PROJECT + "-", PROJECT + "_")):
                    target = "unknown"
                collected[target].append(dict(r, kind=kind))
        except (ValueError, TypeError, KeyError):
            reject(76, "ATTRIBUTION_UNKNOWN", "OBSERVATION")
    return collected


def resource_risk(resources):
    if resources["unknown"]:
        return "ATTRIBUTION_UNKNOWN"
    if resources["qualified"]:
        return "QUALIFIED_RECOVERY_REQUIRED"
    if any(r["kind"] == "container" and r["status"] not in {"exited", "dead"}
           for r in resources["ordinary"]):
        return "ORDINARY_RESOURCES_ACTIVE"
    return None


def verify(control, role=None):
    try:
        raw = os.environ[FD_ENV]
        if not raw.isdecimal():
            raise ValueError()
        fd = int(raw)
        expected = control.stable(fd)
        if not owns_description(fd, expected):
            raise ValueError()
        state = control.read()
        if (state is None or state["session"] != os.environ.get(SESSION_ENV)
                or state["status"] not in ACTIVE or not alive(state["owner"])
                or state["mode"] == "qualified" or control.pending()):
            raise ValueError()
        if not owns_description(fd, expected, state["owner"]["pid"]):
            raise ValueError()
        owner = state["owner"] == identity(os.getppid())
        if role == "runner" and (not owner or state["mode"] != "runner"):
            raise ValueError()
        control.lock = os.dup(fd)  # same OFD, never flock()/LOCK_UN here
        return state, owner
    except (OSError, KeyError, ValueError):
        reject(78, "CAPABILITY_INVALID", "CAPABILITY")


def holders(expected):
    """Technical process identities only. fdinfo is authoritative, comm is a hint."""
    found = []
    complete = True
    for entry in Path("/proc").iterdir():
        if not entry.name.isdecimal():
            continue
        try:
            if entry.stat().st_uid != os.geteuid():
                continue
            for info in (entry / "fdinfo").iterdir():
                try:
                    s = (entry / "fd" / info.name).stat()
                    if (s.st_dev, s.st_ino) != (expected.st_dev, expected.st_ino):
                        continue
                    if "FLOCK  ADVISORY  WRITE" not in info.read_text():
                        continue
                    ident = identity(int(entry.name))
                    if ident is not None:
                        comm = (entry / "comm").read_text().strip()
                        found.append(dict(ident, docker_client=comm in {"docker", "docker-compose"}))
                    break
                except (FileNotFoundError, ProcessLookupError):
                    continue
        except (FileNotFoundError, ProcessLookupError):
            continue
        except PermissionError:
            complete = False
    return found, complete


def recovery_expectation(value):
    """A session and original owner attested by the launching controller."""
    if not isinstance(value, dict) or set(value) != {"session", "owner", "mode", "project"}:
        reject(78, "RECOVERY_EXPECTATION_INVALID", "RECONCILE")
    candidate = dict(schema=1, status="ACQUIRED", result=None, cleanup=None,
                     reason="ADMITTED", sequence=0, **value)
    validate_state(candidate)
    if value["mode"] not in {"runner", "helper"} or value["project"] != PROJECT:
        reject(78, "RECOVERY_EXPECTATION_INVALID", "RECONCILE")
    return value


def reconcile(control, observe, *, expected=None):
    if expected is not None:
        recovery_expectation(expected)
        if not owns_description(control.lock, control.stable(control.lock)):
            reject(78, "CAPABILITY_INVALID", "RECONCILE")
    state = control.read()
    pending = control.pending()
    candidate = None
    if expected is not None:
        if state is None:
            reject(76, "RECOVERY_STATE_MISSING", "RECONCILE")
        if any(state[key] != value for key, value in expected.items()):
            reject(76, "RECOVERY_SESSION_MISMATCH", "RECONCILE")
        if pending:
            candidate = control.read("state.json.next")
            if (candidate is None or any(candidate[key] != value for key, value in expected.items())
                    or candidate["sequence"] != state["sequence"] + 1):
                reject(76, "RECOVERY_TRANSIENT_MISMATCH", "RECONCILE")
    resources = observe(control.lock)
    risk = resource_risk(resources)
    if risk:
        reject(76, risk, "RECONCILE")
    if state is not None and (state["mode"] == "qualified" or alive(state["owner"])):
        reject(76, "OWNER_OR_QUALIFIED_PENDING", "RECONCILE")
    if expected is not None and any(resources.values()):
        reject(76, "RECOVERY_RESOURCES_REMAIN", "RECONCILE")
    if pending:
        # A partial uncommitted write can be discarded only with a valid ordinary
        # predecessor, no owner, and an empty, fully observed resource inventory.
        if any(resources.values()):
            reject(76, "ATOMIC_PENDING", "RECONCILE")
        if expected is None:
            try:
                candidate = control.read("state.json.next")
            except Rejected as exc:
                if exc.category != "STATE_INVALID" or state is None:
                    raise
                candidate = None
        if candidate and (candidate["mode"] == "qualified" or alive(candidate["owner"])):
            reject(76, "OWNER_OR_QUALIFIED_PENDING", "RECONCILE")
        state = state or candidate
        os.unlink("state.json.next", dir_fd=control.directory)
        os.fsync(control.directory)
    # Stopped ordinary resources remain untouched; normal guarded cleanup handles
    # them on the next admitted run. Qualified resources never take this route.
    change(control, state or initial(), "IDLE", "RECONCILED", owner=None,
           result=None, cleanup=None)


def inspect_state(control, observe):
    state = None if control is None else control.read()
    pending = False if control is None else control.pending()
    holding = []
    locked = False
    inspection_lock = False
    holders_complete = True
    if control is not None and control.lock is not None:
        expected = control.stable(control.lock)
        # This is a fresh, independent observation FD, NOT an inherited
        # capability. If free, retain it for a coherent read-only snapshot;
        # otherwise never wait. No state/file writes or LOCK_UN.
        try:
            fcntl.flock(control.lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            locked = True
        if locked:
            holding, holders_complete = holders(expected)
            os.close(control.lock)
            control.lock = None
        else:
            inspection_lock = True
            state = control.read()
            pending = control.pending()
    resources = observe(control.lock if inspection_lock else None)
    risk = resource_risk(resources)
    if state and state["mode"] == "qualified":
        risk = "QUALIFIED_RECOVERY_REQUIRED"
    if state and state["status"] not in TERMINAL and not locked:
        risk = risk or "RECOVERY_REQUIRED"
    if state and alive(state["owner"]) and not locked:
        risk = risk or "OWNER_ACTIVE_WITHOUT_LOCK"
    if pending:
        risk = risk or "ATOMIC_PENDING"
    return {"lock_retained": locked, "inspection_lock": inspection_lock, "holders": holding,
            "holder_attribution_complete": holders_complete,
            "supervisor_exists": bool(state and alive(state["owner"])),
            "docker_client_holders": sum(p["docker_client"] for p in holding),
            "persistent": state, "atomic_pending": pending,
            "ordinary_resources": len(resources["ordinary"]),
            "qualified_resources": len(resources["qualified"]),
            "unattributed_resources": len(resources["unknown"]),
            "resource_projects": sorted({
                r["project"] if re.fullmatch(r"galotxas-(?:test|a0r-[0-9a-f]{32})", r["project"])
                else "UNKNOWN" for group in resources.values() for r in group}),
            "assessment": risk or ("ACTIVE" if locked else "IDLE" if inspection_lock
                                   else "UNINITIALIZED")}


def main(argv=None, *, home=None, repository=None, observe=None):
    """The keyword injections are an in-process test seam, never CLI/env options."""
    args = list(sys.argv[1:] if argv is None else argv)
    repository = Path(repository or Path(__file__).resolve().parents[2])
    observe = observe or inventory
    control = None
    try:
        if not args:
            reject(64, "USAGE", "STARTUP")
        command = args.pop(0)
        if command not in {"enter", "verify", "phase", "finish", "inspect", "reconcile"}:
            reject(64, "USAGE", "STARTUP")
        expected = None
        if command == "reconcile" and args[:1] == ["--expected"]:
            if len(args) != 2 or len(args[1]) > 4096:
                reject(64, "USAGE", "STARTUP")
            try:
                expected = recovery_expectation(json.loads(args[1], object_pairs_hook=unique_object))
            except (ValueError, TypeError):
                reject(78, "RECOVERY_EXPECTATION_INVALID", "RECONCILE")
            args = []
        os.umask(0o077)
        try:
            control = Control(home if home is not None else effective_home(),
                              create=command == "enter" or (command == "reconcile" and expected is None))
        except FileNotFoundError:
            if expected is not None:
                reject(76, "RECOVERY_CONTROL_MISSING", "RECONCILE")
            if command != "inspect":
                raise
        if command == "inspect":
            if args:
                reject(64, "USAGE", "STARTUP")
            if control is not None:
                try:
                    control.open_lock()
                except FileNotFoundError:
                    pass
            print(json.dumps(inspect_state(control, observe), sort_keys=True))
            return 0
        if command in {"enter", "reconcile"}:
            try:
                control.open_lock(create=expected is None)
            except FileNotFoundError:
                if expected is not None:
                    reject(76, "RECOVERY_CONTROL_MISSING", "RECONCILE")
                raise
            control.acquire()
        if command == "reconcile":
            if args:
                reject(64, "USAGE", "STARTUP")
            reconcile(control, observe, expected=expected)
            print("test-stack-gate: RECONCILED phase=RECONCILE")
            return 0
        if command == "enter":
            if len(args) < 2 or args[0] not in {"runner", "helper"} or args[1] != "--":
                reject(64, "USAGE", "STARTUP")
            mode = args[0]
            if control.pending():
                reject(76, "ATOMIC_PENDING", "ADMISSION")
            previous = control.read()
            if previous and (previous["status"] not in TERMINAL or alive(previous["owner"])
                             or previous["mode"] == "qualified"):
                if not alive(previous["owner"]) and previous["mode"] != "qualified":
                    change(control, previous, "ORPHANED", "OWNER_LOST")
                reject(76, "RECOVERY_REQUIRED", "ADMISSION")
            risk = resource_risk(observe(control.lock))
            if risk:
                reject(76, risk, "ADMISSION")
            state = initial(mode)
            change(control, state, "ACQUIRED", "ADMITTED", owner=identity(os.getpid()))
            os.set_inheritable(control.lock, True)
            env = dict(os.environ, **{FD_ENV: str(control.lock), SESSION_ENV: state["session"]})
            script = (repository / "backend/scripts/run-tests.sh" if mode == "runner"
                      else repository / "backend/docker/safe-compose-down.sh")
            # exec preserves PID/starttime, pgid, sid, stdio and terminal ownership.
            # CPython ignores these at startup. Unlike subprocess's default
            # restore_signals=True, execve does not restore them for Bash.
            for name in ("SIGPIPE", "SIGXFZ", "SIGXFSZ"):
                number = getattr(signal, name, None)
                if number is not None:
                    signal.signal(number, signal.SIG_DFL)
            os.execve("/usr/bin/bash", ["bash", str(script), *args[2:]], env)
        if command == "verify":
            if len(args) != 1 or args[0] not in {"runner", "helper"}:
                reject(64, "USAGE", "STARTUP")
            _, owner = verify(control, args[0])
            print("OWNER" if owner else "NESTED")
            return 0
        state, owner = verify(control)
        if command == "phase":
            if len(args) != 1 or args[0] not in {"RUNNING", "CLEANING"}:
                reject(64, "USAGE", "STARTUP")
            target = args[0]
            if target == "RUNNING" and (not owner or state["mode"] != "runner"):
                reject(78, "TRANSITION_INVALID", "STATE")
            change(control, state, target, "EXECUTION" if target == "RUNNING" else "CLEANUP")
            return 0
        if command == "finish":
            if not owner or len(args) != 2 or not all(re.fullmatch(r"\d{1,3}", a) for a in args):
                reject(78, "TRANSITION_INVALID", "STATE")
            result, cleanup = map(int, args)
            if max(result, cleanup) > 255:
                reject(64, "USAGE", "STARTUP")
            try:
                resources = observe(control.lock)
            except Rejected:
                change(control, state, "ERROR", "OBSERVATION_FAILED", result=result, cleanup=cleanup)
                raise
            remains = any(resources.values())
            # A process result (including interruption) is independent of
            # resource closure. Only cleanup + the observed inventory decide
            # whether the ordinary session is safe for the next admission.
            incomplete = cleanup != 0 or remains
            reason = ("CLEANUP_FAILED" if cleanup else "INTERRUPTED" if result in {129, 130, 143}
                      else "RESOURCES_REMAIN" if remains else "FINISHED")
            change(control, state, "INCOMPLETE" if incomplete else "COMPLETED", reason,
                   result=result, cleanup=cleanup)
            if remains:
                reject(76, "RECOVERY_REQUIRED", "FINISH")
            return 0
        reject(64, "USAGE", "STARTUP")
    except Rejected as exc:
        print(f"test-stack-gate: {exc.category} phase={exc.phase}", file=sys.stderr)
        emit_pending(exc)
        return exc.code
    except KeyboardInterrupt:
        print("test-stack-gate: INTERRUPTED phase=CONTROL", file=sys.stderr)
        return 130
    except (OSError, ValueError, UnicodeError, KeyError, TypeError):
        print("test-stack-gate: CONTROL_IO_ERROR phase=CONTROL", file=sys.stderr)
        return 73
    except Exception:
        print("test-stack-gate: INTERNAL_ERROR phase=CONTROL", file=sys.stderr)
        return 70
    finally:
        if control is not None:
            control.close()


if __name__ == "__main__":
    sys.exit(main())
