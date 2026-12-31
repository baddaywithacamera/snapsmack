"""Run the Skin Packager refusal and publication paths with disposable files."""

# SNAPSMACK_EOF_HEADER
# Last non-empty line must be the Python SNAPSMACK EOF marker.

from pathlib import Path
from hashlib import sha256
import json
import re
import shutil
import subprocess
import tempfile
from zipfile import ZipFile


repo = Path(__file__).resolve().parents[1]
target = "c0979a578752a684f5756b06a4a87ec5e36abc7d"
stale = "55fe23fee4fc40d39f0a8886bf9eb48a4355f37e"
baseline = "tests/fixtures/skin-version-content-baseline.json"
authority_commit = "2" * 40
authority_paths = (
    "core/skin-security-policy.php",
    "core/manifest-inventory.php",
    "assets/ASSET-INVENTORY.json",
)


def git_bytes(ref, name):
    return subprocess.check_output(["git", "show", f"{ref}:{name}"], cwd=repo)


def verify(root):
    app = root / "smack-central"
    app.mkdir()
    shutil.copy(repo / "smack-central/sc-skins.php", app)
    shutil.copy(repo / "smack-central/sc-skins-signed.php", app)
    shutil.copytree(repo / "core", root / "core")
    (root / "assets").mkdir()
    shutil.copy(repo / "assets/ASSET-INVENTORY.json", root / "assets")
    (root / "releases").mkdir()
    authority = root / "dev-authority"
    for relative in authority_paths:
        expected = authority / relative
        expected.parent.mkdir(parents=True, exist_ok=True)
        expected.write_bytes((root / relative).read_bytes())
    (app / "sc-auth.php").write_text("""<?php
    define('RELEASES_DIR', dirname(__DIR__) . '/releases');
    define('RELEASES_URL', 'https://example.test/releases');
    define('SMACK_RELEASE_PRIVKEY', sodium_bin2hex(sodium_crypto_sign_secretkey(
        sodium_crypto_sign_seed_keypair(str_repeat("x", SODIUM_CRYPTO_SIGN_SEEDBYTES))
    )));
    """)
    (app / "sc-layout-top.php").write_text("")
    (app / "sc-layout-bottom.php").write_text("")
    archive = root / "source.zip"


    def create_source(ref, include_baseline=True):
        paths = subprocess.check_output(
            ["git", "ls-tree", "-r", "--name-only", ref, "--", "skins/alfred"],
            cwd=repo, text=True,
        ).splitlines()
        if include_baseline:
            paths.append(baseline)
        paths.append("core/constants.php")   # SS-1819: the release the commit belongs to
        with ZipFile(archive, "w") as z:
            for name in paths:
                z.writestr(f"snapsmack-{target}/{name}",
                           git_bytes(target if name in (baseline, "core/constants.php") else ref, name))


    runner = root / "request.php"
    runner.write_text("""<?php
    function sc_download_to_file(string $url, string $dest): bool {
        $expected = 'https://github.com/baddaywithacamera/snapsmack/archive/' . $GLOBALS['target'] . '.zip';
        if ($url !== $expected) throw new RuntimeException('Archive request was not pinned.');
        return copy($GLOBALS['argv'][3], $dest);
    }
    function sc_github_get(string $endpoint): array|false {
        if ($endpoint === 'repos/baddaywithacamera/snapsmack/commits/dev') {
            return is_file(__DIR__ . '/github-offline') ? false : ['sha' => $GLOBALS['argv'][4]];
        }
        $prefix = 'repos/baddaywithacamera/snapsmack/contents/';
        if (!str_starts_with($endpoint, $prefix)) throw new RuntimeException('Unexpected GitHub request.');
        [$path, $query] = explode('?', substr($endpoint, strlen($prefix)), 2);
        $path = rawurldecode($path);
        if ($query === 'ref=' . $GLOBALS['argv'][4]) {
            $file = __DIR__ . '/dev-authority/' . $path;
            if (!is_file($file)) return false;
            $bytes = file_get_contents($file);
            return ['type'=>'file', 'path'=>$path, 'size'=>strlen($bytes),
                    'encoding'=>'base64', 'content'=>base64_encode($bytes)];
        }
        if ($query !== 'ref=' . $GLOBALS['target']) throw new RuntimeException('Contents request was not pinned.');
        $zip = new ZipArchive();
        $zip->open($GLOBALS['argv'][3]);
        $archive_prefix = 'snapsmack-' . $GLOBALS['target'] . '/' . $path;
        $file = $zip->getFromName($archive_prefix);
        if ($file !== false) return ['type' => 'file', 'content' => base64_encode($file)];
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (!str_starts_with($name, $archive_prefix . '/')) continue;
            $parts = explode('/', substr($name, strlen($archive_prefix) + 1), 2);
            $entry = count($parts) === 1
                ? ['type' => 'file', 'size' => strlen($zip->getFromIndex($i)), 'download_url' => $name]
                : ['type' => 'dir'];
            $entries[$parts[0]] = $entry + ['name' => $parts[0]];
        }
        return $entries ? array_values($entries) : false;
    }
    function sc_http_raw(string $url): string|false {
        $zip = new ZipArchive();
        $zip->open($GLOBALS['argv'][3]);
        return $zip->getFromName($url);
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = json_decode($argv[1], true);
    $_SESSION = ['sc_skins_csrf' => 'fixture-session-token'];
    $_POST['csrf'] = 'fixture-session-token';
    $target = $argv[2];
    include __DIR__ . '/smack-central/sc-skins.php';
    """)


    def request(**values):
        cp = subprocess.run(
            ["php", str(runner), json.dumps(values), target, str(archive), authority_commit],
            cwd=root, encoding="utf-8", capture_output=True,
        )
        if cp.returncode:
            raise RuntimeError(cp.stderr)
        return cp.stdout


    def fetch(single=False):
        options = {"fetch_one_skin": "1", "skin_slug": "alfred"} if single else {"fetch_skins": "1"}
        html = request(ref=target, **options)
        return re.search(r'name="tmp_key" value="([a-f0-9]{32})"', html).group(1)


    def package(run, commit=target):
        return request(package="1", ref=commit, tmp_key=run, skins=["alfred"])


    assert "Enter the full reviewed commit SHA" in request(fetch_skins="1", ref="dev")
    print("Mutable branch rejected before download.")
    create_source(target, include_baseline=False)
    assert "no readable skin version baseline" in request(fetch_skins="1", ref=target)
    assert not list((root / "releases").rglob("*.zip"))
    print("Missing baseline refused before packaging.")
    create_source(stale)
    assert "files or rendering options disagree with the reviewed baseline" in package(fetch())
    assert not list((root / "releases").rglob("*.zip"))
    print("Earlier ALFRED files refused under 0.7.37 and the reviewed baseline.")
    create_source(target)
    run = fetch()
    assert "do not belong to the selected reviewed commit" in package(run, "1" * 40)
    assert not list((root / "releases").rglob("*.zip"))
    print("A cached extraction refuses a different SHA.")

    # Installed authority drift must block the real Package & Publish action.
    # The GitHub dev authority is deliberately independent of the candidate ref.
    releases_before = sorted((root / "releases").rglob("*"))
    for relative in authority_paths:
        deployed = root / relative
        expected = (authority / relative).read_bytes()
        drifted = expected + b"\n"
        deployed.write_bytes(drifted)
        out = package(run)
        assert "BLOCKED" in out and authority_commit in out and relative in out, out
        assert sha256(drifted).hexdigest() in out and sha256(expected).hexdigest() in out, out
        assert "approved release with the matching authority" in out, out
        assert deployed.read_bytes() == drifted
        assert sorted((root / "releases").rglob("*")) == releases_before
        deployed.write_bytes(expected)

    offline = root / "github-offline"
    offline.touch()
    assert "NOT CHECKED" in package(run)
    assert sorted((root / "releases").rglob("*")) == releases_before
    offline.unlink()

    reference = authority / authority_paths[-1]
    saved = reference.read_bytes()
    reference.unlink()
    out = package(run)
    assert "NOT CHECKED" in out and authority_paths[-1] in out, out
    assert sorted((root / "releases").rglob("*")) == releases_before
    reference.write_bytes(saved)
    print("Stale installed authority and missing GitHub reference blocked the package with no output changes.")

    result = package(run)
    registry = root / "releases/skins/registry.json"
    published = root / "releases/skins/alfred-0.7.37.zip"
    if not registry.is_file():
        raise RuntimeError(re.findall(r"BLOCKED[^<]*|Could not [^<]*|Failed to [^<]*", result))
    assert json.loads(registry.read_text())["skins"]["alfred"]["source_commit"] == target
    with ZipFile(published) as z:
        assert json.loads(z.read("smackback-manifest.json"))["source_commit"] == target
        assert z.read("alfred/style.css") == git_bytes(target, "skins/alfred/style.css")
    print("Reviewed files and SHA are present in the registry and package.")
    assert "Packaged from commit <code>" + target + "</code>" in result and "SnapSmack 0.7.1014D" in result
    print("SS-1819: the results name the commit and the release it belongs to (0.7.1014D).")
    previous = published.read_bytes()
    again = package(fetch(single=True))
    assert "is not newer than the published 1:0.7.37" in again, again
    assert published.read_bytes() == previous
    print("Both fetch paths are pinned. Duplicate version refused as not newer, package bytes preserved.")

    # ── SS-1798 and SS-1819: each refusal says its own reason ──
    def set_registry(version):
        data = json.loads(registry.read_text())
        data["skins"]["alfred"]["version"] = version
        registry.write_text(json.dumps(data))

    # A zip of the candidate's version already on disk while the registry is lower.
    set_registry("0.7.36")
    out = package(fetch())
    assert "already exists in the releases folder (alfred-0.7.37.zip)" in out and "registry lists 1:0.7.36" in out, out
    assert published.read_bytes() == previous and json.loads(registry.read_text())["skins"]["alfred"]["version"] == "0.7.36"
    print("SS-1798: an existing zip is named as the reason, and nothing is overwritten or registered.")

    # A skip: the registry is two behind. Set the zip aside so only the step decides.
    held = root / "held.zip"
    published.rename(held)
    set_registry("0.7.35")
    out = package(fetch())
    assert "is not the next version after the published 0.7.35" in out and "the next is 0.7.36" in out, out
    assert not published.exists() and json.loads(registry.read_text())["skins"]["alfred"]["version"] == "0.7.35"
    print("SS-1819: 0.7.37 over a published 0.7.35 is refused as a skip, naming 0.7.36; nothing published.")

    # The exact next version is allowed.
    set_registry("0.7.36")
    out = package(fetch())
    assert published.is_file() and json.loads(registry.read_text())["skins"]["alfred"]["version"] == "0.7.37", out
    print("SS-1819: the exact next version, 0.7.37 over 0.7.36, publishes.")


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="snapsmack-skin-package-") as scratch:
        verify(Path(scratch))

# ===== SNAPSMACK EOF =====
