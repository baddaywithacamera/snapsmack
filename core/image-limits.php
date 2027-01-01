<?php
/**
 * SNAPSMACK - display image limits (SS-1151)
 *
 * Sean, 5 December 2026: "uploads to snapsmack are for display purposes. if it
 * is not a high res download then 4000 pixels on the long side." The hard
 * ceiling is 4000×4000 = 16 megapixels, "the maximum MP we'll take for now".
 * Full-resolution originals for download go to Drive or B2, never here.
 *
 * ONE place, so they can be changed later and so the browser (which offers to
 * scale a larger photo down before it is uploaded) and the server (which
 * refuses anything over the ceiling before decoding it) can never disagree.
 */

if (!defined('SNAPSMACK_DISPLAY_MAX_EDGE')) define('SNAPSMACK_DISPLAY_MAX_EDGE', 4000);
if (!defined('SNAPSMACK_MAX_DECODE_PIXELS')) define('SNAPSMACK_MAX_DECODE_PIXELS', 16000000);

/** The limits as the admin page hands them to the browser. */
function snapsmack_image_limits_json(): string
{
    return (string)json_encode(['maxEdge' => (int)SNAPSMACK_DISPLAY_MAX_EDGE, 'maxPixels' => (int)SNAPSMACK_MAX_DECODE_PIXELS]);
}

/**
 * The largest stored size the owner chose, as [landscape width, portrait height].
 *
 * Moved here unchanged from core/image-ingest.php (SS-1974), so every upload
 * page follows the same choice. New Post, the Gram composer and the carousel
 * editor each had an older copy that never read MAX RESOLUTION, and stored a
 * photo at the width and height fields after the owner had picked 4K.
 *
 * Full HD and 4K set the long edge for both orientations. 'custom' or unset
 * keeps the width and height fields. Whether to resize at all is a separate
 * setting (RESIZE OVERSIZED IMAGES) that this does not read.
 */
function snapsmack_upload_size_limits(array $settings): array
{
    $preset = strtolower(trim((string)($settings['image_max_resolution'] ?? '')));
    if ($preset === 'fullhd') return [1920, 1920];
    if ($preset === '4k') return [3840, 3840];
    return [
        (int)($settings['max_width_landscape'] ?? 2500),
        (int)($settings['max_height_portrait'] ?? 1850),
    ];
}

/** Report the image settings used by the desktop publishing tools. */
function snapsmack_upload_image_policy(array $settings): array
{
    [$width, $height] = snapsmack_upload_size_limits($settings);
    return [
        'resize' => (($settings['image_resize_enabled'] ?? '1') !== '0'),
        'max_width' => $width,
        'max_height' => $height,
        'max_pixels' => SNAPSMACK_MAX_DECODE_PIXELS,
        'recompress' => (($settings['image_recompress_enabled'] ?? '1') !== '0'),
        'jpeg_quality' => (int)($settings['jpeg_quality'] ?? 85),
    ];
}
// ===== SNAPSMACK EOF =====
