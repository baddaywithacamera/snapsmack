<?php
/**
 * SS-1911. CALENDAR STARTS OPEN, end to end, on every skin.
 *
 * The two earlier SS-1911 tests read source and drove the resolver directly.
 * Neither ever saved the setting through Archive Appearance or opened an
 * archive in a browser, and the fault reached a real install twice (Codex
 * 16720 found the second half after the first fix "passed"). This test does
 * the whole path the AGENTS.md "complete path" rule names:
 *
 *   1. the owner saves Archive Appearance by submitting the REAL form, read
 *      back from the real page, with the two calendar boxes ticked;
 *   2. the stored value is read from snap_settings;
 *   3. the admin page is loaded again and must show the box still ticked;
 *   4. every skin's /archive is served by the real index.php on a real
 *      MariaDB, and opened in Chromium (tests/support/calendar-starts-open-
 *      harness.cjs) with no calendar cookie, with "open" and with "closed";
 *   5. what the visitor sees is asserted: the panel inside the window or not;
 *   6. with the site's page cache switched ON, visitors with "open", "closed"
 *      and no cookie arrive in turn, in two orders, and each must be served
 *      their own starting state -- in the HTML on every skin that passed, and
 *      in Chromium on SLICKR and CHAPLIN -- never the cached copy another
 *      visitor's cookie drew; and the home page and a photo page, which
 *      print no calendar state, must still be a cache HIT for a visitor
 *      carrying the cookie, byte for byte the copy everyone else gets;
 *   7. SS-2141: the same for the archive's T/M layout and its
 *      smack_archive_layout cookie -- "masonry", "thumbs" and none in two
 *      orders, with the calendar off and on and under each owner DEFAULT
 *      LAYOUT, on every skin whose archive offers both grids, in the HTML and
 *      in Chromium on CHAPLIN (which grid is on screen); and the home and
 *      photo pages still a HIT for a visitor carrying the layout cookie.
 *
 * Then the owner un-ticks STARTS OPEN and it is all done again: a first-time
 * visitor must now get a closed panel, and an "open" cookie must still open it.
 *
 * Every skin whose archive shows the C button is held to this. A skin that
 * does not show it is reported, with the reason the server gave, and is never
 * counted as a pass. A skin that shows the button but loads no calendar engine
 * is a FAIL: the button would do nothing.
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
if ($needs && getenv('SNAPSMACK_CALOPEN_REEXEC') !== '1') {
    putenv('SNAPSMACK_CALOPEN_REEXEC=1');
    putenv('SNAPSMACK_CALOPEN_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_CALOPEN_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'calopen-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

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
    $pdo->exec('CREATE DATABASE calopen CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'calopen'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE calopen');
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
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=calopen;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");
    // What the site's .htaccess does on a real host: an address that is not a
    // file goes to index.php as its path. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-router.php", "<?php\n\$path = (string)parse_url((string)\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$path !== '/' && is_file(__DIR__ . \$path)) return false;\n"
        . "\$_SERVER['PATH_INFO'] = \$path; \$_SERVER['SCRIPT_NAME'] = '/index.php'; \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';\n"
        . "chdir(__DIR__); require __DIR__ . '/index.php';\n");

    // Three published photographs, so the archive has something to show.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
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
    }

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'CALENDAR FIXTURE', 'site_mode' => 'photoblog', 'active_skin' => 'chaplin', 'archive_layout' => 'thumbs']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path, ?array $fields = null) use ($base, $work): array {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($fields !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c); // writes the cookie jar
        return [$status, $body];
    };
    if (!str_contains($send('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

    /**
     * Read the Archive Appearance form off the real page and submit it the
     * way a browser does: every field as it stands, with the named boxes
     * ticked or un-ticked. A hand-built POST would only prove what this test
     * chose to send.
     */
    $saveArchiveAppearance = static function (array $boxes) use ($send): array {
        [$status, $html] = $send('smack-appearance-archive.php');
        if ($status !== 200) return [false, "the admin page answered {$status}"];
        $doc = new DOMDocument();
        @$doc->loadHTML($html);
        $form = null;
        foreach ($doc->getElementsByTagName('form') as $f) {
            foreach ($f->getElementsByTagName('*') as $el) {
                if ($el->getAttribute('name') === 'save_archive_appearance') { $form = $f; break 2; }
            }
        }
        if (!$form) return [false, 'no form with save_archive_appearance on the page'];
        $fields = [];
        $add = static function (string $name, string $value) use (&$fields): void { $fields[] = [$name, $value]; };
        foreach ($form->getElementsByTagName('*') as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $el->hasAttribute('disabled')) continue;
            $tag = strtolower($el->nodeName);
            $type = strtolower($el->getAttribute('type'));
            if ($tag === 'input') {
                if (in_array($type, ['checkbox', 'radio'], true)) {
                    $key = preg_match('/^settings\[([^\]]+)\]$/', $name, $m) ? $m[1] : '';
                    $on = array_key_exists($key, $boxes) ? $boxes[$key] : $el->hasAttribute('checked');
                    if ($on) $add($name, $el->hasAttribute('value') ? $el->getAttribute('value') : 'on');
                } elseif (!in_array($type, ['file', 'image', 'reset'], true)) {
                    if ($type === 'submit' && $name !== 'save_archive_appearance') continue;
                    $add($name, $el->getAttribute('value'));
                }
            } elseif ($tag === 'select') {
                $chosen = null; $first = null;
                foreach ($el->getElementsByTagName('option') as $o) {
                    $v = $o->hasAttribute('value') ? $o->getAttribute('value') : $o->textContent;
                    if ($first === null) $first = $v;
                    if ($o->hasAttribute('selected')) $chosen = $v;
                }
                if (($chosen ?? $first) !== null) $add($name, (string)($chosen ?? $first));
            } elseif ($tag === 'textarea') {
                $add($name, $el->textContent);
            } elseif ($tag === 'button' && $name === 'save_archive_appearance') {
                $add($name, $el->getAttribute('value') ?: '1');
            }
        }
        // Built by hand: http_build_query cannot carry a repeated name.
        return [true, implode('&', array_map(static fn(array $f): string => rawurlencode($f[0]) . '=' . rawurlencode($f[1]), $fields))];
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
    $boxTicked = static function (string $html, string $key): ?bool {
        if (!preg_match('/<input[^>]*name="settings\[' . preg_quote($key, '/') . '\]"[^>]*>/', $html, $m)) return null;
        return (bool)preg_match('/\schecked(\s|>|=|\/)/', $m[0]);
    };

    $skins = array_values(array_filter(array_map('basename', glob("$root/skins/*", GLOB_ONLYDIR)),
        static fn(string $s): bool => is_file("$root/skins/$s/manifest.json")));
    // For a quicker look at a few skins while working; the suite runs them all.
    if (($only = trim((string)getenv('SNAPSMACK_CALOPEN_SKINS'))) !== '') $skins = array_values(array_intersect($skins, explode(',', $only)));
    $table = [];

    foreach ([true, false] as $startsOpen) {
        $label = $startsOpen ? 'STARTS OPEN on' : 'STARTS OPEN off';
        echo "\n── {$label} ──\n";
        // 1. the owner saves the real form. The two calendar switches are
        // site-wide (core/skin-settings.php lists them as global-only), so
        // one save covers every skin. It is made while RATIONAL GEO is
        // active because that skin puts no skin options on this page: with
        // CHAPLIN active the form also carries CHAPLIN's archive gaps, and
        // those are refused -- correctly -- on a copy whose skins have no
        // signed-install record, which would stop the whole save.
        $set(['active_skin' => 'rational-geo']);
        [$ok, $body] = $saveArchiveAppearance(['archive_calendar_enabled' => true, 'archive_calendar_default_open' => $startsOpen]);
        $check("{$label}: Archive Appearance offers its form", $ok, $ok ? '' : $body);
        if (!$ok) continue;
        [$status] = $post('smack-appearance-archive.php', $body);
        $check("{$label}: the save is accepted", in_array($status, [200, 302, 303], true), "status {$status}");
        // 2. what was stored.
        $check("{$label}: snap_settings holds archive_calendar_enabled = 1", $stored('archive_calendar_enabled') === '1', (string)$stored('archive_calendar_enabled'));
        $check("{$label}: snap_settings holds archive_calendar_default_open = " . ($startsOpen ? '1' : '0'),
            $stored('archive_calendar_default_open') === ($startsOpen ? '1' : '0'), (string)$stored('archive_calendar_default_open'));
        // 3. a fresh load of the admin page.
        [, $again] = $send('smack-appearance-archive.php');
        $check("{$label}: the reloaded admin page shows STARTS OPEN " . ($startsOpen ? 'ticked' : 'un-ticked'),
            $boxTicked($again, 'archive_calendar_default_open') === $startsOpen, var_export($boxTicked($again, 'archive_calendar_default_open'), true));

        // 4. every skin's archive, in a browser.
        $cases = [];
        foreach ($skins as $skin) {
            foreach (['', 'open', 'closed'] as $cookie) {
                // The visitor with no cookie is measured at all three desktop
                // widths; the two remembered choices at 1440.
                foreach ($cookie === '' ? [1024, 1440, 1920] : [1440] as $width) {
                    $cases[] = ['id' => "$skin|$cookie|$width", 'skin' => $skin, 'url' => $base . 'archive', 'cookie' => $cookie, 'width' => $width];
                }
            }
            // STARTS OPEN is an archive setting. A skin that draws its C
            // button on every page (SLICKR's tab bar) must not open the panel
            // over the home page.
            $cases[] = ['id' => "$skin|home|1440", 'skin' => $skin, 'url' => $base, 'cookie' => '', 'width' => 1440];
        }
        // One skin at a time: active_skin is a site setting, so each skin's
        // pages are opened while it is the active one.
        $seen = [];
        foreach ($skins as $skin) {
            $set(['active_skin' => $skin]);
            $mine = array_values(array_filter($cases, static fn(array $c): bool => $c['skin'] === $skin));
            file_put_contents("$work/cases.json", json_encode($mine));
            $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/calendar-starts-open-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
            $got = json_decode($raw, true);
            if (!is_array($got) || isset($got['__harness_error'])) { $check("{$label}: {$skin}: the browser harness ran", false, substr($raw, 0, 300)); continue; }
            $seen += $got;
        }

        // 5. what each visitor saw.
        foreach ($skins as $skin) {
            $noCookie = $seen["$skin||1440"] ?? ['error' => 'not measured'];
            if (!empty($noCookie['error']) && !isset($noCookie['button'])) {
                $check("{$label}: {$skin}: archive opened", false, $noCookie['error']);
                $table[$skin][$label] = 'FAIL (page did not open)';
                continue;
            }
            if (empty($noCookie['button'])) {
                // No C button: this skin's archive does not offer the
                // calendar at all, so there is nothing to open. Not a pass.
                $table[$skin][$label] = 'NOT OFFERED (no C button, status ' . ($noCookie['status'] ?? '?') . ')';
                continue;
            }
            $before = count($fails);
            foreach (['' => $startsOpen, 'open' => true, 'closed' => false] as $cookie => $want) {
                foreach ($cookie === '' ? [1024, 1440, 1920] : [1440] as $width) {
                    $r = $seen["$skin|$cookie|$width"] ?? ['error' => 'not measured'];
                    $who = $cookie === '' ? 'a first-time visitor' : "a visitor who last left it {$cookie}";
                    $check("{$label}: {$skin} @{$width}: {$who} sees the panel " . ($want ? 'OPEN' : 'SHUT'),
                        // The panel is what the visitor sees. The button the
                        // server marked must agree with it; a skin's own C
                        // button carries no state until it is pressed
                        // (SLICKR), so "shut" means "not marked pressed".
                        !empty($r['engine']) && ($want ? ($r['pressed'] ?? null) === 'true' : ($r['pressed'] ?? null) !== 'true')
                        && ($r['classOpen'] ?? null) === $want && ($r['inView'] ?? null) === $want,
                        json_encode($r));
                }
            }
            $home = $seen["$skin|home|1440"] ?? ['error' => 'not measured'];
            $check("{$label}: {$skin} @1440: the home page does not open the calendar",
                isset($home['status']) && ($home['classOpen'] ?? null) !== true && ($home['inView'] ?? null) !== true, json_encode($home));
            $table[$skin][$label] = count($fails) === $before ? 'PASS' : 'FAIL';
        }
    }

    // 6. THE PAGE CACHE SWITCHED ON. The anonymous HTML cache keys a page on
    // host, path and device, not on the calendar cookie, and the server prints
    // the visitor's calendar choice into the page. So whichever visitor drew
    // the cached copy decided the starting state for everyone after, until it
    // expired. Each visitor below must get their OWN state: their cookie's,
    // or with no cookie the owner's STARTS OPEN. Two orders, so a stored
    // "open" and a stored "closed" copy each get their chance to leak, and a
    // last cookie-free visit must be a HIT, proving the cache really served.
    $cacheDir = "$site/data/cache/pages";
    $purge = static function () use ($cacheDir): void { foreach (glob("$cacheDir/*.html") ?: [] as $f) @unlink($f); };
    // An anonymous visitor: a fresh request with only the calendar cookie --
    // never the owner's signed-in cookie jar.
    // SS-2141: the visitor may also carry the archive layout cookie.
    $visit = static function (string $path, string $cookie, string $layoutCookie = '') use ($base): array {
        $jar = array_merge($cookie !== '' ? ['smack_archive_calendar=' . $cookie] : [],
            $layoutCookie !== '' ? ['smack_archive_layout=' . $layoutCookie] : []);
        $c = curl_init($base . $path);
        $headers = [];
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_HEADERFUNCTION => static function ($c, string $h) use (&$headers): int {
                if (preg_match('/^X-SnapSmack-Cache:\s*(\S+)/i', $h, $m)) $headers['cache'] = $m[1];
                return strlen($h);
            }]
            + ($jar ? [CURLOPT_COOKIE => implode('; ', $jar)] : []));
        $body = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        unset($c);
        return [$status, $body, $headers['cache'] ?? null];
    };
    // What the served HTML says the calendar's starting state is: the C button
    // the server marked, and SMACK_CONFIG.calendar.open. Whichever the page
    // carries must agree with the visitor; a page carrying neither fails.
    $markup = static function (string $html): array {
        $doc = new DOMDocument();
        @$doc->loadHTML($html);
        $pressed = null; $config = null;
        foreach ($doc->getElementsByTagName('*') as $el) {
            if ($pressed === null && $el->hasAttribute('data-calendar-toggle') && $el->hasAttribute('aria-pressed')) $pressed = $el->getAttribute('aria-pressed');
            if ($config === null && $el->hasAttribute('data-smack-config')) {
                $cfg = json_decode($el->getAttribute('data-smack-config'), true);
                if (is_array($cfg) && is_bool($cfg['calendar']['open'] ?? null)) $config = $cfg['calendar']['open'];
            }
        }
        return ['pressed' => $pressed, 'configOpen' => $config];
    };
    $agrees = static function (array $m, bool $want): bool {
        if ($m['pressed'] === null && $m['configOpen'] === null) return false;
        return ($m['pressed'] === null || ($m['pressed'] === 'true') === $want)
            && ($m['configOpen'] === null || $m['configOpen'] === $want);
    };
    $orders = ['open, closed, none, none' => ['open', 'closed', '', ''], 'none, closed, open, none' => ['', 'closed', 'open', '']];
    $cacheSkins = array_keys(array_filter($table, static fn(array $r): bool => ($r['STARTS OPEN on'] ?? '') === 'PASS' && ($r['STARTS OPEN off'] ?? '') === 'PASS'));
    // In Chromium as well for SLICKR (its own C button, state from
    // SMACK_CONFIG) and CHAPLIN (the shared archive-controls row).
    $browserSkins = array_values(array_intersect(['slickr', 'chaplin'], $cacheSkins));
    $set(['cache_enabled' => '1', 'cache_ttl' => '3600', 'cache_dev_until' => '0']);
    foreach ([true, false] as $startsOpen) {
        $label = 'page cache on, STARTS OPEN ' . ($startsOpen ? 'on' : 'off');
        echo "\n── {$label} ──\n";
        $set(['archive_calendar_enabled' => '1', 'archive_calendar_default_open' => $startsOpen ? '1' : '0']);
        foreach ($cacheSkins as $skin) {
            $set(['active_skin' => $skin]);
            foreach ($orders as $orderName => $cookies) {
                $purge();
                foreach ($cookies as $i => $cookie) {
                    $want = $cookie === '' ? $startsOpen : ($cookie === 'open');
                    $who = $cookie === '' ? 'no cookie' : "cookie {$cookie}";
                    [$status, $html, $cache] = $visit('archive', $cookie);
                    $m = $markup($html);
                    $check("{$label}: {$skin} [{$orderName}] #" . ($i + 1) . " {$who}: the served HTML starts the calendar " . ($want ? 'OPEN' : 'SHUT'),
                        $status === 200 && $agrees($m, $want), "status {$status}, cache " . var_export($cache, true) . ', ' . json_encode($m));
                    if ($cookie !== '') {
                        $check("{$label}: {$skin} [{$orderName}] #" . ($i + 1) . " {$who}: not served from the shared cache", $cache !== 'HIT', (string)$cache);
                    }
                }
                // The last visit is cookie-free and follows another cookie-free
                // one or a bypassed one: it must be a real HIT.
                $check("{$label}: {$skin} [{$orderName}]: the cache is really serving (last visit is a HIT)", $cache === 'HIT', var_export($cache, true));
            }
            // Pages that print no calendar state must still cache for a visitor
            // carrying the cookie: the engine writes it on every archive load
            // when STARTS OPEN is on, so nearly every returning visitor has it.
            // Whoever draws the copy, everyone after gets the same bytes.
            foreach (['the home page' => '', 'a photo page' => 'seed-1'] as $pageName => $path) {
                foreach (['', 'open'] as $first) {
                    $purge();
                    [$s1, $drawn, $c1] = $visit($path, $first);
                    $check("{$label}: {$skin}: {$pageName} drawn " . ($first === '' ? 'without a cookie' : "with cookie {$first}") . ' is a 200 MISS',
                        $s1 === 200 && $c1 === 'MISS', "status {$s1}, cache " . var_export($c1, true));
                    foreach (array_values(array_diff(['', 'open', 'closed'], [$first])) as $then) {
                        [$s2, $again, $c2] = $visit($path, $then);
                        $check("{$label}: {$skin}: {$pageName} drawn " . ($first === '' ? 'without a cookie' : "with cookie {$first}")
                            . ', then ' . ($then === '' ? 'no cookie' : "cookie {$then}") . ': a HIT, byte for byte the same page',
                            $s2 === 200 && $c2 === 'HIT' && $again === $drawn, "status {$s2}, cache " . var_export($c2, true) . ', same bytes ' . var_export($again === $drawn, true));
                    }
                }
            }
        }
        // The same sequences in a browser: what the visitor sees.
        foreach ($browserSkins as $skin) {
            $set(['active_skin' => $skin]);
            foreach ($orders as $orderName => $cookies) {
                $purge();
                $cases = [];
                foreach ($cookies as $i => $cookie) $cases[] = ['id' => "$i", 'skin' => $skin, 'url' => $base . 'archive', 'cookie' => $cookie, 'width' => 1440];
                file_put_contents("$work/cases.json", json_encode($cases));
                $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/calendar-starts-open-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
                $got = json_decode($raw, true);
                if (!is_array($got) || isset($got['__harness_error'])) { $check("{$label}: {$skin} [{$orderName}]: the browser harness ran", false, substr($raw, 0, 300)); continue; }
                foreach ($cookies as $i => $cookie) {
                    $want = $cookie === '' ? $startsOpen : ($cookie === 'open');
                    $who = $cookie === '' ? 'no cookie' : "cookie {$cookie}";
                    $r = $got["$i"] ?? ['error' => 'not measured'];
                    $check("{$label}: {$skin} @1440 in Chromium [{$orderName}] #" . ($i + 1) . " {$who}: the visitor sees the panel " . ($want ? 'OPEN' : 'SHUT'),
                        !empty($r['engine']) && ($r['classOpen'] ?? null) === $want && ($r['inView'] ?? null) === $want
                        && (($r['configOpen'] ?? null) === null || $r['configOpen'] === $want)
                        && ($want ? ($r['pressed'] ?? null) === 'true' : ($r['pressed'] ?? null) !== 'true'),
                        json_encode($r));
                }
                $check("{$label}: {$skin} in Chromium [{$orderName}]: the last visit is a HIT", ($got[(string)(count($cookies) - 1)]['cache'] ?? null) === 'HIT', json_encode($got[(string)(count($cookies) - 1)] ?? null));
            }
        }
    }
    // 7. SS-2141: THE ARCHIVE LAYOUT, THE SAME WAY. The server prints the
    // visitor's T/M choice -- from the smack_archive_layout cookie -- into the
    // archive page (the active T/M button, html[data-archive-layout], the state
    // script's data-layout), and the cache key does not vary on that cookie.
    // Each visitor must get their own layout, or with no cookie the owner's
    // DEFAULT LAYOUT. Run with the calendar OFF (only the layout can mark the
    // page) and with it ON, under each owner default, in two orders; the home
    // and photo pages must still be a HIT for a visitor carrying the cookie.
    $layoutMarkup = static function (string $html): array {
        $doc = new DOMDocument();
        // An empty answer is read as a page that says nothing, and fails.
        @$doc->loadHTML($html !== '' ? $html : '<html></html>');
        $root = $doc->documentElement;
        $attr = $root && $root->hasAttribute('data-archive-layout') ? $root->getAttribute('data-archive-layout') : null;
        $active = null; $buttons = 0; $script = null;
        foreach ($doc->getElementsByTagName('*') as $el) {
            $mode = $el->getAttribute('data-layout');
            if (!in_array($mode, ['thumbs', 'masonry'], true)) continue;
            $class = ' ' . $el->getAttribute('class') . ' ';
            if (str_contains($class, ' alt-btn ')) {
                $buttons++;
                if ($active === null && str_contains($class, ' alt-btn--active ')) $active = $mode;
            } elseif ($script === null && strtolower($el->nodeName) === 'script' && str_contains($el->getAttribute('src'), 'ss-archive-state')) {
                $script = $mode;
            }
        }
        return ['htmlAttr' => $attr, 'activeButton' => $active, 'stateScript' => $script, 'buttons' => $buttons];
    };
    $layoutAgrees = static function (array $m, string $want): bool {
        $said = array_filter([$m['htmlAttr'], $m['activeButton'], $m['stateScript']], static fn($v): bool => $v !== null);
        return $m['activeButton'] !== null && count(array_unique($said)) === 1 && reset($said) === $want;
    };
    $layoutOrders = ['M, T, none, none' => ['masonry', 'thumbs', '', ''], 'none, T, M, none' => ['', 'thumbs', 'masonry', '']];
    $layoutRuns = ['calendar off, default T' => ['0', 'thumbs'], 'calendar on, default M' => ['1', 'masonry']];
    $layoutTable = [];
    $layoutBrowser = [];
    foreach ($layoutRuns as $runName => [$calendarOn, $default]) {
        $label = "page cache on, layout cookie, {$runName}";
        echo "\n── {$label} ──\n";
        $set(['archive_calendar_enabled' => $calendarOn, 'archive_calendar_default_open' => '1', 'archive_layout' => $default,
            'archive_show_layout_toggle' => '1', 'archive_view_thumbs_enabled' => '1', 'archive_view_masonry_enabled' => '1']);
        foreach ($skins as $skin) {
            $set(['active_skin' => $skin]);
            // Only a skin whose archive offers both T and M can be changed by
            // the cookie. Any other is reported, never counted as a pass.
            $purge();
            [$s0, $probe] = $visit('archive', '');
            $p = $layoutMarkup($probe);
            // A skin with no archive page of its own (the GRAMOFSMACK family)
            // sends /archive elsewhere: nothing there prints a layout.
            if (in_array($s0, [301, 302, 303, 307, 308], true)) {
                $layoutTable[$skin][$runName] = "NOT OFFERED (archive redirects, status {$s0})";
                continue;
            }
            if ($s0 !== 200 || $p['buttons'] < 2) {
                $layoutTable[$skin][$runName] = $s0 !== 200 ? "FAIL (archive answered {$s0})" : 'NOT OFFERED (no T/M toggle)';
                if ($s0 !== 200) $check("{$label}: {$skin}: archive opened", false, "status {$s0}");
                continue;
            }
            $before = count($fails);
            foreach ($layoutOrders as $orderName => $cookies) {
                $purge();
                $cache = null;
                foreach ($cookies as $i => $cookie) {
                    $want = $cookie === '' ? $default : $cookie;
                    $who = $cookie === '' ? 'no layout cookie' : "layout cookie {$cookie}";
                    [$status, $html, $cache] = $visit('archive', '', $cookie);
                    $m = $layoutMarkup($html);
                    $check("{$label}: {$skin} [{$orderName}] #" . ($i + 1) . " {$who}: the served archive is drawn " . strtoupper($want),
                        $status === 200 && $layoutAgrees($m, $want), "status {$status}, cache " . var_export($cache, true) . ', ' . json_encode($m));
                    if ($cookie !== '') {
                        $check("{$label}: {$skin} [{$orderName}] #" . ($i + 1) . " {$who}: not served from the shared cache", $cache !== 'HIT', (string)$cache);
                    }
                }
                $check("{$label}: {$skin} [{$orderName}]: the cache is really serving (last visit is a HIT)", $cache === 'HIT', var_export($cache, true));
            }
            // Pages that print no layout must still cache for a visitor with
            // the cookie, whoever drew the copy.
            foreach (['the home page' => '', 'a photo page' => 'seed-1'] as $pageName => $path) {
                foreach (['', 'masonry'] as $first) {
                    $purge();
                    [$s1, $drawn, $c1] = $visit($path, '', $first);
                    $check("{$label}: {$skin}: {$pageName} drawn " . ($first === '' ? 'without a layout cookie' : "with layout cookie {$first}") . ' is a 200 MISS',
                        $s1 === 200 && $c1 === 'MISS', "status {$s1}, cache " . var_export($c1, true));
                    foreach (array_values(array_diff(['', 'thumbs', 'masonry'], [$first])) as $then) {
                        [$s2, $again, $c2] = $visit($path, '', $then);
                        $check("{$label}: {$skin}: {$pageName} drawn " . ($first === '' ? 'without a layout cookie' : "with layout cookie {$first}")
                            . ', then ' . ($then === '' ? 'no layout cookie' : "layout cookie {$then}") . ': a HIT, byte for byte the same page',
                            $s2 === 200 && $c2 === 'HIT' && $again === $drawn, "status {$s2}, cache " . var_export($c2, true) . ', same bytes ' . var_export($again === $drawn, true));
                    }
                }
            }
            $layoutTable[$skin][$runName] = count($fails) === $before ? 'PASS' : 'FAIL';
        }
        // The same sequences in Chromium on CHAPLIN, which draws both grids
        // and shows one through html[data-archive-layout]: which grid the
        // visitor actually sees.
        foreach (array_values(array_intersect(['chaplin'], array_keys(array_filter($layoutTable, static fn(array $r): bool => in_array($r[$runName] ?? '', ['PASS', 'FAIL'], true))))) as $skin) {
            $layoutBrowser[] = $skin;
            $set(['active_skin' => $skin]);
            foreach ($layoutOrders as $orderName => $cookies) {
                $purge();
                $cases = [];
                foreach ($cookies as $i => $cookie) $cases[] = ['id' => "$i", 'skin' => $skin, 'url' => $base . 'archive', 'cookie' => '', 'layoutCookie' => $cookie, 'width' => 1440];
                file_put_contents("$work/cases.json", json_encode($cases));
                $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/calendar-starts-open-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
                $got = json_decode($raw, true);
                if (!is_array($got) || isset($got['__harness_error'])) { $check("{$label}: {$skin} [{$orderName}]: the browser harness ran", false, substr($raw, 0, 300)); continue; }
                foreach ($cookies as $i => $cookie) {
                    $want = $cookie === '' ? $default : $cookie;
                    $who = $cookie === '' ? 'no layout cookie' : "layout cookie {$cookie}";
                    $r = $got["$i"] ?? ['error' => 'not measured'];
                    $check("{$label}: {$skin} @1440 in Chromium [{$orderName}] #" . ($i + 1) . " {$who}: the visitor sees the " . strtoupper($want) . ' grid',
                        ($r['layoutAttr'] ?? null) === $want && ($r['layoutActive'] ?? null) === $want
                        && ($r['thumbsShown'] ?? null) === ($want === 'thumbs') && ($r['wallShown'] ?? null) === ($want === 'masonry'),
                        json_encode($r));
                }
                $check("{$label}: {$skin} in Chromium [{$orderName}]: the last visit is a HIT", ($got[(string)(count($cookies) - 1)]['cache'] ?? null) === 'HIT', json_encode($got[(string)(count($cookies) - 1)] ?? null));
            }
        }
    }
    $set(['archive_layout' => 'thumbs']);
    $check('the layout page-cache checks covered CHAPLIN in Chromium', $layoutBrowser === ['chaplin', 'chaplin'] || !in_array('chaplin', $skins, true), implode(',', $layoutBrowser));
    echo "\nPER SKIN, LAYOUT COOKIE WITH THE CACHE ON (T/M toggle present = layout choice offered)\n";
    foreach ($layoutTable as $skin => $row) {
        echo '  ' . str_pad($skin, 22);
        foreach (array_keys($layoutRuns) as $runName) echo ' ' . str_pad((string)($row[$runName] ?? 'NOT CHECKED'), 32);
        echo "\n";
    }
    $layoutOffered = array_filter($layoutTable, static fn(array $r): bool => in_array('PASS', $r, true) || in_array('FAIL', $r, true));
    $check('the layout choice was offered on CHAPLIN and at least one other skin', isset($layoutOffered['chaplin']) && count($layoutOffered) >= 2 || count($skins) < 2, implode(',', array_keys($layoutOffered)));

    $set(['cache_enabled' => '0']);
    $check('the page-cache checks covered SLICKR and CHAPLIN in Chromium', $browserSkins === ['slickr', 'chaplin'] || count($skins) < count(glob("$root/skins/*/manifest.json")), implode(',', $browserSkins));

    echo "\nPER SKIN (C button present = calendar offered)\n";
    foreach ($table as $skin => $row) {
        echo '  ' . str_pad($skin, 22) . ' ' . str_pad((string)($row['STARTS OPEN on'] ?? 'NOT CHECKED'), 32) . ' ' . ($row['STARTS OPEN off'] ?? 'NOT CHECKED') . "\n";
    }
    $offered = array_filter($table, static fn(array $r): bool => !str_starts_with((string)($r['STARTS OPEN on'] ?? ''), 'NOT OFFERED'));
    $check('the calendar was offered on at least CHAPLIN and one other skin', isset($offered['chaplin']) && count($offered) >= 2, implode(',', array_keys($offered)));
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_CALOPEN')) echo "kept {$work}\n"; else $erase($work);
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "calendar-starts-open-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
