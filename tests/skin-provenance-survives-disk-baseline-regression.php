<?php
declare(strict_types=1);

/**
 * SS-1264 — a core disk baseline keeps every signed skin's provenance rows.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * smackback_init_from_disk() runs at the end of every core update. Its orphan
 * prune deleted every snap_file_manifest row whose path was not a monitored
 * core file on disk. skins/ is never monitored, so EVERY signed skin's
 * provenance row (skin_id = slug) looked orphaned and was deleted, and every
 * skin setting then froze behind the "no signed-package integrity record"
 * gate until the owner pressed Recover. Codex reproduced it on a signed
 * 1014D -> 1015D update (room 12833). The fix (bafdf59f, 9 Nov, never merged)
 * limits the prune to core rows: WHERE skin_id IS NULL.
 *
 * EXECUTED, not read: the real smackback_init_from_disk(), in a child PHP
 * process, against the canonical schema on a throwaway MariaDB, over a
 * scratch site root. Then the SAME scenario against a copy of core/smackback.php
 * with the filter removed, which must lose the skin rows -- so this test is
 * shown to fail on the defect, not merely to pass on the fix.
 *
 * Needs SNAPSMACK_MARIADB_BIN, like the SMACKPRESS taxonomy test; it does not
 * skip (PM ruling, room 9248).
 */

$root = dirname(__DIR__);

// pdo_mysql, re-exec once if the default ini does not load it. Copied from
// tests/smackpress-keeps-albums-it-was-not-told-about-regression.php, which
// passes: the Windows php.exe here loads sqlite only, so without this every
// connection threw "could not find driver" and the test reported "mariadbd
// never answered" although the database was up. One re-exec, guarded by an
// environment flag so it can never loop.
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n"
            . "      This test runs against real MariaDB and will not fall back to sqlite.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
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
$binRaw = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;
$schemaPath = $root . '/database/schema/snapsmack_canonical.sql';
$smackback  = $root . '/core/smackback.php';

echo "SS-1264: a core disk baseline keeps signed skin provenance\n";
echo "  real smackback_init_from_disk(), real MariaDB\n\n";

$fails  = [];
$checks = 0;
function sp_check(bool $ok, string $what, string $saw = ''): void {
    global $fails, $checks;
    $checks++;
    if ($ok) { echo "  ok    $what\n"; return; }
    $fails[] = $what;
    echo "  FAIL  $what" . ($saw !== '' ? "   [saw: $saw]" : '') . "\n";
}
function sp_free_port(): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) { fwrite(STDERR, "FAIL: no local port ({$errstr}).\n"); exit(1); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}
function sp_rmtree(string $path): void {
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}
function sp_put(string $path, string $body): void {
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $body);
}

$work     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1264-' . bin2hex(random_bytes(4));
$dataDir  = $work . DIRECTORY_SEPARATOR . 'mariadb';
$siteDir  = $work . DIRECTORY_SEPARATOR . 'site';
$mutDir   = $work . DIRECTORY_SEPARATOR . 'mutant-core';
$dbLog    = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$runner   = $work . DIRECTORY_SEPARATOR . 'run-baseline.php';
@mkdir($work, 0777, true);
$dbPort   = sp_free_port();
$password = bin2hex(random_bytes(16));
$db = null;

try {
    exec(escapeshellarg($binRaw($needed[0])) . ' --datadir=' . escapeshellarg($dataDir)
        . ' --port=' . $dbPort . ' --password=' . escapeshellarg($password)
        . ' --silent 2>&1', $installOut, $installCode);
    sp_check($installCode === 0, 'a disposable MariaDB data directory was created',
        $installCode === 0 ? '' : implode(' | ', array_slice($installOut, -3)));
    if ($installCode !== 0) { throw new RuntimeException('install-db failed'); }

    // Array form: no cmd.exe in between, so proc_terminate() stops mariadbd
    // itself (the SS-1641 leak, see the SMACKPRESS taxonomy test).
    $nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $dbPipes = [];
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
    sp_check($pdo !== null, 'the database answered within the bounded wait', $pdo ? '' : 'see ' . $dbLog);
    if ($pdo === null) { throw new RuntimeException('mariadbd never answered'); }
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');

    // The canonical schema, loaded by the real client, stdin = the file.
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
    sp_check($loadCode === 0, 'the canonical schema loaded', $loadCode === 0 ? '' : 'see ' . $dbLog);
    if ($loadCode !== 0) { throw new RuntimeException('schema load failed'); }
    $pdo = new PDO($dsnNoDb . ';dbname=site', 'root', $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

    // ── the scratch site: two core files and one installed skin ──────────────
    $eof = "\n// ===== SNAPSMACK EOF =====\n";
    sp_put($siteDir . '/index.php', "<?php\necho 'home';" . $eof);
    sp_put($siteDir . '/core/thing.php', "<?php\n// new release" . $eof);
    sp_put($siteDir . '/skins/gallery/layout.php', "<?php ?>\n<main></main>" . $eof);
    sp_put($siteDir . '/skins/gallery/style.css', "main{}\n/* ===== SNAPSMACK EOF ===== */\n");

    // ── the child: loads ONE copy of smackback.php and runs the baseline ─────
    sp_put($runner, '<?php
[$_, $lib, $site, $dsn, $pw] = $argv;
define("SNAPSMACK_ROOT", $site);
$pdo = new PDO($dsn, "root", $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
ini_set("error_log", ' . var_export($work . DIRECTORY_SEPARATOR . 'child.log', true) . ');
require $lib;
echo json_encode(["ok" => smackback_init_from_disk(false)]);
');

    // The mutant: the same library with only the skin_id filter removed.
    $src = (string)file_get_contents($smackback);
    $guarded = 'SELECT id, file_path FROM snap_file_manifest WHERE skin_id IS NULL';
    sp_check(substr_count($src, $guarded) === 1,
        'core/smackback.php has exactly one prune query limited to core rows');
    $mutant = str_replace($guarded, 'SELECT id, file_path FROM snap_file_manifest', $src);
    // A full copy of core/, so every require_once beside it resolves exactly as
    // it does for the real file; only smackback.php differs.
    foreach (glob($root . '/core/*.php') ?: [] as $file) {
        sp_put($mutDir . '/' . basename($file), (string)file_get_contents($file));
    }
    sp_put($mutDir . '/smackback.php', $mutant);

    $seedAndRun = static function (string $lib) use ($pdo, $runner, $siteDir, $dsnNoDb, $password): array {
        $pdo->exec('DELETE FROM snap_file_manifest');
        $ins = $pdo->prepare("INSERT INTO snap_file_manifest
            (file_path, expected_hash, file_size, skin_id, baseline_set, last_status, baseline_origin)
            VALUES (?, ?, ?, ?, '2026-12-01 00:00:00', 'ok', 'release')");
        $old = str_repeat('a', 64);
        foreach ([
            ['index.php',                 null],      // core, still on disk: refreshed
            ['core/thing.php',            null],      // core, still on disk: refreshed
            ['core/removed-in-1015.php',  null],      // core, gone: pruned
            ['skins/old/layout.php',      null],      // stale skin path with no skin_id: pruned
            ['skins/gallery/layout.php',  'gallery'], // signed skin provenance: KEPT
            ['skins/gallery/style.css',   'gallery'], // signed skin provenance: KEPT
        ] as [$path, $skin]) {
            $ins->execute([$path, $old, 1, $skin]);
        }
        $out = []; $code = 1;
        exec(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg($runner) . ' '
            . escapeshellarg($lib) . ' ' . escapeshellarg($siteDir) . ' '
            . escapeshellarg($dsnNoDb . ';dbname=site') . ' ' . escapeshellarg($password) . ' 2>&1',
            $out, $code);
        $rows = [];
        foreach ($pdo->query('SELECT file_path, skin_id, expected_hash FROM snap_file_manifest') as $r) {
            $rows[$r['file_path']] = $r;
        }
        return ['code' => $code, 'out' => implode(' | ', $out), 'rows' => $rows];
    };

    echo "\n-- the real core/smackback.php --\n";
    $real = $seedAndRun($smackback);
    $rows = $real['rows'];
    sp_check($real['code'] === 0 && str_contains($real['out'], '"ok":true'),
        'the disk baseline ran and reported success', $real['out']);
    sp_check(($rows['skins/gallery/layout.php']['skin_id'] ?? null) === 'gallery'
        && ($rows['skins/gallery/style.css']['skin_id'] ?? null) === 'gallery',
        'both of the signed skin\'s provenance rows are still there, still attributed to it');
    sp_check(($rows['skins/gallery/layout.php']['expected_hash'] ?? '') === str_repeat('a', 64),
        'the skin rows are untouched: the core baseline neither re-hashes nor re-blesses skin files');
    sp_check(!isset($rows['core/removed-in-1015.php']),
        'a core file that is gone from disk is still pruned');
    sp_check(!isset($rows['skins/old/layout.php']),
        'a stale skins/ row with no skin_id is still pruned');
    sp_check(isset($rows['index.php'], $rows['core/thing.php'])
        && $rows['core/thing.php']['expected_hash'] === hash_file('sha256', $siteDir . '/core/thing.php'),
        'core files on disk are re-baselined to their current hash');

    echo "\n-- the same library with the skin_id filter removed (the defect) --\n";
    $bad = $seedAndRun($mutDir . '/smackback.php');
    sp_check($bad['code'] === 0 && str_contains($bad['out'], '"ok":true'),
        'the mutant baseline also ran', $bad['out']);
    sp_check(!isset($bad['rows']['skins/gallery/layout.php']) && !isset($bad['rows']['skins/gallery/style.css']),
        'without the filter the skin provenance rows are deleted, so this test catches the defect');
} catch (Throwable $e) {
    sp_check(false, 'the test ran to completion', $e->getMessage());
} finally {
    if (is_resource($db)) { proc_terminate($db); @proc_close($db); }
    usleep(300000);
    sp_rmtree($work);
}

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1264: signed skin provenance survives a core disk baseline ({$checks} checks)\n";
exit(0);

// ===== SNAPSMACK EOF =====
