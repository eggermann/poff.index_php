#!/usr/bin/env python3
"""Prepare or run a loopback smoke test for an existing PageOff index.php."""

import argparse
import base64
import contextlib
from dataclasses import dataclass
import grp
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request


ROOT = Path(__file__).resolve().parents[2]
LOOPBACK = "127.0.0.1"
MAX_RESPONSE_BYTES = 2 * 1024 * 1024
CONVERTER_ID = "converter/runtime-smoke-text"
CONVERTER_WORK_ID = "poff_runtime_smoke_text"


@dataclass(frozen=True)
class Node:
    directory: Path
    identity: str
    port: int
    fastcgi_port: int
    readiness_marker: str

    @property
    def base_url(self):
        return f"http://{LOOPBACK}:{self.port}/index.php"


def fail_unless(condition, message):
    if not condition:
        raise RuntimeError(message)


def candidate_file(filename):
    path = Path(filename).absolute()
    if path.name != "index.php" or path.is_symlink() or not path.is_file():
        raise argparse.ArgumentTypeError("pass a regular, already built index.php")
    return path.resolve()


def binary(filename):
    resolved = shutil.which(filename)
    if resolved is None:
        raise argparse.ArgumentTypeError(f"executable not found: {filename}")
    return Path(resolved).resolve()


def quoted_path(path):
    value = str(path)
    if any(ord(char) < 32 or char in '"\\$' for char in value):
        raise ValueError(f"unsupported character in configuration path: {path}")
    return f'"{value}"'


def isolated_environment(home):
    return {
        "PATH": os.defpath,
        "HOME": str(home),
        "TMPDIR": str(home),
        "LANG": "C",
        "PHPRC": str(home),
        "PHP_INI_SCAN_DIR": "",
    }


def write_json(path, value):
    path.write_text(json.dumps(value) + "\n", encoding="utf-8")


def prepare_node(parent, name, candidate, inputs, port, fastcgi_port, provider):
    directory = parent / name
    directory.mkdir()
    for folder in ("auth", "sessions", "tmp"):
        (directory / folder).mkdir(mode=0o700)
    public = directory / "public"
    public.mkdir()
    shutil.copyfile(candidate, public / "index.php")
    identity = f"poff_node_{secrets.token_hex(16)}"
    readiness_marker = secrets.token_hex(16)
    write_json(public / "poff.node.json", {"schemaVersion": 1, "id": identity})
    write_json(public / "poff.config.json", {"id": f"poff_runtime_{name}", "title": name})
    (public / ".htaccess").write_text(inputs["accessRules"] + "\n", encoding="utf-8")
    auth_file = public / ".poff-auth.php"
    auth_file.write_text(
        "<?php return ['passwordHash' => '" + inputs["passwordHash"] + "'];\n",
        encoding="utf-8",
    )
    auth_file.chmod(0o600)
    (public / "readiness.txt").write_text(readiness_marker, encoding="utf-8")
    (public / "source.txt").write_text(f"Disposable text from {name}\n", encoding="utf-8")
    (public / ".layout").mkdir()
    (public / ".layout" / "style.css").write_text("body {}\n", encoding="utf-8")
    (public / ".works").mkdir()
    (public / ".works" / "private.txt").write_text("synthetic private data", encoding="utf-8")
    (public / "other.php").write_text("<?php echo 'not a public handler';", encoding="utf-8")
    (public / "source.txt.bak").write_text("synthetic backup", encoding="utf-8")
    if provider:
        work = public / "converters" / "runtime-smoke-text"
        work.mkdir(parents=True)
        write_json(work / "poff.config.json", {
            "id": CONVERTER_WORK_ID,
            "work": {"type": "converter", "capabilities": {"converter": {
                "stableId": CONVERTER_ID,
                "name": "runtime-smoke-text",
                "engine": "text-copy",
                "accepts": ["text/plain"],
                "outputs": ["text/plain"],
                "formats": ["txt"],
                "defaults": {"format": "txt"},
                "network": {"publish": True},
            }}},
        })
    return Node(directory, identity, port, fastcgi_port, readiness_marker)


def apache_config(node, modules, static_modules):
    names = {
        "mod_unixd.c": "unixd",
        "mod_authz_core.c": "authz_core",
        "mod_rewrite.c": "rewrite",
        "mod_proxy.c": "proxy",
        "mod_proxy_fcgi.c": "proxy_fcgi",
    }
    if not any(f"{name}.c" in static_modules for name in ("event", "worker", "prefork")):
        names["event.c"] = "mpm_event"
    load = []
    for source_name, module in names.items():
        if source_name in static_modules:
            continue
        module_path = modules / f"mod_{module}.so"
        fail_unless(module_path.is_file(), f"missing Apache module: {module_path}")
        load.append(f"LoadModule {module}_module {quoted_path(module_path)}")
    public = quoted_path(node.directory / "public")
    return "\n".join([
        f"ServerRoot {quoted_path(node.directory)}",
        f"DefaultRuntimeDir {quoted_path(node.directory)}",
        *load,
        f"Listen {LOOPBACK}:{node.port}",
        f"ServerName {LOOPBACK}",
        f"User {pwd.getpwuid(os.geteuid()).pw_name}",
        f"Group {grp.getgrgid(os.getegid()).gr_name}",
        f"PidFile {quoted_path(node.directory / 'httpd.pid')}",
        f"ErrorLog {quoted_path(node.directory / 'apache.log')}",
        f"DocumentRoot {public}",
        "<Directory />",
        "    Require all denied",
        "    AllowOverride None",
        "</Directory>",
        f"<Directory {public}>",
        "    Require all granted",
        "    AllowOverride All",
        "    Options FollowSymLinks",
        "</Directory>",
        "ProxyRequests Off",
        "ProxyFCGIBackendType GENERIC",
        r'<LocationMatch "^/index\.php$">',
        f'    SetHandler "proxy:fcgi://{LOOPBACK}:{node.fastcgi_port}"',
        "</LocationMatch>",
        "",
    ])


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def request(node, target, payload=None, token=None):
    url = f"http://{LOOPBACK}:{node.port}{target}"
    headers = {"Accept": "application/json, */*"}
    body = None
    if payload is not None:
        body = json.dumps(payload).encode()
        headers["Content-Type"] = "application/json"
    if token is not None:
        headers["X-Poff-Editor-Auth"] = token
    client = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    outgoing = urllib.request.Request(url, data=body, headers=headers)
    try:
        response = client.open(outgoing, timeout=5)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        content = response.read(MAX_RESPONSE_BYTES + 1)
        fail_unless(len(content) <= MAX_RESPONSE_BYTES, f"oversized response from {target}")
        return response.status, content


def json_request(node, target, payload=None, token=None, expected_status=200):
    status, content = request(node, target, payload, token)
    fail_unless(status == expected_status, f"{target}: HTTP {status}, expected {expected_status}")
    result = json.loads(content)
    fail_unless(isinstance(result, dict), f"{target}: expected a JSON object")
    return result


def route(node, name, payload=None, token=None, expected_status=200, **query):
    target = "/index.php?" + urllib.parse.urlencode({"mcp": 1, "route": name, **query})
    return json_request(node, target, payload, token, expected_status)


@contextlib.contextmanager
def worker(args, home, environment, logfile):
    with logfile.open("wb") as stream:
        process = subprocess.Popen(
            args, cwd=home, env=environment, stdin=subprocess.DEVNULL,
            stdout=stream, stderr=subprocess.STDOUT, start_new_session=True,
        )
        try:
            yield process
        finally:
            if process.poll() is None:
                try:
                    os.killpg(process.pid, signal.SIGTERM)
                    process.wait(timeout=3)
                except ProcessLookupError:
                    process.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    with contextlib.suppress(ProcessLookupError):
                        os.killpg(process.pid, signal.SIGKILL)
                    process.wait(timeout=3)


def await_apache(node, processes):
    for _ in range(60):
        fail_unless(all(process.poll() is None for process in processes), "Apache or FastCGI stopped during startup")
        try:
            status, body = request(node, "/readiness.txt")
            if status == 200 and body == node.readiness_marker.encode():
                return
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(0.05)
    raise RuntimeError("Apache did not serve this fixture's readiness file")


def check_runtime(consumer, provider, password):
    checks = []

    def check(name, passed):
        fail_unless(passed, name)
        checks.append(name)

    for node in (consumer, provider):
        name = node.directory.name
        for asset in ("/source.txt", "/.layout/style.css"):
            check(f"{name} serves {asset}", request(node, asset)[0] == 200)
        for private in ("/poff.node.json", "/poff.config.json", "/.poff-auth.php",
                        "/.works/private.txt", "/source.txt.bak", "/other.php"):
            check(f"{name} denies {private}", request(node, private)[0] == 403)
        exported = route(node, "export-content")
        check(f"{name} exports its own Node identity", exported.get("source", {}).get("nodeId") == node.identity)
        route(node, "create", expected_status=405)
        checks.append(f"{name} denies GET create")

    foreign_base = str(provider.directory / "public")
    exported = route(consumer, "export-content", base=foreign_base)
    check("HTTP base cannot select the other Node", exported.get("source", {}).get("nodeId") == consumer.identity)
    input_work = {"path": "source.txt", "mimeType": "text/plain"}
    settings = {"id": CONVERTER_ID, "format": "txt",
                "workIdentity": {"nodeId": provider.identity, "workId": CONVERTER_WORK_ID}}
    anonymous = route(provider, "convert", {"source": input_work, "converter": settings})
    check("anonymous conversion is denied", anonymous.get("allowed") is False)

    tokens = []
    for node in (consumer, provider):
        login = json_request(node, "/index.php?edit=auth", {
            "intent": "login", "password": password, "credentialVersion": "2",
        })
        token = login.get("authToken")
        check(f"{node.directory.name} has an authenticated editor token",
              login.get("authenticated") is True and isinstance(token, str) and bool(token))
        tokens.append(token)

    foreign = route(provider, "convert", {"source": input_work, "converter": settings}, tokens[0])
    check("consumer editor token is denied on the provider", foreign.get("allowed") is False)
    discovery = route(consumer, "remote-converters", {
        "path": input_work["path"], "mimeType": "text/plain",
        "nodeUrl": provider.base_url, "nodeId": provider.identity,
    }, tokens[0])
    check("consumer discovers the expected provider Work",
          discovery.get("ok") is True and any(
              offer.get("workIdentity") == settings["workIdentity"]
              for offer in discovery.get("available", [])
          ))
    original = (provider.directory / "public" / input_work["path"]).read_bytes()
    converted = route(provider, "convert", {
        "source": input_work, "converter": settings,
        "target": {"mode": "temporary-preview-only", "saveAs": "preview.txt"},
    }, tokens[1])
    check("provider executes the selected text Converter",
          converted.get("ok") is True
          and base64.b64decode(converted["output"]["bodyBase64"], validate=True) == original)
    check("preview preserves source bytes and publishes no file",
          (provider.directory / "public" / input_work["path"]).read_bytes() == original
          and not (provider.directory / "public" / "preview.txt").exists())
    generated = route(provider, "convert", {
        "source": input_work, "converter": settings,
        "target": {"mode": "new-hidden-work", "saveAs": "generated.txt"},
    }, tokens[1])
    check("provider prepares a generated Work", generated.get("ok") is True)
    saved = route(provider, "save-converted-work", {
        "sourcePath": input_work["path"], "conversion": generated,
    }, tokens[1])
    check("generated Work is saved only on its owning Node",
          saved.get("ok") is True and saved.get("path") == "generated.txt"
          and (provider.directory / "public" / "generated.txt").read_bytes() == original
          and (provider.directory / "public" / input_work["path"]).read_bytes() == original
          and not (consumer.directory / "public" / "generated.txt").exists())
    return checks


def read_fixture_inputs(php, workspace):
    fixture = subprocess.run(
        [php, "-n", ROOT / "tests/php_build_node_access_policy.php", "--runtime-inputs"],
        cwd=workspace, env=isolated_environment(workspace), capture_output=True, check=True, timeout=10,
    )
    inputs = json.loads(fixture.stdout)
    fail_unless(re.fullmatch(r"[a-f0-9]{48}", inputs.get("password", "")), "invalid fixture password")
    fail_unless(re.fullmatch(r"\$[A-Za-z0-9$./=,+-]+", inputs.get("passwordHash", "")), "invalid fixture password hash")
    return inputs


def candidate_digest(node):
    digest = hashlib.sha256()
    with (node.directory / "public" / "index.php").open("rb") as candidate:
        for chunk in iter(lambda: candidate.read(65536), b""):
            digest.update(chunk)
    return digest.hexdigest()


def run(args, workspace):
    inputs = read_fixture_inputs(args.php, workspace)
    with contextlib.ExitStack() as reservations:
        ports = []
        for _ in range(4):
            sock = reservations.enter_context(socket.socket())
            sock.bind((LOOPBACK, 0))
            ports.append(sock.getsockname()[1])
        consumer = prepare_node(workspace, "consumer", args.candidate, inputs, *ports[:2], provider=False)
        provider = prepare_node(workspace, "provider", args.candidate, inputs, *ports[2:], provider=True)

    digest = candidate_digest(consumer)
    fail_unless(candidate_digest(provider) == digest, "candidate changed while preparing the two Nodes")
    report = {"candidateSha256": digest, "nodes": 2, "status": "prepared"}
    if not args.check_config and not args.execute:
        return report

    modules = args.apache_modules or args.apache.parent.parent / "modules"
    static_modules = set(subprocess.run(
        [args.apache, "-l"], cwd=workspace, env=isolated_environment(workspace),
        text=True, capture_output=True, check=True, timeout=10,
    ).stdout.split())
    for node in (consumer, provider):
        config = node.directory / "httpd.conf"
        config.write_text(apache_config(node, modules, static_modules), encoding="utf-8")
        result = subprocess.run(
            [args.apache, "-t", "-f", config], cwd=node.directory, env=isolated_environment(node.directory),
            text=True, capture_output=True, timeout=10,
        )
        fail_unless(result.returncode == 0, f"{node.directory.name} Apache syntax: {result.stderr.strip()}")
    report["status"] = "apache-config-checked"
    if not args.execute:
        return report

    with contextlib.ExitStack() as workers:
        for node in (consumer, provider):
            env = isolated_environment(node.directory / "tmp")
            env.update({
                "PHP_FCGI_CHILDREN": "0",
                "PHP_FCGI_MAX_REQUESTS": "0",
                "POFF_AUTH_STATE_DIR": str(node.directory / "auth"),
            })
            if node is consumer:
                env["POFF_ALLOW_PRIVATE_CONVERTER_HOSTS"] = "1"
            fastcgi = workers.enter_context(worker([
                args.php_cgi, "-n", "-d", f"session.save_path={node.directory / 'sessions'}", "-d",
                "cgi.force_redirect=0", "-b", f"{LOOPBACK}:{node.fastcgi_port}",
            ], node.directory / "public", env, node.directory / "php-cgi.log"))
            httpd = workers.enter_context(worker([
                args.apache, "-X", "-f", node.directory / "httpd.conf",
            ], node.directory, isolated_environment(node.directory), node.directory / "httpd.log"))
            await_apache(node, [fastcgi, httpd])
        report["checks"] = check_runtime(consumer, provider, inputs["password"])
    report["status"] = "runtime-smoke-passed"
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--candidate", required=True, type=candidate_file)
    parser.add_argument("--php", type=binary, default="php", help="PHP CLI for synthetic fixtures only")
    parser.add_argument("--apache", type=binary)
    parser.add_argument("--apache-modules", type=Path)
    parser.add_argument("--php-cgi", type=binary)
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument("--check-config", action="store_true", help="check Apache configuration without starting a service")
    modes.add_argument("--execute", action="store_true", help="run the trusted candidate in disposable loopback Nodes")
    args = parser.parse_args()
    if (args.check_config or args.execute) and args.apache is None:
        parser.error("--apache is required for --check-config and --execute")
    if args.execute and args.php_cgi is None:
        parser.error("--php-cgi is required for --execute")
    if args.execute and os.geteuid() == 0:
        parser.error("run the smoke test as an ordinary local user")
    if args.apache_modules is not None:
        args.apache_modules = args.apache_modules.resolve()

    def interrupt(_signum, _frame):
        raise KeyboardInterrupt

    def deadline(_signum, _frame):
        raise TimeoutError("runtime smoke-test deadline exceeded")

    signal.signal(signal.SIGTERM, interrupt)
    signal.signal(signal.SIGALRM, deadline)
    signal.alarm(90)
    try:
        with tempfile.TemporaryDirectory(prefix="poff-runtime-") as directory:
            report = run(args, Path(directory).resolve())
    except KeyboardInterrupt:
        parser.exit(130, "PageOff candidate verification interrupted.\n")
    except (OSError, RuntimeError, subprocess.SubprocessError, ValueError, KeyError) as error:
        parser.exit(1, f"PageOff candidate verification failed: {error}\n")
    finally:
        signal.alarm(0)
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
