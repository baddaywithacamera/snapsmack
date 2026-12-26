<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/** The archive and delivery paths use the same names as the bake generator. */
function snapsmack_fedi_derivative_path(string $source, string $variant): string
{
    $source = ltrim(str_replace('\\', '/', $source), '/');
    if ($source === '') return '';

    $name = $variant === 'bake'
        ? 'p_' . pathinfo($source, PATHINFO_FILENAME) . '.jpg'
        : 'f_' . basename($source);
    return dirname($source) . '/thumbs/' . $name;
}

function snapsmack_fedi_derivative_file(string $root, string $relative): ?string
{
    $resolvedRoot = realpath($root);
    $file = realpath(rtrim($root, '/\\') . '/' . $relative);
    if ($resolvedRoot === false || $file === false || !is_file($file)) return null;
    return str_starts_with($file, $resolvedRoot . DIRECTORY_SEPARATOR) ? $file : null;
}

/** Read optional metadata if it still describes the exact file being served. */
function snapsmack_fedi_derivative_metadata(PDO $pdo, int $imageId, string $variant, string $root, string $relative): array
{
    try {
        $query = $pdo->prepare('SELECT file_digest, blurhash, width, height FROM snap_ap_derivative_metadata
                                WHERE image_id = ? AND variant = ? AND relative_path = ?');
        $query->execute([$imageId, $variant, $relative]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return []; // The cache may be absent on an older schema.
    }
    if ($row === false) return [];

    $file = snapsmack_fedi_derivative_file($root, $relative);
    if ($file === null || @hash_file('sha256', $file) !== $row['file_digest']) return [];
    return ['blurhash' => $row['blurhash'], 'width' => (int)$row['width'], 'height' => (int)$row['height']];
}

/** Prepare the cache from saved pixels, only during generation or maintenance. */
function snapsmack_prepare_fedi_derivative(PDO $pdo, int $imageId, string $variant, string $root, string $relative): bool
{
    require_once __DIR__ . '/image-admit.php';
    require_once __DIR__ . '/blurhash.php';

    $file = snapsmack_fedi_derivative_file($root, $relative);
    if ($file === null || !function_exists('imagecreatetruecolor') || !snapsmack_image_pixels_ok($file)) return false;
    $digest = @hash_file('sha256', $file);
    if ($digest === false) return false;

    $info = @getimagesize($file);
    $decoder = match ($info[2] ?? null) {
        IMAGETYPE_JPEG => 'imagecreatefromjpeg',
        IMAGETYPE_PNG => 'imagecreatefrompng',
        IMAGETYPE_GIF => 'imagecreatefromgif',
        IMAGETYPE_WEBP => 'imagecreatefromwebp',
        default => '',
    };
    if ($decoder === '' || !function_exists($decoder)) return false;
    $source = @$decoder($file);
    if ($source === false) return false;

    $width = imagesx($source);
    $height = imagesy($source);
    $sample = imagecreatetruecolor(32, 32);
    if ($sample === false || !imagecopyresampled($sample, $source, 0, 0, 0, 0, 32, 32, $width, $height)) return false;
    $blurhash = snapsmack_blurhash_encode($sample);
    if ($blurhash === '' || @hash_file('sha256', $file) !== $digest) return false;

    try {
        return $pdo->prepare('INSERT INTO snap_ap_derivative_metadata
            (image_id, variant, relative_path, file_digest, blurhash, width, height)
            VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE
            relative_path = VALUES(relative_path), file_digest = VALUES(file_digest),
            blurhash = VALUES(blurhash), width = VALUES(width), height = VALUES(height)')
            ->execute([$imageId, $variant, $relative, $digest, $blurhash, $width, $height]);
    } catch (PDOException $e) {
        return false;
    }
}
// ===== SNAPSMACK EOF =====
