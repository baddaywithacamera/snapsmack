<?php
/**
 * SS-2154. SLICKR: turning ENABLE CALENDAR PANEL off hides the C button and
 * the calendar panel; turning it on shows them, measured at 1920, 1440, 1024.
 *
 * FAILS without SNAPSMACK_MARIADB_BIN or node rather than skipping.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$needs = array_filter(['pdo_mysql', 'gd', 'curl', 'mbstring'], static fn(string $x): bool => !extension_loaded($x));
$flags = [];
foreach ($needs as $extension) array_push($flags, '-d', "extension={$extension}");
if ($needs && getenv('SNAPSMACK_SS2154_REEXEC') !== '1') {
    putenv('SNAPSMACK_SS2154_REEXEC=1');
    putenv('SNAPSMACK_SS2154_FLAGS=' . implode(' ', $flags));
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $code);
    exit($code);
}
if ($needs) { fwrite(STDERR, 'FAIL: PHP lacks ' . implode(', ', $needs) . "\n"); exit(1); }
$flags = array_values(array_filter(explode(' ', (string)getenv('SNAPSMACK_SS2154_FLAGS'))));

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

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2154-' . bin2hex(random_bytes(4));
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
    $pdo->exec('CREATE DATABASE ss2154 CHARACTER SET utf8mb4');
    $load = proc_open([$tool('mariadb'), '-h127.0.0.1', "-P{$dbPort}", '-uroot', '--batch', 'ss2154'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], ['file', "$work/db.log", 'a'], ['file', "$work/db.log", 'a']],
        $p, null, ['MYSQL_PWD' => $secret] + getenv());
    if (proc_close($load) !== 0) throw new RuntimeException('the schema did not load');
    $pdo->exec('USE ss2154');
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
    foreach (['core', 'skins', 'assets'] as $dir) $copy("$root/$dir", "$site/$dir");
    foreach (glob("$root/*.php") as $f) copy($f, "$site/" . basename($f));
    if (is_file("$root/smack-sw.js")) copy("$root/smack-sw.js", "$site/smack-sw.js");
    file_put_contents("$site/core/db.php", "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=ss2154;charset=utf8mb4','root','{$secret}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents("$site/fixture-router.php", "<?php\n\$path = (string)parse_url((string)\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\n"
        . "if (\$path !== '/' && is_file(__DIR__ . \$path)) return false;\n"
        . "\$_SERVER['PATH_INFO'] = \$path; \$_SERVER['SCRIPT_NAME'] = '/index.php'; \$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';\n"
        . "chdir(__DIR__); require __DIR__ . '/index.php';\n");

    @mkdir("$site/img_uploads/seed/thumbs", 0777, true);
    $img = imagecreatetruecolor(1200, 800);
    imagefill($img, 0, 0, imagecolorallocate($img, 60, 100, 140));
    imagejpeg($img, "$site/img_uploads/seed/1.jpg", 80);
    imagejpeg($img, "$site/img_uploads/seed/thumbs/1.jpg", 80);
    $pdo->exec("INSERT INTO snap_images (img_title,img_slug,img_file,img_thumb_square,img_thumb_aspect,img_status,img_date,img_width,img_height) VALUES ('Seed 1','seed-1','img_uploads/seed/1.jpg','img_uploads/seed/thumbs/1.jpg','img_uploads/seed/thumbs/1.jpg','published',DATE_SUB(NOW(), INTERVAL 1 DAY),1200,800)");

    $webPort = $port();
    $base = "http://127.0.0.1:{$webPort}/";
    $set(['site_url' => $base, 'site_name' => 'SLICKR CALENDAR FIXTURE', 'site_mode' => 'photoblog', 'active_skin' => 'slickr', 'archive_layout' => 'justified', 'archive_calendar_enabled' => '0', 'archive_calendar_default_open' => '1']);
    $web = proc_open(array_merge([PHP_BINARY], $flags, ['-d', 'display_errors=0', '-d', 'memory_limit=512M',
        '-S', "127.0.0.1:{$webPort}", '-t', $site, "$site/fixture-router.php"]), [['file', $null, 'r'], ['file', "$work/web.log", 'w'], ['file', "$work/web.log", 'a']], $p, $site);
    for ($i = 0; $i < 80; $i++) { if ($s = @fsockopen('127.0.0.1', $webPort, $n, $e, 0.3)) { fclose($s); break; } usleep(150000); }

    $runBrowser = static function (array $cases) use ($work): array {
        $in = "$work/cases.json";
        file_put_contents($in, json_encode($cases));
        $harness = __DIR__ . '/support/ss2154-slickr-calendar-harness.cjs';
        $cmd = 'node ' . escapeshellarg($harness) . ' ' . escapeshellarg($in) . ' 2>&1';
        exec($cmd, $out, $rc);
        if ($rc !== 0) throw new RuntimeException('browser harness failed: ' . implode("\n", $out));
        $decoded = json_decode(implode("\n", $out), true);
        if (!is_array($decoded)) throw new RuntimeException('invalid harness JSON');
        return $decoded;
    };

    $widths = [1920, 1440, 1024];
    $routes = ['landing' => $base, 'archive' => $base . 'archive'];

    // Phase 1: OFF (even with archive_calendar_default_open=1 and open cookie)
    $offCases = [];
    foreach ($widths as $w) {
        foreach ($routes as $rk => $url) {
            $offCases[] = ['id' => "off_{$rk}_{$w}", 'url' => $url, 'width' => $w, 'cookie' => 'open', 'click' => false];
        }
    }
    $offSeen = $runBrowser($offCases);
    foreach ($offCases as $c) {
        $id = $c['id'];
        $s = $offSeen[$id] ?? [];
        $init = $s['initial'] ?? [];
        $check("{$id}: no page errors", ($s['errors'] ?? ['x']) === [], json_encode($s['errors'] ?? []));
        $check("{$id}: calendar toggle button hidden", ($init['buttons'] ?? -1) === 0, json_encode($init));
        $check("{$id}: calendar panel absent", ($init['panel'] ?? true) === false, json_encode($init));
        $check("{$id}: smackCalendar engine not loaded", ($init['hasApi'] ?? true) === false, json_encode($init));
    }

    // Phase 2: ON (archive_calendar_enabled=1, archive_calendar_default_open=0)
    $set(['archive_calendar_enabled' => '1', 'archive_calendar_default_open' => '0']);
    $onCases = [];
    foreach ($widths as $w) {
        foreach ($routes as $rk => $url) {
            $onCases[] = ['id' => "on_{$rk}_{$w}", 'url' => $url, 'width' => $w, 'cookie' => '', 'click' => true];
        }
    }
    $onSeen = $runBrowser($onCases);
    foreach ($onCases as $c) {
        $id = $c['id'];
        $s = $onSeen[$id] ?? [];
        $init = $s['initial'] ?? [];
        $after = $s['afterClick'] ?? [];
        $check("{$id}: no page errors", ($s['errors'] ?? ['x']) === [], json_encode($s['errors'] ?? []));
        $check("{$id}: calendar toggle button visible", ($init['buttons'] ?? 0) === 1 && ($init['btnVisible'] ?? false) === true, json_encode($init));
        $check("{$id}: click opens calendar panel in viewport", ($after['panel'] ?? false) === true && ($after['classOpen'] ?? false) === true && ($after['inView'] ?? false) === true, json_encode($after));
    }
} finally {
    if ($web) proc_terminate($web);
    if ($db) proc_terminate($db);
    $erase($work);
}

echo "\n{$checks} checks, " . count($fails) . " failed.\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
