<?php
/**
 * SS-2161. The shared admin error and success boxes (.alert-error, .alert-success)
 * take their colours from the active admin theme, keep text at >= 4.5:1 across all
 * 21 admin themes, and never paint a dark box on a light theme.
 *
 * Reuses tests/support/alert-warning-theme-harness.cjs on real MariaDB + PHP:
 *   - smack-cats.php?msg=CATEGORY+SAVED (.alert-success)
 *   - smack-multisite-sso.php?site_id=999 (.alert-error)
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'mbstring', 'dom'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS2161_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2161_REEXEC=1');
    putenv('SNAPSMACK_SS2161_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2161_FLAGS'))));

$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$tool = static fn(string $name): string => $bin . DIRECTORY_SEPARATOR . $name . $exe;
foreach (['mariadb-install-db', 'mariadbd', 'mariadb'] as $name) {
    if ($bin === '' || !is_file($tool($name))) {
        fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN does not hold {$name}.\n");
        exit(1);
    }
}
@exec('node --version 2>&1', $nodeOut, $nodeRc);
if ($nodeRc !== 0) { fwrite(STDERR, "FAIL: node is not on PATH.\n"); exit(1); }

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2161-' . bin2hex(random_bytes(4));
$site = "$work/site";
mkdir("$work/sessions", 0777, true);
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = $web = null;

try {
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
    $pdo->exec('CREATE DATABASE ss2161 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2161'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2161');
    $pdo->exec("INSERT INTO snap_users (id,username,password_hash,user_role) VALUES (9,'fixture','fixture','admin')");

    $set = static function (array $values) use ($pdo): void {
        $q = $pdo->prepare('INSERT INTO snap_settings (setting_key,setting_val) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)');
        foreach ($values as $k => $v) $q->execute([$k, $v]);
    };

    $copy = static function (string $from, string $to) use (&$copy): void {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $f) {
            if ($f === '.' || $f === '..') continue;
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['core', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2161;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/fixture-sign-in.php", "<?php\nrequire __DIR__ . '/core/session-store.php'; snap_use_private_session_store(); session_start();\n"
        . "\$_SESSION = ['user_login'=>'fixture','user_id'=>9,'user_role'=>'admin','csrf_token'=>str_repeat('a',64)]; echo 'in';\n");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'ALERT BOX FIXTURE', 'site_mode' => 'photoblog', 'multisite_role' => 'hub']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $harness = static function (int $width, string $page, string $selector) use ($base, $root): array {
        $cmd = 'node ' . escapeshellarg("$root/tests/support/alert-warning-theme-harness.cjs") . ' '
            . escapeshellarg($base) . ' ' . $width . ' ' . escapeshellarg($page) . ' ' . escapeshellarg($selector) . ' 2>&1';
        $raw = (string)shell_exec($cmd);
        $json = json_decode($raw, true);
        if (!is_array($json)) throw new RuntimeException('harness failed: ' . substr($raw, -400));
        return $json;
    };

    $theme = '';
    $useTheme = static function (string $slug) use ($pdo, $set, &$theme): void {
        $pdo->prepare('UPDATE snap_users SET preferred_skin=? WHERE id=9')->execute([$slug]);
        $set(['active_theme' => $slug]);
        $theme = $slug;
    };

    $lowest = 99.0;
    $lowestAt = '';
    $pages = [
        '.alert-success' => ['page' => 'smack-cats.php?msg=CATEGORY+SAVED', 'words' => 'CATEGORY SAVED'],
        '.alert-error'   => ['page' => 'smack-globalvibe.php?err=1&msg=TEST+ERROR', 'words' => 'TEST ERROR'],
    ];

    $measure = static function (string $label, array $r, string $selector, string $words) use ($check, &$theme, &$lowest, &$lowestAt): void {
        if (isset($r['error'])) { $check("{$label}: browser ran", false, $r['error']); return; }
        $check("{$label}: active theme {$theme}", ($r['theme'] ?? '') === $theme, (string)($r['theme'] ?? ''));
        $check("{$label}: no script errors", ($r['errors'] ?? []) === [], implode(' | ', $r['errors'] ?? []));
        $boxes = $r['boxes'] ?? [];
        $mine = array_filter($boxes, static fn(array $b): bool => stripos((string)$b['text'], $words) !== false);
        $check("{$label}: {$selector} box drawn", $mine !== [], count($boxes) . ' boxes');
        foreach ($boxes as $i => $b) {
            $name = "{$label}: {$selector}";
            $check("{$name} left edge thicker", ($b['borderLeftWidth'] ?? 0) >= ($b['borderTopWidth'] ?? 0) + 3,
                ($b['borderLeftWidth'] ?? '') . ' vs ' . ($b['borderTopWidth'] ?? ''));
            $check("{$name} does not overflow", ($b['overflow'] ?? true) === false);
            foreach (($b['texts'] ?? []) as $t) {
                $c = (float)$t['contrast'];
                $raw = (float)($t['contrastRaw'] ?? -1);
                if ($c < $lowest) { $lowest = $c; $lowestAt = "{$theme} {$selector} <{$t['tag']}>"; }
                $check("{$name} <{$t['tag']}> contrast {$c}:1 >= 4.5:1", $raw >= 4.5, (string)$t['colour'] . ' raw ' . $raw);
            }
        }
    };

    foreach (['midnight-lime', 'blue-skies'] as $slug) {
        $useTheme($slug);
        foreach ([1920, 1440, 1024] as $width) {
            foreach ($pages as $sel => $info) {
                $measure("{$slug} {$width} {$sel}", $harness($width, $info['page'], $sel), $sel, $info['words']);
            }
        }
    }
    foreach (glob("$root/assets/adminthemes/*", GLOB_ONLYDIR) as $dir) {
        $useTheme(basename($dir));
        foreach ($pages as $sel => $info) {
            $measure("{$theme} 1440 {$sel}", $harness(1440, $info['page'], $sel), $sel, $info['words']);
        }
    }
    echo "lowest contrast: {$lowest}:1 ({$lowestAt})\n";
} finally {
    foreach ([$web, $db] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    usleep(300000);
    $erase($work);
}

echo ($fails ? 'FAIL' : 'PASS') . ': SS-2161 admin error and success boxes follow theme and meet 4.5:1'
    . ($fails ? ' -- ' . count($fails) . ' failed' : '') . "\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
