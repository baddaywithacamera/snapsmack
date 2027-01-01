<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

$extensions = array_filter(['pdo_mysql', 'gd'], static fn(string $extension): bool => !extension_loaded($extension));
if ($extensions && !getenv('SNAPSMACK_SS1239_REEXEC')) {
    putenv('SNAPSMACK_SS1239_REEXEC=1');
    $flags = array_map(static fn(string $extension): string => '-d extension=' . $extension, $extensions);
    passthru(escapeshellarg(PHP_BINARY) . ' ' . implode(' ', $flags) . ' ' . escapeshellarg(__FILE__), $status);
    exit($status);
}
if ($extensions) throw new RuntimeException('GD and PDO MySQL are required.');

require_once __DIR__ . '/../core/fediverse.php';
require_once __DIR__ . '/../core/thumb-generator.php';
require_once __DIR__ . '/../core/blurhash.php';
require_once __DIR__ . '/../core/schema-sync.php';

function variant_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}

function variant_image(string $path, int $width, int $height, array $rgb, int $padTo = 0): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
    imagejpeg($image, $path, 92);
    clearstatcache(true, $path);
    if ($padTo > filesize($path)) file_put_contents($path, str_repeat("\0", $padTo - filesize($path)), FILE_APPEND);
    $encoded = imagecreatefromjpeg($path);
    $sample = imagecreatetruecolor(32, 32);
    imagecopyresampled($sample, $encoded, 0, 0, 0, 0, 32, 32, $width, $height);
    return snapsmack_blurhash_encode($sample);
}

$bin = rtrim((string)getenv('SNAPSMACK_MARIADB_BIN'), '/\\');
$suffix = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
$installer = $bin . '/mariadb-install-db' . $suffix;
$daemon = $bin . '/mariadbd' . $suffix;
$client = $bin . '/mariadb' . $suffix;
if ($bin === '' || !is_file($installer) || !is_file($daemon) || !is_file($client)) {
    throw new RuntimeException('Set SNAPSMACK_MARIADB_BIN to the local fixture binaries.');
}

$root = dirname(__DIR__);
$id = bin2hex(random_bytes(7));
$tempRoot = realpath(sys_get_temp_dir());
$tmp = $tempRoot . DIRECTORY_SEPARATOR . "ss1239-{$id}";
$relative = ".ss1239-{$id}";
$media = "$root/$relative";
$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
$process = null;
try {
    mkdir($tmp);
    mkdir("$media/thumbs", 0777, true);
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $password = bin2hex(random_bytes(16));
    $io = [['file', $null, 'r'], ['file', "$tmp/db.log", 'a'], ['file', "$tmp/db.log", 'a']];
    $init = proc_open([$installer, "--datadir=$tmp/data", "--port=$port", "--password=$password", '--silent'], $io, $pipes);
    if (!is_resource($init) || proc_close($init) !== 0) throw new RuntimeException('Could not initialize MariaDB fixture.');
    $process = proc_open([$daemon, "--defaults-file=$tmp/data/my.ini", '--bind-address=127.0.0.1', "--port=$port"], $io, $pipes);
    $pdo = null;
    for ($attempt = 0; $attempt < 100 && $pdo === null; $attempt++) {
        try {
            $pdo = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", 'root', $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        } catch (PDOException $e) {
            usleep(150000);
        }
    }
    if ($pdo === null) throw new RuntimeException('MariaDB fixture did not start.');
    $pdo->exec('CREATE DATABASE ss1239 CHARACTER SET utf8mb4');
    $schema = proc_open([$client, '-h127.0.0.1', "-P$port", '-uroot', '--batch', 'ss1239'],
        [['file', "$root/database/schema/snapsmack_canonical.sql", 'r'], $io[1], $io[2]], $pipes,
        null, ['MYSQL_PWD' => $password] + getenv());
    if (!is_resource($schema) || proc_close($schema) !== 0) throw new RuntimeException('Canonical schema did not load.');
    $pdo->exec('USE ss1239');

    $raw = "$relative/fixture.jpg";
    $frame = snapsmack_fedi_derivative_path($raw, 'frame');
    $bake = snapsmack_fedi_derivative_path($raw, 'bake');
    $rawHash = variant_image("$root/$raw", 320, 180, [225, 20, 20]);
    $frameHash = variant_image("$root/$frame", 380, 240, [25, 220, 25], 5000);
    $insert = $pdo->prepare("INSERT INTO snap_images (img_title,img_slug,img_file,img_date,img_status,img_width,img_height,blurhash)
        VALUES ('Fixture','fixture',?,NOW(),'published',320,180,?)");
    $insert->execute([$raw, $rawHash]);
    $imageId = (int)$pdo->lastInsertId();
    $image = sv_image_row($pdo, $imageId) + ['img_focus_x' => 75, 'img_focus_y' => 30];
    $settings = ['site_url' => 'https://fixture.invalid/'];

    // Simulate an older install with a pre-existing image and no cache table.
    $pdo->exec('DROP TABLE snap_ap_derivative_metadata');
    $attachment = sv_image_attachment($image, $settings, '', true, $pdo);
    variant_check($attachment['url'] === 'https://fixture.invalid/' . $frame && !isset($attachment['blurhash']),
        'an install without the cache table can serve a frame without inheriting the original BlurHash');
    $firstSync = snap_schema_sync($pdo);
    $secondSync = snap_schema_sync($pdo);
    variant_check($firstSync['errors'] === [] && $secondSync['errors'] === []
        && (int)$pdo->query('SELECT COUNT(*) FROM snap_ap_derivative_metadata')->fetchColumn() === 0,
        'normal schema sync creates the empty cache and can safely run twice');
    variant_check(snapsmack_prepare_fedi_derivative($pdo, $imageId, 'frame', $root, $frame), 'legacy frame metadata prepares from encoded pixels');
    $attachment = sv_image_attachment($image, $settings, '', true, $pdo);
    variant_check($attachment['blurhash'] === $frameHash && $attachment['width'] === 380 && $attachment['height'] === 240
        && !isset($attachment['focalPoint']), 'frame emits verified hash and dimensions without the raw crop focus');

    $mtime = filemtime("$root/$frame");
    $originalSize = filesize("$root/$frame");
    $replacementHash = variant_image("$root/$frame", 380, 240, [20, 30, 220], 5000);
    touch("$root/$frame", $mtime);
    clearstatcache(true, "$root/$frame");
    variant_check($frameHash !== $replacementHash && filesize("$root/$frame") === $originalSize
        && filemtime("$root/$frame") === $mtime && !isset(sv_image_attachment($image, $settings, '', true, $pdo)['blurhash']),
        'replacing the frame invalidates metadata even with the same size and timestamp');
    variant_check(snapsmack_prepare_fedi_derivative($pdo, $imageId, 'frame', $root, $frame), 'maintenance can retry a replaced derivative');

    $generated = snapsmack_generate_fedi_bake($raw, $root, ['size_pct' => 70, 'bg_color' => '#18446d'], metadataPdo: $pdo, imageId: $imageId);
    variant_check($generated === $bake, 'ordinary generation prepares the canonical square bake');
    $baked = sv_image_attachment($image, $settings, '', true, $pdo);
    variant_check($baked['url'] === 'https://fixture.invalid/' . $bake && $baked['width'] === 1080 && $baked['height'] === 1080
        && $baked['blurhash'] !== $rawHash && $baked['blurhash'] !== $replacementHash, 'preferred bake carries its own hash and dimensions');

    $single = sv_note_for_image($pdo, $image, $settings);
    variant_check($single['attachment'][0]['blurhash'] === $baked['blurhash'], 'single image Note uses the prepared bake metadata');
    $pdo->exec("INSERT INTO snap_posts (title,slug,post_type,status,created_at) VALUES ('Fixture','fixture-post','carousel','published',NOW())");
    $postId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO snap_post_images (post_id,image_id,sort_position,is_cover) VALUES (?,?,0,1)')->execute([$postId, $imageId]);
    $post = sv_post_row($pdo, $postId);
    $grouped = sv_note_for_post($pdo, $post, $settings);
    variant_check($grouped['attachment'][0]['blurhash'] === $baked['blurhash'], 'grouped Note uses the prepared bake metadata');
    $longform = sv_note_for_longform($pdo, array_replace($post, ['featured_image_id' => $imageId]), $settings);
    variant_check($longform['attachment'][0]['blurhash'] === $baked['blurhash'], 'longform Note uses the prepared bake metadata');
    $grey_longform = sv_note_for_longform($pdo, array_replace($post, [
        'featured_image_id' => null,
        'content' => '{{image:g' . $imageId . '}}',
    ]), $settings);
    variant_check($grey_longform['attachment'] === $longform['attachment'], 'a Greycode alone supplies the same longform Note attachment');

    $saved = $pdo->prepare('SELECT attachments_json FROM snap_ap_timeline WHERE object_id = ?');
    foreach ([$single, $grouped, $longform] as $note) {
        $decoded = json_decode(json_encode($note, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        variant_check(sv_ingest_timeline($pdo, $decoded, $decoded['attributedTo']) === null, 'local SnapSmack receiver accepts the serialized Note');
        $saved->execute([$decoded['id']]);
        $received = json_decode($saved->fetchColumn(), true, flags: JSON_THROW_ON_ERROR)[0];
        variant_check($received['blurhash'] === $baked['blurhash'] && $received['width'] === 1080 && $received['height'] === 1080,
            'local SnapSmack receiver retains the derivative metadata');
    }

    unlink("$root/$bake");
    variant_check(sv_image_attachment($image, $settings, '', true, $pdo)['blurhash'] === $replacementHash,
        'deleted bake falls back to the verified legacy frame');
    unlink("$root/$frame");
    $original = sv_image_attachment($image, $settings, '', true, $pdo);
    variant_check($original['blurhash'] === $rawHash && $original['width'] === 320 && $original['focalPoint'] === [0.5, 0.4],
        'deleted frame falls back to the original with its own dimensions and focus');

    $pdo->prepare('DELETE FROM snap_images WHERE id = ?')->execute([$imageId]);
    variant_check((int)$pdo->query('SELECT COUNT(*) FROM snap_ap_derivative_metadata')->fetchColumn() === 0,
        'deleting the image also deletes both cache rows');
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    foreach ([$tmp, $media] as $fixture) {
        $resolved = realpath($fixture);
        if ($resolved === false || !str_ends_with($resolved, $id)
            || (!str_starts_with($resolved, $root . DIRECTORY_SEPARATOR) && !str_starts_with($resolved, $tempRoot . DIRECTORY_SEPARATOR))) continue;
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($resolved);
    }
}
// ===== SNAPSMACK EOF =====
