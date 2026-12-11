<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1876. A site's private login address (SS-1677) must never be told to a
 * visitor who is not logged in. Sean, 9 Dec: "if your slug isn't in the code
 * it cripples attackers right out of the gate" -- not in a redirect, a link,
 * page source or an error.
 *
 * WHAT WAS WRONG, read at dev bbf00db90: once an address was chosen,
 *  - core/auth-smack.php's login gate answered ANY admin page requested
 *    without a session with a 302 whose Location was the private address;
 *  - logout (logout.php and ?logout) sent everyone to smack-admin.php, so
 *    the same gate leaked it one hop later;
 *  - smack-2fa-verify.php, with no pending login, redirected to it;
 *  - password-reset.php printed it in three "Back to login" links;
 *  - sso.php's failure page printed it as "LOG IN MANUALLY".
 *
 * HOW THIS CHECKS IT: real MariaDB (the canonical schema), a copy of the
 * site, and a real `php -S` server with a router standing in for the
 * .htaccess rules. A random private address is chosen in the database, then
 * every no-login path is requested with NO cookie, and the WHOLE response --
 * status line, every header, the body -- is searched for the address. Two
 * controls prove the search can find it: the chosen address itself serves the
 * login page, and the address appears in what the database hands back.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip without
 * it, by PM ruling (room 9248).
 *
 * NOT CHECKED here: Apache's own rewrite rules (the router copies the ones
 * that matter), and the owner's full password + 2FA sign-in.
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

echo "SS-1876: the private login address is never told to an anonymous visitor\n";
echo "  real MariaDB, real php -S, whole responses searched\n\n";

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

// The private address: random each run, so nothing else on the page can
// match it by accident, and a needle no file in the repository contains.
$slug = 'zq' . bin2hex(random_bytes(6)) . '-door';

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1876-' . bin2hex(random_bytes(4));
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
    foreach ([
        'site_url' => $base, 'site_name' => 'SS-1876 fixture', 'active_skin' => 'stanley',
        'login_slug' => $slug, 'login_slug_chosen_at' => '2026-12-09 10:00:00',
        'installed_at' => (string)time(),
    ] as $k => $v) { $set->execute([$k, $v]); }
    $pdo->exec("INSERT INTO snap_users (id, username, password_hash, user_role) VALUES (1, 'owner', 'x', 'admin')");
    $stored = (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'login_slug'")->fetchColumn();
    $check('control: the database holds the chosen private address', $stored === $slug, $stored);

    // --- site ---------------------------------------------------------------------
    @mkdir($siteDir, 0777, true);
    $copied = 0;
    foreach (glob($root . '/*.php') ?: [] as $f) { if (copy($f, $siteDir . '/' . basename($f))) $copied++; }
    foreach (['core', 'assets', 'skins/stanley'] as $d) {
        if (is_dir($root . '/' . $d)) $copied += $copyTree($root . '/' . $d, $siteDir . '/' . $d);
    }
    file_put_contents($siteDir . '/core/db.php',
        // Shaped like core/sample.db.php: constants first, then the connection.
        "<?php\nrequire_once __DIR__ . '/constants.php';\n\$pdo = new PDO('mysql:host=127.0.0.1;port={$dbPort};dbname=site;charset=utf8mb4','root','{$password}',"
        . "[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);\n");
    // The router stands in for the .htaccess rules that matter here: a real
    // file is served as itself; /snap-in, /app and /oauth/* go where the
    // template sends them; any other single-segment path is index.php?name=.
    file_put_contents($siteDir . '/router.php', <<<'PHP'
<?php
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) return false;
$_SERVER['THE_REQUEST'] = ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . ($_SERVER['REQUEST_URI'] ?? '/') . ' HTTP/1.1';
if ($path === '/snap-in') { $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/snap-in.php'; require __DIR__ . '/snap-in.php'; return true; }
if ($path === '/app' || $path === '/app/') { $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/smack-app.php'; require __DIR__ . '/smack-app.php'; return true; }
if (preg_match('#^/oauth/(authorize|token|revoke)$#', $path, $m)) {
    $_GET['route'] = 'oauth/' . $m[1];
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/pixelfed-api.php';
    require __DIR__ . '/pixelfed-api.php';
    return true;
}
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

    /** One anonymous request: no cookie, redirects NOT followed. Returns the whole response as text. */
    $get = static function (string $path, array $headers = []) use ($base): array {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'header' => implode("\r\n", $headers), 'follow_location' => 0,
            'max_redirects' => 0, 'timeout' => 30, 'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = 0;
        if (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) $status = (int)$m[1];
        return ['status' => $status, 'whole' => implode("\n", $head) . "\n\n" . (string)$body, 'head' => $head];
    };

    // --- the paths an anonymous visitor can request -------------------------------
    $paths = [
        'smack-admin.php'                 => 'an admin page with no session',
        'smack-dashboard.php'             => 'another admin page with no session',
        'smack-settings.php'              => 'the settings page with no session',
        'smack-login-address.php'         => 'the login-address page itself with no session',
        'smack-admin.php?logout=1'        => 'logout through the admin gate with no session',
        'logout.php'                      => 'logout.php with no session',
        'smack-2fa-verify.php'            => 'the 2FA page with no pending login',
        'password-reset.php'              => 'the password-reset page',
        'sso.php?token=not-a-real-token'  => 'a failed SSO',
        'app'                             => 'the app doorway with no session',
        'oauth/authorize?client_id=x&response_type=code&redirect_uri=x' => 'the OAuth consent page with no session',
        'snap-in'                         => 'the old shared login address',
        'snap-in.php'                     => 'the old login file',
        'break-glass.php'                 => 'the break-glass page',
        'no-such-page-ss1876'             => 'an ordinary missing page',
    ];
    foreach ($paths as $path => $what) {
        $r = $get($path);
        $leak = stripos($r['whole'], $slug) !== false;
        $fatal = preg_match('/Fatal error|Parse error|Uncaught/i', $r['whole']) === 1;
        $check("{$what} (/{$path}) does not contain the address", !$leak && $r['status'] > 0,
               'status ' . $r['status'] . ($leak ? ', ADDRESS FOUND in the response' : '') . ($r['status'] === 0 ? ', no answer' : ''));
        $check("{$what} (/{$path}) answers without a PHP error", !$fatal, substr(strip_tags($r['whole']), 0, 300));
    }
    $xhr = $get('smack-admin.php', ['X-Requested-With: XMLHttpRequest']);
    $check('an admin XHR with no session gets 401 and no address',
           $xhr['status'] === 401 && stripos($xhr['whole'], $slug) === false, 'status ' . $xhr['status']);

    // What the fix promised, beyond not leaking.
    $admin = $get('smack-admin.php');
    $check('an admin page with no session answers as a missing page (404), not a redirect',
           $admin['status'] === 404, 'status ' . $admin['status']);
    $two = $get('smack-2fa-verify.php');
    $check('the 2FA page with no pending login answers as a missing page (404)',
           $two['status'] === 404, 'status ' . $two['status']);
    $app = $get('app');
    $check('the app doorway says to sign in first (401), without naming the address',
           $app['status'] === 401 && stripos($app['whole'], 'Sign in first') !== false, 'status ' . $app['status']);

    // Control: the address the visitors above never saw IS the login. This also
    // proves the search above would have found a leak: this response is the
    // login page reached through that address.
    $login = $get($slug);
    $check('control: the chosen private address serves the login page', $login['status'] === 200
           && preg_match('/<form[^>]+method="POST"/i', $login['whole']) === 1, 'status ' . $login['status']);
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
