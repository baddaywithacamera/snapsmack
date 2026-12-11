<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1796 piece 7: the CMS mosaic editor saves tile sizes and mirrored
 * sections, as COLD SNAP always has.
 *
 * Runs the REAL snapsmack_mosaic_editor_arrangement() and
 * snapsmack_mosaic_editor_store_arrangement() that smack-mosaics.php calls:
 *  - on a real MariaDB with the canonical schema (the engine the fleet runs);
 *  - on an install that predates the columns (sqlite, columns absent);
 *  - and through the real parser, so a saved size is shown to reach the page.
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

require_once $root . '/core/mosaic-contract.php';
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/parser.php';

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"
        . "      This test does not skip (PM ruling, room 9248).\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binRaw = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;

echo "SS-1796: the mosaic editor saves tile sizes and mirrored sections\n\n";

$fails = [];
$checks = 0;
function me_check(bool $ok, string $what, string $saw = ''): void {
    global $fails, $checks;
    $checks++;
    if ($ok) { echo "  ok    $what\n"; return; }
    $fails[] = $what;
    echo "  FAIL  $what" . ($saw !== '' ? "   [saw: $saw]" : '') . "\n";
}
function me_free_port(): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) { fwrite(STDERR, "FAIL: no local port ({$errstr}).\n"); exit(1); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}
function me_rmtree(string $path): void {
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}

// What the editor posts: the same two fields smack-mosaic-editor.js mosaicFields() sends.
$post = static fn(array $weights, array $mirrors): array => [
    'mosaic_weights' => json_encode((object)$weights), 'mosaic_mirrors' => json_encode($mirrors),
];
$save = static function (PDO $pdo, int $id, array $ids, string $layout, array $post): ?array {
    $a = snapsmack_mosaic_editor_arrangement($pdo, $post, $ids, $layout, $id);
    if ($a !== null && !isset($a['error'])) snapsmack_mosaic_editor_store_arrangement($pdo, $id, $a);
    return $a;
};
$row = static function (PDO $pdo, int $id): array {
    $stmt = $pdo->prepare('SELECT mosaic_weights, mosaic_mirrors FROM snap_mosaics WHERE id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
};

// ── 1. REAL MariaDB, canonical schema ─────────────────────────────────────
$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1796-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog   = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$dbPort   = me_free_port();
$password = bin2hex(random_bytes(16));
$db = null;
try {
    exec(escapeshellarg($binRaw($needed[0])) . ' --datadir=' . escapeshellarg($dataDir)
        . ' --port=' . $dbPort . ' --password=' . escapeshellarg($password)
        . ' --silent 2>&1', $installOut, $installCode);
    me_check($installCode === 0, 'a disposable MariaDB data directory was created');
    if ($installCode !== 0) throw new RuntimeException('install-db failed');
    $nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $db = proc_open(
        [$binRaw($needed[1]), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
         '--bind-address=127.0.0.1', '--port=' . $dbPort],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $dbPipes);
    if (!is_resource($db)) throw new RuntimeException('mariadbd did not start');
    $dsnNoDb = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {
        try { $pdo = new PDO($dsnNoDb, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    me_check($pdo !== null, 'the database answered within the bounded wait');
    if ($pdo === null) throw new RuntimeException('mariadbd never answered');
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $load = proc_open(
        [$binRaw($needed[2]), '-h127.0.0.1', '-P' . $dbPort, '-uroot', '--batch', 'site'],
        [0 => ['file', $root . '/database/schema/snapsmack_canonical.sql', 'r'],
         1 => ['file', $dbLog, 'a'], 2 => ['file', $dbLog, 'a']],
        $loadPipes, null, ['MYSQL_PWD' => $password] + getenv());
    $loadCode = 1;
    if (is_resource($load)) {
        for ($i = 0; $i < 600; $i++) {
            $st = proc_get_status($load);
            if (!$st['running']) { $loadCode = (int)$st['exitcode']; break; }
            usleep(100000);
        }
        if (proc_get_status($load)['running']) { proc_terminate($load); $loadCode = 1; }
        @proc_close($load);
    }
    me_check($loadCode === 0, 'the canonical schema loaded');
    if ($loadCode !== 0) throw new RuntimeException('schema load failed');
    $pdo = new PDO($dsnNoDb . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    me_check(smackpress_mosaic_weights_available($pdo) && smackpress_mosaic_mirrors_available($pdo),
        'the canonical schema has both columns, so this is the full path');

    // A mosaic ARRANGED ON THE DESKTOP: photo 9 large, 8 and 10 mirrored.
    $pdo->exec("INSERT INTO snap_mosaics (id, title, asset_ids, layout, mosaic_weights, mosaic_mirrors)
                VALUES (1, 'Desktop', '[8,10,9]', 'asymmetric', '{\"9\":2}', '[[8,10]]')");

    // The editor loads those, the owner reorders nothing and saves: they must survive.
    $a = $save($pdo, 1, [8, 10, 9], 'asymmetric', $post(['9' => 2], [[8, 10]]));
    me_check(!isset($a['error']), 'a desktop-made mosaic saved from the browser is accepted', json_encode($a));
    $r = $row($pdo, 1);
    me_check(json_decode((string)$r['mosaic_weights'], true) == [9 => 2]
             && json_decode((string)$r['mosaic_mirrors'], true) === [[8, 10]],
        'its sizes and mirrors survive a browser save unchanged', json_encode($r));

    // Make smaller on photo 8 (resizePreviewTile -> -1), then save.
    $save($pdo, 1, [8, 10, 9], 'asymmetric', $post(['9' => 2, '8' => -1], [[8, 10]]));
    $r = $row($pdo, 1);
    me_check(json_decode((string)$r['mosaic_weights'], true) == [9 => 2, 8 => -1],
        'a size changed in the browser is stored, keyed by image ID', (string)$r['mosaic_weights']);

    // Every size back to normal and the mirror broken by a swap: both cleared.
    $save($pdo, 1, [10, 8, 9], 'asymmetric', $post([], []));
    $r = $row($pdo, 1);
    me_check($r['mosaic_weights'] === null && $r['mosaic_mirrors'] === null,
        'no sizes and no mirrors are stored as NULL, as the desktop route stores them', json_encode($r));

    // An editor script from before this change sends neither field: nothing is touched.
    $pdo->exec("UPDATE snap_mosaics SET mosaic_weights = '{\"9\":1}' WHERE id = 1");
    $a = $save($pdo, 1, [10, 8, 9], 'asymmetric', ['title' => 'x']);
    me_check($a === null && $row($pdo, 1)['mosaic_weights'] === '{"9":1}',
        'a request without the fields leaves the stored sizes alone');

    // The desktop's rules, applied to the browser.
    foreach ([
        'a size outside -1, 1, 2'            => [[8, 10, 9], 'asymmetric', $post(['9' => 3], [])],
        'a size on a photo not in the mosaic' => [[8, 10, 9], 'asymmetric', $post(['77' => 2], [])],
        'a mirror that is not contiguous'     => [[8, 10, 9], 'asymmetric', $post([], [[8, 9]])],
        'a mirror on plain masonry'           => [[8, 10, 9], 'masonry', $post([], [[8, 10]])],
    ] as $what => [$ids, $layout, $p]) {
        $before = $row($pdo, 1);
        $a = $save($pdo, 1, $ids, $layout, $p);
        me_check(isset($a['error']) && $row($pdo, 1) === $before, "refused, and nothing stored: {$what}",
            json_encode($a));
    }
    $pdo->exec("UPDATE snap_mosaics SET gallery_shuffle = 1 WHERE id = 1");
    $a = $save($pdo, 1, [8, 10, 9], 'asymmetric', $post([], [[8, 10]]));
    me_check(isset($a['error']), 'refused: a mirror on a shuffled gallery (read from the stored row)');
} catch (Throwable $e) {
    me_check(false, 'the MariaDB part ran to the end', $e->getMessage());
} finally {
    if (is_resource($db)) { proc_terminate($db); @proc_close($db); }
    me_rmtree($work);
}

// ── 2. An install that predates the columns ───────────────────────────────
$old = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$old->exec('CREATE TABLE snap_mosaics (id INTEGER PRIMARY KEY, title TEXT, asset_ids TEXT, gap INTEGER, layout TEXT)');
$old->exec("INSERT INTO snap_mosaics VALUES (1, 'Old', '[8,10,9]', 4, 'asymmetric')");
$a = $save($old, 1, [8, 10, 9], 'asymmetric', $post([], []));
me_check($a !== null && !isset($a['error']), 'without the columns, an unsized save still succeeds', json_encode($a));
$a = $save($old, 1, [8, 10, 9], 'asymmetric', $post(['9' => 2], []));
me_check(isset($a['error']) && str_contains($a['error'], 'schema'),
    'without the columns, a size is refused with a schema message, not lost', json_encode($a));

// ── 3. Through the real parser: a saved size reaches the page ─────────────
$lite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$lite->exec('CREATE TABLE snap_mosaics (id INTEGER PRIMARY KEY, title TEXT, asset_ids TEXT, focus_positions TEXT,
    gap INTEGER, emphasis TEXT, layout TEXT, gallery_shuffle INTEGER DEFAULT 0, mosaic_weights TEXT, mosaic_mirrors TEXT)');
$lite->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT, img_thumb_aspect TEXT,
    img_title TEXT, img_alt TEXT, img_width INTEGER, img_height INTEGER)');
$lite->exec("INSERT INTO snap_images VALUES (8, 'media/a.jpg', '', 'A', '', 1200, 800),
    (9, 'media/b.jpg', '', 'B', '', 800, 1200), (10, 'media/c.jpg', '', 'C', '', 1200, 800)");
$lite->exec("INSERT INTO snap_mosaics (id, title, asset_ids, gap, layout) VALUES (1, 'T', '[8,10,9]', 4, 'asymmetric')");
$save($lite, 1, [8, 10, 9], 'asymmetric', $post(['9' => 2, '8' => -1], [[8, 10]]));
$html = (string)(new SnapSmack($lite))->parseContent('[mosaic:1]');
$tiles = preg_match('/data-mosaic="([^"]+)"/', $html, $m)
    ? json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true) : [];
me_check(array_map(static fn(array $t): int => $t['weight'] ?? 0, (array)$tiles) === [-1, 0, 2],
    'the saved sizes reach the rendered mosaic on the right photographs', json_encode($tiles));
me_check(str_contains($html, 'data-mirror-sections="0:2"'), 'the saved mirror reaches the rendered mosaic');

// ── 4. The page calls these, in the save path and the preview path ────────
$page = (string)file_get_contents($root . '/smack-mosaics.php');
me_check(substr_count($page, 'snapsmack_mosaic_editor_arrangement(') === 1
         && substr_count($page, 'snapsmack_mosaic_editor_store_arrangement(') === 1
         && str_contains($page, '$arrangement ?? []'),
    'smack-mosaics.php checks the fields once, stores them on save, and previews with them');

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1796 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1796 piece 7: PASS ({$checks} checks) -- sizes and mirrors from the browser are\n";
echo "checked by the desktop's rules, stored on MariaDB, kept when untouched, and rendered.\n";
// ===== SNAPSMACK EOF =====
