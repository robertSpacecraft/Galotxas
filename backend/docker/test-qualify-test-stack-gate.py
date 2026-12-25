#!/usr/bin/python3
"""Synthetic daemon only; real gate/kernel/PTY on private fixtures.

Run with /usr/bin/python3 -I -B this-file --work-root DIR --result-json FILE.
DIR must already exist outside the repository, with safe private ancestors.
There is no real Docker invocation, and no use of the operational control path.
"""

import sys

if not sys.flags.isolated or not sys.dont_write_bytecode:
    sys.exit(78)

import argparse
import base64
import copy
import contextlib
import ctypes
import datetime as dt
import hashlib
import io
import json
import os
import runpy
import shutil
import signal
import socket
import socketserver
import subprocess
import tarfile
import tempfile
import threading
import time
import unittest
from unittest import mock
from pathlib import Path


SOURCE = Path(__file__).with_name("qualify-test-stack-gate.py")
api = runpy.run_path(str(SOURCE), run_name="controller_under_test")
WORK = None
PROTECTED = Path.home() / ".local/state/galotxas-test-stack-control"
OBSERVED = []


def footprint():
    if not PROTECTED.exists():
        return None
    result = []
    for path in (PROTECTED, *sorted(PROTECTED.iterdir())):
        s = path.lstat()
        result.append((path.name, s.st_dev, s.st_ino, s.st_mode, s.st_uid, s.st_gid,
                       s.st_size, s.st_nlink, s.st_mtime_ns, s.st_ctime_ns))
    return result


DOUBLE = r'''import base64,ctypes,json,os,signal,socket,sys,termios,time,tty
from pathlib import Path
address=json.loads((Path(__file__).parent/'address.json').read_text())
def rpc(value):
 s=socket.socket(socket.AF_UNIX,socket.SOCK_STREAM);s.connect('\0'+address)
 s.sendall((json.dumps(value)+'\n').encode());f=s.makefile('rb');r=json.loads(f.readline());f.close();s.close()
 if r.get('code',0):
  print('DO_NOT_DISCLOSE_TOKEN_fixture',file=sys.stderr);sys.exit(r['code'])
 return r
args=sys.argv[1:]
host_selected=args[:1]==['--host'] or 'DOCKER_HOST' in os.environ
if args[:1]==['--host']:args=args[2:]
if args[:2]==['context','show'] and host_selected:
 print('default');sys.exit(0)
is_run=args[:1]==['run'] or (args[:1]==['compose'] and 'run' in args)
if not is_run:
 r=rpc({'args':args});sys.stdout.buffer.write(base64.b64decode(r['binary']) if 'binary'in r else r.get('out','').encode());sys.exit(0)
ctypes.CDLL(None).prctl(15,b'docker-compose' if args[0]=='compose' else b'docker',0,0,0)
r=rpc({'args':args});cid=r['id']
if '--cidfile'in args:
 path=Path(args[args.index('--cidfile')+1]);fd=os.open(path,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600);os.write(fd,(cid+'\n').encode());os.close(fd)
def leave(code):rpc({'internal':'exit','id':cid,'exit':code});sys.exit(code)
signal.signal(signal.SIGTERM,lambda *_:leave(143));signal.signal(signal.SIGINT,lambda *_:leave(130))
interactive='O1_INPUT' in args[-1]
if interactive:
 if not all(os.isatty(n)for n in (0,1,2)):sys.exit(96)
 saved=termios.tcgetattr(0);tty.setraw(0)
print('O1_READY',flush=True)
if interactive:
 try:
  line=b'';seen=False
  while True:
   b=os.read(0,1)
   if b==b'\x03':leave(130)
   if not seen:
    if b in (b'\n',b'\r'):
     if line!=b'o1':leave(65)
     print('O1_INPUT',flush=True);seen=True
    else:line+=b
 finally:
  if not r.get('dirty_terminal'):termios.tcsetattr(0,termios.TCSANOW,saved)
while True:
 r=rpc({'internal':'poll','id':cid})
 if r['status']!='running':sys.exit(r['exit'])
 time.sleep(.02)
'''


class Model:
    """The only double: Docker daemon/CLI responses, never gate functions."""
    def __init__(self):
        self.lock = threading.Lock()
        self.containers, self.networks, self.volumes = {}, {}, {}
        self.calls = []
        self.fail_queries = False
        self.fail_inventory = False
        self.fail_remove = False
        self.fail_remove_after_delete = False
        self.override_compose = {}
        self.context, self.endpoint, self.daemon_id = "synthetic", "unix:///fixture.sock", "fixture-daemon"
        self.override_image, self.override_container = {}, {}
        self.image_id = "sha256:" + "a" * 64
        self.lifetime = 2.5
        self.dirty_terminal = False
        busybox = b"\x7fELF" + b"synthetic busybox executable\n"
        loader = b"\x7fELF" + b"synthetic musl loader\n"
        self.proofs = {"bin/busybox": hashlib.sha256(busybox).hexdigest(),
                       "lib/ld-musl-x86_64.so.1": hashlib.sha256(loader).hexdigest()}
        layer_data = io.BytesIO()
        with tarfile.open(fileobj=layer_data, mode="w") as layer:
            for name, body in (("bin/busybox", busybox), ("lib/ld-musl-x86_64.so.1", loader)):
                info = tarfile.TarInfo(name); info.size = len(body); info.mode = 0o755
                layer.addfile(info, io.BytesIO(body))
            for name in ("bin/sh", "bin/sleep"):
                info = tarfile.TarInfo(name); info.type = tarfile.SYMTYPE
                info.linkname = "/bin/busybox"; layer.addfile(info)
        raw = layer_data.getvalue()
        self.layers = ["sha256:" + hashlib.sha256(raw).hexdigest()]
        archive_data = io.BytesIO()
        with tarfile.open(fileobj=archive_data, mode="w") as archive:
            for name, body in (("manifest.json", json.dumps([{"Layers": ["layer.tar"]}]).encode()),
                               ("layer.tar", raw)):
                info = tarfile.TarInfo(name); info.size = len(body); archive.addfile(info, io.BytesIO(body))
        self.archive = archive_data.getvalue()

    def request(self, request):
        with self.lock:
            if request.get("internal") == "exit":
                c = self.containers.get(request["id"])
                if c:
                    c.update(status="exited", exit=request["exit"])
                return {}
            if request.get("internal") == "poll":
                c = self.containers.get(request["id"])
                if c is None:
                    return {"status": "exited", "exit": 0}
                if time.monotonic() > c["deadline"]:
                    c.update(status="exited", exit=0)
                return {"status": c["status"], "exit": c["exit"]}
            args = request["args"]
            self.calls.append(args)
            if self.fail_queries:
                return {"code": 8}
            if self.fail_inventory and args[0] in {"ps", "network", "volume"}:
                return {"code": 8}
            out = self.handle(args)
            return out if isinstance(out, dict) else {"out": out}

    def handle(self, a):
        if a[:2] == ["context", "show"]:
            return self.context + "\n"
        if a[:2] == ["context", "inspect"]:
            return self.endpoint + "\n"
        if a[0] == "info":
            return json.dumps({"id": self.daemon_id, "os": "linux", "version": "fixture-engine"})
        if a[:2] == ["compose", "version"]:
            return "fixture-compose\n"
        if a[:2] == ["image", "inspect"]:
            return json.dumps(dict(id=self.image_id, os="linux", arch="amd64", size=10000,
                                   volumes=None, healthcheck=None, layers=self.layers,
                                   **self.override_image)) if not self.override_image else json.dumps(
                {**dict(id=self.image_id, os="linux", arch="amd64", size=10000,
                       volumes=None, healthcheck=None, layers=self.layers), **self.override_image})
        if a[:2] == ["image", "save"]:
            return {"binary": base64.b64encode(self.archive).decode()}
        if a[0] in {"ps", "network", "volume"}:
            kind = "container" if a[0] == "ps" else a[0]
            values = list({"container": self.containers, "network": self.networks,
                           "volume": self.volumes}[kind].values())
            if "--filter" in a:
                name = a[a.index("--filter") + 1][7:-1]  # name=^/NAME$
                values = [c for c in values if c["name"] == "/" + name]
            fmt = a[a.index("--format") + 1]
            if '"project"' in fmt:
                return "".join(json.dumps({"id": c["id"], "name": c["name"].lstrip("/"),
                    "project": c.get("project", ""),
                    "status": c.get("status", "") if kind == "container" else ""}) + "\n"
                               for c in values)
            return "".join(c["id"] + "\n" for c in values)
        if a[0] == "inspect":
            value = self.containers.get(a[-1])
            if not value:
                return {"code": 1}
            return json.dumps({k: v for k, v in value.items() if k not in {"exit", "deadline"}})
        if a[:2] == ["container", "stop"]:
            if a[-1] not in self.containers:
                return {"code": 1}
            self.containers[a[-1]].update(status="exited", exit=143)
            return a[-1] + "\n"
        if a[:2] == ["container", "rm"]:
            if self.fail_remove:
                return {"code": 8}
            value = self.containers.get(a[-1])
            if not value or value["status"] == "running":
                return {"code": 1}
            del self.containers[a[-1]]
            if self.fail_remove_after_delete:
                return {"code": 8}
            return a[-1] + "\n"
        if a[0] == "compose" and "config" in a:
            path = Path(a[a.index("--file") + 1])
            image = next(line.strip()[7:] for line in path.read_text().splitlines()
                         if line.strip().startswith("image: "))
            return json.dumps({"name":"galotxas-test","services":{"probe":{
                "image":image,"pull_policy":"never","network_mode":"none",
                "read_only":True,"user":"65534:65534", **self.override_compose}}})
        if a[0] == "run" or (a[0] == "compose" and "run" in a):
            name = a[a.index("--name") + 1]
            if any(c["name"] == "/" + name for c in self.containers.values()):
                return {"code": 125}
            labels = dict(a[i + 1].split("=", 1) for i, v in enumerate(a) if v == "--label")
            identifier = hashlib.sha256(name.encode()).hexdigest()
            value = dict(id=identifier, name="/" + name, image=self.image_id,
                created=dt.datetime.now(dt.timezone.utc).isoformat(), status="running", mount_count=0,
                user="65534:65534", project="galotxas-test", run=labels[api["RUN_LABEL"]],
                case=labels[api["CASE_LABEL"]], network="none", readonly=True, privileged=False,
                caps_add=None, caps_drop=["ALL"], security=["no-new-privileges:true"], ports={},
                devices=None, memory=64*1024*1024, swap=64*1024*1024, pids=16,
                cpus=250_000_000, restart="no", logging="none", exit=0,
                deadline=time.monotonic() + self.lifetime)
            value.update(self.override_container)
            self.containers[identifier] = value
            return {"id": identifier, "dirty_terminal": self.dirty_terminal}
        return {"code": 97}


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        try:
            response = self.server.model.request(json.loads(self.rfile.readline()))
        except Exception:
            response = {"code": 98}
        self.wfile.write((json.dumps(response) + "\n").encode())


class Rig:
    def __init__(self, case="inheritance", client="docker"):
        self.path = Path(tempfile.mkdtemp(prefix="probe-", dir=WORK))
        self.home = self.path / "home"; self.home.mkdir(mode=0o700)
        self.output = self.path / "output"; self.output.mkdir(mode=0o700)
        binary = self.path / "bin"; binary.mkdir(mode=0o700)
        token = "a0rg-probe-" + os.urandom(16).hex()
        api["exclusive"](binary / "address.json", token)
        api["exclusive"](binary / "double.py", DOUBLE, text=True)
        api["exclusive"](binary / "docker", '#!/usr/bin/bash\nexec /usr/bin/python3 -I -B "'
                         + str(binary / "double.py") + '" "$@"\n', text=True)
        (binary / "docker").chmod(0o700)
        self.model = Model()
        self.server = socketserver.UnixStreamServer("\0" + token, Handler)
        self.server.model = self.model
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.runtime = api["Runtime"](fixture_home=self.home, docker=binary / "docker",
                                     path=str(binary) + ":/usr/bin:/bin")
        self.settings = api["Settings"](self.model.context, self.model.endpoint, self.model.daemon_id,
                                        self.model.image_id, self.output, case, client)
        self.approved = dict(schema=1, context=self.settings.context, endpoint=self.settings.endpoint,
            daemon_id=self.settings.daemon_id, image_id=self.settings.image_id,
            root=str(self.output),
            gate_sha256=api["GATE_SHA256"], controller_sha256=api["digest"](SOURCE),
            repository_head=api["repository_snapshot"]()["head"],
            cases=list(api["SCENARIOS"]), expires_utc=(dt.datetime.now(dt.timezone.utc)
                + dt.timedelta(hours=1)).isoformat(), boundary="reserved-namespace",
            boundary_evidence_sha256="b"*64, image_files=self.model.proofs,
            allow_signals=["SIGINT", "SIGTERM", "SIGKILL"], allow_reconcile=True,
            allow_stop_remove=True)
        # Genuine gate filesystem setup on a fixture, not an alternative lock implementation.
        control = self.runtime.gate["Control"](self.home, create=True)
        try:
            control.open_lock(create=True)
        finally:
            control.close()
        self.probe = api["Probe"](self.settings, self.approved, runtime=self.runtime)

    def state(self):
        return json.loads((self.home / ".local/state/galotxas-test-stack-control/state.json").read_text())

    def prepare(self, **kwargs):
        # Unit-data preparation, not operational admission or a cached GO.
        # Full scenario executions always call Probe.preflight themselves.
        self.probe.journal = api["Journal"](self.output)
        return self.probe.prepare(self.probe.daemon.census(), **kwargs)

    def populate(self, spec):
        identifier = self.model.request({"args":api["launch_argv"](spec,self.runtime)[3:]})["id"]
        api["exclusive"](Path(spec["directory"])/"cid",identifier+"\n",text=True)
        api["claim"](spec,api["Daemon"](self.settings,self.runtime),identifier)
        return identifier

    def close(self):
        # Reap only processes created/receipted by this rig, including killed-owner orphans.
        seen = set()
        for receipt in reversed(self.probe.process_receipts):
            pid = receipt["pid"]
            if pid in seen:
                continue
            seen.add(pid)
            if self.runtime.identity(pid) == receipt:
                self.runtime.signal(receipt, signal.SIGKILL)
        for child in self.probe.children:
            try:
                child.wait(3)
                child.close()
            except (OSError, api["Rejected"]):
                pass
        for pid in seen:
            try:
                os.waitpid(pid, os.WNOHANG)
            except ChildProcessError:
                pass
        events=[]
        for path in sorted(self.output.glob('probe-*/event-*.json')):
            events.append(json.loads(path.read_text()))
        if events:
            OBSERVED.append({"fixture_case":self.settings.case,"client":self.settings.client,
                             "kind":"SYNTHETIC_ONLY","events":events,
                             "daemon_mutations":[c[:2]+[c[-1]]for c in self.model.calls
                                                  if c[:1]==["container"]]})
        self.server.shutdown(); self.server.server_close(); self.thread.join()
        shutil.rmtree(self.path)


class ProbeTests(unittest.TestCase):
    def setUp(self):
        self.before = footprint()
        self.rigs = []

    def tearDown(self):
        for rig in reversed(self.rigs):
            rig.close()
        self.assertEqual(self.before, footprint(), "OPERATIONAL_STATE_CHANGED")

    def rig(self, case="inheritance", client="docker"):
        rig = Rig(case, client); self.rigs.append(rig); return rig

    def reject(self, code, category, call, *args, **kwargs):
        with self.assertRaises(api["Rejected"]) as caught:
            call(*args, **kwargs)
        self.assertEqual((caught.exception.code, caught.exception.category), (code, category))
        ownership={"RESOURCE_ID_INVALID","CREATION_RECEIPT_MISSING","RESOURCE_PREEXISTING",
                   "RESOURCE_IDENTITY_MISMATCH","RECEIPT_CHANGED","MOUNTS_FORBIDDEN","PORTS_FORBIDDEN"}
        phases={"PROCESS_IDENTITY_CHANGED":"STOP","FOREIGN_RESOURCES_CHANGED":"OBSERVATION",
                "OBSERVATION_UNAVAILABLE":"OBSERVATION","STATE_INVALID":"STATE","FILE_UNSAFE":"PATH",
                "RECOVERY_SESSION_UNKNOWN":"RECOVERY","RECOVERY_PENDING":"RECOVERY"}
        expected_phase="OWNERSHIP" if category in ownership else phases.get(category,"PREFLIGHT")
        self.assertEqual(caught.exception.phase,expected_phase)
        OBSERVED.append({"negative": category, "code": code, "phase":expected_phase})

    def cli(self, *args, flags=True, env=None):
        command = ["/usr/bin/python3", *( ["-I", "-B"] if flags else []), str(SOURCE), *args]
        return subprocess.run(command, capture_output=True, timeout=25, env=env)

    def test_01_six_contracts_and_no_import_side_effect(self):
        p = self.cli("--describe")
        self.assertEqual(p.returncode, 0)
        contracts = json.loads(p.stdout)["scenarios"]
        self.assertEqual(set(contracts), {"exclusion", "inheritance", "supervisor-kill",
                                         "survivors", "tty", "recovery"})
        for value in contracts.values():
            self.assertEqual(set(value), {"preconditions", "resources", "expected", "codes",
                                          "evidence", "stop", "recovery"})

    def test_02_unknown_scenario_exact(self):
        p = self.cli("--describe", "--case", "DO_NOT_DISCLOSE_TOKEN")
        self.assertEqual((p.returncode, p.stderr),
                         (64, b"operational-gate-probe: SCENARIO_UNKNOWN phase=USAGE\n"))

    def test_03_no_arbitrary_command_option(self):
        p = self.cli("--execute", "--command", "DO_NOT_DISCLOSE_TOKEN")
        self.assertEqual((p.returncode, p.stderr),
                         (64, b"operational-gate-probe: ARGUMENTS_INVALID phase=USAGE\n"))

    def test_04_isolated_python_required(self):
        p = self.cli("--describe", flags=False)
        self.assertEqual((p.returncode, p.stderr, p.stdout), (78, b"", b""))

    def test_05_authorization_identity_exact(self):
        rig = self.rig(); value = copy.deepcopy(rig.approved); value["image_id"] = "sha256:" + "c"*64
        self.reject(2, "AUTH_IDENTITY_MISMATCH", api["authorization"], value, rig.settings)

    def test_06_expired_authorization_exact(self):
        rig = self.rig(); value = copy.deepcopy(rig.approved); value["expires_utc"] = "2000-01-01T00:00:00Z"
        self.reject(2, "AUTH_EXPIRED", api["authorization"], value, rig.settings)

    def test_07_boundary_unverified_exact(self):
        rig = self.rig(); value = copy.deepcopy(rig.approved); value["boundary_evidence_sha256"] = ""
        self.reject(2, "BOUNDARY_UNVERIFIED", api["authorization"], value, rig.settings)

    def test_08_recovery_permission_exact(self):
        rig = self.rig(); value = copy.deepcopy(rig.approved); value["allow_stop_remove"] = False
        self.reject(2, "RECOVERY_NOT_AUTHORIZED", api["authorization"], value, rig.settings)

    def test_09_signal_permission_exact(self):
        rig = self.rig("supervisor-kill"); value = copy.deepcopy(rig.approved); value["allow_signals"] = ["SIGTERM"]
        self.reject(2, "SIGNAL_NOT_AUTHORIZED", api["authorization"], value, rig.settings)

    def test_10_source_approval_exact(self):
        rig = self.rig(); value = copy.deepcopy(rig.approved); value["controller_sha256"] = "0"*64
        self.reject(2, "CONTROLLER_SOURCE_CHANGED", api["authorization"], value, rig.settings)

    def test_11_remote_endpoint_rejected(self):
        rig = self.rig(); s = api["Settings"]("x", "tcp://example:1234", "x", rig.model.image_id,
                                             rig.output, "exclusion", "docker")
        self.reject(2, "ENDPOINT_INVALID", s.validate)

    def test_12_root_in_repository_rejected(self):
        self.reject(2, "ROOT_IN_REPOSITORY", api["private_directory"], SOURCE.parent)

    def test_13_unique_identifiers_and_no_overwrite(self):
        rig = self.rig(); baseline = rig.probe.preflight(); rig.probe.journal = api["Journal"](rig.output)
        specs = [rig.probe.prepare(baseline, payload=False) for _ in range(20)]
        self.assertEqual(len({s["nonce"] for s in specs}), 20)
        self.assertTrue(all(s["name"].startswith("galotxas-test-o1-") for s in specs))
        path = Path(specs[0]["directory"]) / "spec.json"
        before = path.read_bytes()
        with self.assertRaises(FileExistsError): api["exclusive"](path, {})
        self.assertEqual(path.read_bytes(), before)

    def test_14_context_preflight_exact(self):
        rig = self.rig(); rig.model.context = "wrong"
        self.reject(2, "CONTEXT_MISMATCH", rig.probe.preflight)
        self.assertFalse(any(c[0] == "run" for c in rig.model.calls))

    def test_15_daemon_preflight_exact(self):
        rig = self.rig(); rig.model.daemon_id = "wrong"
        self.reject(2, "DAEMON_MISMATCH", rig.probe.preflight)

    def test_16_endpoint_preflight_exact(self):
        rig = self.rig(); rig.model.endpoint = "unix:///wrong.sock"
        self.reject(2, "ENDPOINT_MISMATCH", rig.probe.preflight)

    def test_17_image_mount_rejected_before_launch(self):
        rig = self.rig(); rig.model.override_image = {"volumes": {"/data": {}}}
        self.reject(2, "IMAGE_REJECTED", rig.probe.preflight)
        self.assertFalse(any(c[0] == "run" for c in rig.model.calls))

    def test_18_image_id_rejected_before_launch(self):
        rig = self.rig(); rig.model.override_image = {"id": "sha256:" + "0"*64}
        self.reject(2, "IMAGE_REJECTED", rig.probe.preflight)

    def test_19_image_tool_proof_rejected(self):
        rig = self.rig(); rig.probe.approval["image_files"]["bin/busybox"] = "0"*64
        self.reject(2, "IMAGE_EXECUTABLE_MISMATCH", rig.probe.preflight)

    def test_20_image_layer_proof_rejected(self):
        rig = self.rig(); rig.model.override_image = {"layers": ["sha256:" + "0"*64]}
        self.reject(2, "IMAGE_LAYERS_MISMATCH", rig.probe.preflight)

    def test_21_real_gate_rejects_corrupt_fixture(self):
        rig = self.rig(); p = rig.home / ".local/state/galotxas-test-stack-control/state.json"
        api["exclusive"](p, {"schema": 999}); before = p.read_bytes()
        self.reject(78, "STATE_INVALID", rig.probe.preflight)
        self.assertEqual(p.read_bytes(), before)

    def test_22_real_gate_permissions_rejected(self):
        rig = self.rig(); p = rig.home / ".local/state/galotxas-test-stack-control/stack.lock"
        p.chmod(0o644)
        self.reject(73, "FILE_UNSAFE", rig.probe.preflight)

    def test_23_preexisting_namespace_rejected(self):
        rig = self.rig(); rig.model.containers["1"*64] = {"id":"1"*64,"name":"/galotxas-test-old",
                                                           "project":"galotxas-test","status":"exited"}
        self.reject(2, "NAMESPACE_NOT_EMPTY", rig.probe.preflight)

    def test_24_qualified_resource_rejected(self):
        rig = self.rig(); rig.model.networks["1"*64] = {"id":"1"*64,"name":"galotxas-a0r-old",
                                                      "project":"galotxas-a0r-"+"a"*32}
        self.reject(2, "GATE_NOT_IDLE", rig.probe.preflight)

    def test_25_name_collision_guard_exact(self):
        rig = self.rig(); spec = rig.prepare()
        rig.model.containers["1"*64] = {"id":"1"*64,"name":"/"+spec["name"],
                                       "project":"galotxas-test","status":"exited"}
        self.reject(2, "NAME_COLLISION", api["guard_creation"], spec, rig.runtime)

    def test_26_revalidate_daemon_before_create(self):
        rig = self.rig(); spec = rig.prepare(); rig.model.daemon_id = "changed"
        self.reject(2, "DAEMON_MISMATCH", api["guard_creation"], spec, rig.runtime)

    def test_27_revalidate_foreign_resources(self):
        rig = self.rig(); spec = rig.prepare()
        rig.model.volumes["foreign"] = {"id":"foreign","name":"foreign","project":"other"}
        self.reject(3, "FOREIGN_RESOURCES_CHANGED", api["guard_creation"], spec, rig.runtime)

    def test_28_recipe_closed_docker(self):
        rig = self.rig(); spec = rig.prepare(); args = api["launch_argv"](spec, rig.runtime)
        self.assertIn("--pull=never", args); self.assertIn("--network=none", args)
        self.assertIn("--read-only", args); self.assertIn("--cap-drop=ALL", args)
        self.assertFalse(any(v in args for v in ("--build", "--privileged", "-v", "--volume", "--mount", "-p")))
        self.assertEqual(args[-1], api["NORMAL"])

    def test_29_recipe_closed_compose(self):
        rig = self.rig(client="compose"); spec = rig.prepare(); args = api["launch_argv"](spec, rig.runtime)
        self.assertIn("--no-build", args); self.assertEqual(args[args.index("--pull")+1], "never")
        self.assertNotIn("down", args); self.assertNotIn("up", args)
        text = api["compose_text"](spec)
        self.assertNotIn("volumes:", text); self.assertNotIn("build:", text); self.assertNotIn("ports:", text)

    def test_30_unreceipted_resource_not_removed(self):
        rig = self.rig(client="compose"); spec = rig.prepare()
        self.reject(3, "CREATION_RECEIPT_MISSING", api["cleanup"], spec, rig.runtime)
        self.assertFalse(any(c[:2] == ["container", "rm"] for c in rig.model.calls))

    def test_31_arbitrary_resource_id_rejected(self):
        rig = self.rig(); spec = rig.prepare(); api["exclusive"](Path(spec["directory"])/"cid", "--all\n", text=True)
        self.reject(3, "RESOURCE_ID_INVALID", api["cleanup"], spec, rig.runtime)

    def test_32_preexisting_resource_not_claimed(self):
        rig = self.rig(); spec = rig.prepare(); value = {"id":"1"*64,"name":"/"+spec["name"],
            "project":"galotxas-test","run":spec["nonce"],"case":spec["case"],"image":spec["image_id"]}
        spec["baseline"]["container"].append("1"*64)
        self.reject(3, "RESOURCE_PREEXISTING", api["expected_resource"], spec, value)

    def test_33_mount_policy_exact(self):
        self.reject(3, "MOUNTS_FORBIDDEN", api["resource_policy"], {"mount_count": 1})

    def test_34_ports_policy_exact(self):
        self.reject(3, "PORTS_FORBIDDEN", api["resource_policy"], {"mount_count": 0,"ports":{"80":[{}]}})

    def test_35_unknown_action_never_cleans_globally(self):
        rig = self.rig(); spec = rig.prepare()
        for action in ("prune", "down", "rm-all"):
            stderr=io.StringIO()
            with contextlib.redirect_stderr(stderr):
                code = api["helper_entry"](Path(spec["directory"])/"spec.json", rig.runtime, action)
            self.assertEqual(code,64)
            self.assertEqual(stderr.getvalue(),"operational-gate-probe: ACTION_INVALID phase=USAGE\n")
        self.assertFalse(any(c[0] in {"system","prune","down"} for c in rig.model.calls))

    def test_36_process_generation_rejected(self):
        rig = self.rig(); receipt = rig.runtime.identity(os.getpid()); receipt["start"] += 1
        self.reject(3,"PROCESS_IDENTITY_CHANGED",rig.runtime.signal,receipt,signal.SIGKILL)

    def test_37_daemon_errors_sanitized(self):
        rig = self.rig(); rig.model.fail_queries = True
        with self.assertRaises(api["Rejected"]) as caught:rig.probe.preflight()
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (3,"DAEMON_QUERY_FAILED","OBSERVATION"))
        self.assertNotIn("DO_NOT_DISCLOSE",caught.exception.diagnostic())

    def test_38_gate_real_exclusion_and_state(self):
        rig = self.rig("exclusion","compose")
        self.assertEqual(rig.probe.execute(),0)
        self.assertEqual(rig.state()["status"],"COMPLETED")

    def test_39_gate_real_inheritance_docker(self):
        rig = self.rig("inheritance")
        self.assertEqual(rig.probe.execute(),0)
        self.assertFalse(rig.model.containers)

    def test_40_gate_real_inheritance_compose(self):
        rig = self.rig("inheritance","compose")
        self.assertEqual(rig.probe.execute(),0)

    def test_41_gate_real_sigkill_and_surviving_container(self):
        rig = self.rig("supervisor-kill","compose"); rig.model.lifetime = 25
        self.assertEqual(rig.probe.execute(),0)
        self.assertEqual(rig.state()["status"],"IDLE")

    def test_42_gate_real_survivors_and_finish_code(self):
        rig = self.rig("survivors")
        self.assertEqual(rig.probe.execute(),0)
        self.assertEqual(rig.state()["status"],"IDLE")

    def test_43_gate_real_pty_ctrl_c(self):
        rig = self.rig("tty","compose")
        self.assertEqual(rig.probe.execute(),0)
        self.assertEqual((rig.state()["result"],rig.state()["reason"]),(130,"INTERRUPTED"))

    def test_44_gate_real_reconcile_safety(self):
        rig = self.rig("recovery"); rig.model.lifetime = 25
        self.assertEqual(rig.probe.execute(),0)
        self.assertEqual(rig.state()["status"],"IDLE")

    def test_45_real_sigterm_status_preserved(self):
        rig = self.rig(); spec = rig.prepare(payload=False,hold=True)
        fd = os.open(Path(spec["directory"])/"release",os.O_RDWR|os.O_NONBLOCK)
        try:
            child,_ = rig.probe.spawn(spec)
            child.until(lambda:(Path(spec["directory"])/"body.ready").exists())
            rig.runtime.signal(rig.runtime.identity(child.pid),signal.SIGTERM)
            self.assertEqual(child.wait(),143)
            self.assertEqual((rig.state()["status"],rig.state()["result"]),("COMPLETED",143))
        finally:os.close(fd)

    def test_46_real_sigint_status_preserved(self):
        rig = self.rig(); spec = rig.prepare(payload=False,hold=True)
        fd = os.open(Path(spec["directory"])/"release",os.O_RDWR|os.O_NONBLOCK)
        try:
            child,_ = rig.probe.spawn(spec)
            child.until(lambda:(Path(spec["directory"])/"body.ready").exists())
            rig.runtime.signal(rig.runtime.identity(child.pid),signal.SIGINT)
            self.assertEqual(child.wait(),130)
            self.assertEqual((rig.state()["status"],rig.state()["result"]),("COMPLETED",130))
        finally:os.close(fd)

    def test_47_preflight_mandatory_at_execute(self):
        rig=self.rig();rig.model.context="changed"
        self.reject(2,"CONTEXT_MISMATCH",rig.probe.execute)
        self.assertFalse(any(c[0]in {"run","container"} for c in rig.model.calls))

    def test_48_authorization_bound_to_artifact_root(self):
        rig=self.rig();value=copy.deepcopy(rig.approved);value["root"]="/elsewhere"
        self.reject(2,"AUTH_IDENTITY_MISMATCH",api["authorization"],value,rig.settings)

    def test_49_foreign_session_cannot_be_reconciled(self):
        rig=self.rig("exclusion");self.assertEqual(rig.probe.execute(),0)
        before=rig.runtime.fingerprint()
        rig.probe.session="f"*32
        self.reject(3,"RECOVERY_SESSION_UNKNOWN",rig.probe.reconcile)
        self.assertEqual(rig.runtime.fingerprint(),before)

    def test_50_recovery_acts_only_on_owned_id(self):
        rig=self.rig();foreign="f"*64
        rig.model.networks[foreign]={"id":foreign,"name":"foreign_network","project":"other"}
        spec=rig.prepare();identifier=rig.populate(spec)
        self.assertEqual(api["cleanup"](spec,rig.runtime),0)
        self.assertNotIn(identifier,rig.model.containers)
        self.assertIn(foreign,rig.model.networks)
        mutations=[c for c in rig.model.calls if c[:1]==["container"]]
        self.assertEqual([c[-1]for c in mutations],[identifier,identifier])

    def test_51_changed_labels_never_removed(self):
        rig=self.rig();spec=rig.prepare();identifier=rig.populate(spec)
        rig.model.containers[identifier]["run"]="foreign"
        self.reject(3,"RESOURCE_IDENTITY_MISMATCH",api["cleanup"],spec,rig.runtime)
        self.assertFalse(any(c[:1]==["container"]for c in rig.model.calls))

    def test_52_inventory_failure_preserves_gate_code(self):
        rig=self.rig();rig.model.fail_inventory=True
        self.reject(76,"OBSERVATION_UNAVAILABLE",rig.runtime.inventory,rig.settings)

    def test_53_finish_failed_observation_persists_error(self):
        rig=self.rig();spec=rig.prepare(payload=False,hold=True)
        fd=os.open(Path(spec["directory"])/"release",os.O_RDWR|os.O_NONBLOCK)
        try:
            child,_=rig.probe.spawn(spec)
            child.until(lambda:(Path(spec["directory"])/"body.ready").exists())
            rig.model.fail_inventory=True
            os.write(fd,b"release\n")
            self.assertEqual(child.wait(),76)
            self.assertEqual((rig.state()["status"],rig.state()["reason"]),("ERROR","OBSERVATION_FAILED"))
            rig.model.fail_inventory=False
            self.assertEqual(rig.runtime.invoke_gate(rig.settings,["reconcile"])["code"],0)
        finally:os.close(fd)

    def test_54_compose_mounts_rejected_before_launch(self):
        rig=self.rig(client="compose");spec=rig.prepare()
        rig.model.override_compose={"volumes":[{"type":"bind","source":"/secret","target":"/data"}]}
        self.reject(2,"COMPOSE_CONFIG_REJECTED",api["guard_creation"],spec,rig.runtime)
        self.assertFalse(any(c[0]=="compose"and"run"in c for c in rig.model.calls))

    def test_55_already_removed_id_is_verified_not_assumed(self):
        rig=self.rig();spec=rig.prepare();identifier=rig.populate(spec)
        del rig.model.containers[identifier]
        self.assertEqual(api["cleanup"](spec,rig.runtime),0)
        self.assertFalse(any(c[:1]==["container"]for c in rig.model.calls))

    def test_56_cleanup_failure_keeps_incomplete(self):
        rig=self.rig();rig.model.fail_remove=True
        self.reject(3,"RECOVERY_PENDING",rig.probe.execute)
        self.assertEqual((rig.state()["status"],rig.state()["reason"]),("INCOMPLETE","CLEANUP_FAILED"))
        self.assertTrue(rig.model.containers)

    def test_57_partial_cleanup_does_not_convert_failure_to_success(self):
        rig=self.rig();rig.model.fail_remove_after_delete=True
        with self.assertRaises(api["Rejected"])as caught:rig.probe.execute()
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (1,"CLIENT_EXIT_MISMATCH","SCENARIO"))
        self.assertEqual(rig.state()["status"],"IDLE")
        self.assertFalse(rig.model.containers)

    def test_58_operational_cli_refuses_uncommitted_checkout(self):
        snapshot=api["repository_snapshot"]()
        # Deliberately dirty input exercises this policy after any future commit.
        # Actual source identity remains bound by authorization/digest receipts.
        dirty=dict(snapshot,status="?? backend/docker/qualify-test-stack-gate.py")
        self.reject(2,"REPOSITORY_NOT_READY",api["repository_policy"],dirty,snapshot["head"])
        api["repository_policy"](dict(snapshot,status=""),snapshot["head"])
        rig=self.rig()
        self.assertEqual(rig.approved["controller_sha256"],api["digest"](SOURCE))
        self.assertEqual(rig.approved["repository_head"],snapshot["head"])

    def test_59_inspect_real_gate_has_no_state_side_effect(self):
        rig=self.rig("exclusion");self.assertEqual(rig.probe.execute(),0)
        before=rig.runtime.fingerprint()
        self.assertEqual(rig.probe.inspect()["assessment"],"IDLE")
        self.assertEqual(before,rig.runtime.fingerprint())

    def test_60_ephemeral_artifacts_do_not_enter_repository(self):
        rig=self.rig();spec=rig.prepare(payload=False)
        self.assertNotIn(api["REPOSITORY"],Path(spec["directory"]).parents)
        self.assertNotIn(api["REPOSITORY"],rig.home.parents)

    def test_61_operational_control_is_not_an_artifact_root(self):
        self.reject(2,"ROOT_IN_CONTROL",api["private_directory"],PROTECTED)

    def test_62_git_environment_cannot_spoof_repository(self):
        with mock.patch.dict(os.environ,PATH="/not-a-command-path",GIT_DIR="/DO_NOT_DISCLOSE_TOKEN"):
            self.reject(2,"REPOSITORY_IDENTITY_MISMATCH",api["repository_preflight"],"0"*40)

    def test_63_real_home_validation_preserves_gate_rejection(self):
        code=("import runpy; m=runpy.run_path("+repr(str(SOURCE))+",run_name='fixture'); "
              "r=m['Runtime']();\ntry:r.validate_home()\n"
              "except m['Rejected'] as exc:\n print(exc.diagnostic()); raise SystemExit(exc.code)")
        p=subprocess.run(["/usr/bin/python3","-I","-B","-c",code],capture_output=True,
                         env=dict(os.environ,HOME="/not-the-passwd-home"),timeout=5)
        self.assertEqual((p.returncode,p.stdout),(73,b"operational-gate-probe: HOME_INVALID phase=PATH\n"))

    def test_64_proc_capability_before_any_workload(self):
        rig=self.rig("inheritance")
        try:
            rig.probe.preflight()
        except api["Rejected"] as exc:
            self.assertEqual((exc.code,exc.category,exc.phase),
                             (2,"PROC_ATTRIBUTION_INCOMPLETE","PREFLIGHT"))
            OBSERVED.append({"proc_capability":"NO_GO_NATIVE","code":exc.code,
                             "category":exc.category,"resource_created":False})
        else:
            OBSERVED.append({"proc_capability":"READY_NATIVE","negative":"NOT_EXERCISED"})
        self.assertFalse(rig.probe.specs)
        self.assertFalse(rig.model.containers)
        self.assertFalse(any(c[0]in {"run","container"}for c in rig.model.calls))
        self.assertFalse(list(rig.output.glob("proc-capability-*")))

    def test_65_exclusion_does_not_require_global_attribution(self):
        rig=self.rig("exclusion")
        self.assertEqual(rig.probe.execute(),0)
        self.assertFalse(any(c[0]in {"run","container"}for c in rig.model.calls))
        self.assertFalse(list(rig.output.glob("proc-capability-*")))

    def test_66_terminal_mutation_observed_before_restoration(self):
        command=["/usr/bin/python3","-I","-B","-c",
                 "import termios; a=termios.tcgetattr(0); a[3] ^= termios.ECHO; "
                 "termios.tcsetattr(0,termios.TCSANOW,a)"]
        child=api["Child"](command,{"PATH":"/usr/bin:/bin"},terminal=True)
        try:
            self.assertEqual(child.wait(),0)
        finally:child.close()
        self.assertFalse(child.terminal_unchanged)
        self.assertTrue(child.terminal_restored)

    def test_67_tty_scenario_detects_dirty_docker_client(self):
        rig=self.rig("tty");rig.model.dirty_terminal=True
        with self.assertRaises(api["Rejected"])as caught:rig.probe.execute()
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (1,"TERMINAL_CHANGED_BY_CLIENT","SCENARIO"))
        self.assertFalse(rig.model.containers)
        self.assertTrue(rig.probe.children[0].terminal_restored)

    def test_68_cleanup_body_failure_is_never_retried(self):
        rig=self.rig();spec=rig.prepare();rig.model.fail_remove=True
        child,_=rig.probe.spawn(spec);rig.probe.ready(spec,child)
        self.assertEqual(child.wait(),1)
        before=sum(c[:2]==["container","rm"]for c in rig.model.calls)
        self.assertEqual(before,1)
        with self.assertRaises(api["Rejected"])as caught:rig.probe.recover()
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (3,"FOREIGN_RESOURCES_CHANGED","OBSERVATION"))
        self.assertEqual(before,sum(c[:2]==["container","rm"]for c in rig.model.calls))
        self.assertFalse((Path(spec["directory"])/"observer-cleanup.started").exists())

    def test_69_recovery_waits_for_body_single_cleaner(self):
        rig=self.rig();rig.model.lifetime=.4;spec=rig.prepare()
        child,_=rig.probe.spawn(spec);rig.probe.ready(spec,child)
        rig.probe.recover()
        self.assertIsNotNone(child.poll())
        self.assertEqual(sum(c[:2]==["container","rm"]for c in rig.model.calls),1)
        self.assertTrue((Path(spec["directory"])/"body-cleanup.started").exists())
        self.assertFalse((Path(spec["directory"])/"observer-cleanup.started").exists())

    def test_70_non_tty_supervisor_has_own_session(self):
        child=api["Child"](["/usr/bin/sleep",".1"],{"PATH":"/usr/bin:/bin"})
        try:
            self.assertEqual(os.getsid(child.pid),child.pid)
            self.assertNotEqual(os.getpgid(child.pid),os.getpgrp())
            self.assertEqual(child.wait(),0)
        finally:child.close()

    def test_71_signal_during_recovery_is_recorded(self):
        rig=self.rig("exclusion")
        with self.assertRaises(api["Rejected"])as caught:rig.probe.interruption(signal.SIGTERM,None)
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (143,"CONTROLLER_INTERRUPTED","CONTROL"))
        rig.probe.recovering=True
        rig.probe.interruption(signal.SIGINT,None)
        rig.probe.interruption(signal.SIGTERM,None)
        self.assertEqual(rig.probe.deferred_signals,[signal.SIGINT,signal.SIGTERM])

    def test_72_namespace_uses_independent_reference(self):
        facts=api["namespace_facts"]()
        reference=copy.deepcopy(facts);reference["pid"]=[4,123]
        with self.assertRaises(api["Rejected"])as caught:api["namespace_policy"](facts,reference)
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (78,"OPERATIONAL_NAMESPACE_UNVERIFIED","PREFLIGHT"))

    def test_73_operational_cli_refuses_private_namespace(self):
        # Always launch a real nested PID/user namespace, even in the host run.
        rig=self.rig("exclusion");path=rig.output/"approval.json"
        api["exclusive"](path,rig.approved)
        command=["/usr/bin/unshare","--user","--map-root-user","--pid","--fork","--mount-proc",
                 "/usr/bin/python3","-I","-B",str(SOURCE),"--execute","--case","exclusion",
                 "--expected-context",rig.settings.context,"--endpoint",rig.settings.endpoint,
                 "--expected-daemon-id",rig.settings.daemon_id,"--image-id",rig.settings.image_id,
                 "--root",str(rig.output),"--authorization",str(path)]
        p=subprocess.run(command,capture_output=True,timeout=25)
        self.assertEqual((p.returncode,p.stderr),(78,
                         b"operational-gate-probe: OPERATIONAL_NAMESPACE_UNVERIFIED phase=PREFLIGHT\n"))
        self.assertFalse(rig.model.calls)
        self.assertFalse(list(rig.output.glob("probe-*")))

    def test_74_non_exclusion_operational_cases_remain_blocked(self):
        api["operational_case"]("exclusion","docker")
        for case in api["SCENARIOS"]:
            if case!="exclusion":
                self.reject(2,"SCENARIO_NOT_QUALIFIED",api["operational_case"],case,"docker")
        self.reject(2,"SCENARIO_NOT_QUALIFIED",api["operational_case"],"exclusion","compose")

    def test_75_context_query_ignores_host_override(self):
        rig=self.rig("exclusion")
        self.assertEqual(rig.probe.daemon.query(["context","show"]).strip(),"default")
        self.assertEqual(rig.probe.daemon.identity()["id"],rig.settings.daemon_id)

    def test_76_clock_skew_does_not_define_ownership(self):
        rig=self.rig();spec=rig.prepare();identifier=rig.populate(spec)
        value=rig.model.containers[identifier]
        value["created"]="2000-01-01T00:00:00+00:00"
        self.assertEqual(api["expected_resource"](spec,value),identifier)
        # The creation timestamp in the receipt is still immutable afterwards.
        self.reject(3,"RECEIPT_CHANGED",api["owned"],spec,rig.probe.daemon)

    def test_77_observer_cleanup_has_no_retry_after_failure(self):
        rig=self.rig();spec=rig.prepare(retain=True);rig.populate(spec)
        rig.model.fail_remove=True
        with self.assertRaises(api["Rejected"])as caught:rig.probe.observer_cleanup(spec)
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (3,"DAEMON_QUERY_FAILED","OBSERVATION"))
        count=sum(c[:2]==["container","rm"]for c in rig.model.calls)
        with self.assertRaises(api["Rejected"])as caught:rig.probe.observer_cleanup(spec)
        self.assertEqual((caught.exception.code,caught.exception.category,caught.exception.phase),
                         (3,"FOREIGN_RESOURCES_CHANGED","OBSERVATION"))
        self.assertEqual(count,sum(c[:2]==["container","rm"]for c in rig.model.calls))

    def test_78_ambiguous_endpoint_environment_is_rejected(self):
        keys=("DOCKER_HOST","DOCKER_CONTEXT","DOCKER_TLS_VERIFY","DOCKER_CERT_PATH","DOCKER_CONFIG")
        with mock.patch.dict(os.environ,{},clear=True):
            api["docker_selection"]()
            for key in keys:
                with mock.patch.dict(os.environ,{key:"DO_NOT_DISCLOSE_TOKEN"}):
                    self.reject(2,"DOCKER_SELECTION_AMBIGUOUS",api["docker_selection"])

    def controller_interruption(self, number):
        rig=self.rig("exclusion")
        approval=rig.output/"approval.json";api["exclusive"](approval,rig.approved)
        code=("import runpy,sys; from pathlib import Path; "
              f"m=runpy.run_path({str(SOURCE)!r},run_name='fixture'); "
              f"r=m['Runtime'](fixture_home={str(rig.home)!r},docker={rig.runtime.docker!r},"
              f"path={rig.runtime.path!r}); "
              f"s=m['Settings']({rig.settings.context!r},{rig.settings.endpoint!r},"
              f"{rig.settings.daemon_id!r},{rig.settings.image_id!r},Path({str(rig.output)!r}),"
              "'exclusion','docker'); "
              f"p=m['Probe'](s,m['read_json'](Path({str(approval)!r})),runtime=r)\n"
              "try:sys.exit(p.execute())\nexcept m['Rejected'] as e:\n"
              " print(e.diagnostic(),file=sys.stderr);sys.exit(e.code)\n")
        child=api["Child"](["/usr/bin/python3","-I","-B","-c",code],dict(os.environ))
        rig.probe.children.append(child)
        rig.probe.process_receipts.append(rig.runtime.identity(child.pid))
        def admitted():
            events=[]
            for path in rig.output.glob("probe-*/event-*.json"):
                try:events.append(json.loads(path.read_text()))
                except json.JSONDecodeError:pass  # Writer may still be filling a new record.
            return any(e["event"]=="contender_exit"and e["role"]=="helper"
                       and e["code"]==75 for e in events)
        child.until(admitted,seconds=15)
        rig.runtime.signal(rig.runtime.identity(child.pid),number)
        self.assertEqual(child.wait(),128+number)
        self.assertIn(b"CONTROLLER_INTERRUPTED phase=CONTROL",child.buffer)
        self.assertEqual(rig.probe.inspect()["assessment"],"IDLE")
        self.assertFalse(any(c[0]in {"run","container"}for c in rig.model.calls))

    def test_79_real_controller_sigterm_recovers_own_body(self):
        self.controller_interruption(signal.SIGTERM)

    def test_80_real_controller_sigint_recovers_own_body(self):
        self.controller_interruption(signal.SIGINT)

    def session_fixture(self):
        rig = self.rig('exclusion')
        receipt = dict(pid=99999999, start=1,
                       boot=Path('/proc/sys/kernel/random/boot_id').read_text().strip())
        child = mock.Mock(pid=receipt['pid'], receipt=receipt, role='runner')
        child.poll.return_value = None
        rig.probe.children.append(child)
        # This is unit data, never a launched process or an operational state.
        self.addCleanup(rig.probe.children.remove, child)
        state = dict(schema=1, session='a' * 32, owner=receipt, mode='runner',
                     project=api['PROJECT'], status='RUNNING', result=None,
                     cleanup=None, reason='EXECUTION', sequence=2)
        identity = mock.patch.object(rig.runtime, 'identity', return_value=receipt)
        inspect = mock.patch.object(rig.probe, 'inspect', return_value={'persistent': state})
        identity.start(); observed = inspect.start()
        self.addCleanup(identity.stop); self.addCleanup(inspect.stop)
        return rig, child, state, observed

    def ownership_rejected(self, rig, child):
        with self.assertRaises(api['Rejected']) as caught:
            rig.probe.capture_session(child)
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (3, 'SESSION_OWNERSHIP_UNVERIFIED', 'RECOVERY'))
        self.assertIsNone(rig.probe.session)
        self.assertEqual(rig.probe.owned_sessions, {})

    def test_81_owned_session_attested(self):
        rig, child, state, observed = self.session_fixture()
        self.assertEqual(rig.probe.capture_session(child), state)
        self.assertEqual(rig.probe.owned_sessions[state['session']]['owner'], child.receipt)

    def test_82_replaced_session_not_adopted(self):
        rig, child, state, observed = self.session_fixture()
        state.update(session='f' * 32, owner=dict(state['owner'], pid=88888888))
        self.ownership_rejected(rig, child)

    def test_83_foreign_owner_generation_not_adopted(self):
        rig, child, state, observed = self.session_fixture()
        state['owner'] = dict(state['owner'], start=2)
        self.ownership_rejected(rig, child)

    def test_84_terminated_owner_not_adopted(self):
        rig, child, state, observed = self.session_fixture(); child.poll.return_value = 0
        self.ownership_rejected(rig, child); observed.assert_not_called()

    def test_85_timeout_then_foreign_admission_not_adopted(self):
        rig, child, state, observed = self.session_fixture()
        def timed_out_snapshot():
            child.poll.return_value = 142
            return {'persistent': dict(state, session='f' * 32,
                                       owner=dict(state['owner'], pid=88888888))}
        observed.side_effect = timed_out_snapshot
        self.ownership_rejected(rig, child)

    def test_86_incomplete_identity_not_adopted(self):
        rig, child, state, observed = self.session_fixture()
        child.receipt = {'pid': child.pid, 'start': 1}
        self.ownership_rejected(rig, child); observed.assert_not_called()

    def test_87_owner_disappears_during_inspection(self):
        rig, child, state, observed = self.session_fixture()
        rig.runtime.identity.side_effect = [child.receipt, None]
        self.ownership_rejected(rig, child)

    def test_88_unlaunched_process_not_adopted(self):
        rig, child, state, observed = self.session_fixture()
        stranger = mock.Mock(pid=child.pid, receipt=child.receipt, role='runner')
        self.ownership_rejected(rig, stranger); observed.assert_not_called()

    def test_89_recovery_always_passes_attested_expectation(self):
        rig, child, state, observed = self.session_fixture(); rig.probe.capture_session(child)
        observed.reset_mock()
        with mock.patch.object(rig.probe.daemon, 'identity'), mock.patch.object(
                rig.runtime, 'invoke_gate', return_value={'code': 0, 'category': None,
                                                         'phase': None, 'value': None}) as invoke:
            rig.probe.reconcile()
        args = invoke.call_args.args[1]
        self.assertEqual(args[:2], ['reconcile', '--expected'])
        self.assertEqual(json.loads(args[2]), rig.probe.owned_sessions[state['session']])
        observed.assert_not_called()

    def test_90_raced_gate_state_preserved_by_controller(self):
        rig = self.rig('exclusion')
        g = rig.runtime.gate
        owner = dict(pid=99999999, start=1,
                     boot=Path('/proc/sys/kernel/random/boot_id').read_text().strip())
        control = g['Control'](rig.home); control.open_lock(); control.acquire()
        state = dict(g['initial'](), status='INCOMPLETE', owner=owner)
        control.write(state); control.close()
        proof = {key: state[key] for key in ('session', 'owner', 'mode', 'project')}
        rig.probe.session = state['session']; rig.probe.owned_sessions[state['session']] = proof
        original = rig.runtime.invoke_gate
        snapshots = []
        def replaced(settings, args):
            c = g['Control'](rig.home); c.open_lock(); c.acquire()
            foreign = dict(c.read(), session='f' * 32); c.write(foreign); c.close()
            snapshots.append(rig.runtime.fingerprint())
            return original(settings, args)
        with mock.patch.object(rig.runtime, 'invoke_gate', side_effect=replaced):
            with self.assertRaises(api['Rejected']) as caught: rig.probe.reconcile()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'RECOVERY_SESSION_MISMATCH', 'RECONCILE'))
        self.assertEqual(snapshots[0], rig.runtime.fingerprint())
        self.assertFalse(any(c[0] in {'run', 'container'} for c in rig.model.calls))

    def test_91_pending_auxiliaries_survive_recovery_diagnostic(self):
        rig = self.rig('exclusion')
        pending = [{'pid': 99999999, 'identity': None, 'reason': 'AUXILIARY_SURVIVED'}]
        error = api['Rejected'](76, 'AUXILIARY_SURVIVED', 'OBSERVATION', pending)
        with mock.patch.object(rig.probe, 'preflight', return_value={}), mock.patch.object(
                rig.probe, 'run_case', side_effect=error), mock.patch.object(
                rig.probe, 'recover', side_effect=error):
            with self.assertRaises(api['Rejected']) as caught: rig.probe.execute()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (3, 'RECOVERY_PENDING', 'RECOVERY'))
        self.assertIn(pending[0], caught.exception.pending)
        records = [json.loads(p.read_bytes()) for p in rig.output.glob('probe-*/event-*.json')]
        self.assertTrue(any(r.get('pending_processes') == pending for r in records))

    def test_92_operational_runtime_forbids_other_signals(self):
        rig = self.rig('exclusion'); rig.runtime.fixture_home = None
        with self.assertRaises(api['Rejected']) as caught:
            rig.runtime.signal({'pid': os.getpid()}, signal.SIGKILL)
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (3, 'SIGNAL_NOT_AUTHORIZED', 'STOP'))

    def test_93_simulated_docker_timeout_uses_term_without_kill(self):
        rig = self.rig('exclusion'); g = rig.runtime.gate
        process = mock.Mock(pid=123, stdin=None, stdout=None, stderr=None, returncode=-15)
        process.poll.return_value = None
        timeout = subprocess.TimeoutExpired(['synthetic-docker', 'info'], 25)
        process.communicate.side_effect = [timeout, (b'', b'')]
        receipt = dict(pid=123, start=7, boot='a' * 36)
        with mock.patch.object(subprocess, 'Popen', return_value=process) as launch, mock.patch.dict(
                g['bounded_run'].__globals__, identity=mock.Mock(return_value=receipt)), mock.patch.object(
                os, 'pidfd_open', return_value=456), mock.patch.object(os, 'close'), mock.patch.object(
                signal, 'pidfd_send_signal') as sender:
            with self.assertRaises(subprocess.TimeoutExpired) as caught: rig.probe.daemon.query(['info'])
        self.assertIs(caught.exception, timeout)
        self.assertEqual(launch.call_args.args[0][-1], 'info')
        sender.assert_called_once_with(456, signal.SIGTERM)
        process.kill.assert_not_called(); self.assertEqual(rig.model.calls, [])

    def test_94_body_reported_auxiliary_not_hidden_or_signalled(self):
        rig = self.rig('exclusion')
        pending = [{'pid': 99999999, 'identity': None, 'reason': 'AUXILIARY_SURVIVED'}]
        child = mock.Mock(pid=88888888)
        child.poll.return_value = 76; child.wait.return_value = 76
        child.buffer = (b'test-stack-gate: AUXILIARY_SURVIVED phase=OBSERVATION\n'
                        + json.dumps({'pending_processes': pending}).encode() + b'\n')
        rig.probe.children.append(child)
        self.addCleanup(rig.probe.children.remove, child)
        with mock.patch.object(rig.probe, 'inspect') as inspect, mock.patch.object(
                rig.runtime, 'signal') as sender:
            with self.assertRaises(api['Rejected']) as caught: rig.probe.recover()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'AUXILIARY_SURVIVED', 'OBSERVATION'))
        self.assertEqual(caught.exception.pending, pending)
        self.assertEqual(rig.probe.process_receipts, [])
        sender.assert_not_called(); inspect.assert_not_called()
        self.assertEqual(rig.model.calls, [])

    def m1_fixture(self, *, owner=None, journal=True):
        rig = self.rig('exclusion'); g = rig.runtime.gate
        if owner is None:
            owner = dict(pid=99999999, start=1,
                         boot=Path('/proc/sys/kernel/random/boot_id').read_text().strip())
        control = g['Control'](rig.home); control.open_lock(); control.acquire()
        try:
            state = dict(g['initial'](), status='INCOMPLETE', owner=owner)
            control.write(state)
        finally: control.close()
        proof = {key: state[key] for key in ('session', 'owner', 'mode', 'project')}
        rig.probe.session = state['session']; rig.probe.owned_sessions[state['session']] = proof
        if journal: rig.probe.journal = api['Journal'](rig.output)
        return rig, state

    def m1_snapshot(self, rig):
        result = {}
        for name in ('state.json', 'state.json.next'):
            path = rig.home / '.local/state/galotxas-test-stack-control' / name
            if path.exists():
                s = path.stat()
                result[name] = (path.read_bytes(), s.st_ino, s.st_mtime_ns, s.st_ctime_ns, s.st_mode)
        return result

    def m1_events(self, rig):
        return [json.loads(p.read_bytes()) for p in sorted(rig.output.glob('probe-*/event-*.json'))]

    def m1_rejected(self, rig, code, category, phase):
        before = self.m1_snapshot(rig)
        with mock.patch.object(rig.runtime, 'invoke_gate', wraps=rig.runtime.invoke_gate) as invoke:
            with self.assertRaises(api['Rejected']) as caught: rig.probe.reconcile()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (code, category, phase))
        self.assertEqual(before, self.m1_snapshot(rig))
        invoke.assert_called_once()
        args = invoke.call_args.args[1]
        self.assertEqual(args[:2], ['reconcile', '--expected'])
        self.assertEqual(json.loads(args[2]), rig.probe.owned_sessions[rig.probe.session])
        events = [r for r in self.m1_events(rig) if r['event'] == 'reconcile']
        self.assertEqual(len(events), 1)
        event = events[0]
        self.assertEqual((event['code'], event['category'], event['phase']), (code, category, phase))
        self.assertEqual((event['operation'], event['outcome'], event['expected_session']),
                         ('reconcile --expected', 'REJECTED', rig.probe.session))

    def test_M1_01_successful_reconcile_recorded(self):
        rig, state = self.m1_fixture()
        with mock.patch.object(rig.runtime, 'invoke_gate', wraps=rig.runtime.invoke_gate) as invoke:
            self.assertEqual(rig.probe.reconcile()['code'], 0)
        invoke.assert_called_once()
        self.assertEqual(rig.state()['status'], 'IDLE')
        events = self.m1_events(rig); self.assertEqual(len(events), 1)
        self.assertEqual((events[0]['event'], events[0]['outcome'], events[0]['code'],
                          events[0]['category'], events[0]['phase'], events[0]['expected_session']),
                         ('reconcile', 'RECONCILED', 0, None, None, state['session']))

    def test_M1_02_foreign_session_cause_recorded(self):
        rig, state = self.m1_fixture()
        path = rig.home / '.local/state/galotxas-test-stack-control/state.json'
        path.write_text(json.dumps(dict(state, session='f' * 32)))
        self.m1_rejected(rig, 76, 'RECOVERY_SESSION_MISMATCH', 'RECONCILE')

    def test_M1_03_foreign_owner_cause_recorded(self):
        rig, state = self.m1_fixture()
        path = rig.home / '.local/state/galotxas-test-stack-control/state.json'
        path.write_text(json.dumps(dict(state, owner=dict(state['owner'], start=2))))
        self.m1_rejected(rig, 76, 'RECOVERY_SESSION_MISMATCH', 'RECONCILE')

    def test_M1_04_ambiguous_transient_cause_recorded(self):
        rig, state = self.m1_fixture()
        path = rig.home / '.local/state/galotxas-test-stack-control/state.json.next'
        api['exclusive'](path, dict(state, session='f' * 32, sequence=state['sequence'] + 1))
        self.m1_rejected(rig, 76, 'RECOVERY_TRANSIENT_MISMATCH', 'RECONCILE')

    def test_M1_05_live_owner_cause_recorded(self):
        rig, state = self.m1_fixture(owner=api['gate_api']()['identity'](os.getpid()))
        self.m1_rejected(rig, 76, 'OWNER_OR_QUALIFIED_PENDING', 'RECONCILE')

    def test_M1_06_observation_error_cause_recorded(self):
        rig, state = self.m1_fixture(); rig.model.fail_inventory = True
        self.m1_rejected(rig, 76, 'OBSERVATION_UNAVAILABLE', 'OBSERVATION')

    def test_M1_07_incompatible_state_code_78_preserved(self):
        rig, state = self.m1_fixture()
        path = rig.home / '.local/state/galotxas-test-stack-control/state.json'
        path.write_text('{"schema":999}')
        self.m1_rejected(rig, 78, 'STATE_INVALID', 'STATE')

    def test_M1_08_unsafe_state_code_73_preserved(self):
        rig, state = self.m1_fixture()
        (rig.home / '.local/state/galotxas-test-stack-control/state.json').chmod(0o640)
        self.m1_rejected(rig, 73, 'FILE_UNSAFE', 'PATH')

    def test_M1_09_journal_failure_preserves_gate_rejection(self):
        rig, state = self.m1_fixture()
        path = rig.home / '.local/state/galotxas-test-stack-control/state.json'
        path.write_text(json.dumps(dict(state, session='f' * 32)))
        before = self.m1_snapshot(rig)
        with mock.patch.object(rig.probe, 'record', side_effect=OSError('sensitive fixture message')), mock.patch.object(
                rig.runtime, 'invoke_gate', wraps=rig.runtime.invoke_gate) as invoke:
            with self.assertRaises(api['Rejected']) as caught: rig.probe.reconcile()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (76, 'RECOVERY_SESSION_MISMATCH', 'RECONCILE'))
        context = caught.exception.context
        self.assertEqual(context['gate_result'], dict(code=76, category='RECOVERY_SESSION_MISMATCH', phase='RECONCILE'))
        self.assertEqual(context['journal_error'], 'OSError')
        self.assertEqual(context['expected_session'], state['session'])
        self.assertNotIn('sensitive fixture message', json.dumps(context))
        self.assertEqual(before, self.m1_snapshot(rig)); invoke.assert_called_once()

    def test_M1_10_journal_failure_after_success_is_error(self):
        rig, state = self.m1_fixture()
        with mock.patch.object(rig.probe, 'record', side_effect=OSError('fixture IO')), mock.patch.object(
                rig.runtime, 'invoke_gate', wraps=rig.runtime.invoke_gate) as invoke:
            with self.assertRaises(api['Rejected']) as caught: rig.probe.reconcile()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (3, 'JOURNAL_WRITE_FAILED', 'CONTROL'))
        self.assertEqual(caught.exception.context['gate_result']['code'], 0)
        self.assertEqual(caught.exception.context['journal_error'], 'OSError')
        self.assertEqual(rig.state()['status'], 'IDLE'); invoke.assert_called_once()

    def m1_recovery_race(self, *, summary_io_failure=False):
        rig, state = self.m1_fixture(journal=False)
        original = rig.runtime.invoke_gate; original_record = rig.probe.record
        snapshots = []; reconciliations = []
        def raced(settings, args):
            if args[:1] == ['reconcile']:
                reconciliations.append(args)
                c = rig.runtime.gate['Control'](rig.home); c.open_lock(); c.acquire()
                try: c.write(dict(c.read(), session='f' * 32))
                finally: c.close()
                snapshots.append(self.m1_snapshot(rig))
            return original(settings, args)
        def record(event, **value):
            if summary_io_failure and event == 'scenario_error': raise OSError('sensitive fixture message')
            return original_record(event, **value)
        with mock.patch.object(rig.probe, 'preflight', return_value={}), mock.patch.object(
                rig.probe, 'run_case', side_effect=api['Rejected'](1, 'FIXTURE_FAILURE', 'SCENARIO')), mock.patch.object(
                rig.runtime, 'invoke_gate', side_effect=raced), mock.patch.object(rig.probe, 'record', side_effect=record):
            with self.assertRaises(api['Rejected']) as caught: rig.probe.execute()
        self.assertEqual((caught.exception.code, caught.exception.category, caught.exception.phase),
                         (3, 'RECOVERY_PENDING', 'RECOVERY'))
        self.assertEqual(len(reconciliations), 1)
        self.assertEqual(reconciliations[0][:2], ['reconcile', '--expected'])
        self.assertEqual(snapshots[0], self.m1_snapshot(rig))
        cause = dict(code=76, category='RECOVERY_SESSION_MISMATCH', phase='RECONCILE')
        self.assertEqual(caught.exception.context['recovery_error'], cause)
        events = self.m1_events(rig)
        rejected = [r for r in events if r['event'] == 'reconcile']
        self.assertEqual(len(rejected), 1)
        self.assertEqual((rejected[0]['code'], rejected[0]['category'], rejected[0]['phase']),
                         (76, 'RECOVERY_SESSION_MISMATCH', 'RECONCILE'))
        self.assertFalse(any(r['event'] == 'scenario_end' for r in events))
        self.assertNotIn('sensitive fixture message', json.dumps(caught.exception.context))
        return rig, caught.exception, cause, events

    def test_M1_11_recovery_pending_includes_actual_gate_cause(self):
        rig, error, cause, events = self.m1_recovery_race()
        summary = [r for r in events if r['event'] == 'scenario_error']
        self.assertEqual(len(summary), 1)
        self.assertEqual((summary[0]['recovery'], summary[0]['recovery_error']), ('PENDING', cause))
        self.assertLess(next(i for i, r in enumerate(events) if r['event'] == 'reconcile'),
                        next(i for i, r in enumerate(events) if r['event'] == 'scenario_error'))

    def test_M1_12_summary_journal_failure_keeps_original_cause(self):
        rig, error, cause, events = self.m1_recovery_race(summary_io_failure=True)
        self.assertEqual(error.context['journal_error'], 'OSError')
        self.assertFalse(any(r['event'] == 'scenario_error' for r in events))

    def test_M1_13_cli_emits_safe_context_when_journal_unavailable(self):
        cause = dict(code=78, category='STATE_INVALID', phase='STATE')
        error = api['Rejected'](3, 'RECOVERY_PENDING', 'RECOVERY',
                                context={'recovery_error': cause, 'journal_error': 'OSError'})
        with mock.patch.object(api['Parser'], 'parse_args', side_effect=error), contextlib.redirect_stdout(
                io.StringIO()) as out, contextlib.redirect_stderr(io.StringIO()) as err:
            self.assertEqual(api['main']([]), 3)
        self.assertEqual(err.getvalue(), 'operational-gate-probe: RECOVERY_PENDING phase=RECOVERY\n')
        self.assertEqual(json.loads(out.getvalue()), {'diagnostic_context': error.context})


class Receipts(unittest.TextTestResult):
    def startTest(self,test):
        super().startTest(test);self.started=time.monotonic()
    def addSuccess(self,test):
        OBSERVED.append({"case":test.id(),"status":"PASS_SYNTHETIC","seconds":time.monotonic()-self.started})
        super().addSuccess(test)
    def addFailure(self,test,error):
        OBSERVED.append({"case":test.id(),"status":"FAIL_SYNTHETIC"});super().addFailure(test,error)
    def addError(self,test,error):
        OBSERVED.append({"case":test.id(),"status":"ERROR_SYNTHETIC"});super().addError(test,error)


def main():
    global WORK
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--work-root",required=True,type=Path)
    parser.add_argument("--result-json",required=True,type=Path)
    parser.add_argument("--reverse",action="store_true")
    args=parser.parse_args()
    WORK=api["private_directory"](args.work_root)
    api["private_directory"](args.result_json.parent)
    if args.result_json.exists():raise SystemExit("result file exists")
    # Children of deliberately killed supervisors are reaped by the test owner.
    if ctypes.CDLL(None).prctl(36,1,0,0,0)!=0:raise SystemExit("subreaper unavailable")
    before=footprint()
    suite=unittest.defaultTestLoader.loadTestsFromTestCase(ProbeTests)
    if args.reverse:suite=unittest.TestSuite(reversed(list(suite)))
    result=unittest.TextTestRunner(verbosity=2,resultclass=Receipts).run(suite)
    after=footprint()
    safe=before==after
    value={"kind":"SYNTHETIC_ONLY","docker_real":"NOT_RUN","tests_run":result.testsRun,
           "environment":{"uid":os.geteuid(),"kernel":os.uname().release,
                          "pid_namespace":os.readlink('/proc/self/ns/pid')},
           "failures":len(result.failures),"errors":len(result.errors),"skipped":len(result.skipped),
           "exit_code":0 if result.wasSuccessful() and safe else 1,"operational_unchanged":safe,
           "operational_before":before,"operational_after":after,"observations":OBSERVED,
           "source_hashes":{str(p):api["digest"](p)for p in (SOURCE,Path(__file__),api["GATE"])},
           "command":["/usr/bin/python3","-I","-B",str(Path(__file__)),*sys.argv[1:]]}
    api["exclusive"](args.result_json,value)
    return value["exit_code"]


if __name__=="__main__":sys.exit(main())
