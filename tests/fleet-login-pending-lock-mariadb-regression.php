<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2070 F3. The hub's list of blogs still waiting for the fleet login
 * address must be changed while the rows it depends on are held, so a
 * rotation cannot be saved between the check and the write (Codex, room
 * 19060). core/fleet-login-pending.php holds them with a no-op UPDATE. On
 * sqlite that takes the write lock (tests/fleet-login-resend-current-
 * regression.php measures it). This test measures it on MariaDB/InnoDB, the
 * engine the fleet runs, with the canonical snap_settings table.
 *
 * Two orders, each with the hub's REAL rotation save
 * (snapsmack_login_fleet_apply in its own transaction, in a second process):
 *  1. the writer holds the list first: the rotation save must wait, then land;
 *     the writer's list is written for the rotation it checked;
 *  2. the rotation save holds first: the writer must wait, then see the NEW
 *     rotation and leave the list alone.
 * Neither order may deadlock.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip.
 */

$root = dirname(__DIR__);

// pdo_mysql, re-exec once if the default ini does not load it. Copied from
// tests/login-address-never-told-to-anonymous-http-regression.php, which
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
$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
require_once $root . '/core/fleet-login-pending.php';

$fails = [];
$checks = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "\n          saw: {$saw}") . "\n";
    if (!$ok) $fails[] = $what;
};
$freePort = static function (): int {
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
};

echo "SS-2070 F3: the pending-blog list is changed under a lock (real MariaDB)\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2070-lock-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$port = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$other = null;

try {
    exec(escapeshellarg($binDir . DIRECTORY_SEPARATOR . $needed[0]) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('install-db failed: ' . implode(' | ', array_slice($out, -3)));
    $db = proc_open([$binDir . DIRECTORY_SEPARATOR . $needed[1], '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini',
                     '--bind-address=127.0.0.1', '--port=' . $port],
                    [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    $dsn = "mysql:host=127.0.0.1;port={$port};charset=utf8mb4";
    $connect = static function () use ($dsn, $password): PDO {
        return new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    };
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO($dsn, 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); } catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException('mariadbd never answered; see ' . $dbLog);
    $admin->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    // The canonical table, exactly (database/schema/snapsmack_canonical.sql).
    $schema = (string)file_get_contents($root . '/database/schema/snapsmack_canonical.sql');
    if (!preg_match('/CREATE TABLE IF NOT EXISTS `snap_settings` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $m)) {
        throw new RuntimeException('snap_settings is not in the canonical schema');
    }
    $pdo = $connect();
    $pdo->exec($m[0]);

    $seed = static function (PDO $pdo): void {
        $pdo->exec('DELETE FROM snap_settings');
        $pdo->exec("INSERT INTO snap_settings VALUES ('login_slug', 'lockfixtureaddress0001'), ('login_slug_chosen_at', '2026-12-19 00:00:00'),
            ('fleet_login_enabled', '1'), ('fleet_login_set_at', '100'), ('fleet_login_pending_spokes', '[]'), ('fleet_login_hashes', '[]')");
    };
    // The hub's real rotation save, in its own process and transaction.
    $rotate = static function (float $holdSeconds) use ($root, $dsn, $password, &$other): void {
        $code = 'require ' . var_export($root . '/core/login-address.php', true) . ';'
            . ' $p = new PDO(' . var_export($dsn . ';dbname=site', true) . ', "root", ' . var_export($password, true) . ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
            . ' $p->exec("SET SESSION innodb_lock_wait_timeout = 30");'
            . ' $p->beginTransaction();'
            . ' snapsmack_login_fleet_apply($p, "newerrotationaddress0001", 1, "http://127.0.0.1/", "Hub", 200);'
            . ' usleep(' . (int)($holdSeconds * 1000000) . ');'
            . ' $p->commit(); echo "committed";';
        $other = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-r', $code], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $otherPipes);
        $GLOBALS['otherPipes'] = $otherPipes;
    };
    $finish = static function () use (&$other): array {
        $out = stream_get_contents($GLOBALS['otherPipes'][1]) . stream_get_contents($GLOBALS['otherPipes'][2]);
        $exit = proc_close($other);
        $other = null;
        return [$exit, $out];
    };
    $read = static fn(PDO $p, string $k): string => (string)$p->query("SELECT setting_val FROM snap_settings WHERE setting_key = " . $p->quote($k))->fetchColumn();
    $mine = ['100', hash('sha256', 'lockfixtureaddress0001')];

    // 1. The writer holds the list; the real rotation save starts meanwhile.
    $seed($pdo);
    $seen = '';
    $result = fleet_settings_update_pending($pdo, static function (array $list, array $ls) use ($rotate, $connect, $read, $mine, &$seen): ?array {
        $rotate(0.0);
        usleep(2000000);
        $seen = $read($connect(), 'fleet_login_set_at');
        return fleet_settings_rotation_id($ls) === $mine ? [['id' => 1, 'rotation' => '100']] : null;
    });
    [$exit, $out] = $finish();
    $check('writer first: a rotation started during the write could not be saved until the write finished',
        $result === true && $seen === '100', "result=" . var_export($result, true) . " seen={$seen}");
    $check('writer first: the rotation then saved normally, with no deadlock',
        $exit === 0 && str_contains($out, 'committed') && $read($pdo, 'fleet_login_set_at') === '200', "exit={$exit} out=" . trim($out));
    $check('writer first: the list was written for the rotation the writer checked',
        $read($pdo, 'fleet_login_pending_spokes') === '[{"id":1,"rotation":"100"}]', $read($pdo, 'fleet_login_pending_spokes'));

    // 2. The real rotation save holds its transaction; the writer starts meanwhile.
    $seed($pdo);
    $rotate(2.0);
    usleep(700000);
    $sawRotation = '';
    $result = fleet_settings_update_pending($pdo, static function (array $list, array $ls) use ($mine, &$sawRotation): ?array {
        $sawRotation = (string)($ls['fleet_login_set_at'] ?? '');
        return fleet_settings_rotation_id($ls) === $mine ? [['id' => 1, 'rotation' => '100']] : null;
    });
    [$exit, $out] = $finish();
    $check('rotation first: the writer waited and then saw the NEW rotation',
        $sawRotation === '200' && $result === null, "result=" . var_export($result, true) . " saw={$sawRotation}");
    $check('rotation first: the list was left alone and the rotation committed, with no deadlock',
        $read($pdo, 'fleet_login_pending_spokes') === '[]' && $exit === 0 && str_contains($out, 'committed'), "exit={$exit} out=" . trim($out));
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    if (is_resource($other)) { @proc_terminate($other); @proc_close($other); }
    $pdo = null; $admin = null;
    if (is_resource($db)) { @proc_terminate($db); @proc_close($db); }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
