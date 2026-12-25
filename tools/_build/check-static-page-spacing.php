<?php
/**
 * SS-1121 and SS-2088. STATIC PAGES, end to end, on every skin.
 *
 * SS-1121: Static Page Appearance saved a width and a gutter that never
 * reached a static page, because only core/meta.php printed them and strict
 * skins never include it. Fixed by c3cebc2a8 (core/static-layout-vars.php,
 * printed by core/skin-presentation.php). The earlier tests for it read the
 * presentation block and laid it over a skin stylesheet in a blank page; no
 * test ever saved the real admin form and opened a real static page.
 *
 * SS-2088: the 28 September 2026 grid-family conversion (8f40cc99a) moved the
 * static page title and hero outside the padded reading column on eight
 * GRAMOFSMACK skins, so the title sat against the menu and the image sat far
 * above the text. Fixed by 429092e42, which restored the pre-conversion
 * nesting. That fix shipped with no regression test.
 *
 * This test does the whole path the AGENTS.md "complete path" rule names:
 *
 *   1. the owner saves Static Page Appearance by submitting the REAL form,
 *      read back from the real page, three times:
 *        S1  600 / 16
 *        S2 1050 / 16   (width alone changed)
 *        S3 1050 / 64   (gutter alone changed)
 *   2. the stored values are read from snap_settings;
 *   3. the admin page is loaded again and must show the saved values;
 *   4. every skin's static pages are served by the real index.php on a real
 *      MariaDB and opened in Chromium (tests/support/static-page-spacing-
 *      harness.cjs) at 1920, 1440 and 1024 (PHOTOGRAM and TELEGRAM, the
 *      phone skins, at 390): one page with a full-width hero, one with a
 *      medium right-aligned hero, one with text only;
 *   5. what the visitor sees is asserted:
 *        every skin    the page opens, title and text are on it, the saved
 *                      page image is shown (two skins held open as known
 *                      faults, see $heroNotRendered), nothing
 *                      spills sideways, the saved gutter reaches <html>, and
 *                      the saved width reaches <html> (RATIONAL GEO keeps its
 *                      own fixed 1040px, PM 13033);
 *        SS-1121       the reading column MOVES when the width or gutter
 *                      alone is changed, on the skins measured to consume
 *                      them in the 14 December 1040D matrix;
 *        SS-2088       on the eight repaired skins and the two that were
 *                      never broken (JIVE TURKEY, SCROLL): the title clears
 *                      the menu, the title lines up with the text, the hero
 *                      sits inside the text column, and the gap from the
 *                      hero to the text is a normal paragraph gap.
 *
 * SNAPSMACK_STATICSP_SOURCE=<dir> builds the site from another source tree
 * (an exported older commit) so the same assertions can be run as a control.
 * Controls run 25 December 2026: built from 429092e42^ the SS-2088 checks
 * FAIL on seven of the eight repaired skins (GAME ON measured the same
 * before and after: its title was already clear of the menu and its hero
 * already in the column); built from c3cebc2a8^ every SS-1121 check FAILS.
 *
 * SNAPSMACK_STATICSP_SKINS=a,b limits the skins while working.
 * SNAPSMACK_STATICSP_DUMP=<file> writes every measurement as JSON.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

// ON DEMAND, not in the release gate (PM, room 20795): about 25 minutes.
// Run it whenever static-page, skin layout or presentation code changes, and
// say in the review that you did:  php tools/_build/check-static-page-spacing.php
$here = dirname(__DIR__, 2);
$root = (string)(getenv('SNAPSMACK_STATICSP_SOURCE') ?: $here);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_STATICSP_REEXEC') !== '1') {
    putenv('SNAPSMACK_STATICSP_REEXEC=1');
    putenv('SNAPSMACK_STATICSP_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_STATICSP_FLAGS'))));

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

// ── what each skin is held to ────────────────────────────────────────────────
// SS-2088: the eight skins 429092e42 repaired, and the two that always had
// the right nesting and serve as comparison controls.
$spacingSkins = ['aurora', 'game-on', 'heuristic', 'instant-camera', 'parade', 'sliders', 'sudden-impact', 'the-grid', 'jive-turkey', 'scroll'];
// SS-1121: where the 14 December 1040D matrix measured a visible effect
// (ticket SS-1121, "independent-control follow-up" and "current-package
// follow-up"). [skin => [page => [widths]]] for width alone and gutter alone.
$all = [1920, 1440, 1024];
$widthMoves = [
    'game-on' => ['about' => $all, 'text' => $all],
    'true-grit' => ['about' => $all, 'text' => $all],
    '50-shades-of-noah-grey' => ['about' => $all, 'text' => $all],
    'impact-printer' => ['text' => $all],
];
$gutterMoves = [
    '50-shades-of-noah-grey' => ['about' => $all, 'text' => $all],
    'impact-printer' => ['about' => $all, 'text' => $all],
    'scroll' => ['about' => [1024], 'text' => [1024]],
];
$phoneSkins = ['photogram', 'telegram'];
// Skins measured on 25 December 2026 (dev 4600315ca) printing NO page image
// on a static page that has one saved. Reported for the skin owner; these
// layouts are not core's to edit. Each entry must keep failing to show the
// image, so the entry is removed the day the skin is repaired.
$heroNotRendered = [
    // Before v0.7.809D (8ac99b6dd, "Route static pages through strict
    // skins") TILEZ static pages were drawn by core page.php, which printed
    // the hero between the title and the text. TILEZ's own page branch has
    // never printed it.
    'tilez' => 'lost in 0.7.809D',
    // ALFRED gained the page image in 0.7.37 (55fe23fee, SS-1745, 2 Dec);
    // COMRADE had been re-forked from ALFRED on 29 Nov (f4a55399c), before it.
    'comrade' => 'never carried over from ALFRED 0.7.37',
];
$pages = ['about' => 'fixture-about', 'medium' => 'fixture-medium', 'text' => 'fixture-text'];

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'staticsp-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;
$seen = [];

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
    $pdo->exec('CREATE DATABASE staticsp CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'staticsp'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE staticsp');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");
    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };
    $stored = static function (string $key) use ($pdo): ?string {
        $q = $pdo->prepare('SELECT setting_val FROM snap_settings WHERE setting_key=?');
        $q->execute([$key]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string)$v;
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
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=staticsp;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");
    // What the site's .htaccess does on a real host. Throwaway copy only.
    file_put_contents("$site/fixture-router.php", "<?php\n\$path = (string)parse_url((string)\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$path !== '/' && is_file(__DIR__ . \$path)) return false;\n"
        . "\$_SERVER['PATH_INFO'] = \$path; \$_SERVER['SCRIPT_NAME'] = '/index.php'; \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';\n"
        . "chdir(__DIR__); require __DIR__ . '/index.php';\n");

    // One published photograph, so every skin has a home page and a menu.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $img = imagecreatetruecolor(1200, 800);
    imagefill($img, 0, 0, imagecolorallocate($img, 60, 90, 140));
    imagejpeg($img, "$site/img_uploads/seed/1.jpg", 80);
    imagejpeg($img, "$site/img_uploads/seed/thumbs/1.jpg", 80);
    $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,user_id) VALUES ('Seed 1','seed-1','carousel','published',9)");
    $post = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height,post_id)"
        . " VALUES ('Seed 1','seed-1','img_uploads/seed/1.jpg','img_uploads/seed/thumbs/1.jpg','img_uploads/seed/thumbs/1.jpg','published',DATE_SUB(NOW(), INTERVAL 1 DAY),1200,800,{$post})");
    $image = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES ({$post},{$image},0,1)");

    // The static pages: the same title on each so the harness can find it.
    $hero = imagecreatetruecolor(1600, 1000);
    imagefill($hero, 0, 0, imagecolorallocate($hero, 150, 110, 70));
    imagejpeg($hero, "$site/img_uploads/seed/hero.jpg", 80);
    $body = '<p>Fixture first paragraph of the page body, long enough to fill the reading column from one side to the other so its width can be measured on every skin.</p>'
        . '<p>Second paragraph with a little more detail, so there is a body below the first.</p>';
    $q = $pdo->prepare('INSERT INTO snap_pages (slug,title,content,image_asset,image_size,image_align,is_active,menu_order) VALUES (?,?,?,?,?,?,1,?)');
    $q->execute(['fixture-about', 'Fixture About Page', $body, 'img_uploads/seed/hero.jpg', 'full', 'center', 1]);
    $q->execute(['fixture-medium', 'Fixture About Page', $body, 'img_uploads/seed/hero.jpg', 'medium', 'right', 2]);
    $q->execute(['fixture-text', 'Fixture About Page', $body, '', 'full', 'center', 3]);

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'STATIC FIXTURE', 'site_mode' => 'photoblog', 'active_skin' => 'rational-geo']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path) use ($base, $work): array {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]);
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return [$status, $body];
    };
    $post = static function (string $path, string $body) use ($base, $work): array {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies",
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']]);
        $out = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        return [$status, $out];
    };
    if (!str_contains($send('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

    /**
     * Read the Static Page Appearance form off the real page and submit it
     * the way a browser does: every field as it stands, with the two sliders
     * moved to the given values. A hand-built POST would only prove what this
     * test chose to send.
     */
    $readForm = static function (string $html): ?array {
        $doc = new DOMDocument();
        @$doc->loadHTML($html);
        foreach ($doc->getElementsByTagName('form') as $f) {
            $fields = [];
            $hasSave = false;
            foreach ($f->getElementsByTagName('*') as $el) {
                $name = $el->getAttribute('name');
                if ($name === '' || $el->hasAttribute('disabled')) continue;
                $tag = strtolower($el->nodeName);
                $type = strtolower($el->getAttribute('type'));
                if ($name === 'save_static_appearance') { $hasSave = true; $fields[] = [$name, $el->getAttribute('value') ?: '1']; continue; }
                if ($tag === 'input') {
                    if (in_array($type, ['checkbox', 'radio'], true)) {
                        if ($el->hasAttribute('checked')) $fields[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : 'on'];
                    } elseif (!in_array($type, ['file', 'image', 'reset', 'submit', 'button'], true)) {
                        $fields[] = [$name, $el->getAttribute('value')];
                    }
                } elseif ($tag === 'select') {
                    $chosen = null; $first = null;
                    foreach ($el->getElementsByTagName('option') as $o) {
                        $v = $o->hasAttribute('value') ? $o->getAttribute('value') : $o->textContent;
                        if ($first === null) $first = $v;
                        if ($o->hasAttribute('selected')) $chosen = $v;
                    }
                    if (($chosen ?? $first) !== null) $fields[] = [$name, (string)($chosen ?? $first)];
                } elseif ($tag === 'textarea') {
                    $fields[] = [$name, $el->textContent];
                }
            }
            if ($hasSave) return $fields;
        }
        return null;
    };
    $sliderValue = static function (string $html, string $key): ?string {
        if (!preg_match('/<input[^>]*name="settings\[' . preg_quote($key, '/') . '\]"[^>]*>/', $html, $m)) return null;
        return preg_match('/\svalue="([^"]*)"/', $m[0], $v) ? $v[1] : null;
    };

    $skins = array_values(array_filter(array_map('basename', glob("$root/skins/*", GLOB_ONLYDIR)),
        static fn(string $s): bool => is_file("$root/skins/$s/manifest.json")));
    if (($only = trim((string)getenv('SNAPSMACK_STATICSP_SKINS'))) !== '') $skins = array_values(array_intersect($skins, explode(',', $only)));
    $widthsFor = static fn(string $skin): array => in_array($skin, $phoneSkins, true) ? [390] : $all;

    $states = ['S1' => [600, 16], 'S2' => [1050, 16], 'S3' => [1050, 64]];
    foreach ($states as $state => [$width, $gutter]) {
        echo "\n── {$state}: width {$width}, gutter {$gutter} ──\n";
        // 1. the owner saves the real form. Width and gutter are site-wide.
        $set(['active_skin' => 'rational-geo']);
        [$status, $html] = $send('smack-appearance-static.php');
        $fields = $status === 200 ? $readForm($html) : null;
        $check("{$state}: Static Page Appearance offers its form", is_array($fields), "status {$status}");
        if (!is_array($fields)) continue;
        $moved = 0;
        foreach ($fields as $i => [$name, $value]) {
            if ($name === 'settings[static_content_width]') { $fields[$i][1] = (string)$width; $moved++; }
            if ($name === 'settings[static_content_gutter]') { $fields[$i][1] = (string)$gutter; $moved++; }
        }
        $check("{$state}: the form carries both sliders", $moved === 2, "found {$moved}");
        $encoded = implode('&', array_map(static fn(array $f): string => rawurlencode($f[0]) . '=' . rawurlencode($f[1]), $fields));
        [$status] = $post('smack-appearance-static.php', $encoded);
        $check("{$state}: the save is accepted", in_array($status, [200, 302, 303], true), "status {$status}");
        // 2. what was stored.
        $check("{$state}: snap_settings holds static_content_width = {$width}", $stored('static_content_width') === (string)$width, (string)$stored('static_content_width'));
        $check("{$state}: snap_settings holds static_content_gutter = {$gutter}", $stored('static_content_gutter') === (string)$gutter, (string)$stored('static_content_gutter'));
        // 3. a fresh load of the admin page.
        [, $again] = $send('smack-appearance-static.php');
        $check("{$state}: the reloaded admin page shows width {$width}", $sliderValue($again, 'static_content_width') === (string)$width, (string)$sliderValue($again, 'static_content_width'));
        $check("{$state}: the reloaded admin page shows gutter {$gutter}", $sliderValue($again, 'static_content_gutter') === (string)$gutter, (string)$sliderValue($again, 'static_content_gutter'));

        // 4. every skin's static pages, in a browser, one skin active at a time.
        foreach ($skins as $skin) {
            $set(['active_skin' => $skin]);
            $cases = [];
            foreach ($pages as $page => $slug) {
                // The medium hero is a SS-2088 case; it does not depend on the state.
                if ($page === 'medium' && $state !== 'S3') continue;
                foreach ($widthsFor($skin) as $w) $cases[] = ['id' => "$state|$skin|$page|$w", 'url' => $base . $slug, 'width' => $w];
            }
            file_put_contents("$work/cases.json", json_encode($cases));
            $raw = (string)shell_exec('node ' . escapeshellarg("$here/tests/support/static-page-spacing-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
            $got = json_decode($raw, true);
            if (!is_array($got) || isset($got['__harness_error'])) { $check("{$state}: {$skin}: the browser harness ran", false, substr($raw, 0, 300)); continue; }
            $seen += $got;
        }
    }

    // 5. what each visitor saw.
    $table = [];
    $mark = static function (string $skin, string $col, bool $ok) use (&$table): void {
        $was = $table[$skin][$col] ?? 'PASS';
        $table[$skin][$col] = ($was === 'PASS' && $ok) ? 'PASS' : 'FAIL';
    };
    $j = static fn($v): string => (string)json_encode($v);
    foreach ($skins as $skin) {
        foreach ($states as $state => [$width, $gutter]) {
            foreach ($pages as $page => $slug) {
                if ($page === 'medium' && $state !== 'S3') continue;
                foreach ($widthsFor($skin) as $w) {
                    $r = $seen["$state|$skin|$page|$w"] ?? ['error' => 'not measured'];
                    $ok = ($r['status'] ?? 0) === 200 && !empty($r['title']) && !empty($r['para']) && ($r['overflow'] ?? 99) <= 1;
                    $check("{$state}: {$skin} {$page} @{$w}: opens with title and text and no sideways spill", $ok, $j($r));
                    $mark($skin, 'opens', $ok);
                    if ($page !== 'text') {
                        if (isset($heroNotRendered[$skin])) {
                            // A KNOWN fault, held open, not passed: this check
                            // fails the day the skin starts showing the image,
                            // so the entry above is removed rather than forgotten.
                            $ok = empty($r['hero']) && (int)($r['heroCount'] ?? 0) === 0;
                            $check("{$state}: {$skin} {$page} @{$w}: KNOWN FAULT still present, the saved page image is not printed ({$heroNotRendered[$skin]})", $ok, $j($r));
                            $table[$skin]['hero shown'] = 'FAIL (known)';
                        } else {
                            $ok = !empty($r['hero']) && !empty($r['heroLoaded']);
                            $check("{$state}: {$skin} {$page} @{$w}: the saved page image is shown", $ok, $j($r));
                            $mark($skin, 'hero shown', $ok);
                        }
                    }
                    $wantW = $skin === 'rational-geo' ? '1040px' : "{$width}px";
                    $ok = ($r['rootW'] ?? '') === $wantW && ($r['rootG'] ?? '') === "{$gutter}px";
                    $check("{$state}: {$skin} {$page} @{$w}: <html> carries width {$wantW} and gutter {$gutter}px", $ok, ($r['rootW'] ?? '?') . ' / ' . ($r['rootG'] ?? '?'));
                    $mark($skin, 'SS-1121 delivered', $ok);
                }
            }
        }

        // SS-1121: the visible effect where the skin consumes the values.
        foreach (['width' => [$widthMoves, 'S1', 'S2'], 'gutter' => [$gutterMoves, 'S2', 'S3']] as $what => [$list, $from, $to]) {
            foreach (($list[$skin] ?? []) as $page => $widths) {
                foreach ($widths as $w) {
                    $a = $seen["$from|$skin|$page|$w"]['para'] ?? null;
                    $b = $seen["$to|$skin|$page|$w"]['para'] ?? null;
                    $ok = $a && $b && (abs($a['width'] - $b['width']) >= 8 || abs($a['left'] - $b['left']) >= 8);
                    $check("SS-1121: {$skin} {$page} @{$w}: changing the {$what} alone moves the reading column", $ok, $j([$from => $a, $to => $b]));
                    $mark($skin, "SS-1121 {$what} visible", $ok);
                }
            }
        }

        // SS-2088: spacing around the title and the hero.
        if (in_array($skin, $spacingSkins, true)) {
            foreach (['about', 'medium', 'text'] as $page) {
                foreach ($widthsFor($skin) as $w) {
                    $r = $seen["S3|$skin|$page|$w"] ?? [];
                    $t = $r['title'] ?? null; $para = $r['para'] ?? null; $hero = $r['hero'] ?? null; $nav = $r['nav'] ?? null;
                    if (!$t || !$para) { $mark($skin, 'SS-2088 spacing', false); continue; }
                    $navGap = $nav ? $t['top'] - $nav['bottom'] : null;
                    $ok = $navGap !== null && $navGap >= 16;
                    $check("SS-2088: {$skin} {$page} @{$w}: the title clears the menu by at least 16px", $ok, 'gap ' . var_export($navGap, true) . ' ' . $j(['nav' => $nav, 'title' => $t]));
                    $mark($skin, 'SS-2088 spacing', $ok);
                    $ok = abs($t['box']['left'] - $para['left']) <= 2;
                    $check("SS-2088: {$skin} {$page} @{$w}: the title lines up with the text", $ok, "title box left {$t['box']['left']}, text left {$para['left']}");
                    $mark($skin, 'SS-2088 spacing', $ok);
                    if ($page === 'text') continue;
                    $ok = $hero && $hero['left'] >= $para['left'] - 2 && $hero['right'] <= $para['right'] + 2
                        && ($page !== 'about' || abs($hero['width'] - $para['width']) <= 2 || $skin === 'game-on');
                    $check("SS-2088: {$skin} {$page} @{$w}: the hero sits inside the text column", $ok, $j(['hero' => $hero, 'text' => $para]));
                    $mark($skin, 'SS-2088 spacing', $ok);
                    $gap = $hero ? $para['top'] - $hero['bottom'] : null;
                    $ok = $gap !== null && $gap >= 8 && $gap <= 48;
                    $check("SS-2088: {$skin} {$page} @{$w}: the hero sits 8 to 48px above the text", $ok, 'gap ' . var_export($gap, true));
                    $mark($skin, 'SS-2088 spacing', $ok);
                }
            }
        }
    }

    echo "\nPER SKIN\n";
    $cols = ['opens', 'hero shown', 'SS-1121 delivered', 'SS-1121 width visible', 'SS-1121 gutter visible', 'SS-2088 spacing'];
    echo '  ' . str_pad('skin', 24) . implode('', array_map(static fn(string $c): string => str_pad($c, 23), $cols)) . "\n";
    foreach ($skins as $skin) {
        echo '  ' . str_pad($skin, 24);
        foreach ($cols as $c) echo str_pad($table[$skin][$c] ?? '-', 23);
        echo "\n";
    }
    echo "  ('-' = this skin is not held to that column: it does not consume the control, or is not one of the SS-2088 skins)\n";
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (($dump = (string)getenv('SNAPSMACK_STATICSP_DUMP')) !== '') file_put_contents($dump, json_encode($seen, JSON_PRETTY_PRINT));
    if (getenv('SNAPSMACK_KEEP_STATICSP')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "static-page-spacing-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
