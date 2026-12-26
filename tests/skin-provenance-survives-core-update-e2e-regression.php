<?php
declare(strict_types=1);

/**
 * SS-1264 — a skin installed through the signed registry keeps its integrity
 * record, and its settings stay saveable, across a real core update.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * The owner hit this about nine times: after a core update, every setting on a
 * signed skin refused to save ("no signed-package integrity record exists")
 * until Recover was pressed. tests/skin-provenance-survives-disk-baseline-
 * regression.php covers the disk baseline with SEEDED rows. This one seeds
 * nothing. Every row comes from the production code:
 *
 *   1. a real skin from skins/ is packaged by tools/_build/package-skin.php,
 *      signed with a throwaway Ed25519 key made here, served from a local
 *      127.0.0.1 PHP server, and installed by skin_registry_install() -- the
 *      signature check, extraction, strict-policy gate and
 *      smackback_init_skin_manifest() all run as they do on a site;
 *   2. the gate smack-skin.php calls before every setting, upload and mode
 *      save, skin_registry_verify_installed_provenance(), must open;
 *   3. a core update runs in the order core/multisite-api.php runs it:
 *      updater_extract() of a release ZIP, updater_remove_known_orphans(),
 *      then smackback_init_from_disk() with its default arguments (what
 *      smack-update.php and the hub path both call), then a SMACKBACK verify;
 *   4. the gate must still open, the row count and hashes must be unchanged,
 *      and a second update must change nothing either.
 *
 * The security property is checked on the same install: a wrong signature is
 * refused and writes no record; a changed file, an added unsigned file, a
 * forged extra row and a deleted record each close the gate. The update's own
 * attempt to write into skins/ is refused by the protected-path rule.
 *
 * CONTROL: the same scenario runs against a copy of core/ whose disk-baseline
 * prune has the skin_id filter removed (the shape before 0.7.1017D). It must
 * lose the record and close the gate, so this test is shown to fail on the
 * defect. Set SS1264_CORE_SRC to a directory holding another core/ tree (for
 * example a `git archive` of an older commit) to run step 1-4 against it.
 *
 * Everything runs under the system temp directory against a disposable
 * MariaDB. No real key is read or used. Needs SNAPSMACK_MARIADB_BIN; it does
 * not skip (PM ruling, room 9248).
 */

$root = dirname(__DIR__);

// pdo_mysql, re-exec once if the default ini does not load it (same guard as
// tests/skin-provenance-survives-disk-baseline-regression.php).
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
foreach (['sodium_crypto_sign_keypair' => 'sodium', 'curl_init' => 'curl'] as $fn => $ext) {
    if (!function_exists($fn)) {
        fwrite(STDERR, "FAIL: the {$ext} extension is required; this test does not skip.\n");
        exit(1);
    }
}
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "FAIL: the zip extension is required; this test does not skip.\n");
    exit(1);
}

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"
        . "      This test does not skip (PM ruling, room 9248). The durable fixture is\n"
        . "      C:\\snapsmack\\fixtures\\mariadb-11.4.14-winx64\\bin (room 9481).\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binRaw     = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;
$schemaPath = $root . '/database/schema/snapsmack_canonical.sql';
$coreSrc    = (string)(getenv('SS1264_CORE_SRC') ?: $root);
$slug       = 'full-monty';   // a small real skin; any packaged skin will do

echo "SS-1264: a registry-installed skin keeps its record across a core update\n";
echo "  real package-skin.php, skin_registry_install(), updater_extract(),\n";
echo "  smackback_init_from_disk(), real MariaDB\n";
if ($coreSrc !== $root) echo "  core/ under test: {$coreSrc}/core\n";
echo "\n";

$fails  = [];
$checks = 0;
function e2e_check(bool $ok, string $what, string $saw = ''): void {
    global $fails, $checks;
    $checks++;
    if ($ok) { echo "  ok    $what\n"; return; }
    $fails[] = $what;
    echo "  FAIL  $what" . ($saw !== '' ? "   [saw: $saw]" : '') . "\n";
}
function e2e_free_port(): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) { fwrite(STDERR, "FAIL: no local port ({$errstr}).\n"); exit(1); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}
function e2e_rmtree(string $path): void {
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}
function e2e_put(string $path, string $body): void {
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $body);
}
/** Copy a tree, leaving out core/tests (a never-trust dev dir on a site). */
function e2e_copy_tree(string $from, string $to): void {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $item) {
        $rel = str_replace('\\', '/', substr($item->getPathname(), strlen($from) + 1));
        if ($rel === 'tests' || str_starts_with($rel, 'tests/')) continue;
        $dest = $to . '/' . $rel;
        if ($item->isDir()) { @mkdir($dest, 0777, true); continue; }
        @mkdir(dirname($dest), 0777, true);
        copy($item->getPathname(), $dest);
    }
}

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1264e2e-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog   = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webDir  = $work . DIRECTORY_SEPARATOR . 'registry';
$runner  = $work . DIRECTORY_SEPARATOR . 'run.php';
@mkdir($work, 0777, true);
@mkdir($webDir, 0777, true);
$dbPort   = e2e_free_port();
$webPort  = e2e_free_port();
$password = bin2hex(random_bytes(16));
$db  = null;
$web = null;

try {
    // ── disposable MariaDB with the canonical schema ─────────────────────────
    exec(escapeshellarg($binRaw($needed[0])) . ' --datadir=' . escapeshellarg($dataDir)
        . ' --port=' . $dbPort . ' --password=' . escapeshellarg($password)
        . ' --silent 2>&1', $installOut, $installCode);
    e2e_check($installCode === 0, 'a disposable MariaDB data directory was created',
        $installCode === 0 ? '' : implode(' | ', array_slice($installOut, -3)));
    if ($installCode !== 0) { throw new RuntimeException('install-db failed'); }

    $nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $db = proc_open(
        [$binRaw($needed[1]), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
         '--bind-address=127.0.0.1', '--port=' . $dbPort],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']],
        $dbPipes);
    if (!is_resource($db)) { throw new RuntimeException('mariadbd did not start'); }

    $dsnNoDb = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {     // bounded: ~15s
        try {
            $pdo = new PDO($dsnNoDb, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (Throwable $e) { usleep(150000); }
    }
    e2e_check($pdo !== null, 'the database answered within the bounded wait', $pdo ? '' : 'see ' . $dbLog);
    if ($pdo === null) { throw new RuntimeException('mariadbd never answered'); }
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $load = proc_open(
        [$binRaw($needed[2]), '-h127.0.0.1', '-P' . $dbPort, '-uroot', '--batch', 'site'],
        [0 => ['file', $schemaPath, 'r'], 1 => ['file', $dbLog, 'a'], 2 => ['file', $dbLog, 'a']],
        $loadPipes, null, ['MYSQL_PWD' => $password] + getenv());
    $loadCode = 1;
    if (is_resource($load)) {
        for ($i = 0; $i < 600; $i++) {                   // bounded: ~60s
            $st = proc_get_status($load);
            if (!$st['running']) { $loadCode = (int)$st['exitcode']; break; }
            usleep(100000);
        }
        if (proc_get_status($load)['running']) { proc_terminate($load); $loadCode = 1; }
        @proc_close($load);
    }
    e2e_check($loadCode === 0, 'the canonical schema loaded', $loadCode === 0 ? '' : 'see ' . $dbLog);
    if ($loadCode !== 0) { throw new RuntimeException('schema load failed'); }
    $dsn = $dsnNoDb . ';dbname=site';
    $pdo = new PDO($dsn, 'root', $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

    // ── the signed package: the real packager, a throwaway key ───────────────
    $pkgOut = [];
    $pkgCode = 1;
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/_build/package-skin.php')
        . ' ' . escapeshellarg($slug) . ' --output ' . escapeshellarg($webDir) . ' 2>&1', $pkgOut, $pkgCode);
    $zips = glob($webDir . '/' . $slug . '-*.zip') ?: [];
    e2e_check($pkgCode === 0 && count($zips) === 1, "the real skin packager built {$slug}",
        implode(' | ', array_slice($pkgOut, -3)));
    if (count($zips) !== 1) { throw new RuntimeException('no package'); }
    $zipName = basename($zips[0]);
    $zipBody = (string)file_get_contents($zips[0]);
    $pkgZip  = new ZipArchive();
    $pkgZip->open($zips[0]);
    $pkgManifest = json_decode((string)$pkgZip->getFromName('smackback-manifest.json'), true);
    $pkgZip->close();
    $pkgFileCount = is_array($pkgManifest['files'] ?? null) ? count($pkgManifest['files']) : 0;
    e2e_check($pkgFileCount > 0, "the package carries a signed-file list ({$pkgFileCount} files)");

    $keypair   = sodium_crypto_sign_keypair();          // throwaway, never stored
    $publicHex = sodium_bin2hex(sodium_crypto_sign_publickey($keypair));
    $sigHex    = sodium_bin2hex(sodium_crypto_sign_detached($zipBody, sodium_crypto_sign_secretkey($keypair)));
    $wrongKey  = sodium_crypto_sign_keypair();
    $wrongSig  = sodium_bin2hex(sodium_crypto_sign_detached($zipBody, sodium_crypto_sign_secretkey($wrongKey)));
    sodium_memzero($keypair);
    sodium_memzero($wrongKey);

    // Local registry host: 127.0.0.1 only, serving the scratch folder.
    $web = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $webPort, '-t', $webDir],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', $work . '/web.log', 'w'], 2 => ['file', $work . '/web.log', 'a']],
        $webPipes);
    if (!is_resource($web)) { throw new RuntimeException('local registry server did not start'); }
    $url = "http://127.0.0.1:{$webPort}/{$zipName}";
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {               // bounded: ~5s
        $s = @fsockopen('127.0.0.1', $webPort, $en, $es, 0.2);
        if ($s) { fclose($s); $up = true; } else { usleep(100000); }
    }
    e2e_check($up, 'the local registry host answered');

    // ── the core release ZIP the update extracts ─────────────────────────────
    // A wrapper folder like a real release. It also tries to write into the
    // skin, which the updater's protected-path rule must refuse.
    $coreZip = $work . DIRECTORY_SEPARATOR . 'snapsmack-update.zip';
    $eof = "\n// ===== SNAPSMACK EOF =====\n";
    $z = new ZipArchive();
    $z->open($coreZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('snapsmack-0.7.9999/index.php', "<?php\necho 'home, new release';" . $eof);
    $z->addFromString('snapsmack-0.7.9999/core/ss1264-new-in-release.php', "<?php\n// new" . $eof);
    $z->addFromString("snapsmack-0.7.9999/skins/{$slug}/layout.php", "<?php // overwritten by core" . $eof);
    $z->addFromString("snapsmack-0.7.9999/skins/{$slug}/ss1264-dropped.php", "<?php // dropped by core" . $eof);
    $z->close();

    // ── the child: one action per process, like one request per page ─────────
    e2e_put($runner, '<?php
declare(strict_types=1);
[$_, $action, $site, $dsn, $pw, $arg] = $argv + [5 => ""];
define("SNAPSMACK_ROOT", $site);
define("SKINS_DIR", $site . "/skins");
define("SNAPSMACK_VERSION_SHORT", "0.7.9998");
ini_set("error_log", $site . "/../child-" . basename($site) . ".log");
$pdo = new PDO($dsn, "root", $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS["pdo"] = $pdo;
$a = $arg === "" ? [] : json_decode((string)base64_decode($arg, true), true);
$out = [];
switch ($action) {
    case "install":
        require $site . "/core/skin-registry.php";
        $out = skin_registry_install($a["slug"], $a["url"], $a["sig"], $a["pub"], (int)$a["size"]);
        break;
    case "gate":
        require $site . "/core/skin-registry.php";
        $reason = null;
        $out = ["open" => skin_registry_verify_installed_provenance($pdo, $a["slug"], $reason), "reason" => $reason];
        break;
    case "update":
        // The order core/multisite-api.php runs: extract, curated orphan
        // removal, then the disk re-baseline with its default arguments.
        require $site . "/core/updater.php";
        $ex = updater_extract($a["zip"]);
        $orph = updater_remove_known_orphans($a["version"]);
        require_once $site . "/core/smackback.php";
        $out = ["extract" => $ex["success"], "extract_errors" => $ex["errors"],
                "orphans_failed" => $orph["failed"], "baseline" => smackback_init_from_disk()];
        break;
    case "verify":
        require $site . "/core/smackback.php";
        $v = smackback_verify_all("ss1264-test");
        $out = ["status" => $v["status"]];
        break;
}
echo json_encode($out);
');

    $run = static function (string $action, string $site, array $arg = []) use ($runner, $dsn, $password): array {
        $out = []; $code = 1;
        exec(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg($runner) . ' '
            . escapeshellarg($action) . ' ' . escapeshellarg($site) . ' '
            . escapeshellarg($dsn) . ' ' . escapeshellarg($password) . ' '
            . escapeshellarg($arg ? base64_encode((string)json_encode($arg)) : '') . ' 2>&1', $out, $code);
        $text = implode("\n", $out);
        $json = json_decode((string)end($out), true);
        return ['code' => $code, 'text' => $text, 'r' => is_array($json) ? $json : []];
    };
    $skinRows = static function () use ($pdo, $slug): array {
        $st = $pdo->prepare('SELECT file_path, expected_hash FROM snap_file_manifest WHERE skin_id = ? ORDER BY file_path');
        $st->execute([$slug]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    };

    // A site: the core/ under test plus the shipped protected-path list.
    $makeSite = static function (string $name, ?callable $mutate = null) use ($work, $coreSrc, $root): string {
        $site = $work . DIRECTORY_SEPARATOR . $name;
        e2e_copy_tree($coreSrc . '/core', $site . '/core');
        copy($root . '/protected_paths.json', $site . '/protected_paths.json');
        // The public asset catalogue and the engines it names ship with every
        // release. The skin security policy allows a manifest's asset handle
        // only when the catalogue lists it AND its file is on disk.
        e2e_put($site . '/assets/ASSET-INVENTORY.json',
            (string)file_get_contents($root . '/assets/ASSET-INVENTORY.json'));
        e2e_copy_tree($root . '/assets/js', $site . '/assets/js');
        e2e_copy_tree($root . '/assets/css', $site . '/assets/css');
        e2e_put($site . '/index.php', "<?php\necho 'home';\n// ===== SNAPSMACK EOF =====\n");
        @mkdir($site . '/skins', 0777, true);
        if ($mutate) $mutate($site);
        return $site;
    };

    // ── the scenario, run once per core/ tree ────────────────────────────────
    $scenario = static function (string $site, bool $expectFixed) use (
        $run, $pdo, $skinRows, $slug, $url, $sigHex, $wrongSig, $publicHex, $zipBody, $coreZip, $pkgFileCount
    ): void {
        $pdo->exec('DELETE FROM snap_file_manifest');
        $install = ['slug' => $slug, 'url' => $url, 'sig' => $sigHex, 'pub' => $publicHex, 'size' => strlen($zipBody)];

        // Security first: a wrong signature installs nothing and writes no record.
        $bad = $run('install', $site, ['sig' => $wrongSig] + $install);
        e2e_check(($bad['r']['success'] ?? null) === false && !is_dir($site . '/skins/' . $slug) && $skinRows() === [],
            'a package signed by another key is refused and leaves no files and no record', $bad['text']);

        $ok = $run('install', $site, $install);
        e2e_check(($ok['r']['success'] ?? null) === true, 'skin_registry_install() installed the signed package', $ok['text']);
        $before = $skinRows();
        e2e_check(count($before) === $pkgFileCount,
            "the install recorded one signed row per packaged file ({$pkgFileCount})", (string)count($before));

        $gate = $run('gate', $site, ['slug' => $slug]);
        e2e_check(($gate['r']['open'] ?? null) === true,
            'before the update, the settings-save gate opens', $gate['text']);

        // ── core update, twice ───────────────────────────────────────────────
        foreach ([1, 2] as $n) {
            $up = $run('update', $site, ['zip' => $coreZip, 'version' => '0.7.9999']);
            e2e_check(($up['r']['extract'] ?? null) === true && ($up['r']['baseline'] ?? null) === true,
                "core update {$n}: extraction and the disk re-baseline both reported success", $up['text']);
            $v = $run('verify', $site);
            e2e_check(isset($v['r']['status']), "core update {$n}: a SMACKBACK verify ran afterwards", $v['text']);
            $after = $skinRows();
            $gate  = $run('gate', $site, ['slug' => $slug]);
            if ($expectFixed) {
                e2e_check($before !== [] && $after === $before,
                    "core update {$n}: every signed row survived with its signed hash",
                    count($after) . ' of ' . count($before) . ' rows');
                e2e_check(($gate['r']['open'] ?? null) === true,
                    "core update {$n}: the settings-save gate still opens with no Recover", $gate['text']);
            } else {
                e2e_check($before !== [] && $after === [] && ($gate['r']['open'] ?? null) === false
                    && ($gate['r']['reason'] ?? '') === 'no signed-package integrity record exists',
                    "core update {$n} (defect): the record is deleted and the gate refuses, so this test catches it",
                    count($after) . ' rows, gate ' . json_encode($gate['r']));
            }
        }
        e2e_check(!is_file($site . "/skins/{$slug}/ss1264-dropped.php")
            && is_file($site . '/core/ss1264-new-in-release.php'),
            'the release wrote its core file and was refused entry to skins/');
        if (!$expectFixed) return;

        // ── the record still means something after the update ────────────────
        $layout = $site . "/skins/{$slug}/layout.php";
        $any    = is_file($layout) ? $layout : $site . "/skins/{$slug}/manifest.json";
        $orig   = (string)file_get_contents($any);
        file_put_contents($any, $orig . "\n<?php /* changed */ ?>\n");
        $g = $run('gate', $site, ['slug' => $slug]);
        e2e_check(($g['r']['open'] ?? null) === false && ($g['r']['reason'] ?? '') === 'a signed package file has changed',
            'a changed skin file closes the gate', $g['text']);
        file_put_contents($any, $orig);

        $extra = $site . "/skins/{$slug}/unsigned.php";
        file_put_contents($extra, "<?php // not in the package\n");
        $g = $run('gate', $site, ['slug' => $slug]);
        e2e_check(($g['r']['open'] ?? null) === false
            && ($g['r']['reason'] ?? '') === 'skin package contains a file absent from its signed integrity record',
            'an added unsigned file closes the gate', $g['text']);
        @unlink($extra);

        $pdo->prepare("INSERT INTO snap_file_manifest (file_path, expected_hash, file_size, skin_id, baseline_set, last_status, baseline_origin)
            VALUES (?, ?, 1, ?, NOW(), 'ok', 'release')")
            ->execute(["skins/{$slug}/forged.php", str_repeat('0', 64), $slug]);
        $g = $run('gate', $site, ['slug' => $slug]);
        e2e_check(($g['r']['open'] ?? null) === false
            && ($g['r']['reason'] ?? '') === 'a signed package file is missing or is a symbolic link',
            'a forged extra record row closes the gate', $g['text']);
        $pdo->prepare('DELETE FROM snap_file_manifest WHERE file_path = ?')->execute(["skins/{$slug}/forged.php"]);

        $g = $run('gate', $site, ['slug' => $slug]);
        e2e_check(($g['r']['open'] ?? null) === true, 'with the tampering undone the gate opens again', $g['text']);

        $pdo->prepare('DELETE FROM snap_file_manifest WHERE skin_id = ?')->execute([$slug]);
        $g = $run('gate', $site, ['slug' => $slug]);
        e2e_check(($g['r']['open'] ?? null) === false
            && ($g['r']['reason'] ?? '') === 'no signed-package integrity record exists',
            'a missing record still refuses', $g['text']);
    };

    echo "\n-- core/ under test --\n";
    $scenario($makeSite('site-real'), true);

    if ($coreSrc === $root) {
        echo "\n-- the same core/ with the disk-baseline prune unfiltered (the defect) --\n";
        $guarded = 'SELECT id, file_path FROM snap_file_manifest WHERE skin_id IS NULL';
        $src = (string)file_get_contents($root . '/core/smackback.php');
        e2e_check(substr_count($src, $guarded) === 1,
            'core/smackback.php has exactly one disk-baseline prune limited to core rows');
        $mutantSite = $makeSite('site-mutant', static function (string $site) use ($guarded): void {
            $f = $site . '/core/smackback.php';
            file_put_contents($f, str_replace($guarded, 'SELECT id, file_path FROM snap_file_manifest',
                (string)file_get_contents($f)));
        });
        $scenario($mutantSite, false);
    }
} catch (Throwable $e) {
    e2e_check(false, 'the test ran to completion', $e->getMessage());
} finally {
    if (is_resource($web)) { proc_terminate($web); @proc_close($web); }
    if (is_resource($db)) { proc_terminate($db); @proc_close($db); }
    usleep(300000);
    e2e_rmtree($work);
}

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1264: a registry-installed skin survives a core update ({$checks} checks)\n";
exit(0);

// ===== SNAPSMACK EOF =====
