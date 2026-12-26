<?php
/**
 * SS-1548. When COMMUNITY SYSTEM is off, every community control it overrides
 * says so in its own row, in words, at once, and keeps its saved value.
 *
 * The source-reading test (community-master-override-label-regression.php)
 * proved a banner exists. It could not show what the owner sees beside LIKES
 * or COMMENTS, both still drawn ON. This test builds a throwaway site on a real
 * MariaDB, signs the owner in, and drives Interaction in Chromium
 * (tests/support/community-master-override-harness.cjs):
 *
 *   A. saved: community OFF, comments ON, likes ON, verification ON, identity
 *      HYBRID, dock TOP LEFT. The page loads with every dependent control
 *      showing a drawn note in its own row that says OVERRIDDEN and names
 *      COMMUNITY SYSTEM; the master is clicked ON and every note goes at once;
 *      clicked OFF and every note is back; SAVE is pressed and the page that
 *      comes back shows the notes again. Every control keeps its value
 *      throughout, and the database holds community 0 and every dependent
 *      value unchanged.
 *   B. saved: community ON. No note is drawn; the master is clicked OFF and
 *      every note appears; SAVE stores community 0 and keeps every dependent.
 *   C. the note's colour is the active admin theme's --accent, so it follows
 *      the theme (a dark and a light admin theme), and no row overflows, at
 *      1920, 1440 and 1024.
 *
 * CONTROL: SS1548_SOURCE_ROOT=<dir> builds the site from another tree (a
 * `git archive` of 4e6d1eb1b, before this fix): A must FAIL there.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$src = rtrim(str_replace('\\', '/', (string)(getenv('SS1548_SOURCE_ROOT') ?: $root)), '/');
if (!is_file("$src/smack-community-settings.php")) { fwrite(STDERR, "FAIL: {$src} holds no smack-community-settings.php\n"); exit(1); }
$needs = array_filter(['pdo_mysql', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS1548_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS1548_REEXEC=1');
    putenv('SNAPSMACK_SS1548_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS1548_FLAGS'))));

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
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails): void {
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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1548-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir($work, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

// The dependent controls, the value saved for each, and the stored key.
$dependents = [
    'comments'     => ['community_comments_enabled', '1', true],
    'identity'     => ['comment_identity', 'hybrid', 'hybrid'],
    'likes'        => ['community_likes_enabled', '1', true],
    'verification' => ['community_require_verification', '1', true],
    'dock'         => ['community_dock_position', 'top-left', 'top-left'],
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
    $pdo->exec('CREATE DATABASE ss1548 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss1548'],
        [['file', "$src/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss1548');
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
    foreach (['core', 'assets'] as $dir) $copy("$src/$dir", "$site/$dir");
    foreach (glob("$src/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss1548;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'SS1548 FIXTURE', 'last_update_check' => '2099-01-01 00:00:00']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $harness = static function (int $width, string $steps) use ($root, $base): array {
        $cmd = 'node ' . escapeshellarg("$root/tests/support/community-master-override-harness.cjs") . ' '
            . escapeshellarg($base) . ' ' . $width . ' ' . escapeshellarg($steps) . ' 2>&1';
        $raw = (string)shell_exec($cmd);
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('the browser harness printed no readings: ' . substr($raw, -400));
        return $json;
    };
    $seed = static function (string $master) use ($set, $dependents): void {
        $values = ['community_enabled' => $master];
        foreach ($dependents as [$key, $value]) $values[$key] = $value;
        $set($values);
    };
    /** What one reading shows against what it must show. */
    // The admin theme comes from the owner's account (snap_users.preferred_skin),
    // read once per session; every harness run is a fresh session.
    $theme = 'midnight-lime';
    $useTheme = static function (string $slug) use ($pdo, $set, &$theme): void {
        $pdo->prepare('UPDATE snap_users SET preferred_skin=? WHERE id=9')->execute([$slug]);
        $set(['active_theme' => $slug]);
        $theme = $slug;
    };
    $expect = static function (string $label, array $r, bool $notes) use ($check, $dependents, &$theme): void {
        if (isset($r['error'])) { $check("{$label}: the browser step ran", false, $r['error']); return; }
        $check("{$label}: the page is drawn in the {$theme} admin theme", ($r['theme'] ?? '') === $theme, (string)($r['theme'] ?? ''));
        $check("{$label}: no script error on the page", ($r['errors'] ?? []) === [], implode(' | ', $r['errors'] ?? []));
        $check("{$label}: master switch reads " . ($notes ? 'OFF' : 'ON'), ($r['masterOn'] ?? null) === !$notes);
        $check("{$label}: the COMMUNITY SYSTEM IS OFF banner is " . ($notes ? 'drawn' : 'not drawn'), ($r['bannerDrawn'] ?? null) === $notes);
        foreach ($dependents as $name => [$key, , $want]) {
            $c = $r['controls'][$name] ?? [];
            $check("{$label}: {$name} keeps its saved value", ($c['found'] ?? false) && ($c['value'] ?? null) === $want,
                json_encode($c['value'] ?? null));
            $check("{$label}: {$name} " . ($notes ? 'says in its own row that COMMUNITY SYSTEM overrides it' : 'shows no override note'),
                ($c['noteDrawn'] ?? null) === $notes, (string)($c['noteText'] ?? ''));
            if ($notes) {
                $check("{$label}: {$name} note uses the admin theme accent colour",
                    ($c['noteColour'] ?? '') !== '' && ($c['noteColour'] ?? '') === ($r['accentRgb'] ?? ''),
                    ($c['noteColour'] ?? '') . ' vs ' . ($r['accentRgb'] ?? ''));
            }
            $check("{$label}: {$name} row does not overflow", ($c['rowOverflow'] ?? true) === false);
            // Codex review 21185: the select and the radio group sit outside a
            // label, so a screen reader reaches their note only through
            // aria-describedby -- and must not hear it while the master is on.
            if (in_array($name, ['identity', 'dock'], true)) {
                $said = (string)($c['described'] ?? '');
                $check("{$label}: {$name} " . ($notes
                        ? 'is described to a screen reader as overridden by COMMUNITY SYSTEM'
                        : 'carries no override description for a screen reader'),
                    $notes ? (stripos($said, 'OVERRIDDEN') !== false && stripos($said, 'COMMUNITY SYSTEM') !== false) : $said === '',
                    $said);
            }
        }
    };
    $storedOk = static function (string $label, string $master) use ($check, $stored, $dependents): void {
        $check("{$label}: COMMUNITY SYSTEM stored as {$master}", $stored('community_enabled') === $master, (string)$stored('community_enabled'));
        foreach ($dependents as $name => [$key, $value]) {
            $check("{$label}: {$name} still stored as {$value}", $stored($key) === $value, (string)$stored($key));
        }
    };

    foreach (['midnight-lime' => 'dark', 'blue-skies' => 'light'] as $slug => $tone) {
        $useTheme($slug);
        foreach ([1920, 1440, 1024] as $width) {
            $tag = "{$slug} ({$tone}) {$width}";
            // A. saved OFF
            $seed('0');
            $r = $harness($width, 'load,click,click,save');
            $expect("{$tag} A saved OFF, loaded", $r[0] ?? [], true);
            $check("{$tag} A master reads OFF on load", ($r[0]['masterOn'] ?? null) === false);
            $expect("{$tag} A master clicked ON", $r[1] ?? [], false);
            $expect("{$tag} A master clicked OFF again", $r[2] ?? [], true);
            $expect("{$tag} A after SAVE and reload", $r[3] ?? [], true);
            $check("{$tag} A the save went through", ($r[3]['saved'] ?? false) === true);
            $storedOk("{$tag} A", '0');
            // B. saved ON
            $seed('1');
            $r = $harness($width, 'load,click,save');
            $expect("{$tag} B saved ON, loaded", $r[0] ?? [], false);
            $expect("{$tag} B master clicked OFF", $r[1] ?? [], true);
            $expect("{$tag} B after SAVE and reload", $r[2] ?? [], true);
            $check("{$tag} B the save went through", ($r[2]['saved'] ?? false) === true);
            $storedOk("{$tag} B", '0');
        }
    }

    // C. every admin theme: the notes are drawn, in words, in that theme's accent.
    $seed('0');
    foreach (glob("$src/assets/adminthemes/*", GLOB_ONLYDIR) as $dir) {
        $useTheme(basename($dir));
        $r = $harness(1440, 'load');
        $expect("{$theme} 1440 C saved OFF, loaded", $r[0] ?? [], true);
    }
} catch (Throwable $e) {
    $check('the fixture ran to the end', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    if (getenv('SNAPSMACK_KEEP_SS1548')) echo "kept {$work}\n"; else $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ': every community control the master switch overrides says so in its own row, at once, and keeps its value (SS-1548)'
    . ($fails ? ' -- ' . count($fails) . ' failed' : '') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
