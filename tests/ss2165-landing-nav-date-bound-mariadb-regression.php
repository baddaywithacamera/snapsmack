<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2165 (SECAUDIT 065 A2). The landing page's navigation query binds the
 * current date as a parameter instead of writing it into the SQL. Nothing else
 * about the query changes: same table, same filter, same order.
 *
 * Executed on a real install: real MariaDB (the engine the fleet runs) loaded
 * from canonical by MariaDB's own client, the site copied to a scratch web
 * root and served by a real `php -S`, pages fetched over HTTP. It reads the
 * navigation index.php prints on the page (data-first / data-last / data-prev
 * / data-next) and compares it with the order worked out here from the rows:
 *   - the landing page and a single post link the same published posts, in
 *     the same order, as before;
 *   - a published post dated in the future is in none of those links;
 *   - a draft is in none of them.
 *
 * Before/after: set SNAPSMACK_SS2165_CONTROL_INDEX to a copy of the pre-fix
 * index.php (git show 4e6d1eb1b:index.php) and the same page checks run
 * against it; only the secondary source check is expected to fail there.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip: on a
 * machine without that fixture it FAILS.
 */

$root = dirname(__DIR__);

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_PDO_MYSQL_REEXEC=1');
    $code = 0;
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows'
    ? ['mariadb-install-db.exe', 'mariadbd.exe', 'mariadb.exe']
    : ['mariadb-install-db', 'mariadbd', 'mariadb'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binRaw = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;

$controlIndex = (string)getenv('SNAPSMACK_SS2165_CONTROL_INDEX');
if ($controlIndex !== '' && !is_file($controlIndex)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_SS2165_CONTROL_INDEX does not name a file.\n");
    exit(1);
}

echo "SS-2165: landing-page navigation, date bound as a parameter (real MariaDB, real php -S)\n";
if ($controlIndex !== '') echo "  CONTROL RUN: index.php from {$controlIndex}\n";
echo "\n";

$fails  = [];
$checks = 0;
$check  = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) { fwrite(STDERR, "FAIL: no local port ({$errstr})\n"); exit(1); }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                                           RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};
$copyTree = static function (string $from, string $to) use (&$copyTree): int {
    $n = 0;
    @mkdir($to, 0777, true);
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $item) {
        $dest = $to . DIRECTORY_SEPARATOR . $item->getFilename();
        if ($item->isDir()) { $n += $copyTree($item->getPathname(), $dest); }
        elseif (copy($item->getPathname(), $dest)) { $n++; }
    }
    return $n;
};

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2165-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$siteDir = $work . DIRECTORY_SEPARATOR . 'site';
$dbLog   = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webLog  = $work . DIRECTORY_SEPARATOR . 'php-server.log';
@mkdir($work, 0777, true);
$dbPort   = $freePort();
$webPort  = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null; $web = null;

$tag = bin2hex(random_bytes(4));
// id => [slug, date, status]. The future post has the highest id, so in
// "sort_order, id DESC" order it would be the top of the feed if it leaked.
$rows = [
    101 => ["oldest-{$tag}", '2020-01-01 10:00:00', 'published'],
    102 => ["middle-{$tag}", '2021-01-01 10:00:00', 'published'],
    103 => ["newest-{$tag}", '2022-01-01 10:00:00', 'published'],
    104 => ["draft-{$tag}",  '2022-06-01 10:00:00', 'draft'],
    105 => ["future-{$tag}", date('Y-m-d H:i:s', time() + 30 * 86400), 'published'],
];

try {
    // --- database ---------------------------------------------------------------
    exec(escapeshellarg($binRaw($needed[0])) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $dbPort
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $pipes = [];
    $db = proc_open([$binRaw($needed[1]), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $dbPort],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    if (!is_resource($db)) throw new RuntimeException('mariadbd did not start');
    $dsn = "mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4";
    $pdo = null;
    for ($i = 0; $i < 100 && $pdo === null; $i++) {
        try { $pdo = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if ($pdo === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $pdo->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $load = proc_open([$binRaw($needed[2]), '-h127.0.0.1', '-P' . $dbPort, '-uroot', '--batch', 'site'],
                      [0 => ['file', $root . '/database/schema/snapsmack_canonical.sql', 'r'],
                       1 => ['file', $dbLog, 'a'], 2 => ['file', $dbLog, 'a']],
                      $pipes, null, ['MYSQL_PWD' => $password] + getenv());
    $loadCode = 1;
    for ($i = 0; is_resource($load) && $i < 600; $i++) {
        $st = proc_get_status($load);
        if (!$st['running']) { $loadCode = (int)$st['exitcode']; break; }
        usleep(100000);
    }
    if (is_resource($load)) @proc_close($load);
    if ($loadCode !== 0) throw new RuntimeException('schema load failed; see ' . $dbLog);
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    $base = "http://127.0.0.1:{$webPort}/";
    $set = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    foreach (['site_url' => $base, 'site_name' => 'SS-2165 fixture', 'active_skin' => 'ss2165-legacy',
              'installed_at' => (string)time()] as $k => $v) { $set->execute([$k, $v]); }
    $pdo->exec("INSERT INTO snap_users (id, username, password_hash, user_role) VALUES (1, 'owner', 'x', 'admin')");
    $ins = $pdo->prepare("INSERT INTO snap_images (id, img_title, img_slug, img_date, img_file, img_status)
                          VALUES (?, ?, ?, ?, 'fixture.jpg', ?)");
    foreach ($rows as $id => [$slug, $date, $status]) { $ins->execute([$id, "Title {$slug}", $slug, $date, $status]); }

    // --- site ---------------------------------------------------------------------
    @mkdir($siteDir, 0777, true);
    $copied = 0;
    foreach (glob($root . '/*.php') ?: [] as $f) { if (copy($f, $siteDir . '/' . basename($f))) $copied++; }
    foreach (['core', 'assets', 'skins/stanley'] as $d) {
        if (is_dir($root . '/' . $d)) $copied += $copyTree($root . '/' . $d, $siteDir . '/' . $d);
    }
    if ($controlIndex !== '') copy($controlIndex, $siteDir . '/index.php');
    // Every shipped skin declares a cms_controller and leaves index.php before
    // the navigation query. A skin without one (an older or hand-made skin)
    // takes the photo path that runs it, so the fixture installs one: a
    // manifest with no controller, a head, and a layout that prints the title.
    $legacy = $siteDir . '/skins/ss2165-legacy';
    @mkdir($legacy, 0777, true);
    file_put_contents($legacy . '/manifest.json', json_encode(['name' => 'SS-2165 legacy fixture', 'version' => '1.0.0']));
    file_put_contents($legacy . '/skin-meta.php', "<!doctype html>\n<html><head><meta charset=\"utf-8\"><title>fixture</title></head>\n");
    file_put_contents($legacy . '/layout.php', "<h2 class=\"fixture-title\"><?php echo htmlspecialchars((string)\$img['img_title']); ?></h2>\n");
    // The options core/sample.db.php gives every real site.
    file_put_contents($siteDir . '/core/db.php',
        "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=site;charset=utf8mb4','root','{$password}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);\n");
    file_put_contents($siteDir . '/router.php', <<<'PHP'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
$_SERVER['THE_REQUEST'] = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . ($_SERVER['REQUEST_URI'] ?? '/') . ' HTTP/1.1';
$_GET['name'] = ltrim($path, '/');
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
PHP);
    $check('control: the site was copied to a scratch web root', $copied > 200, (string)$copied . ' files');

    $web = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1',
                      '-S', '127.0.0.1:' . $webPort, '-t', $siteDir, $siteDir . '/router.php'],
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog, 'w'], 2 => ['file', $webLog, 'a']], $pipes);
    if (!is_resource($web)) throw new RuntimeException('php -S did not start');
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $p = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($p) { fclose($p); $up = true; } else { usleep(150000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $webLog);

    $get = static function (string $path) use ($base): array {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'follow_location' => 0,
            'timeout' => 30, 'ignore_errors' => true]]);
        $body = (string)@file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) ? (int)$m[1] : 0;
        return [$status, $body];
    };
    // The navigation index.php prints, read back from the page.
    $nav = static function (string $body) use ($base): ?array {
        $out = [];
        foreach (['first', 'last', 'prev', 'next'] as $k) {
            if (!preg_match('/\sdata-' . $k . '="([^"]*)"/', $body, $m)) return null;
            $v = html_entity_decode($m[1], ENT_QUOTES);
            $out[$k] = str_starts_with($v, $base) ? substr($v, strlen($base)) : $v;
        }
        return $out;
    };
    $s = static fn (int $id): string => $rows[$id][0];

    // Expected from the rows: published, dated now or earlier, sort_order then id DESC.
    // Live feed (top first): 103, 102, 101. The future post 105 and draft 104 are out.
    [$status, $home] = $get('');
    $homeNav = $nav($home);
    $check('the landing page answers 200 and prints its navigation', $status === 200 && $homeNav !== null,
        "status {$status}; " . substr(strip_tags($home), 0, 200));
    $check('the landing page shows the newest live post, not the future-dated one',
        str_contains($home, "Title {$s(103)}") && !str_contains($home, "Title {$s(105)}"));
    $check('landing navigation links the same published posts in the same order (first=oldest, last=newest, prev=middle, no next)',
        $homeNav === ['first' => $s(101), 'last' => $s(103), 'prev' => $s(102), 'next' => ''], json_encode($homeNav));

    [$status, $mid] = $get($s(102));
    $midNav = $nav($mid);
    $check('a single post links its neighbours in the same order (prev=oldest, next=newest)',
        $status === 200 && $midNav === ['first' => $s(101), 'last' => $s(103), 'prev' => $s(101), 'next' => $s(103)],
        "status {$status}; " . json_encode($midNav));

    $all = $home . $mid;
    $check('the future-dated post is in none of the navigation links', !str_contains($all, $s(105)));
    $check('the draft is in none of the navigation links', !str_contains($all, $s(104)));

    [$status] = $get($s(105));
    $check('control: the future-dated post is not served at its own address', $status === 404, "status {$status}");

    $errors = is_file($webLog) ? (string)file_get_contents($webLog) : '';
    $check('the server log has no PHP fatal error or warning', !preg_match('/PHP (Fatal|Warning|Parse)/', $errors),
        substr($errors, 0, 400));
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

// Secondary, source only: the navigation query takes the date as a bound
// parameter. The page checks above are the evidence; this only catches the
// pattern coming back. The needle is assembled so this file cannot match it.
// It reads the index.php that was served, so a control run checks the pre-fix file.
$index = (string)file_get_contents($controlIndex !== '' ? $controlIndex : $root . '/index.php');
$quotedVar = "<= '" . '$' . "now_local'";
$check('secondary (source): index.php no longer writes the date into the navigation SQL',
    !str_contains($index, $quotedVar)
    && preg_match('/prepare\("SELECT id, img_slug FROM snap_images WHERE img_status = \'published\' AND img_date <= \? ORDER BY sort_order ASC, id DESC"\)/', $index) === 1);

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
