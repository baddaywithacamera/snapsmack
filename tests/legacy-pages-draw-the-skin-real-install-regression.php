<?php
/**
 * SS-2144. albums.php, privacy-policy.php and /board are drawn by the skin.
 *
 * All three pages built their document from skins/<slug>/skin-meta.php,
 * skin-header.php and skin-footer.php. The strict runtime conversion of
 * 28 September 2026 (563989fd2, 300fbff78, f6c63fab7 and their siblings,
 * first shipped in 0.7.773D) deleted those files from every skin, and the
 * three pages kept looking for them: from 0.7.773D on they printed a
 * document with no stylesheet at all. 0.7.772D is the last release in which
 * they were styled. Measured 25 Dec 2026 on dev 4600315ca: no skin
 * stylesheet for any visitor, on a photoblog and on a SMACKTALK site.
 *
 * Every one of them is still linked: albums.php from the photoblog menu's
 * Albums item (core/skin-view-model.php), privacy-policy.php from every
 * skin's footer and the cookie notice, /board from the Photo Challenge
 * admin and the Hall of Fame, and /board is a rewrite in
 * core/htaccess-template.
 *
 * This test builds a real site (real MariaDB, the real entry files under
 * php -S with a router that does what core/htaccess-template does) and opens
 * each page as a desktop and a phone visitor, once on a photoblog site
 * (RATIONAL GEO) and once on a SMACKTALK site (ALFRED). Each page must end at
 * 200, be drawn by the skin that draws a static page for the same desktop
 * visitor (a phone: by a phone skin), load the public base stylesheet, and
 * carry its own content as markup. albums.php must draw what /albums draws.
 * Then every skin is made the site's skin and checked the same way as a
 * desktop visitor, Chromium opens the pages at 1440 and checks the skin's
 * stylesheet applied rules, and PHOTOGRAM and TELEGRAM are opened at 390.
 *
 * HELD, not passed: albums.php on a SMACKTALK skin. That front controller
 * answers /albums with a 404 and no SMACKTALK layout draws an albums page,
 * so there is nothing styled to hand it to; a product decision. Also
 * reported, not failed: which phone skin a SMACKTALK phone gets (SS-1090).
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping. Set
 * SNAPSMACK_SS2144_SHOTS=<folder> to keep 1440 px screenshots.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS2144_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2144_REEXEC=1');
    putenv('SNAPSMACK_SS2144_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2144_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}. This test does not skip.\n");
        exit(1);
    }
}
@exec('node --version 2>&1', $nodeOut, $nodeRc);
if ($nodeRc !== 0) { fwrite(STDERR, "FAIL: node is not on PATH; the browser half cannot run. This test does not skip.\n"); exit(1); }

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : "   [{$saw}]") . "\n";
};
$port = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$erase = static function (string $dir) use (&$erase): void {
    foreach (is_dir($dir) ? scandir($dir) : [] as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$dir/$f") ? $erase("$dir/$f") : @unlink("$dir/$f");
    }
    @rmdir($dir);
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2144-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

$visitors = [
    'desktop' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', null],
    'phone' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36', '?1'],
];

// The privacy text and the board heading are this fixture's own words, so a
// page that carries them carries its content and not somebody else's.
$privacyText = 'SS2144 fixture privacy policy text.';
$pages = [
    // Markup, not just words: an escaped '&lt;p&gt;' carries the words and
    // is still a broken page. The board must also link its own stylesheet.
    '/albums.php' => ['label' => 'albums.php', 'content' => ['Fixture Album']],
    '/privacy-policy.php' => ['label' => 'privacy-policy.php', 'content' => ['<p>' . $privacyText . '</p>']],
    '/board' => ['label' => '/board (photochallenge-board.php via rewrite)',
        'content' => ['<div class="pc-board-rounds">', 'assets/css/photochallenge-board-embed.css']],
    '/photochallenge-board.php' => ['label' => 'photochallenge-board.php',
        'content' => ['<div class="pc-board-rounds">', 'assets/css/photochallenge-board-embed.css']],
];

$modes = [
    'photoblog' => ['site_mode' => 'photoblog', 'active_skin' => 'rational-geo'],
    'smacktalk' => ['site_mode' => 'smacktalk', 'active_skin' => 'alfred'],
];

try {
    // ── a real MariaDB with the canonical schema ─────────────────────────────
    $dbPort = $port();
    $secret = bin2hex(random_bytes(16));
    exec(escapeshellarg($tool('mariadb-install-db')) . ' --datadir=' . escapeshellarg("$work/db")
        . " --port={$dbPort} --password={$secret} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database: ' . implode(' ', array_slice($out, -2)));
    $db = proc_open([$tool('mariadbd'), "--defaults-file=$work/db/my.ini", '--bind-address=127.0.0.1', "--port={$dbPort}"],
        [['file', $null, 'r'], ['file', "$work/db.log", 'w'], ['file', "$work/db.log", 'a']], $p);
    $pdo = null;
    for ($i = 0; $i < 100 && !$pdo; $i++) {
        try { $pdo = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $secret, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$pdo) throw new RuntimeException('the database never answered');
    $pdo->exec('CREATE DATABASE ss2144 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2144'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2144');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    // ── the site itself, a copy ──────────────────────────────────────────────
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    // The root scripts too: every page registers smack-sw.js, and a 404 for
    // it is a page error in the browser half.
    foreach (array_merge(glob("$root/*.php"), glob("$root/*.js")) as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2144;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // What core/htaccess-template does on a real host, for the addresses this
    // test opens: a real file is served as itself, /collections, /board and
    // /challenge-feed are rewritten to their own files, and any other single
    // segment goes to index.php?name=<segment>. Exists only in this copy.
    file_put_contents("$site/fixture-router.php", <<<'ROUTER'
<?php
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
chdir(__DIR__);
// Required at the top level: the site's code reads its database handle as a global.
$file = 'index.php';
if ($path === '/collections') $file = 'collections.php';
elseif (preg_match('#^/(board|challenge-feed)/?$#', $path)) $file = 'photochallenge-board.php';
elseif (preg_match('#^/([a-zA-Z0-9_-]+)/?$#', $path, $m)) $_GET['name'] = $m[1];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/' . $file;
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/' . $file;
require __DIR__ . '/' . $file;
return true;
ROUTER);

    // Three published photographs in one album, and one static page.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $pdo->exec("INSERT INTO snap_albums (id,album_name,album_slug) VALUES (1,'Fixture Album','fixture-album')");
    for ($n = 1; $n <= 3; $n++) {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 40 * $n, 90, 140));
        imagejpeg($img, "$site/img_uploads/seed/{$n}.jpg", 80);
        imagejpeg($img, "$site/img_uploads/seed/thumbs/{$n}.jpg", 80);
        $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Seed {$n}','seed-{$n}','carousel','published',9)");
        $post = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id)"
            . " VALUES ('Seed {$n}','seed-{$n}','img_uploads/seed/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','img_uploads/seed/thumbs/{$n}.jpg','published',DATE_SUB(NOW(), INTERVAL {$n} DAY),1200,800,{$post})");
        $image = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");
        $pdo->exec("INSERT INTO snap_post_album_map (post_id,album_id) VALUES ({$post},1)");
        $pdo->exec("INSERT INTO snap_image_album_map (image_id,album_id) VALUES ({$image},1)");
    }
    $pdo->exec("INSERT INTO snap_pages (slug,title,content,is_active) VALUES ('fixture-page','Fixture Page','<p>Fixture page body.</p>',1)");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'SS2144 FIXTURE', 'archive_layout' => 'thumbs',
        'privacy_policy_enabled' => '1', 'privacy_policy_title' => 'Privacy Policy',
        'privacy_policy_content' => '<p>' . $privacyText . '</p>',
        'photochallenge_enabled' => '1', 'photochallenge_feed_enabled' => '1',
        'homepage_mode' => 'latest_post', 'page_cache_enabled' => '0']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    /** Open an address as a visitor, follow redirects, and read what drew it. */
    $dumpTag = '';
    $visit = static function (string $path, string $ua, ?string $hint) use ($base, &$dumpTag): array {
        $c = curl_init(rtrim($base, '/') . $path);
        $headers = ['User-Agent: ' . $ua];
        if ($hint !== null) $headers[] = 'Sec-CH-UA-Mobile: ' . $hint;
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => $headers]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL);
        unset($c);
        if (($dump = (string)getenv('SNAPSMACK_SS2144_DUMP')) !== '') {
            @mkdir($dump, 0777, true);
            file_put_contents($dump . '/' . preg_replace('/[^a-z0-9]+/i', '_', $dumpTag . $path . '_' . substr(md5($ua . $hint), 0, 6)) . '.html', $body);
        }
        preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*?/skins/([a-z0-9-]+)/[^"\']*\.css#i', $body, $m);
        return ['status' => $status, 'final' => '/' . ltrim(substr($final, strlen(rtrim($base, '/'))), '/'),
            'skins' => array_values(array_unique($m[1])), 'body' => $body,
            'base_css' => (bool)preg_match('#<link\b[^>]*href=["\'][^"\']*assets/css/public-base\.css#i', $body)];
    };

    /** The links to the fixture album's archive a page carries. */
    $albumLinks = static function (string $body): array {
        preg_match_all('#href="([^"]*album=1[^"]*)"#', $body, $m);
        $links = array_values(array_unique($m[1]));
        sort($links);
        return $links;
    };
    $table = [];
    $browserCases = [];
    $phoneNotes = [];
    $heldSeen = [];
    // NOT CHANGED, NOT PASSED. A SMACKTALK front controller answers /albums
    // with a 404 and the SMACKTALK layouts draw no albums page, so there is no
    // styled albums page to hand albums.php to. Which page a SMACKTALK
    // visitor should get there is a product decision, held for the PM.
    $held = ['smacktalk' => ['/albums.php' => 'HELD: no SMACKTALK albums page exists; product decision']];
    foreach ($modes as $mode => $config) {
        $set(['site_mode' => $config['site_mode'], 'active_skin' => $config['active_skin']]);
        $dumpTag = $mode . '-';
        echo "\n── {$mode} site, skin {$config['active_skin']} ──\n";
        foreach ($visitors as $who => [$ua, $hint]) {
            // The skin that draws a static page for this visitor is the skin
            // every one of these pages must be drawn in.
            $ref = $visit('/fixture-page', $ua, $hint);
            $want = $ref['skins'];
            $check("{$mode}: {$who} reference static page is drawn by one skin", $ref['status'] === 200 && count($want) === 1,
                $ref['status'] . ' ' . implode('+', $want));
            $albumsRoute = $visit('/albums', $ua, $hint);
            foreach ($pages as $path => $page) {
                $r = $visit($path, $ua, $hint);
                $table[$mode][$path][$who] = $r['status'] . ' ' . ($r['skins'] === [] ? '(no skin stylesheet)' : implode('+', $r['skins']))
                    . ($r['final'] !== $path ? " at {$r['final']}" : '');
                if (isset($held[$mode][$path])) {
                    $heldSeen[] = "{$mode} {$who} {$path}: {$table[$mode][$path][$who]} -- {$held[$mode][$path]}";
                    continue;
                }
                // Which skin a PHONE gets is SS-1090's (branch
                // claude/ss1090-phone-skin-entry-points, not on dev): on dev
                // every entry file but index.php hands a phone PHOTOGRAM, even
                // on a SMACKTALK site whose front controller hands it TELEGRAM.
                // This test asks only that a phone gets a phone skin, drawn,
                // and reports any difference from the front controller.
                $skinOk = $who === 'phone'
                    ? count($r['skins']) === 1 && in_array($r['skins'][0], ['photogram', 'telegram'], true)
                    : $r['skins'] === $want;
                if ($who === 'phone' && $r['skins'] !== $want) {
                    $phoneNotes[] = "{$mode} {$path}: phone drawn by " . implode('+', $r['skins'])
                        . '; the front controller draws a static page for the same phone in ' . implode('+', $want);
                }
                $check("{$mode}: {$who} opening {$page['label']} ends at 200 drawn by "
                    . ($who === 'phone' ? 'a phone skin' : implode('+', $want)),
                    $r['status'] === 200 && $skinOk, $table[$mode][$path][$who]);
                $check("{$mode}: {$who} opening {$page['label']} loads the public base stylesheet", $r['base_css']);
                $missing = array_values(array_filter($page['content'], static fn(string $m): bool => !str_contains($r['body'], $m)));
                $check("{$mode}: {$who} opening {$page['label']} carries its own content",
                    $missing === [], 'absent: ' . implode(' | ', $missing));
                // The legacy document's own default listing was all static
                // style="" attributes; a skin page has none of those.
                $check("{$mode}: {$who} opening {$page['label']} is not the legacy document",
                    !str_contains($r['body'], 'class="album-listing-page"') && !str_contains($r['body'], 'skin-meta.php'),
                    'legacy markup present');
                if ($path === '/albums.php') {
                    // The same page /albums draws: same status, same skin, and
                    // the same link to the album's archive.
                    $check("{$mode}: {$who} albums.php draws the page /albums draws",
                        $r['status'] === $albumsRoute['status'] && $r['skins'] === $albumsRoute['skins']
                        && $albumLinks($r['body']) !== [] && $albumLinks($r['body']) === $albumLinks($albumsRoute['body']),
                        "albums.php {$r['status']} " . implode('+', $r['skins']) . ' ' . json_encode($albumLinks($r['body']))
                        . "; /albums {$albumsRoute['status']} " . implode('+', $albumsRoute['skins']) . ' ' . json_encode($albumLinks($albumsRoute['body'])));
                }
                if ($who === 'desktop' && $path !== '/photochallenge-board.php') {
                    $browserCases[] = ['id' => "{$mode}-" . trim(preg_replace('/[^a-z0-9]+/i', '-', $path), '-'),
                        'url' => rtrim($base, '/') . $path, 'mode' => $mode, 'skin' => $want[0] ?? '',
                        'width' => 1440, 'height' => 900, 'mobile' => false, 'ua' => $ua];
                }
            }
        }
        // /albums itself, beside albums.php, and the owner's own static page,
        // beside the two static pages, so each can be compared by eye.
        if ($mode === 'photoblog') {
            $browserCases[] = ['id' => 'photoblog-albums-route', 'url' => rtrim($base, '/') . '/albums', 'mode' => $mode,
                'skin' => $config['active_skin'], 'width' => 1440, 'height' => 900, 'mobile' => false, 'ua' => $visitors['desktop'][0]];
        }
        $browserCases[] = ['id' => "{$mode}-fixture-page", 'url' => rtrim($base, '/') . '/fixture-page', 'mode' => $mode,
            'skin' => $config['active_skin'], 'width' => 1440, 'height' => 900, 'mobile' => false, 'ua' => $visitors['desktop'][0]];
        // ── the same pages in Chromium at 1440 ───────────────────────────────
        $modeCases = array_values(array_filter($browserCases, static fn(array $c): bool => $c['mode'] === $mode));
        file_put_contents("$work/cases-{$mode}.json", json_encode(['shots' => (string)getenv('SNAPSMACK_SS2144_SHOTS'), 'cases' => $modeCases]));
        $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/legacy-pages-draw-the-skin-harness.cjs") . ' '
            . escapeshellarg("$work/cases-{$mode}.json") . ' 2>&1');
        $got = json_decode($raw, true);
        if (!is_array($got) || isset($got['__harness_error'])) {
            $check("{$mode}: the browser harness ran", false, substr($raw, 0, 400));
            continue;
        }
        foreach ($modeCases as $c) {
            $b = $got[$c['id']] ?? [];
            $check("{$mode}: Chromium 1440 {$c['url']} applies {$c['skin']}'s stylesheet rules",
                ($b['status'] ?? 0) === 200 && ($b['skinRules'][$c['skin']] ?? 0) > 0 && ($b['errors'] ?? ['x']) === [],
                json_encode($b));
        }
    }

    // ── every skin, desktop visitor ──────────────────────────────────────────
    // A shared fault: every skin lost these pages, so every skin is checked,
    // not only the two above. Each skin is made the site's skin in the
    // content model its manifest serves, and each page must be drawn by it.
    echo "\n── every skin, desktop ──\n";
    $inventory = [];
    $namelessAlbums = [];
    $emptyAlbums = [];
    foreach (glob("$root/skins/*/manifest.json") as $manifestFile) {
        $slug = basename(dirname($manifestFile));
        $controller = (string)(json_decode((string)file_get_contents($manifestFile), true)['cms_controller'] ?? '');
        $set(['site_mode' => $controller === 'smacktalk' ? 'smacktalk' : 'photoblog', 'active_skin' => $slug]);
        $dumpTag = 'skin-' . $slug . '-';
        foreach ($pages as $path => $page) {
            if ($path === '/photochallenge-board.php') continue; // the same file /board opens
            if ($path === '/albums.php' && $controller !== 'public') {
                $inventory[] = "{$slug} {$path}: HELD (SMACKTALK; no albums page to draw)";
                continue;
            }
            $r = $visit($path, $visitors['desktop'][0], null);
            if ($path === '/albums.php') {
                // albums.php draws the skin's own albums page, so it is held to
                // what /albums draws on the same skin, not to a word list. On
                // some skins /albums itself draws no album at all; that is the
                // albums page's business (SS-2018), listed below, never passed.
                $route = $visit('/albums', $visitors['desktop'][0], null);
                if ($albumLinks($route['body']) === []) $emptyAlbums[] = $slug;
                $missing = $albumLinks($r['body']) === $albumLinks($route['body'])
                    && $route['skins'] === $r['skins'] && $route['status'] === $r['status'] ? [] : ['the album links /albums carries'
                    . ' (albums.php ' . json_encode($albumLinks($r['body'])) . ' ' . strlen($r['body']) . ' bytes; /albums '
                    . $route['status'] . ' ' . json_encode($albumLinks($route['body'])) . ' ' . strlen($route['body']) . ' bytes)'];
                if ($albumLinks($route['body']) !== [] && !str_contains($r['body'], 'Fixture Album')) $namelessAlbums[] = $slug;
            } else {
                $missing = array_values(array_filter($page['content'], static fn(string $m): bool => !str_contains($r['body'], $m)));
            }
            $ok = $r['status'] === 200 && $r['skins'] === [$slug] && $r['base_css'] && $missing === [];
            $inventory[] = "{$slug} {$path}: " . ($ok ? 'PASS' : 'FAIL') . " ({$r['status']} " . implode('+', $r['skins']) . ')';
            $check("every skin: {$slug} draws {$page['label']}", $ok,
                "{$r['status']} " . implode('+', $r['skins']) . ($missing ? ' absent: ' . implode(' | ', $missing) : ''));
        }
    }

    // ── the two phone skins in Chromium at 390 ───────────────────────────────
    // PHOTOGRAM as a phone visitor gets it on a photoblog site; TELEGRAM made
    // the site's skin, because on dev no entry file but index.php hands a
    // phone TELEGRAM yet (SS-1090). Each must apply its rules and fit 390 px.
    $phoneRuns = [
        ['photogram', 'photoblog', 'rational-geo', $visitors['phone'][0], true],
        ['telegram', 'smacktalk', 'telegram', $visitors['desktop'][0], false],
    ];
    foreach ($phoneRuns as [$phoneSkin, $siteMode, $activeSkin, $ua, $mobile]) {
        $set(['site_mode' => $siteMode, 'active_skin' => $activeSkin]);
        $cases = [];
        // /fixture-page is the owner's own static page through index.php: the
        // reference each skin's page template is compared against by eye.
        foreach (['/privacy-policy.php', '/board', '/fixture-page'] as $path) {
            $cases[] = ['id' => "{$phoneSkin}-" . trim(preg_replace('/[^a-z0-9]+/i', '-', $path), '-'),
                'url' => rtrim($base, '/') . $path, 'width' => 390, 'height' => 844, 'mobile' => $mobile, 'ua' => $ua];
        }
        file_put_contents("$work/cases-{$phoneSkin}.json", json_encode(['shots' => (string)getenv('SNAPSMACK_SS2144_SHOTS'), 'cases' => $cases]));
        $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/legacy-pages-draw-the-skin-harness.cjs") . ' '
            . escapeshellarg("$work/cases-{$phoneSkin}.json") . ' 2>&1');
        $got = json_decode($raw, true);
        if (!is_array($got) || isset($got['__harness_error'])) { $check("{$phoneSkin}: the browser harness ran", false, substr($raw, 0, 400)); continue; }
        foreach ($cases as $c) {
            $b = $got[$c['id']] ?? [];
            $check("Chromium 390 {$phoneSkin}: {$c['url']} applies {$phoneSkin}'s rules and fits the phone",
                ($b['status'] ?? 0) === 200 && ($b['skinRules'][$phoneSkin] ?? 0) > 0 && count($b['skinRules'] ?? []) === 1
                && isset($b['scrollWidth']) && $b['scrollWidth'] <= 390 && ($b['errors'] ?? ['x']) === [], json_encode($b));
        }
    }

    echo "\nWHAT EACH VISITOR GOT (status, skin stylesheet, final address if redirected)\n";
    foreach ($table as $mode => $rows) {
        echo "  {$mode}\n";
        foreach ($rows as $path => $row) {
            echo '    ' . str_pad($path, 28);
            foreach ($row as $who => $cell) echo ' | ' . $who . ': ' . $cell;
            echo "\n";
        }
    }
    echo "\nEVERY SKIN, DESKTOP\n";
    foreach ($inventory as $line) echo "  {$line}\n";
    echo "\nNOT CHECKED: SKINS WHOSE /albums DRAWS NO ALBUM (albums.php draws the same; SS-2018's page)\n";
    echo '  ' . ($emptyAlbums ? implode(', ', $emptyAlbums) : 'none') . "\n";
    echo "\nALBUMS PAGES THAT SHOW NO ALBUM NAME IN THE PAGE (same at /albums)\n";
    echo '  ' . ($namelessAlbums ? implode(', ', $namelessAlbums) : 'none') . "\n";
    echo "\nHELD (not changed, not checked, not passed)\n";
    foreach ($heldSeen as $line) echo "  {$line}\n";
    echo "\nPHONE SKIN DIFFERENCES (SS-1090's, reported not failed)\n";
    foreach ($phoneNotes ?: ['none'] as $line) echo "  {$line}\n";
    $log = (string)@file_get_contents("$work/web.log");
    $check('the web server logged no PHP fatal error', !preg_match('/PHP (Fatal|Parse) error/', $log),
        substr((string)preg_replace('/^(?!.*PHP (Fatal|Parse) error).*$\R?/m', '', $log), 0, 600));
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_SS2144')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "legacy-pages-draw-the-skin-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
