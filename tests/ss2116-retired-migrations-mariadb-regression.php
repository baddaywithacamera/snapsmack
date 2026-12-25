<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-2116. The 38 legacy migrations are retired: an update never runs them,
 * whatever is on disk and whatever snap_migrations holds.
 *
 * Measured before the fix (room 20382): a site with all 38 files on disk and
 * nothing recorded ran 33 of them on its next update, deleted every community
 * token, overwrote snap_images.modified_at on every photograph, then failed on
 * migrate-trigram-type.sql, so every later update failed the same way.
 *
 * This test builds that site on real MariaDB (the engine the fleet runs) from
 * the canonical schema, puts the real 38 files on disk, records nothing, seeds
 * a community token and photographs whose modified_at differs from img_date,
 * and then calls the updater's own functions exactly as stage_migrate does.
 * It also proves retirement does not freeze the future: a new, non-retired
 * migration still runs, and a column missing from the live schema still
 * arrives through the canonical diff.
 *
 * The updater is loaded from a TEMPORARY COPY of core/, database/schema/ and
 * migrations/, never from this checkout: loading core/updater.php heals
 * .htaccess and writes .user.ini next to core/, and the migration runner
 * deletes the files it applies.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip: on a
 * machine without that fixture it FAILS, by design (Muse 20454), so a missing
 * database shows as red and is never counted as a pass.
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
$copyTree = static function (string $from, string $to) use (&$copyTree): void {
    @mkdir($to, 0777, true);
    foreach (new DirectoryIterator($from) as $item) {
        if ($item->isDot()) continue;
        $target = $to . DIRECTORY_SEPARATOR . $item->getFilename();
        $item->isDir() ? $copyTree($item->getPathname(), $target) : copy($item->getPathname(), $target);
    }
};

echo "SS-2116: retired migrations never run, on real MariaDB\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2116-' . bin2hex(random_bytes(4));
$site = $work . DIRECTORY_SEPARATOR . 'site';
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($work, 0777, true);
$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)stream_socket_get_name($sock, false), strrpos((string)stream_socket_get_name($sock, false), ':') + 1);
fclose($sock);
$password = bin2hex(random_bytes(16));
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null;

try {
    foreach (['core', 'database' . DIRECTORY_SEPARATOR . 'schema', 'migrations'] as $dir) {
        $copyTree($root . DIRECTORY_SEPARATOR . $dir, $site . DIRECTORY_SEPARATOR . $dir);
    }
    $retiredNames = array_map('basename', glob($site . '/migrations/migrate*.sql') ?: []);
    sort($retiredNames);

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
    $admin->exec('CREATE DATABASE site CHARACTER SET utf8mb4');
    $pdo = new PDO($dsn . ';dbname=site', 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // The canonical schema, loaded by MariaDB's own client as an install does.
    $client = $binDir . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'mariadb.exe' : 'mariadb');
    $load = proc_open([$client, '-h', '127.0.0.1', '-P', (string)$port, '-u', 'root', 'site'],
        [0 => ['file', $site . '/database/schema/snapsmack_canonical.sql', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $lp, null, array_merge(getenv(), ['MYSQL_PWD' => $password]));
    $loadOut = stream_get_contents($lp[1]) . stream_get_contents($lp[2]);
    if (proc_close($load) !== 0) throw new RuntimeException('canonical schema did not load: ' . trim($loadOut));

    // The damaged site: a community token, three photographs edited after upload,
    // nothing recorded in snap_migrations, the canonical column ui_mode missing.
    $pdo->exec("INSERT INTO snap_community_tokens (user_id, token, type, expires_at) VALUES (1, REPEAT('a', 64), 'verify', DATE_ADD(NOW(), INTERVAL 1 DAY))");
    $pdo->exec("INSERT INTO snap_community_sessions (user_id, token, expires_at) VALUES (1, REPEAT('b', 64), DATE_ADD(NOW(), INTERVAL 1 DAY))");
    foreach ([1, 2, 3] as $n) {
        $pdo->exec("INSERT INTO snap_images (img_title, img_slug, img_date, img_file, modified_at)
                    VALUES ('Photo {$n}', 'photo-{$n}', '2020-01-0{$n} 10:00:00', 'p{$n}.jpg', '2026-12-2{$n} 09:00:00')");
    }
    $pdo->exec('ALTER TABLE snap_users DROP COLUMN ui_mode');

    // The updater runs in its own process, from the copy, as stage_migrate calls it.
    $probe = 'migrate-zz-ss2116-probe.sql';
    $child = '$pdo = new PDO(' . var_export($dsn . ';dbname=site', true) . ', "root", ' . var_export($password, true)
        . ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
        . ' require ' . var_export($site . '/core/updater.php', true) . ';'
        . ' $r = [];'
        . ' $r["retired"] = defined("UPDATER_RETIRED_MIGRATIONS") ? UPDATER_RETIRED_MIGRATIONS : [];'
        . ' $r["found"] = array_map("basename", updater_find_migrations($pdo));'
        . ' $st = updater_migration_status($pdo); $r["pending"] = $st["pending"]; $r["ghosts"] = $st["ghosts"]; $r["applied"] = $st["applied"];'
        . ' $all = glob(UPDATER_MIGRATIONS_DIR . "/migrate*.sql"); sort($all);'
        . ' $run = updater_run_migrations($pdo, $all);'
        . ' $r["run_success"] = $run["success"]; $r["run_applied"] = $run["applied"]; $r["run_errors"] = $run["errors"];'
        . ' $r["recorded"] = $pdo->query("SELECT COUNT(*) FROM snap_migrations")->fetchColumn();'
        . ' $r["on_disk_after"] = count(glob(UPDATER_MIGRATIONS_DIR . "/migrate*.sql"));'
        . ' $r["selector_new"] = !function_exists("updater_select_runnable_migrations") ? null : updater_select_runnable_migrations(array_merge(array_map("basename", $all), [' . var_export($probe, true) . ']), [],'
        . '     array_merge(UPDATER_KNOWN_MIGRATIONS, [' . var_export($probe, true) . ']), UPDATER_RETIRED_MIGRATIONS);'
        . ' file_put_contents(UPDATER_MIGRATIONS_DIR . "/" . ' . var_export($probe, true) . ', "CREATE TABLE IF NOT EXISTS snap_ss2116_probe (id INT PRIMARY KEY);");'
        . ' $new = updater_run_migrations($pdo, [UPDATER_MIGRATIONS_DIR . "/" . ' . var_export($probe, true) . ']);'
        . ' $r["new_applied"] = $new["applied"];'
        . ' echo "\nRESULT " . json_encode($r) . "\n";';
    $proc = proc_open([PHP_BINARY, '-d', 'extension=pdo_mysql', '-r', $child], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $cp, $site);
    fclose($cp[0]);
    // stdout carries the result; the updater's own log lines go to stderr.
    $childOut = stream_get_contents($cp[1]);
    $childErr = stream_get_contents($cp[2]);
    proc_close($proc);
    if (!preg_match('/^RESULT (.*)$/m', $childOut, $m)) throw new RuntimeException('updater child gave no result: ' . trim($childOut . $childErr));
    $r = json_decode($m[1], true);
    if (!is_array($r)) throw new RuntimeException("updater child result is not JSON (" . json_last_error_msg() . "): " . substr($m[1], 0, 600));

    // Tolerant of the code before SS-2116, so the same test run there shows the damage.
    $retired = $r['retired'];
    sort($retired);
    $check('all 38 shipped migration files are on the retired list', count($retiredNames) === 38 && $retired === $retiredNames,
        count($retiredNames) . ' files, ' . count($retired) . ' retired');
    $check('the updater finds nothing to run with all 38 on disk and nothing recorded', $r['found'] === [], json_encode($r['found']));
    $check('the Schema Recovery panel lists nothing pending', $r['pending'] === [], json_encode($r['pending']));
    $check('and no retired file is called a ghost', $r['ghosts'] === [], json_encode($r['ghosts']));
    $check('and nothing applied is listed', $r['applied'] === [], json_encode($r['applied']));
    $legacyApplied = array_values(array_intersect($r['run_applied'], $retiredNames));
    $check('running all 38 through the migration runner applies none of them', $legacyApplied === [], json_encode($legacyApplied));
    $check('the update reports success', $r['run_success'] === true, json_encode($r['run_errors']));
    $check('nothing is recorded in snap_migrations', (int)$r['recorded'] === 0, (string)$r['recorded']);
    $check('every retired file is still on disk, untouched', (int)$r['on_disk_after'] === 38, (string)$r['on_disk_after']);

    $tokens = (int)$pdo->query('SELECT COUNT(*) FROM snap_community_tokens')->fetchColumn();
    $sessions = (int)$pdo->query('SELECT COUNT(*) FROM snap_community_sessions')->fetchColumn();
    $check('the community token survives', $tokens === 1, (string)$tokens);
    $check('the community session survives', $sessions === 1, (string)$sessions);
    $kept = (int)$pdo->query("SELECT COUNT(*) FROM snap_images WHERE modified_at > img_date AND modified_at LIKE '2026-12-2%'")->fetchColumn();
    $check('every photograph keeps its modified date', $kept === 3, (string)$kept);
    $uiMode = $pdo->query("SHOW COLUMNS FROM snap_users LIKE 'ui_mode'")->fetchAll();
    $check('a column missing from the live schema still arrives through the canonical diff', count($uiMode) === 1);

    $check('a new migration that is not retired is still selected to run', $r['selector_new'] === [$probe], json_encode($r['selector_new']));
    $probeTable = $pdo->query("SHOW TABLES LIKE 'snap_ss2116_probe'")->fetchAll();
    $check('and the runner still runs and records it', $r['new_applied'] === [$probe] && count($probeTable) === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM snap_migrations WHERE migration = " . $pdo->quote($probe))->fetchColumn() === 1,
        json_encode($r['new_applied']));
} catch (Throwable $e) {
    $check('the test ran to the end', false, $e->getMessage());
} finally {
    if (is_resource($db)) {
        proc_terminate($db);
        proc_close($db);
    }
    usleep(500000);
    $rmtree($work);
}

echo "\n" . ($fails ? count($fails) . " of {$checks} FAILED\n" : "PASS: {$checks} checks\n");
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
