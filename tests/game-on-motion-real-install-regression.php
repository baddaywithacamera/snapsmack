<?php
/**
 * SS-2169. GAME ON's background puzzles must start and keep sliding, on a
 * real install, with default and with saved settings, and the page must log
 * no error.
 *
 * assets/js/ss-engine-game-on.js turned the BACKGROUND ACTIVITY and PUZZLE
 * MOVEMENT SPEED values (data-activity / data-speed) straight into an index
 * of a five-entry table. Any value that was not a whole number 1-5 -- an
 * empty or garbled attribute, or a saved 2.5 -- indexed past the table and
 * threw "Cannot read properties of undefined (reading '0')" inside the first
 * scheduleMotion() call. That call is in the engine's start-up, so the throw
 * also skipped everything after it: no background motion, no border travel,
 * no "Play as puzzle", no keyboard play.
 *
 * The whole path, per AGENTS.md:
 *   1. a throwaway site on a real MariaDB with GAME ON active and no GAME ON
 *      settings saved, its home page and /archive opened in Chromium at
 *      1920, 1440 and 1024 (tests/support/game-on-motion-harness.cjs);
 *   2. the owner saves the GAME ON settings by submitting the REAL
 *      smack-skin.php form, read back from the page, with whole-number values;
 *      the stored values are read from snap_settings; the admin page is
 *      loaded again and must show them; the pages are opened again;
 *   3. the same form is submitted with 2.5 in both fields (the form's own
 *      number box steps by 1, but the save path accepts and stores 2.5), and
 *      the pages are opened again.
 * Every page: no page error, the engine finished starting, a piece slid.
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
if ($needs && getenv('SNAPSMACK_GAMEON_REEXEC') !== '1') {
    putenv('SNAPSMACK_GAMEON_REEXEC=1');
    putenv('SNAPSMACK_GAMEON_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_GAMEON_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gameon-' . bin2hex(random_bytes(4));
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
    $pdo->exec('CREATE DATABASE gameon CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'gameon'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE gameon');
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
    // The PHP entry points and the service worker every public page registers.
    foreach (array_merge(glob("$root/*.php"), ["$root/smack-sw.js"]) as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=gameon;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");
    // What the site's .htaccess does on a real host. Exists only in this copy.
    file_put_contents("$site/fixture-router.php", "<?php\n\$path = (string)parse_url((string)\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$path !== '/' && is_file(__DIR__ . \$path)) return false;\n"
        . "\$_SERVER['PATH_INFO'] = \$path; \$_SERVER['SCRIPT_NAME'] = '/index.php'; \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';\n"
        . "chdir(__DIR__); require __DIR__ . '/index.php';\n");

    // GAME ON's integrity record, as a signed registry install writes it.
    // smack-skin.php refuses every setting save for a skin without one
    // (copied from tests/skin-switch-keeps-phone-skins-real-install-regression.php).
    $record = $pdo->prepare("INSERT INTO snap_file_manifest (file_path, expected_hash, file_size, skin_id, baseline_set, last_status, baseline_origin)"
        . " VALUES (?, ?, ?, 'game-on', NOW(), 'ok', 'release')");
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$site/skins/game-on", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!$file->isFile()) continue;
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen("$site/")));
        $record->execute([$relative, hash_file('sha256', $file->getPathname()), $file->getSize()]);
    }

    // Eight published one-photograph GRAMOFSMACK posts (GAME ON is a carousel-mode skin): the puzzle candidate pool.
    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    for ($n = 1; $n <= 8; $n++) {
        $img = imagecreatetruecolor(1200, 800);
        imagefill($img, 0, 0, imagecolorallocate($img, 25 * $n, 90, 140));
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
    $set(['site_url' => $base, 'site_name' => 'GAME ON FIXTURE', 'site_mode' => 'carousel', 'active_skin' => 'game-on']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $send = static function (string $path, ?string $body = null) use ($base, $work): array {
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
    if (!str_contains($send('fixture-sign-in.php')[1], 'in')) throw new RuntimeException('could not sign in');

    /** The GAME ON settings form, read off the real page, as a browser submits it, with $override applied. */
    $skinForm = static function (array $override) use ($send): array {
        [$status, $html] = $send('smack-skin.php?s=game-on');
        if ($status !== 200) return [null, "the admin page answered {$status}"];
        $doc = new DOMDocument();
        @$doc->loadHTML($html);
        $form = null;
        foreach ($doc->getElementsByTagName('form') as $f) {
            foreach ($f->getElementsByTagName('input') as $el) {
                if ($el->getAttribute('name') === 'save_skin_settings') { $form = $f; break 2; }
            }
        }
        if (!$form) return [null, 'no form with save_skin_settings on the page'];
        $fields = [];
        $values = [];
        foreach ($form->getElementsByTagName('*') as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $el->hasAttribute('disabled')) continue;
            $tag = strtolower($el->nodeName);
            $type = strtolower($el->getAttribute('type'));
            $value = null;
            if ($tag === 'input') {
                if (in_array($type, ['checkbox', 'radio'], true)) {
                    if ($el->hasAttribute('checked')) $value = $el->hasAttribute('value') ? $el->getAttribute('value') : 'on';
                } elseif (!in_array($type, ['file', 'image', 'reset', 'submit', 'button'], true)) {
                    $value = $el->getAttribute('value');
                }
            } elseif ($tag === 'select') {
                $chosen = null; $first = null;
                foreach ($el->getElementsByTagName('option') as $o) {
                    $v = $o->hasAttribute('value') ? $o->getAttribute('value') : $o->textContent;
                    if ($first === null) $first = $v;
                    if ($o->hasAttribute('selected')) $chosen = $v;
                }
                $value = $chosen ?? $first;
            } elseif ($tag === 'textarea') {
                $value = $el->textContent;
            }
            if ($value === null) continue;
            $values[$name] = (string)$value;
            if (array_key_exists($name, $override)) $value = $override[$name];
            $fields[] = rawurlencode($name) . '=' . rawurlencode((string)$value);
        }
        return [implode('&', $fields), $values];
    };

    $widths = [1920, 1440, 1024];
    $browse = static function (string $label) use ($base, $widths, $work, $check, $root): void {
        $cases = [];
        foreach (['home' => '', 'archive' => 'archive'] as $page => $path) {
            foreach ($widths as $w) $cases[] = ['id' => "{$label} {$page} {$w}", 'url' => $base . $path, 'width' => $w];
        }
        file_put_contents("$work/cases.json", json_encode($cases));
        $raw = (string)shell_exec('node ' . escapeshellarg("$root/tests/support/game-on-motion-harness.cjs") . ' ' . escapeshellarg("$work/cases.json") . ' 2>&1');
        $seen = json_decode($raw, true);
        if (!is_array($seen)) { $check("{$label}: the browser harness reported", false, substr($raw, 0, 400)); return; }
        foreach ($cases as $c) {
            $r = $seen[$c['id']] ?? ['error' => 'no result'];
            $saw = json_encode($r);
            if (!empty($r['error'])) { $check("{$c['id']}: page opened", false, $saw); continue; }
            $check("{$c['id']}: GAME ON's puzzle field is on the page", (bool)$r['field'], $saw);
            $check("{$c['id']}: no page error", $r['errors'] === [], $saw);
            $check("{$c['id']}: the engine finished starting (.is-game-ready)", (bool)$r['ready'], $saw);
            $check("{$c['id']}: a background puzzle piece slid", (bool)$r['moved'] && $r['boardsShown'] > 0, $saw);
        }
    };

    // ── 1. default settings: nothing GAME ON saved ───────────────────────────
    $check('no GAME ON setting is stored before the first visit',
        $stored('game-on__go_motion_activity') === null && $stored('go_motion_activity') === null);
    $browse('default');

    // ── 2. the owner saves whole numbers through the real form ───────────────
    foreach ([['2', '4', 'saved 2/4'], ['2.5', '2.5', 'saved 2.5']] as [$activity, $speed, $label]) {
        [$body, $values] = $skinForm(['skin_opt[go_motion_activity]' => $activity, 'skin_opt[go_motion_speed]' => $speed]);
        if ($body === null) { $check("{$label}: the GAME ON settings form is on smack-skin.php", false, (string)$values); continue; }
        $check("{$label}: the form carries both controls",
            isset($values['skin_opt[go_motion_activity]'], $values['skin_opt[go_motion_speed]']), json_encode(array_keys($values)));
        [$status] = $send('smack-skin.php?s=game-on', $body);
        $check("{$label}: the save answered", in_array($status, [200, 302, 303], true), (string)$status);
        $a = $stored('game-on__go_motion_activity');
        $s = $stored('game-on__go_motion_speed');
        $check("{$label}: stored as saved", $a === $activity && $s === $speed, "activity={$a} speed={$s}");
        [, $reloaded] = $skinForm([]);
        $check("{$label}: the admin page shows a value again on a fresh load",
            is_array($reloaded) && ($reloaded['skin_opt[go_motion_activity]'] ?? '') !== '', json_encode($reloaded['skin_opt[go_motion_activity]'] ?? null));
        $browse($label);
    }
} catch (Throwable $e) {
    $check('the fixture site ran', false, $e->getMessage());
} finally {
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (is_resource($db)) { proc_terminate($db); proc_close($db); }
    usleep(300000);
    $erase($work);
}

echo $fails ? "\nFAIL: " . count($fails) . " of {$checks} checks failed\n" : "\nPASS: all {$checks} checks\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
