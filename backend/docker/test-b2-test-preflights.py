#!/usr/bin/python3
"""Synthetic B2 checks, prepared only: NOT_RUN in P1.

No real Docker, gate, Laravel or database is invoked. Run only under a later
authorization. The Docker and kernel fixtures are in-process seams, never
production CLI/environment overrides.
"""
import copy
import json
import os
from pathlib import Path
import runpy
import shutil
import subprocess
import tempfile
import types
import unittest
from unittest.mock import patch

ORIGIN = Path(__file__).resolve().parent
ORIGIN_ROOT = ORIGIN.parent.parent
# Only copies are executable test targets. Even an accidental Recipe() sees
# the fixture gate, a mismatching gate hash, and a HOME distinct from passwd.
WORK = tempfile.TemporaryDirectory(prefix="b2-synthetic-", dir="/tmp")
FIXTURE = Path(WORK.name)
HERE = FIXTURE / "backend/docker"
HERE.mkdir(parents=True)
(FIXTURE / "backend/scripts").mkdir()
for name in ("b2-test-host-preflight.py", "b2-test-container-preflight.sh",
             "docker-compose.test.yml", "docker-compose.test-b2.yml",
             "compose-isolation-guard.sh", "safe-compose-down.sh"):
    shutil.copyfile(ORIGIN / name, HERE / name)
shutil.copyfile(ORIGIN_ROOT / "backend/scripts/run-tests.sh", FIXTURE / "backend/scripts/run-tests.sh")
(HERE / "test-stack-gate.py").write_text("raise AssertionError('FIXTURE GATE: no real control allowed')\n")
(FIXTURE / "home").mkdir(mode=0o700)
(FIXTURE / "bin").mkdir()
(FIXTURE / "bin/docker").write_text("#!/bin/sh\nexit 97\n")
(FIXTURE / "bin/docker").chmod(0o700)
shutil.copyfile("/usr/bin/dirname", FIXTURE / "bin/dirname")
(FIXTURE / "bin/dirname").chmod(0o700)
HOST = types.SimpleNamespace(**runpy.run_path(str(HERE / "b2-test-host-preflight.py"), run_name="b2_fixture_api"))
ENV = {"PATH": str(FIXTURE / "bin"), "HOME": str(FIXTURE / "home"), "LANG": "C", "LC_ALL": "C"}
SESSION = "a" * 32
LOGS = Path("/private-fixture") / SESSION / "logs"
BASELINE = "fbd1dd4f52f89eda063a222b24b1e76581949cf2"


def config_fixture(logs=LOGS):
    return {"name": HOST.PROJECT, "services": {
        "test-db": {"image": "mariadb:11.4", "environment": HOST.DB_ENV.copy(),
            "tmpfs": ["/var/lib/mysql"], "networks": {"test": None}, "labels": {HOST.LABEL: SESSION},
            "healthcheck": {"test": ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"],
                "interval": "2s", "timeout": "5s", "retries": 30}},
        "test": {"build": {"context": str(HOST.ROOT / "backend"), "dockerfile": "docker/app/Dockerfile"},
            "working_dir": "/var/www", "user": "1000:1000", "read_only": True,
            "entrypoint": ["/bin/sh", "/var/www/docker/b2-test-container-preflight.sh"], "command": [],
            "environment": dict(HOST.ENVIRONMENT, GALOTXAS_TEST_STACK_SESSION=SESSION),
            "depends_on": {"test-db": {"condition": "service_healthy", "required": True}},
            "tmpfs": ["/tmp:rw,noexec,nosuid,nodev,size=128m,mode=0700,uid=1000,gid=1000"],
            "labels": {HOST.LABEL: SESSION}, "networks": {"test": None},
            "volumes": [{"type": "bind", "source": str(HOST.ROOT / "backend"), "target": "/var/www", "read_only": True,
                         "bind": {"create_host_path": False}},
                        {"type": "bind", "source": str(logs), "target": "/var/www/storage/logs", "read_only": False,
                         "bind": {"create_host_path": False}}]}},
        "networks": {"test": {"name": HOST.PROJECT + "_test", "driver": "bridge", "internal": True,
            "labels": {HOST.LABEL: SESSION}}}}


def recipe_fixture(logs=LOGS):
    recipe = HOST.Recipe.__new__(HOST.Recipe)
    recipe.session, recipe.logs = SESSION, logs
    images = {"test-db": {"id": "sha256:" + "4" * 64, "reference": "mariadb:11.4"},
              "test": {"id": "sha256:" + "5" * 64, "reference": HOST.PROJECT + "-test"}}
    recipe.manifest = {"session": SESSION, "images": images, "baseline": {"containers": ["foreign"], "networks": [], "volumes": ["foreign-volume"]},
                       "engine": {"daemon": "fixture"}}
    resources = [{"kind": "container", "id": "1" * 64}, {"kind": "container", "id": "2" * 64},
                 {"kind": "network", "id": "3" * 64}]
    containers = []
    for service, cid in (("test-db", "1" * 64), ("test", "2" * 64)):
        labels = {HOST.LABEL: SESSION, "com.docker.compose.service": service,
                  "com.docker.compose.project": HOST.PROJECT, "com.docker.compose.oneoff": "False",
                  "com.docker.compose.project.config_files": str(HOST.BASE) + "," + str(HOST.OVERRIDE),
                  "com.docker.compose.project.working_dir": str(HOST.HERE), "com.docker.compose.config-hash": service + "-hash"}
        c = {"Id": cid, "Name": "/" + HOST.PROJECT + "-" + service + "-1", "Created": "original-time",
             "Config": {"Labels": labels, "Hostname": cid[:12]}, "Image": images[service]["id"],
             "State": {"Health": {"Status": "healthy"}, "Status": "running" if service == "test-db" else "exited",
                       "ExitCode": 0, "OOMKilled": False, "StartedAt": service + "-started", "FinishedAt": service + "-finished"}, "Mounts": [],
             "HostConfig": {"Tmpfs": {"/var/lib/mysql": ""}},
             "NetworkSettings": {"Networks": {HOST.PROJECT + "_test": {"NetworkID": "3" * 64, "IPAddress": "172.30.0.2"}}}}
        if service == "test-db":
            c["Config"].update(Image="mariadb:11.4", Env=[k + "=" + v for k, v in HOST.DB_ENV.items()])
            c["Mounts"] = [{"Destination": "/var/lib/mysql", "Type": "tmpfs", "RW": True}]
        else:
            c["Config"].update(User="1000:1000", Entrypoint=["/bin/sh", "/var/www/docker/b2-test-container-preflight.sh"], Cmd=[],
                Env=[k + "=" + v for k, v in dict(HOST.ENVIRONMENT, GALOTXAS_TEST_STACK_SESSION=SESSION).items()])
            c["HostConfig"].update(ReadonlyRootfs=True,
                Tmpfs={"/tmp": "rw,noexec,nosuid,nodev,size=128m,mode=0700,uid=1000,gid=1000"})
            c["Mounts"] = [{"Destination": "/var/www", "Source": str(HOST.ROOT / "backend"), "Type": "bind", "RW": False},
                           {"Destination": "/var/www/storage/logs", "Source": str(logs), "Type": "bind", "RW": True}]
        containers.append(c)
    network = {"Internal": True, "Driver": "bridge", "EnableIPv6": False, "Id": "3" * 64,
        "Name": HOST.PROJECT + "_test", "Created": "network-original-time", "Containers": {},
        "Labels": {HOST.LABEL: SESSION, "com.docker.compose.project": HOST.PROJECT, "com.docker.compose.network": "test"}}
    census = {"containers": ["foreign", "1" * 64, "2" * 64], "networks": ["3" * 64], "volumes": ["foreign-volume"]}
    calls = []
    removed = {"containers": False, "network": False}
    def docker(*args, **kwargs):
        calls.append(args)
        if args[:2] == ("container", "inspect"):
            return json.dumps([c for c in containers if c["Id"] in args[2:]]).encode()
        if args[:2] == ("network", "inspect"):
            return json.dumps([network]).encode()
        if args[:2] == ("image", "inspect"):
            image = images["test-db" if args[2] == "mariadb:11.4" else "test"]
            return json.dumps([{"Id": image["id"], "Os": "linux"}]).encode()
        if args[:2] == ("logs", "--timestamps"):
            assert args[2] in {c["Id"] for c in containers}
            return None
        if args[:3] == ("stop", "--time", "-1"):
            assert args[3:] == (containers[0]["Id"],)
            return None
        if args[:2] == ("container", "rm"):
            assert args[2:] == (containers[1]["Id"], containers[0]["Id"])
            removed["containers"] = True
            return None
        if args[:2] == ("network", "rm"):
            assert args[2:] == (network["Id"],)
            removed["network"] = True
            return None
        raise AssertionError("Unexpected Docker mutation in fixture")
    recipe.api = {"pending_receipts": lambda: []}
    recipe.own = lambda: [] if all(removed.values()) else resources
    recipe.docker = docker
    recipe.global_ids = lambda: recipe.manifest["baseline"] if all(removed.values()) else census
    recipe.engine = lambda: recipe.manifest["engine"]
    recipe.load = lambda run: None
    config = config_fixture(logs)
    recipe.config = lambda: __import__('hashlib').sha256(HOST.encoded(config)).hexdigest()
    recipe.manifest["config_sha"] = recipe.config()
    return recipe, containers, network, census, resources, calls


def execution_fixture(run, code):
    logs = run / "logs"
    logs.mkdir(mode=0o700)
    recipe, containers, _, _, _, calls = recipe_fixture(logs)
    recipe.run = run
    recipe.manifest["dependencies"] = {"packages": {}}
    original_own, original_ids, original_docker = recipe.own, recipe.global_ids, recipe.docker
    created = {"value": False}
    recipe.own = lambda: original_own() if created["value"] else []
    recipe.global_ids = lambda: original_ids() if created["value"] else recipe.manifest["baseline"]
    containers[0]["State"]["Status"] = "created"
    containers[1]["State"]["Status"] = "created"
    def compose(*args, **kwargs):
        if "--no-recreate" not in args:
            raise AssertionError("Implicit recreation admitted")
        if args == ("create", "--no-recreate", "--no-build", "--pull", "never", "test-db", "test"):
            created["value"] = True
        elif args == ("up", "-d", "--wait", "--wait-timeout", "60", "--no-deps", "--no-recreate", "--no-build", "--pull", "never", "test-db"):
            containers[0]["State"]["Status"] = "running"
        else:
            raise AssertionError("Unexpected Compose mutation")
    recipe.compose = compose
    def docker(*args, **kwargs):
        if args[:2] == ("start", "--attach"):
            if (args[2:] != (containers[1]["Id"],) or kwargs["timeout"] != HOST.APPLICATION_TIMEOUT
                    or kwargs["allow_failure"] is not True):
                raise AssertionError("Unexpected application target or timeout")
            containers[1]["State"].update(Status="exited", ExitCode=code)
            return 0
        return original_docker(*args, **kwargs)
    recipe.docker = docker
    return recipe, calls


class ConfigTests(unittest.TestCase):
    def test_closed_positive_and_every_explicit_environment_value(self):
        HOST.validate_config(config_fixture(), LOGS, SESSION)
        for key in dict(HOST.ENVIRONMENT, GALOTXAS_TEST_STACK_SESSION=SESSION):
            with self.subTest(key=key):
                c = config_fixture()
                c["services"]["test"]["environment"][key] = "unexpected"
                with self.assertRaises(HOST.Rejected):
                    HOST.validate_config(c, LOGS, SESSION)

    def test_unsafe_configurations_reject(self):
        mutations = [
            lambda c: c.update(name="galotxas"),
            lambda c: c["services"].update(foreign={}),
            lambda c: c.update(volumes={"persistent": {}}),
            lambda c: c["networks"]["test"].update(internal=False),
            lambda c: c["networks"]["test"].update(external=True),
            lambda c: c["services"]["test"].update(user="0:0"),
            lambda c: c["services"]["test"].update(privileged=True),
            lambda c: c["services"]["test"].update(network_mode="host"),
            lambda c: c["services"]["test"].update(ports=["3307:3306"]),
            lambda c: c["services"]["test"].update(entrypoint=["php", "artisan", "test"]),
            lambda c: c["services"]["test"]["environment"].update(LARAVEL_STORAGE_PATH="/tmp/escape"),
            lambda c: c["services"]["test"]["volumes"][0].update(read_only=False),
            lambda c: c["services"]["test"]["volumes"][1].update(source="/var/www/storage/logs"),
            lambda c: c["services"]["test"]["volumes"][1]["bind"].update(create_host_path=True),
            lambda c: c["services"]["test"]["volumes"].append(copy.deepcopy(c["services"]["test"]["volumes"][0])),
            lambda c: c["services"]["test-db"].update(volumes=["db-data:/var/lib/mysql"]),
            lambda c: c["services"]["test-db"].update(tmpfs=[]),
        ]
        for index, mutate in enumerate(mutations):
            with self.subTest(index=index):
                c = config_fixture()
                mutate(c)
                with self.assertRaises(HOST.Rejected): HOST.validate_config(c, LOGS, SESSION)

    def test_pair_is_exact_and_no_extra_override_argument(self):
        HOST.fixed_pair(HOST.PROJECT, str(HOST.BASE), str(HOST.OVERRIDE))
        for args in [("other", str(HOST.BASE), str(HOST.OVERRIDE)),
                     (HOST.PROJECT, str(HOST.BASE), str(HOST.BASE)),
                     (HOST.PROJECT, str(HOST.BASE), str(HOST.OVERRIDE) + ",extra.yml")]:
            with self.assertRaises(HOST.Rejected): HOST.fixed_pair(*args)

    def test_environment_rejects_even_empty_overrides(self):
        for key in ("DOCKER_HOST", "DOCKER_CONTEXT", "DOCKER_CONFIG", "COMPOSE_FILE", "COMPOSE_PROJECT_NAME",
                    "COMPOSE_PROFILES", "BUILDKIT_HOST", "BACKEND_TEST_COMPOSE_PROJECT_NAME", "LARAVEL_STORAGE_PATH", "GALOTXAS_B2_RUN_LOGS",
                    "GIT_DIR", "GIT_WORK_TREE", "GIT_INDEX_FILE", "GIT_CONFIG_COUNT", "GIT_CONFIG_GLOBAL", "GIT_OPTIONAL_LOCKS"):
            with self.subTest(key=key), self.assertRaisesRegex(HOST.Rejected, "^AMBIENT_OVERRIDE_REJECTED$"):
                HOST.admission({key: ""})

    def test_admission_accepts_controlled_environment_and_fixture_gate_bytes(self):
        # Match only the inert fixture's bytes; the real gate is never executed
        # or substituted here. All canonical-path checks remain real.
        self.assertTrue(HOST.GATE.is_relative_to(FIXTURE))
        self.assertIn(b"FIXTURE GATE", HOST.GATE.read_bytes())
        with patch.object(HOST.os, "geteuid", return_value=1000), \
             patch.object(HOST.os, "getegid", return_value=1000), \
             patch.dict(HOST.admission.__globals__, {"GATE_SHA": HOST.digest(HOST.GATE)}):
            self.assertIsNone(HOST.admission(ENV))

    def test_duplicate_json_and_dependency_mismatch(self):
        with self.assertRaises(HOST.Rejected): HOST.json_read('{"name":1,"name":2}')
        package = {"name": "fixture/package", "version": "v1.0", "source": {"reference": "ref"}}
        lock = {"packages": [package], "packages-dev": []}
        installed = {"dev": True, "packages": [copy.deepcopy(package)]}
        HOST.validate_dependencies(lock, installed)
        for mutate in (lambda x: x.update(dev=False), lambda x: x["packages"][0].update(version="v2"),
                       lambda x: x["packages"].append(copy.deepcopy(package)), lambda x: x.update(packages=[])):
            value = copy.deepcopy(installed)
            mutate(value)
            with self.assertRaises(HOST.Rejected): HOST.validate_dependencies(lock, value)

    def test_private_files_cannot_be_overwritten_or_symlinked(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            root = Path(name)
            original = root / "original"
            HOST.write_new(original, b"original bytes")
            HOST.private_file(original)
            with self.assertRaises(FileExistsError): HOST.write_new(original, b"replacement")
            link = root / "symlink"
            link.symlink_to(original)
            with self.assertRaises(HOST.Rejected): HOST.private_file(link)
            original.chmod(0o644)
            with self.assertRaises(HOST.Rejected): HOST.private_file(original)
            self.assertEqual(original.read_bytes(), b"original bytes")


class LocalAdmissionTests(unittest.TestCase):
    def test_mountpoint_requires_real_empty_directory_and_canonical_parents(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            path = Path(name) / "logs"
            with self.assertRaises(FileNotFoundError): HOST.logs_mountpoint(path)
            path.mkdir(mode=0o700)
            HOST.logs_mountpoint(path)
            (path / "file").write_text("unexpected")
            with self.assertRaises(HOST.Rejected): HOST.logs_mountpoint(path)
            (path / "file").unlink()
            alias = Path(name) / "alias"
            alias.symlink_to(path, target_is_directory=True)
            with self.assertRaises(HOST.Rejected): HOST.logs_mountpoint(alias)
            nested = Path(name) / "parent"
            nested.symlink_to(Path(name), target_is_directory=True)
            with self.assertRaises(HOST.Rejected): HOST.logs_mountpoint(nested / "logs")

    def test_admission_main_never_constructs_recipe(self):
        events = []
        class Checks:
            def local_snapshot(self): events.append("local")
        def forbidden_recipe(): raise AssertionError("gate-capable recipe reached by local admission")
        with patch.dict(HOST.main.__globals__, {"LocalChecks": Checks, "Recipe": forbidden_recipe}):
            HOST.main(["admission"])
        self.assertEqual(events, ["local"])

    def test_git_is_read_only_without_implicit_timeout_kill(self):
        checks = HOST.LocalChecks.__new__(HOST.LocalChecks)
        response = types.SimpleNamespace(returncode=0, communicate=lambda: (b"fixture", b""))
        with patch.object(subprocess, "Popen", return_value=response) as run:
            self.assertEqual(checks.git("status", "--porcelain=v1"), b"fixture")
            args, kwargs = run.call_args
            self.assertIn("--no-optional-locks", args[0])
            self.assertIn("core.fsmonitor=false", args[0])
            self.assertIn("core.untrackedCache=false", args[0])
            self.assertNotIn("timeout", kwargs)
        with self.assertRaises(HOST.Rejected): checks.call(["docker", "info"])

    def test_interrupted_local_git_never_kills_or_claims_child_termination(self):
        checks = HOST.LocalChecks.__new__(HOST.LocalChecks)
        def interrupted(): raise KeyboardInterrupt()
        response = types.SimpleNamespace(communicate=interrupted,
            kill=lambda: self.fail("implicit kill"), terminate=lambda: self.fail("unattested signal"))
        with patch.object(subprocess, "Popen", return_value=response):
            with self.assertRaisesRegex(HOST.Rejected, "CHILD_NOT_ATTESTED"):
                checks.git("status", "--porcelain=v1")

    def test_dirty_git_rejects_locally_before_dependency_or_docker_actions(self):
        checks = HOST.LocalChecks.__new__(HOST.LocalChecks)
        calls = []
        def git(*args):
            calls.append(args[0])
            return {"rev-parse": str(HOST.ROOT).encode(), "branch": b"feature/withdrawals-e6-cup-b2",
                    "status": b" M tracked-file\n"}[args[0]]
        checks.git = git
        with self.assertRaises(HOST.Rejected): checks.sources()
        self.assertEqual(calls, ["rev-parse", "branch", "status"])

    def test_local_rejections_propagate_without_gate(self):
        for category in ("PRIVATE_DIRECTORY_REQUIRED", "LOGS_MOUNTPOINT_NOT_EMPTY", "VENDOR_MISSING", "DOTENV_REJECTED"):
            class Checks:
                def local_snapshot(self): raise HOST.Rejected(category)
            def forbidden_recipe(): raise AssertionError("real gate must be unreachable")
            with patch.dict(HOST.main.__globals__, {"LocalChecks": Checks, "Recipe": forbidden_recipe}):
                with self.assertRaisesRegex(HOST.Rejected, category): HOST.main(["admission"])

    def test_local_disposition_distinguishes_no_mutation_resources_and_unknown(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            home = Path(name)
            parent = home / ".local/state/galotxas-b2-runs"
            parent.mkdir(parents=True, mode=0o700)
            run = parent / SESSION
            def fixture_private(path):
                self.assertTrue(path.is_relative_to(home) and path.is_dir())
            with patch.object(HOST.pwd, "getpwuid", return_value=types.SimpleNamespace(pw_dir=str(home))), \
                 patch.dict(os.environ, dict(ENV, HOME=str(home), GALOTXAS_TEST_STACK_SESSION=SESSION), clear=True), \
                 patch.dict(HOST.local_disposition.__globals__, {"private_directory": fixture_private}):
                self.assertEqual(HOST.local_disposition(str(run)), 10)
                run.mkdir(mode=0o700)
                HOST.write_new(run / "docker-mutation-intent.json", {"session": SESSION, "operation": "compose-create"})
                self.assertEqual(HOST.local_disposition(str(run)), 20)
                HOST.write_new(run / "integrity-unknown.json", {"session": SESSION})
                with self.assertRaises(HOST.Rejected): HOST.local_disposition(str(run))


class CensusTests(unittest.TestCase):
    def test_positive_identity_and_no_mutations(self):
        recipe, _, _, _, _, calls = recipe_fixture()
        admitted = recipe.inspect_resources(db_started=True)
        self.assertEqual(recipe.inspect_resources(admitted, db_started=True), admitted)
        self.assertTrue(all(call[1] == "inspect" for call in calls))

    def test_unexpected_and_replaced_resources_fail_closed(self):
        for change in ("extra", "volume", "foreign-global", "foreign-endpoint", "nonce", "config-pair", "code-rw", "logs-source", "db-volume", "network-public", "new-id", "new-created"):
            with self.subTest(change=change):
                recipe, containers, network, census, resources, _ = recipe_fixture()
                expected = recipe.inspect_resources(db_started=True)
                if change == "extra": resources.append({"kind": "container", "id": "4" * 64})
                elif change == "volume": resources[0]["kind"] = "volume"
                elif change == "foreign-global": census["containers"].append("unexpected")
                elif change == "foreign-endpoint": network["Containers"]["foreign"] = {}
                elif change == "nonce": containers[0]["Config"]["Labels"][HOST.LABEL] = "b" * 32
                elif change == "config-pair": containers[0]["Config"]["Labels"]["com.docker.compose.project.config_files"] = str(HOST.BASE)
                elif change == "code-rw": containers[1]["Mounts"][0]["RW"] = True
                elif change == "logs-source": containers[1]["Mounts"][1]["Source"] = "/shared-logs"
                elif change == "db-volume": containers[0]["Mounts"][0]["Type"] = "volume"
                elif change == "network-public": network["Internal"] = False
                elif change == "new-id": containers[0]["Id"] = "f" * 64
                elif change == "new-created": containers[0]["Created"] = "replaced"
                with self.assertRaises(HOST.Rejected): recipe.inspect_resources(expected, db_started=True)

    def test_cleanup_rejects_untrusted_receipt_before_mutation(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            recipe, _, _, _, _, calls = recipe_fixture()
            recipe.run = Path(name)
            # Missing terminal receipt is never interpreted as a finished app.
            with self.assertRaises(FileNotFoundError): recipe.cleanup()
            self.assertFalse(any(c[0] == "stop" or c[1] == "rm" for c in calls))
            self.assertTrue((recipe.run / "cleanup-attempt.json").exists())
            with self.assertRaises(FileExistsError): recipe.cleanup()

    def test_guard_rejects_different_effective_configuration_first(self):
        recipe = HOST.Recipe.__new__(HOST.Recipe)
        recipe.run = FIXTURE
        recipe.api = {"pending_receipts": lambda: []}
        recipe.manifest = {"config_sha": "admitted-config"}
        recipe.config = lambda: "different-config"
        recipe.inspect_resources = lambda *a, **k: self.fail("Census reached after changed config")
        with self.assertRaises(HOST.Rejected): recipe.guard()

    def test_real_guard_orders_cleanup_with_exact_ids_for_pass_and_failure(self):
        for code in (0, 1, 78):
            with self.subTest(code=code), tempfile.TemporaryDirectory(dir="/tmp") as name:
                recipe, containers, network, _, _, calls = recipe_fixture()
                recipe.run = Path(name)
                containers[1]["State"]["ExitCode"] = code
                admitted = recipe.inspect_resources(db_started=True)
                HOST.write_new(recipe.run / "admitted.json", admitted)
                HOST.write_new(recipe.run / "execution-terminal.json", {
                    "session": SESSION, "mode": "first-case", "database_started": "test-db-started",
                    "application_started": "test-started", "application_finished": "test-finished", "application_exit": code})
                real_guard = recipe.guard
                def observed_guard():
                    calls.append(("guard",))
                    real_guard()
                recipe.guard = observed_guard
                recipe.cleanup()
                relevant = [c for c in calls if c[0] in {"guard", "stop"} or (len(c)>1 and c[1] == "rm")]
                self.assertEqual(relevant, [("guard",), ("guard",),
                    ("stop", "--time", "-1", containers[0]["Id"]),
                    ("container", "rm", containers[1]["Id"], containers[0]["Id"]),
                    ("network", "rm", network["Id"])])
                self.assertTrue((recipe.run / "cleanup-ok.json").exists())
                with self.assertRaises(FileExistsError): recipe.cleanup()

    def test_actual_guard_rejection_prevents_all_mutations(self):
        for defect in ("configuration", "identity", "running", "unknown"):
            with self.subTest(defect=defect), tempfile.TemporaryDirectory(dir="/tmp") as name:
                recipe, containers, _, _, _, calls = recipe_fixture()
                recipe.run = Path(name)
                HOST.write_new(recipe.run / "admitted.json", recipe.inspect_resources(db_started=True))
                HOST.write_new(recipe.run / "execution-terminal.json", {
                    "session": SESSION, "mode": "first-case", "database_started": "test-db-started",
                    "application_started": "test-started", "application_finished": "test-finished", "application_exit": 1})
                containers[1]["State"]["ExitCode"] = 1
                if defect == "configuration": recipe.manifest["config_sha"] = "different"
                elif defect == "identity": containers[1]["Created"] = "replacement"
                elif defect == "running": containers[1]["State"]["Status"] = "running"
                else: HOST.write_new(recipe.run / "integrity-unknown.json", {})
                with self.assertRaises(HOST.Rejected): recipe.cleanup()
                self.assertFalse(any(c[0] == "stop" or (len(c)>1 and c[1] == "rm") for c in calls))

    def test_failure_logs_read_only_re_attested_ids(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            recipe, containers, _, _, _, calls = recipe_fixture()
            recipe.run = Path(name)
            HOST.write_new(recipe.run / "admitted.json", recipe.inspect_resources(db_started=True))
            self.assertTrue(recipe.collect_logs("fixture-failure"))
            self.assertEqual([c[2] for c in calls if c[0] == "logs"], ["1"*64, "2"*64])
            calls.clear()
            containers[1]["Config"]["Labels"][HOST.LABEL] = "foreign"
            self.assertFalse(recipe.collect_logs("fixture-replaced"))
            self.assertEqual([c[2] for c in calls if c[0] == "logs"], ["1"*64])
            recipe.api["pending_receipts"] = lambda: ["pending"]
            calls.clear()
            with self.assertRaisesRegex(HOST.IntegrityUnknown, "^AUXILIARY_UNCERTAIN$"):
                recipe.collect_logs("fixture-pending")
            self.assertFalse(calls)

    def test_local_images_are_required_before_mutation_intent(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            recipe, _, _, _, _, _ = recipe_fixture()
            recipe.run = Path(name)
            recipe.own = lambda: []
            recipe.global_ids = lambda: recipe.manifest["baseline"]
            recipe.images = lambda: {"test": {"id": "unexpected"}}
            recipe.compose = lambda *a, **k: self.fail("creation reached after image mismatch")
            with self.assertRaises(HOST.Rejected): recipe.execute("first-case")
            self.assertFalse((recipe.run / "docker-mutation-intent.json").exists())
            recipe.images = lambda: (_ for _ in ()).throw(HOST.Rejected("LOCAL_IMAGE_REQUIRED"))
            with self.assertRaises(HOST.Rejected): recipe.execute("first-case")
            self.assertFalse((recipe.run / "docker-mutation-intent.json").exists())

    def test_no_mutation_disposition_has_no_cleanup(self):
        with tempfile.TemporaryDirectory(dir="/tmp") as name:
            recipe, _, _, _, _, calls = recipe_fixture()
            recipe.run = Path(name)
            recipe.own = lambda: []
            recipe.global_ids = lambda: recipe.manifest["baseline"]
            self.assertEqual(recipe.disposition(), 10)
            self.assertFalse(calls)
            self.assertFalse((recipe.run / "cleanup-attempt.json").exists())

    def test_short_and_application_timeouts_are_distinct(self):
        self.assertEqual(HOST.SHORT_TIMEOUT, 70)
        self.assertEqual(HOST.APPLICATION_TIMEOUT, 600)
        recipe = HOST.Recipe.__new__(HOST.Recipe)
        recipe.context = "fixture"
        calls = []
        recipe.call = lambda command, **kwargs: calls.append((command, kwargs))
        recipe.docker("info")
        recipe.docker("start", "--attach", "2"*64, receipt="application", timeout=HOST.APPLICATION_TIMEOUT, allow_failure=True)
        self.assertEqual([c[1]["timeout"] for c in calls], [70, 600])

    def test_failed_phpunit_or_preflight_has_terminal_receipt_and_safe_guard(self):
        for code in (1, 78):
            with self.subTest(code=code), tempfile.TemporaryDirectory(dir="/tmp") as name:
                run = Path(name)
                recipe, _ = execution_fixture(run, code)
                self.assertEqual(recipe.execute("first-case"), code)
                self.assertTrue((run / "execution-terminal.json").exists())
                self.assertFalse((run / "execution-ok.json").exists())
                recipe.guard()  # The real guard accepts the known nonzero exit.

    def test_unpersisted_auxiliary_uncertainty_never_returns_or_authorizes_cleanup(self):
        for code in (1, 78):
            for location in ("engine", "logs", "swallowed-logs"):
                with self.subTest(code=code, location=location), tempfile.TemporaryDirectory(dir="/tmp") as name:
                    run = Path(name)
                    recipe, calls = execution_fixture(run, code)
                    armed = {"value": False}
                    failures = []
                    real_engine, real_docker, real_collect = recipe.engine, recipe.docker, recipe.collect_logs
                    real_write = HOST.write_new
                    def timeout(command, **kwargs):
                        failures.append("auxiliary")
                        raise subprocess.TimeoutExpired(command, 70)
                    recipe.api["bounded_run"] = timeout
                    def write(path, data):
                        if path.name == "integrity-unknown.json":
                            failures.append("diagnostic")
                            raise OSError("fixture diagnostic unavailable before marker creation")
                        return real_write(path, data)
                    def engine():
                        if armed["value"] and location == "engine":
                            return recipe.bounded(["fixture-query"], timeout=70)
                        return real_engine()
                    def docker(*args, **kwargs):
                        if armed["value"] and location != "engine" and args[0] == "logs":
                            return recipe.bounded(["fixture-query"], timeout=70)
                        return real_docker(*args, **kwargs)
                    def collect(reason, services=("test-db", "test")):
                        if reason == "functional-failure": armed["value"] = True
                        try:
                            return real_collect(reason, services)
                        except HOST.IntegrityUnknown:
                            if location != "swallowed-logs": raise
                            return False  # Exercise execute's independent return barrier.
                    recipe.engine, recipe.docker, recipe.collect_logs = engine, docker, collect
                    with patch.dict(HOST.main.__globals__, {"Recipe": lambda: recipe, "write_new": write}):
                        with self.assertRaisesRegex(HOST.IntegrityUnknown, "^AUXILIARY_UNCERTAIN"):
                            HOST.main(["execute", str(run), "first-case"])
                    self.assertEqual(failures.count("auxiliary"), 1)
                    self.assertGreaterEqual(failures.count("diagnostic"), 1)
                    self.assertTrue(recipe.auxiliary_uncertain)
                    self.assertTrue((run / "execution-terminal.json").exists())
                    self.assertFalse((run / "integrity-unknown.json").exists())
                    self.assertFalse(list(run.glob("pending-*.json")))
                    before = list(calls)
                    for action in (recipe.disposition, recipe.guard, recipe.cleanup):
                        with self.assertRaises(HOST.IntegrityUnknown): action()
                    self.assertEqual(calls, before)
                    self.assertFalse(any(c[0] == "stop" or (len(c) > 1 and c[1] == "rm") for c in calls))
                    for receipt in ("execution-ok.json", "disposition.json", "cleanup-attempt.json", "cleanup-ok.json"):
                        self.assertFalse((run / receipt).exists())

    def test_pending_receipts_block_queries_execution_and_retirement(self):
        for source in ("memory", "durable"):
            for action in ("query", "execute", "collect_logs", "disposition", "guard", "cleanup"):
                with self.subTest(source=source, action=action), tempfile.TemporaryDirectory(dir="/tmp") as name:
                    recipe, _, _, _, _, calls = recipe_fixture()
                    recipe.run = Path(name)
                    if source == "memory": recipe.api["pending_receipts"] = lambda: ["fixture-pending"]
                    else: HOST.write_new(recipe.run / "pending-fixture.json", {"category": "fixture-pending"})
                    invoke = {
                        "query": lambda: recipe.call(["fixture-query"]),
                        "execute": lambda: recipe.execute("first-case"),
                        "collect_logs": lambda: recipe.collect_logs("fixture-pending"),
                        "disposition": recipe.disposition, "guard": recipe.guard, "cleanup": recipe.cleanup,
                    }[action]
                    with self.assertRaisesRegex(HOST.IntegrityUnknown, "^AUXILIARY_UNCERTAIN$"): invoke()
                    self.assertFalse(calls)
                    self.assertFalse((recipe.run / "docker-mutation-intent.json").exists())
                    self.assertFalse((recipe.run / "cleanup-attempt.json").exists())


class MountAndSelectionTests(unittest.TestCase):
    def test_actual_awk_program_with_in_process_mountinfo_fixture(self):
        source = (HERE / "b2-test-container-preflight.sh").read_text()
        program = source.split("awk '\n", 1)[1].split("\n' /proc/self/mountinfo", 1)[0]
        good = ("10 1 0:1 / /var/www ro - ext4 /backend rw\n"
                "11 1 0:2 / /var/www/storage/logs rw - ext4 /logs rw\n"
                "12 1 0:3 / /tmp rw - tmpfs tmpfs rw\n")
        cases = [(good, 0), (good.replace('/var/www ro', '/var/www rw'), 1),
                 (good.replace('/var/www/storage/logs', '/missing'), 1),
                 (good.replace('logs rw', 'logs ro'), 1), (good.replace('11 1', '10 1'), 1),
                 (good.replace('- tmpfs tmpfs', '- ext4 /shared'), 1),
                 (good + "13 1 0:4 / /var/www/vendor rw - ext4 /vendor rw\n", 1)]
        for fixture, code in cases:
            result = subprocess.run(["/usr/bin/awk", program], input=fixture, text=True, capture_output=True, check=False, env=ENV)
            self.assertEqual(result.returncode, code)

    def test_junit_exactly_one_method_and_no_skips_or_failures(self):
        case = '<testcase name="' + HOST.METHOD + '" classname="Tests.Feature.CupProtectedMutationTest"/>'
        good = '<testsuites><testsuite tests="1" failures="0" errors="0" skipped="0">' + case + '</testsuite></testsuites>'
        HOST.validate_junit(good)
        for bad in (good.replace(HOST.METHOD, 'other_method'), good.replace('tests="1"', 'tests="2"'),
                    good.replace(case, case + case), good.replace('/>', '><skipped/></testcase>'),
                    good.replace('/>', '><failure/></testcase>')):
            with self.assertRaises(HOST.Rejected): HOST.validate_junit(bad)

    def parser_copy(self, root):
        scripts, docker = root / "backend/scripts", root / "backend/docker"
        scripts.mkdir(parents=True)
        docker.mkdir()
        shutil.copyfile(HERE.parent / "scripts/run-tests.sh", scripts / "run-tests.sh")
        trace = root / "trace.jsonl"
        # Both tools are inert fixture stubs. The real gate is never copied.
        append = "import json,sys\nfrom pathlib import Path\nwith Path(" + repr(str(trace)) + ").open('a') as f: f.write(json.dumps(sys.argv[1:])+'\\n')\n"
        (docker / "b2-test-host-preflight.py").write_text(append + "sys.exit(0 if sys.argv[1:]==['admission'] else 96)\n")
        (docker / "test-stack-gate.py").write_text(append + "sys.exit(97)\n")
        return scripts / "run-tests.sh", trace

    def test_parser_extra_arguments_never_reach_even_fixture_gate(self):
        for args in (["--b2-first-case", "--filter=Other"], ["--b2-first-case", "other.php"],
                     ["--b2-first-case", "--preflight-only", "--testsuite=Feature"], ["--b2-other"]):
            with tempfile.TemporaryDirectory(dir="/tmp") as name:
                runner, trace = self.parser_copy(Path(name))
                self.assertTrue(runner.is_relative_to(Path(name)))
                result = subprocess.run(["/usr/bin/bash", str(runner), *args], capture_output=True, check=False, env=ENV)
                self.assertEqual(result.returncode, 64)
                self.assertFalse(trace.exists())

    def test_parser_accepted_forms_reach_only_stubs_in_correct_order(self):
        for args in (["--b2-first-case"], ["--b2-first-case", "--preflight-only"]):
            with tempfile.TemporaryDirectory(dir="/tmp") as name:
                runner, trace = self.parser_copy(Path(name))
                result = subprocess.run(["/usr/bin/bash", str(runner), *args], capture_output=True, check=False, env=ENV)
                self.assertEqual(result.returncode, 97)
                self.assertEqual([json.loads(s) for s in trace.read_text().splitlines()],
                    [["admission"], ["enter", "runner", "--", *args]])

    def flow_copy(self, root, scenario):
        runner, trace = self.parser_copy(root)
        docker = root / "backend/docker"
        for name in ("compose-isolation-guard.sh", "safe-compose-down.sh"):
            shutil.copyfile(HERE / name, docker / name)
            (docker / name).chmod(0o700)
        setup = "import json,os,sys\nfrom pathlib import Path\nscenario=" + repr(scenario) + "\n"
        setup += "trace=Path(" + repr(str(trace)) + ")\n"
        logger = "with trace.open('a') as f: f.write(json.dumps([tool,*sys.argv[1:]])+'\\n')\n"
        gate = setup + "tool='gate'\n" + logger
        gate += "if sys.argv[1]=='enter':\n"
        gate += "    env=dict(os.environ,GALOTXAS_TEST_STACK_FD='999',GALOTXAS_TEST_STACK_SESSION=" + repr(SESSION) + ")\n"
        gate += "    os.execve('/usr/bin/bash',['bash'," + repr(str(runner)) + ",*sys.argv[4:]],env)\n"
        gate += "sys.exit(0)\n"
        # sys.argv includes the stub filename; enter runner -- arguments start at 4.
        (docker / "test-stack-gate.py").write_text(gate)
        host = setup + "tool='host'\n" + logger
        host += "codes={'admission':0,'prepare':0,'execute':0,'local-disposition':20,'disposition':0,'guard':0,'cleanup':0}\n"
        host += "codes.update(scenario)\nsys.exit(codes[sys.argv[1]])\n"
        (docker / "b2-test-host-preflight.py").write_text(host)
        return runner, trace

    def test_real_b2_finish_maps_local_rejection_and_functional_results(self):
        cases = [({"admission": 78}, 78, None),
                 ({"prepare": 78, "local-disposition": 10}, 78, ["78", "0"]),
                 ({"execute": 1}, 1, ["1", "0"]), ({"execute": 78}, 78, ["78", "0"]),
                 ({}, 0, ["0", "0"]), ({"execute": 79}, 79, ["79", "1"]),
                 ({"disposition": 79}, 1, ["1", "1"])]
        for scenario, code, finish in cases:
            with self.subTest(scenario=scenario), tempfile.TemporaryDirectory(dir="/tmp") as name:
                runner, trace = self.flow_copy(Path(name), scenario)
                result = subprocess.run(["/usr/bin/bash", str(runner), "--b2-first-case"],
                    capture_output=True, check=False, env=ENV)
                self.assertEqual(result.returncode, code)
                events = [json.loads(s) for s in trace.read_text().splitlines()]
                finals = [e[2:] for e in events if e[:2] == ["gate", "finish"]]
                self.assertEqual(finals, [] if finish is None else [finish])
                if finish is None: self.assertTrue(all(e[0] == "host" for e in events))
                if scenario.get("execute") == 79:
                    self.assertFalse(any(e[:2] == ["host", "cleanup"] for e in events))

    def test_real_helper_guard_precedes_cleanup_and_rejects_without_mutation(self):
        for guard_code in (0, 78):
            with self.subTest(guard_code=guard_code), tempfile.TemporaryDirectory(dir="/tmp") as name:
                root = Path(name)
                runner, trace = self.flow_copy(root, {"execute": 1, "guard": guard_code})
                result = subprocess.run(["/usr/bin/bash", str(runner), "--b2-first-case"],
                    capture_output=True, check=False, env=ENV)
                self.assertEqual(result.returncode, 1)
                events = [json.loads(s) for s in trace.read_text().splitlines()]
                guard = next(i for i,e in enumerate(events) if e[:2] == ["host", "guard"])
                cleanup = [i for i,e in enumerate(events) if e[:2] == ["host", "cleanup"]]
                expected_pair = ["galotxas-test", str(root / "backend/docker/docker-compose.test.yml"),
                    str(root / "backend/docker/docker-compose.test-b2.yml")]
                self.assertEqual(events[guard][2:5], expected_pair)
                if guard_code:
                    self.assertFalse(cleanup)
                    self.assertNotIn(["gate", "phase", "CLEANING"], events)
                else:
                    self.assertEqual(len(cleanup), 1)
                    phase = events.index(["gate", "phase", "CLEANING"])
                    self.assertLess(guard, phase)
                    self.assertLess(phase, cleanup[0])
                    self.assertEqual(events[cleanup[0]][2:5], expected_pair)

    def test_ordinary_bodies_remain_byte_identical_to_baseline(self):
        for relative, anchor in (("backend/scripts/run-tests.sh", b'PROJECT_ROOT='),
                                 ("backend/docker/compose-isolation-guard.sh", b'TEMP_CONFIG=""'),
                                 ("backend/docker/safe-compose-down.sh", b'MODE="${1:-}"')):
            original = subprocess.check_output(["/usr/bin/git", "--no-optional-locks", "-c", "core.fsmonitor=false", "-C", str(ORIGIN_ROOT), "show", BASELINE + ":" + relative], env=ENV)
            current = (FIXTURE / relative).read_bytes()
            self.assertEqual(current[current.index(anchor):], original[original.index(anchor):])
        original_gate = subprocess.check_output(["/usr/bin/git", "--no-optional-locks", "-c", "core.fsmonitor=false", "-C", str(ORIGIN_ROOT), "show", BASELINE + ":backend/docker/test-stack-gate.py"], env=ENV)
        self.assertEqual((ORIGIN / "test-stack-gate.py").read_bytes(), original_gate)
        self.assertEqual(HOST.GATE.parent, HERE)
        self.assertIn(b'FIXTURE GATE', HOST.GATE.read_bytes())


if __name__ == "__main__":
    unittest.main()
