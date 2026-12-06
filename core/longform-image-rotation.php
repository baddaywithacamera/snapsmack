<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

require_once __DIR__ . '/image-exif-orientation.php';
require_once __DIR__ . '/image-admit.php';
require_once __DIR__ . '/thumb-generator.php';

/** A block rotation is a separate public derivative, never a new Gallery record. */
function snapsmack_longform_rotated_path(string $source, int $angle): string
{
    $source = ltrim(str_replace('\\', '/', $source), '/');
    if (!in_array($angle, [90, 180, 270], true)
        || !preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(?:jpe?g|png|webp)$~iD', $source)) return '';
    return 'img_uploads/longform-rotations/r' . $angle . '/' . $source;
}

function snapsmack_write_longform_rotation(PDO $pdo, string $root, int $id, bool $gallery, int $angle): string
{
    $sourceStmt = $pdo->prepare($gallery
        ? 'SELECT img_file FROM snap_images WHERE id = ?'
        : 'SELECT asset_path FROM snap_assets WHERE id = ?');
    $sourceStmt->execute([$id]);
    $source = (string)$sourceStmt->fetchColumn();
    if ($source === '' && !$gallery) {
        $sourceStmt = $pdo->prepare('SELECT img_file FROM snap_images WHERE id = ?');
        $sourceStmt->execute([$id]);
        $source = (string)$sourceStmt->fetchColumn();
    }
    $variant = snapsmack_longform_rotated_path($source, $angle);
    $rootPath = realpath($root);
    $sourcePath = realpath($root . '/' . ltrim($source, '/'));
    if ($variant === '' || $rootPath === false || $sourcePath === false
        || !str_starts_with($sourcePath, $rootPath . DIRECTORY_SEPARATOR)
        || !is_file($sourcePath) || !snapsmack_image_pixels_ok($sourcePath)) return '';

    $display = $rootPath . '/' . $variant;
    $preview = dirname($display) . '/thumbs/a_' . basename($display);
    $sourceTime = filemtime($sourcePath);
    $fresh = static fn(string $file): bool => is_file($file) && filemtime($file) >= $sourceTime;
    if ($fresh($display) && $fresh($preview)) return $variant;

    $type = (@getimagesize($sourcePath)[2] ?? null);
    // Use the actual header and require it to match the extension written into
    // the public URL. SVG and animated media do not pass this raster-only path.
    $ext = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
    $format = match ($type) {
        IMAGETYPE_JPEG => in_array($ext, ['jpg', 'jpeg'], true) ? 'jpeg' : '',
        IMAGETYPE_PNG => $ext === 'png' ? 'png' : '',
        IMAGETYPE_WEBP => $ext === 'webp' ? 'webp' : '',
        default => '',
    };
    $decode = 'imagecreatefrom' . $format;
    if ($format === '' || !function_exists($decode)) return '';
    $image = @$decode($sourcePath);
    if ($image === false) return '';
    if ($format === 'jpeg') snapsmack_apply_jpeg_orientation($image, $sourcePath);
    $alpha = $format === 'png' || $format === 'webp';
    $background = $alpha ? imagecolorallocatealpha($image, 0, 0, 0, 127) : 0;
    $rotated = imagerotate($image, -$angle, $background);
    if ($rotated === false) return '';
    if ($alpha) {
        imagealphablending($rotated, false);
        imagesavealpha($rotated, true);
    }

    $width = imagesx($rotated);
    $height = imagesy($rotated);
    [$previewWidth, $previewHeight] = snap_medium_thumb_box($width, $height, SNAPSMACK_THUMB_ASPECT_LONG);
    $small = imagecreatetruecolor($previewWidth, $previewHeight);
    if ($alpha) {
        imagealphablending($small, false);
        imagesavealpha($small, true);
    }
    imagecopyresampled($small, $rotated, 0, 0, 0, 0, $previewWidth, $previewHeight, $width, $height);

    $previewDir = dirname($preview);
    if (!is_dir($previewDir) && !@mkdir($previewDir, 0755, true) && !is_dir($previewDir)) return '';
    $realPreviewDir = realpath($previewDir);
    $realDisplayDir = realpath(dirname($display));
    if ($realPreviewDir === false || $realDisplayDir === false
        || !str_starts_with($realPreviewDir, $rootPath . DIRECTORY_SEPARATOR)
        || !str_starts_with($realDisplayDir, $rootPath . DIRECTORY_SEPARATOR)) return '';

    $encode = 'image' . $format;
    $quality = $format === 'png' ? 8 : 90;
    // Publish the full derivative last. The parser will not use a preview
    // orphaned by an interrupted write; a retry will complete the pair.
    foreach ([[$small, $preview], [$rotated, $display]] as [$rendition, $destination]) {
        if ($fresh($destination)) continue;
        $temp = tempnam(dirname($destination), '.rotation-');
        if ($temp === false) return '';
        try {
            if (!$encode($rendition, $temp, $quality) || !chmod($temp, 0644)
                || (!@rename($temp, $destination) && !$fresh($destination))) return '';
        } finally {
            if (is_file($temp)) @unlink($temp);
        }
    }
    return $variant;
}
// ===== SNAPSMACK EOF =====
