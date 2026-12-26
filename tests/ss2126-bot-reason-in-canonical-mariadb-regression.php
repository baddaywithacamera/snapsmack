<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2126. snap_stats.bot_reason is in the canonical schema, defined exactly
 * as the stats logger creates it.
 *
 * Before: core/stats-logger.php added the column at run time
 * (snapsmack_ensure_bot_reason_column, ALTER TABLE ... ADD COLUMN IF NOT
 * EXISTS) the first time the single-direct bot pass ran, and canonical did not
 * define it. A fresh install lacked it until then, and the canonical diff never
 * reported it (measured on two MariaDB 11.4 fixtures, room 20436).
 *
 * On real MariaDB (the engine the fleet runs), built from canonical by
 * MariaDB's own client as an install does:
 *   1. a fresh canonical database has the column, with no stats pass run;
 *   2. the logger's own function, run against a table WITHOUT the column, adds
 *      one whose type, nullability, default, collation and comment are the
 *      same as canonical's, read back from information_schema;
 *   3. on a canonical database the logger's statement changes nothing (run as
 *      written, because the function only runs once per process).
 * So if either definition changes alone, this fails.
 *
 * The logger stays as it is: existing sites that never ran the pass still get
 * the column from it, and now also from the canonical diff on update.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip: on a
 * machine without that fixture it FAILS, so a missing database shows as red.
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
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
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

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};

echo "SS-2126: snap_stats.bot_reason in canonical, on real MariaDB\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2126-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$password = bin2hex(random_bytes(16));
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$canonical = $root . '/database/schema/snapsmack_canonical.sql';

try {
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $port],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    $dsn = "mysql:host=127.0.0.1;port={$port};charset=utf8mb4";
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $client = $binDir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'mariadb.exe' : 'mariadb');
    $load = static function (string $dbName) use ($admin, $client, $port, $password, $canonical): PDO {
        $admin->exec("CREATE DATABASE {$dbName} CHARACTER SET utf8mb4");
        $p = proc_open([$client, '-h', '127.0.0.1', '-P', (string)$port, '-u', 'root', $dbName],
            [0 => ['file', $canonical, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $lp, null, array_merge(getenv(), ['MYSQL_PWD' => $password]));
        $msg = stream_get_contents($lp[1]) . stream_get_contents($lp[2]);
        if (proc_close($p) !== 0) throw new RuntimeException('canonical schema did not load: ' . trim($msg));
        return new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4;dbname={$dbName}", 'root', $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    };
    $column = static function (PDO $pdo, string $dbName): ?array {
        $q = $pdo->prepare("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, COLUMN_COMMENT
                            FROM information_schema.COLUMNS
                            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'snap_stats' AND COLUMN_NAME = 'bot_reason'");
        $q->execute([$dbName]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    };

    require_once $root . '/core/stats-logger.php';

    // 1. A fresh canonical install, no stats pass run.
    $fresh = $load('fresh');
    $canon = $column($fresh, 'fresh');
    $check('a fresh canonical install has snap_stats.bot_reason without the stats pass running', $canon !== null);
    $check('canonical defines it as varchar(32), NULL allowed, default NULL',
        $canon !== null && strtolower($canon['COLUMN_TYPE']) === 'varchar(32)' && $canon['IS_NULLABLE'] === 'YES'
        && ($canon['COLUMN_DEFAULT'] === null || strtoupper((string)$canon['COLUMN_DEFAULT']) === 'NULL'),
        json_encode($canon));

    // 2. The logger's own function on a table without the column.
    $old = $load('old');
    $old->exec('ALTER TABLE snap_stats DROP COLUMN bot_reason');
    $check('the "old site" table starts without the column', $column($old, 'old') === null);
    snapsmack_ensure_bot_reason_column($old);
    $byLogger = $column($old, 'old');
    $check('the logger adds the column to a site that lacks it', $byLogger !== null);
    $check('the logger and canonical define the same column (type, nullability, default, collation, comment)',
        $byLogger !== null && $canon !== null && $byLogger === $canon,
        json_encode(['canonical' => $canon, 'logger' => $byLogger]));

    // 3. On a canonical database the logger's function changes nothing.
    //    (Its static guard runs it once per process, so this reads the same
    //    definition back after an explicit run of the same statement.)
    $fresh->exec("ALTER TABLE snap_stats ADD COLUMN IF NOT EXISTS bot_reason VARCHAR(32) NULL DEFAULT NULL
                  COMMENT 'Why is_bot=1: NULL = user-agent match; single-direct = behavioural (0.7.713D)'");
    $check('on a canonical install the logger statement changes nothing', $column($fresh, 'fresh') === $canon,
        json_encode($column($fresh, 'fresh')));
} catch (Throwable $e) {
    $check('fixture ran: ' . $e->getMessage(), false);
} finally {
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) { for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); } proc_terminate($db); proc_close($db); }
    $rmtree($work);
}

// Static: the logger's statement text matches canonical's line, so a change to one
// without the other is seen even without a database.
$logger = (string)file_get_contents($root . '/core/stats-logger.php');
$schema = (string)file_get_contents($canonical);
$check('the logger still adds bot_reason as VARCHAR(32) NULL DEFAULT NULL',
    (bool)preg_match('/ADD COLUMN IF NOT EXISTS bot_reason VARCHAR\(32\) NULL DEFAULT NULL/', $logger));
$check('canonical has exactly one bot_reason column line in snap_stats',
    preg_match('/CREATE TABLE IF NOT EXISTS `snap_stats` \((.*?)\n\) ENGINE/s', $schema, $m) === 1
    && substr_count($m[1], '`bot_reason`') === 1);

echo $fails ? "FAILED: " . count($fails) . " of {$checks}\n" : "PASS: SS-2126 bot_reason in canonical ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
