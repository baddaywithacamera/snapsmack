<?php
/**
 * SNAPSMACK - Shared Thumbnail Generator
 *
 * Extracted from core/photo-editor-save.php so smack-maintenance.php can
 * call the same logic for batch regeneration without duplicating code.
 *
 * Generates two derivative files for a given source image:
 *   t_filename.jpg  — 400×400px square centre-crop   (img_thumb_square)
 *   a_filename.jpg  — max 900px aspect-preserving    (img_thumb_aspect)
 * Sizes default to SNAPSMACK_THUMB_SQUARE / SNAPSMACK_THUMB_ASPECT_LONG.
 *
 * Thumbs land in a /thumbs/ subdirectory alongside the source file.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// Thumbnail sizes normally come from core/constants.php. Guard them here so this
// shared generator — and every caller that require's it before using the
// constants — still works if an install's constants.php predates them (a partial
// update), instead of a fatal "Undefined constant" 500.
if (!defined('SNAPSMACK_THUMB_SQUARE'))      define('SNAPSMACK_THUMB_SQUARE', 400);
if (!defined('SNAPSMACK_THUMB_ASPECT_LONG')) define('SNAPSMACK_THUMB_ASPECT_LONG', 900);
// SS-1386. THE FALLBACK IS THE POINT, not belt and braces: core/constants.php
// is a protected path, so a site that updates does NOT receive a new constant
// defined only there. Every size this generator uses is declared here as well,
// in a file that does ship, or the m_ derivative would be undefined on exactly
// the installed sites it exists for.
if (!defined('SNAPSMACK_THUMB_MEDIUM_LONG')) define('SNAPSMACK_THUMB_MEDIUM_LONG', 600);


if (!function_exists('snap_medium_thumb_box')) {
/**
 * The pixel box for the m_ derivative of a $w x $h source. SS-1386.
 *
 * PURE, AND SEPARATE FROM THE GD CALLS ON PURPOSE. The generation itself needs
 * a real image on disk and a database to record the path, so a test can only
 * read it; this is the part with the decisions in it, and it runs on two
 * integers.
 *
 * NEVER UPSCALES. A photograph smaller than the limit on both edges is written
 * at native size, exactly as a_ already is. That matters more than it looks:
 * if m_ could be larger than a_, the srcset would offer the browser a 600w
 * candidate that is actually bigger than the 900w one, and it would pick the
 * wrong file for every small photograph.
 *
 * @return array{0:int,1:int} width, height -- each at least 1, because
 *         imagecreatetruecolor(0, n) fails and a 1px-tall panorama is a real
 *         shape in Sean's library.
 */
function snap_medium_thumb_box(int $w, int $h, int $long): array {
    if ($w < 1 || $h < 1 || $long < 1) return [max(1, $w), max(1, $h)];
    if ($w < $long && $h < $long) return [$w, $h];
    if ($w >= $h) {
        return [$long, max(1, (int)round($h * ($long / $w)))];
    }
    return [max(1, (int)round($w * ($long / $h))), $long];
}
}

/** All three JPEG derivatives of a desktop import, relative to the site root. */
function snapsmack_import_thumb_paths(string $img_file): array {
    $dir = dirname($img_file) . '/thumbs/';
    $base = pathinfo($img_file, PATHINFO_FILENAME) . '.jpg';
    return ['sq_path' => $dir . 't_' . $base, 'asp_path' => $dir . 'a_' . $base, 'med_path' => $dir . 'm_' . $base];
}

/**
 * Generate square + aspect thumbnails for a given source image path.
 *
 * @param string $img_file  Relative or absolute path to the source image (as
 *                          stored in img_file — e.g. "uploads/2024/01/photo.jpg")
 * @param string $base_dir  Filesystem root to resolve relative paths against.
 *                          Typically __DIR__ of the calling script's repo root.
 * @param int    $sq_size   Square thumbnail dimension. Default 400.
 * @param int    $asp_max   Aspect thumbnail longest-edge limit. Default 900.
 * @param ?array $imported_thumbs Paths already stored by a desktop upload. Pass
 *               an empty array to build all three import derivatives. Omit for
 *               the existing square/aspect regeneration behavior.
 *
 * @return array|false  On success: [
 *                        'sq_path'  => relative path to square thumb,
 *                        'asp_path' => relative path to aspect thumb,
 *                        'width'    => source image width (px),
 *                        'height'   => source image height (px),
 *                      ]
 *                      On failure: false  (caller should log/skip)
 */
function snapsmack_generate_thumbs(
    string $img_file,
    string $base_dir,
    int    $sq_size  = 400,
    int    $asp_max  = 900,
    int    $focus_x  = 50,
    int    $focus_y  = 50,
    int    $zoom     = 100,
    ?array $imported_thumbs = null
): array|false {
    // $focus_x / $focus_y: square-crop focal point, 0-100 (% position of the
    //   crop window across the spare axis). 50/50 = centre.
    // $zoom: 100-300. Crop window = min(w,h)/(zoom/100), so 200 = half the
    //   short edge (2× tighter). Defaults (50/50/100) == the old centre crop.

    // Resolve full path
    $rel  = ltrim($img_file, '/');
    $full = rtrim($base_dir, '/') . '/' . $rel;

    if (!file_exists($full) || !is_readable($full)) {
        return false;
    }

    // Load source — support JPEG, PNG, WebP
    $info = @getimagesize($full);
    if (!$info) return false;
    $thumb_dir_rel = dirname($rel) . '/thumbs';
    $base = basename($rel);
    $paths = $imported_thumbs === null
        ? ['sq_path' => $thumb_dir_rel . '/t_' . $base, 'asp_path' => $thumb_dir_rel . '/a_' . $base]
        : snapsmack_import_thumb_paths($rel);
    $stored = array_intersect_assoc($paths, $imported_thumbs ?? []);
    $dimensions = ['width' => (int)$info[0], 'height' => (int)$info[1]];
    if (count($stored) === count($paths)) return $stored + $dimensions;
    // SS-1151: never hand GD an image over the 16 MP ceiling (core/image-admit.php).
    require_once __DIR__ . '/image-admit.php';
    if (!snapsmack_image_pixels_ok($full)) return false;

    switch ($info[2]) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($full); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($full);  break;
        case IMAGETYPE_WEBP: $src = @imagecreatefromwebp($full); break;
        default: return false;
    }
    require_once __DIR__ . '/image-icc.php';
    $icc = snap_icc_read($full, $info['mime']);
    if (!$src) return false;

    $w = imagesx($src);
    $h = imagesy($src);
    $thumb_dir     = rtrim($base_dir, '/') . '/' . $thumb_dir_rel;

    if (!is_dir($thumb_dir)) {
        mkdir($thumb_dir, 0755, true);
    }

    // ── Square thumbnail (t_) — focal-point + zoom crop ───────────────────
    if (!isset($stored['sq_path'])) {
        $zoom     = max(100, min(300, $zoom));
        $crop_dim = max(1, (int)round(min($w, $h) / ($zoom / 100)));
        $crop_x   = (int)round(($w - $crop_dim) * (max(0, min(100, $focus_x)) / 100));
        $crop_y   = (int)round(($h - $crop_dim) * (max(0, min(100, $focus_y)) / 100));
        $crop_x   = max(0, min($w - $crop_dim, $crop_x));
        $crop_y   = max(0, min($h - $crop_dim, $crop_y));
        $sq_img   = imagecreatetruecolor($sq_size, $sq_size);
        imagecopyresampled($sq_img, $src, 0, 0, $crop_x, $crop_y, $sq_size, $sq_size, $crop_dim, $crop_dim);
        if (snap_icc_encode($sq_img, rtrim($base_dir, '/') . '/' . $paths['sq_path'], 'image/jpeg', 85, $icc)) {
            $stored['sq_path'] = $paths['sq_path'];
        }
        unset($sq_img);
    }

    // Aspect and medium share the same no-upscale geometry. Existing callers
    // request only aspect, while import callers can complete both slots.
    foreach (['asp_path' => $asp_max, 'med_path' => SNAPSMACK_THUMB_MEDIUM_LONG] as $key => $long) {
        if (!isset($paths[$key]) || isset($stored[$key])) continue;
        [$thumb_w, $thumb_h] = snap_medium_thumb_box($w, $h, $long);
        $thumb = imagecreatetruecolor($thumb_w, $thumb_h);
        imagecopyresampled($thumb, $src, 0, 0, 0, 0, $thumb_w, $thumb_h, $w, $h);
        if (snap_icc_encode($thumb, rtrim($base_dir, '/') . '/' . $paths[$key], 'image/jpeg', 85, $icc)) {
            $stored[$key] = $paths[$key];
        }
        unset($thumb);
    }

    if ($imported_thumbs === null && count($stored) !== count($paths)) return false;
    return $stored + $dimensions;
}

/**
 * Generate the FEDIVERSE BAKE (p_) — the square render that federates to
 * Pixelfed/Mastodon so remote grids mirror the blog's curated look
 * (Sean + Opus decision: the curated feed is the artwork; it's what ships).
 *
 * Unframed image (size_pct=100, border_px=0): the same focal-point + zoom
 * square crop as the t_ thumb, at federation resolution (default 1080²,
 * Instagram-standard).
 *
 * Framed image: recreates the Grid tile — matte canvas in bg_color, the
 * full image CONTAINED at size_pct% of the canvas, a border_px border in
 * border_color hugging the image. border_px is scaled from the 400px tile
 * reference up to bake resolution.
 *
 * Output: thumbs/p_<basename>.jpg (always JPEG regardless of source type —
 * the .jpg extension keeps the federated mediaType honest).
 *
 * @param array $style ['size_pct'=>int, 'border_px'=>int,
 *                      'border_color'=>'#rrggbb', 'bg_color'=>'#rrggbb']
 * @return string|false relative path to the bake, or false on failure.
 */
function snapsmack_generate_fedi_bake(
    string $img_file,
    string $base_dir,
    array  $style   = [],
    int    $focus_x = 50,
    int    $focus_y = 50,
    int    $zoom    = 100,
    int    $size    = 1080,
    ?PDO   $metadataPdo = null,
    int    $imageId = 0
): string|false {
    $rel  = ltrim($img_file, '/');
    $full = rtrim($base_dir, '/') . '/' . $rel;
    if (!file_exists($full) || !is_readable($full)) return false;

    $info = @getimagesize($full);
    if (!$info) return false;
    // SS-1151: never hand GD an image over the 16 MP ceiling (core/image-admit.php).
    require_once __DIR__ . '/image-admit.php';
    if (!snapsmack_image_pixels_ok($full)) return false;
    switch ($info[2]) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($full); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($full);  break;
        case IMAGETYPE_WEBP: $src = @imagecreatefromwebp($full); break;
        default: return false;
    }
    if (!$src) return false;

    $w = imagesx($src);
    $h = imagesy($src);
    require_once __DIR__ . '/fediverse-derivative-metadata.php';
    $out_rel = snapsmack_fedi_derivative_path($rel, 'bake');
    $thumb_dir = rtrim($base_dir, '/') . '/' . dirname($out_rel);
    if (!is_dir($thumb_dir)) mkdir($thumb_dir, 0755, true);
    $out_full = rtrim($base_dir, '/') . '/' . $out_rel;

    $sz_pct = max(10, min(100, (int)($style['size_pct']  ?? 100)));
    $bpx    = max(0,  min(50,  (int)($style['border_px'] ?? 0)));
    $framed = ($sz_pct < 100 || $bpx > 0);

    $hex = function (string $c, array $fallback) {
        return preg_match('/^#([0-9a-fA-F]{6})$/', $c, $m)
            ? [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2))]
            : $fallback;
    };

    $dst = imagecreatetruecolor($size, $size);

    if (!$framed) {
        // Same crop math as the t_ thumb, at bake resolution.
        $zoom     = max(100, min(300, $zoom));
        $crop_dim = (int)round(min($w, $h) / ($zoom / 100));
        if ($crop_dim < 1) $crop_dim = 1;
        $crop_x = (int)round(($w - $crop_dim) * (max(0, min(100, $focus_x)) / 100));
        $crop_y = (int)round(($h - $crop_dim) * (max(0, min(100, $focus_y)) / 100));
        $crop_x = max(0, min($w - $crop_dim, $crop_x));
        $crop_y = max(0, min($h - $crop_dim, $crop_y));
        imagecopyresampled($dst, $src, 0, 0, $crop_x, $crop_y, $size, $size, $crop_dim, $crop_dim);
    } else {
        // Matte canvas + contained image + hugging border — the Grid tile look.
        [$br, $bg_, $bb] = $hex($style['bg_color'] ?? '#ffffff', [255, 255, 255]);
        imagefilledrectangle($dst, 0, 0, $size - 1, $size - 1,
            imagecolorallocate($dst, $br, $bg_, $bb));

        $bake_b = (int)round($bpx * $size / 400);              // 400px tile reference
        $avail  = $size - 2 * $bake_b;
        $long   = min((int)round($size * $sz_pct / 100), $avail);
        if ($long < 1) $long = 1;
        if ($w >= $h) { $iw = $long; $ih = max(1, (int)round($h * $long / $w)); }
        else          { $ih = $long; $iw = max(1, (int)round($w * $long / $h)); }
        $cx = (int)round(($size - $iw) / 2);
        $cy = (int)round(($size - $ih) / 2);

        if ($bake_b > 0) {
            [$rr, $rg, $rb] = $hex($style['border_color'] ?? '#000000', [0, 0, 0]);
            imagefilledrectangle($dst, $cx - $bake_b, $cy - $bake_b,
                $cx + $iw + $bake_b - 1, $cy + $ih + $bake_b - 1,
                imagecolorallocate($dst, $rr, $rg, $rb));
        }
        imagecopyresampled($dst, $src, $cx, $cy, 0, 0, $iw, $ih, $w, $h);
    }

    $ok = imagejpeg($dst, $out_full, 88);
    if ($ok && $metadataPdo !== null && $imageId > 0) {
        snapsmack_prepare_fedi_derivative($metadataPdo, $imageId, 'bake', $base_dir, $out_rel);
    }
    return $ok ? $out_rel : false;
}
// ===== SNAPSMACK EOF =====
