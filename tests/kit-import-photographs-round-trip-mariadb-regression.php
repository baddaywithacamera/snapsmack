<?php
declare(strict_types=1);
/**
 * SS-1426, SS-1431, SS-1427: a Recovery Kit
 * made by the site's own exporter, imported by the site's own importer, on a
 * real MariaDB server, with real photograph files -- and the files read back
 * off the disk afterwards.
 *
 * The sqlite regressions beside this one cannot reach a COMPLETE result: the
 * schema sync runs a MySQL-only query there and always leaves one error. Here
 * it runs for real, so "complete" is either earned or it is not.
 *
 *   1. seed a small blog on MariaDB (canonical schema), with three
 *      photographs and their thumbnails on disk, and an account with 2FA on;
 *   2. SnapSmackExport::exportRecoveryKit() -- the kit the Download button
 *      makes. It carries the database and INVENTORIES the photographs;
 *   3. import that kit with SnapSmackRecovery::importRecoveryKit() into a
 *      FRESH site directory and a fresh database, under a name like an
 *      uploaded file's, in four shapes:
 *        A. the photographs beside manifest.json in the kit (the flat
 *           directory the installer also reads)   -> files back, complete;
 *        B. the photographs already put back on the new site (as a file
 *           backup would), kit as downloaded       -> verified, complete;
 *        C. as A with one photograph left out     -> NOT complete, named;
 *        D. as B with one photograph's bytes changed -> NOT complete, named;
 *   and in each, the files are read off the disk and hashed.
 *
 * Needs SNAPSMACK_MARIADB_BIN. It does NOT skip. The MariaDB start-up and
 * shut-down are copied unchanged from
 * tests/ss1570-database-restore-round-trip-mariadb-regression.php.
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

/** A 12x8 JPEG made once with GD and pasted, so GD can decode it here when it is loaded. */
$jpeg = base64_decode(
    '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcg'
    . 'SlBFRyB2ODApLCBxdWFsaXR5ID0gODAK/9sAQwAGBAUGBQQGBgUGBwcGCAoQCgoJCQoUDg8MEBcU'
    . 'GBgXFBYWGh0lHxobIxwWFiAsICMmJykqKRkfLTAtKDAlKCko/9sAQwEHBwcKCAoTCgoTKBoWGigo'
    . 'KCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgo/8AAEQgACAAM'
    . 'AwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMF'
    . 'BQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkq'
    . 'NDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqi'
    . 'o6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/E'
    . 'AB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMR'
    . 'BAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVG'
    . 'R0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKz'
    . 'tLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8A'
    . 'zKKKK9c8w//Z'
);
// Three DIFFERENT photographs: bytes after the end-of-image marker are ignored
// by readers and change the SHA-256, so a mix-up between files is visible.
$photoBytes = static fn (string $tag): string => $jpeg . "\n" . $tag . "\n";

echo "SS-1426/1431/1427: a Recovery Kit round trip with photographs, on real MariaDB\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss1426-mdb-' . bin2hex(random_bytes(4));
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

    $settings = static function (PDO $pdo, array $kv): void {
        $set = $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) '
            . 'ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)');
        foreach ($kv as $k => $v) $set->execute([$k, $v]);
    };

    // ── 1. THE ORIGINAL SITE ────────────────────────────────────────────────
    echo "STAGE 1 — a blog with three photographs on disk\n";
    $src = $work . DIRECTORY_SEPARATOR . 'original-site';
    $blog = $load('blog');
    $settings($blog, [
        'site_name' => 'Kit Round Trip', 'site_mode' => 'photoblog',
        'site_url' => 'https://kit-round-trip.example.invalid/',
        'installed_version' => (string)SNAPSMACK_VERSION_SHORT,
    ]);
    $photos = [];   // relative path => sha256
    $img = $blog->prepare('INSERT INTO snap_images (img_title, img_slug, img_date, img_file, '
        . 'img_thumb_square, img_thumb_aspect) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ([1, 2, 3] as $n) {
        $rel = "img_uploads/2026/12/photo-{$n}.jpg";
        $sq  = "img_uploads/2026/12/thumbs/t_photo-{$n}.jpg";
        $asp = "img_uploads/2026/12/thumbs/a_photo-{$n}.jpg";
        foreach ([$rel => "photo {$n}", $sq => "square {$n}", $asp => "aspect {$n}"] as $path => $tag) {
            @mkdir(dirname($src . '/' . $path), 0777, true);
            file_put_contents($src . '/' . $path, $photoBytes($tag));
            $photos[$path] = hash_file('sha256', $src . '/' . $path);
        }
        $img->execute(["Photo {$n}", "photo-{$n}", "2026-12-0{$n} 12:00:00", $rel, $sq, $asp]);
    }
    $passwordHash = password_hash('correct horse', PASSWORD_DEFAULT);
    $blog->prepare('INSERT INTO snap_users (username, password_hash, user_role, totp_secret, '
        . 'totp_enabled, totp_recovery_json, recovery_code_hash) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute(['owner', $passwordHash, 'admin', 'JBSWY3DPEHPK3PXP', 1, '["a","b"]', 'x-recovery-hash']);
    $check('the original site has 3 photograph rows and 9 image files on disk',
        (int)$blog->query('SELECT COUNT(*) FROM snap_images')->fetchColumn() === 3 && count($photos) === 9);

    // ── 2. THE KIT THE DOWNLOAD BUTTON MAKES ────────────────────────────────
    echo "\nSTAGE 2 — SnapSmackExport::exportRecoveryKit()\n";
    $made = (new SnapSmackExport($blog, $src))->exportRecoveryKit();
    $exported[] = $made;
    $kitFile = $work . DIRECTORY_SEPARATOR . 'kit.tar.gz';
    copy($made, $kitFile);
    $kitDir = $work . DIRECTORY_SEPARATOR . 'kit-unpacked';
    (new PharData($kitFile))->extractTo($kitDir, null, true);
    $manifests = glob($kitDir . '/*/manifest.json') ?: [];
    $check('the kit has one manifest.json', count($manifests) === 1, json_encode($manifests));
    $kitRoot = dirname((string)($manifests[0] ?? ''));
    $manifest = json_decode((string)@file_get_contents($kitRoot . '/manifest.json'), true) ?: [];
    $inventoried = array_filter((array)($manifest['files'] ?? []),
        static fn ($m) => ($m['bundled'] ?? null) === false);
    $check('the kit INVENTORIES all nine image files (it does not carry them)',
        count($inventoried) === 9 && !is_file($kitRoot . '/photo-1.jpg'), (string)count($inventoried));
    $check('and records each one\'s SHA-256 as it was on the original site',
        count(array_filter(array_keys($photos), static fn ($p) =>
            ($manifest['files'][$p]['checksum'] ?? '') === 'sha256:' . $photos[$p])) === 9);

    // Re-pack a kit directory as a .tar.gz the way the exporter does, and copy
    // it to a name like PHP's upload temp file, because that is what the admin
    // page hands to importRecoveryKit().
    $pack = static function (string $dir, string $name) use ($work): string {
        $tar = $work . DIRECTORY_SEPARATOR . $name . '.tar';
        $p = new PharData($tar);
        $p->buildFromDirectory($dir);
        $gz = $p->compress(Phar::GZ)->getPath();
        unset($p);
        $upload = $work . DIRECTORY_SEPARATOR . 'php' . strtoupper(bin2hex(random_bytes(2))) . '.tmp';
        copy($gz, $upload);
        return $upload;
    };
    $copyTree = static function (string $from, string $to) : void {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
                     RecursiveIteratorIterator::SELF_FIRST) as $item) {
            $dest = $to . DIRECTORY_SEPARATOR . substr($item->getPathname(), strlen($from) + 1);
            $item->isDir() ? @mkdir($dest, 0777, true) : copy($item->getPathname(), $dest);
        }
    };
    $flatKit = static function (string $name, array $leaveOut) use ($work, $kitRoot, $src, $photos, $copyTree): string {
        $dir = $work . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . basename($kitRoot);
        @mkdir($dir, 0777, true);
        $copyTree($kitRoot, $dir);
        foreach (array_keys($photos) as $rel) {
            if (in_array($rel, $leaveOut, true)) continue;
            copy($src . '/' . $rel, $dir . '/' . basename($rel));
        }
        return dirname($dir);
    };

    // A fresh site: its own directory, its own empty canonical database, a
    // different site_uuid (a rebuilt site mints a new one; that is a warning).
    $fresh = static function (string $name) use ($work, $load, $settings): array {
        $dir = $work . DIRECTORY_SEPARATOR . 'site-' . $name;
        @mkdir($dir, 0777, true);
        $pdo = $load('site_' . $name);
        $settings($pdo, [
            'site_mode' => 'photoblog', 'site_url' => 'https://kit-round-trip.example.invalid/',
            'installed_version' => (string)SNAPSMACK_VERSION_SHORT, 'site_uuid' => 'fresh-' . $name,
        ]);
        return [$dir, $pdo];
    };
    $import = static function (PDO $pdo, string $dir, string $upload): array {
        ob_start();
        try {
            $r = (new SnapSmackRecovery($pdo, $dir))->importRecoveryKit($upload);
        } finally {
            $log = (string)ob_get_clean();
        }
        $r['_log'] = $log;
        return $r;
    };
    $onDisk = static function (string $dir, array $paths) use ($photos): array {
        $bad = [];
        foreach ($paths as $rel) {
            $f = $dir . '/' . $rel;
            if (!is_file($f)) { $bad[] = "{$rel}: absent"; continue; }
            if (hash_file('sha256', $f) !== $photos[$rel]) $bad[] = "{$rel}: different bytes";
        }
        return $bad;
    };

    // ── A. PHOTOGRAPHS BESIDE THE MANIFEST ──────────────────────────────────
    echo "\nSTAGE 3A — fresh site; the photographs are beside manifest.json in the kit\n";
    [$siteA, $pdoA] = $fresh('a');
    $rA = $import($pdoA, $siteA, $pack($flatKit('kit-a', []), 'kit-a'));
    $check('the import was not refused', ($rA['refused'] ?? true) === false, json_encode($rA['errors'] ?? []));
    $mainPhotos = array_values(array_filter(array_keys($photos), static fn ($p) => !str_contains($p, '/thumbs/')));
    $badA = $onDisk($siteA, $mainPhotos);
    $check('EVERY photograph is on the new site\'s disk, at the path the row names, '
        . 'with the SHA-256 the original had', $badA === [], implode('; ', $badA));
    $schemaErrors = array_filter((array)($rA['errors'] ?? []), static fn ($e) => str_contains((string)$e, 'Schema sync'));
    $check('the schema sync ran on MariaDB without error', $schemaErrors === [], json_encode($schemaErrors));
    $rowsA = $pdoA->query('SELECT img_file FROM snap_images ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $check('the restored rows point at those files', $rowsA === [
        'img_uploads/2026/12/photo-1.jpg', 'img_uploads/2026/12/photo-2.jpg', 'img_uploads/2026/12/photo-3.jpg'],
        json_encode($rowsA));
    $check('the import counts the three photographs it put back',
        (int)($rA['media']['images']['restored'] ?? -1) === 3, json_encode($rA['media']['images'] ?? null));
    // THUMBNAILS ARE MADE, NOT COPIED. Like the installer, the import puts
    // the photographs back from the flat directory and regenerates their
    // thumbnails with GD (regenerateAndChecksum). So the outcome depends on
    // the host, and both outcomes are checked for what they must say.
    if (extension_loaded('gd')) {
        $check('with GD: the import reports no errors', ($rA['errors'] ?? ['x']) === [], json_encode($rA['errors'] ?? null));
        $check('with GD: all nine inventory entries are on disk (thumbnails regenerated)',
            ($rA['inventory_verified'] ?? -1) === 9 && ($rA['inventory_absent'] ?? -1) === 0
            && ($rA['inventory_changed'] ?? -1) === 0,
            json_encode([$rA['inventory_verified'] ?? null, $rA['inventory_absent'] ?? null, $rA['inventory_changed'] ?? null]));
        $check('with GD: THE ENGINE CALLS IT COMPLETE, and lists nothing outstanding',
            ($rA['complete'] ?? null) === true && ($rA['remaining'] ?? ['x']) === [],
            json_encode($rA['remaining'] ?? null));
    } else {
        echo "  (no GD in this PHP, so thumbnails cannot be made; run with -d extension=gd for the GD outcome)\n";
        $check('without GD: the thumbnail failure is reported as an error, named by phase',
            count(array_filter((array)($rA['errors'] ?? []), static fn ($e) => str_starts_with((string)$e, 'Thumbnails:'))) === 3,
            json_encode($rA['errors'] ?? null));
        $check('without GD: the three photographs are verified and the six thumbnails are named outstanding',
            ($rA['inventory_verified'] ?? -1) === 3 && ($rA['inventory_absent'] ?? -1) === 6,
            json_encode([$rA['inventory_verified'] ?? null, $rA['inventory_absent'] ?? null]));
        $check('without GD: THE ENGINE DOES NOT CALL IT COMPLETE', ($rA['complete'] ?? null) === false);
    }
    $user = $pdoA->query("SELECT * FROM snap_users WHERE username = 'owner'")->fetch(PDO::FETCH_ASSOC) ?: [];
    $check('the account came back with its password hash',
        ($user['password_hash'] ?? '') === $passwordHash);
    // The second-factor checks belong to SS-1433, held for Sean (PM 20674); they
    // live on claude/ss1427-kit-import with that commit.

    // ── B. PHOTOGRAPHS ALREADY PUT BACK, KIT AS DOWNLOADED ──────────────────
    echo "\nSTAGE 3B — fresh site; the photographs were put back first, kit as downloaded\n";
    [$siteB, $pdoB] = $fresh('b');
    $copyTree($src . '/img_uploads', ($siteB . '/img_uploads'));
    $rB = $import($pdoB, $siteB, $pack(dirname($kitRoot), 'kit-b'));
    $check('the import reports no errors', ($rB['errors'] ?? ['x']) === [], json_encode($rB['errors'] ?? null));
    $check('every file is still there with the original bytes', $onDisk($siteB, array_keys($photos)) === []);
    $check('the photographs are found in place, not copied', (int)($rB['media']['images']['in_place'] ?? -1) === 3);
    $check('all nine inventory entries are verified against the disk', ($rB['inventory_verified'] ?? -1) === 9);
    $check('THE ENGINE CALLS IT COMPLETE', ($rB['complete'] ?? null) === true, json_encode($rB['remaining'] ?? null));

    // ── C. ONE PHOTOGRAPH LEFT BEHIND ───────────────────────────────────────
    echo "\nSTAGE 3C — fresh site; the kit is missing one photograph\n";
    [$siteC, $pdoC] = $fresh('c');
    $rC = $import($pdoC, $siteC, $pack($flatKit('kit-c', ['img_uploads/2026/12/photo-2.jpg']), 'kit-c'));
    $check('the other two photographs still came back',
        $onDisk($siteC, ['img_uploads/2026/12/photo-1.jpg', 'img_uploads/2026/12/photo-3.jpg']) === []);
    $check('the missing photograph is not invented on disk', !is_file($siteC . '/img_uploads/2026/12/photo-2.jpg'));
    $check('it is counted missing', (int)($rC['missing'] ?? 0) >= 1, (string)($rC['missing'] ?? ''));
    $check('THE ENGINE DOES NOT CALL IT COMPLETE', ($rC['complete'] ?? null) === false);
    $check('and names what is outstanding',
        ($rC['remaining'] ?? []) !== [] && str_contains(implode(' ', (array)$rC['remaining']), 'not on'),
        json_encode($rC['remaining'] ?? null));
    $check('and the progress log names the photograph', str_contains((string)$rC['_log'], 'photo-2.jpg'));

    // ── D. ONE PHOTOGRAPH WITH DIFFERENT BYTES ──────────────────────────────
    echo "\nSTAGE 3D — fresh site; one photograph on disk is not the one the kit recorded\n";
    [$siteD, $pdoD] = $fresh('d');
    $copyTree($src . '/img_uploads', ($siteD . '/img_uploads'));
    file_put_contents($siteD . '/img_uploads/2026/12/photo-3.jpg', $photoBytes('not photo 3'));
    $rD = $import($pdoD, $siteD, $pack(dirname($kitRoot), 'kit-d'));
    $check('the changed file is counted as differing from the kit',
        ($rD['inventory_changed'] ?? 0) === 1, json_encode($rD['inventory_changed'] ?? null));
    $check('THE ENGINE DOES NOT CALL IT COMPLETE', ($rD['complete'] ?? null) === false);
    $check('and says which kind of problem it is',
        str_contains(implode(' ', (array)($rD['remaining'] ?? [])), 'checksum differs'),
        json_encode($rD['remaining'] ?? null));
} catch (Throwable $e) {
    $check('fixture ran: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) { for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); } proc_terminate($db); proc_close($db); }
    foreach ($exported as $f) @unlink($f);
    $rmtree($work);
}

echo $fails ? "FAILED: " . count($fails) . " of {$checks}\n" : "PASS: kit import photographs round trip on MariaDB ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
