<?php
/**
 * SS-1090. Every public entry point serves the same phone skin, end to end.
 *
 * Which skin a phone gets was decided separately in each public entry point.
 * The front controller (index.php) chose the phone skin by the site's content
 * model -- TELEGRAM for a SMACKTALK essay site, PHOTOGRAM otherwise -- and
 * every other entry point used the bare PHOTOGRAM constant. This test builds a
 * real site (real MariaDB, real index.php and entry files under php -S, with a
 * router that does what core/htaccess-template does) and requests every
 * public entry point as four visitors:
 *
 *   phone          Android phone UA, Sec-CH-UA-Mobile ?1
 *   desktop-site   the same phone UA with Sec-CH-UA-Mobile ?0 (Chrome's
 *                  "Desktop site" switch): must get the desktop skin
 *   tablet         Android tablet UA (no Mobile token), hint ?0: desktop skin
 *   desktop        Windows Chrome UA: desktop skin
 *
 * once on a photoblog site and once on a SMACKTALK site. Redirects are
 * followed, and the skin that drew the final page is read from the page: the
 * stylesheet of skins/<slug>/ it loads. The wall page is also opened in
 * Chromium at 390 px as a phone (tests/support/phone-skin-entry-points-
 * harness.cjs) to show what a phone visitor actually lands on.
 *
 * Measured on dev 4600315ca (25 Dec 2026) before the repair: the SMACKTALK
 * site served PHOTOGRAM to a phone on /collections and collection.php, the
 * two entry points that draw their own page with the skin they chose. Every
 * other legacy entrance hands the request to index.php or redirects to a
 * clean address, and index.php already chose by content model. The wall page
 * was NOT a fault: gallery-wall.php has sent phones to the archive since
 * 0.7.159, and the archive is drawn by the phone skin. albums.php,
 * privacy-policy.php and /board draw no skin for any visitor at all; they are
 * listed, not passed.
 *
 * The front door "/" is also opened as a phone and a desktop under each
 * homepage_mode (latest_post, a static page, the archive) on both sites: the
 * right skin draws it, the visitor gets the expected landing, and the
 * server's PHP error log stays free of warnings and notices.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_PHONESKIN_REEXEC') !== '1') {
    putenv('SNAPSMACK_PHONESKIN_REEXEC=1');
    putenv('SNAPSMACK_PHONESKIN_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_PHONESKIN_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phoneskin-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

$visitors = [
    'phone' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36', '?1'],
    'desktop-site' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36', '?0'],
    'tablet' => ['Mozilla/5.0 (Linux; Android 13; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', '?0'],
    'desktop' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36', null],
];

// Every public address that draws a skin page. Clean addresses go through
// the router exactly as core/htaccess-template routes them; the .php names
// are the legacy entrances old links and the skins' own menus still use.
$entries = [
    '/' => 'index.php (home)',
    '/archive' => 'index.php (archive)',
    '/albums' => 'index.php (albums)',
    '/blogroll' => 'index.php (blogroll)',
    '/fixture-page' => 'index.php (static page)',
    '/collections' => 'collections.php (via rewrite)',
    '/collection.php?slug=fixture-collection' => 'collection.php',
    '/board' => 'photochallenge-board.php (via rewrite)',
    '/archive.php' => 'archive.php',
    '/albums.php' => 'albums.php',
    '/blogroll.php' => 'blogroll.php',
    '/page.php?slug=fixture-page' => 'page.php',
    '/privacy-policy.php' => 'privacy-policy.php',
    '/blog.php' => 'blog.php',
    '/gallery-wall.php' => 'gallery-wall.php',
];

$modes = [
    // A photoblog site whose desktop skin offers the wall, so the wall page
    // is a real page on a desktop.
    'photoblog' => ['site_mode' => 'photoblog', 'active_skin' => 'rational-geo', 'phone' => 'photogram'],
    'smacktalk' => ['site_mode' => 'smacktalk', 'active_skin' => 'alfred', 'phone' => 'telegram'],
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
    $pdo->exec('CREATE DATABASE phoneskin CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'phoneskin'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE phoneskin');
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
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=phoneskin;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // What core/htaccess-template does on a real host, for the addresses this
    // test opens: a real file is served as itself, /collections,
    // /collection/<slug> and /board are rewritten to their own files, and any
    // other single segment goes to index.php?name=<segment>. Exists only in
    // this throwaway copy.
    file_put_contents("$site/fixture-router.php", <<<'ROUTER'
<?php
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
chdir(__DIR__);
// The entry file is required at the top level, never inside a function: the
// site's code reads its database handle as a global.
$file = 'index.php';
if ($path === '/collections') $file = 'collections.php';
elseif (preg_match('#^/collection/([a-zA-Z0-9_-]+)$#', $path, $m)) { $file = 'collection.php'; $_GET['slug'] = $m[1]; }
elseif (preg_match('#^/(board|challenge-feed)/?$#', $path)) $file = 'photochallenge-board.php';
elseif (preg_match('#^/([a-zA-Z0-9_-]+)/?$#', $path, $m)) $_GET['name'] = $m[1];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/' . $file;
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/' . $file;
require __DIR__ . '/' . $file;
return true;
ROUTER);

    // Three published photographs, one album, one page, one collection.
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
    $fixturePageId = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snap_collections (id,title,slug,published) VALUES (1,'Fixture Collection','fixture-collection',1)");
    $pdo->exec("INSERT INTO snap_collection_items (collection_id,item_type,item_id,image_id,sort_order,position) SELECT 1,'image',id,id,id,id FROM snap_images");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'PHONE SKIN FIXTURE', 'archive_layout' => 'thumbs', 'show_wall_link' => '1',
        'privacy_policy_enabled' => '1', 'privacy_policy_content' => 'Fixture privacy policy.',
        'photochallenge_enabled' => '1', 'photochallenge_feed_enabled' => '1', 'blogroll_enabled' => '1',
        'homepage_mode' => 'latest_post', 'page_cache_enabled' => '0']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=E_ALL', '-d', "error_log={$work}/php-errors.log", '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    /** Open an address as a visitor, follow redirects, and name the skin that drew it. */
    $visit = static function (string $path, string $ua, ?string $hint) use ($base): array {
        $c = curl_init(rtrim($base, '/') . $path);
        $headers = ['User-Agent: ' . $ua];
        if ($hint !== null) $headers[] = 'Sec-CH-UA-Mobile: ' . $hint;
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => $headers]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL);
        unset($c);
        if (($dump = (string)getenv('SNAPSMACK_PHONESKIN_DUMP')) !== '') {
            @mkdir($dump, 0777, true);
            file_put_contents($dump . '/' . preg_replace('/[^a-z0-9]+/i', '_', $path . '_' . substr(md5($ua . $hint), 0, 6)) . '.html', $body);
        }
        // The skin that drew the page is the one whose own stylesheet it
        // loads. A page may also link other skins' files (none should), so
        // every skin named in a stylesheet link is reported.
        preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*?/skins/([a-z0-9-]+)/[^"\']*\.css#i', $body, $m);
        $skins = array_values(array_unique($m[1]));
        return ['status' => $status, 'final' => '/' . ltrim(substr($final, strlen(rtrim($base, '/'))), '/'), 'skins' => $skins];
    };

    $table = [];
    $skinless = [];
    foreach ($modes as $mode => $config) {
        $set(['site_mode' => $config['site_mode'], 'active_skin' => $config['active_skin']]);
        echo "\n── {$mode} site, desktop skin {$config['active_skin']}, phone skin {$config['phone']} ──\n";
        foreach ($entries as $path => $label) {
            $seen = [];
            foreach ($visitors as $who => [$ua, $hint]) {
                $seen[$who] = $r = $visit($path, $ua, $hint);
                $drawn = $r['skins'] === [] ? '(no skin stylesheet)' : implode('+', $r['skins']);
                $table[$mode][$path][$who] = "{$r['status']} {$drawn}" . ($r['final'] !== $path ? " at {$r['final']}" : '');
            }
            // A page that loads no skin's stylesheet for ANY visitor is not a
            // skin page today; there is no phone skin to check on it. It is
            // listed, never counted as a pass.
            if (array_filter($seen, static fn(array $r): bool => $r['skins'] !== []) === []) {
                $skinless[] = "{$mode} {$path} ({$label}): status " . implode('/', array_column($seen, 'status'));
                continue;
            }
            foreach ($seen as $who => $r) {
                $want = $who === 'phone' ? $config['phone'] : $config['active_skin'];
                // Some pages redirect to their canonical address; what matters
                // is that wherever the visitor lands, the right skin draws it.
                // A route a mode does not offer (albums on an essay site) is a
                // 404 for everyone, drawn in the visitor's skin all the same.
                $check("{$mode}: {$who} opening {$label} [{$path}] gets {$want}",
                    in_array($r['status'], [200, 404], true) && $r['status'] === $seen['desktop']['status']
                    && $r['skins'] === [$want], $table[$mode][$path][$who]);
            }
        }
    }
    echo "\nNOT A SKIN PAGE FOR ANY VISITOR (no skin stylesheet at all; not checked, not passed)\n";
    foreach ($skinless as $line) echo "  {$line}\n";

    // ── the front door when the owner moved the homepage (SS-1090) ───────────
    //
    // index.php has a rule that a phone in the phone skin opens to the post
    // scroll whatever homepage_mode says, keyed on $_snapsmack_mobile_skin. A
    // competing SS-1090 (7bc6100db) stopped setting that variable and kept
    // the rule. Measured: the rule sits below both strict controllers and no
    // installed skin reaches it (every manifest names cms_controller public
    // or smacktalk), so both versions serve the same front door and log no
    // warning. "/" is opened as a phone and as a desktop under each
    // homepage_mode on both content models, and what a visitor sees there is
    // pinned, so a change to which landing either visitor gets is caught.
    $fetch = static function (string $path, string $ua, ?string $hint) use ($base): array {
        $c = curl_init(rtrim($base, '/') . $path);
        $headers = ['User-Agent: ' . $ua];
        if ($hint !== null) $headers[] = 'Sec-CH-UA-Mobile: ' . $hint;
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 6, CURLOPT_HTTPHEADER => $headers]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $final = (string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL);
        unset($c);
        preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*?/skins/([a-z0-9-]+)/[^"\']*\.css#i', $body, $m);
        return ['status' => $status, 'final' => '/' . ltrim(substr($final, strlen(rtrim($base, '/'))), '/'),
            'skins' => array_values(array_unique($m[1])), 'body' => $body];
    };
    if (($dump = (string)getenv('SNAPSMACK_PHONESKIN_DUMP')) !== '') @mkdir($dump, 0777, true);
    // What the front door must show. 'scroll' is the phone skin's own post
    // scroll as drawn under latest_post; 'page' is the fixture page set as
    // the homepage; 'feed' is a landing feed rather than the solo newest
    // photograph a latest_post desktop opens on.
    $marks = [
        'photogram' => '#class="pg-grid h-feed"#',
        'telegram' => '#class="telegram-feed"#',
        'page' => '#Fixture page body\.#',
        'feed' => '#class="[^"]*\bh-feed\b#',
        'solo' => '#class="[^"]*\bsingle-image-page\b#',
    ];
    // MEASURED, NOT PASSED. On 1f3953253 and on 7bc6100db alike (25 Dec
    // 2026): a phone on a photoblog whose homepage is a static page is shown
    // that page, drawn by PHOTOGRAM, not the post scroll -- the strict public
    // controller serves the page before index.php's "phone opens to the
    // scroll" rule, which no installed skin reaches. A SMACKTALK desktop is
    // shown its feed whatever homepage_mode says. Whether either is right is
    // a product decision; both are printed, neither is counted.
    $unasserted = [];
    foreach ($modes as $mode => $config) {
        foreach (['latest_post', 'static_page', 'archive'] as $landing) {
            $set(['site_mode' => $config['site_mode'], 'active_skin' => $config['active_skin'],
                'homepage_mode' => $landing, 'homepage_page_id' => (string)$fixturePageId]);
            foreach (['phone', 'desktop'] as $who) {
                [$ua, $hint] = $visitors[$who];
                $logBefore = is_file("$work/php-errors.log") ? (int)filesize("$work/php-errors.log") : 0;
                $r = $fetch('/', $ua, $hint);
                clearstatcache();
                $logged = is_file("$work/php-errors.log") ? (string)file_get_contents("$work/php-errors.log", false, null, $logBefore) : '';
                if ($dump !== '') file_put_contents("{$dump}/landing-{$mode}-{$landing}-{$who}.html", $r['body']);
                $want = $who === 'phone' ? $config['phone'] : $config['active_skin'];
                $label = "{$mode}, homepage_mode {$landing}: {$who} on /";
                $seen = "{$r['status']} " . implode('+', $r['skins']) . " at {$r['final']}";
                $check("{$label} is drawn by {$want} at /", $r['status'] === 200 && $r['skins'] === [$want] && $r['final'] === '/', $seen);
                // The server runs with display_errors off, as a host does, so
                // a warning would reach its error log rather than the page;
                // both are read.
                preg_match_all('#PHP (?:Warning|Notice|Fatal error|Parse error|Deprecated):[^\n]*#', $logged, $logHits);
                $check("{$label} raises no PHP warning or notice",
                    !preg_match('#<b>(?:Warning|Notice|Deprecated|Fatal error)</b>:|\b(?:Warning|Notice|Deprecated|Fatal error): .{0,200} on line \d+#', $r['body'])
                    && $logHits[0] === [], implode(' | ', array_slice($logHits[0], 0, 3)));
                if ($who === 'phone') {
                    $scroll = (bool)preg_match($marks[$config['phone']], $r['body']);
                    $gotPage = (bool)preg_match($marks['page'], $r['body']);
                    if ($mode === 'photoblog' && $landing === 'static_page') {
                        $unasserted[] = "{$label}: post scroll " . ($scroll ? 'yes' : 'no') . ', static page ' . ($gotPage ? 'yes' : 'no');
                        continue;
                    }
                    $check("{$label} opens to the {$want} post scroll, not the owner's landing", $scroll && !$gotPage, $seen);
                    continue;
                }
                if ($mode === 'smacktalk') {
                    if ($landing !== 'latest_post') {
                        $unasserted[] = "{$label}: static page " . (preg_match($marks['page'], $r['body']) ? 'yes' : 'no')
                            . ', feed ' . (preg_match($marks['feed'], $r['body']) ? 'yes' : 'no');
                    }
                    continue;
                }
                if ($landing === 'static_page') {
                    $check("{$label} gets the static page set as home", (bool)preg_match($marks['page'], $r['body']), $seen);
                } elseif ($landing === 'archive') {
                    $check("{$label} gets the archive feed, not the newest photograph",
                        preg_match($marks['feed'], $r['body']) && !preg_match($marks['solo'], $r['body']) && !preg_match($marks['page'], $r['body']), $seen);
                } else {
                    $check("{$label} gets the newest photograph", preg_match($marks['solo'], $r['body']) && !preg_match($marks['page'], $r['body']), $seen);
                }
            }
        }
    }
    $set(['homepage_mode' => 'latest_post', 'homepage_page_id' => '0']);
    echo "\nMEASURED, NOT PASSED (a product decision, see the note above)\n";
    foreach ($unasserted as $line) echo "  {$line}\n";

    // ── the wall page on a phone, in a browser at 390 px ─────────────────────
    $set(['site_mode' => 'photoblog', 'active_skin' => 'rational-geo']);
    file_put_contents("$work/cases.json", json_encode([
        ['id' => 'wall-phone', 'url' => $base . 'gallery-wall.php', 'width' => 390, 'height' => 844, 'mobile' => true, 'ua' => $visitors['phone'][0]],
        ['id' => 'wall-desktop', 'url' => $base . 'gallery-wall.php', 'width' => 1440, 'height' => 900, 'mobile' => false, 'ua' => $visitors['desktop'][0]],
    ]));
    $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/phone-skin-entry-points-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
    $got = json_decode($raw, true);
    if (!is_array($got) || isset($got['__harness_error'])) {
        $check('the browser harness ran', false, substr($raw, 0, 400));
    } else {
        $phone = $got['wall-phone'] ?? [];
        $check('Chromium 390 px phone: the wall link lands on a PHOTOGRAM page',
            ($phone['skins'] ?? null) === ['photogram'], json_encode($phone));
        $check('Chromium 390 px phone: the page fits the phone (no sideways scroll)',
            isset($phone['scrollWidth']) && $phone['scrollWidth'] <= 390, json_encode($phone));
        $check('Chromium 390 px phone: no wall engine runs on the phone',
            ($phone['wallEngine'] ?? true) === false, json_encode($phone));
        $desk = $got['wall-desktop'] ?? [];
        $check('Chromium 1440 px desktop: the wall page is drawn by the desktop skin',
            ($desk['skins'] ?? null) === ['rational-geo'] && str_contains((string)($desk['url'] ?? ''), 'gallery-wall.php'), json_encode($desk));
        echo "\nBROWSER\n  " . json_encode($phone) . "\n  " . json_encode($desk) . "\n";
    }

    echo "\nWHAT EACH VISITOR GOT (status, skin stylesheet, final address if redirected)\n";
    foreach ($table as $mode => $rows) {
        echo "  {$mode}\n";
        foreach ($rows as $path => $row) {
            echo '    ' . str_pad($path, 42);
            foreach ($row as $who => $cell) echo ' | ' . $who . ': ' . $cell;
            echo "\n";
        }
    }
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_PHONESKIN')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "phone-skin-every-entry-point-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
