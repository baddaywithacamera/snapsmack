<?php
declare(strict_types=1);

/**
 * SS-1880 regression: rotated long-form covers must always have a t_ square
 * thumbnail — both when written (regardless of $gallery) and via the one-off
 * repair for pre-existing rotated covers on disk.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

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
$ok(str_contains($bfSrc, 'img_uploads/longform-rotations'),
    'backfill-thumbs.php includes img_uploads/longform-rotations scan');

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

    try {
        $variant = snapsmack_write_longform_rotation($pdo, $root, 1, false, 270);
        $ok($variant === "img_uploads/longform-rotations/r270/{$srcRel}", 'non-gallery rotation returns rotated path');
        $sqRel = dirname($variant) . '/thumbs/t_' . basename($variant);
        $ok(is_file($root . '/' . $sqRel), 'non-gallery rotation creates t_ square thumbnail');

        @unlink($root . '/' . $sqRel);
        $repaired = snapsmack_repair_longform_rotation_squares($root);
        $ok($repaired >= 1 && is_file($root . '/' . $sqRel),
            'snapsmack_repair_longform_rotation_squares() repairs missing t_ square on disk');
        $rendition = snapsmack_longform_cover_rendition('[img:g7|r270]', 7, $srcRel, $root);
        $ok(is_array($rendition) && ($rendition['img_thumb_square'] ?? '') === $sqRel,
            'snapsmack_longform_cover_rendition() returns repaired t_ square');
    } finally {
        $rotBase = $root . "/img_uploads/longform-rotations/r270/img_uploads/{$tag}";
        @unlink($rotBase . '/thumbs/t_cover.jpg');
        @unlink($rotBase . '/thumbs/a_cover.jpg');
        @rmdir($rotBase . '/thumbs');
        @unlink($rotBase . '/cover.jpg');
        @rmdir($rotBase);
        @unlink($srcAbs);
        @rmdir(dirname($srcAbs));
    }
}

if ($fail > 0) { exit(1); }
echo "ALL PASS\n";
// ===== SNAPSMACK EOF =====
