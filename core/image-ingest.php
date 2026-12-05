<?php
/**
 * SNAPSMACK - Shared image ingest pipeline
 *
 * Single source of truth for turning an uploaded image file into a
 * snap_images record: orientation correction, conditional resize, EXIF
 * preservation + copyright embedding, square + aspect thumbnail generation,
 * checksum, and palette extraction.
 *
 * Extracted from smack-post-solo.php so the Media Gallery uploader
 * (smack-gallery.php) can create post images the exact same way the photo
 * post editor does. snap_images == POST images (the Gallery). This is NOT
 * the reusable-asset Library (snap_assets / smack-media.php).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/palette-extract.php';

/**
 * Extract the raw EXIF APP1 segment bytes from a JPEG file.
 * GD strips EXIF on every imagejpeg() save, so we grab it before processing
 * and put it back after. Returns null if no EXIF APP1 is found.
 *
 * function_exists-guarded so this file can coexist with smack-post-solo.php,
 * which still defines its own copies until it is migrated onto this include.
 */
if (!function_exists('snap_exif_extract')) {
function snap_exif_extract(string $path): ?string {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;
    $soi = fread($fh, 2);
    if ($soi !== "\xFF\xD8") { fclose($fh); return null; }
    while (!feof($fh)) {
        $marker = fread($fh, 2);
        if (strlen($marker) < 2 || $marker[0] !== "\xFF") break;
        $len_bytes = fread($fh, 2);
        if (strlen($len_bytes) < 2) break;
        $len = (ord($len_bytes[0]) << 8) | ord($len_bytes[1]);
        $payload = fread($fh, $len - 2);
        if ($marker[1] === "\xE1" && substr($payload, 0, 6) === "Exif\x00\x00") {
            fclose($fh);
            return $marker . $len_bytes . $payload; // full APP1 segment
        }
        if ($marker[1] === "\xDA") break; // start of scan — no more headers
    }
    fclose($fh);
    return null;
}
}

/**
 * Write Artist and Copyright tags into an EXIF APP1 binary segment.
 * Relocates IFD0 to the end of the TIFF, appending new Artist/Copyright
 * strings. Handles both Intel (LE) and Motorola (BE) byte orders. Returns
 * the original APP1 unchanged on any parse error.
 */
if (!function_exists('snap_exif_write_copyright')) {
function snap_exif_write_copyright(string $app1, string $artist, string $copyright): string {
    if ($artist === '' && $copyright === '') return $app1;
    if (strlen($app1) < 10) return $app1;
    if (substr($app1, 0, 2) !== "\xFF\xE1") return $app1;
    if (substr($app1, 4, 6) !== "Exif\x00\x00") return $app1;

    $tiff = substr($app1, 10); // TIFF data (from II/MM byte-order mark onward)
    $bo   = substr($tiff, 0, 2);
    if ($bo !== 'II' && $bo !== 'MM') return $app1;
    $le = ($bo === 'II');

    $u16 = function(string $d, int $o) use ($le): int {
        if (strlen($d) < $o + 2) return 0;
        return $le
            ? (ord($d[$o]) | (ord($d[$o+1]) << 8))
            : ((ord($d[$o]) << 8) | ord($d[$o+1]));
    };
    $u32 = function(string $d, int $o) use ($le): int {
        if (strlen($d) < $o + 4) return 0;
        return $le
            ? (ord($d[$o]) | (ord($d[$o+1]) << 8) | (ord($d[$o+2]) << 16) | (ord($d[$o+3]) << 24))
            : ((ord($d[$o]) << 24) | (ord($d[$o+1]) << 16) | (ord($d[$o+2]) << 8) | ord($d[$o+3]));
    };
    $p16 = function(int $v) use ($le): string {
        return $le
            ? chr($v & 0xFF) . chr(($v >> 8) & 0xFF)
            : chr(($v >> 8) & 0xFF) . chr($v & 0xFF);
    };
    $p32 = function(int $v) use ($le): string {
        return $le
            ? chr($v & 0xFF) . chr(($v >> 8) & 0xFF) . chr(($v >> 16) & 0xFF) . chr(($v >> 24) & 0xFF)
            : chr(($v >> 24) & 0xFF) . chr(($v >> 16) & 0xFF) . chr(($v >> 8) & 0xFF) . chr($v & 0xFF);
    };

    $ifd0_off   = $u32($tiff, 4);
    if ($ifd0_off + 2 > strlen($tiff)) return $app1;
    $entry_cnt  = $u16($tiff, $ifd0_off);
    $entries    = [];

    for ($i = 0; $i < $entry_cnt; $i++) {
        $ep  = $ifd0_off + 2 + ($i * 12);
        if ($ep + 12 > strlen($tiff)) break;
        $tag = $u16($tiff, $ep);
        $entries[$tag] = [
            'tag'  => $tag,
            'type' => $u16($tiff, $ep + 2),
            'cnt'  => $u32($tiff, $ep + 4),
            'raw'  => substr($tiff, $ep + 8, 4),
        ];
    }

    $next_ifd_raw = substr($tiff, $ifd0_off + 2 + ($entry_cnt * 12), 4) ?: "\x00\x00\x00\x00";

    $TAG_ARTIST    = 0x013B;
    $TAG_COPYRIGHT = 0x8298;
    $new_strings   = [];

    if ($artist !== '') {
        $str = $artist . "\x00";
        $entries[$TAG_ARTIST] = ['tag' => $TAG_ARTIST, 'type' => 2, 'cnt' => strlen($str), 'raw' => null];
        $new_strings[$TAG_ARTIST] = $str;
    }
    if ($copyright !== '') {
        $str = $copyright . "\x00";
        $entries[$TAG_COPYRIGHT] = ['tag' => $TAG_COPYRIGHT, 'type' => 2, 'cnt' => strlen($str), 'raw' => null];
        $new_strings[$TAG_COPYRIGHT] = $str;
    }

    ksort($entries);
    $new_entry_cnt  = count($entries);

    $new_ifd0_pos   = strlen($tiff);
    $new_ifd0_size  = 2 + ($new_entry_cnt * 12) + 4;

    $val_cursor     = $new_ifd0_pos + $new_ifd0_size;

    $ifd0_bytes     = $p16($new_entry_cnt);
    $val_data       = '';

    foreach ($entries as $e) {
        $tag  = $e['tag'];
        $type = $e['type'];
        $cnt  = $e['cnt'];
        $raw  = $e['raw'];

        if (isset($new_strings[$tag])) {
            $str = $new_strings[$tag];
            if (strlen($str) <= 4) {
                $raw = str_pad($str, 4, "\x00");
            } else {
                $raw = $p32($val_cursor);
                $val_data  .= $str;
                $val_cursor += strlen($str);
            }
        }

        $ifd0_bytes .= $p16($tag) . $p16($type) . $p32($cnt) . $raw;
    }

    $ifd0_bytes .= $next_ifd_raw;

    $magic  = $le ? "\x2A\x00" : "\x00\x2A";
    $header = $bo . $magic . $p32($new_ifd0_pos);
    $new_tiff = $header . substr($tiff, 8) . $ifd0_bytes . $val_data;

    $payload    = "Exif\x00\x00" . $new_tiff;
    $seg_len    = strlen($payload) + 2;
    return "\xFF\xE1" . chr(($seg_len >> 8) & 0xFF) . chr($seg_len & 0xFF) . $payload;
}
}

/**
 * Inject a raw EXIF APP1 segment into a JPEG, replacing any existing APP1.
 * Call this after imagejpeg() to restore EXIF that GD stripped.
 */
if (!function_exists('snap_exif_inject')) {
function snap_exif_inject(string $path, string $app1): void {
    $jpeg = @file_get_contents($path);
    if (!$jpeg || substr($jpeg, 0, 2) !== "\xFF\xD8") return;
    $rest = substr($jpeg, 2);
    if (strlen($rest) >= 4 && $rest[0] === "\xFF" && $rest[1] === "\xE1") {
        $seg_len = (ord($rest[2]) << 8) | ord($rest[3]);
        $rest = substr($rest, 2 + $seg_len);
    }
    file_put_contents($path, "\xFF\xD8" . $app1 . $rest);
}
}

/** Find an existing published gallery asset and verify its stored bytes. */
function snap_ingest_find_exact_image(PDO $pdo, string $checksum): ?array {
    $stmt = $pdo->prepare(
        "SELECT id, img_title, img_file, img_thumb_square
         FROM snap_images
         WHERE img_checksum = ? AND img_status = 'published' AND post_id IS NULL
         ORDER BY id"
    );
    $stmt->execute([$checksum]);
    $upload_root = realpath(dirname(__DIR__) . '/img_uploads');
    if ($upload_root === false) return null;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $path = realpath(dirname(__DIR__) . '/' . $row['img_file']);
        if ($path === false || !str_starts_with($path, $upload_root . DIRECTORY_SEPARATOR)
            || !is_file($path) || @hash_file('sha256', $path) !== $checksum) continue;
        return [
            'ok' => true,
            'id' => (int)$row['id'],
            'thumb' => $row['img_thumb_square'] ?: $row['img_file'],
            'title' => $row['img_title'],
            'reused' => true,
        ];
    }
    return null;
}

/**
 * Ingest one uploaded image file into snap_images (a POST image / Gallery item).
 *
 * Mirrors the smack-post-solo.php pipeline exactly so Gallery-uploaded images
 * are indistinguishable from images created through the photo post editor.
 *
 * @param PDO   $pdo       Live database handle.
 * @param array $settings  snap_settings key=>val map (max dims, jpeg quality, exif artist/copyright).
 * @param array $file      One entry from $_FILES (keys: name, tmp_name, error, ...).
 * @param array $opts      Optional overrides:
 *                           title (string)        default: filename without extension
 *                           status (string)       'published' | 'draft'  default: 'published'
 *                           description (string)  default: ''
 *                           img_date (string)     SQL datetime  default: now
 *                           allow_comments (int)  default: 1
 *                           allow_download (int)  default: 0
 *                           tags (string)         extra manual tags  default: ''
 *
 * @return array ['ok'=>true,'id'=>int,'thumb'=>string,'title'=>string]
 *               or ['ok'=>false,'error'=>string]
 */
function snap_ingest_image(PDO $pdo, array $settings, array $file, array $opts = []): array {
    require_once __DIR__ . '/alt-text.php';   // snap_sanitize_alt()
    if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Upload failed or no file received.'];
    }

    // Extend limits for high-resolution image processing (per-request, safe to repeat).
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');

    $orig_name = $file['name'] ?? 'upload';
    $file_ext  = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
    $allowed   = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    if (!in_array($file_ext, $allowed, true)) {
        return ['ok' => false, 'error' => 'Unsupported file type: .' . $file_ext, 'refused' => true];
    }

    // SS-1805 / SS-1151: look at the BYTES before anything is stored. The
    // client name above is only the first quick refusal; a file is kept only
    // if its content is a JPEG, PNG, WebP or GIF that getimagesize agrees
    // with and that is at most 16 MP. The stored extension comes from the
    // content, so a PNG named .jpg is stored as .png.
    require_once __DIR__ . '/image-admit.php';
    $admit = snapsmack_image_admit($file['tmp_name']);
    if (empty($admit['ok'])) {
        // 'refused': the file was turned away on purpose, not a server fault,
        // so an API caller can answer 422 rather than 500 (Codex 13228).
        return ['ok' => false, 'error' => $admit['error'], 'refused' => true];
    }
    $file_ext = $admit['ext'];

    $explicit_title = trim($opts['title'] ?? '');
    $title = $explicit_title;
    if ($title === '') {
        $title = pathinfo($orig_name, PATHINFO_FILENAME) ?: 'Untitled Transmission';
    }
    $desc           = trim($opts['description'] ?? '');
    $alt            = snap_sanitize_alt($opts['alt'] ?? '');   // accessibility ALT → img_alt
    $color_mode     = snap_normalize_color_mode($opts['color_mode'] ?? '');  // color|bw|'' — search/filter tag → img_color_mode

    // Caption-from-filename: explicit opt wins, else the site setting. When on,
    // a blank caption (and an auto-derived title) is filled from the tidied file
    // name; camera-default names (IMG_1234, DSC0012…) are skipped for the caption.
    $cap_from_fn = array_key_exists('caption_from_filename', $opts)
        ? (bool)$opts['caption_from_filename']
        : (($settings['caption_from_filename'] ?? '0') === '1');
    if ($cap_from_fn) {
        $pretty = snap_caption_from_filename($orig_name);
        if ($desc === '' && $pretty !== '') {
            $desc = $pretty;
        }
        if ($explicit_title === '' && $pretty !== '') {
            $title = $pretty;
        }
    }
    $status         = in_array($opts['status'] ?? '', ['published', 'draft'], true) ? $opts['status'] : 'published';
    $custom_date    = !empty($opts['img_date']) ? $opts['img_date'] : date('Y-m-d H:i:s');
    $allow_comments = (int)($opts['allow_comments'] ?? 1);
    $allow_download = (int)($opts['allow_download'] ?? 0);
    $manual_tags    = trim($opts['tags'] ?? '');

    $rel_dir    = 'img_uploads/' . date('Y') . '/' . date('m');
    $full_dir   = dirname(__DIR__) . '/' . $rel_dir;
    $thumb_full = $full_dir . '/thumbs';
    if (!is_dir($full_dir))   { @mkdir($full_dir, 0755, true); }
    if (!is_dir($thumb_full)) { @mkdir($thumb_full, 0755, true); }

    // Keep the upload root self-protecting: an uploaded file must never be runnable
    // as a program. Cheap idempotent check writes the guard only when missing/stale.
    require_once __DIR__ . '/upload-execution-guard.php';
    $uploads_root = dirname(__DIR__) . '/img_uploads';
    if (is_dir($uploads_root) && !snapsmack_upload_execution_guard_is_current($uploads_root)) {
        snapsmack_write_upload_execution_guard($uploads_root);
    }

    $_slug_base = strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', $title));
    $_slug_base = preg_replace('/-{2,}/', '-', $_slug_base);
    $_slug_base = trim($_slug_base, '-');
    if ($_slug_base === '') $_slug_base = 'untitled';
    // uniqid() suffix guarantees uniqueness even for multiple files posted in the same second.
    $slug          = $_slug_base . '-' . time() . '-' . substr(uniqid(), -4);
    $new_file_name = $slug . '.' . $file_ext;
    $target_path   = $full_dir . '/' . $new_file_name;
    $db_path       = $rel_dir . '/' . $new_file_name;

    if (!move_uploaded_file($file['tmp_name'], $target_path)) {
        return ['ok' => false, 'error' => 'Could not store uploaded file (check img_uploads permissions).'];
    }

    // --- EXIF METADATA EXTRACTION ---
    $camera = $lens = $focal = $iso = $aperture = $shutter = "";
    $flash = "No";
    if (in_array($file_ext, ['jpg', 'jpeg'], true)) {
        $exif_data = @exif_read_data($target_path);
        if ($exif_data) {
            $camera   = $exif_data['Model'] ?? "";
            $focal    = $exif_data['FocalLength'] ?? "";
            $iso      = $exif_data['ISOSpeedRatings'] ?? "";
            $aperture = $exif_data['COMPUTED']['ApertureFNumber'] ?? "";
            $shutter  = $exif_data['ExposureTime'] ?? "";
            if (isset($exif_data['Flash'])) {
                $flash = ($exif_data['Flash'] & 1) ? "Yes" : "No";
            }
        }
    }
    $exif_json = json_encode([
        'camera'   => strtoupper($camera),
        'lens'     => $lens,
        'focal'    => $focal,
        'iso'      => $iso,
        'aperture' => $aperture,
        'shutter'  => $shutter,
        'flash'    => $flash,
    ]);

    // --- IMAGE PROCESSING ENGINE ---
    list($orig_w, $orig_h) = getimagesize($target_path);
    $mime   = mime_content_type($target_path);
    $max_w  = (int)($settings['max_width_landscape'] ?? 2500);
    $max_h  = (int)($settings['max_height_portrait'] ?? 1850);
    // Resolution preset (owner's choice): Full HD or 4K set the long edge for both
    // orientations; 'custom'/unset keeps the width/height fields above. Oversized
    // uploads are scaled down to fit — never rejected.
    $res_preset = strtolower(trim((string)($settings['image_max_resolution'] ?? '')));
    if ($res_preset === 'fullhd')  { $max_w = 1920; $max_h = 1920; }
    elseif ($res_preset === '4k')  { $max_w = 3840; $max_h = 3840; }
    $jpeg_q = (int)($settings['jpeg_quality'] ?? 85);

    $src = null;
    $db_thumb_square = null;
    $db_thumb_aspect = null;
    $db_thumb_medium = null;          // SS-1386; null until the m_ file exists
    $db_checksum     = null;
    $display_options_json = null;

    $preserved_exif = ($mime === 'image/jpeg') ? snap_exif_extract($target_path) : null;

    // GIF hardening: JPEG/PNG/WebP get re-encoded through GD below, which strips any
    // bytes appended after the image data (polyglot defence). GIF isn't processed by
    // that pipeline, so re-encode it in place here. GD flattens to the first frame —
    // an accepted trade for a photoblog: animated GIFs lose animation rather than
    // being stored byte-for-byte verbatim.
    if ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
        $gif_src = @imagecreatefromgif($target_path);
        if ($gif_src !== false) {
            @imagegif($gif_src, $target_path);
            imagedestroy($gif_src);
        }
    }

    if ($mime == 'image/jpeg')      { $src = imagecreatefromjpeg($target_path); }
    elseif ($mime == 'image/png')   { $src = imagecreatefrompng($target_path); }
    elseif ($mime == 'image/webp')  { $src = imagecreatefromwebp($target_path); }

    if ($src) {
        // --- EXIF ORIENTATION CORRECTION ---
        $exif_orientation = 1;
        if ($mime == 'image/jpeg' && function_exists('exif_read_data')) {
            $exif_orient = @exif_read_data($target_path, 'IFD0');
            if ($exif_orient !== false) {
                $exif_orientation = $exif_orient['Orientation'] ?? $exif_orient['orientation'] ?? 1;
            }
        }
        if ($exif_orientation == 3)      { $src = imagerotate($src, 180, 0); }
        elseif ($exif_orientation == 6)  { $src = imagerotate($src, -90, 0); }
        elseif ($exif_orientation == 8)  { $src = imagerotate($src, 90, 0); }

        $orig_w = imagesx($src);
        $orig_h = imagesy($src);

        if ($mime === 'image/jpeg')     { imagejpeg($src, $target_path, $jpeg_q); }
        elseif ($mime === 'image/png')  { imagepng($src, $target_path, 8); }
        else                            { imagewebp($src, $target_path, $jpeg_q); }

        imagedestroy($src);
        if ($mime == 'image/jpeg')      { $src = imagecreatefromjpeg($target_path); }
        elseif ($mime == 'image/png')   { $src = imagecreatefrompng($target_path); }
        else                            { $src = imagecreatefromwebp($target_path); }

        $thumb_dir = $thumb_full . '/';

        // --- CONDITIONAL RESIZE ---
        $needs_resize = false;
        $d_w = $orig_w;
        $d_h = $orig_h;
        if ($orig_w >= $orig_h) {
            if ($orig_w > $max_w) {
                $d_w = $max_w;
                $d_h = round($orig_h * ($max_w / $orig_w));
                $needs_resize = true;
            }
        } else {
            if ($orig_h > $max_h) {
                $d_h = $max_h;
                $d_w = round($orig_w * ($max_h / $orig_h));
                $needs_resize = true;
            }
        }

        if ($needs_resize) {
            $d_img = imagecreatetruecolor($d_w, $d_h);
            if ($mime == 'image/png' || $mime == 'image/webp') {
                imagealphablending($d_img, false);
                imagesavealpha($d_img, true);
            }
            imagecopyresampled($d_img, $src, 0, 0, 0, 0, $d_w, $d_h, $orig_w, $orig_h);
            if ($mime === 'image/jpeg')     { imagejpeg($d_img, $target_path, $jpeg_q); }
            elseif ($mime === 'image/png')  { imagepng($d_img, $target_path, 8); }
            else                            { imagewebp($d_img, $target_path, $jpeg_q); }
            imagedestroy($d_img);

            imagedestroy($src);
            if ($mime == 'image/jpeg')      { $src = imagecreatefromjpeg($target_path); }
            elseif ($mime == 'image/png')   { $src = imagecreatefrompng($target_path); }
            else                            { $src = imagecreatefromwebp($target_path); }

            $orig_w = $d_w;
            $orig_h = $d_h;
        }

        // Restore EXIF (with optional copyright embedding).
        if ($preserved_exif !== null) {
            $exif_artist    = trim($settings['exif_artist']    ?? '');
            $exif_copyright = trim($settings['exif_copyright'] ?? '');
            if ($exif_artist !== '' || $exif_copyright !== '') {
                $preserved_exif = snap_exif_write_copyright($preserved_exif, $exif_artist, $exif_copyright);
            }
            snap_exif_inject($target_path, $preserved_exif);
        }

        // --- SQUARE THUMBNAIL (t_ prefix): center-cropped ---
        $sq_size = defined('SNAPSMACK_THUMB_SQUARE') ? SNAPSMACK_THUMB_SQUARE : 400;
        $sq_thumb = imagecreatetruecolor($sq_size, $sq_size);
        $min_dim = min($orig_w, $orig_h);
        $off_x = ($orig_w - $min_dim) / 2;
        $off_y = ($orig_h - $min_dim) / 2;
        if ($mime == 'image/png' || $mime == 'image/webp') {
            imagealphablending($sq_thumb, false);
            imagesavealpha($sq_thumb, true);
        }
        imagecopyresampled($sq_thumb, $src, 0, 0, $off_x, $off_y, $sq_size, $sq_size, $min_dim, $min_dim);
        if ($mime === 'image/jpeg')     { imagejpeg($sq_thumb, $thumb_dir . 't_' . $new_file_name, 82); }
        elseif ($mime === 'image/png')  { imagepng($sq_thumb, $thumb_dir . 't_' . $new_file_name, 8); }
        else                            { imagewebp($sq_thumb, $thumb_dir . 't_' . $new_file_name, 78); }
        imagedestroy($sq_thumb);

        // --- ASPECT-PRESERVED THUMBNAIL (a_ prefix): long side per constant ---
        $aspect_long = defined('SNAPSMACK_THUMB_ASPECT_LONG') ? SNAPSMACK_THUMB_ASPECT_LONG : 900;
        if ($orig_w >= $orig_h) {
            $a_w = $aspect_long;
            $a_h = round($orig_h * ($aspect_long / $orig_w));
        } else {
            $a_h = $aspect_long;
            $a_w = round($orig_w * ($aspect_long / $orig_h));
        }
        if ($orig_w < $aspect_long && $orig_h < $aspect_long) {
            $a_w = $orig_w;
            $a_h = $orig_h;
        }
        $a_thumb = imagecreatetruecolor($a_w, $a_h);
        if ($mime == 'image/png' || $mime == 'image/webp') {
            imagealphablending($a_thumb, false);
            imagesavealpha($a_thumb, true);
        }
        imagecopyresampled($a_thumb, $src, 0, 0, 0, 0, $a_w, $a_h, $orig_w, $orig_h);
        if ($mime === 'image/jpeg')     { imagejpeg($a_thumb, $thumb_dir . 'a_' . $new_file_name, 82); }
        elseif ($mime === 'image/png')  { imagepng($a_thumb, $thumb_dir . 'a_' . $new_file_name, 8); }
        else                            { imagewebp($a_thumb, $thumb_dir . 'a_' . $new_file_name, 78); }
        imagedestroy($a_thumb);

        // --- MEDIUM THUMBNAIL (m_ prefix): long side per constant ---------
        // SS-1386. The grids serve this to normal tiles and keep a_ for the
        // skins whose tiles really paint large. SS-1373 measured 1,536,000
        // bytes of thumbnails against a 160,000 budget on 50 SHADES, and this
        // is the file that closes that gap.
        //
        // SERVER-SIDE GENERATION IS FOR WEB UPLOADS ONLY, which is where this
        // function is: the owner's companion rule puts desktop work on the
        // desktop, so SYBU makes m_ for anything it uploads (SS-1371) and the
        // backlog is a desktop tool, not a batch job on shared hosting.
        //
        // Never upscaled, same as a_: a photograph smaller than 600px on both
        // edges is written at native size, so m_ is never larger than a_ and
        // the srcset's widths stay honest.
        require_once __DIR__ . '/thumb-generator.php';
        $medium_long = defined('SNAPSMACK_THUMB_MEDIUM_LONG') ? SNAPSMACK_THUMB_MEDIUM_LONG : 600;
        [$m_w, $m_h] = snap_medium_thumb_box((int)$orig_w, (int)$orig_h, (int)$medium_long);
        $m_thumb = imagecreatetruecolor($m_w, $m_h);
        if ($mime == 'image/png' || $mime == 'image/webp') {
            imagealphablending($m_thumb, false);
            imagesavealpha($m_thumb, true);
        }
        imagecopyresampled($m_thumb, $src, 0, 0, 0, 0, $m_w, $m_h, $orig_w, $orig_h);
        if ($mime === 'image/jpeg')     { imagejpeg($m_thumb, $thumb_dir . 'm_' . $new_file_name, 82); }
        elseif ($mime === 'image/png')  { imagepng($m_thumb, $thumb_dir . 'm_' . $new_file_name, 8); }
        else                            { imagewebp($m_thumb, $thumb_dir . 'm_' . $new_file_name, 78); }
        imagedestroy($m_thumb);

        imagedestroy($src);

        $db_thumb_square = $rel_dir . '/thumbs/t_' . $new_file_name;
        $db_thumb_aspect = $rel_dir . '/thumbs/a_' . $new_file_name;
        // Recorded only if the file is really there. A failed imagejpeg would
        // otherwise store a path the grid then puts in a srcset, and the
        // browser would choose a 404 over a file that exists -- worse than
        // having no m_ at all, which is the state the fallback is built for.
        $db_thumb_medium = is_file($thumb_dir . 'm_' . $new_file_name)
            ? $rel_dir . '/thumbs/m_' . $new_file_name
            : null;
        $db_checksum     = hash_file('sha256', $target_path);

        // --- COLOUR PALETTE EXTRACTION ---
        $palette = snapsmack_extract_palette($target_path, 5);
        $display_opts = !empty($palette) ? ['palette' => $palette] : [];
        $display_options_json = !empty($display_opts) ? json_encode($display_opts) : null;
    }

    // --- ORIENTATION DETECTION ---
    $auto_orientation = 0; // landscape
    if ($orig_w == $orig_h)      { $auto_orientation = 2; } // square
    elseif ($orig_h > $orig_w)   { $auto_orientation = 1; } // portrait

    // --- DATABASE RECORD CREATION ---
    // Ingest always auto-detects orientation, so the auto-orient flag is 1.
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_auto_orient TINYINT(1) NOT NULL DEFAULT 0");
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_alt VARCHAR(500) NULL");
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_color_mode VARCHAR(10) NOT NULL DEFAULT ''");
    // SS-1386, and this one lands BEFORE anything writes or reads it on
    // purpose. The archive grids will name img_thumb_medium in their SELECT
    // lists, and those lists are explicit, not SELECT *: on a site that never
    // got the column, every grid query would throw Unknown column. The
    // canonical schema and install.php have it, but a site deployed by direct
    // code copy bypasses the updater's diff -- that is exactly how
    // hekeepsdroningon.ca ended up missing the 0.7.393 fedi columns and fatal
    // on save. So it self-heals here on the next ingest, and the read path
    // asks whether the column is selectable rather than assuming.
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_thumb_medium VARCHAR(255) NULL");
    $lock_name = null;
    $reuse = !empty($opts['reuse_exact_media']) && $status === 'published'
        && $orig_w > 0 && $orig_h > 0;
    if ($reuse && !$db_checksum) $db_checksum = hash_file('sha256', $target_path);
    $provisional_files = [
        $target_path, $thumb_full . '/t_' . $new_file_name,
        $thumb_full . '/a_' . $new_file_name, $thumb_full . '/m_' . $new_file_name,
    ];
    $discard_provisional = static function () use ($provisional_files): bool {
        $ok = true;
        foreach ($provisional_files as $file) {
            if (is_file($file) && !@unlink($file)) $ok = false;
        }
        return $ok;
    };

    try {
        if ($reuse && $db_checksum) {
            $schema = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
            $lock = 'sm:' . substr(hash('sha256', $schema . ':' . $db_checksum), 0, 61);
            $get_lock = $pdo->prepare('SELECT GET_LOCK(?, 15)');
            $get_lock->execute([$lock]);
            if ((int)$get_lock->fetchColumn() !== 1) {
                $discard_provisional();
                return ['ok' => false, 'error' => 'This image is being imported. Retry shortly.'];
            }
            $lock_name = $lock;

            $existing = snap_ingest_find_exact_image($pdo, $db_checksum);
            if ($existing !== null) {
                if (!$discard_provisional()) {
                    return ['ok' => false, 'error' => 'Failed to remove a redundant upload.'];
                }
                return $existing;
            }
        }

        $stmt = $pdo->prepare("
            INSERT INTO snap_images (
                img_title, img_slug, img_file, img_description, img_alt, img_film, img_exif,
                img_status, img_date, img_orientation, img_auto_orient, img_width, img_height,
                allow_comments, allow_download, download_url,
                img_thumb_square, img_thumb_aspect, img_thumb_medium, img_checksum, img_display_options, img_color_mode
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $title,
            $slug,
            $db_path,
            $desc,
            $alt,
            '',
            $exif_json,
            $status,
            $custom_date,
            $auto_orientation,
            1,
            $orig_w,
            $orig_h,
            $allow_comments,
            $allow_download,
            '',
            $db_thumb_square,
            $db_thumb_aspect,
            $db_thumb_medium,
            $db_checksum,
            $display_options_json,
            $color_mode,
        ]);

        $new_img_id = (int)$pdo->lastInsertId();
    } finally {
        if ($lock_name !== null) {
            $release_lock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release_lock->execute([$lock_name]);
        }
    }

    // Sync hashtags from title + description + manual tags field.
    if (function_exists('snap_sync_tags')) {
        snap_sync_tags($pdo, $new_img_id, $title . ' ' . $desc . ' ' . $manual_tags);
    }

    return [
        'ok'    => true,
        'id'    => $new_img_id,
        'thumb' => $db_thumb_square ?: $db_path,
        'title' => $title,
    ];
}

/**
 * Turn a file name into a human caption, or '' for camera-default names.
 * Strips the extension, converts - and _ to spaces, collapses whitespace.
 * Returns '' for IMG_1234 / DSC0012 / DJI_0001 / date-stamp style names so
 * they never become ugly captions.
 */
function snap_caption_from_filename(string $orig_name): string {
    $base = pathinfo($orig_name, PATHINFO_FILENAME);
    $junk = [
        '/^_?(img|dsc|dscf|dscn|dji|gopr|gh|pxl|mvimg|vid|mov)[ _-]?\\d+.*$/i',
        '/^p\\d{6,}$/i',
        '/^\\d{4}[ _-]?\\d{2}[ _-]?\\d{2}([ _-]?\\d{2,6})?$/',
        '/^screenshot.*/i',
        '/^untitled.*/i',
    ];
    foreach ($junk as $rx) {
        if (preg_match($rx, $base)) return '';
    }
    $s = preg_replace('/[_\\-]+/', ' ', $base);
    $s = preg_replace('/\\s{2,}/', ' ', $s);
    return trim($s);
}

/**
 * Read the DISPLAY EXIF fields out of an image file, using the same key names
 * snap_ingest_image() writes and every skin reads (camera/lens/focal/iso/
 * aperture/shutter/flash). Returns only the keys the file actually yields —
 * an empty array means "this file told us nothing", never "clear these".
 *
 * Extracted so the REBUILD EXIF maintenance pass and the upload path can agree
 * on one definition. snap_ingest_image() still has its own inline copy for now;
 * this is the version to converge on.
 *
 * Note: JPEG/TIFF only — exif_read_data() reads nothing from PNG or WebP, so
 * those come back empty by design rather than by failure.
 */
if (!function_exists('snap_exif_display_from_file')) {
function snap_exif_display_from_file(string $abs_path): array {
    $out = [];
    if ($abs_path === '' || !is_file($abs_path) || !is_readable($abs_path)) return $out;

    $ext = strtolower(pathinfo($abs_path, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'tif', 'tiff'], true)) return $out;

    // ext-exif is not universal on shared hosts, and a missing function is a
    // FATAL that '@' does not suppress — which would kill a bulk rebuild mid-run
    // rather than skipping one image. Degrade to "nothing to read" instead.
    if (!function_exists('exif_read_data')) return $out;

    $d = @exif_read_data($abs_path);
    if (!$d || !is_array($d)) return $out;

    // Camera — core uppercases the model, so match it exactly.
    if (!empty($d['Model']))       $out['camera'] = strtoupper(trim((string)$d['Model']));

    // Lens — PHP surfaces LensModel under its raw tag id on most builds; the
    // named key exists on others. snap_ingest_image() never filled this in at
    // all, so imported photos can end up with MORE detail than uploaded ones.
    $lens = $d['UndefinedTag:0xA434'] ?? $d['LensModel'] ?? '';
    if (!empty($lens))             $out['lens'] = trim((string)$lens);

    // Focal — EXIF stores a rational ("24/1", "2400/100"). snap_ingest_image()
    // currently stores that raw, which renders as "24/1" in the INFO panel;
    // FLKR FCKR formats it as "24mm". Match the readable form here. This never
    // rewrites an existing value (the rebuild pass is fill-only), so no photo
    // already showing "24/1" changes — it only affects fields that were blank.
    if (!empty($d['FocalLength'])) {
        $fl = (string)$d['FocalLength'];
        if (preg_match('#^(\d+(?:\.\d+)?)/(\d+(?:\.\d+)?)$#', $fl, $m) && (float)$m[2] != 0.0) {
            $fl = rtrim(rtrim(number_format((float)$m[1] / (float)$m[2], 2, '.', ''), '0'), '.');
        }
        // A rational we could not resolve (0/0, junk) is dropped rather than
        // printed — "0/0mm" in the INFO panel is worse than no focal length.
        if ($fl !== '' && strpos($fl, '/') === false) $out['focal'] = $fl . 'mm';
    }

    // ISO can arrive as an array (one entry per sensor reading) — take the first.
    $iso = $d['ISOSpeedRatings'] ?? '';
    if (is_array($iso)) $iso = reset($iso);
    if ($iso !== '' && $iso !== null && $iso !== false) $out['iso'] = (string)$iso;

    // COMPUTED gives the pretty "f/2.8" form — the same one core stores.
    if (!empty($d['COMPUTED']['ApertureFNumber'])) {
        $out['aperture'] = (string)$d['COMPUTED']['ApertureFNumber'];
    }
    if (!empty($d['ExposureTime'])) $out['shutter'] = (string)$d['ExposureTime'];
    if (isset($d['Flash']))         $out['flash']   = ((int)$d['Flash'] & 1) ? 'Yes' : 'No';

    return $out;
}
}

/**
 * Overlay an editor's form fields onto the STORED img_exif, preserving every key
 * the form does not own.
 *
 * img_exif is not just the seven fields the edit form shows. It also carries
 * latitude/longitude (imported photo locations), film, and anything a future
 * importer adds. Rebuilding the array from the form alone — which smack-edit.php
 * and smack-swap.php both did — silently deleted the operator's GPS coordinates
 * every time a photo was saved. Location data is PRESERVED by policy: the tool
 * does not get to decide what metadata survives (SECAUDIT 040 section 6).
 *
 * smack-edit-carousel.php already had this right; this is that rule, named, so
 * the next editor to be written inherits it instead of rediscovering the bug.
 *
 * @param array $existing decoded img_exif as currently stored
 * @param array $form     the fields this editor owns
 */
if (!function_exists('snap_exif_merge_edit')) {
function snap_exif_merge_edit(array $existing, array $form): array {
    return array_merge($existing, $form);
}
}

/**
 * FILL-ONLY merge of display EXIF into an existing img_exif array.
 *
 * Returns the merged array, or NULL when there is nothing to add (so the caller
 * can skip the UPDATE entirely). The rules, in order of importance:
 *
 *   1. A value already present is NEVER overwritten. smack-edit.php lets the
 *      operator hand-enter camera/lens/film, and a scanned film frame has no
 *      EXIF in the file at all — clobbering would destroy exactly the metadata
 *      that was typed in by hand.
 *   2. Nothing is ever REMOVED. Unknown keys, latitude/longitude and film ride
 *      through untouched.
 *   3. The file wins over the legacy mis-keyed value when both exist.
 *   4. 'shutter' has NO legacy fallback on purpose. FLKR FCKR rounded
 *      ExposureTime to two decimals before storing it, so 1/125 became 0.01 and
 *      1/1000 became 0.0. That precision is gone; reconstructing "1/100" from it
 *      would be inventing a number. Aperture survives the same rounding intact
 *      (2.8 is still 2.8), so it does map across.
 *
 * @param array $cur       decoded img_exif as stored
 * @param array $from_file output of snap_exif_display_from_file()
 */
if (!function_exists('snap_exif_fill_missing')) {
function snap_exif_fill_missing(array $cur, array $from_file): ?array {
    // The seven fields the skins read. Anything else is left exactly as found.
    $display_keys = ['camera', 'lens', 'focal', 'iso', 'aperture', 'shutter', 'flash'];

    // Pillow's tag names, as FLKR FCKR wrote them before the key-name fix.
    $legacy = [
        'camera' => 'Model',
        'lens'   => 'LensModel',
        'focal'  => 'FocalLength',
        'iso'    => 'ISOSpeedRatings',
        'flash'  => 'Flash',
    ];

    $new     = $cur;
    $changed = false;

    foreach ($display_keys as $k) {
        if (trim((string)($cur[$k] ?? '')) !== '') continue;   // rule 1

        if (!empty($from_file[$k])) {                          // rule 3
            $new[$k] = $from_file[$k];
            $changed = true;
            continue;
        }

        if ($k === 'aperture') {
            $fn = trim((string)($cur['FNumber'] ?? ''));
            if ($fn !== '' && is_numeric($fn)) {
                $new['aperture'] = 'f/' . rtrim(rtrim($fn, '0'), '.');
                $changed = true;
            }
            continue;
        }

        if (isset($legacy[$k])) {
            $val = trim((string)($cur[$legacy[$k]] ?? ''));
            if ($val === '') continue;
            if ($k === 'camera')     $val = strtoupper($val);
            elseif ($k === 'flash')  $val = ((int)$val & 1) ? 'Yes' : 'No';
            elseif ($k === 'focal' && is_numeric($val)) $val = rtrim(rtrim($val, '0'), '.') . 'mm';
            $new[$k] = $val;
            $changed = true;
        }
    }

    return $changed ? $new : null;
}
}

// ===== SNAPSMACK EOF =====
