<?php
/**
 * SS-2061 regression: no SnapSmack login page answers at an address naming a
 * .php file.
 *
 * Sean, 28 December 2026: "login is only ever supposed to work for a slug and
 * auto reject any address ending with .php", "no SS login page should ever
 * respond to .php on the end". The refusal existed up to 0.7.764D and was
 * removed in 8b773fbc (0.7.765D), after which /snap-in.php showed the login
 * form and took passwords.
 *
 * Real MariaDB, real `php -S`, whole responses read. The router stands in for
 * the one .htaccess rule that matters, ^snap-in$ -> snap-in.php, and passes
 * PHP what Apache's mod_php passes (measured on Apache 2.4 with this install's
 * .htaccess, SS-2061 room report): REQUEST_URI as the browser sent it, and no
 * THE_REQUEST. A real file is served as itself, so /snap-in.php runs
 * snap-in.php directly, exactly as on Apache.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip without
 * it (room 9248).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);

// pdo_mysql, re-exec once if the default ini does not load it. Copied from
// tests/smackpress-keeps-albums-it-was-not-told-about-regression.php, which
// passes: the Windows php.exe here loads sqlite only, so without this every
// connection threw "could not find driver" and the test reported "mariadbd
// never answered" although the database was up. One re-exec, guarded by an
// environment flag so it can never loop.
if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_PDO_MYSQL_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n"
            . "      This test runs against real MariaDB and will not fall back to sqlite.\n");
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
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"
        . "      This test does not skip (room 9248). The durable fixture is\n"
        . "      C:\\snapsmack\\fixtures\\mariadb-11.4.14-winx64\\bin.\n");
    exit(1);
}
foreach ($needed as $exe) {
    if (!is_file($binDir . DIRECTORY_SEPARATOR . $exe)) {
        fwrite(STDERR, "FAIL: {$exe} is not in SNAPSMACK_MARIADB_BIN ({$binDir}).\n");
        exit(1);
    }
}
$binShell = static fn (string $exe): string => escapeshellarg($binDir . DIRECTORY_SEPARATOR . $exe);
$binRaw   = static fn (string $exe): string => $binDir . DIRECTORY_SEPARATOR . $exe;
$schemaPath = $root . '/database/schema/snapsmack_canonical.sql';

echo "SS-2061: no login page answers at an address ending .php\n";
echo "  real MariaDB, real php -S, whole responses read\n\n";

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
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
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

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2061-' . bin2hex(random_bytes(4));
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
$ownerPass = 'fixture-' . bin2hex(random_bytes(6));
$slug = 'zq' . bin2hex(random_bytes(5)) . '-door';

try {
    // --- database ---------------------------------------------------------------
    exec($binShell($needed[0]) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $dbPort
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $pipes = [];
    // Array form: no shell in between, so terminating the handle stops mariadbd
    // itself and no server is left running (tests/smackpress-keeps-albums-...).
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
                      [0 => ['file', $schemaPath, 'r'], 1 => ['file', $dbLog, 'a'], 2 => ['file', $dbLog, 'a']],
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
    foreach (['site_url' => $base, 'site_name' => 'SS-2061 fixture', 'active_skin' => 'stanley',
              'installed_at' => (string)time()] as $k => $v) { $set->execute([$k, $v]); }
    $pdo->prepare("INSERT INTO snap_users (id, username, email, password_hash, user_role) VALUES (1, 'owner', 'owner@example.test', ?, 'admin')")
        ->execute([password_hash($ownerPass, PASSWORD_BCRYPT)]);

    // --- site ---------------------------------------------------------------------
    @mkdir($siteDir, 0777, true);
    $copied = 0;
    foreach (glob($root . '/*.php') ?: [] as $f) { if (copy($f, $siteDir . '/' . basename($f))) $copied++; }
    foreach (['core', 'assets', 'skins/stanley'] as $d) {
        if (is_dir($root . '/' . $d)) $copied += $copyTree($root . '/' . $d, $siteDir . '/' . $d);
    }
    file_put_contents($siteDir . '/core/db.php',
        "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=site;charset=utf8mb4','root','{$password}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);\n");
    // The .htaccess rules that matter here: a real file is itself; /snap-in is
    // snap-in.php; any other single segment is index.php?name=. No THE_REQUEST:
    // mod_php does not pass one.
    file_put_contents($siteDir . '/router.php', <<<'PHP'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
// Apache decodes the path before it looks for the file, so /snap-in%2ephp
// runs snap-in.php; php -S does not, so the router decodes for it. PHP still
// sees the raw REQUEST_URI, exactly as under Apache.
$file = rawurldecode($path);
if ($file !== '/' && is_file(__DIR__ . $file)) {
    if ($file === $path) return false;
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . $file; require __DIR__ . $file; return true;
}
// Apache also runs a .php file when more path follows it (/snap-in.php/x is
// snap-in.php with PATH_INFO /x); php -S does not, so the router does that too.
if (preg_match('#^(/[^/]+\.php)(/.*)$#i', $file, $pm) && is_file(__DIR__ . $pm[1])) {
    $_SERVER['PATH_INFO'] = $pm[2];
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . $pm[1]; require __DIR__ . $pm[1]; return true;
}
if ($path === '/snap-in') { $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/snap-in.php'; require __DIR__ . '/snap-in.php'; return true; }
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

    /** One request, cookie-less, redirects not followed. */
    $http = static function (string $method, string $path, array $form = []) use ($base): array {
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => $method === 'POST' ? 'Content-Type: application/x-www-form-urlencoded' : '',
            'content' => $method === 'POST' ? http_build_query($form) : '',
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 60, 'ignore_errors' => true,
        ]]);
        $body = (string)@file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = 0;
        if (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) $status = (int)$m[1];
        $location = '';
        foreach ($head as $h) if (stripos($h, 'Location:') === 0) $location = trim(substr($h, 9));
        return ['status' => $status, 'body' => $body, 'location' => $location];
    };
    /** Does this response carry the login form? Its password box is the sign. */
    $hasLoginForm = static fn (array $r): bool =>
        preg_match('/<input[^>]+type="password"[^>]+name="password"|<input[^>]+name="password"[^>]+type="password"/i', $r['body']) === 1;
    $signIn = static fn (string $path): array =>
        $http('POST', $path, ['login_type' => 'password', 'username' => 'owner', 'password' => $ownerPass]);
    $signedIn = static fn (array $r): bool => in_array($r['status'], [302, 303], true)
        && $r['location'] !== '' && stripos($r['location'], 'snap-in') === false;

    // --- before a private address is chosen ------------------------------------------
    $r = $http('GET', 'snap-in');
    $check('control: /snap-in shows the login form', $r['status'] === 200 && $hasLoginForm($r), 'status ' . $r['status']);
    $r = $signIn('snap-in');
    $check('control: the owner can sign in at /snap-in', $signedIn($r), "status {$r['status']} location '{$r['location']}'");

    // /snap-in.php%20 and /snap-in.php. are left to tests/login-address-regression.php:
    // only Windows trims a trailing space or dot from a file name, and php -S
    // does not, so here they would never reach snap-in.php and could not fail.
    foreach (['snap-in.php', 'snap-in.php?key=anything', 'SNAP-IN.PHP', 'snap-in.Php', 'snap-in%2ephp', 'snap-in.ph%70',
              'snap-in.php/anything'] as $path) {
        $r = $http('GET', $path);
        $check("/{$path} shows no login form", !$hasLoginForm($r), 'status ' . $r['status']);
    }
    $r = $http('GET', 'snap-in.php');
    $check('/snap-in.php answers as a missing page (404), not a blank 403', $r['status'] === 404 && trim($r['body']) !== '',
           'status ' . $r['status'] . ', ' . strlen($r['body']) . ' bytes');
    $r = $signIn('snap-in%2ephp');
    $check('the right password posted to /snap-in%2ephp does not sign in', !$signedIn($r), "status {$r['status']} location '{$r['location']}'");
    $r = $signIn('snap-in.php');
    $check('the right password posted to /snap-in.php does not sign in', !$signedIn($r), "status {$r['status']} location '{$r['location']}'");

    // --- after a private address is chosen -------------------------------------------
    foreach (['login_slug' => $slug, 'login_slug_chosen_at' => '2026-12-28 10:00:00'] as $k => $v) { $set->execute([$k, $v]); }
    $r = $http('GET', $slug);
    $check('control: the chosen address shows the login form', $r['status'] === 200 && $hasLoginForm($r), 'status ' . $r['status']);
    foreach (['snap-in.php', 'snap-in', $slug . '.php'] as $path) {
        $r = $http('GET', $path);
        $check("after the choice, /{$path} shows no login form", !$hasLoginForm($r), 'status ' . $r['status']);
    }
    $r = $signIn('snap-in.php');
    $check('after the choice, the right password posted to /snap-in.php does not sign in', !$signedIn($r),
           "status {$r['status']} location '{$r['location']}'");
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach ([$web, $db] as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
