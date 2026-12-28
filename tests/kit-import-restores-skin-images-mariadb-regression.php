<?php
declare(strict_types=1);
/**
 * SS-2042: a Recovery Kit restore puts back the images uploaded in a skin's
 * settings.
 *
 * smack-skin.php saves those images (a profile picture, a background) in
 * uploads/skin-avatars/ and records the path as a setting. The kit has listed
 * them since 9e84f8f1f. Measured 28 December 2026 on dev c846d9d42: restored
 * from a kit whose files sit beside manifest.json (the flat directory the
 * installer also reads), the photographs came back and the skin image did
 * not, though it sat beside them; the import said one file was not on the
 * site and did not call itself complete. Nothing put uploads/skin-avatars/
 * back. SnapSmackRecovery::restoreSkinImages() does, for the kit import and
 * the installer, as restoreBranding() does for the logo.
 *
 * On a real MariaDB (canonical schema), the site's own exporter and importer:
 *   1. a site with a skin image on disk and the setting pointing at it;
 *   2. SnapSmackExport::exportRecoveryKit(): the kit lists it with a checksum;
 *   3. import into a FRESH site and database:
 *        A. the image beside manifest.json        -> put back, same bytes,
 *                                                     complete;
 *        B. the image already on the new site     -> verified in place,
 *                                                     complete;
 *        C. the kit without the image             -> named missing, NOT
 *                                                     complete, not invented;
 *        D. a non-image file under the image name -> REFUSED, not copied.
 *
 * Harness copied from tests/kit-import-photographs-round-trip-mariadb-regression.php.
 * Needs SNAPSMACK_MARIADB_BIN. It does NOT skip.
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

echo "SS-2042: a Recovery Kit puts back the images uploaded in a skin's settings, on real MariaDB\n\n";
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ss2042-mdb-' . bin2hex(random_bytes(4));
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
    echo "STAGE 1 — a site with an image uploaded in its skin settings\n";
    $src = $work . DIRECTORY_SEPARATOR . 'original-site';
    $blog = $load('blog');
    $avRel = 'uploads/skin-avatars/the-grid--skin_avatar.png';
    $avKey = 'the-grid__skin_avatar';
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAGUlEQVQokWM8IRfFQApgIkn1qIZRDUNKAwAGOgFgjz2lIwAAAABJRU5ErkJggg==');
    @mkdir(dirname($src . '/' . $avRel), 0777, true);
    file_put_contents($src . '/' . $avRel, $png);
    $avSum = hash('sha256', $png);
    $settings($blog, [
        'site_name' => 'Skin Images', 'site_mode' => 'photoblog', 'active_skin' => 'the-grid',
        'site_url' => 'https://skin-images.example.invalid/',
        'installed_version' => (string)SNAPSMACK_VERSION_SHORT, $avKey => $avRel,
    ]);
    $blog->prepare('INSERT INTO snap_users (username, password_hash, user_role) VALUES (?, ?, ?)')
        ->execute(['owner', password_hash('correct horse', PASSWORD_DEFAULT), 'admin']);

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
    $avMeta = $manifest['files'][$avRel] ?? null;
    $check('the kit lists the skin image, with its SHA-256 and where it goes back',
        is_array($avMeta) && ($avMeta['checksum'] ?? '') === 'sha256:' . $avSum
        && ($avMeta['restores_to'] ?? '') === $avRel && ($avMeta['bundled'] ?? null) === false, json_encode($avMeta));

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
    // A fresh site: its own directory, its own empty canonical database, a
    // different site_uuid (a rebuilt site mints a new one; that is a warning).
    $fresh = static function (string $name) use ($work, $load, $settings): array {
        $dir = $work . DIRECTORY_SEPARATOR . 'site-' . $name;
        @mkdir($dir, 0777, true);
        $pdo = $load('site_' . $name);
        $settings($pdo, [
            'site_mode' => 'photoblog', 'site_url' => 'https://skin-images.example.invalid/',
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
    // The kit as downloaded, with $extra files placed beside manifest.json.
    $flatKit = static function (string $name, array $extra) use ($work, $kitRoot, $copyTree): string {
        $dir = $work . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . basename($kitRoot);
        @mkdir($dir, 0777, true);
        $copyTree($kitRoot, $dir);
        foreach ($extra as $base => $bytes) file_put_contents($dir . '/' . $base, $bytes);
        return dirname($dir);
    };
    $setting = static fn (PDO $pdo): string => (string)$pdo->query('SELECT setting_val FROM snap_settings WHERE setting_key = '
        . $pdo->quote($avKey))->fetchColumn();

    // ── A. THE IMAGE BESIDE THE MANIFEST ────────────────────────────────────
    echo "\nSTAGE 3A — fresh site; the skin image is beside manifest.json in the kit\n";
    [$siteA, $pdoA] = $fresh('a');
    $rA = $import($pdoA, $siteA, $pack($flatKit('kit-a', [basename($avRel) => $png]), 'kit-a'));
    $check('the import was not refused and reports no errors',
        ($rA['refused'] ?? true) === false && ($rA['errors'] ?? ['x']) === [], json_encode($rA['errors'] ?? null));
    $check('THE SKIN IMAGE IS ON THE NEW SITE, at the path the setting names, with the original bytes',
        is_file($siteA . '/' . $avRel) && hash_file('sha256', $siteA . '/' . $avRel) === $avSum,
        json_encode([is_file($siteA . '/' . $avRel), $rA['remaining'] ?? null]));
    $check('the restored setting points at it', $setting($pdoA) === $avRel, $setting($pdoA));
    $check('the import counts it put back', (int)($rA['media']['skin_images']['restored'] ?? -1) === 1,
        json_encode($rA['media']['skin_images'] ?? null));
    $check('the kit\'s inventory entry is verified against the disk and nothing is outstanding',
        ($rA['inventory_verified'] ?? -1) === 1 && ($rA['inventory_absent'] ?? -1) === 0 && ($rA['inventory_changed'] ?? -1) === 0,
        json_encode([$rA['inventory_verified'] ?? null, $rA['inventory_absent'] ?? null, $rA['inventory_changed'] ?? null]));
    $check('THE ENGINE CALLS IT COMPLETE', ($rA['complete'] ?? null) === true, json_encode($rA['remaining'] ?? null));

    // ── B. THE IMAGE ALREADY PUT BACK ───────────────────────────────────────
    echo "\nSTAGE 3B — fresh site; the image was put back first (a file backup), kit as downloaded\n";
    [$siteB, $pdoB] = $fresh('b');
    @mkdir(dirname($siteB . '/' . $avRel), 0777, true);
    file_put_contents($siteB . '/' . $avRel, $png);
    $rB = $import($pdoB, $siteB, $pack(dirname($kitRoot), 'kit-b'));
    $check('the import reports no errors', ($rB['errors'] ?? ['x']) === [], json_encode($rB['errors'] ?? null));
    $check('the image is found in place, not copied', (int)($rB['media']['skin_images']['in_place'] ?? -1) === 1
        && (int)($rB['media']['skin_images']['restored'] ?? -1) === 0, json_encode($rB['media']['skin_images'] ?? null));
    $check('its bytes are untouched', hash_file('sha256', $siteB . '/' . $avRel) === $avSum);
    $check('THE ENGINE CALLS IT COMPLETE', ($rB['complete'] ?? null) === true, json_encode($rB['remaining'] ?? null));

    // ── C. THE IMAGE LEFT OUT ───────────────────────────────────────────────
    echo "\nSTAGE 3C — fresh site; the kit does not have the image\n";
    [$siteC, $pdoC] = $fresh('c');
    $rC = $import($pdoC, $siteC, $pack($flatKit('kit-c', []), 'kit-c'));
    $check('it is counted missing', (int)($rC['media']['skin_images']['missing'] ?? -1) === 1,
        json_encode($rC['media']['skin_images'] ?? null));
    $check('it is not invented on disk', !is_file($siteC . '/' . $avRel));
    $check('THE ENGINE DOES NOT CALL IT COMPLETE', ($rC['complete'] ?? null) === false, json_encode($rC['remaining'] ?? null));

    // ── D. NOT AN IMAGE ─────────────────────────────────────────────────────
    echo "\nSTAGE 3D — fresh site; the file beside the manifest under the image's name is not an image\n";
    [$siteD, $pdoD] = $fresh('d');
    $rD = $import($pdoD, $siteD, $pack($flatKit('kit-d', [basename($avRel) => "<?php echo 'not an image';\n"]), 'kit-d'));
    $check('it is refused, and the refusal is reported', (int)($rD['media']['skin_images']['refused'] ?? -1) === 1
        && count(array_filter((array)($rD['errors'] ?? []), static fn ($e) => str_contains((string)$e, 'Refused skin image'))) === 1,
        json_encode([$rD['media']['skin_images'] ?? null, $rD['errors'] ?? null]));
    $check('it is not copied onto the site', !is_file($siteD . '/' . $avRel));
    $check('THE ENGINE DOES NOT CALL IT COMPLETE', ($rD['complete'] ?? null) === false, json_encode($rD['remaining'] ?? null));
} catch (Throwable $e) {
    $check('fixture ran: ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) { for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); } proc_terminate($db); proc_close($db); }
    foreach ($exported as $f) @unlink($f);
    $rmtree($work);
}

echo $fails ? "FAILED: " . count($fails) . " of {$checks}\n" : "PASS: kit import restores skin images on MariaDB ({$checks} checks)\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
