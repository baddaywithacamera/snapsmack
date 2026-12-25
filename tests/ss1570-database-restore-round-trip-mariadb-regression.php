<?php
declare(strict_types=1);
/**
 * SS-1570: a database restore is proved by restoring a real blog and comparing
 * it, not by a fixture.
 *
 * The site's own recovery engine is the one component in SnapSmack that puts a
 * database back (the desktop restore says plainly that it does not). This runs
 * that path end to end on a real MariaDB server:
 *   1. load the canonical schema and seed a small blog: settings, posts,
 *      photographs, comments, including accented and curly-quoted text;
 *   2. export it with SnapSmackExport::generateSqlDump('full'), the dump a
 *      recovery kit carries as database.sql;
 *   3. restore it with SnapSmackRecovery::importSqlDump() into an EMPTY
 *      database (a move to a new server), and
 *   4. damage the original (delete posts, comments, change a setting) and
 *      restore the same dump over it (the bad day);
 *   and after each restore compare every table's row count, and the seeded
 *   rows byte for byte, with the original.
 *
 * Needs SNAPSMACK_MARIADB_BIN (the durable fixture is
 * C:\snapsmack\fixtures\mariadb-11.4.14-winx64\bin). It does NOT skip: on a
 * machine without that fixture it FAILS, so a missing database shows as red.
 * The MariaDB start-up and shut-down are copied unchanged from
 * tests/ss2126-bot-reason-in-canonical-mariadb-regression.php.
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

echo "SS-1570: a database restore, round trip, on real MariaDB\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1570-' . bin2hex(random_bytes(4));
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

    require_once $root . '/core/export-engine.php';
    require_once $root . '/core/recovery-engine.php';

    $tables = static function (PDO $pdo): array {
        $out = [];
        foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $out[$t] = (int)$pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn();
        }
        ksort($out);
        return $out;
    };
    $seeded = static function (PDO $pdo): array {
        return [
            'posts'    => $pdo->query('SELECT id, title, slug FROM snap_posts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'images'   => $pdo->query('SELECT id, img_title, img_slug, img_file FROM snap_images ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'comments' => $pdo->query('SELECT id, img_id, comment_author, comment_text, is_approved FROM snap_comments ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
            'settings' => $pdo->query("SELECT setting_key, setting_val FROM snap_settings WHERE setting_key IN ('site_name','site_mode','site_url') ORDER BY setting_key")->fetchAll(PDO::FETCH_ASSOC),
        ];
    };
    $dbFor = static function (string $dbName) use ($port, $password): PDO {
        return new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4;dbname={$dbName}", 'root', $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    };

    // 1. A small blog.
    $blog = $load('blog');
    $set = $blog->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)');
    foreach (['site_name' => "Caf\u{00e9} \u{2014} the \u{2018}test\u{2019} blog", 'site_mode' => 'photoblog', 'site_url' => 'https://restore.example.invalid/'] as $k => $v) $set->execute([$k, $v]);
    $post = $blog->prepare('INSERT INTO snap_posts (title, slug) VALUES (?, ?)');
    foreach ([["First light", 'first-light'], ["Na\u{00ef}ve \u{201c}quotes\u{201d}", 'naive-quotes'], ['Third', 'third']] as $p) $post->execute($p);
    $img = $blog->prepare('INSERT INTO snap_images (img_title, img_slug, img_date, img_file, img_thumb_aspect) VALUES (?, ?, ?, ?, ?)');
    foreach ([1, 2, 3, 4] as $n) $img->execute(["Photo {$n} \u{00e9}", "photo-{$n}", "2026-12-0{$n} 12:00:00", "img_uploads/p{$n}.jpg", 'img_uploads/p' . $n . '-thumb.jpg']);
    $com = $blog->prepare('INSERT INTO snap_comments (img_id, comment_author, comment_text, is_approved) VALUES (?, ?, ?, ?)');
    $com->execute([1, "Ren\u{00e9}e", "Lovely \u{2014} it\u{2019}s sharp.", 1]);
    $com->execute([2, 'Sam', "Line one\nline two; with a semicolon;", 0]);
    $before = $tables($blog);
    $beforeRows = $seeded($blog);
    $check('the seeded blog has 3 posts, 4 photographs and 2 comments',
        ($before['snap_posts'] ?? 0) === 3 && ($before['snap_images'] ?? 0) === 4 && ($before['snap_comments'] ?? 0) === 2, json_encode($before));

    // 2. The dump a recovery kit carries.
    $dumpFile = $work . DIRECTORY_SEPARATOR . 'database.sql';
    file_put_contents($dumpFile, (new SnapSmackExport($blog, $work))->generateSqlDump('full'));
    $check('the export wrote a dump', filesize($dumpFile) > 1000, (string)filesize($dumpFile));
    $before = $tables($blog);                 // the export may add site_uuid; compare against the blog as exported
    $beforeRows = $seeded($blog);

    // 3. Restore into an empty database: a move to a new server.
    $admin->exec('CREATE DATABASE moved CHARACTER SET utf8mb4');
    $moved = $dbFor('moved');
    $r = (new SnapSmackRecovery($moved, $work))->importSqlDump($dumpFile);
    $check('restore into an empty database reports no errors', $r['errors'] === [], json_encode(array_slice($r['errors'], 0, 3)));
    $check('restore into an empty database ran statements', ($r['imported'] ?? 0) > 0, (string)($r['imported'] ?? 0));
    $after = $tables($moved);
    $check('every table, and every table\'s row count, matches the original after a restore into an empty database',
        $after === $before, json_encode(array_diff_assoc($before, $after) + array_diff_assoc($after, $before)));
    $check('posts, photographs, comments and settings come back byte for byte (accents, curly quotes, a semicolon inside text)',
        $seeded($moved) === $beforeRows);

    // 4. The bad day: damage the original, restore the same dump over it.
    $blog->exec('DELETE FROM snap_posts WHERE id > 1');
    $blog->exec('DELETE FROM snap_comments');
    $blog->exec("UPDATE snap_settings SET setting_val = 'wrong' WHERE setting_key = 'site_name'");
    $damaged = $tables($blog);
    $check('the damage is real before the restore', ($damaged['snap_posts'] ?? 0) === 1 && ($damaged['snap_comments'] ?? 0) === 0);
    $r2 = (new SnapSmackRecovery($blog, $work))->importSqlDump($dumpFile);
    $check('restore over the damaged blog reports no errors', $r2['errors'] === [], json_encode(array_slice($r2['errors'], 0, 3)));
    $check('every table\'s row count matches the original after restoring over the damage', $tables($blog) === $before,
        json_encode(array_diff_assoc($before, $tables($blog))));
    $check('posts, photographs, comments and settings are back byte for byte', $seeded($blog) === $beforeRows);

    // Control: the dump without the comments table's data restores without its comments.
    $cut = (string)preg_replace('/^INSERT INTO `snap_comments`.*?;\n/ms', '', (string)file_get_contents($dumpFile));
    $cutFile = $work . DIRECTORY_SEPARATOR . 'cut.sql';
    file_put_contents($cutFile, $cut);
    $admin->exec('CREATE DATABASE control CHARACTER SET utf8mb4');
    $control = $dbFor('control');
    (new SnapSmackRecovery($control, $work))->importSqlDump($cutFile);
    $check('control: a dump missing the comments is caught by this comparison',
        ($tables($control)['snap_comments'] ?? -1) === 0 && $tables($control) !== $before);
} catch (Throwable $e) {
    $check('fixture ran: ' . $e->getMessage(), false);
} finally {
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) { for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); } proc_terminate($db); proc_close($db); }
    $rmtree($work);
}


echo $fails ? "FAILED: " . count($fails) . " of {$checks}\n" : "PASS: SS-1570 database restore round trip ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
