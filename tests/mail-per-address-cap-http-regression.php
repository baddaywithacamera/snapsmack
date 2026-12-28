<?php
/**
 * SS-1105 regression: at most 3 password-reset or verification emails go to
 * one address in an hour, and password recovery still works if the limiter
 * itself fails.
 *
 * Sean's ruling, 28 December 2026 (PM room 22288). Before this, every limit
 * on these routes was keyed on the client IP and the action, never on the
 * address the mail goes to.
 *
 * Runs the real pages against real MariaDB and a real `php -S` server, with
 * PHP's mail() pointed at tests/support/smtp-sink.php, which records each
 * recipient and delivers nothing. The count is of mail that ACTUALLY LEFT
 * PHP, not of rows or of what the page says.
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

echo "SS-1105: at most 3 reset or verification emails per address per hour\n";
echo "  real MariaDB, real php -S, mail counted at a local SMTP sink\n\n";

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

$work    = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1105-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$siteDir = $work . DIRECTORY_SEPARATOR . 'site';
$dbLog   = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
$webLog  = $work . DIRECTORY_SEPARATOR . 'php-server.log';
$mailLog = $work . DIRECTORY_SEPARATOR . 'mail.log';
@mkdir($work, 0777, true);
touch($mailLog);
$dbPort   = $freePort();
$webPort  = $freePort();
$smtpPort = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn   = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$sinkPath = $root . '/tests/support/smtp-sink.php';
$db = null; $web = null; $sink = null;

/** How many mails the sink has seen to $address. */
$mailsTo = static function (string $address) use ($mailLog): int {
    $lines = file($mailLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    return count(array_filter($lines, static fn ($l) => $l === 'RCPT ' . strtolower($address)));
};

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
        'site_url' => $base, 'site_name' => 'SS-1105 fixture', 'active_skin' => 'stanley',
        'installed_at' => (string)time(), 'site_email' => 'site@example.test',
        'email_from' => 'site@example.test', 'community_require_verification' => '1',
        // This test makes 11 community reset requests from one connection; the
        // page's own per-connection limit (default 10 an hour) is not what is
        // under test here, so it is raised. The admin page's limit of 5 is kept.
        'rate_limit_resets' => '50',
    ] as $k => $v) { $set->execute([$k, $v]); }
    // Three owners; the third is for the fail-open check, an address with no count yet.
    $pdo->exec("INSERT INTO snap_users (id, username, email, password_hash, user_role) VALUES
                (1, 'owner', 'owner@example.test', 'x', 'admin'),
                (2, 'second', 'second@example.test', 'x', 'admin'),
                (3, 'third', 'third@example.test', 'x', 'admin')");
    $pdo->exec("INSERT INTO snap_community_users (username, email, password_hash, status, email_verified)
                VALUES ('member', 'member@example.test', 'x', 'active', 1)");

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
    $check('control: the site was copied to a scratch web root', $copied > 200, (string)$copied . ' files');

    // --- mail sink ----------------------------------------------------------------
    // Windows mail() speaks SMTP to SMTP/smtp_port; elsewhere it pipes to
    // sendmail_path. Either way the sink records one line per recipient.
    $mailIni = PHP_OS_FAMILY === 'Windows'
        ? ['-d', 'SMTP=127.0.0.1', '-d', 'smtp_port=' . $smtpPort, '-d', 'sendmail_from=site@example.test']
        : ['-d', 'sendmail_path=' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($sinkPath)
                 . ' --sendmail ' . escapeshellarg($mailLog)];
    if (PHP_OS_FAMILY === 'Windows') {
        $sink = proc_open([PHP_BINARY, $sinkPath, (string)$smtpPort, $mailLog],
                          [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog . '.sink', 'w'], 2 => ['file', $webLog . '.sink', 'a']], $pipes);
        $up = false;
        for ($i = 0; $i < 80 && !$up; $i++) {
            $p = @fsockopen('127.0.0.1', $smtpPort, $e1, $e2, 0.3);
            if ($p) { fclose($p); $up = true; } else { usleep(100000); }
        }
        if (!$up) throw new RuntimeException('the SMTP sink never answered');
    }

    $web = proc_open(array_merge([PHP_BINARY, '-d', 'extension=pdo_mysql', '-d', 'display_errors=1'], $mailIni,
                                 ['-S', '127.0.0.1:' . $webPort, '-t', $siteDir]),
                     [0 => ['file', $nullIn, 'r'], 1 => ['file', $webLog, 'w'], 2 => ['file', $webLog, 'a']], $pipes);
    if (!is_resource($web)) throw new RuntimeException('php -S did not start');
    $up = false;
    for ($i = 0; $i < 80 && !$up; $i++) {
        $p = @fsockopen('127.0.0.1', $webPort, $e1, $e2, 0.3);
        if ($p) { fclose($p); $up = true; } else { usleep(150000); }
    }
    if (!$up) throw new RuntimeException('php -S never answered; see ' . $webLog);

    /** One request with an optional cookie. Returns status, body and Set-Cookie values. */
    $http = static function (string $method, string $path, array $form = [], string $cookie = '') use ($base): array {
        $headers = [];
        if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
        if ($method === 'POST') $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'header' => implode("\r\n", $headers),
            'content' => $method === 'POST' ? http_build_query($form) : '',
            'follow_location' => 0, 'max_redirects' => 0, 'timeout' => 60, 'ignore_errors' => true,
        ]]);
        $body = (string)@file_get_contents($base . ltrim($path, '/'), false, $ctx);
        $head = $http_response_header ?? [];
        $status = 0;
        if (isset($head[0]) && preg_match('#\s(\d{3})\s#', $head[0] . ' ', $m)) $status = (int)$m[1];
        $cookies = [];
        foreach ($head as $h) {
            if (preg_match('/^Set-Cookie:\s*([^=;]+=[^;]*)/i', $h, $m)) $cookies[] = $m[1];
        }
        return ['status' => $status, 'body' => $body, 'cookies' => $cookies];
    };

    // The admin reset form needs its session and request token, as a browser has.
    $form = $http('GET', 'password-reset.php');
    $cookie = implode('; ', $form['cookies']);
    preg_match('/name="csrf_token" value="([^"]+)"/', $form['body'], $tm);
    $token = $tm[1] ?? '';
    $check('control: the admin reset form gives a session and a request token',
           $cookie !== '' && $token !== '', 'cookie ' . ($cookie === '' ? 'none' : 'set') . ', token ' . ($token === '' ? 'none' : 'set'));
    $adminReset = static fn (string $email): array =>
        $http('POST', 'password-reset.php', ['csrf_token' => $token, 'email' => $email], $cookie);
    $sameAnswer = 'If that email address is registered, a reset link has been sent.';

    // --- 1. admin password reset: four requests, three mails ----------------------
    $answers = [];
    for ($i = 1; $i <= 4; $i++) {
        $r = $adminReset('owner@example.test');
        $answers[] = $r['status'] === 200 && strpos($r['body'], $sameAnswer) !== false;
    }
    $check('control: every admin reset request was answered with the usual message',
           !in_array(false, $answers, true), json_encode($answers));
    $check('admin reset: four requests for one address send exactly 3 mails',
           $mailsTo('owner@example.test') === 3, (string)$mailsTo('owner@example.test') . ' mails');

    // The cap is per address, not one count for the whole site or one per IP:
    // a second address from the same connection still gets its mail.
    $adminReset('second@example.test');
    $check('admin reset: another address from the same connection still gets its mail',
           $mailsTo('second@example.test') === 1, (string)$mailsTo('second@example.test') . ' mails');

    $rows = (int)$pdo->query("SELECT COUNT(*) FROM snap_rate_limits WHERE action = 'mail_to_address'")->fetchColumn();
    $check('control: one count row per address that was sent mail', $rows === 2, (string)$rows);

    // --- 2. community password reset: four requests, three mails ------------------
    for ($i = 1; $i <= 4; $i++) {
        $http('POST', 'community-auth.php?action=reset', ['email' => 'member@example.test']);
    }
    $check('community reset: four requests for one address send exactly 3 mails',
           $mailsTo('member@example.test') === 3, (string)$mailsTo('member@example.test') . ' mails');

    // --- 3. one count across routes: a verification mail spends one of the three --
    $http('POST', 'community-auth.php?action=signup', [
        'username' => 'newcomer', 'email' => 'newcomer@example.test',
        'password' => 'correct horse 1', 'confirm' => 'correct horse 1',
    ]);
    $check('community signup: the verification mail is sent',
           $mailsTo('newcomer@example.test') === 1, (string)$mailsTo('newcomer@example.test') . ' mails');
    for ($i = 1; $i <= 3; $i++) {
        $http('POST', 'community-auth.php?action=reset', ['email' => 'newcomer@example.test']);
    }
    $check('the verification mail and resets share one count: 3 mails in all, not 4',
           $mailsTo('newcomer@example.test') === 3, (string)$mailsTo('newcomer@example.test') . ' mails');

    // --- 4. an unregistered address spends nothing -----------------------------------
    for ($i = 1; $i <= 3; $i++) {
        $http('POST', 'community-auth.php?action=reset', ['email' => 'nobody@example.test']);
    }
    $nobodyKey = 'm:' . substr(hash('sha256', 'nobody@example.test'), 0, 40);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM snap_rate_limits WHERE ip = ?");
    $stmt->execute([$nobodyKey]);
    $check('an unregistered address gets no mail and no count row',
           $mailsTo('nobody@example.test') === 0 && (int)$stmt->fetchColumn() === 0);

    // --- 5. the address is never stored --------------------------------------------
    $stored = $pdo->query("SELECT GROUP_CONCAT(ip) FROM snap_rate_limits WHERE action = 'mail_to_address'")->fetchColumn();
    $check('the count rows hold a hash, never the address itself',
           is_string($stored) && $stored !== '' && strpos($stored, '@') === false, (string)$stored);

    // --- 6. after the hour, the address gets mail again --------------------------
    $pdo->exec("UPDATE snap_rate_limits SET window_start = DATE_SUB(NOW(), INTERVAL 61 MINUTE)
                WHERE action = 'mail_to_address'");
    $http('POST', 'community-auth.php?action=reset', ['email' => 'member@example.test']);
    $check('after the hour has passed, the address gets mail again',
           $mailsTo('member@example.test') === 4, (string)$mailsTo('member@example.test') . ' mails');

    // --- 7. the limiter fails: recovery still works ---------------------------------
    // Sean's ruling: password recovery must still work if the limiter fails.
    // With the count table gone, the admin page's own IP limit already lets
    // the request through (password-reset.php), so only the new cap is tested.
    $pdo->exec('RENAME TABLE snap_rate_limits TO snap_rate_limits_gone');
    $adminReset('third@example.test');
    $check('with the limiter broken, an admin reset mail is still sent',
           $mailsTo('third@example.test') === 1, (string)$mailsTo('third@example.test') . ' mails');
    $pdo->exec('RENAME TABLE snap_rate_limits_gone TO snap_rate_limits');
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    foreach ([$web, $sink, $db] as $proc) {
        if (is_resource($proc)) { @proc_terminate($proc); @proc_close($proc); }
    }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);

// ===== SNAPSMACK EOF =====
