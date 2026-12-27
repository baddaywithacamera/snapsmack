<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1950. Schema sync read only the FIRST line of a column declaration, so a
 * canonical column whose NOT NULL sits on the next line was treated as
 * nullable, and every sync quietly loosened the live column. In the shipped
 * schema that was snap_ban_list.ban_type:
 *
 *   `ban_type`    enum('fingerprint','ip','email_hash')
 *                 COLLATE utf8mb4_unicode_ci NOT NULL,
 *
 * The fix (7902e76d4, 14 December, in 0.7.1041D onward) had no test in the
 * suite. This one runs the REAL snap_schema_sync() on real MariaDB with the
 * real canonical schema:
 *   1. a fresh database, synced twice: the second sync changes nothing, and
 *      ban_type is NOT NULL;
 *   2. ban_type deliberately loosened, holding a row: sync tightens it and the
 *      row survives;
 *   3. ban_type loosened again, holding a NULL row: sync leaves the column
 *      alone, says why, and the row survives.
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
$needed = PHP_OS_FAMILY === 'Windows' ? ['mariadb-install-db.exe', 'mariadbd.exe'] : ['mariadb-install-db', 'mariadbd'];
if ($binDir === '' || !is_dir($binDir)) {
    fwrite(STDERR, "FAIL: SNAPSMACK_MARIADB_BIN is not set to a MariaDB bin directory. This test does not skip.\n");
    exit(1);
}
require_once $root . '/core/schema-sync.php';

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

echo "SS-1950: schema sync keeps a NOT NULL written on the next line (real MariaDB)\n\n";

// The parser alone, on the real canonical file.
$meta = snap_canonical_col_meta()['snap_ban_list']['ban_type'] ?? null;
$check('the parser reads snap_ban_list.ban_type as NOT NULL',
    is_array($meta) && $meta['nullable'] === false, var_export($meta, true));
$check('and keeps the whole enum, commas included',
    is_array($meta) && $meta['type'] === "enum('fingerprint','ip','email_hash')", var_export($meta['type'] ?? null, true));

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1950-' . bin2hex(random_bytes(4));
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$port = $freePort();
$password = bin2hex(random_bytes(16));
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;
$pdo = null;

$col = static function (PDO $pdo): array {
    $r = $pdo->query("SELECT COLUMN_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_ban_list' AND COLUMN_NAME = 'ban_type'")
             ->fetch(PDO::FETCH_ASSOC);
    return is_array($r) ? $r : [];
};
$loosen = "ALTER TABLE snap_ban_list MODIFY COLUMN ban_type enum('fingerprint','ip','email_hash') COLLATE utf8mb4_unicode_ci NULL";
$changes = static function (array $report): array {
    return array_values(array_filter($report['columns_added'] ?? [], static fn($l) => str_contains((string)$l, '[schema-sync]')));
};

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
    $admin->exec('CREATE DATABASE site CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    // ── 1. fresh database, synced twice ──────────────────────────────────
    snap_schema_sync($pdo);
    $c = $col($pdo);
    $check('a fresh sync creates ban_type as NOT NULL', ($c['IS_NULLABLE'] ?? '') === 'NO', json_encode($c));
    $second = snap_schema_sync($pdo);
    $check('a second sync on a correct database changes no column', $changes($second) === [], json_encode($changes($second)));
    $c = $col($pdo);
    $check('and ban_type is still NOT NULL after it', ($c['IS_NULLABLE'] ?? '') === 'NO', json_encode($c));

    // ── 2. drifted, holding a row ────────────────────────────────────────
    $pdo->exec($loosen);
    $pdo->exec("INSERT INTO snap_ban_list (ban_type, ban_value, reason) VALUES ('ip', '203.0.113.7', 'kept')");
    $report = snap_schema_sync($pdo);
    $c = $col($pdo);
    $check('a loosened ban_type is tightened back to NOT NULL', ($c['IS_NULLABLE'] ?? '') === 'NO', json_encode($c));
    $check('the report says so', in_array('[schema-sync] snap_ban_list.ban_type (corrected: nullable → NOT NULL)', $changes($report), true),
        json_encode($changes($report)));
    $row = $pdo->query("SELECT ban_type, ban_value, reason FROM snap_ban_list")->fetchAll(PDO::FETCH_ASSOC);
    $check('the row it held is unchanged', $row === [['ban_type' => 'ip', 'ban_value' => '203.0.113.7', 'reason' => 'kept']], json_encode($row));

    // ── 3. drifted, holding a NULL ───────────────────────────────────────
    $pdo->exec($loosen);
    $pdo->exec("INSERT INTO snap_ban_list (ban_type, ban_value, reason) VALUES (NULL, 'orphan', 'null kept')");
    $report = snap_schema_sync($pdo);
    $c = $col($pdo);
    $check('with a NULL present, ban_type is left nullable rather than rewritten', ($c['IS_NULLABLE'] ?? '') === 'YES', json_encode($c));
    $check('and the report names the column and the NULL rows',
        in_array('SYNC snap_ban_list.ban_type: 1 rows contain NULL; the column was left unchanged.', $report['errors'] ?? [], true),
        json_encode($report['errors'] ?? []));
    $n = (int)$pdo->query("SELECT COUNT(*) FROM snap_ban_list WHERE ban_type IS NULL AND ban_value = 'orphan'")->fetchColumn();
    $check('and the NULL row is still there', $n === 1, (string)$n);
} catch (Throwable $e) {
    $check('the fixture ran', false, $e->getMessage());
} finally {
    $pdo = null; $admin = null;
    if (is_resource($db)) { @proc_terminate($db); @proc_close($db); }
    usleep(300000);
    if (!$fails) $rmtree($work); else echo "\n  Kept for inspection: {$work}\n";
}

echo "\n" . ($fails ? 'FAIL' : 'PASS') . " ({$checks} checks" . ($fails ? ', ' . count($fails) . ' failed' : '') . ")\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
