<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1524 skin rehearsal, THROWAWAY key only.
 *
 *   1. This commit's files become a one-commit repository with a dev branch,
 *      its own release tag and a release-gate note, as the offline laptop's
 *      clone would have.
 *   2. tools/protect-the-package/ptp_skins.package_skins() - the real offline
 *      skin packager - runs that release's own Skin Packager rules on one skin
 *      and signs the ZIP with the throwaway key.
 *   3. smack-central/sc-skins-signed.php checks that package against the
 *      skin as this repository holds it (standing in for the copy SMACK
 *      CENTRAL fetches from GitHub at the source commit), with this server's
 *      own skin security gate and version rules.
 *   4. Each way a package can be wrong is refused.
 *
 *   5. Publishing places the ZIP and the screenshots, writes the registry
 *      entry, removes the old stable package, refuses a second publish, and
 *      removes the ZIP again when the registry cannot be written.
 *
 * NOT covered: the GitHub fetch itself (a stand-in returns the clone's copy),
 * the page, the browser.
 */

$root = dirname(__DIR__);
echo "SS-1524: offline-signed skin rehearsal (throwaway key)\n\n";
$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
if (!function_exists('sodium_crypto_sign_detached') || !class_exists('ZipArchive')) {
    fwrite(STDERR, "FAIL: needs PHP's sodium and zip extensions.\n");
    exit(1);
}
$python = null;
foreach (array_filter(array_merge([(string)getenv('SNAPSMACK_TOOL_PYTHON')],
    PHP_OS_FAMILY === 'Windows' ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'py', 'python'] : ['python3', 'python'])) as $c) {
    $o = []; $code = 1;
    exec(escapeshellarg($c) . ' -c "import nacl.signing" 2>&1', $o, $code);
    if ($code === 0) { $python = $c; break; }
}
if ($python === null) { fwrite(STDERR, "FAIL: no Python with PyNaCl. Set SNAPSMACK_TOOL_PYTHON. This test does not skip.\n"); exit(1); }
$run = static function (array $cmd, ?string $cwd = null): array {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), (string)$out, (string)$err];
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $i) {
        @chmod($i->getPathname(), 0777);
        $i->isDir() ? @rmdir($i->getPathname()) : @unlink($i->getPathname());
    }
    @rmdir($path);
};

require_once $root . '/core/version-series.php';
require_once $root . '/core/skin-version-digest.php';
require_once $root . '/smack-central/sc-skins-signed.php';

$slug = 'the-grid';   // has screenshots, so the screenshot copy is really exercised
$manifest = json_decode((string)file_get_contents("$root/skins/$slug/manifest.json"), true);
$version = (string)$manifest['version'];
$parts = explode('.', $version);
$parts[count($parts) - 1] = (string)((int)end($parts) - 1);
$previous = implode('.', $parts);
$baseline = json_decode((string)file_get_contents("$root/tests/fixtures/skin-version-content-baseline.json"), true)['skins'][$slug] ?? null;

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1524skin-' . bin2hex(random_bytes(4));
$src = "$work/src";
mkdir($src, 0777, true);
$kp = sodium_crypto_sign_keypair();
$secret = sodium_crypto_sign_secretkey($kp);
$pub = sodium_bin2hex(sodium_crypto_sign_publickey($kp));
$other = sodium_crypto_sign_keypair();

try {
    // ── 1. the laptop's clone ───────────────────────────────────────────────
    [$code, , $err] = $run(['git', '-C', $root, 'archive', '--format=tar', '-o', "$work/src.tar", 'HEAD']);
    if ($code !== 0) throw new RuntimeException('git archive: ' . $err);
    (new PharData("$work/src.tar"))->extractTo($src);
    $g = static fn (string ...$a): array => $run(array_merge(['git', '-C', $src, '-c', 'user.name=SS-1524 rehearsal',
        '-c', 'user.email=rehearsal@example.invalid', '-c', 'core.autocrlf=false', '-c', 'commit.gpgsign=false'], $a));
    $g('init', '--quiet', '--template=', '--initial-branch=dev');
    $g('add', '-A');
    $g('commit', '--quiet', '--no-verify', '-m', 'rehearsal source');
    $commit = trim($g('rev-parse', 'HEAD')[1]);
    preg_match("/define\\('SNAPSMACK_VERSION_SHORT',\\s*'([^']+)'\\)/", (string)file_get_contents("$src/core/constants.php"), $vm);
    $tag = 'v' . ($vm[1] ?? '');
    $g('tag', $tag);
    // A note shaped like the real ones (refs/notes/release-gates on v0.7.1055D):
    // since SS-1942 the packager reads it as JSON and requires a passing
    // dev_gate that names this exact commit. Plain text is refused.
    $g('notes', '--ref=release-gates', 'add', '-m', (string)json_encode(['dev_gate' => [
        'commit' => $commit, 'security' => 'pass', 'tests' => 'pass', 'code_review' => 'pass',
        'authority_review' => 'approved', 'reviewer' => 'SS-1524 rehearsal',
        'review_reference' => 'rehearsal, no room message']]), $commit);
    $registryPath = "$work/registry.json";
    file_put_contents($registryPath, json_encode(['registry_version' => 1, 'skins' => [$slug => [
        'version' => $previous, 'version_epoch' => (int)($manifest['version_epoch'] ?? 0)]]]));
    $check("control: the clone has dev, tag {$tag} with a release-gate note, and {$slug} {$previous} as published",
        preg_match('/^[0-9a-f]{40}$/', $commit) === 1 && is_array($baseline) && ($baseline['version'] ?? '') === $version);

    // ── 2. the real offline skin packager signs it ──────────────────────────
    $out = "$work/out";
    $driver = "$work/skins.py";
    file_put_contents($driver, <<<'PY'
import sys, json
sys.path.insert(0, sys.argv[1])
import ptp_skins
c = json.loads(sys.argv[2])
run = ptp_skins.package_skins(repo=c["repo"], candidate=c["commit"], slugs=[c["slug"]], registry_path=c["registry"],
    out_dir=c["out"], secret_key=bytes.fromhex(c["secret"]), public_key=bytes.fromhex(c["pub"]),
    authority_tag=c["tag"], php=c["php"])
print(json.dumps({"fragment": run.fragment_path, "results": [[r.slug, r.ok, getattr(r, "message", "")] for r in run.results]}))
PY);
    [$code, $o, $err] = $run([$python, '-I', $driver, "$root/tools/protect-the-package", json_encode([
        'repo' => $src, 'commit' => $commit, 'slug' => $slug, 'registry' => $registryPath, 'out' => $out,
        'secret' => sodium_bin2hex($secret), 'pub' => $pub, 'tag' => $tag, 'php' => PHP_BINARY])]);
    $lines = array_values(array_filter(explode("\n", trim($o))));
    $runResult = json_decode((string)end($lines), true) ?: [];
    $fragPath = (string)($runResult['fragment'] ?? '');
    $fragment = $fragPath !== '' && is_file($fragPath) ? (json_decode((string)file_get_contents($fragPath), true) ?: []) : [];
    $entry = $fragment['skins'][$slug] ?? null;
    $zip = "$out/skins/tracks/{$slug}-{$version}.zip";
    $check('the offline skin packager built and signed the skin', $code === 0 && is_array($entry) && is_file($zip),
        trim($err . ' ' . $o));

    // ── 3. Central checks it against the skin as the repository holds it ────
    $published = ['version' => $previous, 'version_epoch' => (int)($manifest['version_epoch'] ?? 0)];
    $base = ['slug' => $slug, 'entry' => $entry, 'zip' => $zip, 'source_commit' => (string)($fragment['source_commit'] ?? ''),
             'reviewed_dir' => "$src/skins/$slug", 'reviewed_baseline' => $baseline];
    $env = ['pubkey' => $pub, 'authority_root' => $root, 'published_entry' => $published, 'zip_dest' => "$work/nowhere/x.zip"];
    $good = sc_skin_signed_check($base, $env);
    $check('Central verifies the offline-signed skin: signature, files, manifest, baseline, gate and version rules',
        $good['ok'] === true, $good['msg']);
    $check('the source commit in the fragment is the clone\'s commit', ($fragment['source_commit'] ?? '') === $commit);

    // ── 4. every wrong package is refused ───────────────────────────────────
    $resign = static function (string $path) use ($secret, &$entry): array {
        $e = $entry;
        $bytes = (string)file_get_contents($path);
        $e['download_size'] = strlen($bytes);
        $e['signature'] = sodium_bin2hex(sodium_crypto_sign_detached($bytes, $secret));
        return $e;
    };
    $variant = static function (string $name, callable $edit) use ($zip, $work): string {
        $path = "$work/$name.zip";
        copy($zip, $path);
        $z = new ZipArchive();
        $z->open($path);
        $edit($z);
        $z->close();
        return $path;
    };
    $extra = $variant('extra', static fn (ZipArchive $z) => $z->addFromString("$slug/extra.php", "<?php echo 1;\n"));
    $changed = $variant('changed', static fn (ZipArchive $z) => $z->addFromString("$slug/manifest.json",
        (string)$z->getFromName("$slug/manifest.json") . "\n"));
    $outside = $variant('outside', static fn (ZipArchive $z) => $z->addFromString('../escape.txt', 'x'));
    $tampered = "$work/tampered.zip";
    copy($zip, $tampered);
    file_put_contents($tampered, "\0", FILE_APPEND);
    $reviewedEdited = "$work/reviewed-edited";
    @mkdir($reviewedEdited, 0777, true);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$src/skins/$slug", FilesystemIterator::SKIP_DOTS)) as $f) {
        $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen(str_replace('\\', '/', "$src/skins/$slug")) + 1);
        @mkdir(dirname("$reviewedEdited/$rel"), 0777, true);
        copy($f->getPathname(), "$reviewedEdited/$rel");
    }
    file_put_contents("$reviewedEdited/style.css", "\n/* not reviewed */\n", FILE_APPEND);
    $cases = [
        'a ZIP altered after signing'                    => [['zip' => $tampered], [], 'size'],
        'a package signed by a key installs do not trust' => [[], ['pubkey' => sodium_bin2hex(sodium_crypto_sign_publickey($other))], 'signature'],
        'an extra file, re-signed with the trusted key'  => [['zip' => $extra, 'entry' => $resign($extra)], [], 'exactly'],
        'a changed file, re-signed with the trusted key' => [['zip' => $changed, 'entry' => $resign($changed)], [], 'differs'],
        'an entry named outside the skin, re-signed'     => [['zip' => $outside, 'entry' => $resign($outside)], [], 'safe name'],
        'a skin that is not the reviewed one'            => [['reviewed_dir' => $reviewedEdited], [], 'baseline'],
        'a registry entry with another version'          => [['entry' => array_merge((array)$entry, ['version' => $previous])], [], 'own version'],
        'a version that is not newer than the published one' => [[], ['published_entry' => ['version' => $version, 'version_epoch' => (int)($manifest['version_epoch'] ?? 0)]], 'not newer'],
        'a package file that already exists'             => [[], ['zip_dest' => $zip], 'already exists'],
        'a fragment whose entry names another commit'    => [['entry' => array_merge((array)$entry, ['source_commit' => str_repeat('b', 40)])], [], 'different source commit'],
        'a size that is not a whole number'              => [['entry' => array_merge((array)$entry, ['download_size' => (string)($entry['download_size'] ?? '')])], [], 'download_size'],
    ];
    foreach ($cases as $label => [$inSwap, $envSwap, $needle]) {
        $r = sc_skin_signed_check(array_merge($base, $inSwap), array_merge($env, $envSwap));
        $check("refused: {$label}", $r['ok'] === false && stripos($r['msg'], $needle) !== false, $r['msg']);
    }

    // ── 5. publish: ZIP, screenshots, registry, the old stable package ──────
    require_once $root . '/core/skin-screenshots.php';
    $legacyDir = "$work/releases/skins";
    $feedDir = "$legacyDir/tracks";
    mkdir($feedDir, 0777, true);
    $legacyRegistry = json_encode(['skins' => [$slug => $published]]);
    file_put_contents("$legacyDir/registry.json", $legacyRegistry);
    file_put_contents("$legacyDir/{$slug}-{$previous}.zip", 'legacy package');
    $oldZip = "$feedDir/{$slug}-{$previous}.zip";
    file_put_contents($oldZip, 'previous package');
    $registryFile = "$feedDir/registry.json";
    $liveRegistry = ['registry_version' => 1, 'generated' => '', 'skins' => [$slug => $published + ['screenshot' => '']]];
    file_put_contents($registryFile, json_encode($liveRegistry));
    $fetch = static fn (string $s, string $c): array => ($c === $commit)
        ? ['ok' => true, 'dir' => "$src/skins/$s", 'baseline' => $baseline, 'meta' => $manifest]
        : ['ok' => false, 'msg' => 'wrong commit asked for'];
    $pubEnv = ['pubkey' => $pub, 'authority_root' => $root, 'feed' => 'stable', 'feed_dir' => $feedDir,
               'feed_url' => 'https://releases.invalid/releases/skins/tracks', 'registry_path' => $registryFile,
               'registry' => $liveRegistry, 'fetch' => $fetch];
    $res = sc_skin_signed_publish($fragment, ["{$slug}-{$version}.zip" => $zip], $pubEnv);
    $row = $res['results'][0] ?? [];
    $written = json_decode((string)file_get_contents($registryFile), true);
    $placedEntry = $written['skins'][$slug] ?? [];
    $check('publish: the skin is published', ($row['ok'] ?? false) === true, json_encode($row));
    $check('publish: the ZIP is placed byte-identical under its own name',
        is_file("$feedDir/{$slug}-{$version}.zip") && hash_file('sha256', "$feedDir/{$slug}-{$version}.zip") === hash_file('sha256', $zip));
    $check('publish: the registry entry carries the version, commit, size, this server\'s URL and the verified signature',
        ($placedEntry['version'] ?? '') === $version && ($placedEntry['source_commit'] ?? '') === $commit
        && ($placedEntry['download_size'] ?? 0) === filesize($zip)
        && ($placedEntry['package_sha256'] ?? '') === hash_file('sha256', $zip)
        && ($placedEntry['download_url'] ?? '') === "https://releases.invalid/releases/skins/tracks/{$slug}-{$version}.zip"
        && ($placedEntry['signature'] ?? '') === strtolower((string)$entry['signature']), json_encode($placedEntry));
    $shotsPlanned = snapsmack_skin_screenshot_package_plan("$src/skins/$slug");
    $shotsCopied = $shotsPlanned !== [];
    foreach ($shotsPlanned as $shot) foreach ($shot['publish'] as $n) $shotsCopied = $shotsCopied && is_file("$feedDir/screenshots/$slug/$n");
    $check('publish: every screenshot the packager plans is copied out', $shotsCopied, json_encode(array_column($shotsPlanned, 'publish')));
    $check('publish: the previous stable package is removed', !is_file($oldZip));
    $check('publish: the legacy registry and package are unchanged',
        file_get_contents("$legacyDir/registry.json") === $legacyRegistry
        && file_get_contents("$legacyDir/{$slug}-{$previous}.zip") === 'legacy package');
    $check('publish: an installed site would accept it (signature over the placed bytes)',
        sodium_crypto_sign_verify_detached(sodium_hex2bin((string)$placedEntry['signature']),
            (string)file_get_contents("$feedDir/{$slug}-{$version}.zip"), sodium_hex2bin($pub)));
    $again = sc_skin_signed_publish($fragment, ["{$slug}-{$version}.zip" => $zip], array_merge($pubEnv, ['registry' => $written]));
    $check('publish: the same version cannot be published twice', ($again['results'][0]['ok'] ?? true) === false,
        json_encode($again['results']));
    // A registry that cannot be written leaves no package behind.
    $feed2 = "$work/releases2/skins/tracks";
    mkdir($feed2, 0777, true);
    $bad = sc_skin_signed_publish($fragment, ["{$slug}-{$version}.zip" => $zip], array_merge($pubEnv,
        ['feed_dir' => $feed2, 'registry_path' => "$work/no-such-dir/registry.json", 'registry' => $liveRegistry]));
    $check('publish: when the registry cannot be written, the placed ZIP is removed and the skin is not published',
        ($bad['results'][0]['ok'] ?? true) === false && !is_file("$feed2/{$slug}-{$version}.zip"), json_encode($bad['results']));
    $check('publish: after a failed registry write, the registry reported back is the one before (Muse 22117)',
        ($bad['registry']['skins'][$slug]['version'] ?? '') === $previous, json_encode($bad['registry']['skins'][$slug] ?? null));
    $capped = sc_skin_signed_zip_files($zip, 2000, 1024);
    $check('a package over the byte cap is refused (the cap counts unpacked bytes)',
        $capped['ok'] === false && str_contains($capped['msg'], 'larger than'), json_encode($capped['msg'] ?? ''));
    $missing = sc_skin_signed_publish($fragment, [], $pubEnv);
    $check('publish: a fragment skin with no uploaded file is refused by name',
        ($missing['results'][0]['ok'] ?? true) === false && str_contains((string)$missing['results'][0]['msg'], "{$slug}-{$version}.zip"));
} catch (Throwable $e) {
    $check('the rehearsal ran', false, $e->getMessage());
} finally {
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
