<?php
/**
 * SS-1802. Solo Image Appearance, end to end, on every skin that puts its own
 * options on that page.
 *
 * The earlier SS-1802 test (ss1802-solo-skin-keys-regression.php) runs the
 * save slice against SQLite and reads the overlay function. It never opened a
 * photograph. This one does the complete path AGENTS.md names, for each skin:
 *
 *   1. the skin is made active and the owner saves Solo Image Appearance by
 *      submitting the REAL form, read back from the real page, with one
 *      representative control changed;
 *   2. the stored value is read from snap_settings under the skin's own key;
 *   3. the admin page is loaded again and must show the value just saved;
 *   4. the skin's solo photo page is served by the real index.php on a real
 *      MariaDB and opened in Chromium (tests/support/solo-appearance-
 *      harness.cjs) at 1920, 1440 and 1024;
 *   5. what the browser computed is asserted: a colour, a height, whether the
 *      filmstrip is drawn and the photo navigation is visible.
 *
 * Then the owner saves the other state and it is all done again. The skins
 * are found from their manifests (options with admin_page "solo"); a skin
 * that declares such options and has no case below FAILS, so a new one cannot
 * slip past unmeasured.
 *
 * SIGNED PACKAGES. Since the SS-1802 provenance change, the page refuses a
 * skin's own options when the active skin has no signed-package integrity
 * record (the gate smack-skin.php already applies), and still saves the
 * site-wide fields posted in the same form. A skin copied from the source tree
 * has no such record, so each skin is first held in that state:
 *
 *   A. the real form is posted with the skin's control changed AND a site-wide
 *      field (download_link_required) changed: no <skin>__<key> row may be
 *      written, the site-wide value must be, the page the redirect lands on
 *      must say why, the reloaded form must still show the default, and the
 *      solo page in the browser must still show the default at all three
 *      widths. That landing page may not say "SOLO IMAGE APPEARANCE SAVED":
 *      only the site-wide settings were, and it must say exactly that.
 *   A2. a request carrying ONLY the skin's refused options writes nothing, so
 *      the page it lands on shows the refusal and no success line at all.
 *
 * After each allowed save (steps 1-5) the landing page must show the full
 * success line and no refusal. The page text after every save is printed.
 *
 * Then the skin is installed the way production installs it, with every row
 * written by the production code (the pattern of tests/skin-provenance-
 * survives-core-update-e2e-regression.php): tools/_build/package-skin.php
 * builds the package, a throwaway Ed25519 key made here in memory and never
 * stored signs it, a 127.0.0.1 PHP server serves it, and skin_registry_install()
 * verifies the signature, extracts it and has smackback_init_skin_manifest()
 * record it. The public key goes in as the install argument, as the registry
 * entry supplies it; no trust hook is needed. Steps 1-5 above then run.
 *
 * CONTROL: SOLOAPP_SOURCE_ROOT=<dir> builds the site (core, skins, assets, the
 * root pages, the schema and the packager) from another tree, for example a
 * `git archive` of an older commit. Against a070024c4 (no refusal) step A must
 * FAIL and steps 1-5 must PASS.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
// The tree the site is built from. The test, its harness and its checks always
// come from $root; SOLOAPP_SOURCE_ROOT swaps only the product under test.
$src = rtrim(str_replace('\\', '/', (string)(getenv('SOLOAPP_SOURCE_ROOT') ?: $root)), '/');
if (!is_file("$src/smack-appearance-solo.php")) { fwrite(STDERR, "FAIL: SOLOAPP_SOURCE_ROOT {$src} holds no smack-appearance-solo.php\n"); exit(1); }
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring', 'dom', 'sodium', 'zip'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SOLOAPP_REEXEC') !== '1') {
    putenv('SNAPSMACK_SOLOAPP_REEXEC=1');
    putenv('SNAPSMACK_SOLOAPP_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SOLOAPP_FLAGS'))));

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

/*
 * One representative control per skin (SCROLL: its header colour and height),
 * each with two states: a changed value first, then the skin's own default, so
 * the second save proves the page follows the owner back as well as forward.
 * 'expect' reads the browser's measurements for one state and returns the
 * failures it found, in words.
 */
$colour = static fn(array $p, string $probe, string $prop): string => (string)($p[$probe]['props'][$prop] ?? '');
$cases = [
    'galleria' => [
        'states' => [['htbs_show_filmstrip' => '0'], ['htbs_show_filmstrip' => '1']],
        'probes' => [
            ['name' => 'filmstrip', 'selector' => '.htbs-filmstrip', 'props' => []],
            ['name' => 'stage', 'selector' => '#scroll-stage', 'props' => []],
            ['name' => 'nav', 'selector' => '#infobox', 'props' => []],
        ],
        'expect' => static function (array $state, array $p): array {
            $on = $state['htbs_show_filmstrip'] === '1';
            $bad = [];
            if ((bool)($p['filmstrip']['drawn'] ?? false) !== $on) $bad[] = 'filmstrip ' . ($on ? 'not drawn' : 'still drawn');
            if (str_contains((string)($p['stage']['classes'] ?? ''), 'has-filmstrip') !== $on) $bad[] = 'has-filmstrip ' . ($on ? 'missing' : 'still set');
            if (!$on && empty($p['nav']['drawn'])) $bad[] = 'photo navigation hidden with no filmstrip';
            return $bad;
        },
    ],
    'hip-to-be-square' => [
        'states' => [['htbs_show_filmstrip' => '0'], ['htbs_show_filmstrip' => '1']],
        'probes' => [
            ['name' => 'filmstrip', 'selector' => '.htbs-filmstrip', 'props' => []],
            ['name' => 'current', 'selector' => '.htbs-filmstrip-item.active[href$="/seed-2"]', 'props' => []],
            ['name' => 'nearby', 'selector' => '.htbs-filmstrip-item[href$="/seed-1"]', 'props' => []],
            ['name' => 'stage', 'selector' => '#scroll-stage', 'props' => []],
            ['name' => 'nav', 'selector' => '#infobox', 'props' => []],
        ],
        'expect' => static function (array $state, array $p): array {
            $on = $state['htbs_show_filmstrip'] === '1';
            $bad = [];
            if ((bool)($p['filmstrip']['drawn'] ?? false) !== $on) $bad[] = 'filmstrip ' . ($on ? 'not drawn' : 'still drawn');
            if ($on && (empty($p['current']['drawn']) || empty($p['nearby']['drawn']))) $bad[] = 'filmstrip links are missing or hidden';
            if (str_contains((string)($p['stage']['classes'] ?? ''), 'has-filmstrip') !== $on) $bad[] = 'has-filmstrip ' . ($on ? 'missing' : 'still set');
            if ((bool)($p['nav']['drawn'] ?? false) === $on) $bad[] = 'traditional navigation does not follow the filmstrip';
            return $bad;
        },
    ],
    'instant-camera' => [
        'states' => [['ic_solo_bg_color' => '#3366cc'], ['ic_solo_bg_color' => '#000000']],
        'probes' => [['name' => 'backdrop', 'selector' => '.tg-post-ig', 'props' => ['background-color']]],
        'expect' => static function (array $state, array $p) use ($colour): array {
            $want = $state['ic_solo_bg_color'] === '#3366cc' ? 'rgb(51, 102, 204)' : 'rgb(0, 0, 0)';
            $got = $colour($p, 'backdrop', 'background-color');
            return $got === $want ? [] : ["backdrop {$got}, wanted {$want}"];
        },
    ],
    'jive-turkey' => [
        'states' => [['jt_solo_scrim_color' => '#3366cc'], ['jt_solo_scrim_color' => '#000000']],
        'probes' => [['name' => 'scrim', 'selector' => '.jt-modal-backdrop', 'props' => ['background-color']]],
        'expect' => static function (array $state, array $p) use ($colour): array {
            $want = $state['jt_solo_scrim_color'] === '#3366cc' ? 'rgba(51, 102, 204, 0.8)' : 'rgba(0, 0, 0, 0.8)';
            $got = $colour($p, 'scrim', 'background-color');
            return $got === $want ? [] : ["scrim {$got}, wanted {$want}"];
        },
    ],
    'scroll' => [
        'states' => [
            ['scroll_solo_header_bg' => '#3366cc', 'scroll_solo_header_height' => '120'],
            ['scroll_solo_header_bg' => '#ffffff', 'scroll_solo_header_height' => '80'],
        ],
        // The same header is drawn on SCROLL's static and blogroll pages; the
        // ticket measured it unchanged on all three.
        'paths' => ['seed-2', 'blogroll'],
        'probes' => [['name' => 'header', 'selector' => '.scroll-solo-header', 'props' => ['background-color']]],
        'expect' => static function (array $state, array $p) use ($colour): array {
            $want = $state['scroll_solo_header_bg'] === '#3366cc' ? 'rgb(51, 102, 204)' : 'rgb(255, 255, 255)';
            $bad = [];
            if (($got = $colour($p, 'header', 'background-color')) !== $want) $bad[] = "header {$got}, wanted {$want}";
            if ((int)($p['header']['height'] ?? -1) !== (int)$state['scroll_solo_header_height']) {
                $bad[] = 'header ' . ($p['header']['height'] ?? '?') . 'px high, wanted ' . $state['scroll_solo_header_height'];
            }
            return $bad;
        },
    ],
    'slickr' => [
        'states' => [['solo_bg_color' => '#3366cc'], ['solo_bg_color' => '#1a1a1a']],
        'probes' => [['name' => 'photobox', 'selector' => '#sl-photobox', 'props' => ['background-color']]],
        'expect' => static function (array $state, array $p) use ($colour): array {
            $want = $state['solo_bg_color'] === '#3366cc' ? 'rgb(51, 102, 204)' : 'rgb(26, 26, 26)';
            $got = $colour($p, 'photobox', 'background-color');
            return $got === $want ? [] : ["photo backdrop {$got}, wanted {$want}"];
        },
    ],
];

// Every skin whose manifest puts options on this page must have a case.
$declaring = [];
foreach (glob("$src/skins/*/manifest.json") as $file) {
    $manifest = json_decode((string)file_get_contents($file), true);
    foreach ((array)($manifest['options'] ?? []) as $definition) {
        if (is_array($definition) && ($definition['admin_page'] ?? '') === 'solo') { $declaring[] = basename(dirname($file)); break; }
    }
}
sort($declaring);
$covered = array_keys($cases);
sort($covered);
$check('every skin with Solo Image Appearance options has a case here', $declaring === $covered,
    'declaring: ' . implode(',', $declaring) . ' / cases: ' . implode(',', $covered));
if (($only = trim((string)getenv('SNAPSMACK_SOLOAPP_SKINS'))) !== '') $cases = array_intersect_key($cases, array_flip(explode(',', $only)));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'soloapp-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = $registry = null;
$table = [];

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
    $pdo->exec('CREATE DATABASE soloapp CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'soloapp'],
        [['file', "$src/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE soloapp');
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
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$src/$dir", "$site/$dir");
    foreach (glob("$src/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=soloapp;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");
    // What the site's .htaccess does on a real host. Throwaway copy only.
    file_put_contents("$site/fixture-router.php", "<?php\n\$path = (string)parse_url((string)\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$path !== '/' && is_file(__DIR__ . \$path)) return false;\n"
        . "\$_SERVER['PATH_INFO'] = \$path; \$_SERVER['SCRIPT_NAME'] = '/index.php'; \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';\n"
        . "chdir(__DIR__); require __DIR__ . '/index.php';\n");

    // Three published photographs: one to open, two for the filmstrip and navigation.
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
    $set(['site_url' => $base, 'site_name' => 'SOLO FIXTURE', 'site_mode' => 'photoblog', 'active_skin' => 'galleria']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $request = static function (string $path, ?string $body = null) use ($base, $work): array {
        $c = curl_init($base . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '',
            CURLOPT_COOKIEJAR => "$work/cookies", CURLOPT_COOKIEFILE => "$work/cookies"]
            + ($body !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded']] : []));
        $out = (string)curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $location = (string)curl_getinfo($c, CURLINFO_REDIRECT_URL);
        unset($c); // writes the cookie jar
        return [$status, $out, $location];
    };
    /** The admin page a save redirects to, as the owner's browser loads it next. */
    $landing = static function (string $location) use ($request, $base): string {
        if ($location === '') return '';
        $path = str_starts_with($location, $base) ? substr($location, strlen($base)) : ltrim((string)preg_replace('#^https?://[^/]+#', '', $location), '/');
        return $request($path)[1];
    };
    /** Every alert box on an admin page, as text, in page order. */
    $alerts = static function (string $html): array {
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $found = [];
        foreach ($doc->getElementsByTagName('div') as $div) {
            if (preg_match('/(^|\s)alert(\s|$)/', $div->getAttribute('class'))) {
                $found[] = trim((string)preg_replace('/\s+/u', ' ', $div->textContent));
            }
        }
        return $found;
    };
    if (!str_contains($request('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

    // ── the signed skin packages, built and signed the way the registry is ───
    // The real packager from the tree under test; a throwaway key made here,
    // held only in memory and wiped once every package is signed.
    //
    // The packager runs from a throwaway copy of the tree under test, because
    // it refuses a skin whose manifest version breaks the alpha series rule and
    // only Sean may change a skin's series. When it refuses on that rule alone,
    // the copy (never the source tree) is given exactly the version and epoch
    // the packager itself prescribes, and the package is built again. Each
    // such skin is printed as a NOTE: its source manifest cannot be packaged
    // as it stands. Any other packager refusal FAILS.
    $registryDir = "$work/registry";
    @mkdir($registryDir, 0777, true);
    $pack = "$work/pack";
    $copy("$src/core", "$pack/core");
    $copy("$src/skins", "$pack/skins");
    $copy("$src/assets", "$pack/assets");   // the skin security policy reads the asset catalogue
    @mkdir("$pack/tools/_build", 0777, true);
    copy("$src/tools/_build/package-skin.php", "$pack/tools/_build/package-skin.php");
    $packages = [];
    $rebaselined = [];
    $packStart = microtime(true);
    $keypair = sodium_crypto_sign_keypair();
    $publicHex = sodium_bin2hex(sodium_crypto_sign_publickey($keypair));
    $packageSkin = static function (string $skin) use ($pack, $flags, $registryDir): array {
        $pkgOut = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $flags)) . ' '
            . escapeshellarg("$pack/tools/_build/package-skin.php") . ' ' . escapeshellarg($skin)
            . ' --output ' . escapeshellarg($registryDir) . ' 2>&1', $pkgOut, $pkgCode);
        return [$pkgCode, implode("\n", $pkgOut)];
    };
    foreach (array_keys($cases) as $skin) {
        [$pkgCode, $pkgText] = $packageSkin($skin);
        $prescribed = '/set "version": "(0\.\d+\.\d+)" and "version_epoch": (\d+) in skins\/' . preg_quote($skin, '/') . '\/manifest\.json/';
        if ($pkgCode !== 0 && preg_match($prescribed, $pkgText, $m)) {
            $mf = "$pack/skins/{$skin}/manifest.json";
            $json = (string)file_get_contents($mf);
            $was = (string)(json_decode($json, true)['version'] ?? '?');
            $json = (string)preg_replace('/"version"\s*:\s*"[^"]*"/', '"version": "' . $m[1] . '"', $json, 1);
            $json = str_contains($json, '"version_epoch"')
                ? (string)preg_replace('/"version_epoch"\s*:\s*\d+/', '"version_epoch": ' . $m[2], $json, 1)
                : (string)preg_replace('/("version"\s*:\s*"[^"]*",)/', '$1 "version_epoch": ' . $m[2] . ',', $json, 1);
            file_put_contents($mf, $json);
            $rebaselined[$skin] = "source manifest version {$was} is refused by the packager's series rule; packaged as {$m[1]} epoch {$m[2]} in the throwaway copy only";
            echo "NOTE {$skin}: {$rebaselined[$skin]}\n";
            [$pkgCode, $pkgText] = $packageSkin($skin);
        }
        $zips = glob("$registryDir/{$skin}-*.zip") ?: [];
        $check("{$skin}: the real skin packager built a package", $pkgCode === 0 && count($zips) === 1, substr(str_replace("\n", ' | ', $pkgText), -300));
        if (count($zips) !== 1) continue;
        $body = (string)file_get_contents($zips[0]);
        $packages[$skin] = ['zip' => basename($zips[0]), 'size' => strlen($body),
            'sig' => sodium_bin2hex(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($keypair)))];
    }
    sodium_memzero($keypair);
    echo sprintf("packaged and signed %d skins in %.1fs\n", count($packages), microtime(true) - $packStart);
    $registryPort = $port();
    $registry = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$registryPort}", '-t', $registryDir],
        [['file', $null, 'r'], ['file', "$work/registry.log", 'w'], ['file', "$work/registry.log", 'a']], $p);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $registryPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    // One production call per process, as one request is on a site:
    // skin_registry_install() into this site's skins/, or the save gate.
    file_put_contents("$work/registry-run.php", '<?php
declare(strict_types=1);
[$_, $action, $site, $dsn, $pw, $arg] = $argv;
define("SNAPSMACK_ROOT", $site);
define("SKINS_DIR", $site . "/skins");
define("SNAPSMACK_VERSION_SHORT", "0.7.9998");
$pdo = new PDO($dsn, "root", $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$GLOBALS["pdo"] = $pdo;
$a = json_decode((string)base64_decode($arg, true), true);
require $site . "/core/skin-registry.php";
if ($action === "install") {
    echo json_encode(skin_registry_install($a["slug"], $a["url"], $a["sig"], $a["pub"], (int)$a["size"]));
} else {
    $reason = null;
    echo json_encode(["open" => skin_registry_verify_installed_provenance($pdo, $a["slug"], $reason), "reason" => $reason]);
}
');
    $registryRun = static function (string $action, array $arg) use ($work, $site, $flags, $dbPort, $secret): array {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', $flags)) . ' ' . escapeshellarg("$work/registry-run.php")
            . ' ' . escapeshellarg($action) . ' ' . escapeshellarg($site)
            . ' ' . escapeshellarg("mysql:host=127.0.0.1;port={$dbPort};dbname=soloapp;charset=utf8mb4") . ' ' . escapeshellarg($secret)
            . ' ' . escapeshellarg(base64_encode((string)json_encode($arg))) . ' 2>&1', $out);
        $json = json_decode((string)end($out), true);
        return ['text' => implode("\n", $out), 'r' => is_array($json) ? $json : []];
    };

    /** The form on the page, as [name => value] the way a browser would submit it. */
    $readForm = static function (string $html): ?array {
        $doc = new DOMDocument();
        @$doc->loadHTML($html);
        foreach ($doc->getElementsByTagName('form') as $f) {
            $fields = [];
            $mine = false;
            foreach ($f->getElementsByTagName('*') as $el) {
                $name = $el->getAttribute('name');
                if ($name === '' || $el->hasAttribute('disabled')) continue;
                $tag = strtolower($el->nodeName);
                $type = strtolower($el->getAttribute('type'));
                if ($name === 'save_solo_appearance') { $mine = true; $fields[] = [$name, $el->getAttribute('value') ?: '1']; continue; }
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
            if ($mine) return $fields;
        }
        return null;
    };
    $valueOf = static function (?array $fields, string $key): ?string {
        foreach ($fields ?? [] as [$name, $value]) if ($name === "settings[{$key}]") return $value;
        return null;
    };

    /** The solo page (and any other page the skin draws the element on) in Chromium at 1920, 1440 and 1024. */
    $measure = static function (array $case) use ($base, $work, $root): ?array {
        $browserCases = [];
        foreach ($case['paths'] ?? ['seed-2'] as $path) {
            foreach ([1920, 1440, 1024] as $width) {
                $browserCases[] = ['id' => "/{$path} @{$width}", 'url' => $base . $path, 'width' => $width, 'probes' => $case['probes']];
            }
        }
        file_put_contents("$work/cases.json", json_encode($browserCases));
        $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/solo-appearance-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
        $seen = json_decode($raw, true);
        return (!is_array($seen) || isset($seen['__harness_error'])) ? ['__raw' => substr($raw, 0, 300)] : $seen;
    };
    $quoted = [];

    foreach ($cases as $skin => $case) {
        $set(['active_skin' => $skin]);
        if (isset($rebaselined[$skin])) $table[$skin]['NOTE'] = $rebaselined[$skin];

        // ── A. no signed record: the skin's options are refused, site-wide saves ─
        $pdo->prepare('DELETE FROM snap_file_manifest WHERE skin_id = ?')->execute([$skin]);
        $pdo->prepare('DELETE FROM snap_settings WHERE setting_key LIKE ?')->execute([$skin . '\\_\\_%']);
        $label = "{$skin} with no signed record";
        echo "\n── {$label} ──\n";
        $gate = $registryRun('gate', ['slug' => $skin]);
        $check("{$label}: the production gate is closed", ($gate['r']['open'] ?? null) === false, $gate['text']);
        $state = $case['states'][0];
        $default = $case['states'][count($case['states']) - 1];
        [$status, $html] = $request('smack-appearance-solo.php');
        $fields = $status === 200 ? $readForm($html) : null;
        $check("{$label}: Solo Image Appearance offers its form", $fields !== null, "status {$status}");
        if ($fields !== null) {
            $siteWideWas = (string)$valueOf($fields, 'download_link_required');
            $siteWide = $siteWideWas === '1' ? '0' : '1';
            $check("{$label}: the form carries the site-wide field download_link_required", $siteWideWas !== '');
            foreach ($fields as $i => [$name]) {
                if ($name === 'settings[download_link_required]') $fields[$i][1] = $siteWide;
                foreach ($state as $key => $value) if ($name === "settings[{$key}]") $fields[$i][1] = $value;
            }
            $body = implode('&', array_map(static fn(array $f): string => rawurlencode($f[0]) . '=' . rawurlencode($f[1]), $fields));
            [$status, , $location] = $request('smack-appearance-solo.php', $body);
            $check("{$label}: the save is answered", in_array($status, [200, 302, 303], true), "status {$status}");
            foreach ($state as $key => $value) {
                $check("{$label}: no {$skin}__{$key} row is written", $stored("{$skin}__{$key}") === null, (string)$stored("{$skin}__{$key}"));
            }
            $check("{$label}: the site-wide download_link_required posted in the same form IS saved ({$siteWide})",
                $stored('download_link_required') === $siteWide, (string)$stored('download_link_required'));
            $said = $alerts($landing($location));
            $why = array_values(array_filter($said, static fn(string $a): bool => str_contains($a, 'no signed-package integrity record exists')));
            $check("{$label}: the page the save lands on tells the owner why", $why !== [], json_encode($said));
            $check("{$label}: that page says only the site-wide settings were saved",
                in_array('> SITE-WIDE SOLO IMAGE SETTINGS SAVED', $said, true) && !in_array('> SOLO IMAGE APPEARANCE SAVED', $said, true), json_encode($said));
            $quoted["{$skin} refused + site-wide saved"] = $said;

            // A2. Only the refused skin options: nothing is written, so no success.
            [, $fresh] = $request('smack-appearance-solo.php');
            $only = array_values(array_filter((array)$readForm($fresh), static fn(array $f): bool => !str_starts_with($f[0], 'settings[')));
            foreach ($state as $key => $value) $only[] = ["settings[{$key}]", $value];
            $body = implode('&', array_map(static fn(array $f): string => rawurlencode($f[0]) . '=' . rawurlencode($f[1]), $only));
            [$status, , $location] = $request('smack-appearance-solo.php', $body);
            $check("{$label}, skin options only: the save is answered", in_array($status, [200, 302, 303], true), "status {$status}");
            foreach ($state as $key => $value) {
                $check("{$label}, skin options only: no {$skin}__{$key} row is written", $stored("{$skin}__{$key}") === null, (string)$stored("{$skin}__{$key}"));
            }
            $check("{$label}, skin options only: the site-wide value is untouched ({$siteWide})", $stored('download_link_required') === $siteWide, (string)$stored('download_link_required'));
            $said = $alerts($landing($location));
            $check("{$label}, skin options only: the page shows the refusal", (bool)array_filter($said, static fn(string $a): bool => str_contains($a, 'no signed-package integrity record exists')), json_encode($said));
            $check("{$label}, skin options only: the page shows no success line",
                !array_filter($said, static fn(string $a): bool => str_contains($a, 'SAVED') && !str_contains($a, 'not saved')), json_encode($said));
            $quoted["{$skin} refused, nothing written"] = $said;
            [, $again] = $request('smack-appearance-solo.php');
            $reloaded = $readForm($again);
            foreach ($default as $key => $value) {
                $check("{$label}: the reloaded admin page still shows {$key} = {$value}", $valueOf($reloaded, $key) === $value, (string)$valueOf($reloaded, $key));
            }
            $seen = $measure($case);
            if (isset($seen['__raw'])) {
                $check("{$label}: the browser harness ran", false, $seen['__raw']);
            } else {
                $bad = 0;
                foreach ($seen as $where => $r) {
                    $problems = (($r['status'] ?? 0) === 200) ? ($case['expect'])($default, (array)($r['probes'] ?? [])) : ['page answered ' . ($r['status'] ?? '?')];
                    $check("{$label} {$where}: the page is unchanged (still the skin's default)", !$problems, implode('; ', $problems) . ' ' . json_encode($r['probes'] ?? []));
                    if ($problems) $bad++;
                }
                $table[$skin]['A'] = ($bad === 0 ? 'PASS' : 'FAIL') . ' refused, page unchanged at 1920/1440/1024';
            }
        }

        // ── the skin installed the way production installs it ───────────────
        if (!isset($packages[$skin])) { $table[$skin]['install'] = 'FAIL (no package)'; continue; }
        $installStart = microtime(true);
        $installed = $registryRun('install', ['slug' => $skin, 'url' => "http://127.0.0.1:{$registryPort}/" . $packages[$skin]['zip'],
            'sig' => $packages[$skin]['sig'], 'pub' => $publicHex, 'size' => $packages[$skin]['size']]);
        $rows = (int)$pdo->query('SELECT COUNT(*) FROM snap_file_manifest WHERE skin_id = ' . $pdo->quote($skin))->fetchColumn();
        $check("{$skin}: skin_registry_install() installed the signed package and recorded it ({$rows} rows)",
            ($installed['r']['success'] ?? null) === true && $rows > 0, $installed['text']);
        $gate = $registryRun('gate', ['slug' => $skin]);
        $check("{$skin}: with the record, the production gate opens", ($gate['r']['open'] ?? null) === true, $gate['text']);
        $table[$skin]['install'] = sprintf('%s %d signed rows, %.1fs', ($gate['r']['open'] ?? null) === true ? 'PASS' : 'FAIL', $rows, microtime(true) - $installStart);
        foreach ($case['states'] as $index => $state) {
            $label = "{$skin} state " . ($index + 1) . ' (' . http_build_query($state, '', ', ') . ')';
            echo "\n── {$label} ──\n";
            // 1. the owner saves the real form with the control changed.
            [$status, $html] = $request('smack-appearance-solo.php');
            $fields = $status === 200 ? $readForm($html) : null;
            $check("{$label}: Solo Image Appearance offers its form", $fields !== null, "status {$status}");
            if ($fields === null) { $table[$skin][$index] = 'FAIL (no form)'; continue; }
            foreach ($state as $key => $value) {
                $check("{$label}: the form carries settings[{$key}]", $valueOf($fields, $key) !== null);
                foreach ($fields as $i => [$name]) if ($name === "settings[{$key}]") $fields[$i][1] = $value;
            }
            $body = implode('&', array_map(static fn(array $f): string => rawurlencode($f[0]) . '=' . rawurlencode($f[1]), $fields));
            [$status, , $location] = $request('smack-appearance-solo.php', $body);
            $check("{$label}: the save is accepted", in_array($status, [200, 302, 303], true), "status {$status}");
            $said = $alerts($landing($location));
            $check("{$label}: the page the save lands on says SOLO IMAGE APPEARANCE SAVED and shows no refusal",
                in_array('> SOLO IMAGE APPEARANCE SAVED', $said, true) && !array_filter($said, static fn(string $a): bool => str_contains($a, 'not saved')), json_encode($said));
            if ($index === 0) $quoted["{$skin} signed, saved"] = $said;
            // 2. what was stored, under the skin's own key.
            foreach ($state as $key => $value) {
                $check("{$label}: snap_settings holds {$skin}__{$key} = {$value}", $stored("{$skin}__{$key}") === $value, (string)$stored("{$skin}__{$key}"));
            }
            // 3. a fresh load of the admin page shows it.
            [, $again] = $request('smack-appearance-solo.php');
            $reloaded = $readForm($again);
            foreach ($state as $key => $value) {
                $check("{$label}: the reloaded admin page shows {$key} = {$value}", $valueOf($reloaded, $key) === $value, (string)$valueOf($reloaded, $key));
            }
            // 4. the solo page (and any other page the skin draws the same
            // element on), in a browser, at the three desktop widths.
            $seen = $measure($case);
            if (isset($seen['__raw'])) {
                $check("{$label}: the browser harness ran", false, $seen['__raw']);
                $table[$skin][$index] = 'FAIL (harness)';
                continue;
            }
            // 5. what the visitor's browser computed.
            $bad = 0;
            $evidence = '';
            foreach ($seen as $where => $r) {
                $problems = (($r['status'] ?? 0) === 200) ? ($case['expect'])($state, (array)($r['probes'] ?? [])) : ['page answered ' . ($r['status'] ?? '?') . ' ' . ($r['error'] ?? '')];
                $check("{$label} {$where}: the page shows the saved choice", !$problems, implode('; ', $problems) . ' ' . json_encode($r['probes'] ?? []));
                if ($problems) $bad++;
                if ($where === '/seed-2 @1440') $evidence = json_encode($r['probes'] ?? []);
            }
            $table[$skin][$index] = ($bad === 0 ? 'PASS ' : 'FAIL ') . http_build_query($state, '', ',') . ' 1440: ' . $evidence;
        }
    }
} catch (Throwable $e) {
    $fails[] = 'the test site could not be built: ' . $e->getMessage();
    echo 'FAIL ' . end($fails) . ' line ' . $e->getLine() . "\n";
} finally {
    foreach ([$web, $registry, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_SOLOAPP')) echo "kept {$work}\n"; else $erase($work);
}

echo "\nPER SKIN (A = no signed record; install = registry install; state 1 = changed, state 2 = the skin's default)\n";
foreach ($table as $skin => $row) {
    foreach ($row as $index => $result) echo '  ' . str_pad($skin, 18) . ' ' . (is_int($index) ? 'state ' . ($index + 1) : $index) . ': ' . $result . "\n";
}
echo "\nWHAT THE PAGE SAID AFTER EACH SAVE\n";
foreach ($quoted as $what => $said) echo '  ' . str_pad($what, 40) . ' ' . json_encode($said, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "solo-appearance-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
