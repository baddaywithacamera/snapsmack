<?php
declare(strict_types=1);
/**
 * SS-2207 regression: SMACK CENTRAL's Sign out ends the session the owner is
 * signed in with.
 *
 * sc-logout.php started the session without SMACK CENTRAL's own session
 * settings, so it ended a different, empty session and the signed-in one
 * stayed valid. It now opens the session as sc-auth.php and sc-login.php do.
 *
 * Real MariaDB, SMACK CENTRAL's own folder copied whole, real `php -S`, whole
 * responses read, redirects not followed. The account has an authenticator,
 * so both sign-in steps run.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip without
 * it (room 9248).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
    if (getenv('SNAPSMACK_SC_SIGNOUT_REEXEC') === '1') {
        fwrite(STDERR, "FAIL: pdo_mysql is not available even with -d extension=pdo_mysql.\n");
        exit(1);
    }
    putenv('SNAPSMACK_SC_SIGNOUT_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__), $status);
    exit($status);
}

$source  = dirname(__DIR__);
$bin     = (string)getenv('SNAPSMACK_MARIADB_BIN');
$windows = PHP_OS_FAMILY === 'Windows';
$suffix  = $windows ? '.exe' : '';
$tmp     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2207-sc-' . bin2hex(random_bytes(6));
$pool    = [];
$fails   = [];
$checks  = 0;
$check   = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$port = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    if (!$s) throw new RuntimeException('no loopback port');
    $n = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr((string)strrchr($n, ':'), 1);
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
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) { $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname()); }
    @rmdir($path);
};

echo "SS-2207: SMACK CENTRAL Sign out ends the signed-in session\n";
echo "  real MariaDB, real php -S, whole responses read\n\n";

try {
    // --- database ----------------------------------------------------------------
    $installer = $bin . DIRECTORY_SEPARATOR . 'mariadb-install-db' . $suffix;
    $daemon    = $bin . DIRECTORY_SEPARATOR . 'mariadbd' . $suffix;
    if ($bin === '' || !is_file($installer) || !is_file($daemon)) {
        throw new RuntimeException('SNAPSMACK_MARIADB_BIN is not set to the MariaDB fixture binaries; this test does not skip');
    }
    mkdir($tmp . '/db', 0700, true);
    $dbPort  = $port();
    $webPort = $port();
    $dbPass  = $windows ? bin2hex(random_bytes(20)) : '';
    $log     = $tmp . '/fixture.log';
    $io      = [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
    $install = [$installer, '--datadir=' . $tmp . '/db'];
    $install = $windows
        ? array_merge($install, ['--port=' . $dbPort, '--password=' . $dbPass, '--silent'])
        : array_merge($install, ['--auth-root-authentication-method=normal', '--skip-test-db']);
    $p = proc_open($install, $io, $pipes);
    if (!is_resource($p)) throw new RuntimeException('mariadb-install-db could not start');
    fclose($pipes[0]);
    if (proc_close($p) !== 0) throw new RuntimeException('mariadb-install-db failed; see ' . $log);
    $cmd = $windows
        ? [$daemon, '--defaults-file=' . $tmp . '/db/my.ini']
        : [$daemon, '--no-defaults', '--datadir=' . $tmp . '/db', '--port=' . $dbPort, '--socket=' . $tmp . '/db.sock'];
    $p = proc_open(array_merge($cmd, ['--bind-address=127.0.0.1']), $io, $pipes);
    if (!is_resource($p)) throw new RuntimeException('mariadbd could not start');
    fclose($pipes[0]);
    $pool[] = $p;
    $db = null;
    for ($i = 0; $i < 100 && $db === null; $i++) {
        try { $db = new PDO("mysql:host=127.0.0.1;port={$dbPort};charset=utf8mb4", 'root', $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (PDOException $e) { usleep(100000); }
    }
    if ($db === null) throw new RuntimeException('mariadbd never answered; see ' . $log);
    $db->exec('CREATE DATABASE `central` CHARACTER SET utf8mb4');
    $db->exec('USE `central`');
    // The canonical Central schema, not a hand-written copy of it.
    $schema = (string)file_get_contents($source . '/smack-central/schemas/sc-smackcent-canonical.sql');
    foreach (['sc_admin_users', 'sc_admin_totp', 'sc_settings'] as $table) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`\s*\(.*?\) ENGINE=[^;]+;/s', $schema, $m)) {
            throw new RuntimeException("table {$table} is missing from the Central canonical schema");
        }
        $db->exec($m[0]);
    }

    // --- SMACK CENTRAL, laid out as on the host ------------------------------------
    $www = $tmp . '/www';
    $copied = $copyTree($source . '/smack-central', $www . '/smack-central');
    file_put_contents($www . '/smack-central/sc-config.php', '<?php'
        . "\ndefine('SC_DB_HOST', '127.0.0.1;port={$dbPort}');"
        . "\ndefine('SC_DB_NAME', 'central');"
        . "\ndefine('SC_DB_USER', 'root');"
        . "\ndefine('SC_DB_PASS', " . var_export($dbPass, true) . ');'
        . "\ndefine('SC_SESSION_NAME', 'sc_signin_fixture');"
        . "\n");
    $check('control: SMACK CENTRAL was copied whole', $copied > 20 && is_file($www . '/smack-central/sc-logout.php'), "{$copied} files");

    // An owner with an authenticator, so both sign-in steps run.
    require_once $www . '/smack-central/sc-config.php';
    require_once $source . '/smack-central/sc-totp.php';
    $ownerPass = bin2hex(random_bytes(12));
    $db->prepare('INSERT INTO sc_admin_users (id, username, password_hash) VALUES (1, ?, ?)')
        ->execute(['fixture-owner', password_hash($ownerPass, PASSWORD_DEFAULT)]);
    $secret = totp_generate_secret();
    $recovery = sc_totp_enroll($db, 1, $secret, totp_code($secret));
    $check('control: the owner has an authenticator and recovery codes', is_array($recovery) && count($recovery) === 8);

    $p = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1',
                    '-S', "127.0.0.1:{$webPort}", '-t', $www], $io, $pipes);
    if (!is_resource($p)) throw new RuntimeException('php -S could not start');
    fclose($pipes[0]);
    $pool[] = $p;
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $c = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($c) { fclose($c); $up = true; } else { usleep(100000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $log);

    $base = "http://127.0.0.1:{$webPort}";
    /** One request, redirects not followed; keeps the session cookie it is handed. */
    $http = static function (string $method, string $path, string &$cookie, array $form = []) use ($base): array {
        $ctx = stream_context_create(['http' => [
            'method' => $method,
            'header' => ($cookie !== '' ? "Cookie: {$cookie}\r\n" : '')
                      . ($method === 'POST' ? "Content-Type: application/x-www-form-urlencoded\r\n" : ''),
            'content' => $method === 'POST' ? http_build_query($form) : '',
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 60, 'ignore_errors' => true,
        ]]);
        $body = (string)@file_get_contents($base . $path, false, $ctx);
        $status = 0; $location = '';
        foreach ($http_response_header ?? [] as $h) {
            if ($status === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $status = (int)$m[1];
            if (stripos($h, 'Location:') === 0) $location = trim(substr($h, 9));
            if (preg_match('/^Set-Cookie:\s*(sc_signin_fixture=[^;]+)/i', $h, $m)) $cookie = $m[1];
        }
        preg_match('/name="csrf" value="([0-9a-f]{64})"/', $body, $t);
        return ['status' => $status, 'body' => $body, 'location' => $location, 'csrf' => $t[1] ?? ''];
    };
    /** Resolve a Location against the address that sent it, as a browser does. */
    $resolve = static function (string $from, string $location): string {
        if ($location === '' || $location[0] === '/') return (string)parse_url($location, PHP_URL_PATH);
        $dir = substr((string)parse_url($from, PHP_URL_PATH), 0, strrpos((string)parse_url($from, PHP_URL_PATH), '/') + 1);
        $parts = [];
        foreach (explode('/', $dir . (string)parse_url($location, PHP_URL_PATH)) as $seg) {
            if ($seg === '..') array_pop($parts); elseif ($seg !== '.') $parts[] = $seg;
        }
        return implode('/', $parts);
    };
    $hasPasswordForm = static fn (array $r): bool => preg_match('/<input[^>]+type="password"[^>]+name="password"/i', $r['body']) === 1;
    $hasCodeForm     = static fn (array $r): bool => str_contains($r['body'], 'name="factor_code"');

    // --- sign in, as the owner does today ----------------------------------------
    $cookie = '';
    $r = $http('GET', '/smack-central/sc-login.php', $cookie);
    $check('control: the sign-in form is served', $r['status'] === 200 && $hasPasswordForm($r) && $r['csrf'] !== '', 'status ' . $r['status']);
    $r = $http('POST', '/smack-central/sc-login.php?next=sc-account-security.php', $cookie,
        ['csrf' => $r['csrf'], 'username' => 'fixture-owner', 'password' => $ownerPass]);
    $check('control: the right password asks for the authenticator code', $r['status'] === 200 && $hasCodeForm($r), 'status ' . $r['status']);
    $r = $http('POST', '/smack-central/sc-login.php?next=sc-account-security.php', $cookie,
        ['csrf' => $r['csrf'], 'factor_code' => $recovery[0]]);
    $check('control: the code signs in', $r['status'] === 302, "status {$r['status']} location '{$r['location']}'");
    $r = $http('GET', '/smack-central/sc-account-security.php', $cookie);
    $check('control: that session is signed in (the account page answers 200)', $r['status'] === 200, 'status ' . $r['status']);

    // --- sign out ------------------------------------------------------------------
    $signedInCookie = $cookie;
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => "Cookie: {$cookie}\r\n",
        'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 60, 'ignore_errors' => true]]);
    @file_get_contents($base . '/smack-central/sc-logout.php', false, $ctx);
    $outHead = $http_response_header ?? [];
    $outStatus = 0; $outLocation = ''; $expired = false;
    foreach ($outHead as $h) {
        if ($outStatus === 0 && preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $outStatus = (int)$m[1];
        if (stripos($h, 'Location:') === 0) $outLocation = trim(substr($h, 9));
        if (preg_match('/^Set-Cookie:\s*sc_signin_fixture=(deleted|);/i', $h)) $expired = true;
    }
    $check('Sign out sends the owner back to sign in', $outStatus === 302 && $outLocation === 'sc-login.php',
        "status {$outStatus} location '{$outLocation}'");
    $check('Sign out tells the browser to drop the session cookie', $expired, implode(' | ', $outHead));
    $r = $http('GET', '/smack-central/sc-account-security.php', $signedInCookie);
    $check('the session that was signed in is signed out: the same cookie no longer opens an account page',
        $r['status'] === 302 && str_contains($r['location'], 'sc-login.php'), "status {$r['status']} location '{$r['location']}'");
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach (array_reverse($pool) as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($tmp); else echo "\n  Kept for inspection: {$tmp}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
