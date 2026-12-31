"""Exercise the optional candidate assertions using source fixtures, never a compiled entrypoint."""
import contextlib
import importlib.util
import json
from pathlib import Path
import os
import secrets
import shutil
import signal
import subprocess
import sys
import tempfile
from unittest.mock import patch

HERE = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("candidate", HERE.parent / "scripts/runtime/verify-candidate.py")
candidate = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = candidate
spec.loader.exec_module(candidate)
php = shutil.which("php")


def check(name, passed):
    if not passed:
        raise AssertionError(name)


def verify(workspace):
    inputs = candidate.read_fixture_inputs(php, workspace)
    inert = workspace / "placeholder"
    inert.write_bytes(b"fixture")
    apache = Path(sys.argv[1]).resolve()
    php_cgi = candidate.binary(sys.argv[2])
    inputs_path = workspace / "router"
    fixture = str(HERE / "php_converter_http_provider.php").replace("'", "\\'")
    inputs_path.write_text(f"<?php require '{fixture}';")
    a, b, c, d = candidate.prepare_nodes(
        workspace, ("consumer", "provider", "publisher", "host"), inputs,
        lambda name: inputs_path if name == "provider" else inert, tls_provider=True,
    )
    candidate.prepare_certificate(b)
    modules = apache.parent.parent / "modules"
    builtins = set(subprocess.check_output([apache, "-l"], text=True).split())
    for node in (b, d):
        (node.directory / "httpd.conf").write_text(candidate.apache_config(node, modules, builtins))
    secret = secrets.token_hex(32)
    env = {node: candidate.runtime_environment(node, a, b, secret) for node in (a, b, c, d)}
    check("peer secret confined to A and B", all(secret not in str(env[node]) for node in (c, d)))
    check("only A may contact the loopback Converter",
          all("POFF_ALLOW_PRIVATE_CONVERTER_HOSTS" not in env[node] for node in (b, c, d)))

    def helper(node, filename, args, data=None):
        public = node.directory / "public"
        trust = ["-d", f"curl.cainfo={b.certificate}"] if node is a else []
        result = subprocess.run([php, "-n", *trust, HERE / filename, *args], cwd=public, env=env[node], timeout=10,
                                input=data if isinstance(data, bytes) else json.dumps(data).encode(), capture_output=True, check=True)
        return int(result.stderr or b"200"), result.stdout

    def owner(node):
        return json.loads(helper(node, "php_host.php", [node.directory / "public"], {"fixture": "owner"})[1])

    def fixture_request(node, target, payload=None, token=None, *, curator=None, receipt=None):
        public = node.directory / "public"
        if node is d and target == "/index.php?edit=host":
            return helper(d, "php_host.php", [public], {
                "input": payload, "editor": token, "curator": curator, "receipt": receipt,
            })
        if node is d and target == "/index.php?mcp=1&route=remote-reference-status":
            status, output = helper(d, "php_remote_content_routes.php", [
                "reference-status", public, "", json.dumps(payload), "--editor-stdin",
            ], (token or "").encode())
            answer = json.loads(output)
            check("unconfirmed Host reference never triggers a probe", answer["requests"] == [])
            return status, json.dumps(answer["result"]).encode()
        if node is d and target == "/index.php?view=1&path=":
            return helper(d, "php_render_viewer.php", [public, ""])
        if node is d and target == "/poff.config.json":
            return http_request(d, target)
        if node is c and target == "/index.php?mcp=1&route=export-content":
            return helper(c, "php_remote_content_routes.php", ["export", public, "", json.dumps({"baseUrl": c.base_url})])
        if node is a:
            modes = {"convert": "convert", "save-converted-work": "save", "remote-converters": "remote-catalog"}
            mode = modes[target.split("route=")[1]]
            return helper(a, "php_converter_routes.php", [mode, public, json.dumps(payload)])
        if node is b:
            return http_request(b, target, payload)
        raise AssertionError("unexpected request")

    http_request = candidate.request
    with contextlib.ExitStack() as workers:
        static = workers.enter_context(candidate.worker(
            [apache, "-X", "-f", d.directory / "httpd.conf"], d.directory,
            candidate.isolated_environment(d.directory), d.directory / "httpd.log",
        ))
        candidate.await_apache(d, [static])
        env[b]["POFF_TEST_PROVIDER_ROOT"] = str(b.directory / "public")
        candidate.start_node(workers, b, env[b], php_cgi, apache, b)
        with patch.object(candidate, "request", fixture_request):
            candidate.check_host(c, d, owner(d), owner(c), check)
            # CLI helpers isolate the Converter protocol from the browser login tests.
            env[a]["POFF_TEST_AUTH_BYPASS"] = "1"
            probe = json.dumps({"addresses": [candidate.LOOPBACK], "url": b.origin + "/readiness.txt"})
            untrusted = json.loads(helper(c, "php_converter_routes.php", [
                "pinned-http-probe", c.directory / "public", probe,
            ])[1])
            check("untrusted test certificate refused", "certificate" in untrusted.get("error", "").lower())
            offers = candidate.route(a, "remote-converters", {
                "nodeUrl": b.base_url, "nodeId": b.identity, "path": "source.txt", "mimeType": "text/plain",
            })
            selection = next(item for item in offers["available"] if item.get("workIdentity") == {
                "nodeId": b.identity, "workId": candidate.CONVERTER_WORK_ID,
            })
            candidate.check_remote_save(a, b, None, selection, check)


if __name__ == "__main__":
    check("test workers require an unprivileged user", os.geteuid() != 0)
    def stop(_signum, _frame):
        raise TimeoutError("source fixture stopped")

    signal.signal(signal.SIGTERM, stop)
    signal.signal(signal.SIGALRM, stop)
    signal.alarm(22)
    with tempfile.TemporaryDirectory(prefix="poff-candidate-source-") as directory:
        verify(Path(directory).resolve())
    signal.alarm(0)
