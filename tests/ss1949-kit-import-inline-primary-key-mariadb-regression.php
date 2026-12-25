<?php
declare(strict_types=1);
/**
 * SS-1949: a Recovery Kit import must not report "Multiple primary key
 * defined" (MariaDB error 1068) from the schema sync that runs after the dump.
 *
 * snap_feed_items is the one table in the canonical schema whose primary key
 * is written inline (`id INT AUTO_INCREMENT PRIMARY KEY`). The schema sync
 * copies a column's canonical definition into ALTER TABLE ... MODIFY COLUMN
 * whenever the live column differs. Two ways it has reached that statement:
 *
 *   1. (fixed by ea64c40da) the inline PRIMARY KEY was not read as NOT NULL,
 *      so a CORRECT id column looked like drift on every sync;
 *   2. (this ticket's remaining cause) when the id column really does differ,
 *      the MODIFY re-declared PRIMARY KEY on a column that already is the
 *      primary key, and MariaDB refused the whole statement with 1068.
 *
 * Real MariaDB, the site's own exporter and importer, fresh sites:
 *   A. a correct inline primary key: the import is clean, the key is left as
 *      it was, a repeated sync is clean, and the restored rows are
 *      byte-identical to the kit's;
 *   B. an id column of a narrower integer type: the sync widens it, keeps it
 *      the primary key with auto-increment, a repeated sync is clean, and the
 *      restored rows are byte-identical to the kit's.
 *
 * Needs SNAPSMACK_MARIADB_BIN. It does NOT skip. The MariaDB start-up and
 * shut-down are copied unchanged from
 * tests/kit-import-photographs-round-trip-mariadb-regression.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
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

echo "SS-1949: Recovery Kit import, schema sync and an inline primary key, on real MariaDB\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1949-mdb-' . bin2hex(random_bytes(4));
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
$exported = [];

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

    require_once $root . '/core/constants.php';
    require_once $root . '/core/export-engine.php';
    require_once $root . '/core/recovery-engine.php';
    require_once $root . '/core/schema-sync.php';

    $settings = static function (PDO $pdo, array $kv): void {
        $set = $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) '
            . 'ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)');
        foreach ($kv as $k => $v) $set->execute([$k, $v]);
    };
    // Every column as hex, so "identical" means identical bytes, NULL kept apart from ''.
    $rows = static function (PDO $pdo, string $table): array {
        $cols = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = '{$table}' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        $sel = implode(', ', array_map(static fn ($c) => "IF(`{$c}` IS NULL, 'NULL', HEX(`{$c}`)) AS `{$c}`", $cols));
        return $pdo->query("SELECT {$sel} FROM `{$table}` ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
    };
    $idColumn = static function (PDO $pdo): array {
        return $pdo->query("SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA FROM INFORMATION_SCHEMA.COLUMNS "
            . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'snap_feed_items' AND COLUMN_NAME = 'id'")
            ->fetch(PDO::FETCH_ASSOC) ?: [];
    };
    $primaryKey = static function (PDO $pdo): array {
        return $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = 'snap_feed_items' AND INDEX_NAME = 'PRIMARY'")->fetchAll(PDO::FETCH_COLUMN);
    };
    $autoInc = static function (PDO $pdo): int {
        return (int)$pdo->query("SELECT AUTO_INCREMENT FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() "
            . "AND TABLE_NAME = 'snap_feed_items'")->fetchColumn();
    };
    $dupKey = static fn (array $errors): array => array_values(array_filter($errors,
        static fn ($e) => preg_match('/1068|Multiple primary key/i', (string)$e) === 1));

    // A blog with a synthetic feed row (id 4242, NULL dates, non-ASCII title)
    // and a photograph row. $idType is the id column's type on that blog.
    $source = static function (string $name, string $idType) use ($load, $settings): PDO {
        $pdo = $load($name);
        if ($idType !== 'INT') {
            $pdo->exec("ALTER TABLE snap_feed_items MODIFY COLUMN id {$idType} NOT NULL AUTO_INCREMENT");
        }
        $settings($pdo, [
            'site_name' => 'Inline Key ' . $name, 'site_mode' => 'photoblog',
            'site_url' => 'https://inline-key.example.invalid/',
            'installed_version' => (string)SNAPSMACK_VERSION_SHORT,
        ]);
        $pdo->prepare('INSERT INTO snap_feed_items (id, site_url, host, blog_name, post_url, image_url, title, '
            . 'pub_date, fetched_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            4242, 'https://other.example.invalid/', 'other.example.invalid', "Caf\u{e9} Blog",
            'https://other.example.invalid/p/1', 'https://other.example.invalid/i/1.jpg',
            "R\u{e9}sum\u{e9} \u{2014} \"quoted\" 'x'", null, '2026-12-14 03:37:49',
        ]);
        $pdo->prepare('INSERT INTO snap_images (img_title, img_slug, img_date, img_file) VALUES (?, ?, ?, ?)')
            ->execute(['Photo 1', 'photo-1', '2026-12-01 12:00:00', 'img_uploads/2026/12/photo-1.jpg']);
        return $pdo;
    };
    $kit = static function (PDO $pdo, string $name) use ($work, &$exported): string {
        $dir = $work . DIRECTORY_SEPARATOR . 'src-' . $name;
        @mkdir($dir, 0777, true);
        $made = (new SnapSmackExport($pdo, $dir))->exportRecoveryKit();
        $exported[] = $made;
        $upload = $work . DIRECTORY_SEPARATOR . 'php' . strtoupper(bin2hex(random_bytes(2))) . '.tmp';
        copy($made, $upload);
        return $upload;
    };
    $importFresh = static function (string $name, string $upload) use ($work, $load, $settings): array {
        $dir = $work . DIRECTORY_SEPARATOR . 'site-' . $name;
        @mkdir($dir, 0777, true);
        $pdo = $load('site_' . $name);
        $settings($pdo, [
            'site_mode' => 'photoblog', 'site_url' => 'https://inline-key.example.invalid/',
            'installed_version' => (string)SNAPSMACK_VERSION_SHORT, 'site_uuid' => 'fresh-' . $name,
        ]);
        ob_start();
        try {
            $r = (new SnapSmackRecovery($pdo, $dir))->importRecoveryKit($upload);
        } finally {
            ob_end_clean();
        }
        return [$pdo, $r];
    };
    $syncTwice = static function (PDO $pdo): array {
        ob_start();
        try { return snap_schema_sync($pdo); } finally { ob_end_clean(); }
    };

    foreach ([
        'A' => ['INT', 'a correct inline primary key'],
        'B' => ['MEDIUMINT', 'an id column narrower than the canonical INT'],
    ] as $stage => [$idType, $what]) {
        echo "\nSTAGE {$stage} — {$what}\n";
        $src = $source('blog_' . strtolower($stage), $idType);
        $srcFeed = $rows($src, 'snap_feed_items');
        $srcImages = $rows($src, 'snap_images');
        [$pdo, $r] = $importFresh(strtolower($stage), $kit($src, strtolower($stage)));
        $errors = (array)($r['errors'] ?? []);
        $syncErrors = (array)($r['schema_sync']['errors'] ?? ['schema sync did not run']);
        $check('the import was not refused', ($r['refused'] ?? true) === false, json_encode($errors));
        $check('the schema sync after the import reports no duplicate primary key',
            $dupKey($errors) === [] && $dupKey($syncErrors) === [], json_encode($dupKey($errors) ?: $dupKey($syncErrors)));
        $check('the schema sync after the import reports no error at all', $syncErrors === [], json_encode($syncErrors));
        $check('and the import passes no schema sync error on to the owner',
            array_filter($errors, static fn ($e) => str_contains((string)$e, 'Schema sync')) === [], json_encode($errors));
        $col = $idColumn($pdo);
        $check('snap_feed_items.id is INT, NOT NULL, the primary key, auto_increment',
            strtolower((string)($col['COLUMN_TYPE'] ?? '')) === 'int(11)' && ($col['IS_NULLABLE'] ?? '') === 'NO'
            && ($col['COLUMN_KEY'] ?? '') === 'PRI' && str_contains((string)($col['EXTRA'] ?? ''), 'auto_increment'),
            json_encode($col));
        $check('the table has one primary key, on id alone', $primaryKey($pdo) === ['id'], json_encode($primaryKey($pdo)));
        $corrected = array_values(array_filter((array)($r['schema_sync']['columns_added'] ?? []),
            static fn ($c) => str_contains((string)$c, 'snap_feed_items.id')));
        if ($stage === 'A') {
            $check('a correct id column is accepted unchanged (not "corrected")', $corrected === [], json_encode($corrected));
        } else {
            $check('the narrower id column is reported corrected to int',
                count($corrected) === 1 && str_contains($corrected[0], 'mediumint → int'), json_encode($corrected));
        }
        $check('the restored feed row is byte-identical to the kit\'s', $rows($pdo, 'snap_feed_items') === $srcFeed,
            json_encode($rows($pdo, 'snap_feed_items')));
        $check('the restored photograph row is byte-identical to the kit\'s', $rows($pdo, 'snap_images') === $srcImages);
        $check('auto-increment still continues after the restored id', $autoInc($pdo) >= 4243, (string)$autoInc($pdo));

        $again = $syncTwice($pdo);
        $check('a repeated schema sync reports no error', ($again['errors'] ?? ['x']) === [], json_encode($again['errors'] ?? null));
        $check('and changes nothing on snap_feed_items.id',
            array_filter((array)($again['columns_added'] ?? []), static fn ($c) => str_contains((string)$c, 'snap_feed_items.id')) === []);
        $check('and the feed and photograph rows are still byte-identical to the kit\'s',
            $rows($pdo, 'snap_feed_items') === $srcFeed && $rows($pdo, 'snap_images') === $srcImages);
        $check('and the key is still the one primary key with auto-increment',
            $primaryKey($pdo) === ['id'] && str_contains((string)($idColumn($pdo)['EXTRA'] ?? ''), 'auto_increment'));
    }
} catch (Throwable $e) {
    $check('fixture ran: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) { for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); } proc_terminate($db); proc_close($db); }
    foreach ($exported as $f) @unlink($f);
    $rmtree($work);
}

echo $fails ? "FAILED: " . count($fails) . " of {$checks}\n" : "PASS: kit import schema sync keeps an inline primary key on MariaDB ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
