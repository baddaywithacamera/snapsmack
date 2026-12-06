<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** Apply the JPEG orientation to a decoded image. Returns true when pixels changed. */
function snapsmack_apply_jpeg_orientation(GdImage &$image, string $source): bool
{
    if (!function_exists('exif_read_data')) return false;
    $exif = @exif_read_data($source, 'IFD0');
    $orientation = (int)($exif['Orientation'] ?? $exif['orientation'] ?? 1);
    $angles = [3 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90];
    $candidate = $image;
    if (isset($angles[$orientation])) {
        $candidate = imagerotate($image, $angles[$orientation], 0);
        if ($candidate === false) return false;
    }
    $flip = match ($orientation) {
        2, 5, 7 => IMG_FLIP_HORIZONTAL,
        4 => IMG_FLIP_VERTICAL,
        default => null,
    };
    if ($flip !== null && !imageflip($candidate, $flip)) return false;
    $changed = $candidate !== $image || $flip !== null;
    $image = $candidate;
    return $changed;
}

/** Reset the inline IFD0 Orientation after baking it; leave all other APP1 bytes intact. */
function snapsmack_clear_baked_exif_orientation(string $segment): ?string
{
    if (strlen($segment) < 20 || substr($segment, 0, 2) !== "\xFF\xE1"
        || substr($segment, 4, 6) !== "Exif\x00\x00") return null;
    $tiff = substr($segment, 10);
    $order = substr($tiff, 0, 2);
    if ($order !== 'II' && $order !== 'MM') return null;
    $short = $order === 'II' ? 'v' : 'n';
    $long = $order === 'II' ? 'V' : 'N';
    if (unpack($short, $tiff, 2)[1] !== 42) return null;
    $offset = unpack($long, $tiff, 4)[1];
    if ($offset < 8 || $offset > strlen($tiff) - 2) return null;
    $count = unpack($short, $tiff, $offset)[1];
    if ($count > intdiv(strlen($tiff) - $offset - 2, 12)) return null;
    for ($i = 0; $i < $count; $i++) {
        $entry = $offset + 2 + 12 * $i;
        if (unpack($short, $tiff, $entry)[1] !== 0x0112) continue;
        if (unpack($short, $tiff, $entry + 2)[1] !== 3
            || unpack($long, $tiff, $entry + 4)[1] !== 1) return null;
        return substr_replace($segment, pack($short, 1), 10 + $entry + 8, 2);
    }
    return null;
}
// ===== SNAPSMACK EOF =====
