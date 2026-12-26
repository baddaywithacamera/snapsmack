<?php
/**
 * SS-2152. Pages drawn by the standalone renderer get the frame-token
 * stylesheet, the share card and the scroll-time beacon index.php gives.
 *
 * collections.php, collection.php, privacy-policy.php and /board draw the skin
 * through core's snapsmack_render_standalone_route(). Measured 25 Dec 2026 on
 * AURORA (SS-2144) it left out three things index.php's strict path adds:
 *   1. ss-frame-tokens.css on the nine grid-family skins: index.php added it
 *      from a skin list that lived inline in index.php;
 *   2. the og: and twitter: share tags: index.php hands the view a
 *      share_card and draws through snapsmack_render_strict_skin_template(),
 *      which writes them into the head; the standalone renderer did neither;
 *   3. the scroll-time beacon: it is printed by the page and needs the
 *      visit's hit id, and the standalone renderer counted the visit only
 *      AFTER the page was drawn.
 *
 * This builds a real site (real MariaDB, the real entry files under php -S
 * with the SS-2144 router) and, on AURORA (grid family) and RATIONAL GEO,
 * (albums.php is not covered: its hand-off is withdrawn from SS-2144.)
 * Opens each page as a desktop visitor beside index.php's own pages on the
 * same skin: the owner's static page /fixture-page and /albums. Each must:
 *   - link ss-frame-tokens.css exactly as often as /fixture-page does on that skin;
 *   - carry one og:title, one og:url and one twitter:card; og:url is this
 *     page's address, og:title is this page's title (the Collections list has
 *     none of its own, so the site's, as index.php gives /albums);
 *   - carry the beacon as often as index.php does for the same page type
 *     (an archive list: as /albums; a static page: as /fixture-page), and
 *     when it does, for the hit this visit wrote;
 *   - add exactly one row to snap_stats, under the page type it had before.
 * Chromium opens the AURORA pages at 1440 and checks the frame stylesheet
 * delivered its rules and sets the frame properties on a tokened element.
 *
 * Then AURORA's template in the scratch copy is made to throw after the
 * renderer has accepted the view and counted the visit. privacy-policy.php
 * and /board must still answer 200 with their own fallback page and add
 * exactly ONE snap_stats row each: the renderer's, under its page type.
 * Before the fix each fallback counted the visit a second time (Codex,
 * SS-2152 review).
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
if ($needs && getenv('SNAPSMACK_SS2152_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2152_REEXEC=1');
    putenv('SNAPSMACK_SS2152_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2152_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2152-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;
$desktop = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
$siteName = 'SS2152 FIXTURE';
$tagline = 'Fixture tagline';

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
    $pdo->exec('CREATE DATABASE ss2152 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2152'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2152');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    // ── the site itself, a copy, with the SS-2144 test's router ─────────────
    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (array_merge(glob("$root/*.php"), glob("$root/*.js")) as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2152;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // What core/htaccess-template does for the addresses this test opens.
    file_put_contents("$site/fixture-router.php", <<<'ROUTER'
<?php
$path = (string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
chdir(__DIR__);
$file = 'index.php';
if ($path === '/collections') $file = 'collections.php';
elseif (preg_match('#^/(board|challenge-feed)/?$#', $path)) $file = 'photochallenge-board.php';
elseif (preg_match('#^/([a-zA-Z0-9_-]+)/?$#', $path, $m)) $_GET['name'] = $m[1];
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/' . $file;
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/' . $file;
require __DIR__ . '/' . $file;
return true;
ROUTER);

    // Three published photographs in one album and one published collection,
    // and the owner's own static page.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $pdo->exec("INSERT INTO snap_albums (id,album_name,album_slug) VALUES (1,'Fixture Album','fixture-album')");
    $pdo->exec("INSERT INTO snap_collections (id,title,slug,published) VALUES (1,'Fixture Collection','fixture-collection',1)");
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
        $pdo->exec("INSERT INTO snap_collection_items (collection_id,item_type,item_id,sort_order) VALUES (1,'image',{$image},{$n})");
    }
    $pdo->exec("INSERT INTO snap_pages (slug,title,content,is_active) VALUES ('fixture-page','Fixture Page','<p>Fixture page body.</p>',1)");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}";
    $set(['site_url' => $base . '/', 'site_name' => $siteName, 'site_tagline' => $tagline, 'archive_layout' => 'thumbs',
        'privacy_policy_enabled' => '1', 'privacy_policy_title' => 'Privacy Policy',
        'privacy_policy_content' => '<p>SS2152 fixture privacy policy text.</p>',
        'photochallenge_enabled' => '1', 'photochallenge_feed_enabled' => '1',
        'homepage_mode' => 'latest_post', 'page_cache_enabled' => '0', 'stats_enabled' => '1',
        'site_mode' => 'photoblog']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $lastHit = static fn(): array => (array)($pdo->query('SELECT id,page_type,page_slug FROM snap_stats ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: []);
    $hitCount = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM snap_stats')->fetchColumn();

    /** Open an address as a desktop visitor and read what index.php's head work left on it. */
    $visit = static function (string $path) use ($base, $desktop, $hitCount, $lastHit): array {
        $before = $hitCount();
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => ['User-Agent: ' . $desktop]]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        if (($dump = (string)getenv('SNAPSMACK_SS2152_DUMP')) !== '') {
            @mkdir($dump, 0777, true);
            file_put_contents($dump . '/' . preg_replace('/[^a-z0-9]+/i', '_', $GLOBALS['ss2152_tag'] . $path) . '.html', $body);
        }
        $meta = static function (string $attr, string $name) use ($body): array {
            preg_match_all('#<meta\s+' . $attr . '="' . preg_quote($name, '#') . '"\s+content="([^"]*)"#i', $body, $m);
            return array_map(static fn(string $v): string => html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $m[1]);
        };
        preg_match_all('#<script\b[^>]*\bid="ss-scrolltime"[^>]*\bdata-hit="(\d+)"#i', $body, $beacon);
        preg_match('#<title>([^<]*)</title>#i', $body, $title);
        preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*?/skins/([a-z0-9-]+)/[^"\']*\.css#i', $body, $skins);
        return [
            'status' => $status,
            'skins' => array_values(array_unique($skins[1])),
            'frame_links' => preg_match_all('#<link\b[^>]*\bhref=["\'][^"\']*assets/css/ss-frame-tokens\.css#i', $body),
            'og_title' => $meta('property', 'og:title'),
            'og_url' => $meta('property', 'og:url'),
            'twitter_card' => $meta('name', 'twitter:card'),
            'beacons' => array_map('intval', $beacon[1]),
            'title' => html_entity_decode($title[1] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            'hits_added' => $hitCount() - $before,
            'hit' => $lastHit(),
        ];
    };

    // The four pages the standalone renderer draws, and for each what index.php
    // draws for the same kind of page on the same skin: an archive list is
    // compared with /albums, a static page with /fixture-page.
    $pages = [
        '/collections' => ['label' => 'collections.php', 'like' => '/albums', 'hit_type' => 'archive',
            'og_title' => "{$siteName} | {$tagline}"],
        // One collection: the archive grid under the collection's own name (SS-2018).
        '/collection.php?slug=fixture-collection' => ['label' => 'collection.php', 'like' => '/fixture-page', 'hit_type' => 'page',
            'og_title' => "Fixture Collection | {$siteName}"],
        '/privacy-policy.php' => ['label' => 'privacy-policy.php', 'like' => '/fixture-page', 'hit_type' => 'privacy-policy',
            'og_title' => "Privacy Policy | {$siteName}"],
        '/board' => ['label' => '/board', 'like' => '/fixture-page', 'hit_type' => 'page', 'og_title' => "The Board | {$siteName}"],
    ];
    $table = [];
    foreach (['aurora', 'rational-geo'] as $skin) {
        $set(['active_skin' => $skin]);
        $GLOBALS['ss2152_tag'] = $skin . '-';
        echo "\n── {$skin} ──\n";
        $ref = [];
        foreach (['/fixture-page', '/albums'] as $path) {
            $ref[$path] = $visit($path);
            $r = $ref[$path];
            $check("{$skin}: index.php {$path} is drawn by {$skin} and has one og:title, og:url, twitter:card",
                $r['status'] === 200 && $r['skins'] === [$skin] && count($r['og_title']) === 1
                && $r['og_url'] === [$base . $path] && count($r['twitter_card']) === 1, json_encode($r));
        }
        // Without these the comparisons below could pass by both sides having nothing.
        $check("{$skin}: index.php /fixture-page links ss-frame-tokens.css " . ($skin === 'aurora' ? 'once (grid family)' : 'not at all'),
            $ref['/fixture-page']['frame_links'] === ($skin === 'aurora' ? 1 : 0), (string)$ref['/fixture-page']['frame_links']);
        $check("{$skin}: index.php /albums carries the beacon once, for the hit it wrote",
            count($ref['/albums']['beacons']) === 1 && $ref['/albums']['beacons'][0] === (int)($ref['/albums']['hit']['id'] ?? -1),
            json_encode([$ref['/albums']['beacons'], $ref['/albums']['hit']]));
        $check("{$skin}: index.php /fixture-page carries no beacon (a static page on a photoblog is not tracked)",
            $ref['/fixture-page']['beacons'] === [], json_encode($ref['/fixture-page']['beacons']));

        foreach ($pages as $path => $page) {
            $r = $visit($path);
            $like = $ref[$page['like']];
            $table[$skin][$path] = $r;
            $label = "{$skin}: {$page['label']}";
            $check("{$label} ends at 200 drawn by {$skin}", $r['status'] === 200 && $r['skins'] === [$skin],
                $r['status'] . ' ' . implode('+', $r['skins']));
            $check("{$label} links ss-frame-tokens.css as index.php's /fixture-page does ({$ref['/fixture-page']['frame_links']})",
                $r['frame_links'] === $ref['/fixture-page']['frame_links'], (string)$r['frame_links']);
            $wantTitle = $page['og_title'];
            $check("{$label} has one og:title, \"{$wantTitle}\"", $r['og_title'] === [$wantTitle], json_encode($r['og_title']));
            $check("{$label} has one og:url, its own address", $r['og_url'] === [$base . $path], json_encode($r['og_url']));
            $check("{$label} has one twitter:card", count($r['twitter_card']) === 1 && $r['twitter_card'] === $like['twitter_card'],
                json_encode($r['twitter_card']) . ' vs ' . json_encode($like['twitter_card']));
            $check("{$label} counts the visit once, as '{$page['hit_type']}'",
                $r['hits_added'] === 1 && ($r['hit']['page_type'] ?? '') === $page['hit_type'],
                $r['hits_added'] . ' ' . json_encode($r['hit']));
            $wantBeacons = count($like['beacons']);
            $check("{$label} carries the beacon {$wantBeacons} time(s), as index.php's {$page['like']} does"
                . ($wantBeacons ? ', for this visit\'s hit' : ''),
                count($r['beacons']) === $wantBeacons
                && ($wantBeacons === 0 || $r['beacons'][0] === (int)($r['hit']['id'] ?? -1)),
                json_encode([$r['beacons'], $r['hit']]));
        }
    }

    // ── AURORA in Chromium at 1440 ───────────────────────────────────────────
    $set(['active_skin' => 'aurora']);
    $cases = [];
    foreach (['/fixture-page', '/collections', '/collection.php?slug=fixture-collection', '/privacy-policy.php', '/board'] as $path) {
        $cases[] = ['id' => 'aurora-' . trim(preg_replace('/[^a-z0-9]+/i', '-', $path), '-'), 'url' => $base . $path,
            'width' => 1440, 'height' => 900, 'mobile' => false, 'ua' => $desktop, 'frameProbe' => true];
    }
    file_put_contents("$work/cases.json", json_encode(['shots' => (string)getenv('SNAPSMACK_SS2152_SHOTS'), 'cases' => $cases]));
    $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/legacy-pages-draw-the-skin-harness.cjs") . ' '
        . escapeshellarg("$work/cases.json") . ' 2>&1');
    $got = json_decode($raw, true);
    $framedTiles = [];
    if (!is_array($got) || isset($got['__harness_error'])) {
        $check('aurora: the browser harness ran', false, substr($raw, 0, 400));
    } else {
        foreach ($cases as $c) {
            $b = $got[$c['id']] ?? [];
            $f = $b['frame'] ?? [];
            $framedTiles[] = "{$c['url']}: " . (int)($f['framedTiles'] ?? -1) . ' framed tile(s)';
            $check("Chromium 1440 aurora {$c['url']}: the frame-token stylesheet delivers its rules and sets the frame"
                . ' properties (size 80%, border 4px, shadow step 2) on a tokened element',
                ($b['status'] ?? 0) === 200 && ($b['errors'] ?? ['x']) === [] && ($b['skinRules']['aurora'] ?? 0) > 0
                && ($f['sheets'] ?? 0) === 1 && ($f['sheetRules'] ?? 0) > 200
                && ($f['probe']['size'] ?? '') === '80%' && ($f['probe']['border'] ?? '') === '4px'
                && ($f['probe']['shadow'] ?? '') === '6px 6px 18px rgba(0,0,0,.40)',
                json_encode($b));
        }
    }

    echo "\nWHAT EACH PAGE CARRIED (frame-token links, og:title, beacons, hit type)\n";
    foreach ($table as $skin => $rows) {
        foreach ($rows as $path => $r) {
            echo "  {$skin} " . str_pad($path, 40) . " frame={$r['frame_links']} og:title=" . json_encode($r['og_title'])
                . ' beacons=' . count($r['beacons']) . ' hit=' . ($r['hit']['page_type'] ?? '?') . "\n";
        }
    }
    echo "\nFRAMED TILES DRAWN ON EACH AURORA PAGE (reported: these pages draw cover cards, not framed photographs)\n";
    foreach ($framedTiles as $line) echo "  {$line}\n";
    // ── AURORA's template throws after the view is accepted ──────────────────
    // Only the scratch copy is edited; the repository's skin is untouched.
    $layoutFile = "$site/skins/aurora/layout.php";
    $layoutGood = (string)file_get_contents($layoutFile);
    $bodyAt = strpos($layoutGood, '<body class="aurora-v2');
    $lineEnd = $bodyAt === false ? false : strpos($layoutGood, "\n", $bodyAt);
    $check('aurora: the scratch layout has the <body> line the forced failure goes after', $lineEnd !== false);
    if ($lineEnd !== false) {
        $logBefore = strlen((string)@file_get_contents("$work/web.log"));
        file_put_contents($layoutFile, substr($layoutGood, 0, $lineEnd + 1)
            . "<?php throw new RuntimeException('SS2152 forced template failure'); ?>\n" . substr($layoutGood, $lineEnd + 1));
        try {
            $GLOBALS['ss2152_tag'] = 'aurora-throw-';
            foreach (['/privacy-policy.php' => ['privacy-policy', null], '/board' => ['page', 'board']] as $path => [$type, $slug]) {
                $before = $hitCount();
                $c = curl_init($base . $path);
                curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
                    CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => ['User-Agent: ' . $desktop]]);
                $body = (string)curl_exec($c);
                $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
                unset($c);
                $added = $hitCount() - $before;
                $hit = $lastHit();
                $check("aurora, template throws: {$path} answers 200 with its own fallback page, not the skin's",
                    $status === 200 && str_contains($body, 'static-transmission') && !str_contains($body, 'aurora-v2'),
                    $status . ' ' . substr(strip_tags($body), 0, 160));
                $check("aurora, template throws: {$path} adds exactly one snap_stats row, the renderer's ('{$type}'"
                    . ($slug !== null ? ", '{$slug}'" : '') . ')',
                    $added === 1 && ($hit['page_type'] ?? '') === $type && ($hit['page_slug'] ?? null) === $slug,
                    $added . ' ' . json_encode($hit));
            }
            $thrown = substr((string)@file_get_contents("$work/web.log"), $logBefore);
            $check('aurora, template throws: the renderer logged the forced failure (the fallback really ran)',
                substr_count($thrown, 'SS2152 forced template failure') === 2, substr($thrown, 0, 600));
        } finally {
            file_put_contents($layoutFile, $layoutGood);
        }
    }

    $log = (string)@file_get_contents("$work/web.log");
    $check('the web server logged no PHP fatal error or warning', !preg_match('/PHP (Fatal|Parse) error|PHP Warning/', $log),
        substr((string)preg_replace('/^(?!.*PHP (Fatal|Parse) error|.*PHP Warning).*$\R?/m', '', $log), 0, 600));
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_SS2152')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "standalone-renderer-head-parity-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
