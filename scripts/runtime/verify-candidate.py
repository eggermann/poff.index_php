#!/usr/bin/env python3
"""Prepare or run a loopback smoke test for an existing PageOff index.php."""

import argparse
import base64
import contextlib
from dataclasses import dataclass
import grp
import hashlib
import html
import http.cookiejar
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import shutil
import signal
import socket
import ssl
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
    tls: bool = False

    @property
    def origin(self):
        return f"{'https' if self.tls else 'http'}://{LOOPBACK}:{self.port}"

    @property
    def certificate(self):
        return self.directory / "loopback.pem"

    @property
    def base_url(self):
        return self.origin + "/index.php"


def fail_unless(condition, message):
    if not condition:
        raise RuntimeError(message)


def candidate_file(filename):
    path = Path(filename).absolute()
    if path.name != "index.php" or path.is_symlink() or not path.is_file():
        raise argparse.ArgumentTypeError("pass a regular, already built index.php")
    return path.resolve()


def expected_digest(value):
    if not re.fullmatch(r"[a-fA-F0-9]{64}", value):
        raise argparse.ArgumentTypeError("expected 64 hexadecimal SHA-256 digits")
    return value.lower()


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


def prepare_node(parent, name, candidate, inputs, port, fastcgi_port, provider, tls=False):
    directory = parent / name
    directory.mkdir()
    for folder in ("auth", "sessions", "tmp"):
        (directory / folder).mkdir(mode=0o700)
    public = directory / "public"
    public.mkdir()
    shutil.copyfile(candidate, public / "index.php")
    readiness_marker = secrets.token_hex(16)
    (public / ".htaccess").write_text(inputs["accessRules"] + "\n", encoding="utf-8")
    (public / "readiness.txt").write_text(readiness_marker, encoding="utf-8")
    if name == "install":
        return Node(directory, "", port, fastcgi_port, readiness_marker)
    identity = f"poff_node_{secrets.token_hex(16)}"
    write_json(public / "poff.node.json", {"schemaVersion": 1, "id": identity})
    write_json(public / "poff.config.json", {"id": f"poff_runtime_{name}", "title": name})
    auth_file = public / ".poff-auth.php"
    auth_file.write_text(
        "<?php return ['passwordHash' => '" + inputs["passwordHash"] + "'];\n",
        encoding="utf-8",
    )
    auth_file.chmod(0o600)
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
    return Node(directory, identity, port, fastcgi_port, readiness_marker, tls)


def prepare_certificate(node):
    # Private to this temporary workspace. Only the test client and consumer trust this certificate.
    config = node.directory / "loopback.cnf"
    config.write_text(
        "[req]\nprompt=no\ndistinguished_name=subject\nx509_extensions=extensions\n"
        f"[subject]\nCN={LOOPBACK}\n[extensions]\nsubjectAltName=IP:{LOOPBACK}\n"
        "basicConstraints=critical,CA:FALSE\nextendedKeyUsage=serverAuth\n", encoding="ascii",
    )
    key = node.directory / "loopback.key"
    subprocess.run([
        binary("openssl"), "req", "-new", "-x509", "-newkey", "rsa:2048", "-nodes", "-sha256",
        "-config", config, "-days", "1", "-keyout", key, "-out", node.certificate,
    ], env=isolated_environment(node.directory), cwd=node.directory, capture_output=True, timeout=10, check=True)
    key.chmod(0o600)


def apache_config(node, modules, static_modules, *, document_root=None):
    names = {
        "mod_unixd.c": "unixd",
        "mod_authz_core.c": "authz_core",
        "mod_rewrite.c": "rewrite",
        "mod_proxy.c": "proxy",
        "mod_proxy_fcgi.c": "proxy_fcgi",
    }
    if node.tls:
        names["mod_ssl.c"] = "ssl"
    if not any(f"{name}.c" in static_modules for name in ("event", "worker", "prefork")):
        names["event.c"] = "mpm_event"
    load = []
    for source_name, module in names.items():
        if source_name in static_modules:
            continue
        module_path = modules / f"mod_{module}.so"
        fail_unless(module_path.is_file(), f"missing Apache module: {module_path}")
        load.append(f"LoadModule {module}_module {quoted_path(module_path)}")
    tls_settings = []
    if node.tls:
        tls_settings = [
            "SSLEngine on",
            f"SSLCertificateFile {quoted_path(node.certificate)}",
            f"SSLCertificateKeyFile {quoted_path(node.directory / 'loopback.key')}",
        ]
    public = quoted_path(document_root or node.directory / "public")
    return "\n".join([
        f"ServerRoot {quoted_path(node.directory)}",
        f"DefaultRuntimeDir {quoted_path(node.directory)}",
        *load,
        f"Listen {LOOPBACK}:{node.port}" + (" https" if node.tls else ""),
        *tls_settings,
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


def request(node, target, payload=None, token=None, *, curator=None, receipt=None, cookies=None):
    url = node.origin + target
    headers = {"Accept": "application/json, */*"}
    body = None
    if payload is not None:
        body = json.dumps(payload).encode()
        headers["Content-Type"] = "application/json"
    if token is not None:
        headers["X-Poff-Editor-Auth"] = token
    if curator is not None:
        headers["X-Poff-Curator"] = curator
    if receipt is not None:
        headers["X-Poff-Receipt"] = receipt
    handlers = [urllib.request.ProxyHandler({}), NoRedirect()]
    if cookies is not None:
        handlers.append(urllib.request.HTTPCookieProcessor(cookies))
    if node.tls:
        context = ssl.create_default_context(cafile=str(node.certificate))
        handlers.append(urllib.request.HTTPSHandler(context=context))
    client = urllib.request.build_opener(*handlers)
    outgoing = urllib.request.Request(url, data=body, headers=headers)
    try:
        response = client.open(outgoing, timeout=5)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        content = response.read(MAX_RESPONSE_BYTES + 1)
        fail_unless(len(content) <= MAX_RESPONSE_BYTES, f"oversized response from {target}")
        return response.status, content


def json_request(node, target, payload=None, token=None, expected_status=200, **credentials):
    status, content = request(node, target, payload, token, **credentials)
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


def runtime_environment(node, consumer, provider, peer_secret):
    env = isolated_environment(node.directory / "tmp")
    env.update({
        "PHP_FCGI_CHILDREN": "0",
        "PHP_FCGI_MAX_REQUESTS": "0",
        "POFF_AUTH_STATE_DIR": str(node.directory / "auth"),
    })
    if node is consumer:
        env["POFF_ALLOW_PRIVATE_CONVERTER_HOSTS"] = "1"
        if peer_secret:
            fail_unless(provider.tls, "signed Converter test requires the loopback TLS provider")
            env["POFF_CONVERTER_PEER_CREDENTIALS"] = json.dumps({
                provider.identity: {"peerId": consumer.identity, "secret": peer_secret,
                                    "origin": provider.origin}
            })
    elif node is provider and peer_secret:
        env["POFF_CONVERTER_TRUSTED_PEERS"] = json.dumps({consumer.identity: peer_secret})
        env["POFF_CONVERTER_REPLAY_FILE"] = str(node.directory / "auth" / "nonces.json")
    return env


def check_remote_save(consumer, provider, editor, selected, check):
    source = consumer.directory / "public" / "source.txt"
    original = source.read_bytes()
    name = "consumer-result.txt"
    output = source.parent / name
    remote_output = provider.directory / "public" / name
    unsigned = route(provider, "convert-offered", {"source": {"name": "source.txt"}})
    check("provider requires peer authentication", unsigned.get("ok") is False
          and "peer" in unsigned.get("error", ""))
    conversion = route(consumer, "convert", {
        "source": {"name": source.name, "path": source.name, "mimeType": "text/plain", "kind": "text"},
        "converter": {**selected, "format": "txt"},
        "target": {"mode": "new-hidden-work", "saveAs": name},
    }, editor)
    identity = {"nodeId": provider.identity, "workId": CONVERTER_WORK_ID}
    check("consumer previews its own bytes through the selected provider",
          conversion.get("ok") is True and conversion.get("generatedBy", {}).get("workIdentity") == identity
          and base64.b64decode(conversion["output"]["bodyBase64"], validate=True) == original
          and not output.exists() and not remote_output.exists())
    replay = provider.directory / "auth" / "nonces.json"
    check("provider recorded an authenticated request", replay.is_file() and bool(json.loads(replay.read_text())))
    saved = route(consumer, "save-converted-work", {
        "sourcePath": source.name, "conversion": conversion,
    }, editor)
    check("consumer saves locally without writing the result on the provider",
          saved.get("ok") is True and saved.get("path") == name and output.read_bytes() == original
          and source.read_bytes() == original and not remote_output.exists())
    metadata = json.loads((source.parent / ".works" / (name + ".config.json")).read_text())
    check("generated Work retains provider provenance and local identity",
          bool(metadata.get("id")) and metadata["generatedBy"]["node"] == provider.identity
          and metadata["sourceWork"] == source.name)


def check_host(publisher, host, owner, foreign_editor, check):
    endpoint = "/index.php?edit=host"
    folder = host.directory / "public"
    host_id = json.loads((folder / "poff.config.json").read_text())["id"]
    source = publisher.directory / "public" / "source.txt"
    original = source.read_bytes()
    export = route(publisher, "export-content")
    items = [item for item in export.get("items", []) if item.get("name") == source.name]
    check("publisher exports one stable File Work", export.get("source", {}).get("nodeId") == publisher.identity
          and len(items) == 1 and bool(items[0].get("workId")))
    # The reserved address is an unconfirmed hint. Do not fetch it or allow local HTTP Host URLs.
    ref = {"kind": "file", "title": "Independent publisher", "url": "https://publisher.example/",
           "nodeId": publisher.identity, "workId": items[0]["workId"]}

    def act(operation, expected_status=200, fields=None, **credentials):
        payload = {"operation": operation, "path": "", "hostId": host_id, **(fields or {})}
        result = json_request(host, endpoint, payload, expected_status=expected_status, **credentials)
        check(f"Host {operation} returns {expected_status}",
              result.get("ok") is True if expected_status == 200 else bool(result.get("error")))
        return result

    def public_view():
        status, body = request(host, "/index.php?view=1&path=")
        fail_unless(status == 200 and b"data-host-panel" in body, "Host Folder presentation missing")
        return body

    act("submit", 403, ref)
    act("configure", 403, {"mode": "OPEN"}, token=foreign_editor)
    act("configure", fields={"mode": "CURATED"}, token=owner)
    grant = act("issue", token=owner)
    curator = grant["token"]
    act("inspect", 403, token=curator)
    act("configure", 403, {"mode": "OPEN"}, curator=curator)
    first = act("submit", fields=ref)
    check("Host submission stays private", first.get("status") == "pending"
          and ref["title"].encode() not in public_view()
          and request(host, "/poff.config.json")[0] == 403)
    act("withdraw", receipt=first["receipt"])
    act("withdraw", 403, receipt=first["receipt"])
    second = act("submit", fields=ref)
    queue = act("inspect", curator=curator)
    check("curator sees only the pending reference and no admin grants",
          queue.get("owner") is False and "curators" not in queue and len(queue["pending"]) == 1
          and all(queue["pending"][0].get(key) == value for key, value in ref.items()))
    entry = {"id": queue["pending"][0]["id"]}
    act("approve", 403, entry, receipt=second["receipt"])
    act("approve", fields=entry, curator=curator)
    act("withdraw", 403, receipt=second["receipt"])
    config = json.loads((folder / "poff.config.json").read_text())
    links = [item for item in config["tree"] if item.get("hostEntryId") == entry["id"]]
    check("Host publishes only a direct reference without copying or trusting the source",
          len(links) == 1 and links[0].get("remoteNodeId") == publisher.identity
          and links[0].get("remoteWorkId") == ref["workId"] and links[0].get("externalWork") is True
          and not (folder / links[0]["path"]).exists() and not (folder / ".poff-node-addresses.json").exists()
          and ref["title"].encode() in public_view())
    # An approved submission is public, but only this Node's editor can check it.
    selection = {"path": links[0]["path"], "reference": {"nodeId": publisher.identity, "workId": ref["workId"]}}
    for role, credential in (("visitor", None), ("publisher editor", foreign_editor),
                             ("curator token in editor header", curator), ("receipt in editor header", second["receipt"])):
        denied = route(host, "remote-reference-status", selection, credential)
        check(f"Host denies reference checks to {role}", denied.get("ok") is False
              and denied.get("allowed") is False and "status" not in denied)
    status = route(host, "remote-reference-status", selection, owner)
    check("Host editor sees Unknown before manual confirmation", status.get("ok") is True
          and status.get("status") == "unknown" and not (folder / ".poff-node-addresses.json").exists())
    changed = {**selection, "reference": {**selection["reference"], "nodeId": host.identity}}
    stale = route(host, "remote-reference-status", changed, owner)
    check("Host rejects stale selections without changing the reference", stale.get("ok") is False
          and stale.get("staleTarget") is True and json.loads((folder / "poff.config.json").read_text())["tree"] == config["tree"])
    act("remove", fields=entry, curator=curator)
    act("revoke", fields={"credentialId": grant["credential"]["id"]}, token=owner)
    act("inspect", 403, curator=curator)
    final = act("inspect", token=owner)
    check("Host removal preserves publisher bytes and stable Work ID",
          final["entries"] == [] and final["pending"] == [] and ref["title"].encode() not in public_view()
          and source.read_bytes() == original
          and json.loads((source.parent / ".works" / "source.txt.config.json").read_text())["id"] == ref["workId"])


def check_move_recovery(consumer, publisher, editor, foreign_editor, check):
    public = consumer.directory / "public"
    origin = public / "outbox"
    target = public / "inbox"
    probe = public / "probe"
    for folder in (origin, target, probe):
        folder.mkdir()
    (probe / "a.txt").write_bytes(b"probe")
    source = publisher.directory / "public" / "source.txt"
    owner_metadata = source.parent / ".works" / "source.txt.config.json"
    original = (source.read_bytes(), owner_metadata.read_bytes())
    ref = {"nodeId": publisher.identity, "workId": json.loads(original[1])["id"]}
    edge = {"name": "pin", "path": "pin", "type": "file", "externalWork": True,
            "pageLink": "https://publisher.example/?view=1&file=source.txt",
            "remoteNodeId": ref["nodeId"], "remoteWorkId": ref["workId"]}
    write_json(origin / "poff.config.json", {"id": "poff_runtime_outbox", "tree": [edge]})
    work_id = "poff_runtime_letter"
    data = b"one original\n"
    (origin / "letter.txt").write_bytes(data)
    layout = origin / ".works/letter.txt.layout"
    layout.mkdir(parents=True)
    (layout / "template.hbs").write_bytes(b"{{title}}")
    metadata = origin / ".works/letter.txt.config.json"
    write_json(metadata, {"id": work_id, "name": "letter.txt", "type": "file", "path": "letter.txt"})

    def tree(folder):
        return json.loads((folder / "poff.config.json").read_bytes())["tree"]

    def interrupt(kind, name, destination, **fields):
        flag = consumer.directory / ("interrupt-" + kind)
        flag.touch(exist_ok=False)
        try:
            status, body = request(consumer, "/index.php?edit=move&path=outbox/" + name,
                                   {"destination": "inbox", "name": destination, **fields}, editor)
        finally:
            flag.unlink()
        check(f"Interrupted {kind} Move at the requested checkpoint",
              status == 503 and body == ("interrupted-" + kind).encode())

    def try_replay(journal_name, conflict, contents, label):
        # Each interrupted operation must complete before another mutation can run.
        journal = public / ".works" / journal_name
        pending = journal.read_bytes()
        check("Apache protects " + journal_name, request(consumer, "/.works/" + journal_name)[0] == 403)

        def rename_probe(old, new, status, credential=editor):
            return json_request(consumer, "/index.php?edit=move&path=probe/" + old,
                                {"destination": "probe", "name": new}, credential, status)

        def interrupted_state():
            return {path: path.read_bytes() for path in (journal, origin / "poff.config.json",
                    target / "poff.config.json", probe / "a.txt", target / "Readme",
                    metadata, layout / "template.hbs", conflict) if path.exists()}

        before = interrupted_state()
        for role, token in (("guest", None), ("foreign editor", foreign_editor)):
            denied = rename_probe("a.txt", "b.txt", 403, token)
            check(f"{role} cannot trigger {journal_name}", denied.get("allowed") is False
                  and before == interrupted_state() and not (probe / "b.txt").exists())
        with conflict.open("xb") as stream:
            stream.write(contents)
        before = interrupted_state()
        blocked = rename_probe("a.txt", "b.txt", 400)
        check(label, bool(pending) and blocked.get("error") and (probe / "a.txt").read_bytes() == b"probe"
              and not (probe / "b.txt").exists() and before == interrupted_state())
        conflict.unlink()  # Only the synthetic conflict created above.
        for old, new in (("a.txt", "b.txt"), ("b.txt", "a.txt")):
            result = rename_probe(old, new, 200)
            fail_unless(result.get("moved") and not journal.exists() and not (probe / old).exists()
                        and (probe / new).read_bytes() == b"probe", "pending Move did not recover cleanly")

    interrupt("file", "letter.txt", "Readme")
    final_metadata = target / ".works/Readme.config.json"
    check("File moved before its sidecars", not (origin / "letter.txt").exists()
          and (target / "Readme").read_bytes() == data and metadata.is_file() and not final_metadata.exists())
    try_replay(".poff-move-recovery.json", layout / "poff.node.json",
               json.dumps({"schemaVersion": 1, "id": publisher.identity}).encode(),
               "File Move keeps its journal across an ownership conflict")
    stored = json.loads(final_metadata.read_bytes())
    check("File Move recovers the original Work and layout exactly once",
          stored["id"] == work_id and stored["size"] == len(data) and stored["path"] == "Readme"
          and not metadata.exists() and not layout.exists() and (target / "Readme").read_bytes() == data
          and (target / ".works/Readme.layout/template.hbs").read_bytes() == b"{{title}}"
          and not any(row.get("name") == "letter.txt" for row in tree(origin))
          and sum(row.get("name") == "Readme" for row in tree(target)) == 1)

    def edges(folder):
        return [row["path"] for row in tree(folder)
                if row.get("remoteNodeId") == ref["nodeId"] and row.get("remoteWorkId") == ref["workId"]]

    interrupt("mount", "pin", "article", reference=ref)
    check("Mounted destination committed before origin removal", edges(origin) == ["pin"] and edges(target) == ["article"])
    try_replay(".poff-reference-move.json", target / "article", b"local collision",
               "Mounted Move keeps its journal across a local collision")
    check("Mounted Move recovers one edge without changing publisher data",
          not edges(origin) and edges(target) == ["article"] and not (target / "article").exists()
          and original == (source.read_bytes(), owner_metadata.read_bytes()))


def check_https_editor(provider, consumer, host, password, check):
    """Inspect real Set-Cookie attributes via a verified loopback TLS connection."""
    fail_unless(provider.tls and host.tls and not consumer.tls, "expected two TLS Nodes and an HTTP Node")
    auth = "/index.php?edit=auth"
    config = "/index.php?edit=config&path="
    jar = http.cookiejar.CookieJar()
    login = json_request(provider, auth, {
        "intent": "login", "credentialVersion": "2", "password": password,
    }, cookies=jar)
    bearer = login.get("authToken")
    fail_unless(isinstance(bearer, str) and bearer, "missing TLS editor grant")

    names = {"PHPSESSID", "poff_editor_auth"}
    issued = [cookie for cookie in jar if cookie.name in names]
    check("TLS protects both host-only editor cookies",
          len(issued) == 2 and {cookie.name for cookie in issued} == names
          and all(cookie.secure and cookie.path == "/" and not cookie.domain_specified
                  and cookie.has_nonstandard_attr("HttpOnly")
                  and cookie.get_nonstandard_attr("SameSite") == "Strict" for cookie in issued))
    # Cookies are host-scoped, even across different ports. Inspect locally before
    # sending anything to the HTTP fixture. Keep cookie values out of the report.
    plain = urllib.request.Request(consumer.origin + config)
    jar.add_cookie_header(plain)
    check("TLS cookies stay off plaintext requests", not plain.has_header("Cookie"))
    # Both loopback TLS servers share a hostname. Confirm the foreign server
    # actually receives both cookies. Its response must not change the issuer jar.
    foreign = http.cookiejar.CookieJar()
    for cookie in issued:
        foreign.set_cookie(cookie)
    probe = urllib.request.Request(host.origin + config)
    foreign.add_cookie_header(probe)
    sent = {item.strip().split("=", 1)[0] for item in probe.get_header("Cookie", "").split(";")}
    check("TLS cookies restore only the issuing Node",
          sent == names and json_request(host, config, cookies=foreign, expected_status=403).get("allowed") is False
          and json_request(provider, config, cookies=jar).get("allowed") is True
          and json_request(consumer, config, cookies=jar, expected_status=403).get("allowed") is False)
    logout = json_request(provider, auth, {"intent": "logout"}, token=bearer, cookies=jar)
    check("TLS logout removes the editor cookie and revokes its bearer",
          logout.get("authenticated") is False and all(cookie.name != "poff_editor_auth" for cookie in jar)
          and json_request(provider, config, token=bearer, expected_status=403).get("allowed") is False
          and json_request(provider, config, cookies=jar, expected_status=403).get("allowed") is False)


def check_editor_lifecycle(consumer, publisher, password, first_token, publisher_token, check):
    auth = "/index.php?edit=auth"
    config = "/index.php?edit=config&path="
    publisher_auth = publisher.directory / "public/.poff-auth.php"
    previous = publisher_auth.read_bytes()

    def login(secret, expected=200):
        cookies = http.cookiejar.CookieJar()
        result = json_request(consumer, auth, {"intent": "login", "credentialVersion": "2", "password": secret},
                              expected_status=expected, cookies=cookies)
        if expected == 403:
            fail_unless(result.get("allowed") is False and not result.get("authToken"), "old password accepted")
            return
        fail_unless(result["auth"]["credential"]["version"] == 2 and result.get("authToken"), "expected v2 login")
        return result["authToken"], cookies

    def snapshot(cookies, name):
        selected = http.cookiejar.CookieJar()
        for cookie in cookies:
            if cookie.name == name:
                selected.set_cookie(cookie)
        fail_unless(len(selected) == 1, "missing or duplicate " + name)
        return selected

    def access(allowed, token=None, cookies=None, node=consumer):
        result = json_request(node, config, token=token, cookies=cookies, expected_status=200 if allowed else 403)
        return result.get("allowed") is allowed

    # A new jar for each login. Preserve copies of credentials as they were before rotation.
    token, cookies = login(password)
    session = snapshot(cookies, "PHPSESSID")
    grant = snapshot(cookies, "poff_editor_auth")
    check("Both editor cookies independently identify the local grant",
          access(True, cookies=session) and access(True, cookies=grant) and access(True, token))
    check("An explicit foreign bearer cannot use a cached local session",
          access(False, publisher_token, cookies))
    logged_out = json_request(consumer, auth, {"intent": "logout"}, token, cookies=cookies)
    check("Logout invalidates the selected editor grant only",
          logged_out.get("authenticated") is False and not logged_out["auth"]["canEdit"]
          and access(False, token) and access(False, cookies=session) and access(False, cookies=grant)
          and access(True, first_token))

    # The other browser must lose its grant even though its session ID is not rotated here.
    other_token, other_cookies = login(password)
    other_session = snapshot(other_cookies, "PHPSESSID")
    other_grant = snapshot(other_cookies, "poff_editor_auth")
    check("Second browser is active before password change",
          access(True, other_token) and access(True, cookies=other_session) and access(True, cookies=other_grant))
    token, cookies = login(password)
    old_session = snapshot(cookies, "PHPSESSID")
    old_grant = snapshot(cookies, "poff_editor_auth")
    replacement = secrets.token_hex(24)
    changed = json_request(consumer, auth, {
        "intent": "change-password", "currentPassword": password,
        "newPassword": replacement, "confirmPassword": replacement,
    }, token, cookies=cookies)
    current = changed.get("authToken")
    new_session = snapshot(cookies, "PHPSESSID")
    check("Password change invalidates earlier sessions and preserves the new editor",
          changed.get("changed") is True and changed["auth"]["canEdit"] is True
          and current and current not in (first_token, token, other_token)
          and next(iter(new_session)).value != next(iter(old_session)).value
          and access(False, first_token) and access(False, token)
          and access(False, other_token) and access(False, cookies=other_session) and access(False, cookies=other_grant)
          and access(False, cookies=old_session) and access(False, cookies=old_grant)
          and access(True, current) and access(True, cookies=new_session)
          and access(True, cookies=snapshot(cookies, "poff_editor_auth")))
    login(password, 403)
    fresh, _ = login(replacement)
    check("New password permits fresh login", access(True, fresh))
    check("Changing the consumer password leaves publisher access intact",
          publisher_auth.read_bytes() == previous and access(True, publisher_token, node=publisher)
          and access(False, current, node=publisher))


def check_runtime(nodes, password):
    consumer, provider = nodes[:2]
    checks = []

    def check(name, passed):
        fail_unless(passed, name)
        checks.append(name)

    for node in nodes:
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
    for node in nodes:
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
    if len(nodes) == 4:
        publisher, host = nodes[2:]
        selected = next(item for item in discovery["available"] if item.get("workIdentity") == settings["workIdentity"])
        check_remote_save(consumer, provider, tokens[0], selected, check)
        check_host(publisher, host, tokens[3], tokens[2], check)
        check_move_recovery(consumer, publisher, tokens[0], tokens[2], check)
        check_editor_lifecycle(consumer, publisher, password, tokens[0], tokens[2], check)
        check_https_editor(provider, consumer, host, password, check)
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


def verify_copies(nodes, expected):
    digest = candidate_digest(nodes[0])
    fail_unless(expected is None or digest == expected, "candidate does not match the expected SHA-256")
    fail_unless(all(candidate_digest(node) == digest for node in nodes[1:]), "candidate changed during preparation")
    return digest


def check_install(node, parent_url, parent_id):
    public = node.directory / "public"
    (public / "readiness.txt").unlink()
    fail_unless({file.name for file in public.iterdir()} == {".htaccess", "index.php"}, "install root already seeded")
    work_id = None
    for _ in range(2):
        status, _shell = request(node, "/index.php")
        fail_unless(status == 200, f"fresh Node failed to open (HTTP {status})")
        status, body = request(node, "/index.php?view=1&path=")
        fail_unless(status == 200 and b'folder-view-summary' in body, "fresh Folder failed to render")
        fail_unless(b'<svg class="poff-default-layout__profile"' in body and b'poff.profile.jpg' not in body,
                    "fresh Folder missing its inline profile icon")
        config = json.loads((public / "poff.config.json").read_text(encoding="utf-8"))
        current = config.get("id")
        fail_unless(isinstance(current, str) and current and (work_id is None or current == work_id),
                    "root Work identity missing or changed")
        work_id = current
        tree = config.get("tree")
        fail_unless(isinstance(tree, list) and all(isinstance(row, dict) for row in tree), "invalid install tree")
        # Apache's protection file may appear as hidden metadata, never as a public Work.
        tree = [row for row in tree if not (row.get("name") == ".htaccess" and row.get("type") == "file"
                                           and row.get("visible") is False)]
        fail_unless(b".htaccess" not in body, "Apache policy shown in fresh Folder")
        links = re.findall(r'<details class="folder-parent-link"[^>]*>(.*?)</details>', body.decode(), re.S)
        if parent_url is None:
            fail_unless(tree == [] and not links, "ordinary candidate seeded a parent or other Work")
        else:
            expected = {"protocol": "poff-node/1", "baseUrl": parent_url, "nodeId": parent_id}
            fail_unless(len(tree) == 1, "expected one starter parent")
            link = tree[0]
            fail_unless(link.get("name") == "Mother" and link.get("type") == "parentlink"
                        and link.get("kind") == "link" and link.get("visible") is True
                        and link.get("externalNode") is True and link.get("poffNode") == expected
                        and link.get("linkUrl") == link.get("baseUrl") == parent_url
                        and link.get("remoteNodeId") == parent_id, "incorrect starter parent metadata")
            fail_unless(len(links) == 1 and f'href="{parent_url}"' in html.unescape(links[0])
                        and f"<code>{parent_id}</code>" in links[0], "incorrect rendered starter parent")
            identity = public / "poff.node.json"
            if identity.exists():
                fail_unless(json.loads(identity.read_text()).get("id") != parent_id, "inherited parent identity")
        fail_unless(not any((public / name).exists() for name in
                            (".poff-node-addresses.json", ".poff-auth.php", "auth.config.php")),
                    "fresh Node created an address registry or authentication file")
    guest = json_request(node, "/index.php?edit=config&path=", expected_status=403)
    fail_unless(guest.get("allowed") is False, "fresh Node allowed anonymous editing")
    return "starter" if parent_url else "ordinary"


def start_node(workers, node, env, php_cgi, apache, provider, *, prepend=None):
    trust = ["-d", f"curl.cainfo={provider.certificate}"] if "POFF_CONVERTER_PEER_CREDENTIALS" in env else []
    fastcgi = workers.enter_context(worker([
        php_cgi, "-n", *trust, *(["-d", f"auto_prepend_file={prepend}"] if prepend else []),
        "-d", f"session.save_path={node.directory / 'sessions'}", "-d",
        "cgi.force_redirect=0", "-b", f"{LOOPBACK}:{node.fastcgi_port}",
    ], node.directory / "public", env, node.directory / "php-cgi.log"))
    httpd = workers.enter_context(worker([
        apache, "-X", "-f", node.directory / "httpd.conf",
    ], node.directory, isolated_environment(node.directory), node.directory / "httpd.log"))
    await_apache(node, [fastcgi, httpd])


def prepare_nodes(workspace, names, inputs, fixture, tls_provider, *, tls_host=False):
    with contextlib.ExitStack() as reservations:
        ports = []
        for _ in range(2 * len(names)):
            sock = reservations.enter_context(socket.socket())
            sock.bind((LOOPBACK, 0))
            ports.append(sock.getsockname()[1])
        return [
            prepare_node(workspace, name, fixture(name), inputs, ports[2 * i], ports[2 * i + 1],
                         provider=name == "provider",
                         tls=(tls_provider and name == "provider") or (tls_host and name == "host"))
            for i, name in enumerate(names)
        ]


def run(args, workspace):
    inputs = read_fixture_inputs(args.php, workspace)
    names = ["consumer", "provider"]
    if args.four_nodes:
        names.extend(["publisher", "host"])
    if args.check_install:
        names.append("install")
    nodes = prepare_nodes(workspace, names, inputs, lambda _: args.candidate, args.four_nodes,
                          tls_host=args.four_nodes)

    digest = verify_copies(nodes, args.sha256)
    fail_unless(len({node.identity for node in nodes}) == len(nodes), "duplicate fixture identity")
    configured = nodes[:-1] if args.check_install else nodes
    report = {"candidateSha256": digest, "nodes": len(configured), "status": "prepared"}
    if not args.check_config and not args.execute:
        return report

    modules = args.apache_modules or args.apache.parent.parent / "modules"
    static_modules = set(subprocess.run(
        [args.apache, "-l"], cwd=workspace, env=isolated_environment(workspace),
        text=True, capture_output=True, check=True, timeout=10,
    ).stdout.split())
    for node in nodes:
        if node.tls:
            prepare_certificate(node)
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
        peer_secret = secrets.token_hex(32) if args.four_nodes else None
        for node in nodes:
            env = runtime_environment(node, nodes[0], nodes[1], peer_secret)
            prepend = None
            if args.four_nodes and node is nodes[0]:
                prepend = node.directory / "interrupt.php"
                shutil.copyfile(ROOT / "tests/php_runtime_move_interrupt.php", prepend)
            start_node(workers, node, env, args.php_cgi, args.apache, nodes[1], prepend=prepend)
        if args.check_install:
            report["install"] = check_install(nodes[-1], args.parent_url, args.parent_id)
        report["checks"] = check_runtime(configured, inputs["password"])
        if args.check_install:
            for node in configured:
                config = json.loads((node.directory / "public/poff.config.json").read_text())
                fail_unless(not any(row.get("type") == "parentlink" for row in config.get("tree", [])),
                            "existing Node was given a starter parent")
    report["status"] = "runtime-smoke-passed"
    return report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--candidate", required=True, type=candidate_file)
    parser.add_argument("--sha256", type=expected_digest, help="check every copied entrypoint before startup")
    parser.add_argument("--check-install", action="store_true", help="also exercise first start and reload")
    parser.add_argument("--parent-url", help="expected starter HTTPS URL (never fetched)")
    parser.add_argument("--parent-id", help="expected starter parent Node ID")
    parser.add_argument("--php", type=binary, default="php", help="PHP CLI for synthetic fixtures only")
    parser.add_argument("--four-nodes", action="store_true",
                        help="also check signed consumer-local save, publisher/Host moderation and Move recovery")
    parser.add_argument("--apache", type=binary)
    parser.add_argument("--apache-modules", type=Path)
    parser.add_argument("--php-cgi", type=binary)
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument("--check-config", action="store_true", help="check Apache configuration without starting a service")
    modes.add_argument("--execute", action="store_true", help="run the trusted candidate in disposable loopback Nodes")
    args = parser.parse_args()
    if args.check_install and not args.execute:
        parser.error("--check-install requires --execute")
    if args.parent_url is not None or args.parent_id is not None:
        if not (args.check_install and args.parent_url and args.parent_id):
            parser.error("pass --parent-url and --parent-id together with --check-install")
        parsed = urllib.parse.urlsplit(args.parent_url)
        if (parsed.scheme != "https" or not parsed.hostname or parsed.username is not None
                or parsed.query or parsed.fragment or not re.fullmatch(r"poff_node_[0-9a-f]{32}", args.parent_id)):
            parser.error("expected an HTTPS URL and a valid PageOff Node ID")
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
    except (argparse.ArgumentTypeError, OSError, RuntimeError, subprocess.SubprocessError, ValueError, KeyError) as error:
        parser.exit(1, f"PageOff candidate verification failed: {error}\n")
    finally:
        signal.alarm(0)
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
