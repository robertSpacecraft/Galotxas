#!/usr/bin/python3
"""Closed B2 recipe. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.

No alternate daemon, work root, command or test selector is exposed. Fixture
seams are ordinary in-process Python calls; the CLI always uses the real gate.
"""
import sys

if not sys.flags.isolated or not sys.dont_write_bytecode:
    sys.exit(78)

import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import runpy
import stat
import subprocess
import time
import uuid
import xml.etree.ElementTree as ET

HERE = Path(os.path.abspath(__file__)).parent
ROOT = HERE.parent.parent
BASE = HERE / "docker-compose.test.yml"
OVERRIDE = HERE / "docker-compose.test-b2.yml"
GATE = HERE / "test-stack-gate.py"
GATE_SHA = "f1e722cd605a14138f14d8aa4b99ef759b64cdaeadf6d1364a4af7e11dcab2c2"
PROJECT = "galotxas-test"
LABEL = "org.galotxas.b2.session"
METHOD = "test_pure_cup_builder_deletes_have_exact_physical_counts"
TEST_CLASS = "Tests\\Feature\\CupProtectedMutationTest"
MODES = {"preflight", "first-case"}
SHORT_TIMEOUT = 70
# A cold Laravel bootstrap + Composer checks + migrate:fresh are not a short
# Docker query. Ten minutes is a bounded qualification budget, not a measured
# duration or permission to run any additional test.
APPLICATION_TIMEOUT = 600
CACHES = {"APP_" + name + "_CACHE": "/tmp/b2/" + name.lower() + ".php"
          for name in ("CONFIG", "ROUTES", "EVENTS", "SERVICES", "PACKAGES")}
ENVIRONMENT = dict(CACHES, APP_ENV="testing", APP_DEBUG="false",
    APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
    APP_URL="http://localhost", APP_MAINTENANCE_DRIVER="file",
    DB_CONNECTION="mariadb", DB_HOST="test-db", DB_PORT="3306",
    DB_DATABASE="galotxas_testing", DB_USERNAME="galotxas_test",
    DB_PASSWORD="galotxas_test", DB_URL="", DB_SOCKET="",
    LOG_CHANNEL="single", LOG_STACK="single", LOG_LEVEL="debug",
    LOG_DEPRECATIONS_CHANNEL="null", LOG_DEPRECATIONS_TRACE="false",
    FILESYSTEM_DISK="local", CACHE_STORE="array", SESSION_DRIVER="array",
    QUEUE_CONNECTION="sync", MAIL_MAILER="array", BROADCAST_CONNECTION="null",
    SPA_SESSION_AUTH_ENABLED="false", VIEW_COMPILED_PATH="/tmp/b2/views",
    COMPOSER_HOME="/tmp/b2/composer", COMPOSER_CACHE_DIR="/tmp/b2/composer-cache",
    PULSE_ENABLED="false", TELESCOPE_ENABLED="false", NIGHTWATCH_ENABLED="false")
DB_ENV = dict(MARIADB_DATABASE="galotxas_testing", MARIADB_USER="galotxas_test",
              MARIADB_PASSWORD="galotxas_test", MARIADB_ROOT_PASSWORD="root_test")


class Rejected(Exception):
    pass


class IntegrityUnknown(Rejected):
    """Exit 79 also blocks retirement if the durable diagnostic cannot be saved."""


def require(condition, category):
    if not condition:
        raise Rejected(category)


def digest(path):
    h = hashlib.sha256()
    with path.open("rb") as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            h.update(block)
    return h.hexdigest()


def encoded(value):
    return json.dumps(value, sort_keys=True, separators=(",", ":")).encode()


def json_read(data):
    def unique(pairs):
        result = {}
        for key, value in pairs:
            require(key not in result, "DUPLICATE_JSON_KEY")
            result[key] = value
        return result
    return json.loads(data, object_pairs_hook=unique)


def write_new(path, data):
    raw = data if isinstance(data, bytes) else encoded(data) + b"\n"
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    try:
        with os.fdopen(fd, "wb", closefd=False) as stream:
            stream.write(raw)
            stream.flush()
            os.fsync(fd)
    finally:
        os.close(fd)
    directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        os.fsync(directory)
    finally:
        os.close(directory)


def no_symlinks(path):
    require(path.is_absolute() and path == Path(os.path.normpath(path)), "PATH_NOT_CANONICAL")
    for item in [*reversed(path.parents), path]:
        require(not item.is_symlink(), "SYMLINK_REJECTED")


def private_directory(path):
    no_symlinks(path)
    s = path.stat()
    require(stat.S_ISDIR(s.st_mode) and s.st_uid == os.geteuid()
            and s.st_gid == os.getegid() and stat.S_IMODE(s.st_mode) == 0o700,
            "PRIVATE_DIRECTORY_REQUIRED")
    for parent in path.parents:
        s = parent.stat()
        require(s.st_uid in {0, os.geteuid()} and not s.st_mode & 0o022,
                "UNSAFE_PARENT")
    require(not path.is_relative_to(ROOT), "ARTIFACTS_INSIDE_REPOSITORY")


def private_file(path):
    no_symlinks(path)
    s = path.stat()
    require(stat.S_ISREG(s.st_mode) and s.st_nlink == 1 and s.st_uid == os.geteuid()
            and stat.S_IMODE(s.st_mode) == 0o600, "PRIVATE_FILE_REQUIRED")


def admission(environment):
    forbidden = [key for key in environment if key.startswith(("DOCKER_", "COMPOSE_", "BUILDKIT_", "GALOTXAS_B2_", "GIT_"))
                 or key in {"BACKEND_TEST_COMPOSE_PROJECT_NAME", "LARAVEL_STORAGE_PATH"}]
    require(not forbidden, "AMBIENT_OVERRIDE_REJECTED")
    require((os.geteuid(), os.getegid()) == (1000, 1000), "HOST_UID_GID_REJECTED")
    for path in (ROOT, HERE, BASE, OVERRIDE, GATE, HERE / "b2-test-host-preflight.py"):
        no_symlinks(path)
    require(digest(GATE) == GATE_SHA, "GATE_CHANGED")


def logs_mountpoint(path):
    no_symlinks(path)
    s = path.lstat()
    require(stat.S_ISDIR(s.st_mode) and s.st_uid == os.geteuid()
            and s.st_gid == os.getegid() and not s.st_mode & 0o022,
            "LOGS_MOUNTPOINT_UNSAFE")
    require(not any(path.iterdir()), "LOGS_MOUNTPOINT_NOT_EMPTY")


def local_filesystem(path):
    best = (0, None)
    for line in Path("/proc/self/mountinfo").read_text().splitlines():
        left, right = line.split(" - ", 1)
        mount = left.split()[4]
        for encoded, decoded in (("\\040", " "), ("\\011", "\t"), ("\\012", "\n"), ("\\134", "\\")):
            mount = mount.replace(encoded, decoded)
        if str(path) == mount or str(path).startswith(mount.rstrip("/") + "/"):
            if len(mount) > best[0]: best = (len(mount), right.split()[0])
    return best[1] in {"ext2", "ext3", "ext4", "xfs", "btrfs", "tmpfs", "overlay"}


def git_command(*args):
    return ["git", "--no-optional-locks", "-c", "core.fsmonitor=false",
            "-c", "core.untrackedCache=false", "-C", str(ROOT), *args]


def local_disposition(run):
    """Only for the runner's pre-mutation branch; no gate or Docker access."""
    home = pwd.getpwuid(os.geteuid()).pw_dir
    require(os.environ.get("HOME") == home, "HOME_INVALID")
    session = os.environ.get("GALOTXAS_TEST_STACK_SESSION", "")
    require(re.fullmatch(r"[0-9a-f]{32}", session), "SESSION_INVALID")
    parent = Path(home) / ".local/state/galotxas-b2-runs"
    private_directory(parent)
    path = parent / session
    require(run == str(path), "RUN_PATH_REJECTED")
    no_symlinks(path)
    if path.exists():
        private_directory(path)
        marker = path / "integrity-unknown.json"
        require(not marker.exists() and not marker.is_symlink(), "INTEGRITY_UNKNOWN")
        require(not list(path.glob("pending-*.json")), "AUXILIARY_UNCERTAIN")
        intent = path / "docker-mutation-intent.json"
        if intent.exists():
            private_file(intent)
            require(json_read(intent.read_bytes()) == {"session": session, "operation": "compose-create"}, "MUTATION_HISTORY_UNKNOWN")
            return 20  # Resources possible; terminal/census guard is still required.
        require(not intent.is_symlink() and not (path / "admitted.json").exists(), "MUTATION_HISTORY_UNKNOWN")
    return 10  # No Docker mutation attempted; original finish still observes.


def fixed_pair(project, base, override):
    require(project == PROJECT, "PROJECT_REJECTED")
    require((base, override) == (str(BASE), str(OVERRIDE)), "COMPOSE_PAIR_REJECTED")
    for path in (BASE, OVERRIDE):
        no_symlinks(path)
        require(path.resolve(strict=True) == path, "COMPOSE_PAIR_NOT_CANONICAL")


def validate_dependencies(lock, installed):
    require(isinstance(installed, dict) and installed.get("dev") is True,
            "DEV_DEPENDENCIES_REQUIRED")
    def identities(packages):
        result = {}
        for p in packages:
            name = p["name"]
            require(name not in result, "DUPLICATE_PACKAGE")
            result[name] = (p["version"], p.get("source", {}).get("reference"),
                            p.get("dist", {}).get("reference"))
        return result
    expected = identities(lock["packages"] + lock["packages-dev"])
    require(identities(installed["packages"]) == expected, "VENDOR_LOCK_MISMATCH")
    return expected


def validate_config(c, logs, session):
    require(set(c) <= {"name", "services", "networks", "volumes"}, "CONFIG_UNEXPECTED_TOP_LEVEL")
    require(c.get("name") == PROJECT and set(c.get("services", {})) == {"test", "test-db"}, "CONFIG_PROJECT_SERVICES")
    require(not c.get("volumes") and not c.get("configs") and not c.get("secrets"), "CONFIG_EXTERNAL_RESOURCES")
    require(set(c.get("networks", {})) == {"test"}, "CONFIG_NETWORKS")
    n = c["networks"]["test"]
    require(set(n) <= {"name", "driver", "internal", "labels"} and n.get("internal") is True
            and n.get("driver") == "bridge" and n.get("name") == PROJECT + "_test"
            and n.get("labels") == {LABEL: session}, "CONFIG_NETWORK_NOT_PRIVATE")
    app, db = c["services"]["test"], c["services"]["test-db"]
    app_keys = {"build", "working_dir", "volumes", "environment", "depends_on", "command", "networks",
                "user", "read_only", "entrypoint", "tmpfs", "labels", "ports"}
    db_keys = {"image", "environment", "tmpfs", "healthcheck", "networks", "labels", "ports", "volumes"}
    require(set(app) <= app_keys and set(db) <= db_keys, "CONFIG_UNEXPECTED_SERVICE_FIELD")
    for service in (app, db):
        require(set(service.get("networks", {})) == {"test"} and not service.get("ports")
                and service.get("labels") == {LABEL: session}, "CONFIG_SERVICE_TOPOLOGY")
    require(app.get("user") == "1000:1000" and app.get("read_only") is True
            and app.get("working_dir") == "/var/www", "CONFIG_APP_IDENTITY")
    require(app.get("entrypoint") == ["/bin/sh", "/var/www/docker/b2-test-container-preflight.sh"]
            and app.get("command") == [], "CONFIG_COMMAND")
    require(app.get("environment") == dict(ENVIRONMENT, GALOTXAS_TEST_STACK_SESSION=session), "CONFIG_APP_ENV")
    require(app.get("build") == {"context": str(ROOT / "backend"), "dockerfile": "docker/app/Dockerfile"}, "CONFIG_BUILD")
    depends = app.get("depends_on", {})
    require(set(depends) == {"test-db"} and depends["test-db"].get("condition") == "service_healthy"
            and set(depends["test-db"]) <= {"condition", "required"}, "CONFIG_DEPENDENCY")
    require(app.get("tmpfs") == ["/tmp:rw,noexec,nosuid,nodev,size=128m,mode=0700,uid=1000,gid=1000"], "CONFIG_SCRATCH")
    mounts = app.get("volumes", [])
    require(len(mounts) == 2, "CONFIG_BINDS_COUNT")
    expected = {"/var/www": (str(ROOT / "backend"), True), "/var/www/storage/logs": (str(logs), False)}
    seen = set()
    for m in mounts:
        target = m.get("target")
        require(target in expected and target not in seen, "CONFIG_BIND_TARGET")
        seen.add(target)
        source, ro = expected[target]
        require(set(m) <= {"type", "source", "target", "read_only", "bind"}
                and m.get("type") == "bind" and m.get("source") == source
                and m.get("read_only", False) is ro and m.get("bind") == {"create_host_path": False}, "CONFIG_BIND_UNSAFE")
    require(db.get("image") == "mariadb:11.4" and db.get("environment") == DB_ENV
            and db.get("tmpfs") == ["/var/lib/mysql"] and not db.get("volumes"), "CONFIG_DATABASE")
    require(db.get("healthcheck") == {"test": ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"],
            "interval": "2s", "timeout": "5s", "retries": 30}, "CONFIG_HEALTHCHECK")


def validate_junit(raw):
    root = ET.fromstring(raw)
    cases = list(root.iter("testcase"))
    require(len(cases) == 1 and cases[0].get("name") == METHOD
            and cases[0].get("classname") in {TEST_CLASS, TEST_CLASS.replace("\\", ".")}
            and cases[0].get("class", TEST_CLASS) == TEST_CLASS, "JUNIT_SELECTION_MISMATCH")
    require(not any(list(root.iter(tag)) for tag in ("failure", "error", "skipped")), "JUNIT_NOT_PASS")
    suites = list(root.iter("testsuite"))
    require(suites and all(s.get("tests") == "1" and all(s.get(k, "0") == "0"
            for k in ("failures", "errors", "skipped")) for s in suites), "JUNIT_COUNTS")


class LocalChecks:
    """Deterministic host checks. No gate import, control access or Docker."""
    def __init__(self):
        admission(os.environ)
        home = pwd.getpwuid(os.geteuid()).pw_dir
        require(os.environ.get("HOME") == home, "HOME_INVALID")
        self.parent = Path(home) / ".local/state/galotxas-b2-runs"
        self.check_directories()

    def check_directories(self):
        private_directory(self.parent)
        require(local_filesystem(self.parent), "NONLOCAL_ARTIFACTS")
        logs_mountpoint(ROOT / "backend/storage/logs")

    def call(self, args):
        require(args[:8] == git_command() and len(args) > 8, "LOCAL_COMMAND_NOT_GIT")
        # subprocess.run can kill on KeyboardInterrupt even without timeout.
        # No context manager, kill, signal or implicit recovery is used here.
        # A filesystem wait can be interrupted before any gate capability exists;
        # that interruption never attests termination of this read-only child.
        process = subprocess.Popen(args, stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE, stderr=subprocess.PIPE)
        try:
            stdout, _ = process.communicate()
        except BaseException:
            raise Rejected("LOCAL_GIT_INTERRUPTED_CHILD_NOT_ATTESTED") from None
        require(process.returncode == 0 and len(stdout) <= 8_000_000, "LOCAL_GIT_FAILED")
        return stdout

    def git(self, *args):
        return self.call(git_command(*args))

    def local_snapshot(self):
        self.check_directories()
        sources = self.sources()
        for name in (".env", ".env.testing", ".env.testing.encrypted"):
            path = ROOT / "backend" / name
            require(not path.exists() and not path.is_symlink(), "DOTENV_REJECTED")
        return {"sources": sources, "shared": self.shared(), "dependencies": self.dependencies(),
            "ignored_status": self.git("status", "--porcelain=v1", "--ignored").decode(),
            "head": self.git("rev-parse", "HEAD").decode().strip()}

    def sources(self):
        require(self.git("rev-parse", "--show-toplevel").decode().strip() == str(ROOT), "WORKTREE_ROOT")
        require(self.git("branch", "--show-current").decode().strip() == "feature/withdrawals-e6-cup-b2", "WORKTREE_BRANCH")
        require(not self.git("status", "--porcelain=v1", "--untracked-files=all"), "WORKTREE_DIRTY")
        paths = self.git("ls-files", "-z").decode().split("\0")
        files = {}
        for name in filter(None, paths):
            path = ROOT / name
            no_symlinks(path)
            files[name] = digest(path)
        return files


    def shared(self):
        files = {}
        for root in (ROOT / "backend/bootstrap/cache", ROOT / "backend/storage"):
            for path in sorted(root.rglob("*")):
                no_symlinks(path)
                if path.is_file():
                    s = path.stat()
                    files[str(path.relative_to(ROOT))] = [s.st_size, s.st_mtime_ns, s.st_uid, s.st_gid, digest(path)]
        path = ROOT / "backend/.phpunit.result.cache"
        if path.exists():
            no_symlinks(path)
            s = path.stat()
            files[str(path.relative_to(ROOT))] = [s.st_size, s.st_mtime_ns, s.st_uid, s.st_gid, digest(path)]
        return files


    def dependencies(self):
        vendor = ROOT / "backend/vendor"
        no_symlinks(vendor)
        require(vendor.is_dir(), "VENDOR_MISSING")
        for path in vendor.rglob("*"):
            require(not path.is_symlink(), "VENDOR_SYMLINK")
        installed = vendor / "composer/installed.json"
        packages = validate_dependencies(json_read((ROOT / "backend/composer.lock").read_bytes()), json_read(installed.read_bytes()))
        require((vendor / "autoload.php").is_file() and (vendor / "phpunit/phpunit/phpunit").is_file(), "AUTOLOAD_PHPUNIT_MISSING")
        return {"installed_sha": digest(installed), "packages": packages}


class Recipe(LocalChecks):
    def __init__(self):
        admission(os.environ)
        self.api = runpy.run_path(str(GATE), run_name="b2_original_gate")
        self.fd = int(os.environ["GALOTXAS_TEST_STACK_FD"])
        control = self.api["Control"](self.api["effective_home"]())
        try:
            self.state, _ = self.api["verify"](control, "helper")
            require(self.state["mode"] == "runner", "B2_REQUIRES_RUNNER_SESSION")
        finally:
            control.close()
        self.session = self.state["session"]
        LocalChecks.__init__(self)
        self.run = self.parent / self.session
        self.logs = self.run / "logs"
        self.manifest = None
        self.context = None
        self.auxiliary_uncertain = False
        self.application_uncertain = False

    def call(self, args, *, capture=True, receipt=None, timeout=SHORT_TIMEOUT, allow_failure=False):
        self.require_auxiliary_integrity()
        started = time.monotonic_ns()
        kwargs = dict(stdin=subprocess.DEVNULL, pass_fds=(self.fd,), timeout=timeout)
        if receipt is not None:
            out = os.open(self.run / (receipt + ".stdout"), os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            err = os.open(self.run / (receipt + ".stderr"), os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
            try:
                result = self.bounded(args, stdout=out, stderr=err, **kwargs)
            finally:
                os.close(out)
                os.close(err)
        else:
            result = self.bounded(args, capture_output=True, **kwargs)
        if self.run.is_dir():
            name = receipt or "query-" + uuid.uuid4().hex
            if receipt is not None:
                operation = receipt
            elif args[0] == "git":
                operation = "git-" + next((a for a in args if a in {"rev-parse", "branch", "status", "ls-files"}), "query")
            elif "compose" in args:
                operation = "compose-config"
            else:
                # Only a command kind, never raw arguments or environment.
                operation = next((kind for kind in ("context", "info", "image", "container", "network", "volume", "ps") if kind in args), "query")
            write_new(self.run / (name + ".json"), {"operation": operation,
                "code": result.returncode, "started_monotonic_ns": started, "finished_monotonic_ns": time.monotonic_ns()})
            if receipt is None:
                write_new(self.run / (name + ".stdout"), result.stdout)
                write_new(self.run / (name + ".stderr"), result.stderr)
        require(allow_failure or result.returncode == 0, "COMMAND_FAILED")
        if allow_failure:
            return result.returncode
        if capture and receipt is None:
            require(len(result.stdout) <= 8_000_000, "OBSERVATION_TOO_LARGE")
            return result.stdout

    def require_auxiliary_integrity(self):
        # Memory is authoritative even when no diagnostic could be persisted.
        # Once observed, uncertainty cannot be cleared by a later empty receipt.
        try:
            uncertain = (getattr(self, "auxiliary_uncertain", False)
                or bool(self.api["pending_receipts"]())
                or bool(list(self.run.glob("pending-*.json"))))
        except BaseException as exc:
            self.auxiliary_uncertain = True
            raise IntegrityUnknown("AUXILIARY_STATE_UNAVAILABLE") from exc
        if uncertain:
            self.auxiliary_uncertain = True
            raise IntegrityUnknown("AUXILIARY_UNCERTAIN")

    def require_application_exit(self, code):
        # 128 + signal is a convention, not proof of a signal. Reserve the
        # whole higher range conservatively, including in retained receipts.
        if type(code) is int and code > 128:
            # Application status alone does not imply a pending auxiliary.
            # Block retirement while retaining safe read-only log collection.
            self.application_uncertain = True
            raise IntegrityUnknown("APP_TERMINATION_UNCERTAIN")

    def require_retirement_integrity(self):
        self.require_auxiliary_integrity()
        if getattr(self, "application_uncertain", False):
            raise IntegrityUnknown("APP_TERMINATION_UNCERTAIN")

    def bounded(self, args, **kwargs):
        try:
            return self.api["bounded_run"](args, **kwargs)
        except BaseException as exc:
            self.auxiliary_uncertain = True
            try:
                if self.run.is_dir():
                    self.mark_unknown("AUXILIARY_UNCERTAIN")
                    write_new(self.run / ("pending-" + uuid.uuid4().hex + ".json"), {
                        "category": getattr(exc, "category", type(exc).__name__),
                        "pending_processes": self.api["pending_receipts"]()})
            except BaseException as diagnostic:
                raise IntegrityUnknown("AUXILIARY_UNCERTAIN_DIAGNOSTIC_FAILED") from diagnostic
            raise IntegrityUnknown("AUXILIARY_UNCERTAIN") from exc

    def mark_unknown(self, category):
        path = self.run / "integrity-unknown.json"
        if self.run.is_dir() and not path.exists():
            write_new(path, {"session": self.session, "category": category})

    def images(self):
        result = {}
        for service, reference in (("test-db", "mariadb:11.4"), ("test", PROJECT + "-test")):
            data = json_read(self.docker("image", "inspect", reference))
            require(len(data) == 1 and re.fullmatch(r"sha256:[0-9a-f]{64}", data[0]["Id"])
                    and data[0]["Os"] == "linux", "LOCAL_IMAGE_REQUIRED")
            result[service] = {"id": data[0]["Id"], "reference": reference}
        return result

    def docker(self, *args, receipt=None, timeout=SHORT_TIMEOUT, allow_failure=False):
        prefix = ["docker"] if self.context is None else ["docker", "--context", self.context]
        return self.call([*prefix, *args], receipt=receipt, timeout=timeout, allow_failure=allow_failure)

    def engine(self):
        current = self.call(["docker", "context", "show"]).decode().strip()
        require(re.fullmatch(r"[a-zA-Z0-9_.-]+", current), "CONTEXT_NAME")
        value = json_read(self.call(["docker", "context", "inspect", current]))
        require(len(value) == 1 and set(value[0]["Endpoints"]) == {"docker"}, "CONTEXT_AMBIGUOUS")
        endpoint = value[0]["Endpoints"]["docker"]
        require(endpoint["Host"].startswith("unix:///") and not endpoint.get("SkipTLSVerify"), "ENDPOINT_NOT_LOCAL")
        self.context = current
        info = json_read(self.docker("info", "--format", "{{json .}}"))
        require(info["OSType"] == "linux" and bool(info["ID"]), "ENGINE_IDENTITY")
        return {"context": current, "endpoint": endpoint["Host"], "daemon": info["ID"]}

    def compose(self, *args, receipt=None):
        return self.call(["/usr/bin/env", "GALOTXAS_B2_RUN_LOGS=" + str(self.logs),
            "docker", "--context", self.context, "compose", "--env-file", "/dev/null", "--project-name", PROJECT,
            "--project-directory", str(HERE), "--file", str(BASE), "--file", str(OVERRIDE), *args], receipt=receipt)

    def config(self):
        c = json_read(self.compose("config", "--format", "json"))
        validate_config(c, self.logs, self.session)
        if not (self.run / "resolved-config.json").exists():
            write_new(self.run / "resolved-config.json", c)
        return hashlib.sha256(encoded(c)).hexdigest()

    def global_ids(self):
        return {kind: sorted(self.docker(*args).decode().split()) for kind, args in {
            "containers": ("ps", "-aq", "--no-trunc"),
            "networks": ("network", "ls", "-q", "--no-trunc"),
            "volumes": ("volume", "ls", "-q")}.items()}

    def own(self):
        # Original gate's project/prefix attribution also detects qualified or
        # suspicious resources. No second interpretation of that namespace.
        require(self.call(["docker", "context", "show"]).decode().strip() == self.context, "ACTIVE_CONTEXT_CHANGED")
        resources = self.api["inventory"](self.fd)
        require(self.call(["docker", "context", "show"]).decode().strip() == self.context, "ACTIVE_CONTEXT_CHANGED")
        require(not resources["qualified"] and not resources["unknown"], "FOREIGN_NAMESPACE")
        return resources["ordinary"]




    def prepare(self):
        require(self.state["owner"]["pid"] == os.getppid(), "RUNNER_OWNER_REQUIRED")
        self.run.mkdir(mode=0o700)
        self.logs.mkdir(mode=0o700)
        for directory in (self.parent, self.run):
            fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
            try:
                os.fsync(fd)
            finally:
                os.close(fd)
        private_directory(self.run)
        private_directory(self.logs)
        write_new(self.logs / "nonce", (self.session + "\n").encode())
        snapshot = self.local_snapshot()
        engine = self.engine()
        require(not self.own(), "INITIAL_NAMESPACE_NOT_EMPTY")
        baseline = self.global_ids()
        self.manifest = dict(snapshot, schema=1, session=self.session, owner=self.state["owner"],
            engine=engine, baseline=baseline, images=self.images(), config_sha=self.config())
        write_new(self.run / "manifest.json", self.manifest)
        return self.run

    def load(self, run):
        require(run == str(self.run), "RUN_PATH_REJECTED")
        private_directory(self.run)
        private_directory(self.logs)
        private_file(self.run / "manifest.json")
        private_file(self.logs / "nonce")
        self.manifest = json_read((self.run / "manifest.json").read_bytes())
        require(self.manifest["schema"] == 1 and self.manifest["session"] == self.session
                and self.manifest["owner"] == self.state["owner"]
                and (self.logs / "nonce").read_text() == self.session + "\n", "SESSION_MISMATCH")
        require(not (self.run / "integrity-unknown.json").exists()
                and not (self.run / "integrity-unknown.json").is_symlink()
                and not list(self.run.glob("pending-*.json")), "INTEGRITY_UNKNOWN")
        require(self.engine() == self.manifest["engine"], "ENGINE_CHANGED")
        require(self.config() == self.manifest["config_sha"], "CONFIG_CHANGED")
        require(self.sources() == self.manifest["sources"] and self.shared() == self.manifest["shared"], "SHARED_TREE_CHANGED")
        require(self.git("rev-parse", "HEAD").decode().strip() == self.manifest["head"], "HEAD_CHANGED")
        # Compare JSON-normalized tuples as lists on both sides.
        require(encoded(self.dependencies()) == encoded(self.manifest["dependencies"]), "DEPENDENCIES_CHANGED")
        require(self.git("status", "--porcelain=v1", "--ignored").decode() == self.manifest["ignored_status"], "IGNORED_STATE_CHANGED")

    def inspect_resources(self, expected=None, db_started=False):
        resources = self.own()
        require(len(resources) == 3 and sorted(r["kind"] for r in resources) == ["container", "container", "network"], "RESOURCE_SET_MISMATCH")
        containers = json_read(self.docker("container", "inspect", *[r["id"] for r in resources if r["kind"] == "container"]))
        network = json_read(self.docker("network", "inspect", *[r["id"] for r in resources if r["kind"] == "network"]))[0]
        require(network["Internal"] is True and network["Driver"] == "bridge" and not network["EnableIPv6"]
                and network["Name"] == PROJECT + "_test" and network["Labels"].get(LABEL) == self.session
                and network["Labels"].get("com.docker.compose.project") == PROJECT
                and network["Labels"].get("com.docker.compose.network") == "test", "NETWORK_IDENTITY")
        result = {"network": {"id": network["Id"], "created": network["Created"]}, "containers": {}}
        require(len(containers) == 2, "CONTAINER_COUNT")
        for c in containers:
            labels = c["Config"]["Labels"]
            service = labels.get("com.docker.compose.service")
            require(service in {"test", "test-db"} and service not in result["containers"], "SERVICE_IDENTITY")
            require(labels.get(LABEL) == self.session and labels.get("com.docker.compose.project") == PROJECT
                    and labels.get("com.docker.compose.project.config_files") == str(BASE) + "," + str(OVERRIDE)
                    and labels.get("com.docker.compose.project.working_dir") == str(HERE)
                    and labels.get("com.docker.compose.oneoff") == "False"
                    and c["Name"] == "/" + PROJECT + "-" + service + "-1", "CONTAINER_IDENTITY")
            host = c["HostConfig"]
            require(not host.get("Privileged") and not host.get("PortBindings") and not host.get("PublishAllPorts")
                    and not host.get("VolumesFrom") and not host.get("Devices")
                    and host.get("PidMode", "") == "" and not host.get("ExtraHosts"), "CONTAINER_HOST_ACCESS")
            require(set(c["NetworkSettings"]["Networks"]) == {PROJECT + "_test"}, "CONTAINER_NETWORKS")
            attached = c["NetworkSettings"]["Networks"][PROJECT + "_test"]
            require(attached.get("NetworkID", "") in {"", network["Id"]}, "ATTACHED_NETWORK_ID")
            require(c["Image"] == self.manifest["images"][service]["id"], "IMAGE_CHANGED")
            mounts = {m["Destination"]: m for m in c["Mounts"]}
            require(len(mounts) == len(c["Mounts"]), "DUPLICATE_MOUNT")
            if service == "test-db":
                require(host.get("Tmpfs") == {"/var/lib/mysql": ""} and set(mounts) <= {"/var/lib/mysql"}
                        and all(m["Type"] == "tmpfs" for m in mounts.values()), "DATABASE_MOUNT")
                if db_started:
                    require(set(mounts) == {"/var/lib/mysql"} and c["State"].get("Health", {}).get("Status") == "healthy", "DATABASE_NOT_READY")
                    require(attached.get("NetworkID") == network["Id"] and c["State"]["Status"] == "running", "DATABASE_NOT_RUNNING")
                require(c["Config"]["Image"] == "mariadb:11.4", "DATABASE_IMAGE")
                env = dict(item.split("=", 1) for item in c["Config"]["Env"])
                require(all(env.get(k) == v for k, v in DB_ENV.items()), "DATABASE_ENV")
            else:
                require(host.get("ReadonlyRootfs") is True and c["Config"]["User"] == "1000:1000", "APP_ROOTFS_USER")
                require(host.get("Tmpfs") == {"/tmp": "rw,noexec,nosuid,nodev,size=128m,mode=0700,uid=1000,gid=1000"}, "APP_TMPFS")
                require(set(mounts) <= {"/var/www", "/var/www/storage/logs", "/tmp"}
                        and {"/var/www", "/var/www/storage/logs"} <= set(mounts), "APP_MOUNTS")
                require("/tmp" not in mounts or (mounts["/tmp"]["Type"] == "tmpfs" and mounts["/tmp"]["RW"] is True), "APP_SCRATCH_MOUNT")
                for target, source, rw in (("/var/www", ROOT / "backend", False), ("/var/www/storage/logs", self.logs, True)):
                    m = mounts[target]
                    require(m["Type"] == "bind" and m["Source"] == str(source) and m["RW"] is rw, "BIND_IDENTITY")
                env = dict(item.split("=", 1) for item in c["Config"]["Env"])
                require(all(env.get(k) == v for k, v in dict(ENVIRONMENT, GALOTXAS_TEST_STACK_SESSION=self.session).items())
                        and "LARAVEL_STORAGE_PATH" not in env, "CONTAINER_ENV")
                require(c["Config"]["Entrypoint"] == ["/bin/sh", "/var/www/docker/b2-test-container-preflight.sh"]
                        and not c["Config"]["Cmd"], "APP_COMMAND")
            result["containers"][service] = {"id": c["Id"], "created": c["Created"], "image": c["Image"], "hostname": c["Config"]["Hostname"], "config_hash": labels["com.docker.compose.config-hash"]}
        own_ids = {"containers": {c["id"] for c in result["containers"].values()}, "networks": {network["Id"]}, "volumes": set()}
        require(own_ids["containers"] == {r["id"] for r in resources if r["kind"] == "container"}
                and own_ids["networks"] == {r["id"] for r in resources if r["kind"] == "network"}, "INSPECT_IDS_MISMATCH")
        require(set(network.get("Containers", {})) <= own_ids["containers"], "FOREIGN_NETWORK_ENDPOINT")
        current = self.global_ids()
        require(all(set(current[k]) == set(self.manifest["baseline"][k]) | own_ids[k] for k in current), "GLOBAL_CENSUS_CHANGED")
        require(all(not own_ids[k] & set(self.manifest["baseline"][k]) for k in own_ids), "RESIDUAL_RESOURCE")
        if expected is not None:
            require(result == expected, "RESOURCE_IDENTITY_CHANGED")
        return result

    def execute(self, mode):
        self.require_auxiliary_integrity()
        require(mode in MODES, "MODE_REJECTED")
        require(not self.own() and self.global_ids() == self.manifest["baseline"], "NAMESPACE_CHANGED")
        require(self.images() == self.manifest["images"], "IMAGES_CHANGED_BEFORE_CREATE")
        write_new(self.run / "execution.json", {"mode": mode, "session": self.session})
        # A durable intent precedes the very first possible Docker mutation.
        write_new(self.run / "docker-mutation-intent.json", {"session": self.session, "operation": "compose-create"})
        self.compose("create", "--no-recreate", "--no-build", "--pull", "never", "test-db", "test", receipt="create")
        admitted = self.inspect_resources()
        write_new(self.run / "admitted.json", admitted)
        self.compose("up", "-d", "--wait", "--wait-timeout", "60", "--no-deps", "--no-recreate", "--no-build", "--pull", "never", "test-db", receipt="database-start")
        self.inspect_resources(admitted, db_started=True)
        db = json_read(self.docker("container", "inspect", admitted["containers"]["test-db"]["id"]))[0]
        database_ip = db["NetworkSettings"]["Networks"][PROJECT + "_test"]["IPAddress"]
        require(re.fullmatch(r"(?:[0-9]{1,3}\.){3}[0-9]{1,3}", database_ip), "DATABASE_IP")
        database_started = db["State"]["StartedAt"]
        write_new(self.run / "database-ready.json", {"session": self.session, "started": database_started})
        # Preserve the admitted DB's startup evidence before a possible app
        # timeout prevents all further queries through bounded_run's policy.
        require(self.collect_logs("database-ready", ("test-db",)), "DATABASE_LOGS_UNAVAILABLE")
        write_new(self.logs / "permit.json", {"session": self.session, "mode": mode,
            "database_hostname": admitted["containers"]["test-db"]["hostname"],
            "database_ip": database_ip,
            "packages": self.manifest["dependencies"]["packages"]})
        # Starting an already inspected ID avoids running PHP before the host
        # can attest its mounts. Neither container is auto-removed.
        attach_code = self.docker("start", "--attach", admitted["containers"]["test"]["id"],
            receipt="application", timeout=APPLICATION_TIMEOUT, allow_failure=True)
        app = json_read(self.docker("container", "inspect", admitted["containers"]["test"]["id"]))[0]
        try:
            write_new(self.run / "application-result.json", {key: app["State"].get(key)
                for key in ("Status", "ExitCode", "OOMKilled", "StartedAt", "FinishedAt")})
        finally:
            # A secondary persistence failure must not replace the observed
            # abnormal termination's classification or authorize retirement.
            self.require_application_exit(app["State"]["ExitCode"])
        require(app["State"]["Status"] == "exited" and type(app["State"]["ExitCode"]) is int
                and 0 <= app["State"]["ExitCode"] <= 128 and not app["State"].get("OOMKilled")
                and attach_code in {0, app["State"]["ExitCode"]}, "APP_TERMINATION_UNCERTAIN")
        self.inspect_resources(admitted, db_started=True)
        db_after = json_read(self.docker("container", "inspect", admitted["containers"]["test-db"]["id"]))[0]
        require(db_after["State"]["StartedAt"] == database_started, "DATABASE_RESTARTED")
        self.load(str(self.run))
        write_new(self.run / "execution-terminal.json", {"session": self.session, "mode": mode,
            "database_started": database_started, "application_started": app["State"]["StartedAt"],
            "application_finished": app["State"]["FinishedAt"], "application_exit": app["State"]["ExitCode"]})
        if app["State"]["ExitCode"] != 0:
            self.collect_logs("functional-failure")
            self.require_auxiliary_integrity()
            return app["State"]["ExitCode"]
        private_file(self.logs / "preflight-ok.json")
        require(json_read((self.logs / "preflight-ok.json").read_bytes()) == {"session": self.session, "mode": mode}, "PREFLIGHT_RECEIPT")
        private_file(self.logs / "canary")
        require((self.logs / "canary").read_text() == self.session, "CANARY_IDENTITY")
        if mode == "first-case":
            private_file(self.logs / "junit.xml")
            validate_junit((self.logs / "junit.xml").read_bytes())
        else:
            require(not (self.logs / "junit.xml").exists(), "UNEXPECTED_PHPUNIT_ARTIFACT")
        self.load(str(self.run))
        self.require_auxiliary_integrity()
        write_new(self.run / "execution-ok.json", {"session": self.session, "mode": mode,
            "database_started": database_started, "application_started": app["State"]["StartedAt"],
            "application_finished": app["State"]["FinishedAt"]})
        return 0

    def collect_logs(self, reason, services=("test-db", "test")):
        """Read only individually re-attested admitted IDs, even on failure.

        Foreign resources in a census block cleanup but never authorize reading
        their logs. Pending auxiliaries forbid further queries in this process.
        Ordinary capture failures do not replace a known functional error.
        Auxiliary uncertainty always propagates, even without a durable marker.
        """
        self.require_auxiliary_integrity()
        if (not isinstance(self.manifest, dict) or self.manifest.get("session") != self.session
                or not (self.run / "admitted.json").exists()):
            return False
        try:
            private_file(self.run / "admitted.json")
            admitted = json_read((self.run / "admitted.json").read_bytes())
            require(self.engine() == self.manifest["engine"], "ENGINE_CHANGED")
        except IntegrityUnknown:
            raise
        except BaseException:
            self.require_auxiliary_integrity()
            return False
        complete = True
        for service in services:
            self.require_auxiliary_integrity()
            try:
                expected = admitted["containers"][service]
                value = json_read(self.docker("container", "inspect", expected["id"]))
                require(len(value) == 1, "LOG_IDENTITY")
                c = value[0]
                labels = c["Config"]["Labels"]
                require(c["Id"] == expected["id"] and c["Created"] == expected["created"]
                        and c["Image"] == expected["image"] and c["Config"]["Hostname"] == expected["hostname"]
                        and labels.get(LABEL) == self.session and labels.get("com.docker.compose.service") == service
                        and labels.get("com.docker.compose.project") == PROJECT
                        and labels.get("com.docker.compose.project.config_files") == str(BASE) + "," + str(OVERRIDE), "LOG_IDENTITY")
                self.docker("logs", "--timestamps", expected["id"],
                    receipt="retained-" + reason + "-" + service + "-" + uuid.uuid4().hex)
            except IntegrityUnknown:
                raise
            except BaseException:
                self.require_auxiliary_integrity()
                complete = False
        self.require_auxiliary_integrity()
        return complete

    def disposition(self):
        self.require_retirement_integrity()
        require(not (self.run / "cleanup-attempt.json").exists(), "CLEANUP_ALREADY_ATTEMPTED")
        require(not (self.run / "integrity-unknown.json").exists()
                and not (self.run / "integrity-unknown.json").is_symlink(), "INTEGRITY_UNKNOWN")
        intent = self.run / "docker-mutation-intent.json"
        if not intent.exists():
            require(not intent.is_symlink() and not (self.run / "admitted.json").exists(), "MUTATION_HISTORY_UNKNOWN")
            require(not self.own() and self.global_ids() == self.manifest["baseline"], "UNEXPECTED_RESOURCES")
            write_new(self.run / "disposition.json", {"class": "POST_GATE_NO_MUTATION", "session": self.session})
            return 10
        private_file(intent)
        require(json_read(intent.read_bytes()) == {"session": self.session, "operation": "compose-create"}, "MUTATION_HISTORY_UNKNOWN")
        self.guard()
        write_new(self.run / "disposition.json", {"class": "ATTESTED_TERMINAL_RESOURCES", "session": self.session})
        return 0

    def guard(self):
        self.require_retirement_integrity()
        require(not (self.run / "integrity-unknown.json").exists()
                and not (self.run / "integrity-unknown.json").is_symlink(), "INTEGRITY_UNKNOWN")
        require(self.config() == self.manifest["config_sha"], "CONFIG_CHANGED")
        private_file(self.run / "admitted.json")
        private_file(self.run / "execution-terminal.json")
        admitted = json_read((self.run / "admitted.json").read_bytes())
        receipt = json_read((self.run / "execution-terminal.json").read_bytes())
        require(receipt["session"] == self.session and receipt["mode"] in MODES, "EXECUTION_RECEIPT")
        self.require_application_exit(receipt["application_exit"])
        self.inspect_resources(admitted, db_started=True)
        for service in ("test-db", "test"):
            state = json_read(self.docker("container", "inspect", admitted["containers"][service]["id"]))[0]["State"]
            if service == "test-db":
                require(state["StartedAt"] == receipt["database_started"], "DATABASE_RESTARTED")
            else:
                self.require_application_exit(state["ExitCode"])
                require(type(receipt["application_exit"]) is int and 0 <= receipt["application_exit"] <= 128
                        and state["Status"] == "exited" and state["ExitCode"] == receipt["application_exit"] and not state.get("OOMKilled")
                        and state["StartedAt"] == receipt["application_started"]
                        and state["FinishedAt"] == receipt["application_finished"], "APPLICATION_RESTARTED")

    def cleanup(self):
        self.require_retirement_integrity()
        write_new(self.run / "cleanup-attempt.json", {"session": self.session})
        self.guard()
        admitted = json_read((self.run / "admitted.json").read_bytes())
        for service in ("test-db", "test"):
            self.docker("logs", "--timestamps", admitted["containers"][service]["id"], receipt=service + "-logs")
        # A project-wide down cannot atomically restrict its targets to our
        # census. Retire only the immutable IDs already admitted. The effective
        # Compose pair is still revalidated by guard immediately beforehand.
        self.guard()
        self.docker("stop", "--time", "-1", admitted["containers"]["test-db"]["id"], receipt="database-stop")
        self.docker("logs", "--timestamps", admitted["containers"]["test-db"]["id"], receipt="database-final-logs")
        self.docker("container", "rm", admitted["containers"]["test"]["id"], admitted["containers"]["test-db"]["id"], receipt="containers-remove")
        self.docker("network", "rm", admitted["network"]["id"], receipt="network-remove")
        require(not self.own() and self.global_ids() == self.manifest["baseline"], "CLOSURE_NOT_EMPTY")
        self.load(str(self.run))
        seals = {}
        for path in sorted(self.run.rglob("*")):
            no_symlinks(path)
            if path.is_dir():
                private_directory(path)
                continue
            require(path.is_file(), "UNEXPECTED_ARTIFACT_TYPE")
            private_file(path)
            seals[str(path.relative_to(self.run))] = {"sha256": digest(path), "size": path.stat().st_size}
        write_new(self.run / "seals.json", seals)
        write_new(self.run / "cleanup-ok.json", {"session": self.session})


def main(args):
    os.umask(0o077)
    if args == ["admission"]:
        LocalChecks().local_snapshot()
        return
    if len(args) == 2 and args[0] == "local-disposition":
        return local_disposition(args[1])
    recipe = Recipe()
    try:
        if args == ["prepare"]:
            print(recipe.prepare())
        elif len(args) == 3 and args[0] == "execute" and args[2] in MODES:
            recipe.load(args[1])
            return recipe.execute(args[2])
        elif len(args) == 2 and args[0] == "disposition":
            recipe.load(args[1])
            return recipe.disposition()
        elif len(args) == 5 and args[0] in {"guard", "cleanup"}:
            fixed_pair(*args[1:4])
            recipe.load(args[4])
            if args[0] == "cleanup":
                recipe.cleanup()
            else:
                recipe.guard()
        else:
            raise Rejected("USAGE")
    except BaseException as original:
        try:
            uncertain = (isinstance(original, IntegrityUnknown)
                or (recipe.run / "docker-mutation-intent.json").exists()
                or (recipe.run / "integrity-unknown.json").exists()
                or getattr(recipe, "auxiliary_uncertain", False)
                or bool(recipe.api["pending_receipts"]()))
        except BaseException:
            uncertain = True
        if uncertain:
            try: recipe.mark_unknown("CONTROL_OR_IDENTITY_FAILURE")
            except BaseException: pass  # Exit 79 remains authoritative for this invocation.
        try: recipe.collect_logs("control-failure")
        except IntegrityUnknown: uncertain = True
        except BaseException: pass  # Preserve the original failure, never turn it into success.
        try: recipe.require_auxiliary_integrity()
        except BaseException: uncertain = True
        if uncertain:
            raise IntegrityUnknown(str(original) if isinstance(original, Rejected) else type(original).__name__) from original
        raise


def cli(args):
    try:
        result = main(args)
    except BaseException as exc:
        code = 79 if isinstance(exc, IntegrityUnknown) else 78
        # Never print command output, SQL, environment, exceptions or raw logs.
        try:
            category = str(exc) if isinstance(exc, Rejected) else type(exc).__name__
            print("B2: " + category + "; preserve evidence; no retry or automatic recovery",
                file=sys.stderr, flush=True)
        except BaseException:
            # Also prevent a failed buffered flush at interpreter shutdown
            # from replacing the authoritative exit code with Python's 120.
            sys.stderr = None
        return code
    else:
        return result or 0


if __name__ == "__main__":
    sys.exit(cli(sys.argv[1:]))
