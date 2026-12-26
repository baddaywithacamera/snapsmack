<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1069, read off the wire: every skin's pages carry a share card.
 *
 * The fault (30 Oct, still true on released 1015D): the Open Graph and Twitter
 * tags were printed only by core/meta.php, and index.php sends every strict
 * skin into the strict runtime and exits before that include runs. So a link
 * shared from any site showed no preview. A SMACKTALK post's excerpt is the
 * description written for sharing, and that must be the card's description.
 *
 * tests/ss1069-share-cards-on-strict-pages-regression.php renders each layout
 * with a hand-built view. This one goes the whole way: real MariaDB with the
 * canonical schema, a scratch copy of the site, a real `php -S` server whose
 * router stands in for .htaccess, and real requests through index.php. For
 * EVERY skin with a layout it sets the skin active in the database and asks
 * for the home page, a photograph (a SMACKTALK post on a SMACKTALK-only skin)
 * and a static page, then reads the <head> of each response. og:title,
 * og:description, og:image and twitter:card must each be there exactly once,
 * with this page's own values.
 *
 * Harness copied from tests/login-address-never-told-to-anonymous-http-
 * regression.php, which passes. Needs SNAPSMACK_MARIADB_BIN; does not skip
 * without it (room 9248).
 *
 * NOT CHECKED here: a real social site's preview (no network), Apache's own
 * rewrite rules, archive / search / album pages, and a multi-photo post page.
 */

$root = dirname(__DIR__);

// pdo_mysql, re-exec once if the default ini does not load it (copied from the
// SS-1876 test; one re-exec, guarded so it can never loop).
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

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"
        . "      This test does not skip (room 9248). The durable fixture is\n"
        . "      C:\\snapsmack\\fixtures\\mariadb-11.4.14-winx64\\bin.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binShell = static fn (string $exe): string => escapeshellarg($binDir . DIRECTORY_SEPARATOR . $exe);
$binRaw   = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;
$schemaPath = $root . '/database/schema/snapsmack_canonical.sql';

echo "SS-1069: every skin's pages carry a share card in their <head>\n";
echo "  real MariaDB, real php -S, requests through index.php\n\n";

$fails  = [];
$checks = 0;
$check  = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) {
        echo '  FAIL  ' . $what . ($saw === '' ? '' : "\n          saw: {$saw}") . "\n";
        $fails[] = $what;
    }
};

$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) { fwrite(STDERR, "FAIL: no local port ({$errstr})\n"); exit(1); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
    @rmdir($path);
};
$copyTree = static function (string $from, string $to) use (&$copyTree): int {
    $n = 0;
    @mkdir($to, 0777, true);
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $item) {
        $dest = $to . DIRECTORY_SEPARATOR . $item->getFilename();
        if ($item->isDir()) { $n += $copyTree($item->getPathname(), $dest); }
        elseif (copy($item->getPathname(), $dest)) { $n++; }
    }
    return $n;
};

// The fixture's own words. The excerpt and the photo description are random
// each run, so nothing else on the page can supply them by accident.
$token     = bin2hex(random_bytes(4));
$excerpt   = 'Written for sharing ' . $token . ', the excerpt.';
$photoDesc = 'An old gate in the snow ' . $token . '.';
$siteDesc  = 'A blog of textures ' . $token . '.';

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1069-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$siteDir = $work . DIRECTORY_SEPARATOR . 'site';
$dbLog   = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webLog  = $work . DIRECTORY_SEPARATOR . 'php-server.log';
@mkdir($work, 0777, true);
$dbPort   = $freePort();
$webPort  = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null; $web = null;
$skinsChecked = 0; $pagesChecked = 0;

try {
    // --- database ---------------------------------------------------------------
    exec($binShell($needed[0]) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $dbPort
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $pipes = [];
    $db = proc_open([$binRaw($needed[1]), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $dbPort],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    if (!is_resource($db)) throw new RuntimeException('mariadbd did not start');
    $dsn = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {
        try { $pdo = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if ($pdo === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $load = proc_open([$binRaw($needed[2]), '-h127.0.0.1', '-P' . $dbPort, '-uroot', '--batch', 'site'],
                      [0 => ['file', $schemaPath, 'r'], 1 => ['file', $dbLog, 'a'], 2 => ['file', $dbLog, 'a']],
                      $pipes, null, ['MYSQL_PWD' => $password] + getenv());
    $loadCode = 1;
    for ($i = 0; is_resource($load) && $i < 600; $i++) {
        $st = proc_get_status($load);
        if (!$st['running']) { $loadCode = (int)$st['exitcode']; break; }
        usleep(100000);
    }
    if (is_resource($load)) @proc_close($load);
    if ($loadCode !== 0) throw new RuntimeException('schema load failed; see ' . $dbLog);
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $base = "http://127.0.0.1:{$webPort}/";
    $set = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    foreach ([
        'site_url' => $base, 'site_name' => 'Example Blog', 'site_tagline' => 'Pictures of walls',
        'site_description' => $siteDesc, 'og_image_override' => 'media_assets/share-default.jpg',
        'active_skin' => 'stanley', 'installed_at' => (string)time(),
    ] as $k => $v) { $set->execute([$k, $v]); }
    $pdo->exec("INSERT INTO snap_users (id, username, password_hash, user_role) VALUES (1, 'owner', 'x', 'admin')");
    $pdo->prepare("INSERT INTO snap_images (id, img_title, img_slug, img_description, img_alt, img_date, img_file,
                   img_width, img_height, img_status, img_thumb_square, img_thumb_aspect)
                   VALUES (1, 'Rusted Gate', 'rusted-gate', ?, 'A rusted iron gate', '2026-12-01 10:00:00',
                   'img_uploads/2026/12/gate.jpg', 1600, 1067, 'published',
                   'img_uploads/2026/12/thumbs/t_gate.jpg', 'img_uploads/2026/12/thumbs/a_gate.jpg')")
        ->execute(['<p>' . $photoDesc . '</p>']);
    $pdo->prepare("INSERT INTO snap_posts (id, title, slug, description, post_type, status, created_at, content, user_id, featured_image_id)
                   VALUES (1, 'An Essay', 'an-essay', ?, 'longform', 'published', '2026-12-01 11:00:00',
                   '<p>The body of the essay, which is not the excerpt.</p>', 1, 1)")
        ->execute([$excerpt]);
    $pdo->exec("INSERT INTO snap_pages (id, slug, title, content, image_asset, is_active)
                VALUES (1, 'about', 'About', '<p>Words.</p>', 'media_assets/hero.jpg', 1)");
    $control = (string)$pdo->query("SELECT description FROM snap_posts WHERE id = 1")->fetchColumn();
    $check('control: the database holds the post excerpt', $control === $excerpt, $control);

    // --- site ---------------------------------------------------------------------
    @mkdir($siteDir, 0777, true);
    $copied = 0;
    foreach (glob($root . '/*.php') ?: [] as $f) { if (copy($f, $siteDir . '/' . basename($f))) $copied++; }
    foreach (['core', 'assets', 'skins', 'includes', 'lang'] as $d) {
        if (is_dir($root . '/' . $d)) $copied += $copyTree($root . '/' . $d, $siteDir . '/' . $d);
    }
    file_put_contents($siteDir . '/core/db.php',
        "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=site;charset=utf8mb4','root','{$password}',"
        // Shaped like core/sample.db.php, including real (not emulated) prepares.
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents($siteDir . '/router.php', <<<'PHP'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
$_SERVER['THE_REQUEST'] = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . ($_SERVER['REQUEST_URI'] ?? '/') . ' HTTP/1.1';
$_GET['name'] = ltrim($path, '/');
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
PHP);
    $check('control: the site was copied to a scratch web root', $copied > 200, (string)$copied . ' files');

    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1',
                      '-S', '127.0.0.1:' . $webPort, '-t', $siteDir, $siteDir . '/router.php'],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog, 'w'], 2 => ['file', $webLog, 'a']], $pipes);
    if (!is_resource($web)) throw new RuntimeException('php -S did not start');
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $p = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($p) { fclose($p); $up = true; } else { usleep(150000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $webLog);

    $get = static function (string $path) use ($base): array {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 60, 'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = 0;
        if (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) $status = (int)$m[1];
        return ['status' => $status, 'body' => (string)$body];
    };
    /** Every content value of a meta tag by property/name, in the document head only. */
    $metas = static function (string $head, string $name): array {
        preg_match_all('~<meta\b[^>]*\b(?:property|name)\s*=\s*["\']' . preg_quote($name, '~')
            . '["\'][^>]*>~i', $head, $m);
        $values = [];
        foreach ($m[0] as $tag) {
            $values[] = preg_match('~\bcontent\s*=\s*"([^"]*)"~i', $tag, $c)
                ? html_entity_decode($c[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        }
        return $values;
    };

    $skinUpdate = $pdo->prepare("UPDATE snap_settings SET setting_val = ? WHERE setting_key = 'active_skin'");
    foreach (glob($root . '/skins/*/layout.php') ?: [] as $layout) {
        $skin = basename(dirname($layout));
        $manifest = json_decode((string)@file_get_contents(dirname($layout) . '/manifest.json'), true) ?: [];
        $talkOnly = ((array)($manifest['modes'] ?? [])) === ['smacktalk'];
        $skinUpdate->execute([$skin]);
        // Each page's card: [description, picture (path ending), title]. A skin
        // whose home page IS the newest photograph's page (NEW HORIZON, TRUE
        // GRIT ...) shares that photograph's card there, as core/meta.php did
        // when the old home view carried $img; any other home page shares the
        // site card with the owner's chosen picture.
        $photoCard = [$photoDesc, 'img_uploads/2026/12/gate.jpg', 'Rusted Gate | Example Blog'];
        $pages = [
            'home' => ['/', [[$siteDesc, 'media_assets/share-default.jpg', 'Example Blog | Pictures of walls'], $photoCard]],
            'page' => ['/about', [[$siteDesc, 'media_assets/hero.jpg', 'About | Example Blog']]],
        ];
        if ($talkOnly) {
            $pages['post'] = ['/an-essay', [[$excerpt, 'img_uploads/2026/12/gate.jpg', 'An Essay | Example Blog']]];
        } else {
            $pages['photo'] = ['/rusted-gate', [$photoCard]];
        }
        $skinOk = true;
        foreach ($pages as $kind => [$path, $cards]) {
            $r = $get($path);
            $where = "{$skin} {$kind} ({$path})";
            $headEnd = stripos($r['body'], '</head>');
            $check("{$where} answers 200 with a <head>", $r['status'] === 200 && $headEnd !== false,
                'status ' . $r['status'] . ', ' . substr(trim(strip_tags($r['body'])), 0, 200));
            if ($r['status'] !== 200 || $headEnd === false) { $skinOk = false; continue; }
            $head = substr($r['body'], 0, $headEnd);
            $pagesChecked++;
            // Which card this page is meant to carry, chosen by its title; the
            // first when the title matches none (and then that check fails).
            $titles = $metas($head, 'og:title');
            $card = $cards[0];
            foreach ($cards as $c) { if ($titles === [$c[2]]) { $card = $c; break; } }
            [$wantDesc, $wantImage, $wantTitle] = $card;
            foreach (['og:title' => $wantTitle, 'og:description' => $wantDesc, 'og:image' => $wantImage,
                      'twitter:card' => 'summary_large_image'] as $tag => $want) {
                $found = $metas($head, $tag);
                $okOnce = count($found) === 1;
                $check("{$where}: {$tag} is in the head exactly once", $okOnce, count($found) . ' found');
                if (!$okOnce) { $skinOk = false; continue; }
                // The picture must be an absolute address: a share card is read off-site.
                $ok = $tag === 'og:image'
                    ? (str_ends_with($found[0], '/' . $wantImage) && preg_match('~^https?://~', $found[0]) === 1)
                    : $found[0] === $want;
                $check("{$where}: {$tag} is this page's own value", $ok, $found[0]);
                if (!$ok) $skinOk = false;
            }
        }
        echo '  ' . ($skinOk ? 'PASS' : 'FAIL') . "  {$skin}: " . implode(', ', array_keys($pages)) . "\n";
        $skinsChecked++;
    }
    $check('every skin with a layout was requested (found ' . $skinsChecked . ')', $skinsChecked >= 30);
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n  skins: {$skinsChecked}, pages read: {$pagesChecked}\n";
echo ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
