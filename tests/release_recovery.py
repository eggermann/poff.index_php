"""Rehearse an offline restore and a code-only rollback with synthetic Node data."""
import argparse
import contextlib
import socket
import time
from pathlib import Path
import shutil
import subprocess
import tempfile

from runtime_browser import runner as rt


def options(previous=False):
    parser = argparse.ArgumentParser(description=__doc__)
    for name in (["candidate", "previous"] if previous else ["candidate"]):
        parser.add_argument("--" + name, required=True, type=rt.candidate_file)
        parser.add_argument("--" + ("previous-" if name == "previous" else "") + "sha256",
                            required=True, type=rt.expected_digest)
    parser.add_argument("--apache", type=rt.binary, required=True)
    parser.add_argument("--php-cgi", type=rt.binary, required=True)
    return parser.parse_args()


@contextlib.contextmanager
def serve(node, args):
    builtins = set(subprocess.check_output([args.apache, "-l"], text=True, timeout=5).split())
    config = rt.apache_config(node, args.apache.parent.parent / "modules", builtins)
    (node.directory / "httpd.conf").write_text(config)
    with contextlib.ExitStack() as workers:
        env = rt.runtime_environment(node, None, None, None)
        rt.start_node(workers, node, env, args.php_cgi, args.apache, node)
        # The static readiness marker can respond before FastCGI listens.
        deadline = time.monotonic() + 5
        while True:
            try:
                with socket.create_connection((rt.LOOPBACK, node.fastcgi_port), timeout=0.3):
                    break
            except OSError:
                if time.monotonic() >= deadline:
                    raise
                time.sleep(0.05)
        yield


def rehearse(workspace, args):
    inputs = rt.read_fixture_inputs(rt.binary("php"), workspace)
    node, = rt.prepare_nodes(workspace, ["host"], inputs, lambda _: args.candidate, False)
    rt.verify_copies([node], args.sha256)
    root = node.directory / "public"
    auth = "/index.php?edit=auth"
    config = "/index.php?edit=config&path="
    ref = dict(kind="file", title="Pending synthetic submission", url="https://publisher.example/",
               nodeId="poff_node_" + "a" * 32, workId="poff_runtime_submission")

    def login():
        return rt.json_request(node, auth, {"intent": "login", "credentialVersion": "2",
                                            "password": inputs["password"]})["authToken"]

    def host(operation, fields=None, **kwargs):
        body = {"operation": operation, "path": "", "hostId": "poff_runtime_host", **(fields or {})}
        return rt.json_request(node, "/index.php?edit=host", body, **kwargs)

    def identity():
        export = rt.route(node, "export-content")
        return export["source"]["nodeId"], next(i["workId"] for i in export["items"] if i["name"] == "source.txt")

    def verify():
        rt.fail_unless(identity() == original, "Node or Work identity changed")
        rt.json_request(node, config, token=owner)
        rt.json_request(node, config, token=revoked, expected_status=403)
        rt.json_request(node, config, expected_status=403)
        rt.fail_unless(host("inspect", token=owner)["mode"] == "CURATED", "Host mode lost")
        queue = host("inspect", curator=curator)
        rt.fail_unless(queue["pending"] == pending, "pending queue changed")
        status, page = rt.request(node, "/index.php?view=1&path=")
        rt.fail_unless(status == 200 and ref["title"].encode() not in page, "private submission visible")
        rt.fail_unless((root / "source.txt").read_bytes() == content, "Work bytes changed")
        rt.fail_unless(rt.request(node, "/poff.config.json")[0] == 403, "metadata protection lost")

    with serve(node, args):
        owner, revoked = login(), login()
        rt.json_request(node, auth, {"intent": "logout"}, token=revoked)
        host("configure", {"mode": "CURATED"}, token=owner)
        curator = host("issue", token=owner)["token"]
        receipt = host("submit", ref)["receipt"]
        pending = host("inspect", curator=curator)["pending"]
        rt.fail_unless(len(pending) == 1, "expected one pending submission")
        original, content = identity(), (root / "source.txt").read_bytes()
        verify()

    # Stop workers before snapshotting. Restore at the same path, including private state.
    backup = workspace / "backup"
    for folder in ("public", "auth"):
        shutil.copytree(node.directory / folder, backup / folder)
    shutil.copyfile(args.previous, root / "index.php")
    rt.verify_copies([node], args.previous_sha256)
    with serve(node, args):
        verify()
        print("Previous entrypoint preserved Work identity, queue, curator, active and revoked grants.")
    for folder in ("public", "auth", "sessions"):
        (node.directory / folder).rename(workspace / ("discard-" + folder))
    (node.directory / "sessions").mkdir(mode=0o700)
    for folder in ("public", "auth"):
        shutil.copytree(backup / folder, node.directory / folder)
    rt.verify_copies([node], args.sha256)
    with serve(node, args):
        verify()
        host("withdraw", receipt=receipt)
        rt.fail_unless(not host("inspect", curator=curator)["pending"], "receipt failed after restore")
        host("withdraw", receipt=receipt, expected_status=403)
        print("Same-path restore passed without old sessions. Receipt worked exactly once.")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="pageoff-restore-") as tmp:
        rehearse(Path(tmp).resolve(), options(previous=True))
