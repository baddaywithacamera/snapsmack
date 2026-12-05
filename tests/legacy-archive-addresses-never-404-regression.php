<?php
declare(strict_types=1);

/**
 * SS-1135 — the archive's old addresses never 404, whatever the menu holds.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * /archive-view and /images were the archive's addresses before /archive
 * became canonical; Sean's ruling is that an old address must never 404. They
 * existed only as aliases built from the MENU, so a site whose menu links
 * straight to /archive (a custom item) or has no archive item lost both.
 * Measured on foundtextures.ca, 4 Dec 2026: /archive 200, /archive-view 404,
 * /images 404 (Codex 12918, and a plain GET from Code).
 *
 * EXECUTED: the real public controller and the real SMACKTALK controller,
 * against the canonical schema on a throwaway MariaDB. Owner content must still
 * win: a page or photograph slugged with an old address keeps it.
 *
 * Needs SNAPSMACK_MARIADB_BIN; does not skip (PM ruling, room 9248).
 */

$root = dirname(__DIR__);
$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory (no skip, room 9248).\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) { fwrite(STDERR, "FAIL: {$exe} missing in {$binDir}.\n"); exit(1); }
}
$binRaw = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;

define('BASE_URL', 'https://example.test/');
define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/public-route-aliases.php';
require_once $root . '/core/public-controller.php';
require_once $root . '/core/smacktalk-public-controller.php';

$fails = []; $checks = 0;
function la_check(bool $ok, string $what, string $saw = ''): void {
    global $fails, $checks;
    $checks++;
    if ($ok) { echo "  ok    $what\n"; return; }
    $fails[] = $what;
    echo "  FAIL  $what" . ($saw !== '' ? "   [saw: $saw]" : '') . "\n";
}
function la_port(): int {
    $s = stream_socket_server('tcp://127.0.0.1:0', $e, $m);
    $n = (string)stream_socket_get_name($s, false); fclose($s);
    return (int)substr($n, strrpos($n, ':') + 1);
}
function la_rmtree(string $p): void {
    if (!is_dir($p)) { @unlink($p); return; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
    @rmdir($p);
}

echo "SS-1135: the archive's old addresses never 404\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1135-' . bin2hex(random_bytes(4));
@mkdir($work, 0777, true);
$dataDir = $work . DIRECTORY_SEPARATOR . 'db'; $log = $work . DIRECTORY_SEPARATOR . 'db.log';
$port = la_port(); $pw = bin2hex(random_bytes(16)); $db = null;

try {
    exec(escapeshellarg($binRaw($needed[0])) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($pw) . ' --silent 2>&1', $o, $c);
    if ($c !== 0) throw new RuntimeException('install-db failed');
    $nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $db = proc_open([$binRaw($needed[1]), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
        '--bind-address=127.0.0.1', '--port=' . $port],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pp);
    $dsn = "mysql:host=127.0.0.1;port={$port};charset=utf8mb4"; $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {
        try { $pdo = new PDO($dsn, 'root', $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { usleep(150000); }
    }
    if ($pdo === null) throw new RuntimeException('mariadbd never answered');
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $load = proc_open([$binRaw($needed[2]), '-h127.0.0.1', '-P' . $port, '-uroot', '--batch', 'site'],
        [0 => ['file', $root . '/database/schema/snapsmack_canonical.sql', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $lp, null, ['MYSQL_PWD' => $pw] + getenv());
    $lc = 1;
    for ($i = 0; $i < 600; $i++) { $st = proc_get_status($load); if (!$st['running']) { $lc = (int)$st['exitcode']; break; } usleep(100000); }
    if (proc_get_status($load)['running']) { proc_terminate($load); }
    @proc_close($load);
    la_check($lc === 0, 'the canonical schema loaded into a throwaway MariaDB');
    if ($lc !== 0) throw new RuntimeException('schema load failed');
    $pdo = new PDO($dsn . ';dbname=site', 'root', $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);

    // Found Textures' shape: the archive menu item is a custom link to /archive.
    $customArchiveMenu = json_encode([['type' => 'custom', 'label' => 'Archive View', 'url' => 'https://example.test/archive', 'active' => true]]);
    $aliases = snapsmack_public_route_aliases(['nav_menu_json' => $customArchiveMenu], ['cms_controller' => 'smacktalk']);
    la_check(!isset($aliases['images']) && !isset($aliases['archive-view']),
        'the measured shape: a custom /archive menu link registers neither old address as an alias', json_encode($aliases));

    $repo = new SnapPublicRepository($pdo);
    $public = static fn (string $slug, array $settings = []) => snapsmack_public_controller($repo, ['route' => 'resolve', 'slug' => $slug], $settings + ['active_skin' => '']);

    echo "\n-- the public controller (CHAPLIN, ALFRED-family public skins) --\n";
    foreach (['images', 'archive-view'] as $old) {
        $r = $public($old);
        la_check(($r['status'] ?? 0) === 200 && ($r['kind'] ?? '') === 'archive', "/{$old} with nothing in the way shows the archive", ($r['status'] ?? '?') . ' ' . ($r['kind'] ?? '?'));
    }
    $r = $public('zzz-no-such-thing');
    la_check(($r['status'] ?? 0) === 404, 'an unknown address still 404s (only the two old archive addresses are rescued)');
    $r = $public('images', ['site_mode' => 'carousel']);
    la_check(($r['status'] ?? 0) === 404, 'a carousel landing page (its own archive) keeps the 404 it had');

    echo "\n-- the SMACKTALK controller (ALFRED, STANLEY, TELEGRAM, TILEZ) --\n";
    $smack = static fn (string $slug, array $settings = []) => snapsmack_smacktalk_request($pdo, $settings, [
        'view' => '', 'post_slug' => '', 'post_id' => 0, 'page_slug' => '', 'requested_slug' => $slug, 'route_aliases' => $aliases,
    ], ['cms_controller' => 'smacktalk']);
    foreach (['images', 'archive-view'] as $old) {
        $r = $smack($old);
        la_check(($r['redirect'] ?? '') === 'https://example.test/archive' && (int)($r['redirect_status'] ?? 0) === 301,
            "/{$old} is sent to /archive with a 301", json_encode(['redirect' => $r['redirect'] ?? null, 'status' => $r['redirect_status'] ?? null, 'handled' => $r['handled'] ?? null]));
    }
    $r = $smack('zzz-no-such-thing');
    la_check(empty($r['redirect']) && empty($r['handled']), 'an unknown address is not redirected (it reaches the 404 as before)');
    $r = $smack('images', ['site_mode' => 'carousel']);
    la_check(empty($r['redirect']), 'a carousel landing page is not redirected');

    echo "\n-- owner content wins --\n";
    $pdo->exec("INSERT INTO snap_pages (slug, title, content, is_active) VALUES ('images', 'Images', 'mine', 1)");
    $pdo->exec("INSERT INTO snap_images (img_title, img_slug, img_file, img_status, img_date) VALUES ('Archive view', 'archive-view', 'x.jpg', 'published', '2020-01-01 00:00:00')");
    $r = $public('images');
    la_check(($r['kind'] ?? '') === 'page' && ($r['item']['slug'] ?? '') === 'images', 'public: the owner\'s page slugged images is served, not the archive', (string)($r['kind'] ?? '?'));
    $r = $public('archive-view');
    la_check(($r['kind'] ?? '') !== 'archive' && ($r['status'] ?? 0) === 200, 'public: the owner\'s photograph slugged archive-view is served, not the archive', (string)($r['kind'] ?? '?'));
    $r = $smack('images');
    la_check(empty($r['redirect']) && ($r['handled'] ?? false) === true, 'SMACKTALK: the owner\'s page slugged images is served, not redirected', json_encode(['redirect' => $r['redirect'] ?? null, 'kind' => $r['kind'] ?? null]));
    $r = $smack('archive-view');
    la_check(empty($r['redirect']), 'SMACKTALK: the owner\'s photograph slugged archive-view is not redirected away');
} catch (Throwable $e) {
    la_check(false, 'the test ran to completion', $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if (is_resource($db)) { proc_terminate($db); @proc_close($db); }
    usleep(300000);
    la_rmtree($work);
}

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1135: old archive addresses never 404 ({$checks} checks)\n";
exit(0);

// ===== SNAPSMACK EOF =====
