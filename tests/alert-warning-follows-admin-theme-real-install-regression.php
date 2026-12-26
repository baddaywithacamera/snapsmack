<?php
/**
 * SS-2160. The shared admin warning box (.alert-warning) takes its colours
 * from the active admin theme, keeps its words readable, and is marked as a
 * warning by its shape as well as its colour.
 *
 * Before: amber words on a fixed dark brown box in every theme, so on the
 * light admin themes it was a dark box on a light page. Sean, 25 Dec 2026:
 * controls in themes use theme colours.
 *
 * This test builds a throwaway site on a real MariaDB, signs the owner in,
 * and opens two admin pages that draw the box in Chromium
 * (tests/support/alert-warning-theme-harness.cjs):
 *   - Interaction (smack-community-settings.php) saved with COMMUNITY SYSTEM
 *     off: the COMMUNITY SYSTEM IS OFF box;
 *   - FTP (smack-ftp.php) on a PHP without the ftp extension: the FTP
 *     EXTENSION NOT AVAILABLE box.
 * For every drawn box it checks: the background is a see-through tint of the
 * theme's --accent; the border is the --accent; the words are the colour of
 * the page around the box; the left edge is thicker than the others; every
 * piece of text in the box reaches 4.5:1 against what is painted behind it;
 * nothing overflows. Dark (midnight-lime) and light (blue-skies) themes at
 * 1920, 1440 and 1024, then every admin theme at 1440.
 *
 * CONTROL: SS2160_SOURCE_ROOT=<dir> builds the site from another tree (a
 * `git archive` of 4e6d1eb1b, before this fix): it must FAIL there.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$src = rtrim(str_replace('\\', '/', (string)(getenv('SS2160_SOURCE_ROOT') ?: $root)), '/');
if (!is_file("$src/smack-community-settings.php")) { fwrite(STDERR, "FAIL: {$src} holds no smack-community-settings.php\n"); exit(1); }
$needs = array_filter(['pdo_mysql', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS2160_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2160_REEXEC=1');
    putenv('SNAPSMACK_SS2160_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2160_FLAGS'))));
if (extension_loaded('ftp')) { fwrite(STDERR, "FAIL: this PHP loads the ftp extension, so smack-ftp.php draws no warning box to measure.\n"); exit(1); }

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2160-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir($work, 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

// The pages, and words that identify the box each must draw.
$pages = [
    'smack-community-settings.php' => 'COMMUNITY SYSTEM IS OFF',
    'smack-ftp.php'                => 'FTP EXTENSION NOT AVAILABLE',
];
$lowest = INF;
$highest = 0.0;
$lowestAt = '';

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
    $pdo->exec('CREATE DATABASE ss2160 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2160'],
        [['file', "$src/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2160');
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
    foreach (['core', 'assets'] as $dir) $copy("$src/$dir", "$site/$dir");
    foreach (glob("$src/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2160;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    // The owner, already signed in. Exists only in this throwaway copy.
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'SS2160 FIXTURE', 'last_update_check' => '2099-01-01 00:00:00', 'community_enabled' => '0']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $harness = static function (int $width, string $page) use ($root, $base): array {
        $cmd = 'node ' . escapeshellarg("$root/tests/support/alert-warning-theme-harness.cjs") . ' '
            . escapeshellarg($base) . ' ' . $width . ' ' . escapeshellarg($page) . ' 2>&1';
        $raw = (string)shell_exec($cmd);
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('the browser harness printed no readings: ' . substr($raw, -400));
        return $json;
    };
    // The admin theme comes from the owner's account (snap_users.preferred_skin),
    // read once per session; every harness run is a fresh session.
    $theme = '';
    $useTheme = static function (string $slug) use ($pdo, $set, &$theme): void {
        $pdo->prepare('UPDATE snap_users SET preferred_skin=? WHERE id=9')->execute([$slug]);
        $set(['active_theme' => $slug]);
        $theme = $slug;
    };
    $near = static fn(?array $a, ?array $b, float $by = 3.0): bool => $a !== null && $b !== null
        && abs($a[0] - $b[0]) <= $by && abs($a[1] - $b[1]) <= $by && abs($a[2] - $b[2]) <= $by;
    $rgb = static fn(?array $c): string => $c === null ? 'none' : implode(',', array_map(static fn($v) => (string)round((float)$v, 2), $c));

    $measure = static function (string $label, array $r, string $words) use ($check, $near, $rgb, &$theme, &$lowest, &$highest, &$lowestAt): void {
        if (isset($r['error'])) { $check("{$label}: the browser step ran", false, $r['error']); return; }
        $check("{$label}: the page is drawn in the {$theme} admin theme", ($r['theme'] ?? '') === $theme, (string)($r['theme'] ?? ''));
        $check("{$label}: no script error on the page", ($r['errors'] ?? []) === [], implode(' | ', $r['errors'] ?? []));
        $boxes = $r['boxes'] ?? [];
        $mine = array_filter($boxes, static fn(array $b): bool => stripos((string)$b['text'], $words) !== false);
        $check("{$label}: the {$words} warning box is drawn", $mine !== [], (string)count($boxes) . ' boxes');
        $accent = $r['accent'] ?? null;
        foreach ($boxes as $i => $b) {
            $name = "{$label}: box " . ($i + 1) . ' "' . substr((string)$b['text'], 0, 32) . '"';
            $bg = $b['backgroundRgba'] ?? null;
            $check("{$name} background is a see-through tint of the theme accent",
                $bg !== null && $bg[3] > 0 && $bg[3] < 0.5 && $near($bg, $accent),
                $rgb($bg) . ' vs accent ' . $rgb($accent));
            $check("{$name} border is the theme accent", $near($b['borderTop'] ?? null, $accent) && $near($b['borderLeft'] ?? null, $accent),
                $rgb($b['borderTop'] ?? null) . ' vs ' . $rgb($accent));
            $check("{$name} words are the theme's page text colour", ($b['colour'] ?? 'x') === ($b['parentColour'] ?? 'y'),
                ($b['colour'] ?? '') . ' vs ' . ($b['parentColour'] ?? ''));
            $check("{$name} left edge is thicker than the rest (a warning by shape, not colour alone)",
                ($b['borderLeftWidth'] ?? 0) >= ($b['borderTopWidth'] ?? 0) + 3,
                ($b['borderLeftWidth'] ?? '') . ' vs ' . ($b['borderTopWidth'] ?? ''));
            $check("{$name} does not overflow", ($b['overflow'] ?? true) === false);
            $texts = $b['texts'] ?? [];
            $check("{$name} has words to read", $texts !== []);
            foreach ($texts as $t) {
                $c = (float)$t['contrast'];
                $raw = (float)($t['contrastRaw'] ?? -1);
                if ($c < $lowest) { $lowest = $c; $lowestAt = "{$theme} {$t['tag']}"; }
                if ($c > $highest) $highest = $c;
                $check("{$name} <{$t['tag']}> text contrast {$c}:1 is at least 4.5:1", $raw >= 4.5, (string)$t['colour'] . ' raw ' . $raw);
            }
        }
    };

    foreach (['midnight-lime' => 'dark', 'blue-skies' => 'light'] as $slug => $tone) {
        $useTheme($slug);
        foreach ([1920, 1440, 1024] as $width) {
            foreach ($pages as $page => $words) $measure("{$slug} ({$tone}) {$width} {$page}", $harness($width, $page), $words);
        }
    }
    foreach (glob("$src/assets/adminthemes/*", GLOB_ONLYDIR) as $dir) {
        $useTheme(basename($dir));
        foreach ($pages as $page => $words) $measure("{$theme} 1440 {$page}", $harness(1440, $page), $words);
    }
    // An expired fleet address with no spokes renders a link inside the warning.
    // Measure it in every theme: the theme's default link can be much lighter
    // than the warning text on a tinted background.
    $set([
        'multisite_role' => 'hub',
        'login_slug' => 'fixture-login-address',
        'login_slug_chosen_at' => gmdate('Y-m-d H:i:s'),
        'fleet_login_enabled' => '1',
        'fleet_login_due_at' => (string)(time() - 3600),
    ]);
    foreach (glob("$src/assets/adminthemes/*", GLOB_ONLYDIR) as $dir) {
        $useTheme(basename($dir));
        $page = 'smack-fleet-settings.php';
        $measure("{$theme} 1440 {$page}", $harness(1440, $page), 'The fleet login address expired');
    }
    echo "contrast across every theme: lowest {$lowest}:1 ({$lowestAt}), highest {$highest}:1\n";
} catch (Throwable $e) {
    $check('the fixture ran to the end', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    if (getenv('SNAPSMACK_KEEP_SS2160')) echo "kept {$work}\n"; else $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ': the admin warning box follows the active admin theme and stays readable (SS-2160)'
    . ($fails ? ' -- ' . count($fails) . ' failed' : '') . "\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
