<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1524 rehearsal, with THROWAWAY keys only. The release signing key is to
 * leave the server: PROTECT YOUR PACKAGE signs offline, and SMACK CENTRAL's
 * "Publish a signed release" verifies and publishes without a private key.
 * This runs that whole path once, for real:
 *
 *   1. This commit's files become a one-commit repository, tagged and bundled,
 *      as the online machine prepares it for the offline laptop.
 *   2. ptp_offline.build_draft() — the launcher Sean runs — imports the
 *      bundle, builds the core ZIP, injects the public key into setup.php,
 *      signs the ZIP and the canonical schema with a throwaway key read from
 *      a key folder, and writes a --final manifest. (Only the USB and
 *      read-only-mount probe is replaced: there is no USB stick here.)
 *   3. smack-central/sc-release-signed.php verifies that output against the
 *      throwaway public key and publishes it into a scratch releases folder.
 *   4. The INSTALLED updater (core/updater.php, run from a scratch copy of
 *      core/ whose release-pubkey.php holds the throwaway key) accepts the
 *      published package, and refuses it under a different trusted key.
 *   5. Each way a package can be wrong is refused, and a refusal leaves the
 *      releases folder untouched.
 *   6. The ROOT-signed rotation notice, written by ptp_rotation.py with a
 *      throwaway root key, is byte-for-byte what SMACK CENTRAL checks; an
 *      install still on the OLD key refuses the new package, fetches the
 *      notice over HTTP, verifies it against the root key, takes the new key,
 *      and then accepts the package. A notice signed by another key is ignored.
 *
 * NOT covered here: the GitHub tag lookup (a stub returns the bundle's
 * commit), SMACK CENTRAL's rotation page itself (its root key is compiled in,
 * so a throwaway root cannot pass it; the bytes it rebuilds are checked
 * instead), a real USB stick, Mint itself.
 */

$root = dirname(__DIR__);
echo "SS-1524: offline-signed release rehearsal (throwaway keys)\n\n";

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
if (!function_exists('sodium_crypto_sign_detached') || !class_exists('ZipArchive')) {
    fwrite(STDERR, "FAIL: this test needs PHP's sodium and zip extensions.\n");
    exit(1);
}

// The Python that runs the desktop tools' tests (same discovery as
// tests/desktop-tool-python-tests-regression.php).
$python = null;
foreach (array_filter(array_merge(
    [(string)getenv('SNAPSMACK_TOOL_PYTHON'), (string)getenv('SNAPSMACK_PROXVOX_PYTHON')],
    PHP_OS_FAMILY === 'Windows'
        ? [getenv('LOCALAPPDATA') . '\\Programs\\Python\\Python310\\python.exe', 'py', 'python']
        : ['python3', 'python']
)) as $candidate) {
    $out = []; $code = 1;
    exec(escapeshellarg($candidate) . ' -c "import nacl.signing" 2>&1', $out, $code);
    if ($code === 0) { $python = $candidate; break; }
}
if ($python === null) {
    fwrite(STDERR, "FAIL: no Python with PyNaCl found. Set SNAPSMACK_TOOL_PYTHON. This test does not skip.\n");
    exit(1);
}

$run = static function (array $cmd, ?string $cwd = null, ?array $env = null): array {
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    if (!is_resource($p)) return [1, '', 'could not start ' . $cmd[0]];
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), (string)$out, (string)$err];
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path) || is_link($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        if ($item->isDir() && !$item->isLink()) { @chmod($item->getPathname(), 0777); @rmdir($item->getPathname()); }
        else { @chmod($item->getPathname(), 0666); @unlink($item->getPathname()); }
    }
    @rmdir($path);
};
$copyTree = static function (string $from, string $to) use (&$copyTree): void {
    @mkdir($to, 0777, true);
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $item) {
        $dest = $to . DIRECTORY_SEPARATOR . $item->getFilename();
        $item->isDir() ? $copyTree($item->getPathname(), $dest) : copy($item->getPathname(), $dest);
    }
};
$listDir = static function (string $dir): array {
    $names = is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..'])) : [];
    sort($names);
    return $names;
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1524-' . bin2hex(random_bytes(4));
$src = "$work/src"; $carry = "$work/carry"; $keyDir = "$work/key"; $rel = "$work/releases";
foreach ([$src, $carry, $keyDir, $rel] as $d) mkdir($d, 0777, true);
$version = '0.7.9999D';
$tag = 'v' . $version;

// Two throwaway release keys and nothing else: the "trusted" one and an impostor.
$trusted = sodium_crypto_sign_keypair();
$trustedSecret = sodium_crypto_sign_secretkey($trusted);
$trustedPub = sodium_bin2hex(sodium_crypto_sign_publickey($trusted));
$other = sodium_crypto_sign_keypair();
$otherSecret = sodium_crypto_sign_secretkey($other);
$otherPub = sodium_bin2hex(sodium_crypto_sign_publickey($other));

try {
    // ── 1. the reviewed source, as a bundle ─────────────────────────────────
    [$code, $commitHead] = $run(['git', '-C', $root, 'rev-parse', 'HEAD']);
    $archive = "$work/src.tar";
    [$code, , $err] = $run(['git', '-C', $root, 'archive', '--format=tar', '-o', $archive, 'HEAD']);
    if ($code !== 0) throw new RuntimeException('git archive failed: ' . $err);
    $tar = new PharData($archive);
    $tar->extractTo($src);
    unset($tar);
    $g = static fn (string ...$a): array => $run(array_merge(['git', '-C', $src, '-c', 'user.name=SS-1524 rehearsal',
        '-c', 'user.email=rehearsal@example.invalid', '-c', 'core.autocrlf=false', '-c', 'commit.gpgsign=false'], $a));
    $g('init', '--quiet', '--template=');
    $g('add', '-A');
    [$code, , $err] = $g('commit', '--quiet', '--no-verify', '-m', 'rehearsal source');
    if ($code !== 0) throw new RuntimeException('fixture commit failed: ' . $err);
    [, $commit] = $g('rev-parse', 'HEAD');
    $commit = trim($commit);
    $g('tag', $tag);
    $bundle = "$carry/rehearsal.bundle";
    [$code, , $err] = $g('bundle', 'create', $bundle, "refs/tags/$tag");
    $check('control: the source of commit ' . substr(trim($commitHead), 0, 9) . ' is bundled under ' . $tag,
        $code === 0 && is_file($bundle) && preg_match('/^[0-9a-f]{40}$/', $commit) === 1, $err);

    // ── 2. the offline launcher builds and signs it ─────────────────────────
    file_put_contents("$keyDir/release-ed25519.hex", sodium_bin2hex($trustedSecret) . "\n");
    $driver = "$work/drive.py";
    file_put_contents($driver, <<<'PY'
import sys, json
from argparse import Namespace
from pathlib import Path
from unittest.mock import patch
sys.path.insert(0, sys.argv[1])
import ptp_offline
cfg = json.loads(sys.argv[2])
args = Namespace(tag=cfg["tag"], commit=cfg["commit"], sequence=1, bundle=Path(cfg["bundle"]),
                 output=Path(cfg["carry"]), key_dir=Path(cfg["key"]), track="dev", version_full=None,
                 distribution=cfg.get("dist", "blog"), public_key=cfg["pub"], key_id="rehearsal", pq_public_key=None,
                 pq_key_id="unused", final=True)
mounts = [("carry", {"rw"}), ("carry", {"rw"}), ("key", {"ro"})]
with patch.object(ptp_offline, "usb_mount", side_effect=mounts):
    print(ptp_offline.build_draft(args))
PY);
    [$code, $out, $err] = $run([$python, '-I', $driver, $root . '/tools/protect-the-package', json_encode([
        'tag' => $tag, 'commit' => $commit, 'bundle' => $bundle, 'carry' => $carry, 'key' => $keyDir, 'pub' => $trustedPub,
    ])], null, array_merge(getenv(), ['PYTHONUTF8' => '1']));
    $lines = array_values(array_filter(array_map('trim', explode("\n", $out))));
    $draft = (string)end($lines);
    $check('the offline launcher built and signed the package', $code === 0 && is_dir($draft), trim($err) . ' ' . $out);
    $zips = glob("$draft/*.zip") ?: [];
    $zip = $zips[0] ?? '';
    $pub = glob("$draft/*.publication") ?: [];
    $pubDir = $pub[0] ?? '';
    $manifestJson = (string)@file_get_contents($zip . '.release.json');
    $schema = (string)@file_get_contents("$pubDir/snapsmack_canonical.sql");
    $schemaSig = (string)@file_get_contents("$pubDir/snapsmack_canonical.sql.sig");
    $m = json_decode($manifestJson, true) ?: [];
    $check('its output is the ZIP, a final manifest, the schema and the schema signature',
        $zip !== '' && $schema !== '' && $schemaSig !== '' && !isset($m['test_draft']) && !isset($m['status']),
        json_encode(array_keys($m)));
    // Every file the launcher wrote (the draft folder), searched for the secret.
    $leaks = [];
    if (is_dir($draft)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($draft, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && str_contains((string)file_get_contents($f->getPathname()), sodium_bin2hex($trustedSecret))) $leaks[] = $f->getFilename();
        }
    }
    $check('the private key is in no file the launcher wrote', is_dir($draft) && $leaks === [], json_encode($leaks));

    // ── 3. SMACK CENTRAL verifies and publishes it ──────────────────────────
    require_once $root . '/core/version-series.php';
    require_once $root . '/smack-central/sc-release-sequence.php';
    require_once $root . '/smack-central/sc-release-signed.php';
    $ledger = [];
    $env = static function (string $pub, string $tagCommit, array &$ledger) use ($rel): array {
        return ['pubkey' => $pub, 'tag_commit' => static fn (string $t): string => $tagCommit,
                'identifier_used' => static fn (string $v): bool => isset($ledger[$v]),
                'record' => static function ($track, $v, $t, $c, $sum, $sig) use (&$ledger): bool {
                    if (isset($ledger[$v])) return false; $ledger[$v] = compact('track', 't', 'c', 'sum', 'sig'); return true; },
                'releases_dir' => $rel, 'releases_url' => 'https://releases.invalid/releases'];
    };
    $form = ['released' => '2026-12-28', 'requires_php' => '8.3', 'requires_mysql' => '5.7', 'changelog' => ['Rehearsal']];
    $in = ['zip' => $zip, 'manifest_json' => $manifestJson, 'schema' => $schema, 'schema_sig' => $schemaSig];

    // 5 first: every wrong package is refused, and nothing is written.
    $tamperedZip = "$work/tampered.zip";
    copy($zip, $tamperedZip);
    file_put_contents($tamperedZip, "\0", FILE_APPEND);
    $resign = static function (array $fields) use ($m, $trustedSecret): string {
        $x = array_merge($m, $fields);
        if (isset($fields['checksum_sha256'])) $x['signature'] = sodium_bin2hex(sodium_crypto_sign_detached($x['checksum_sha256'], $trustedSecret));
        return json_encode($x);
    };
    // A package whose setup.php does not carry the trusted key, re-signed by the trusted key.
    $noSetupKey = "$work/nosetupkey.zip";
    copy($zip, $noSetupKey);
    $za = new ZipArchive(); $za->open($noSetupKey);
    $za->addFromString('setup.php', preg_replace("/'[0-9a-f]{64}'/", "'" . str_repeat('0', 64) . "'", (string)$za->getFromName('setup.php'), 1));
    $za->close();
    $nsSum = hash_file('sha256', $noSetupKey);
    $nsManifest = json_encode(array_merge($m, ['checksum_sha256' => $nsSum, 'download_size' => filesize($noSetupKey),
        'signature' => sodium_bin2hex(sodium_crypto_sign_detached($nsSum, $trustedSecret))]));
    $otherSchemaSig = sodium_bin2hex(sodium_crypto_sign_detached(hash('sha256', $schema), $otherSecret));
    $wrong = [
        'a TEST DRAFT manifest'                        => [['manifest_json' => json_encode($m + ['test_draft' => true])], $trustedPub, $commit, 'TEST DRAFT'],
        'a package signed by a key installs do not trust' => [[], $otherPub, $commit, 'different key'],
        'a ZIP altered after signing'                  => [['zip' => $tamperedZip], $trustedPub, $commit, 'checksum'],
        'a manifest whose signature is not the trusted key\'s' => [['manifest_json' => json_encode(array_merge($m, ['signature' => sodium_bin2hex(sodium_crypto_sign_detached($m['checksum_sha256'] ?? '', $otherSecret))]))], $trustedPub, $commit, 'signature does not verify'],
        'a schema that is not the ZIP\'s own'          => [['schema' => $schema . "\n-- extra\n"], $trustedPub, $commit, 'not the copy inside'],
        'a schema signed by another key'               => [['schema_sig' => $otherSchemaSig], $trustedPub, $commit, 'schema signature'],
        'a setup.php without the trusted key (re-signed)' => [['zip' => $noSetupKey, 'manifest_json' => $nsManifest], $trustedPub, $commit, 'setup.php'],
        'a package not built from the published tag'   => [[], $trustedPub, str_repeat('a', 40), 'not built from the published tag'],
        'a GitHub tag lookup that failed (fails closed)' => [[], $trustedPub, '', 'not built from the published tag'],
        'a version that is not text'                   => [['manifest_json' => json_encode(array_merge($m, ['version' => ['../../x']]))], $trustedPub, $commit, 'field version'],
        'a size that is not a whole number'            => [['manifest_json' => json_encode(array_merge($m, ['download_size' => (string)($m['download_size'] ?? '')]))], $trustedPub, $commit, 'download_size'],
        'a hotfix version'                             => [['manifest_json' => json_encode(array_merge($m, ['version' => $version . '.1', 'version_full' => 'Alpha ' . $version . '.1']))], $trustedPub, $commit, 'Hotfix'],
    ];
    foreach ($wrong as $label => [$swap, $pub, $tagCommit, $needle]) {
        $l = [];
        $r = sc_signed_publish_dev(array_merge($in, $swap), $form, $env($pub, $tagCommit, $l));
        $check("refused: {$label}", !$r['ok'] && str_contains($r['msg'], $needle) && $listDir($rel) === [] && $l === [],
            $r['msg'] . ' | wrote: ' . json_encode($listDir($rel)));
    }

    // 3: the real package, verified and published.
    $r = sc_signed_publish_dev($in, $form, $env($trustedPub, $commit, $ledger));
    $check('Central verifies and publishes the offline-signed package', $r['ok'], $r['msg'] . ' ' . json_encode($r['log']));
    $latest = json_decode((string)@file_get_contents("$rel/latest-dev.json"), true) ?: [];
    $check('latest-dev.json names the version, its checksum, the offline signature and the trusted key',
        ($latest['version'] ?? '') === $version && ($latest['checksum_sha256'] ?? '') === hash_file('sha256', "$rel/snapsmack-$version.zip")
        && ($latest['signature'] ?? '') === strtolower($m['signature'] ?? '') && ($latest['signing_pubkey'] ?? '') === $trustedPub
        && ($latest['source_commit'] ?? '') === $commit && ($latest['track'] ?? '') === 'dev', json_encode($latest));
    $check('the published schema and its signature are the offline ones',
        @file_get_contents("$rel/snapsmack_canonical.sql") === $schema && trim((string)@file_get_contents("$rel/snapsmack_canonical.sql.sig")) === strtolower(trim($schemaSig)));
    $check('the version is recorded once in the ledger', array_keys($ledger) === [$version]);
    $l2 = $ledger;
    $again = sc_signed_publish_dev($in, $form, $env($trustedPub, $commit, $l2));
    $check('the same version cannot be published twice', !$again['ok'] && str_contains($again['msg'], 'already been published'), $again['msg']);

    // ── 4. the installed updater accepts it, and only under the trusted key ─
    $verify = static function (string $pubkey) use ($root, $work, $rel, $version, $latest, $copyTree, $run, $rmtree): array {
        $site = "$work/site-" . substr($pubkey, 0, 8);
        $copyTree($root . '/core', "$site/core");
        file_put_contents("$site/core/release-pubkey.php", "<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{$pubkey}');\n// ===== SNAPSMACK EOF =====\n");
        $probe = "$site/probe.php";
        file_put_contents($probe, '<?php require ' . var_export("$site/core/updater.php", true) . ';'
            . '$e = ""; $ok = updater_verify_package(' . var_export("$rel/snapsmack-$version.zip", true) . ', '
            . var_export((string)($latest['checksum_sha256'] ?? ''), true) . ', ' . var_export((string)($latest['signature'] ?? ''), true)
            . ', $e); echo json_encode(["ok" => $ok, "error" => $e, "key" => SNAPSMACK_RELEASE_PUBKEY]);');
        [$code, $out, $err] = $run([PHP_BINARY, $probe], $site);
        $rmtree($site);
        return json_decode(trim((string)preg_replace('/^.*?(\{)/s', '$1', $out)), true) ?: ['ok' => null, 'error' => trim($err . ' ' . $out)];
    };
    $good = $verify($trustedPub);
    $check('the installed updater accepts the published package under the trusted key',
        ($good['ok'] ?? null) === true && ($good['key'] ?? '') === $trustedPub, json_encode($good));
    $bad = $verify($otherPub);
    $check('the installed updater refuses it when a different key is trusted',
        ($bad['ok'] ?? null) === false && str_contains((string)($bad['error'] ?? ''), 'cannot be trusted'), json_encode($bad));
    $check('the published schema signature verifies the way installs check it',
        sc_signed_verify_hex(hash('sha256', (string)file_get_contents("$rel/snapsmack_canonical.sql")),
            trim((string)file_get_contents("$rel/snapsmack_canonical.sql.sig")), $trustedPub));

    // ── 5b. FEDISTRUCTURE: built offline, published with the blog release ───
    [$code, $out, $err] = $run([$python, '-I', $driver, $root . '/tools/protect-the-package', json_encode([
        'tag' => $tag, 'commit' => $commit, 'bundle' => $bundle, 'carry' => $carry, 'key' => $keyDir, 'pub' => $trustedPub,
        'dist' => 'fedistructure',
    ])], null, array_merge(getenv(), ['PYTHONUTF8' => '1']));
    $fedLines = array_values(array_filter(array_map('trim', explode("\n", $out))));
    $fedDraft = (string)end($fedLines);
    $fedZip = (glob("$fedDraft/*.zip") ?: [''])[0];
    $fedManifestJson = (string)@file_get_contents($fedZip . '.release.json');
    $fedup = (string)@file_get_contents($fedZip . '.fedup.php');
    $fm = json_decode($fedManifestJson, true) ?: [];
    $check('the offline launcher built and signed the FEDISTRUCTURE package and its fedup.php',
        $code === 0 && is_file($fedZip) && $fedup !== '' && ($fm['distribution'] ?? '') === 'fedistructure' && !isset($fm['test_draft']),
        trim($err . ' ' . $out));
    $fz = new ZipArchive();
    $fz->open($fedZip);
    $check('that package has the marker, no fedup.php and no setup.php, as Central builds it',
        $fz->getFromName('core/fedistructure-package.php') === SC_SIGNED_FED_MARKER
        && $fz->locateName('fedup.php') === false && $fz->locateName('setup.php') === false);
    $fz->close();
    $tagFedup = (string)file_get_contents("$src/fedup.php");
    $rel2 = "$work/releases2";
    mkdir($rel2, 0777, true);
    $env2 = static function (string $tagFedupText, array &$ledger) use ($trustedPub, $commit, $rel2): array {
        return ['pubkey' => $trustedPub, 'tag_commit' => static fn (string $t): string => $commit,
                'identifier_used' => static fn (string $v): bool => isset($ledger[$v]),
                'record' => static function ($tr, $v, $t, $c, $sum, $sig) use (&$ledger): bool { $ledger[$v] = 1; return true; },
                'tag_fedup' => static fn (string $t): string => $tagFedupText,
                'releases_dir' => $rel2, 'releases_url' => 'https://releases.invalid/releases'];
    };
    $fedIn = ['zip' => $fedZip, 'manifest_json' => $fedManifestJson, 'fedup' => $fedup];
    $fedWithFedup = "$work/fed-with-fedup.zip";
    copy($fedZip, $fedWithFedup);
    $fz = new ZipArchive(); $fz->open($fedWithFedup); $fz->addFromString('fedup.php', $fedup); $fz->close();
    $fwSum = hash_file('sha256', $fedWithFedup);
    $fedWrong = [
        'a fedup.php changed beyond its key line' => [['fedup' => $fedup . "\n// added\n"], $tagFedup, 'fedup.php is not'],
        'fedup.php not fetchable from the tag (fails closed)' => [[], '', 'could not be fetched'],
        'a FEDISTRUCTURE package carrying fedup.php, re-signed' => [['zip' => $fedWithFedup, 'manifest_json' => json_encode(array_merge($fm,
            ['checksum_sha256' => $fwSum, 'download_size' => filesize($fedWithFedup),
             'signature' => sodium_bin2hex(sodium_crypto_sign_detached($fwSum, $trustedSecret))]))], $tagFedup, 'inside the package'],
        'a FEDISTRUCTURE package of another version' => [['manifest_json' => json_encode(array_merge($fm, ['version' => '0.7.9998D']))], $tagFedup, 'same version'],
        'a FEDISTRUCTURE manifest signed by another key' => [['manifest_json' => json_encode(array_merge($fm,
            ['signature' => sodium_bin2hex(sodium_crypto_sign_detached((string)($fm['checksum_sha256'] ?? ''), $otherSecret))]))], $tagFedup, 'signature'],
    ];
    // An existing FEDISTRUCTURE package is refused before anything is written (Muse 22129).
    file_put_contents("$rel2/snapsmack-fedistructure-$version.zip", 'already here');
    $l = [];
    $r = sc_signed_publish_dev(array_merge($in, ['fed' => $fedIn]), $form, $env2($tagFedup, $l));
    $check('refused before anything is written: a FEDISTRUCTURE package that already exists',
        !$r['ok'] && str_contains($r['msg'], 'already exists') && $listDir($rel2) === ["snapsmack-fedistructure-$version.zip"] && $l === [],
        $r['msg'] . ' | ' . json_encode($listDir($rel2)));
    unlink("$rel2/snapsmack-fedistructure-$version.zip");
    foreach ($fedWrong as $label => [$swap, $tagText, $needle]) {
        $l = [];
        $r = sc_signed_publish_dev(array_merge($in, ['fed' => array_merge($fedIn, $swap)]), $form, $env2($tagText, $l));
        $check("refused before anything is written: {$label}", !$r['ok'] && str_contains($r['msg'], $needle)
            && $listDir($rel2) === [] && $l === [], $r['msg'] . ' | wrote: ' . json_encode($listDir($rel2)));
    }
    $l2 = [];
    file_put_contents("$rel2/fedup.php", "<?php // left by an earlier publish\n");
    $r = sc_signed_publish_dev(array_merge($in, ['fed' => $fedIn]), $form, $env2($tagFedup, $l2));
    $check('Central publishes the blog and FEDISTRUCTURE packages together', $r['ok'], $r['msg'] . ' ' . json_encode($r['log']));
    $fedLatest = json_decode((string)@file_get_contents("$rel2/latest-fedistructure-dev.json"), true) ?: [];
    $fbz = new ZipArchive();
    $fbzOpen = $fbz->open("$rel2/fedup.zip") === true;
    $pubFedup = $fbzOpen ? (string)$fbz->getFromName('fedup.php') : '';
    $check('the bootstrap is published as a download holding only fedup.php, and no fedup.php is left in the folder, including one from before',
        $fbzOpen && $fbz->numFiles === 1 && $pubFedup === $fedup
        && is_file("$rel2/latest-fedistructure-dev.json") && !file_exists("$rel2/fedup.php") && (glob("$rel2/fedup.*.tmp-*") ?: []) === []);
    if ($fbzOpen) $fbz->close();
    $pubFedZip = "$rel2/snapsmack-fedistructure-$version.zip";
    $check('latest-fedistructure-dev.json names the package, its checksum and signature, and the trusted key',
        ($fedLatest['distribution'] ?? '') === 'fedistructure' && ($fedLatest['version'] ?? '') === $version
        && ($fedLatest['checksum_sha256'] ?? '') === hash_file('sha256', $pubFedZip)
        && ($fedLatest['signing_pubkey'] ?? '') === $trustedPub && ($fedLatest['track'] ?? '') === 'dev', json_encode($fedLatest));
    // fedup.php's own check: its compiled key, the manifest's signature over the checksum hex.
    preg_match("/define\\('FEDUP_RELEASE_PUBKEY', '([0-9a-f]{64})'\\)/", $pubFedup, $fk);
    $check('the published fedup.php carries the trusted key and would accept the published package',
        ($fk[1] ?? '') === $trustedPub && sodium_crypto_sign_verify_detached(sodium_hex2bin((string)$fedLatest['signature']),
            hash_file('sha256', $pubFedZip), sodium_hex2bin($fk[1] ?? str_repeat('0', 64))));
    $check('latest-dev.json is written last, after the FEDISTRUCTURE files', is_file("$rel2/latest-dev.json")
        && filemtime("$rel2/latest-dev.json") >= filemtime("$rel2/latest-fedistructure-dev.json"));

    // ── 6. the root-signed rotation notice moves an install to the new key ───
    // A throwaway ROOT key stands in for the fleet's (core/updater.php lets a
    // caller define SNAPSMACK_ROOT_PUBKEY first; installs never do).
    $rootKp = sodium_crypto_sign_keypair();
    $rootSecretHex = sodium_bin2hex(sodium_crypto_sign_secretkey($rootKp));
    $rootPub = sodium_bin2hex(sodium_crypto_sign_publickey($rootKp));
    $rotDir = "$work/rotation";
    mkdir($rotDir, 0777, true);
    $reason = 'Release signing moved offline / rehearsal "test"';
    $rotDriver = "$work/rotate.py";
    file_put_contents($rotDriver, <<<'PY'
import sys, json
sys.path.insert(0, sys.argv[1])
import ptp_rotation
cfg = json.loads(sys.argv[2])
secret = bytes.fromhex(cfg["root_secret"])
blob, sig = ptp_rotation.sign_rotation(secret, cfg["root_pub"], cfg["new"], cfg["old"], cfg["reason"], cfg["issued_at"])
open(cfg["dir"] + "/key-rotation.json", "wb").write(blob)
open(cfg["dir"] + "/key-rotation.sig", "w", encoding="ascii").write(sig)
try:
    ptp_rotation.sign_rotation(secret, "0" * 64, cfg["new"], cfg["old"], "", cfg["issued_at"])
    print("WRONG-ROOT-ACCEPTED")
except ValueError as error:
    print("wrong root refused:", error)
PY);
    $issuedAt = '2026-12-28T09:00:00Z';
    [$code, $out, $err] = $run([$python, '-I', $rotDriver, $root . '/tools/protect-the-package', json_encode([
        'root_secret' => $rootSecretHex, 'root_pub' => $rootPub, 'new' => $trustedPub, 'old' => $otherPub,
        'reason' => $reason, 'issued_at' => $issuedAt, 'dir' => $rotDir,
    ])], null, array_merge(getenv(), ['PYTHONUTF8' => '1']));
    $rotJson = (string)@file_get_contents("$rotDir/key-rotation.json");
    $rotSig = trim((string)@file_get_contents("$rotDir/key-rotation.sig"));
    $check('the offline rotation signer wrote a notice signed by the root key',
        $code === 0 && $rotJson !== '' && preg_match('/^[0-9a-f]{128}$/', $rotSig) === 1
        && sodium_crypto_sign_verify_detached(sodium_hex2bin($rotSig), $rotJson, sodium_hex2bin($rootPub)),
        trim($err . ' ' . $out));
    $check('the signer refuses a root stick that is not the expected root key',
        str_contains($out, 'wrong root refused') && !str_contains($out, 'WRONG-ROOT-ACCEPTED'), $out);
    // SMACK CENTRAL rebuilds the blob with json_encode(..., JSON_UNESCAPED_SLASHES)
    // and publishes the uploaded bytes only if they are exactly that.
    $centralBlob = json_encode(['new_pubkey' => $trustedPub, 'old_pubkey' => $otherPub, 'issued_at' => $issuedAt,
                                'reason' => $reason], JSON_UNESCAPED_SLASHES);
    $check('the notice is byte-for-byte the blob SMACK CENTRAL rebuilds and checks', $rotJson === $centralBlob,
        $rotJson . ' vs ' . $centralBlob);

    // An install that still trusts the OLD key, fetching the notice over HTTP.
    $site = "$work/rotating-site";
    $copyTree($root . '/core', "$site/core");
    $trustOld = static fn () => file_put_contents("$site/core/release-pubkey.php",
        "<?php\ndefine('SNAPSMACK_RELEASE_PUBKEY', '{$otherPub}');\n// ===== SNAPSMACK EOF =====\n");
    $trustOld();
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $sockName = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int)substr($sockName, strrpos($sockName, ':') + 1);
    $nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $web = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $rotDir],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', "$work/web.log", 'w'], 2 => ['file', "$work/web.log", 'a']], $webPipes);
    for ($i = 0; $i < 60; $i++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.3); if ($c) { fclose($c); break; } usleep(100000); }
    $probe = static function (string $body) use ($site, $run, $rootPub, $port): array {
        $file = "$site/probe-" . bin2hex(random_bytes(3)) . '.php';
        file_put_contents($file, "<?php define('SNAPSMACK_ROOT_PUBKEY', '{$rootPub}');\n"
            . "define('UPDATER_KEY_ROTATION_URL', 'http://127.0.0.1:{$port}/key-rotation.json');\n"
            . "define('UPDATER_KEY_ROTATION_SIG_URL', 'http://127.0.0.1:{$port}/key-rotation.sig');\n"
            . "require '" . str_replace('\\', '/', "$site/core/updater.php") . "';\n" . $body);
        [, $out, $err] = $run([PHP_BINARY, $file], $site);
        return json_decode(trim((string)preg_replace('/^.*?(\{)/s', '$1', $out)), true) ?: ['raw' => trim($err . ' ' . $out)];
    };
    $verifyCall = "\$e=''; \$ok = updater_verify_package('" . str_replace('\\', '/', "$rel/snapsmack-$version.zip") . "', '"
        . $latest['checksum_sha256'] . "', '" . $latest['signature'] . "', \$e);";
    $before = $probe($verifyCall . " \$r = updater_fetch_key_rotation(); echo json_encode(['ok' => \$ok, 'error' => \$e, 'rotation' => \$r]);");
    $check('an install on the old key refuses the new package with a signature failure',
        ($before['ok'] ?? null) === false && str_contains((string)($before['error'] ?? ''), 'signature'), json_encode($before));
    $check('that install fetches the notice and verifies it against the root key',
        ($before['rotation']['new_pubkey'] ?? '') === $trustedPub && ($before['rotation']['old_pubkey'] ?? '') === $otherPub,
        json_encode($before));
    $applied = $probe("\$e=''; \$ok = updater_repair_pubkey('{$trustedPub}', \$e); echo json_encode(['ok' => \$ok, 'error' => \$e]);");
    $check('applying the notice writes the new key into the install', ($applied['ok'] ?? null) === true
        && str_contains((string)file_get_contents("$site/core/release-pubkey.php"), $trustedPub), json_encode($applied));
    $after = $probe($verifyCall . " echo json_encode(['ok' => \$ok, 'error' => \$e, 'key' => SNAPSMACK_RELEASE_PUBKEY]);");
    $check('the same install now accepts the package signed offline', ($after['ok'] ?? null) === true
        && ($after['key'] ?? '') === $trustedPub, json_encode($after));
    // A notice signed by any key but the root is ignored.
    file_put_contents("$rotDir/key-rotation.sig", sodium_bin2hex(sodium_crypto_sign_detached($rotJson, $otherSecret)));
    $trustOld();
    $forged = $probe("echo json_encode(['rotation' => updater_fetch_key_rotation()]);");
    $check('a notice not signed by the root key is ignored', array_key_exists('rotation', $forged) && $forged['rotation'] === null,
        json_encode($forged));
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
} catch (Throwable $e) {
    $check('the rehearsal ran', false, $e->getMessage());
} finally {
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
