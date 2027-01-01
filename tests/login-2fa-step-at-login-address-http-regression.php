<?php
/**
 * SS-2061 regression: the owner's 2FA step answers at the login address
 * itself (?step=2fa) and never at smack-2fa-verify.php.
 *
 * Sean, 28 December 2026: "no SS login page should ever respond to .php on
 * the end". PM 22320 approved moving the 2FA step to the login address, with
 * proof the owner cannot be locked out: password, code and dashboard; wrong
 * codes and the five-strike lockout; the recovery-code tab; before and after a
 * private address is chosen.
 *
 * Real MariaDB, real `php -S`, cookies kept as a browser keeps them. The router
 * does what Apache does with this install's .htaccess (see the sibling test
 * tests/login-never-answers-on-php-http-regression.php): /snap-in is
 * snap-in.php, any other single segment is index.php?name=, and a real file,
 * once its path is decoded, is run as itself with the raw REQUEST_URI.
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

require_once $root . '/core/totp.php';
echo "SS-2061: the 2FA step answers at the login address, never at a .php address\n";
echo "  real MariaDB, real php -S, cookies kept\n\n";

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

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2061b-' . bin2hex(random_bytes(4));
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
$ownerPass  = 'fixture-' . bin2hex(random_bytes(6));
$totpSecret = 'JBSWY3DPEHPK3PXP';
$recovery   = ['RECOVERYAA11', 'RECOVERYBB22'];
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
    foreach (['site_url' => $base, 'site_name' => 'SS-2061 2FA fixture', 'active_skin' => 'stanley',
              'installed_at' => (string)time()] as $k => $v) { $set->execute([$k, $v]); }
    $pdo->prepare("INSERT INTO snap_users (id, username, email, password_hash, user_role, totp_enabled, totp_secret, totp_recovery_json)
                   VALUES (1, 'owner', 'owner@example.test', ?, 'admin', 1, ?, ?)")
        ->execute([password_hash($ownerPass, PASSWORD_BCRYPT), $totpSecret,
                   json_encode(array_map(static fn ($c) => password_hash($c, PASSWORD_DEFAULT), $recovery))]);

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


    /** A browser: cookies kept between requests, redirects NOT followed. */
    $jar = [];
    $http = static function (string $method, string $path, array $form = []) use ($base, &$jar): array {
        $headers = [];
        if ($jar) $headers[] = 'Cookie: ' . implode('; ', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($jar), $jar));
        if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $method === 'POST' ? http_build_query($form) : '',
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 60, 'ignore_errors' => true,
        ]]);
        $body = (string)@file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = 0; $location = '';
        if (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) $status = (int)$m[1];
        foreach ($head as $h) {
            if (stripos($h, 'Location:') === 0) $location = trim(substr($h, 9));
            if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $h, $m)) {
                if ($m[2] === '' || $m[2] === 'deleted') unset($jar[$m[1]]); else $jar[$m[1]] = $m[2];
            }
        }
        return ['status' => $status, 'body' => $body, 'location' => $location];
    };
    $codeForm  = static fn (array $r): bool => str_contains($r['body'], 'name="totp_code"');
    $loginForm = static fn (array $r): bool => preg_match('/<input[^>]+type="password"[^>]+name="password"/i', $r['body']) === 1;
    $signedIn  = static function () use ($http): bool {
        $r = $http('GET', 'smack-admin.php');
        return $r['status'] === 200 && !str_contains($r['body'], 'name="password"');
    };
    /** Password at $address; returns the response. */
    $password1 = static fn (string $address): array =>
        $http('POST', $address, ['login_type' => 'password', 'username' => 'owner', 'password' => $ownerPass]);

    foreach (['before a choice' => 'snap-in', 'after a choice' => $slug] as $when => $address) {
        if ($address === $slug) {
            foreach (['login_slug' => $slug, 'login_slug_chosen_at' => '2026-12-28 10:00:00'] as $k => $v) { $set->execute([$k, $v]); }
        }

        // 1. Password, then code, then the dashboard.
        $jar = [];
        $r = $password1($address);
        $check("{$when}: the right password sends the owner to ?step=2fa at the same address",
               in_array($r['status'], [302, 303], true) && $r['location'] === '?step=2fa', "status {$r['status']} location '{$r['location']}'");
        $r = $http('GET', $address . '?step=2fa');
        $check("{$when}: /{$address}?step=2fa shows the code form", $r['status'] === 200 && $codeForm($r), 'status ' . $r['status']);
        $r = $http('GET', 'smack-2fa-verify.php');
        $check("{$when}: smack-2fa-verify.php, with the same pending login, shows no code form", !$codeForm($r), 'status ' . $r['status']);
        foreach (['smack-2fa-verify%2ephp', 'smack-2fa-verify.PHP', 'SMACK-2FA-VERIFY.Php'] as $spelling) {
            $r = $http('GET', $spelling);
            $check("{$when}: {$spelling} shows no code form either", !$codeForm($r), 'status ' . $r['status']);
        }
        $r = $http('POST', $address . '?step=2fa', ['verify_type' => 'totp', 'totp_code' => totp_code($totpSecret)]);
        $check("{$when}: the right code signs the owner in",
               in_array($r['status'], [302, 303], true) && str_contains($r['location'], 'smack-admin.php') && $signedIn(),
               "status {$r['status']} location '{$r['location']}'");

        // 2. Wrong codes: an error each time, then the five-strike lockout back to the login.
        $jar = [];
        $password1($address);
        $r = $http('POST', $address . '?step=2fa', ['verify_type' => 'totp', 'totp_code' => '000000']);
        $check("{$when}: a wrong code shows the code form again", $r['status'] === 200 && $codeForm($r) && !$signedIn(), 'status ' . $r['status']);
        for ($i = 0; $i < 5; $i++) {
            $r = $http('POST', $address . '?step=2fa', ['verify_type' => 'totp', 'totp_code' => '000000']);
        }
        $check("{$when}: after five wrong codes the owner is sent back to the login, not stranded",
               in_array($r['status'], [302, 303], true) && str_contains($r['location'], 'err=2fa_locked'),
               "status {$r['status']} location '{$r['location']}'");
        $r = $http('GET', $address);
        $check("{$when}: and the login form is there to try again", $r['status'] === 200 && $loginForm($r), 'status ' . $r['status']);

        // 3. The recovery-code tab at the same step.
        $jar = [];
        $password1($address);
        $r = $http('POST', $address . '?step=2fa', ['verify_type' => 'recovery', 'recovery_code' => $address === $slug ? $recovery[1] : $recovery[0]]);
        // A used recovery code signs the owner in and then asks for a new
        // password (smack-2fa-verify.php, as recorded in the changelog), so
        // the signed-in proof is the change-password form itself.
        $ok = in_array($r['status'], [302, 303], true) && $r['location'] === 'smack-change-password.php';
        $cp = $http('GET', 'smack-change-password.php');
        $check("{$when}: a recovery code at ?step=2fa signs the owner in, to choose a new password",
               $ok && $cp['status'] === 200 && str_contains($cp['body'], 'id="new-password"')
               && !str_contains($cp['body'], 'name="username"'),
               "status {$r['status']} location '{$r['location']}', change page {$cp['status']}");

        // SS-2225: the new password is owed until it is set, on every page.
        $r = $http('GET', 'smack-admin.php');
        $check("{$when}: the dashboard sends the owner back to choose a new password first",
               in_array($r['status'], [302, 303], true) && str_contains($r['location'], 'smack-change-password.php'),
               "status {$r['status']} location '{$r['location']}'");
        preg_match('/<meta name="csrf-token" content="([^"]+)"/', $cp['body'], $token);
        $newPass = 'a new one ' . bin2hex(random_bytes(6));
        $r = $http('POST', 'smack-change-password.php',
                   ['csrf_token' => $token[1] ?? '', 'password' => $newPass, 'confirm' => $newPass]);
        $row = $pdo->query('SELECT password_hash, force_password_change FROM snap_users WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        $check("{$when}: setting it saves the new password, clears the debt and opens the dashboard",
               str_contains($r['location'], 'msg=password_changed') && password_verify($newPass, $row['password_hash'])
               && (int)$row['force_password_change'] === 0 && $signedIn(),
               "status {$r['status']} location '{$r['location']}' owed {$row['force_password_change']}");
        $pdo->prepare('UPDATE snap_users SET password_hash = ? WHERE id = 1')->execute([password_hash($ownerPass, PASSWORD_BCRYPT)]);
    }

    // After a choice, ?step=2fa on the OLD door is just as shut as the old door.
    $jar = [];
    $r = $http('GET', 'snap-in?step=2fa');
    $check('after a choice, /snap-in?step=2fa shows neither form', !$codeForm($r) && !$loginForm($r), 'status ' . $r['status']);

    // A banned address never reaches the code form (Muse 22323): the step sits
    // after the login's IP ban gate. A ban the owner adds by hand, on the
    // address this test connects from, with a login already pending.
    $jar = [];
    $password1($slug);
    $pdo->exec("INSERT INTO snap_ip_bans (ip, reason, expires_at) VALUES ('127.0.0.1', 'manual:test', DATE_ADD(NOW(), INTERVAL 1 HOUR))");
    $r = $http('GET', $slug . '?step=2fa');
    $check('a banned address with a pending login does not get the code form', !$codeForm($r), 'status ' . $r['status']);
    $r = $http('POST', $slug . '?step=2fa', ['verify_type' => 'totp', 'totp_code' => totp_code($totpSecret)]);
    $check('and the right code from a banned address does not sign in', !in_array($r['status'], [302, 303], true) && !$signedIn(),
           "status {$r['status']} location '{$r['location']}'");
    $pdo->exec("DELETE FROM snap_ip_bans WHERE reason = 'manual:test'");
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
