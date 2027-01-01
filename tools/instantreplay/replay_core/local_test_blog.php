<?php
declare(strict_types=1);
/**
 * INSTANT REPLAY: a real restore onto a throwaway test blog on this computer.
 *
 * PM rooms 21962-21964: the old providers were sample data and never restored
 * anything. This driver does the real thing, with no new access and nothing on
 * the internet touched:
 *   - starts a private MariaDB from SNAPSMACK_MARIADB_BIN on a free local port,
 *   - makes a SnapSmack test blog from the canonical schema in a temp folder,
 *   - BACKS IT UP with the CMS's own SnapSmackExport::exportRecoveryKit(),
 *   - damages it, then RESTORES it with SnapSmackRecovery::importRecoveryKit(),
 *     the one path that puts a database back (docs/database-restore-ownership.md),
 *   - counts every table and hashes every photo file before and after, and
 *     fetches each photo from the restored blog over HTTP (php -S, 127.0.0.1).
 * Mode "kit" restores a recovery kit the owner downloaded from their own site
 * into a fresh throwaway blog and compares it with the kit's own manifest.
 *
 * PHOTOS. A recovery kit carries the database only; its manifest lists the
 * photo files but does not bundle them (export-engine.php: "SQL DUMP (only file
 * actually bundled)"). The photographs are in the owner's file backup. So, as an
 * owner would, the kit is unpacked and the photos are laid flat beside it, the
 * layout SnapSmackRecovery::restoreImages() reads (--photos=<folder>). In the
 * self-test the "file backup" is a copy of the blog's img_uploads taken at the
 * same moment as the kit.
 * Everything is deleted afterwards. The result is JSON on --out.
 *
 * Usage: php local_test_blog.php --root=<snapsmack> --mode=selftest|kit [--kit=<file>] [--photos=<folder>] [--keep-kit=<file>] [--keep-photos=<folder>] --out=<json>
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$opts = getopt('', ['root:', 'mode:', 'kit::', 'photos::', 'keep-kit::', 'keep-photos::', 'seed-photos::', 'photo-kb::', 'out:']);
$root = rtrim(str_replace('\\', '/', (string)($opts['root'] ?? '')), '/');
$mode = (string)($opts['mode'] ?? 'selftest');
$kitIn = (string)($opts['kit'] ?? '');
$photosIn = (string)($opts['photos'] ?? '');
$keepKit = (string)($opts['keep-kit'] ?? '');   // self-test: also save the backup kit here
$keepPhotos = (string)($opts['keep-photos'] ?? '');   // self-test: and the photo file backup
// Self-test size, for timing a big blog (PM room 21991): photo count and size of each.
$seedPhotos = max(1, min(20000, (int)($opts['seed-photos'] ?? 4)));
$photoKb = max(0, min(20480, (int)($opts['photo-kb'] ?? 0)));
$outFile = (string)($opts['out'] ?? '');
$report = ['mode' => $mode, 'verdict' => 'FAIL', 'checks' => [], 'before' => null, 'after' => null,
           'notes' => [], 'not_checked' => [], 'error' => null, 'restore' => null, 'kit_manifest_stats' => null];
$emit = static function () use (&$report, $outFile): void {
    $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($outFile !== '') file_put_contents($outFile, $json); else echo $json, "\n";
};

// The test blog should behave like a real host: a database driver and the image
// library a restore uses to rebuild thumbnails (GD). Switch them on if this PHP
// has them installed but not loaded.
if (!in_array('mysql', PDO::getAvailableDrivers(), true) || !extension_loaded('gd')) {
    if (getenv('INSTANTREPLAY_EXT_REEXEC') !== '1') {
        putenv('INSTANTREPLAY_EXT_REEXEC=1');
        $args = array_map('escapeshellarg', array_slice($argv, 1));
        $ext = (in_array('mysql', PDO::getAvailableDrivers(), true) ? '' : ' -d extension=pdo_mysql') . (extension_loaded('gd') ? '' : ' -d extension=gd');
        passthru(escapeshellarg(PHP_BINARY) . $ext . ' ' . escapeshellarg(__FILE__) . ' ' . implode(' ', $args), $code);
        exit($code);
    }
    if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
        $report['error'] = 'This PHP has no pdo_mysql, so no test blog can be made.';
        $emit(); exit(2);
    }
    $report['notes'][] = 'This PHP has no GD image library, so the restore cannot rebuild thumbnails here.';
}
if ($root === '' || !is_file($root . '/core/recovery-engine.php')) {
    $report['error'] = 'The SnapSmack folder was not found (--root).'; $emit(); exit(2);
}
if (!in_array($mode, ['selftest', 'kit'], true)) {
    $report['error'] = "Unknown mode {$mode}."; $emit(); exit(2);
}
if ($mode === 'kit' && !is_file($kitIn)) {
    $report['error'] = 'The recovery kit file was not found.'; $emit(); exit(2);
}
$binDir = (string)getenv('SNAPSMACK_MARIADB_BIN');
$exe = static fn(string $n): string => $binDir . DIRECTORY_SEPARATOR . $n . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
if ($binDir === '' || !is_file($exe('mariadbd')) || !is_file($exe('mariadb-install-db'))) {
    $report['error'] = 'No MariaDB for the test blog: set SNAPSMACK_MARIADB_BIN to a MariaDB bin folder.';
    $emit(); exit(2);
}

$check = static function (string $name, string $expected, string $actual) use (&$report): void {
    $report['checks'][] = ['name' => $name, 'expected' => $expected, 'actual' => $actual, 'passed' => $expected === $actual];
};
$rmtree = static function (string $path) use (&$rmtree): void {
    if (!is_dir($path)) { @unlink($path); return; }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $i) {
        $i->isDir() ? @rmdir($i->getPathname()) : @unlink($i->getPathname());
    }
    @rmdir($path);
};
$freePort = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $n = (string)stream_socket_get_name($s, false);
    fclose($s);
    return (int)substr($n, strrpos($n, ':') + 1);
};

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'instantreplay-' . bin2hex(random_bytes(4));
$site = $work . DIRECTORY_SEPARATOR . 'site';
$dataDir = $work . DIRECTORY_SEPARATOR . 'mariadb';
$dbLog = $work . DIRECTORY_SEPARATOR . 'mariadb.log';
@mkdir($site, 0777, true);
$nullIn = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$db = null; $web = null;
$port = $freePort();
$password = bin2hex(random_bytes(16));

// The photo files: small real JPEGs, each different so a mix-up shows in the hash.
$jpeg = static function (int $n): string {
    $base = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k=');
    return $base . "\n<!-- instant replay photo {$n} -->";
};

$counts = static function (PDO $pdo): array {
    $t = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $name) {
        $t[$name] = (int)$pdo->query("SELECT COUNT(*) FROM `{$name}`")->fetchColumn();
    }
    ksort($t);
    return $t;
};
$files = static function (string $dir): array {
    $out = [];
    foreach (['img_uploads', 'media_assets', 'uploads', 'assets/img'] as $sub) {
        $d = $dir . '/' . $sub;
        if (!is_dir($d)) continue;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) $out[$sub . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($d) + 1))] = hash_file('sha256', $f->getPathname());
        }
    }
    ksort($out);
    return $out;
};
// Every entry name in a tar or tar.gz, read from the raw headers. PharData drops
// an entry whose name contains '..' without a word, so its own listing cannot
// show that a kit tried it; the headers can. Handles ustar prefixes and GNU long names.
$tarNames = static function (string $file): array {
    $h = @gzopen($file, 'rb');
    if ($h === false) throw new RuntimeException('The kit could not be read.');
    $names = []; $long = null;
    try {
        while (($hdr = gzread($h, 512)) !== false && strlen($hdr) === 512) {
            if (trim($hdr, "\0") === '') break;
            $name = rtrim(substr($hdr, 0, 100), "\0");
            if (substr($hdr, 257, 5) === 'ustar') {
                $pre = rtrim(substr($hdr, 345, 155), "\0");
                if ($pre !== '') $name = $pre . '/' . $name;
            }
            $size = octdec(trim(substr($hdr, 124, 12), "\0 "));
            $type = $hdr[156];
            $data = $size > 0 ? (string)gzread($h, (int)(ceil($size / 512) * 512)) : '';
            if ($type === 'L') { $long = rtrim(substr($data, 0, $size), "\0"); continue; }
            if ($long !== null) { $name = $long; $long = null; }
            if ($type === 'x' || $type === 'g') continue;   // pax headers, not entries
            // Only plain files and folders. A link (1, 2), device (3, 4), FIFO (6)
            // or anything else could point outside the kit however clean its
            // name is (Muse, room 22031), so it refuses the kit by itself.
            if (!in_array($type, ['0', "\0", '7', '5'], true)) {
                throw new RuntimeException('The kit contains an entry that is not a plain file or folder ('
                    . substr($name, 0, 120) . ', tar type ' . ($type === "\0" ? '0' : $type) . '). Nothing was unpacked.');
            }
            $names[] = $name;
        }
    } finally { gzclose($h); }
    return $names;
};
$badName = static function (string $rel): bool {
    $rel = str_replace('\\', '/', $rel);
    return $rel === '' || str_contains($rel, "\0") || $rel[0] === '/' || (bool)preg_match('#^[A-Za-z]:#', $rel)
        || array_intersect(explode('/', rtrim($rel, '/')), ['..', '.', '']) !== [];
};

$state = static function (PDO $pdo, string $site) use ($counts, $files): array {
    $s = $pdo->query("SELECT setting_key, setting_val FROM snap_settings WHERE setting_key IN ('site_name','active_skin','site_mode')")->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    ksort($s);
    return ['tables' => $counts($pdo), 'files' => $files($site), 'settings' => $s];
};

try {
    exec(escapeshellarg($exe('mariadb-install-db')) . ' --datadir=' . escapeshellarg($dataDir) . ' --port=' . $port
        . ' --password=' . escapeshellarg($password) . ' --silent 2>&1', $out, $code);
    if ($code !== 0) throw new RuntimeException('MariaDB could not be set up: ' . implode(' | ', array_slice($out, -3)));
    $db = proc_open([$exe('mariadbd'), '--defaults-file=' . $dataDir . DIRECTORY_SEPARATOR . 'my.ini', '--bind-address=127.0.0.1', '--port=' . $port],
        [0 => ['file', $nullIn, 'r'], 1 => ['file', $dbLog, 'w'], 2 => ['file', $dbLog, 'a']], $pipes);
    $admin = null;
    for ($i = 0; $i < 100 && $admin === null; $i++) {
        try { $admin = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        catch (Throwable $e) { usleep(150000); }
    }
    if ($admin === null) throw new RuntimeException('MariaDB never answered.');
    $admin->exec('CREATE DATABASE testblog CHARACTER SET utf8mb4');
    $p = proc_open([$exe('mariadb'), '-h', '127.0.0.1', '-P', (string)$port, '-u', 'root', 'testblog'],
        [0 => ['file', $root . '/database/schema/snapsmack_canonical.sql', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $lp, null, array_merge(getenv(), ['MYSQL_PWD' => $password]));
    $msg = stream_get_contents($lp[1]) . stream_get_contents($lp[2]);
    if (proc_close($p) !== 0) throw new RuntimeException('The SnapSmack schema did not load: ' . trim($msg));
    $pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4;dbname=testblog", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    require_once $root . '/core/constants.php';
    require_once $root . '/core/export-engine.php';
    require_once $root . '/core/recovery-engine.php';

    $set = $pdo->prepare('INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)');
    $version = defined('SNAPSMACK_VERSION_SHORT') ? (string)SNAPSMACK_VERSION_SHORT : '';

    if ($mode === 'selftest') {
        // A small real blog: settings, posts, pages, photographs with files, comments.
        foreach (['site_name' => "INSTANT REPLAY test blog \u{2014} caf\u{00e9}", 'site_mode' => 'photoblog',
                  'site_url' => 'http://127.0.0.1/', 'active_skin' => 'new-horizon', 'installed_version' => $version,
                  'site_uuid' => 'instantreplay-' . bin2hex(random_bytes(6))] as $k => $v) $set->execute([$k, $v]);
        $post = $pdo->prepare('INSERT INTO snap_posts (title, slug) VALUES (?, ?)');
        foreach ([['First light', 'first-light'], ["Na\u{00ef}ve \u{201c}quotes\u{201d}", 'naive-quotes'], ['Third post', 'third-post']] as $row) $post->execute($row);
        try {
            $page = $pdo->prepare('INSERT INTO snap_pages (title, slug, content) VALUES (?, ?, ?)');
            foreach ([['About', 'about', 'About this blog.'], ['Contact', 'contact', 'Write to me.']] as $row) $page->execute($row);
        } catch (Throwable $e) { $report['notes'][] = 'Pages could not be seeded: ' . $e->getMessage(); }
        $img = $pdo->prepare('INSERT INTO snap_images (img_title, img_slug, img_date, img_file) VALUES (?, ?, ?, ?)');
        for ($n = 1; $n <= $seedPhotos; $n++) {
            $rel = "img_uploads/2026/12/replay-{$n}.jpg";
            @mkdir(dirname($site . '/' . $rel), 0777, true);
            // Padding after the JPEG's end marker makes a big file without GD; viewers ignore it.
            file_put_contents($site . '/' . $rel, $jpeg($n) . ($photoKb > 0 ? str_repeat("\0", $photoKb * 1024) : ''));
            $img->execute(["Photo {$n}", "photo-{$n}", sprintf('2026-12-%02d 12:00:00', 1 + ($n % 28)), $rel]);
        }
        try {
            $com = $pdo->prepare('INSERT INTO snap_comments (img_id, comment_author, comment_text, is_approved) VALUES (?, ?, ?, 1)');
            $com->execute([1, 'A reader', 'Lovely light.']);
            $com->execute([2, 'Another', "Caf\u{00e9} au lait."]);
        } catch (Throwable $e) { $report['notes'][] = 'Comments could not be seeded: ' . $e->getMessage(); }

        $report['before'] = $state($pdo, $site);

        // BACK UP with the CMS's own export.
        ob_start();
        $kit = (new SnapSmackExport($pdo, $site))->exportRecoveryKit();
        ob_end_clean();
        $report['notes'][] = 'Backup made by SnapSmackExport::exportRecoveryKit(): ' . basename($kit) . ' (' . filesize($kit) . ' bytes)';
        if ($keepKit !== '') copy($kit, $keepKit);
        // The owner's file backup of the photographs, taken at the same moment.
        $photosIn = $work . DIRECTORY_SEPARATOR . 'file-backup';
        @mkdir($photosIn, 0777, true);
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site . '/img_uploads', FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile()) copy($f->getPathname(), $photosIn . DIRECTORY_SEPARATOR . $f->getFilename());
        }

        if ($keepPhotos !== '') {
            @mkdir($keepPhotos, 0777, true);
            foreach (new FilesystemIterator($photosIn, FilesystemIterator::SKIP_DOTS) as $f) copy($f->getPathname(), $keepPhotos . DIRECTORY_SEPARATOR . $f->getFilename());
        }

        // DAMAGE it: the bad day.
        foreach (['snap_comments', 'snap_images', 'snap_posts', 'snap_pages'] as $t) { try { $pdo->exec("DELETE FROM {$t}"); } catch (Throwable $e) {} }
        $set->execute(['site_name', 'damaged']);
        $rmtree($site . '/img_uploads');
        $report['damaged'] = $state($pdo, $site);
        $kitPath = $kit;
    } else {
        // A fresh throwaway blog that the kit can be restored onto.
        $kitPath = $work . DIRECTORY_SEPARATOR . basename($kitIn);
        copy($kitIn, $kitPath);
        $man = null;
        try {
            $ph = new PharData($kitPath);
            foreach (new RecursiveIteratorIterator($ph) as $f) {
                if (basename((string)$f) === 'manifest.json') { $man = json_decode((string)file_get_contents((string)$f->getPathname()), true); break; }
            }
        } catch (Throwable $e) { throw new RuntimeException('The kit could not be opened: ' . $e->getMessage()); }
        if (!is_array($man)) throw new RuntimeException('The kit has no readable manifest.json.');
        $report['kit_manifest_stats'] = $man['stats'] ?? [];
        $kitFiles = is_array($man['files'] ?? null) ? $man['files'] : [];
        foreach (['site_mode' => (string)($man['site_mode'] ?? 'photoblog'), 'installed_version' => $version,
                  'site_uuid' => (string)($man['site_uuid'] ?? ''), 'site_url' => (string)($man['site_url'] ?? '')] as $k => $v) $set->execute([$k, $v]);
        $report['before'] = $state($pdo, $site);
    }

    // Unpack the kit and lay the photos from the file backup flat beside it.
    $unpacked = $work . DIRECTORY_SEPARATOR . 'kit-unpacked';
    @mkdir($unpacked, 0777, true);
    // Unpacked entry by entry, not with extractTo(): every name is checked first
    // (no absolute path, no drive, no '..' or '.' segment, no NUL), and each file
    // is written only inside $unpacked. Any bad name refuses the whole kit before
    // anything of it is written (Muse, room 22014).
    foreach ($tarNames($kitPath) as $raw) {
        if ($badName($raw)) {
            throw new RuntimeException('The kit contains a file whose name points outside the kit ('
                . substr($raw, 0, 120) . '). Nothing was unpacked.');
        }
    }
    $prefix = 'phar://' . str_replace('\\', '/', $kitPath) . '/';
    $entries = [];
    foreach (new RecursiveIteratorIterator(new PharData($kitPath)) as $f) {
        $path = str_replace('\\', '/', $f->getPathname());
        $rel = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
        if ($badName($rel)) {
            throw new RuntimeException('The kit contains a file whose name points outside the kit ('
                . substr($rel !== '' ? $rel : $path, 0, 120) . '). Nothing was unpacked.');
        }
        $entries[$rel] = $f->getPathname();
    }
    foreach ($entries as $rel => $src) {
        $dest = $unpacked . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        @mkdir(dirname($dest), 0777, true);
        file_put_contents($dest, file_get_contents($src));
    }
    $kitRoot = null;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($unpacked, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getFilename() === 'manifest.json') { $kitRoot = dirname($f->getPathname()); break; }
    }
    if ($kitRoot === null) throw new RuntimeException('The kit has no manifest.json.');
    $laid = 0;
    if ($photosIn !== '' && is_dir($photosIn)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($photosIn, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && !file_exists($kitRoot . DIRECTORY_SEPARATOR . $f->getFilename())) { copy($f->getPathname(), $kitRoot . DIRECTORY_SEPARATOR . $f->getFilename()); $laid++; }
        }
    }
    $report['notes'][] = $photosIn === '' ? 'No photo file backup was given, so only the database can come back.'
        : "Photos from the file backup laid beside the kit: {$laid}";
    $kitPath = $kitRoot;

    // RESTORE with the CMS's own import: the one path that puts a database back.
    ob_start();
    $t0 = microtime(true);
    $res = (new SnapSmackRecovery($pdo, $site))->importRecoveryKit($kitPath);
    $report['import_seconds'] = round(microtime(true) - $t0, 2);
    ob_end_clean();
    $report['restore'] = ['refused' => $res['refused'] ?? null, 'sql_imported' => $res['sql_imported'] ?? 0,
        'files_restored' => $res['files_restored'] ?? 0, 'not_bundled' => $res['not_bundled'] ?? 0,
        'missing' => $res['missing'] ?? 0, 'errors' => $res['errors'] ?? [], 'warnings' => $res['warnings'] ?? []];
    $pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4;dbname=testblog", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $report['after'] = $state($pdo, $site);

    $check('The restore was carried out (not refused)', 'false', json_encode($res['refused'] ?? null));
    $check('Restore errors', '0', (string)count($res['errors'] ?? []));
    if ($mode === 'selftest') {
        foreach ($report['before']['tables'] as $t => $n) {
            if (str_starts_with($t, 'snap_')) $check("Rows in {$t}", (string)$n, (string)($report['after']['tables'][$t] ?? 'missing'));
        }
        $check('Settings (site name, skin, mode)', json_encode($report['before']['settings']), json_encode($report['after']['settings']));
        $back = 0; $same = 0;
        foreach ($report['before']['files'] as $rel => $h) {
            if (isset($report['after']['files'][$rel])) $back++;
            if (($report['after']['files'][$rel] ?? '') === $h) $same++;
        }
        $check('Backed-up photo files back on disk', (string)count($report['before']['files']), (string)$back);
        $check('Photo files identical to the backup (sha256)', (string)count($report['before']['files']), (string)$same);
        $extra = array_values(array_diff(array_keys($report['after']['files']), array_keys($report['before']['files'])));
        if ($extra) $report['notes'][] = 'Files the restore added that were not in the backup: ' . implode(', ', $extra);
    } else {
        $st = $report['kit_manifest_stats'] ?? [];
        foreach (['total_images' => 'snap_images', 'total_comments' => 'snap_comments', 'total_pages' => 'snap_pages'] as $k => $t) {
            if (isset($st[$k])) $check("Rows in {$t} (kit says {$k})", (string)(int)$st[$k], (string)($report['after']['tables'][$t] ?? 'missing'));
        }
        // File by file against the kit's own list, not one total against another: a
        // restore rebuilds thumbnails and writes a guard file, so a good one leaves
        // MORE files than the kit lists, and a total can hide a lost photograph.
        // A rebuilt thumbnail differs by nature, so for those only presence counts.
        $listed = 0; $missingFiles = []; $hashed = 0; $changedFiles = [];
        foreach ($kitFiles as $rel => $meta) {
            $rel = (string)$rel;
            if (!preg_match('~^(img_uploads|media_assets|uploads)/~', $rel)) continue;
            $listed++;
            $now = $report['after']['files'][$rel] ?? null;
            if ($now === null) $missingFiles[] = $rel;
            $sum = is_array($meta) ? (string)($meta['checksum'] ?? '') : '';
            if ($sum === '' || preg_match('~/thumbs/[^/]+$~', $rel)) continue;
            $hashed++;
            if ($now !== null && 'sha256:' . $now !== $sum) $changedFiles[] = $rel;
        }
        // Nothing listed is only "nothing lost" when the kit itself counts no such files.
        // An older or incomplete kit would otherwise pass both checks at zero.
        $counted = isset($st['upload_files'], $st['media_files']) ? (int)$st['upload_files'] + (int)$st['media_files'] : null;
        if ($listed === 0 && $counted !== 0) {
            $report['not_checked'][] = 'Photo and media files: this kit has no list of them'
                . ($counted === null ? '' : ", though it says there are {$counted}") . ', so nothing here shows whether they all came back unaltered.';
        } else {
            $check("Photo and media files in the kit's list, back on disk", (string)$listed, (string)($listed - count($missingFiles)));
            $check('Of those, files that differ from the kit (rebuilt thumbnails not counted)', '0', (string)count($changedFiles));
        }
        if ($hashed === 0 && $listed > 0) $report['notes'][] = 'The kit records no checksums, so only the presence of its files was checked.';
        foreach ([['Missing', $missingFiles], ['Different', $changedFiles]] as [$word, $list]) {
            if ($list) $report['notes'][] = $word . ': ' . implode(', ', array_slice($list, 0, 20)) . (count($list) > 20 ? ' and ' . (count($list) - 20) . ' more' : '');
        }
    }

    // Each restored photo served by the restored blog over HTTP.
    $webPort = $freePort();
    $web = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$webPort}", '-t', $site], [0 => ['file', $nullIn, 'r'], 1 => ['file', $nullIn, 'w'], 2 => ['file', $nullIn, 'w']], $wp);
    $rows = $pdo->query('SELECT img_file FROM snap_images ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $served = 0;
    for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', $webPort); if ($c) { fclose($c); break; } usleep(100000); }
    $siteReal = (string)realpath($site);
    foreach ($rows as $rel) {
        // The path comes from the restored database (in kit mode, the owner's kit):
        // only a file that really sits inside the throwaway site is read or fetched.
        $local = realpath($site . '/' . $rel);
        if ($local === false || !str_starts_with($local, $siteReal . DIRECTORY_SEPARATOR) || !is_file($local)) continue;
        $body = @file_get_contents("http://127.0.0.1:{$webPort}/" . ltrim(str_replace('\\', '/', (string)$rel), '/'));
        if ($body !== false && $body !== '' && hash('sha256', $body) === hash_file('sha256', $local)) $served++;
    }
    $check('Photos the restored blog serves over HTTP', (string)count($rows), (string)$served);

    $report['verdict'] = array_reduce($report['checks'], static fn($ok, $c) => $ok && $c['passed'], $report['checks'] !== []) ? 'PASS' : 'FAIL';
    if ($report['verdict'] === 'PASS' && $report['not_checked'] !== []) $report['verdict'] = 'NOT FULLY CHECKED';
    // What a PASS does and does not prove (Muse, room 22014).
    $report['scope'] = 'A PASS proves that this backup restores and comes back complete on a throwaway copy '
        . 'on this computer. It does not prove the kit is safe to open, and the throwaway copy is set up '
        . 'to match the kit, so it does not prove that a site set up differently (another site mode or '
        . 'SnapSmack version) would accept it.';
} catch (Throwable $e) {
    $report['error'] = $e->getMessage();
} finally {
    if (is_resource($web)) { proc_terminate($web); proc_close($web); }
    if (isset($admin) && $admin instanceof PDO) { try { $admin->exec('SHUTDOWN'); } catch (Throwable $e) {} }
    if (is_resource($db)) {
        for ($i = 0; $i < 50; $i++) { $s = proc_get_status($db); if (!$s['running']) break; usleep(100000); }
        $s = proc_get_status($db);
        if ($s['running']) proc_terminate($db);
        proc_close($db);
    }
    $rmtree($work);
    $emit();
}
exit($report['verdict'] === 'PASS' ? 0 : 1);
// ===== SNAPSMACK EOF =====
