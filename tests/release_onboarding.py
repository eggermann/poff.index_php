"""Check an actual first installation, local editor bootstrap and the three Mother layouts."""
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

from release_recovery import options, rt, serve

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent


def check(tmp, args):
    php = rt.binary("php")
    inputs = rt.read_fixture_inputs(php, tmp)
    fresh, mother = rt.prepare_nodes(tmp, ["install", "mother"], inputs, lambda _: args.candidate, False)
    rt.verify_copies([fresh, mother], args.sha256)
    public = fresh.directory / "public"
    with serve(fresh, args):
        (public / "readiness.txt").unlink()
        rt.fail_unless(rt.request(fresh, "/index.php")[0] == 200, "first visit failed")
        endpoint = "/index.php?edit=config&path="
        rt.json_request(fresh, endpoint, expected_status=403)
        cmd = [php, ROOT / "scripts/runtime/setup-editor.php", public]
        setup = subprocess.run(cmd, capture_output=True, timeout=10, check=True)
        password = setup.stdout.decode().strip()
        auth = public / ".poff-auth.php"
        before = auth.read_bytes()
        rt.fail_unless(len(password) == 40 and password.encode() not in before and
                       auth.stat().st_mode & 0o077 == 0, "password storage")
        again = subprocess.run(cmd, capture_output=True, timeout=10)
        rt.fail_unless(again.returncode == 1 and not again.stdout and auth.read_bytes() == before,
                       "setup must refuse replacement")
        rt.fail_unless(rt.request(fresh, "/.poff-auth.php")[0] == 403, "auth file exposed")
        subprocess.run([rt.binary("node"), HERE / "release_onboarding.cjs"], input=json.dumps({
            "url": fresh.base_url, "password": password, "root": str(public),
        }), text=True, check=True, timeout=80, cwd=tmp)
    site = mother.directory / "public"
    for entry in list(site.iterdir()):
        if entry.name not in ["index.php", ".htaccess", "readiness.txt"]:
            shutil.rmtree(entry) if entry.is_dir() else entry.unlink()
    shutil.copytree(ROOT / "src/mother", site, dirs_exist_ok=True)
    with serve(mother, args):
        (site / "readiness.txt").unlink()
        subprocess.run([rt.binary("node"), HERE / "release_onboarding.cjs"], input=json.dumps({
            "url": mother.base_url, "mother": True,
        }), text=True, check=True, timeout=60, cwd=tmp)


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="pageoff-first-use-") as directory:
        check(Path(directory).resolve(), options())
