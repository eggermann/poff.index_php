"""Run Chromium journeys on four disposable copies of an explicitly trusted candidate."""
import argparse
import contextlib
import hashlib
import importlib.util
import json
import os
from pathlib import Path
import shutil
import signal
import subprocess
import sys
import tempfile

HERE = Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("candidate", HERE.parent / "scripts/runtime/verify-candidate.py")
runner = importlib.util.module_from_spec(spec)
sys.modules[spec.name] = runner
spec.loader.exec_module(runner)


def check_standalone_context(workspace, consumer, report):
    source = HERE.parent / 'src/assets/js/edit/prompt/shared-work-prompt.json'
    canonical = json.dumps(json.loads(source.read_text()), ensure_ascii=False, separators=(',', ':'))
    expected = hashlib.sha256(canonical.encode()).hexdigest()
    adjacent = workspace / 'assets/js/edit/prompt/shared-work-prompt.json'
    results = []
    for neighbor in (False, True):
        if neighbor:
            (consumer.directory / 'src').mkdir()
            (consumer.directory / 'build').mkdir()
            (consumer.directory / 'build/BuildConfig.php').write_text('<?php // Adjacent project marker')
            adjacent.parent.mkdir(parents=True)
            runner.write_json(adjacent, {'lead': 'Neighbor prompt marker'})
        report.unlink(missing_ok=True)
        status, _ = runner.request(consumer, '/index.php?ajax=node-identity&testPrompt=1')
        if status != 200 or not report.is_file():
            raise RuntimeError('Unavailable single-file prompt helper')
        results.append(json.loads(report.read_text()))
    if results != [{'digest': expected, 'guidance': True, 'neighbor': False, 'localRoot': True}] * 2:
        raise RuntimeError('Standalone root or shared prompt differs with adjacent project data: ' + str(results))


def prepare_operator_root(node):
    # Serve public assets from the selected data directory. Only the entrypoint
    # links back to the separate installation, which has its own decoy metadata.
    entry = node.directory / "public"
    data = node.directory / "data"
    data.mkdir()
    (data / "index.php").symlink_to(entry / "index.php")
    for name in (".htaccess", "readiness.txt", "source.txt", "poff.node.json", ".poff-auth.php"):
        shutil.copy(entry / name, data / name)
    (entry / ".poff-auth.php").write_text("<?php return [];")
    runner.write_json(entry / "poff.node.json", {"schemaVersion": 1, "id": "poff_node_" + "a" * 32})
    for folder in (data, entry):
        (folder / "album/.layout").mkdir(parents=True)
        (folder / "album/.layout/style.css").write_text("body{}")
        (folder / "album/room").mkdir()
        runner.write_json(folder / "album/poff.config.json", {"categories": [folder.name]})
    runner.write_json(data / "poff.config.json", {"title": "Selected Node", "id": "poff_runtime_selected"})
    (data / ".layout").mkdir()
    shutil.copy(HERE.parent / "src/includes/worktypes/templates/layout/default/poff.profile.jpg", data / ".layout")
    return data


def check_operator_root(node, data, password):
    entry = node.directory / "public"

    def snapshot():
        return {p.relative_to(entry): p.read_bytes() if p.is_file() else None
                for p in entry.rglob("*") if p != entry / "index.php"}

    before = snapshot()
    config = "/index.php?edit=config&path=source.txt"
    guest = runner.json_request(node, config + "&testRoot=1", expected_status=403)
    report = json.loads((node.directory / "operator-report.json").read_text())
    expected = {"separate": True, "root": True, "layout": True, "categories": ["data"],
                "inherited": "album/.layout"}
    runner.fail_unless(report == expected, f"operator root helpers: {report}")
    metadata = data / ".works/source.txt.config.json"
    runner.fail_unless(guest.get("allowed") is False and not metadata.exists(), "anonymous editor access")
    token = runner.json_request(node, "/index.php?edit=auth", {
        "intent": "login", "password": password, "credentialVersion": "2",
    }).get("authToken")
    runner.fail_unless(token, "operator editor login")
    # Empty provider key exercises authorization and the local validation branch only.
    models = "/index.php?edit=models"
    payload = {"provider": "openai", "apiKey": ""}
    runner.json_request(node, models, payload, expected_status=403)
    catalog = runner.json_request(node, models, payload, token=token)
    runner.fail_unless(catalog.get("allowed") and catalog.get("models") and catalog.get("error"),
                       "authenticated model discovery")
    result = runner.json_request(node, config, token=token)
    runner.fail_unless(result.get("allowed") and metadata.is_file()
                       and json.loads(metadata.read_text())["id"] == result["config"]["id"], "operator metadata")
    runner.fail_unless(result["importDestination"] == {
        "path": "", "selectionPath": "source.txt", "workId": "poff_runtime_selected",
    }, "file imports into operator root")
    fresh = data / "fresh"
    fresh.mkdir()
    (fresh / "leaf.txt").write_text("Local")
    for selection in ("fresh/leaf.txt", "fresh/leaf.txt/.layout"):
        target = runner.json_request(node, "/index.php?edit=config&path=" + selection, token=token)
        runner.fail_unless(target["importDestination"] == {
            "path": "fresh", "selectionPath": selection, "workId": "",
        } and not (fresh / "poff.config.json").exists(), "uninitialized parent must remain untouched")
    target = runner.json_request(node, "/index.php?edit=config&path=fresh/.layout", token=token)
    parent_id = json.loads((fresh / "poff.config.json").read_text())["id"]
    runner.fail_unless(parent_id and target["importDestination"] == {
        "path": "fresh", "selectionPath": "fresh/.layout", "workId": parent_id,
    }, "folder layout must import into its subject")
    work_id = result["config"]["id"]
    saved = runner.json_request(node, "/index.php?edit=save&path=source.txt", {
        "workId": work_id, "title": "Operator edit", "base": str(entry),
    }, token=token)
    stored = json.loads(metadata.read_text())
    runner.fail_unless(saved.get("saved") and stored["id"] == work_id and stored["title"] == "Operator edit",
                       "operator editor save")
    exported = runner.route(node, "export-content", base=str(entry))
    runner.fail_unless(exported.get("source", {}).get("nodeId") == node.identity, "operator identity")
    for private in ("/.poff-auth.php", "/poff.config.json", "/.works/source.txt.config.json"):
        runner.fail_unless(runner.request(node, private)[0] == 403, "operator private assets")
    profile = ".layout/poff.profile.jpg"
    status, html = runner.request(node, "/index.php?view=1&path=")
    runner.fail_unless(status == 200 and b"Selected Node" in html and f'src="{profile}"'.encode() in html,
                       "operator profile markup")
    runner.fail_unless(runner.request(node, "/" + profile) == (200, (data / profile).read_bytes()), "operator profile")
    (data / profile).unlink()
    status, html = runner.request(node, "/index.php?view=1&path=")
    runner.fail_unless(status == 200 and b'<svg class="poff-default-layout__profile"' in html,
                       "missing operator profile fallback")
    check_slug_limits(node, data, token)
    runner.fail_unless(snapshot() == before, "entrypoint directory changed during operator requests")


def check_slug_limits(node, data, token):
    route = "/index.php?ajax=resolve&slug="
    found = runner.json_request(node, route + "room")
    runner.fail_unless(found.get("path") == "album/room", "slug lookup under operator root")
    child = data / "separate"
    child.mkdir()
    runner.write_json(child / "poff.node.json", {"schemaVersion": 1, "id": "poff_node_" + "b" * 32})
    (child / "private-note.txt").write_text("Independent")
    for slug in ("separate", "private-note-txt"):
        reply = runner.json_request(node, route + slug, expected_status=404)
        runner.fail_unless(reply.get("resolved") is False, "child Node slug returned")
    # Neither sibling exceeds the single-folder limit. The combined walk must stop.
    for name in ("first-budget", "second-budget"):
        folder = data / name
        folder.mkdir()
        runner.write_json(folder / "poff.config.json", {"tree": [
            {"name": f"item-{i}", "type": "link", "linkUrl": "https://publisher.example/", "visible": False}
            for i in range(2501)
        ]})
    for query, auth in (("absent", None), ("absent&edit=true", token)):
        reply = runner.json_request(node, route + query, token=auth, expected_status=413)
        runner.fail_unless(reply.get("resolved") is False and "path" not in reply, "partial slug result")


def run(args, workspace):
    inputs = runner.read_fixture_inputs(runner.binary("php"), workspace)
    nodes = runner.prepare_nodes(workspace, ["consumer", "provider", "publisher", "host"], inputs,
                                 lambda _: args.candidate, tls_provider=False)
    digest = runner.verify_copies(nodes, args.sha256)
    consumer, provider, publisher, host = nodes
    (publisher.directory / "public/story.md").write_text("# First draft\n")
    runner.write_json(publisher.directory / "public/.works/story.md.config.json", {"id": "poff_runtime_story"})
    album = publisher.directory / "public/album"
    (album / "Spring show").mkdir(parents=True)
    runner.write_json(album / "poff.config.json", {"id": "poff_runtime_album"})
    runner.write_json(album / "Spring show/poff.config.json", {"id": "poff_runtime_spring"})
    (album / "Spring show/program.md").write_text("# Exhibition program")
    # The single-file Worktype loader must ignore neighboring source-like folders.
    neighbor = consumer.directory / "worktypes/templates"
    (neighbor / "layout/default").mkdir(parents=True)
    (neighbor / "layout/default/template.hbs").write_text("<div>Neighbor wrapper</div>")
    (neighbor / "folder.hbs").write_text("<div>Neighbor folder</div>")
    (consumer.directory / "public/archive").mkdir()
    (consumer.directory / "public/child").mkdir()
    runner.write_json(consumer.directory / "public/child/poff.node.json", {"schemaVersion": 1, "id": provider.identity})
    (consumer.directory / "public/child/local.txt").write_text("Child only")
    (consumer.directory / "public/alias").symlink_to(publisher.directory / "public", target_is_directory=True)
    modules = args.apache_modules or args.apache.parent.parent / "modules"
    builtins = set(subprocess.check_output([args.apache, "-l"], text=True, timeout=5).split())
    operator_root = prepare_operator_root(provider)
    prompt_report = consumer.directory / 'prompt-report.json'
    with contextlib.ExitStack() as workers:
        for node in nodes:
            config = runner.apache_config(node, modules, builtins,
                                          document_root=operator_root if node is provider else None)
            (node.directory / "httpd.conf").write_text(config)
            env = runner.runtime_environment(node, consumer, provider, None)
            env.pop("POFF_ALLOW_PRIVATE_CONVERTER_HOSTS", None)
            prepend = None
            if node is provider:
                env["POFF_TEST_OPERATOR_ROOT"] = str(operator_root)
                prepend = HERE / "php_operator_root.php"
            if node is consumer:
                env["POFF_TEST_PROMPT_REPORT"] = str(prompt_report)
            if node in (consumer, host):
                env["POFF_TEST_OUTAGE"] = str(consumer.directory / "outage")
                env["POFF_TEST_PUBLISHER_PORT"] = str(publisher.port)
                prepend = HERE / "php_browser_publisher.php"
            runner.start_node(workers, node, env, args.php_cgi, args.apache, provider, prepend=prepend)
        check_operator_root(provider, operator_root, inputs["password"])
        check_standalone_context(workspace, consumer, prompt_report)
        payload = {
            "sourceUI": args.source_ui,
            "password": inputs["password"],
            "nodes": {node.directory.name: {"url": node.base_url, "id": node.identity,
                                            "root": str(node.directory / "public")} for node in nodes},
        }
        subprocess.run([runner.binary("node"), HERE / "runtime_browser.cjs"], cwd=workspace, check=True,
                       input=json.dumps(payload), text=True, timeout=110)
        print(f"Browser UI: {'source' if args.source_ui else 'packaged'} SHA-256 {digest}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--candidate", required=True, type=runner.candidate_file)
    parser.add_argument("--sha256", required=True, type=runner.expected_digest)
    parser.add_argument("--source-ui", action="store_true", help="override packaged UI for source tests only")
    parser.add_argument("--apache", required=True, type=runner.binary)
    parser.add_argument("--apache-modules", type=Path)
    parser.add_argument("--php-cgi", required=True, type=runner.binary)
    args = parser.parse_args()
    if os.geteuid() == 0:
        parser.error("run as a normal user")

    def stop(_signum, _frame):
        raise KeyboardInterrupt

    signal.signal(signal.SIGTERM, stop)
    with tempfile.TemporaryDirectory(prefix="poff-browser-") as tmp:
        run(args, Path(tmp).resolve())
