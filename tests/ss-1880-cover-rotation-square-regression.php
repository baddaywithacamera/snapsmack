<?php
declare(strict_types=1);

/**
 * SS-1880 regression: rotated long-form covers must always have a t_ square
 * thumbnail — both when written (regardless of $gallery) and when repaired
 * through backfill-thumbs.php -> snapsmack_repair_longform_rotation_squares().
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

// GD is not loaded by default on every machine. This used to skip every check
// that turns a photograph and still say ALL PASS (SS-2017). Load it and run
// again; if it is still missing, that is a failure below, never a skip.
if (!extension_loaded('gd') && getenv('SS1880_WITH_GD') === false) {
    putenv('SS1880_WITH_GD=1');
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension=gd ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

$root = dirname(__DIR__);
require_once $root . '/core/longform-image-rotation.php';

$fail = 0;
$ok = static function (bool $cond, string $msg) use (&$fail): void {
    echo ($cond ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$cond) { $fail++; }
};

$rotSrc = (string)file_get_contents($root . '/core/longform-image-rotation.php');
$ok(!str_contains($rotSrc, '$gallery && !$fresh($square)'),
    'snapsmack_write_longform_rotation() generates t_ square regardless of $gallery');
$ok(str_contains($rotSrc, 'function snapsmack_repair_longform_rotation_squares('),
    'snapsmack_repair_longform_rotation_squares() exists for pre-existing rotated covers');

$bfSrc = (string)file_get_contents($root . '/backfill-thumbs.php');
$ok(str_contains($bfSrc, 'snapsmack_repair_longform_rotation_squares(__DIR__)'),
    'backfill-thumbs.php routes longform-rotations repair through snapsmack_repair_longform_rotation_squares()');

$ok(function_exists('imagecreatetruecolor'), 'GD is loaded, so a photograph can really be turned');
if (function_exists('imagecreatetruecolor')) {
    $tag = 'ss1880_test_' . bin2hex(random_bytes(4));
    $srcRel = "img_uploads/{$tag}/cover.jpg";
    $srcAbs = $root . '/' . $srcRel;
    @mkdir(dirname($srcAbs), 0755, true);

    $im = imagecreatetruecolor(800, 600);
    imagefilledrectangle($im, 0, 0, 799, 599, imagecolorallocate($im, 40, 120, 80));
    imagejpeg($im, $srcAbs, 85);
    unset($im);

    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT)');
    $pdo->exec('CREATE TABLE snap_assets (id INTEGER PRIMARY KEY, asset_path TEXT)');
    $pdo->prepare('INSERT INTO snap_assets (id, asset_path) VALUES (1, ?)')->execute([$srcRel]);

    // 1. Non-gallery ($gallery = false) rotation creates t_ square
    $variant = snapsmack_write_longform_rotation($pdo, $root, 1, false, 270);
    $ok($variant === "img_uploads/longform-rotations/r270/{$srcRel}", 'non-gallery rotation returns rotated path');
    $sqRel = dirname($variant) . '/thumbs/t_' . basename($variant);
    $ok(is_file($root . '/' . $sqRel), 'non-gallery rotation creates t_ square thumbnail');

    // 2. End-to-end execution through backfill-thumbs.php itself in an isolated sandbox
    $sandbox = sys_get_temp_dir() . '/ss1880_bf_' . bin2hex(random_bytes(4));
    @mkdir($sandbox . '/core', 0755, true);
    @mkdir($sandbox . '/img_uploads/longform-rotations/r270/img_uploads/post1', 0755, true);
    copy($root . '/backfill-thumbs.php', $sandbox . '/backfill-thumbs.php');
    foreach (['longform-image-rotation.php', 'image-exif-orientation.php', 'image-admit.php', 'image-limits.php', 'image-icc.php', 'thumb-generator.php', 'shortcode-vocabulary.php'] as $coreFile) {
        copy($root . '/core/' . $coreFile, $sandbox . '/core/' . $coreFile);
    }
    file_put_contents($sandbox . '/core/auth-smack.php', "<?php\n"
        . "\$_SESSION = ['user_id' => 1];\n"
        . "\$pdo = new PDO('sqlite::memory:');\n"
        . "\$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT)');\n");
    copy($srcAbs, $sandbox . '/img_uploads/longform-rotations/r270/img_uploads/post1/cover.jpg');

    $prevCwd = getcwd();
    chdir($sandbox);
    $cmd = escapeshellarg(PHP_BINARY) . ' -d extension=gd ' . escapeshellarg($sandbox . '/backfill-thumbs.php');
    $bfOut = [];
    $bfRc = 0;
    exec($cmd, $bfOut, $bfRc);
    if ($prevCwd !== false) { chdir($prevCwd); }
    $bfText = implode("\n", $bfOut);
    $sbSquare = $sandbox . '/img_uploads/longform-rotations/r270/img_uploads/post1/thumbs/t_cover.jpg';
    $ok($bfRc === 0 && str_contains($bfText, 'REPAIRED:') && is_file($sbSquare),
        'backfill-thumbs.php itself repairs missing rotated t_ square on disk');

    // 3. End-to-end execution through smack-maintenance.php (action=regen_thumbs in batched mode)
    @unlink($sbSquare);
    @unlink($sandbox . '/img_uploads/longform-rotations/r270/img_uploads/post1/thumbs/a_cover.jpg');
    copy($root . '/smack-maintenance.php', $sandbox . '/smack-maintenance.php');
    copy($root . '/core/fediverse-derivative-metadata.php', $sandbox . '/core/fediverse-derivative-metadata.php');
    file_put_contents($sandbox . '/core/auth-smack.php', "<?php\n"
        . "\$_SESSION = ['user_id' => 1, 'csrf_token' => 't'];\n"
        . "function smack_require_admin() {}\n"
        . "function csrf_field() {}\n"
        . "function csrf_verify() { return true; }\n"
        . "function snapsmack_flash() {}\n"
        . "\$pdo = new PDO('sqlite::memory:');\n"
        . "\$pdo->exec('CREATE TABLE snap_images (id INTEGER PRIMARY KEY, img_file TEXT, img_thumb_square TEXT, img_thumb_aspect TEXT, sort_order INTEGER)');\n"
        . "\$pdo->exec('CREATE TABLE snap_post_images (post_id INTEGER, image_id INTEGER, img_focus_x INTEGER, img_focus_y INTEGER, img_zoom INTEGER, img_size_pct INTEGER, img_border_px INTEGER, img_border_color TEXT, img_bg_color TEXT)');\n"
        . "\$pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');\n");
    file_put_contents($sandbox . '/core/constants.php', "<?php\n"
        . "define('SNAPSMACK_THUMB_SQUARE', 400);\n"
        . "define('SNAPSMACK_THUMB_ASPECT_LONG', 900);\n");
    file_put_contents($sandbox . '/core/admin-header.php', "<?php\n");
    file_put_contents($sandbox . '/core/sidebar.php', "<?php\n");
    file_put_contents($sandbox . '/core/admin-footer.php', "<?php\n");
    file_put_contents($sandbox . '/core/db.php', "<?php\n");
    $maintRunner = $sandbox . '/run_maint.php';
    file_put_contents($maintRunner, "<?php\n"
        . "\$_SERVER['REQUEST_METHOD'] = 'POST';\n"
        . "\$_POST = ['action' => 'regen_thumbs', 'batch_offset' => '0', 'csrf_token' => 't'];\n"
        . "require __DIR__ . '/smack-maintenance.php';\n");
    $mOut = [];
    $mRc = 0;
    chdir($sandbox);
    exec(escapeshellarg(PHP_BINARY) . ' -d extension=gd ' . escapeshellarg($maintRunner), $mOut, $mRc);
    if ($prevCwd !== false) { chdir($prevCwd); }
    $mText = implode("\n", $mOut);
    $ok($mRc === 0 && str_contains($mText, 'Repaired 1 rotated long-form square(s)') && is_file($sbSquare),
        'smack-maintenance.php action=regen_thumbs repairs missing rotated t_ square in batched mode');

    $rendition = snapsmack_longform_cover_rendition('[img:g7|r270]', 7, $srcRel, $root);
    $ok(is_array($rendition) && ($rendition['img_thumb_square'] ?? '') === $sqRel,
        'snapsmack_longform_cover_rendition() returns t_ square');
    $grey = '{{image:g7|full|center|r270}}';
    $ok($rendition !== null && snapsmack_longform_cover_rendition($grey, 7, $srcRel, $root) === $rendition,
        'a Greycode-only placement returns the same cover path, rotated dimensions and thumbnails');
    $ok(snapsmack_longform_cover_rendition('<code>' . $grey . '</code>', 7, $srcRel, $root) === null,
        'a literal Greycode does not rotate the cover');
    $ok(snapsmack_longform_cover_rendition($grey . ' [img:g7]', 7, $srcRel, $root) === null,
        'mixed vocabulary preserves the existing rule for conflicting cover placements');

    // Cleanup
    $rotBase = $root . "/img_uploads/longform-rotations/r270/img_uploads/{$tag}";
    @unlink($rotBase . '/thumbs/t_cover.jpg');
    @unlink($rotBase . '/thumbs/a_cover.jpg');
    @rmdir($rotBase . '/thumbs');
    @unlink($rotBase . '/cover.jpg');
    @rmdir($rotBase);
    @unlink($srcAbs);
    @rmdir(dirname($srcAbs));
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sandbox, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($sandbox);
}

if ($fail > 0) { exit(1); }
echo "ALL PASS\n";
// ===== SNAPSMACK EOF =====
