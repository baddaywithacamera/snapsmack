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
require_once __DIR__ . '/shortcode-vocabulary.php';

// SS-1314: "none" is a legacy alignment still stored in old posts. It has to
// match, or the whole token is printed to readers as text. core/parser.php and
// assets/js/smack-longform-image-blocks.js both treat it as center.
const SNAPSMACK_LONGFORM_IMAGE_PATTERN = '/\[img:\s*(g)?\s*(\d+)(?:\s*\|\s*(small|wall|full))?(?:\s*\|\s*(left|center|right|none))?(?:\s*\|\s*(\d{1,3})(?:%)?)?(?:\s*\|\s*(decorative))?(?:\s*\|\s*r(90|180|270))?\s*\]/i';

/** A block rotation is a separate public derivative, never a new Gallery record. */
function snapsmack_longform_rotated_path(string $source, int $angle): string
{
    $source = ltrim(str_replace('\\', '/', $source), '/');
    if (!in_array($angle, [90, 180, 270], true)
        || !preg_match('~^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_.-]+\.(?:jpe?g|png|webp)$~iD', $source)) return '';
    return 'img_uploads/longform-rotations/r' . $angle . '/' . $source;
}


/** Resolve the Gallery cover's rotation from its saved placements in this post. */
function snapsmack_longform_cover_rendition(string $content, int $coverId, string $source, string $root): ?array
{
    if ($coverId <= 0 || $source === '') return null;
    $content = snap_normalize_greycodes($content);
    if (stripos($content, '[img:') === false) return null;

    preg_match_all(SNAPSMACK_LONGFORM_IMAGE_PATTERN, $content, $matches, PREG_SET_ORDER);
    $angles = [];
    foreach ($matches as $match) {
        // Only explicit Gallery IDs can refer to the selected cover. A plain ID
        // can resolve to an unrelated Media Library asset with the same ID.
        if ($match[1] === '' || (int)$match[2] !== $coverId || !empty($match[6])) continue;
        $angles[(int)($match[7] ?? 0)] = true;
    }
    // Older posts may deliberately use several different crops of one photo.
    if (count($angles) !== 1 || isset($angles[0])) return null;

    $path = snapsmack_longform_rotated_path($source, array_key_first($angles));
    if ($path === '' || !is_file($root . '/' . $path)) return null;
    $size = @getimagesize($root . '/' . $path);
    if ($size === false) return null;
    $prefix = dirname($path) . '/thumbs/';
    $name = basename($path);
    $aspect = $prefix . 'a_' . $name;
    $square = $prefix . 't_' . $name;
    return [
        'img_file' => $path,
        'img_width' => $size[0],
        'img_height' => $size[1],
        'img_thumb_aspect' => is_file($root . '/' . $aspect) ? $aspect : $path,
        'img_thumb_square' => is_file($root . '/' . $square) ? $square : '',
        'img_orientation' => $size[0] === $size[1] ? 2 : ($size[0] < $size[1] ? 1 : 0),
    ];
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
    $square = dirname($preview) . '/t_' . basename($display);
    if ($fresh($display) && $fresh($preview)) {
        if (!$fresh($square)
            && (snapsmack_generate_thumbs($variant, $rootPath) === false || !$fresh($square))) return '';
        return $variant;
    }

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
    // Free the decoded display buffers before the shared generator decodes it.
    unset($rendition, $image, $small, $rotated);
    if (!$fresh($square)
        && (snapsmack_generate_thumbs($variant, $rootPath) === false || !$fresh($square))) return '';
    return $variant;
}

/**
 * One-off repair for pre-SS-1880 rotated long-form derivatives missing t_ squares.
 */
function snapsmack_repair_longform_rotation_squares(string $root): int
{
    $rootPath = realpath($root);
    if ($rootPath === false) return 0;
    $rotDir = $rootPath . DIRECTORY_SEPARATOR . 'img_uploads' . DIRECTORY_SEPARATOR . 'longform-rotations';
    if (!is_dir($rotDir)) return 0;

    $repaired = 0;
    $rootLen = strlen($rootPath . DIRECTORY_SEPARATOR);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rotDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if (!$file->isFile()) continue;
        $rel = str_replace('\\', '/', substr($file->getPathname(), $rootLen));
        if (str_contains($rel, '/thumbs/') || !preg_match('/\.(jpe?g|png|webp)$/i', $rel)) continue;
        $square = dirname($file->getPathname()) . DIRECTORY_SEPARATOR . 'thumbs' . DIRECTORY_SEPARATOR . 't_' . $file->getFilename();
        if (is_file($square)) continue;
        if (snapsmack_generate_thumbs($rel, $rootPath) !== false && is_file($square)) {
            $repaired++;
        }
    }
    return $repaired;
}
// ===== SNAPSMACK EOF =====
