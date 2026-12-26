<?php
/**
 * SNAPSMACK - GramOfSmack Post Composer
 *
 * Posting page for GramOfSmack (mode 2.0 / The Grid) installs.
 * Invoked automatically when the active skin's manifest declares
 * 'post_page' => 'gram'. Also accessible directly for testing.
 *
 * Supports single-image, carousel (up to 10 images), and panorama posts.
 * Writes to snap_posts + snap_post_images (same schema as smack-post-carousel.php).
 * Intentionally stripped of EXIF panels and frame style controls — those
 * are skin-admin concerns, not per-post concerns in GramOfSmack.
 *
 * GRAMOFSMACK uses this file. SmackOneOut uses smack-post-solo.php.
 * SmackTalk uses smack-post-long.php.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once 'core/auth-smack.php';
require_once 'core/app-mode.php';
require_once 'core/palette-extract.php';
require_once 'core/snap-tags.php';
require_once 'core/alt-text.php';
// SS-1422: the thumbnail sizes, with the fallback core/constants.php cannot
// give a site that updates (it is a protected path).
require_once __DIR__ . '/core/thumb-generator.php';
require_once __DIR__ . '/core/image-icc.php';

set_time_limit(600);
ini_set('memory_limit', '512M');

require_once __DIR__ . '/core/thumb-generator.php';   // t_/a_ + fediverse p_ bakes

$settings_stmt = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
$settings      = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
snapsmack_require_app_mode($settings, 'carousel');
$GLOBALS['SNAPSMACK_APP_COMPOSER'] = true;

$is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// =============================================================================
// POST HANDLER
// =============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['img_files'])) {

    $desc         = trim($_POST['desc']         ?? '');
    $status       = $_POST['img_status']        ?? 'published';
    $post_type    = $_POST['post_type']         ?? 'single';
    $pano_rows    = max(1, min(3, (int)($_POST['panorama_rows'] ?? 1)));
    $allow_cmt    = (int)($_POST['allow_comments']  ?? 1);
    $allow_dl     = (int)($_POST['allow_download']  ?? 0);
    $dl_url       = trim($_POST['download_url'] ?? '');
    $manual_tags  = trim($_POST['tags'] ?? '');
    // FEDIVERSE (0.7.367): per-post federation toggle. Default ENABLED (eligible
    // to push); in MANUAL push mode the post still waits for a deliberate push.
    $fedi_enabled = ((string)($_POST['fedi_enabled'] ?? '1') === '0') ? 0 : 1;

    // GramOfSmack has no per-post title (classic IG). Slug is timestamp-based,
    // matching the importer's ig-<ts> convention; caption + tags drive discovery.
    $slug_base = 'ig-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);

    // Per-image styling arrays (parallel to img_files[], in strip order). Each
    // image is decided individually: either square-cropped (fill) or fit inside
    // the 1:1 panel with an optional matte / border / shadow.
    $st_crop   = $_POST['crop_mode']        ?? [];
    $st_size   = $_POST['img_size_pct']     ?? [];
    $st_bpx    = $_POST['img_border_px']    ?? [];
    $st_bcol   = $_POST['img_border_color'] ?? [];
    $st_bg     = $_POST['img_bg_color']     ?? [];
    $st_shadow = $_POST['img_shadow']       ?? [];
    // Per-image square-crop framing (focal point % + zoom %). Available for every
    // image regardless of fit/fill — drives where the square thumbnail is cut.
    $st_fx     = $_POST['img_focus_x']      ?? [];
    $st_fy     = $_POST['img_focus_y']      ?? [];
    $st_zoom   = $_POST['img_zoom']         ?? [];
    // "Post separately" flag: a flagged image is created as its OWN single post
    // instead of joining the carousel stack.
    $st_split  = $_POST['img_split']        ?? [];
    $st_alt    = $_POST['img_alt']          ?? [];   // per-image accessibility ALT
    // Shared GRAMOFSMACK metadata contract used by SYBU and the CMS composer.
    // Orientation accepts auto or the stored numeric classes (0/1/2); colour
    // mode accepts the canonical color/bw values.
    $st_orient = $_POST['orientation_override'] ?? [];
    $st_color  = $_POST['color_mode']           ?? [];

    $hexok = function ($v, $def) {
        return (is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v)) ? $v : $def;
    };
    $img_style_at = function ($i) use ($st_crop,$st_size,$st_bpx,$st_bcol,$st_bg,$st_shadow,$st_fx,$st_fy,$st_zoom,$st_split,$hexok) {
        $crop = (($st_crop[$i] ?? 'fit') === 'fill') ? 'fill' : 'fit';
        return [
            'crop'   => $crop,
            'size'   => max(10, min(100, (int)($st_size[$i]   ?? 100))),
            'bpx'    => max(0,  min(50,  (int)($st_bpx[$i]    ?? 0))),
            'bcol'   => $hexok($st_bcol[$i] ?? '', '#000000'),
            'bg'     => $hexok($st_bg[$i]   ?? '', '#ffffff'),
            'shadow' => max(0,  min(3,   (int)($st_shadow[$i] ?? 0))),
            'fx'     => max(0,  min(100, (int)($st_fx[$i]   ?? 50))),
            'fy'     => max(0,  min(100, (int)($st_fy[$i]   ?? 50))),
            'zoom'   => max(100,min(300, (int)($st_zoom[$i] ?? 100))),
            'split'  => !empty($st_split[$i]) ? 1 : 0,
        ];
    };

    // Defensive: ensure the per-image crop column exists (canonical adds it on
    // update; this catches an install caught mid-migration). Pure structural add.
    try {
        $pdo->exec("ALTER TABLE snap_post_images
                    ADD COLUMN IF NOT EXISTS img_crop_mode
                    ENUM('fit','fill') NOT NULL DEFAULT 'fit' AFTER img_shadow");
    } catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }
    try {
        $pdo->exec("ALTER TABLE snap_images
                    ADD COLUMN IF NOT EXISTS img_color_mode VARCHAR(10) NOT NULL DEFAULT ''");
    } catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }
    // Per-image square-crop focal point + zoom (canonical adds these on update;
    // defensive add here catches an install mid-migration). Pure structural.
    try {
        $pdo->exec("ALTER TABLE snap_post_images
                    ADD COLUMN IF NOT EXISTS img_focus_x TINYINT UNSIGNED NOT NULL DEFAULT 50,
                    ADD COLUMN IF NOT EXISTS img_focus_y TINYINT UNSIGNED NOT NULL DEFAULT 50,
                    ADD COLUMN IF NOT EXISTS img_zoom    SMALLINT UNSIGNED NOT NULL DEFAULT 100");
    } catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }

    // Defensive: the carousel-styling + fediverse-push columns on snap_posts.
    // Canonical carries them all, but an install whose schema never synced is
    // missing them — and unlike the snap_post_images adds above, these had NO
    // belt-and-suspenders add here. The manual gram INSERT sets every one of
    // them, so a single missing column ("Unknown column …") killed the whole
    // post, while the batch/import path (which omits fedi_enabled and the
    // styling columns) kept working. Pure structural adds; match canonical.
    try {
        $pdo->exec("ALTER TABLE snap_posts
                    ADD COLUMN IF NOT EXISTS panorama_rows     tinyint          NOT NULL DEFAULT 1,
                    ADD COLUMN IF NOT EXISTS post_img_size_pct tinyint unsigned NOT NULL DEFAULT 100,
                    ADD COLUMN IF NOT EXISTS post_border_px    tinyint unsigned NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS post_border_color char(7)          NOT NULL DEFAULT '#000000',
                    ADD COLUMN IF NOT EXISTS post_bg_color     char(7)          NOT NULL DEFAULT '#ffffff',
                    ADD COLUMN IF NOT EXISTS post_shadow       tinyint unsigned NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS fedi_enabled      tinyint(1)       NOT NULL DEFAULT 1,
                    ADD COLUMN IF NOT EXISTS fedi_pushed_at    datetime         DEFAULT NULL,
                    ADD COLUMN IF NOT EXISTS fedi_published_at datetime         DEFAULT NULL");
    } catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }

    $raw_date  = $_POST['img_date'] ?? '';
    // $post_date = the image's DATE TAKEN (display-only — never drives order).
    $post_date = !empty($raw_date) ? str_replace('T', ' ', $raw_date) : date('Y-m-d H:i:s');
    // $posted_at = when the post entered the site. THIS stamps snap_posts.created_at;
    // it is never derived from img_date (that contamination broke feed ordering).
    $posted_at = date('Y-m-d H:i:s');

    // Image settings from site config
    require_once __DIR__ . '/core/image-limits.php';
    [$max_w, $max_h] = snapsmack_upload_size_limits($settings);
    $jpeg_q = (int)($settings['jpeg_quality']         ?? 85);

    // Process each uploaded file
    $processed_images = [];
    $errors           = [];
    $files_count      = count($_FILES['img_files']['tmp_name']);

    // Cap at 10 images
    $files_count = min($files_count, 10);

    // Belt-and-suspenders: guarantee the ALT column exists on older installs.
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_alt VARCHAR(500) NULL");

    for ($i = 0; $i < $files_count; $i++) {
        if ($_FILES['img_files']['error'][$i] !== UPLOAD_ERR_OK) {
            $errors[] = 'File ' . ($i + 1) . ': upload error code ' . $_FILES['img_files']['error'][$i];
            continue;
        }

        $tmp_name  = $_FILES['img_files']['tmp_name'][$i];
        $orig_name = $_FILES['img_files']['name'][$i];
        $mime      = mime_content_type($tmp_name);

        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'])) {
            $errors[] = 'File ' . ($i + 1) . ': unsupported type ' . $mime;
            continue;
        }

        $file_ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
        $img_slug = $files_count > 1 ? $slug_base . '-' . ($i + 1) : $slug_base;

        $rel_dir        = 'img_uploads/' . date('Y') . '/' . date('m');
        $full_dir       = __DIR__ . '/' . $rel_dir;
        $thumb_dir_full = $full_dir . '/thumbs';

        if (!is_dir($full_dir))       mkdir($full_dir,       0755, true);
        if (!is_dir($thumb_dir_full)) mkdir($thumb_dir_full, 0755, true);

        $new_file_name = $img_slug . '.' . $file_ext;
        $target_path   = $full_dir . '/' . $new_file_name;
        $db_path       = $rel_dir  . '/' . $new_file_name;

        // SS-1151 (PM 13292): the shared admission check before this page stores
        // the file -- real JPEG/PNG/WebP/GIF content, at most 16 MP. This page's
        // own allowed types still apply as before.
        require_once __DIR__ . '/core/image-admit.php';
        $gram_admit = snapsmack_image_admit($tmp_name);
        if (empty($gram_admit['ok'])) {
            $errors[] = 'File ' . ($i + 1) . ': ' . $gram_admit['error'];
            continue;
        }
        if (!move_uploaded_file($tmp_name, $target_path)) {
            $errors[] = 'File ' . ($i + 1) . ': failed to move uploaded file.';
            continue;
        }

        // --- IMAGE PROCESSING ---
        list($orig_w, $orig_h) = getimagesize($target_path);

        $src = null;
        if ($mime === 'image/jpeg') $src = imagecreatefromjpeg($target_path);
        elseif ($mime === 'image/png')  $src = imagecreatefrompng($target_path);
        elseif ($mime === 'image/webp') $src = imagecreatefromwebp($target_path);

        $db_thumb_square = null;
        $db_thumb_aspect = null;
        $db_checksum     = null;
        $palette_json    = null;

        $icc = snap_icc_read($target_path, $mime);
        if ($src) {
            // --- IMAGE-ENGINE TOGGLES ---
            // Size + compression are the user's to set; either can be turned OFF to pass
            // the original through untouched. Spec:
            // _spec/image-pipeline-config-and-hub-push-spec-v0_1.md.
            $resize_enabled     = (($settings['image_resize_enabled']     ?? '1') !== '0');
            $recompress_enabled = (($settings['image_recompress_enabled'] ?? '1') !== '0');

            // Orientation — rotate the in-memory copy so thumbnails are upright; only bake
            // into the file when we already have to encode (resize below).
            $rotated = false;
            if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                $exif_orient = @exif_read_data($target_path, 'IFD0');
                $orientation = $exif_orient ? ($exif_orient['Orientation'] ?? 1) : 1;
                if ($orientation == 3)     { $src = imagerotate($src, 180, 0); $rotated = true; }
                elseif ($orientation == 6) { $src = imagerotate($src, -90, 0); $rotated = true; }
                elseif ($orientation == 8) { $src = imagerotate($src, 90, 0);  $rotated = true; }
            }

            $orig_w = imagesx($src);
            $orig_h = imagesy($src);

            // Conditional resize (honours the resize toggle)
            $d_w = $orig_w;
            $d_h = $orig_h;
            $needs_resize = false;
            if ($resize_enabled) {
                if ($orig_w >= $orig_h && $orig_w > $max_w) {
                    $d_w = $max_w; $d_h = round($orig_h * ($max_w / $orig_w)); $needs_resize = true;
                } elseif ($orig_h > $orig_w && $orig_h > $max_h) {
                    $d_h = $max_h; $d_w = round($orig_w * ($max_h / $orig_h)); $needs_resize = true;
                }
            }

            // Encode quality: user's setting, or max quality when recompression is off but a
            // resize/rotation forces an encode anyway (never refuse).
            $enc_q = $recompress_enabled ? $jpeg_q : 95;

            if ($needs_resize) {
                $d_img = imagecreatetruecolor($d_w, $d_h);
                if ($mime === 'image/png' || $mime === 'image/webp') {
                    imagealphablending($d_img, false);
                    imagesavealpha($d_img, true);
                }
                imagecopyresampled($d_img, $src, 0, 0, 0, 0, $d_w, $d_h, $orig_w, $orig_h);
                if (!snap_icc_encode($d_img, $target_path, $mime, $mime === 'image/png' ? 8 : $enc_q, $icc)) {
                    unlink($target_path);
                    $errors[] = 'File ' . ($i + 1) . ': ' . 'Could not save the processed photograph.';
                    continue;
                }
                $src = $d_img;              // resized copy drives thumbnail generation
                $orig_w = $d_w; $orig_h = $d_h;
            } elseif ($rotated) {
                // No resize, but the pixels were physically rotated → bake it in.
                if (!snap_icc_encode($src, $target_path, $mime, $mime === 'image/png' ? 8 : $enc_q, $icc)) {
                    unlink($target_path);
                    $errors[] = 'File ' . ($i + 1) . ': ' . 'Could not save the processed photograph.';
                    continue;
                }
            }
            // else: pass-through — original bytes untouched.

            // Square thumbnail (t_) — focal-point + zoom crop (per-image).
            // Defaults (fx=50,fy=50,zoom=100) reproduce the old centre crop.
            $_st      = $img_style_at($i);
            $sq_size  = 400;
            $sq_thumb = imagecreatetruecolor($sq_size, $sq_size);
            $min_dim  = (int)round(min($orig_w, $orig_h) / ($_st['zoom'] / 100));
            if ($min_dim < 1) $min_dim = 1;
            $off_x    = (int)round(($orig_w - $min_dim) * ($_st['fx'] / 100));
            $off_y    = (int)round(($orig_h - $min_dim) * ($_st['fy'] / 100));
            $off_x    = max(0, min($orig_w - $min_dim, $off_x));
            $off_y    = max(0, min($orig_h - $min_dim, $off_y));
            if ($mime === 'image/png' || $mime === 'image/webp') {
                imagealphablending($sq_thumb, false); imagesavealpha($sq_thumb, true);
            }
            imagecopyresampled($sq_thumb, $src, 0, 0, $off_x, $off_y, $sq_size, $sq_size, $min_dim, $min_dim);
            $t_path = $thumb_dir_full . '/t_' . $new_file_name;
            snap_icc_encode($sq_thumb, $t_path, $mime, $mime === 'image/png' ? 8 : ($mime === 'image/jpeg' ? 82 : 78), $icc);
            $db_thumb_square = $rel_dir . '/thumbs/t_' . $new_file_name;

            // Aspect thumbnail (a_)
            // SS-1422: the library-wide long side, as every other uploader has used
            // since 30 July 2026 (f52156d46). This page was the one left at 400.
            $al = SNAPSMACK_THUMB_ASPECT_LONG;
            if ($orig_w >= $orig_h) { $a_w = $al; $a_h = round($orig_h * ($al / $orig_w)); }
            else                    { $a_h = $al; $a_w = round($orig_w * ($al / $orig_h)); }
            if ($orig_w < $al && $orig_h < $al) { $a_w = $orig_w; $a_h = $orig_h; }
            $a_thumb = imagecreatetruecolor($a_w, $a_h);
            if ($mime === 'image/png' || $mime === 'image/webp') {
                imagealphablending($a_thumb, false); imagesavealpha($a_thumb, true);
            }
            imagecopyresampled($a_thumb, $src, 0, 0, 0, 0, $a_w, $a_h, $orig_w, $orig_h);
            $a_path = $thumb_dir_full . '/a_' . $new_file_name;
            snap_icc_encode($a_thumb, $a_path, $mime, $mime === 'image/png' ? 8 : ($mime === 'image/jpeg' ? 82 : 78), $icc);
            $db_thumb_aspect = $rel_dir . '/thumbs/a_' . $new_file_name;


            $db_checksum  = hash_file('sha256', $target_path);
            $palette      = snapsmack_extract_palette($target_path, 5);
            $palette_json = !empty($palette) ? json_encode(['palette' => $palette]) : null;
        }

        // Orientation class
        $auto_orient = 0;
        if ($orig_w == $orig_h)    $auto_orient = 2;
        elseif ($orig_h > $orig_w) $auto_orient = 1;

        $orient_raw = strtolower(trim((string)($st_orient[$i] ?? 'auto')));
        $orient_map = ['0' => 0, 'landscape' => 0, '1' => 1, 'portrait' => 1, '2' => 2, 'square' => 2];
        $img_orient = array_key_exists($orient_raw, $orient_map) ? $orient_map[$orient_raw] : $auto_orient;
        $color_mode = snap_normalize_color_mode($st_color[$i] ?? '');

        // Insert snap_images record (no EXIF data in gram mode)
        $img_alt_val = snap_sanitize_alt($st_alt[$i] ?? '');   // per-image ALT
        $img_stmt = $pdo->prepare("
            INSERT INTO snap_images (
                img_title, img_slug, img_file, img_description, img_alt,
                img_status, img_date, img_orientation, img_width, img_height, img_color_mode,
                allow_comments, allow_download, download_url,
                img_thumb_square, img_thumb_aspect, img_checksum, img_display_options
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $img_stmt->execute([
            '', $img_slug, $db_path, $desc, $img_alt_val,
            $status, $post_date, $img_orient, $orig_w, $orig_h, $color_mode,
            $allow_cmt, $allow_dl, $dl_url,
            $db_thumb_square, $db_thumb_aspect, $db_checksum, $palette_json,
        ]);

        $processed_images[] = [
            'image_id'      => (int)$pdo->lastInsertId(),
            'sort_position' => $i,
            'style'         => $img_style_at($i),
        ];

        gc_collect_cycles();
    }

    if (empty($processed_images)) {
        $err_msg = 'TRANSMISSION_FAILURE: no images processed.';
        if (!empty($errors)) $err_msg .= ' ' . implode(' ', $errors);
        if ($is_ajax) { echo $err_msg; exit; }
        $msg = $err_msg;
    } else {
        // Partition: images flagged "post separately" each become their OWN
        // single post; the rest form the main post (carousel, or single if one).
        $group   = [];
        $singles = [];
        foreach ($processed_images as $img) {
            if (!empty($img['style']['split'])) $singles[] = $img;
            else                                $group[]   = $img;
        }

        // Shared creator: one snap_posts row + its pivot rows from a list of
        // processed images (in order). Returns the new post id.
        $make_post = function (array $images, string $ptype, int $rows) use (
            $pdo, $desc, $status, $posted_at, $allow_cmt, $allow_dl, $dl_url, $manual_tags, $fedi_enabled
        ) {
            $imgs = array_values($images);
            $slug = 'ig-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
            $pdo->prepare("
                INSERT INTO snap_posts
                    (title, slug, description, post_type, status, created_at,
                     allow_comments, allow_download, download_url, panorama_rows,
                     post_img_size_pct, post_border_px, post_border_color,
                     post_bg_color, post_shadow, fedi_enabled)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 100, 0, '#000000', '#ffffff', 0, ?)
            ")->execute(['', $slug, $desc, $ptype, $status, $posted_at,
                         $allow_cmt, $allow_dl, $dl_url, $rows, $fedi_enabled]);
            $pid = (int)$pdo->lastInsertId();

            $pi = $pdo->prepare("
                INSERT INTO snap_post_images
                    (post_id, image_id, sort_position, is_cover,
                     img_size_pct, img_border_px, img_border_color, img_bg_color,
                     img_shadow, img_crop_mode, img_focus_x, img_focus_y, img_zoom)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $up = $pdo->prepare("UPDATE snap_images SET post_id = ? WHERE id = ?");
            foreach ($imgs as $pos => $img) {
                $s = $img['style'];
                if ($s['crop'] === 'fill') {
                    $pi->execute([$pid, $img['image_id'], $pos, ($pos === 0 ? 1 : 0),
                                  100, 0, '#000000', '#ffffff', 0, 'fill', $s['fx'], $s['fy'], $s['zoom']]);
                } else {
                    $pi->execute([$pid, $img['image_id'], $pos, ($pos === 0 ? 1 : 0),
                                  $s['size'], $s['bpx'], $s['bcol'], $s['bg'], $s['shadow'], 'fit', $s['fx'], $s['fy'], $s['zoom']]);
                }
                $up->execute([$pid, $img['image_id']]);

                // Fediverse bake (p_): curated square render at post time, so
                // federation ships the tile look, never the raw file.
                if (function_exists('snapsmack_generate_fedi_bake')) {
                    $img_file = $pdo->query("SELECT img_file FROM snap_images WHERE id = " . (int)$img['image_id'])->fetchColumn();
                    if ($img_file) {
                        $bake_style = ($s['crop'] === 'fill')
                            ? ['size_pct' => 100, 'border_px' => 0]
                            : ['size_pct' => (int)$s['size'], 'border_px' => (int)$s['bpx'],
                               'border_color' => (string)$s['bcol'], 'bg_color' => (string)$s['bg']];
                        snapsmack_generate_fedi_bake($img_file, __DIR__, $bake_style,
                            (int)$s['fx'], (int)$s['fy'], (int)$s['zoom'],
                            metadataPdo: $pdo, imageId: (int)$img['image_id']);
                    }
                }
            }
            // Tags from caption + manual tags, applied to this post's cover image.
            snap_sync_tags($pdo, $imgs[0]['image_id'], $desc . ' ' . $manual_tags);
            return $pid;
        };

        // Main post from the grouped images (downgrade to single if only one).
        if (!empty($group)) {
            $main_type = (count($group) === 1) ? 'single' : $post_type;
            $make_post($group, $main_type, $pano_rows);
        }
        // Each "post separately" image → its own single post.
        foreach ($singles as $simg) {
            $make_post([$simg], 'single', 1);
        }

        // New content is live — flush the page cache so it appears immediately.
        require_once __DIR__ . '/core/page-cache.php';
        page_cache_purge_all();
        if (($settings['fediverse_enabled'] ?? '0') === '1') {
            require_once __DIR__ . '/core/fediverse-kick.php';
            sv_kick_delivery();
        }

        if ($is_ajax) { echo 'success'; exit; }
        header('Location: smack-manage.php?msg=TRANSMISSION_LIVE');
        exit;
    }
}

// =============================================================================
// PAGE RENDER
// =============================================================================

$page_title = "New Post";
include 'core/admin-header.php';
include 'core/sidebar.php';

// Instant Camera tile aspect (e.g. "1/1") — empty unless that skin is active.
// Handed to ss-engine-gram-post.js via a data attribute on the form (no inline JS).
$ic_aspect = '';
if (($settings['active_skin'] ?? '') === 'instant-camera') {
    $_ic_fmt = $settings['instant-camera__ic_format'] ?? 'instax_square';
    $_ic_map = ['polaroid'=>'79/97','sx70'=>'1/1','go'=>'47/60','instax_mini'=>'62/46','instax_wide'=>'99/62','instax_square'=>'1/1'];
    if ($_ic_fmt === 'custom') {
        $_ic_raw = trim($settings['instant-camera__ic_custom_ratio'] ?? '1:1');
        $ic_aspect = (preg_match('/^\s*(\d{1,4})\s*[:\/xX]\s*(\d{1,4})\s*$/', $_ic_raw, $_m) && (int)$_m[2] > 0)
                   ? ((int)$_m[1] . '/' . (int)$_m[2]) : '1/1';
    } else {
        $ic_aspect = $_ic_map[$_ic_fmt] ?? '1/1';
    }
}
?>
<link rel="stylesheet" href="assets/css/ss-gram-pwa-composer.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">

<div class="main gram-composer">
    <div class="header-row header-row--ruled">
        <div>
            <span class="gram-composer-kicker">GRAMOFSMACK COMPOSER</span>
            <h2>MAKE A NEW POST</h2>
            <p class="gram-composer-lede">Choose up to ten photographs, set the order, then add the words.</p>
        </div>
        <div class="header-actions">
            <span class="dim text-12 ls-1">GRAMOFSMACK</span>
        </div>
    </div>

    <?php if (!empty($msg)): ?>
        <div class="alert alert-error"><?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <div id="gp-error" class="alert alert-error" hidden></div>

    <style>
    /* The caption is now the first field in the left column (the POST TYPE
       selector was removed), so the description wrapper's default 20px top
       margin became dead space above the box. Zero it here, gram-poster only. */
    .post-col-left .post-description-wrap { margin-top: 0; }

    /* Per-image styling panel under each strip thumbnail. */
    .gp-style { margin-top:8px; padding:8px;
        background:rgba(255,255,255,0.03);
        border:1px solid var(--border-color,#333); border-radius:4px;
        font-size:11px; line-height:1.2; }
    .gp-sqr { display:flex; align-items:center; gap:6px; cursor:pointer;
        font-weight:600; letter-spacing:.4px; margin-bottom:6px; }
    .gp-sqr input { cursor:pointer; }
    .gp-fit { display:flex; flex-direction:column; gap:5px; }
    .gp-ctl { display:flex; align-items:center; gap:6px; }
    .gp-ctl > span { flex:0 0 44px; opacity:.7; }
    .gp-ctl input[type=range] { flex:1; min-width:0; }
    /* Editable size/border read-out — color:inherit so the value is readable
       in every admin theme (the greyscale theme was rendering it invisible). */
    .gp-ctl input[type=number] { flex:0 0 54px; width:54px; text-align:right;
        font-family:monospace; color:inherit; background:rgba(127,127,127,.12);
        border:1px solid rgba(127,127,127,.4); border-radius:3px; padding:2px 4px;
        -moz-appearance:textfield; }
    .gp-ctl > b { flex:0 0 36px; text-align:right; font-family:monospace;
        font-weight:400; opacity:.85; }
    .gp-ctl-row { gap:12px; }
    .gp-swatch { display:flex; align-items:center; gap:5px; cursor:pointer; opacity:.8; }
    .gp-swatch input[type=color] { width:24px; height:20px; border:none;
        background:none; padding:0; cursor:pointer; }
    .gp-shadow { flex:1; min-width:0; }
    .gp-meta { display:grid; grid-template-columns:repeat(2,minmax(0,1fr));
        gap:10px 12px; margin-top:12px; padding-top:12px;
        border-top:1px solid var(--border-color,#333); }
    .gp-meta-heading { grid-column:1/-1; font-size:10px; font-weight:800;
        letter-spacing:.12em; text-transform:uppercase; opacity:.72; }
    .gp-meta-field { display:flex !important; flex-direction:column; gap:6px;
        min-width:0; margin:0 !important; }
    .gp-meta-field > span { font-size:10px; font-weight:700; letter-spacing:.07em;
        text-transform:uppercase; opacity:.68; }
    .gp-meta-field input, .gp-meta-field select { width:100%; min-width:0;
        box-sizing:border-box; }
    .gp-meta-wide { grid-column:1/-1; }

    @media (max-width: 560px) {
        .gp-meta { grid-template-columns:1fr; }
        .gp-meta-heading, .gp-meta-wide { grid-column:1; }
    }

    /* ---------------------------------------------------------------------
       UPLOAD STRIP — drop zone + preview thumbnails. These .cp-* classes were
       referenced by the markup/JS but defined in no stylesheet, so dropped
       images rendered at full natural size and overflowed the page. Scoped
       here (page-local) so it can't affect any other admin screen.
       --------------------------------------------------------------------- */
    /* Compact drop BAR — once an image is dropped you want to SEE it, not aim at
       a giant target. Slim horizontal bar; the previews below do the heavy work. */
    .cp-drop-zone { display:flex; flex-direction:row; align-items:center;
        justify-content:center; gap:12px; flex-wrap:wrap; padding:12px 18px;
        cursor:pointer; text-align:center;
        border:2px dashed var(--border-color,#3a3a3a); border-radius:8px;
        background:rgba(255,255,255,0.02);
        transition:border-color .15s, background .15s; }
    .cp-drop-zone:hover, .cp-drop-zone.is-over { border-color:var(--accent,#b6ff1a);
        background:rgba(255,255,255,0.04); }
    .cp-drop-icon { font-size:22px; line-height:1; opacity:.55; }
    .cp-drop-label { margin:0; font-weight:600; letter-spacing:.5px; font-size:13px; }
    .cp-drop-sub { margin:0; font-size:11px; }

    /* LARGE preview panels — each renders the 1:1 grid tile as it will publish:
       fill = IG square crop (cover); fit = image at size% inside the matte panel
       with optional border + drop shadow. The per-image controls sit beneath. */
    .cp-strip { display:flex; flex-wrap:wrap; gap:18px; margin-top:16px; }
    .cp-strip:empty { margin-top:0; }
    .cp-strip-item { width:420px; flex:0 0 420px; max-width:100%; padding:10px;
        background:rgba(255,255,255,0.03);
        border:1px solid var(--border-color,#333); border-radius:6px;
        cursor:grab; transition:opacity .15s, border-color .15s, transform .1s; }
    .cp-strip-item.is-dragging { opacity:.4; cursor:grabbing; }
    .cp-strip-item.drag-over { border-color:var(--accent,#b6ff1a);
        transform:translateY(-2px); }

    /* Square tile with a visible border so the grid-tile edge is always shown —
       lets you judge the matte margin even when the matte colour matches the page.
       At 100% the image meets this border on its long axis. */
    .cp-thumb-wrap { position:relative; width:100%; aspect-ratio:1/1; box-sizing:border-box;
        border-radius:4px; overflow:hidden; background:#111;
        border:1px solid rgba(120,120,120,.55);
        display:flex; align-items:center; justify-content:center; }
    .cp-thumb { display:block; max-width:100%; max-height:100%; transition:transform .15s; }

    /* 90° orientation controls */
    .cp-rot-row { display:flex; gap:6px; justify-content:center; margin-top:6px; }
    .cp-rot-btn { width:30px; height:26px; padding:0; line-height:24px; font-size:15px;
        cursor:pointer; border:1px solid rgba(127,127,127,.4); border-radius:4px;
        background:rgba(127,127,127,.12); color:inherit; }
    .cp-rot-btn:hover { background:rgba(127,127,127,.25); }

    /* Theme-neutral dark pill + white text — reads on any admin theme
       (greyscale included) and over any photo, no accent-colour clash. */
    .cp-cover-badge { position:absolute; top:5px; left:5px; z-index:2;
        font-size:9px; font-weight:700; letter-spacing:.6px; padding:2px 6px;
        border-radius:3px; background:rgba(0,0,0,.72); color:#fff;
        box-shadow:0 1px 2px rgba(0,0,0,.35); }
    .cp-pos-badge { position:absolute; bottom:5px; right:5px; z-index:2;
        font-size:10px; font-weight:600; min-width:18px; text-align:center;
        padding:1px 5px; border-radius:10px; background:rgba(0,0,0,.7);
        color:#fff; }
    .cp-remove-btn { position:absolute; top:4px; right:4px; z-index:3;
        width:22px; height:22px; padding:0; line-height:20px; text-align:center;
        font-size:12px; border:none; border-radius:50%; cursor:pointer;
        background:rgba(0,0,0,.65); color:#fff; opacity:0; transition:opacity .15s; }
    .cp-thumb-wrap:hover .cp-remove-btn { opacity:1; }
    .cp-remove-btn:hover { background:#c0392b; }

    .cp-item-label { margin-top:6px; font-size:11px; opacity:.7;
        white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

    /* ---------------------------------------------------------------------
       0.7.528 DESKTOP COMPOSER FIX — ss-gram-pwa-composer.css (a mobile/PWA
       stylesheet) styles `.gram-composer .form-action-row` as a STICKY, rounded,
       translucent floating bar. On the DESKTOP admin page that bar floated over
       the caption box + AI buttons and squeezed the status copy to zero width,
       and the fields picked up rounded corners nobody asked for. Restore the
       clean, square, inline desktop layout. Scoped to desktop widths (>=768px)
       so the mobile/PWA composer keeps its sticky bar. !important is required
       because the PWA rules (and the #gp-submit id) otherwise win the cascade.
       Verified live on smackmeup before shipping.
       --------------------------------------------------------------------- */
    @media (min-width: 768px) {
        .gram-composer .form-action-row {
            position: static !important; display: block !important;
            width: 100% !important; margin: 30px 0 0 !important; padding: 0 !important;
            background: none !important; border: none !important; border-radius: 0 !important;
            box-shadow: none !important; backdrop-filter: none !important;
        }
        .gram-composer .form-action-row .master-update-btn,
        .gram-composer #gp-submit { width: 100% !important; border-radius: 0 !important; }
        .gram-composer .gram-publish-copy {
            display: block !important; width: auto !important;
            margin-bottom: 10px !important; opacity: .7 !important;
        }
        .gram-composer textarea,
        .gram-composer input[type="text"],
        .gram-composer input[type="datetime-local"],
        .gram-composer select { border-radius: 0 !important; }
    }
    </style>

    <form id="gp-form" class="gram-composer-form" method="POST" enctype="multipart/form-data"
          data-ic-aspect="<?php echo htmlspecialchars($ic_aspect); ?>">

        <!-- =====================================================================
             SECTION 1: POST METADATA
             ===================================================================== -->
        <div class="box gram-composer-card gram-composer-card--details">
            <div class="gram-section-heading">
                <span class="gram-step">2</span>
                <div><h3>FINISH THE POST</h3><p>Caption it, then choose how it goes live.</p></div>
            </div>
            <div class="post-layout-grid">

                <div class="post-col-left">
                    <!-- All gram posts are carousel posts (spec: The Grid posting UI).
                         A single image auto-downgrades to 'single' in the handler.
                         Panorama splitting lives in the dedicated slicer tool, not
                         here — it was confusing inside the composer. -->
                    <input type="hidden" name="post_type" value="carousel">

                    <div class="lens-input-wrapper post-description-wrap">
                        <label>CAPTION</label>
                        <textarea data-post-prose id="desc" name="desc" autofocus
                                  placeholder="Write a caption… blank lines become paragraph breaks. #hashtags become tags."
                                  rows="8"></textarea>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>TAGS</label>
                        <input type="text" name="tags" placeholder="#street #toronto — space-separated">
                    </div>
                </div>

                <details class="post-col-right gram-advanced">
                    <summary><span>POST OPTIONS</span><small>Status, date, signals, downloads and federation</small></summary>
                    <div class="gram-advanced-grid">
                    <div class="lens-input-wrapper">
                        <label>STATUS</label>
                        <select name="img_status" class="full-width-select">
                            <option value="published">Published</option>
                            <option value="draft">Draft</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>TIMESTAMP</label>
                        <input type="datetime-local" name="img_date" class="full-width-select edit-timestamp"
                               onclick="this.showPicker()"
                               value="<?php echo date('Y-m-d\TH:i'); ?>">
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALLOW COMMENTS?</label>
                        <select name="allow_comments" class="full-width-select">
                            <option value="1">ENABLED</option>
                            <option value="0">DISABLED</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALLOW DOWNLOAD?</label>
                        <select name="allow_download" class="full-width-select">
                            <option value="0">DISABLED</option>
                            <option value="1">ENABLED</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>PUSH TO FEDIVERSE?</label>
                        <select name="fedi_enabled" class="full-width-select">
                            <option value="1">ENABLED</option>
                            <option value="0">DISABLED &mdash; keep this post off the fediverse</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>DOWNLOAD URL (EXTERNAL)</label>
                        <input type="text" name="download_url"
                               placeholder="Google Drive, Dropbox, etc.">
                    </div>
                    </div>
                </details>
            </div>
        </div>

        <!-- =====================================================================
             SECTION 2: IMAGE DROP ZONE + PREVIEW STRIP
             ===================================================================== -->
        <div class="box mt-30 gram-composer-card gram-composer-card--media">
            <div class="gram-section-heading gram-section-heading--split">
                <span class="gram-step">1</span>
                <div><h3>CHOOSE THE PHOTOS</h3><p>First photo becomes the grid cover. Drag to reorder.</p></div>
                <span id="gp-file-count" class="dim text-12 ls-1">
                    0 / 10 images
                </span>
            </div>

            <div id="gp-drop-zone" class="cp-drop-zone" data-snap-scaledown>
                <input type="file" id="gp-file-input" accept="image/jpeg,image/png,image/webp"
                       multiple class="d-none">
                <div class="cp-drop-icon">⊕</div>
                <p class="cp-drop-label">CHOOSE PHOTOS <span>or drop them here</span></p>
                <p class="cp-drop-sub dim">JPG · PNG · WebP &nbsp;·&nbsp; Up to 10 images per post</p>
            </div>

            <div id="gp-strip" class="cp-strip"></div>

            <p class="skin-desc-text gram-order-hint mt-12">
                Drag thumbnails to reorder. First image is the cover shown on the grid.
            </p>
        </div>

        <!-- =====================================================================
             SECTION 3: PROGRESS + SUBMIT
             ===================================================================== -->
        <div id="gp-progress-wrap" class="progress-container" hidden>
            <div id="gp-progress-bar" class="progress-bar"></div>
        </div>

        <div class="form-action-row">
            <div class="gram-publish-copy"><strong>READY WHEN YOU ARE</strong><span>Add at least one photograph to publish.</span></div>
            <button type="submit" id="gp-submit" class="master-update-btn" disabled>
                PUBLISH POST
            </button>
        </div>

    </form>
</div>

<script src="assets/js/ss-engine-admin-ui.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php if ($ic_aspect !== ''): ?>
<script src="<?php echo BASE_URL; ?>assets/js/ss-engine-scan-align.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php endif; ?>
<script src="assets/js/smack-post-paragraphs.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/ss-engine-gram-post.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<link rel="stylesheet" href="assets/css/ss-engine-ai-enrichment.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
<script src="assets/js/ss-engine-ai-enrichment.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
