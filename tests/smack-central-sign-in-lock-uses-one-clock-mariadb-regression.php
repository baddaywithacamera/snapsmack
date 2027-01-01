<?php
declare(strict_types=1);
/**
 * SS-2228. SMACK CENTRAL locks an address out for 15 minutes after five wrong
 * sign-ins. The database wrote the end of the lock with its clock and PHP read
 * it with its own, so the lock lasted hours, or never began, whenever the two
 * were set to different time zones.
 *
 * Runs the real functions against a real MariaDB with the two clocks set
 * apart in both directions. Needs SNAPSMACK_MARIADB_BIN; it does not skip.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
if (!extension_loaded('pdo_mysql')) {
    if (getenv('SS2228_REEXEC') === '1') { fwrite(STDERR, "FAIL: no pdo_mysql.\n"); exit(1); }
    putenv('SS2228_REEXEC=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=pdo_mysql ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($argv[1] ?? ''), $code);
    exit($code);
}
$guard = ($argv[1] ?? '') ?: dirname(__DIR__) . '/smack-central/sc-login-guard.php';
$bin = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
if ($bin === '' || !is_file("{$bin}/mariadbd{$exe}")) { fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory.\n"); exit(1); }

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2228-' . bin2hex(random_bytes(4));
mkdir($work);
$s = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($s, false), ':'), 1);
fclose($s);
$pass = bin2hex(random_bytes(12));
$server = null;
$bad = 0;
$check = static function (string $what, bool $ok) use (&$bad): void { if (!$ok) $bad++; echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n"; };
try {
    exec(escapeshellarg("{$bin}/mariadb-install-db{$exe}") . ' --datadir=' . escapeshellarg("{$work}/db") . " --port={$port} --password={$pass} --silent 2>&1", $out, $code);
    if ($code !== 0) throw new RuntimeException('database setup failed: ' . implode(' ', array_slice($out, -2)));
    $server = proc_open(["{$bin}/mariadbd{$exe}", "--defaults-file={$work}/db/my.ini", '--bind-address=127.0.0.1', "--port={$port}"],
        [['file', $null, 'r'], ['file', "{$work}/log", 'w'], ['file', "{$work}/log", 'a']], $pipes);
    $db = null;
    for ($i = 0; $i < 100 && !$db; $i++) {
        try { $db = new PDO("mysql:host=127.0.0.1;port={$port}", 'root', $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if (!$db) throw new RuntimeException('the database never answered');
    $db->exec('CREATE DATABASE central');
    $db->exec('USE central');
    require $guard;
    $n = 0;
    foreach ([['UTC', '+00:00'], ['America/Edmonton', '+00:00'], ['UTC', '-07:00'], ['Pacific/Auckland', '-07:00']] as [$php, $sql]) {
        date_default_timezone_set($php);
        $db->exec("SET time_zone = '{$sql}'");
        $ip = '192.0.2.' . ++$n;
        $zones = "PHP {$php}, database {$sql}";
        for ($i = 0; $i < 4; $i++) sc_login_record_failure($db, $ip);
        $check("{$zones}: four wrong sign-ins do not lock", !sc_login_is_locked($db, $ip));
        sc_login_record_failure($db, $ip);
        $check("{$zones}: the fifth locks", sc_login_is_locked($db, $ip));
        $left = (int)$db->query("SELECT TIMESTAMPDIFF(SECOND, NOW(), locked_until) FROM sc_login_attempts WHERE ip = '{$ip}'")->fetchColumn();
        $check("{$zones}: for 15 minutes", $left > 880 && $left <= 900);
        $db->exec("UPDATE sc_login_attempts SET locked_until = DATE_SUB(locked_until, INTERVAL 15 MINUTE) WHERE ip = '{$ip}'");
        $check("{$zones}: and is open again when they have passed", !sc_login_is_locked($db, $ip));
    }
    sc_login_record_failure($db, '192.0.2.99');
    sc_login_clear($db, '192.0.2.99');
    $check('a good sign-in clears the count', (int)$db->query("SELECT COUNT(*) FROM sc_login_attempts WHERE ip = '192.0.2.99'")->fetchColumn() === 0);
} catch (Throwable $e) {
    $bad++;
    echo 'FAIL ' . $e->getMessage() . "\n";
} finally {
    $db = null;
    if (is_resource($server)) { proc_terminate($server); for ($i = 0; $i < 60 && proc_get_status($server)['running']; $i++) usleep(100000); proc_close($server); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($work);
}
echo $bad ? "FAILED: {$bad}\n" : "PASSED: the sign-in lock lasts 15 minutes whatever the time zones.\n";
exit($bad ? 1 : 0);
// ===== SNAPSMACK EOF =====
