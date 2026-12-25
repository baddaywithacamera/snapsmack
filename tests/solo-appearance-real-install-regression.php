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
            ['name' => 'stage', 'selector' => '#scroll-stage', 'props' => []],
            ['name' => 'nav', 'selector' => '#infobox', 'props' => []],
        ],
        // This layout draws no filmstrip element at all (a separate owner
        // decision in the ticket), so only the switch's two effects that the
        // layout does carry are held here: the class, and the navigation.
        'expect' => static function (array $state, array $p): array {
            $on = $state['htbs_show_filmstrip'] === '1';
            $bad = [];
            if (str_contains((string)($p['stage']['classes'] ?? ''), 'has-filmstrip') !== $on) $bad[] = 'has-filmstrip ' . ($on ? 'missing' : 'still set');
            if (!$on && empty($p['nav']['drawn'])) $bad[] = 'photo navigation hidden with the filmstrip off';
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
foreach (glob("$root/skins/*/manifest.json") as $file) {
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
$db = $web = null;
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
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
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
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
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
        unset($c); // writes the cookie jar
        return [$status, $out];
    };
    if (!str_contains($request('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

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

    foreach ($cases as $skin => $case) {
        $set(['active_skin' => $skin]);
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
            [$status] = $request('smack-appearance-solo.php', $body);
            $check("{$label}: the save is accepted", in_array($status, [200, 302, 303], true), "status {$status}");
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
            $browserCases = [];
            foreach ($case['paths'] ?? ['seed-2'] as $path) {
                foreach ([1920, 1440, 1024] as $width) {
                    $browserCases[] = ['id' => "/{$path} @{$width}", 'url' => $base . $path, 'width' => $width, 'probes' => $case['probes']];
                }
            }
            file_put_contents("$work/cases.json", json_encode($browserCases));
            $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/solo-appearance-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
            $seen = json_decode($raw, true);
            if (!is_array($seen) || isset($seen['__harness_error'])) {
                $check("{$label}: the browser harness ran", false, substr($raw, 0, 300));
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
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    unset($pdo);
    if (getenv('SNAPSMACK_KEEP_SOLOAPP')) echo "kept {$work}\n"; else $erase($work);
}

echo "\nPER SKIN (state 1 = changed, state 2 = the skin's default)\n";
foreach ($table as $skin => $row) {
    foreach ($row as $index => $result) echo '  ' . str_pad($skin, 18) . ' state ' . ($index + 1) . ': ' . $result . "\n";
}

if ($fails) { fwrite(STDERR, count($fails) . " of {$checks} failed\n"); exit(1); }
echo "solo-appearance-real-install-regression: OK ({$checks} checks)\n";
// ===== SNAPSMACK EOF =====
