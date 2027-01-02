<?php
/**
 * SNAPSMACK - Carousel Post Editor
 *
 * Edit page for carousel and single posts created via the post-layer schema.
 * Invoked automatically when the active skin's manifest declares
 * 'edit_page' => 'carousel' and smack-edit.php receives a valid ?id=.
 *
 * Resolves the incoming image ID to its parent snap_posts record, then
 * renders a full edit form for: post metadata, image reordering, per-image
 * EXIF overrides, cover selection, image removal, and adding new images.
 *
 * POST operations:
 *   - Updates snap_posts (title, description, status, date, panorama_rows,
 *     allow_comments, allow_download, download_url)
 *   - Rebuilds snap_post_cat_map and snap_post_album_map
 *   - Reorders snap_post_images.sort_position from sort_order[] array
 *   - Promotes cover via is_cover flag on snap_post_images
 *   - Removes images from snap_post_images (files/rows kept in snap_images)
 *   - Processes and attaches new uploaded images (full pipeline)
 *   - Updates per-image EXIF in snap_images.img_exif
 *
 * Requires: snap_posts, snap_post_images tables (migrate-posts.sql).
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




require_once 'core/auth-smack.php';
require_once 'core/palette-extract.php';
require_once 'core/snap-tags.php';
require_once 'core/alt-text.php';
require_once __DIR__ . '/core/image-icc.php';
// SS-1422: the thumbnail sizes, with the fallback core/constants.php cannot
// give a site that updates (it is a protected path).
require_once __DIR__ . '/core/thumb-generator.php';

// $id is already validated by smack-edit.php before this file is included.
// Resolve image ID → post ID.
$img_row = $pdo->prepare("SELECT post_id FROM snap_images WHERE id = ?");
$img_row->execute([$id]);
$post_id = (int)($img_row->fetchColumn() ?? 0);

if (!$post_id) {
    // A legacy standalone image belongs in the standard editor that delegated here.
    return false;
}

set_time_limit(600);
ini_set('memory_limit', '512M');

$settings_stmt = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
$settings      = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
$customize_level = $settings['tg_customize_level'] ?? 'per_grid';
require_once __DIR__ . '/core/image-limits.php';
[$max_w, $max_h] = snapsmack_upload_size_limits($settings);
$jpeg_q = (int)($settings['jpeg_quality']         ?? 85);

$msg  = '';
$errs = [];

// =============================================================================
// POST HANDLER
// =============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // GRAM/carousel-mode posts carry no title — don't force a placeholder when the
    // (hidden) title field isn't submitted.
    $title        = (($settings['site_mode'] ?? 'photoblog') === 'carousel')
                        ? trim($_POST['title'] ?? '')
                        : trim($_POST['title'] ?? 'Untitled Transmission');
    $desc         = trim($_POST['desc']            ?? '');
    $manual_tags  = trim($_POST['tags']            ?? '');
    $status       = $_POST['img_status']           ?? 'published';
    $pano_rows    = max(1, min(3, (int)($_POST['panorama_rows'] ?? 1)));
    $allow_cmt    = (int)($_POST['allow_comments'] ?? 1);

    // SS-1185 portfolio designation, through the shared component so this
    // editor and smack-post-long.php cannot drift. ABSENT IS NOT OFF: the
    // stored row goes in, so a submit without the fieldset leaves whatever
    // the API or the other editor set.
    require_once __DIR__ . '/core/portfolio-designation-controls.php';
    $pf_q = $pdo->prepare('SELECT portfolio_post, exclude_from_archive,
        exclude_from_search, exclude_from_feed, primary_album_id,
        primary_category_id FROM snap_posts WHERE id = ? LIMIT 1');
    $pf_q->execute([$post_id]);
    $pf = snap_portfolio_control_read($_POST, $pf_q->fetch(PDO::FETCH_ASSOC) ?: []);
    $allow_dl     = (int)($_POST['allow_download'] ?? 0);
    $dl_url       = trim($_POST['download_url']    ?? '');
    // FEDIVERSE (0.7.367): per-post federation toggle + fediverse date-LABEL
    // override (blank = use the post date; never changes remote row order).
    $fedi_enabled = ((string)($_POST['fedi_enabled'] ?? '1') === '0') ? 0 : 1;
    $fedi_pub_raw = trim($_POST['fedi_published_at'] ?? '');
    // Full-compat (0.7.393): profile pin + sensitive / content-warning.
    $is_pinned       = !empty($_POST['is_pinned'])    ? 1 : 0;
    $is_sensitive    = !empty($_POST['is_sensitive']) ? 1 : 0;
    $content_warning = substr(trim($_POST['content_warning'] ?? ''), 0, 255);
    $fedi_pub     = $fedi_pub_raw !== '' ? str_replace('T', ' ', $fedi_pub_raw) : null;
    $raw_date     = $_POST['img_date']             ?? '';
    $post_date    = !empty($raw_date) ? str_replace('T', ' ', $raw_date) : date('Y-m-d H:i:s');
    $sort_order   = $_POST['sort_order']           ?? [];      // array of image IDs in new order
    $cover_img_id = (int)($_POST['cover_image_id'] ?? 0);
    // A photo uploaded with this save has no id yet: it is named new:N, the Nth
    // of the uploaded files, both as the cover and in the order.
    $new_photo    = static fn($name): ?int => preg_match('/^new:(\d{1,2})$/D', (string)$name, $m) ? (int)$m[1] : null;
    $new_cover    = $new_photo($_POST['cover_image_id'] ?? '');
    $new_at       = [];
    $remove_ids   = array_map('intval', $_POST['remove_image_ids'] ?? []);
    $exif_overrides = $_POST['exif']               ?? [];      // [image_id][field] = value
    $split_ids    = array_map('intval', $_POST['split_image_ids'] ?? []); // pull out to own post
    $pi_fx        = $_POST['img_focus_x'] ?? [];   // [image_id => square-crop focal %]
    $pi_fy        = $_POST['img_focus_y'] ?? [];
    $pi_zoom      = $_POST['img_zoom']    ?? [];

    // Defensive: ensure the per-image crop columns exist (canonical adds them on
    // update; this catches an install mid-migration). Pure structural add.
    try {
        $pdo->exec("ALTER TABLE snap_post_images
                    ADD COLUMN IF NOT EXISTS img_focus_x TINYINT UNSIGNED NOT NULL DEFAULT 50,
                    ADD COLUMN IF NOT EXISTS img_focus_y TINYINT UNSIGNED NOT NULL DEFAULT 50,
                    ADD COLUMN IF NOT EXISTS img_zoom    SMALLINT UNSIGNED NOT NULL DEFAULT 100");
    } catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }

    // Fediverse post fields (0.7.393) on snap_posts — same rationale as the
    // crop columns above: normally added by the FEDIVERSE canonical sync, but a
    // direct-deploy install that skipped the updater never gets them, and the
    // UPDATE below writes them unconditionally (Unknown column 'is_sensitive').
    try {
        $pdo->exec("ALTER TABLE snap_posts
                    ADD COLUMN IF NOT EXISTS is_pinned       TINYINT(1)   NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS is_sensitive    TINYINT(1)   NOT NULL DEFAULT 0,
                    ADD COLUMN IF NOT EXISTS content_warning VARCHAR(255) DEFAULT NULL");
    } catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }
    require_once __DIR__ . '/core/thumb-generator.php';

    // --- Frame style (per_carousel: one set for the whole post) ---
    $post_style_size   = max(75, min(100, (int)($_POST['post_img_size_pct'] ?? 100)));
    $post_style_bpx    = max(0,  min(20,  (int)($_POST['post_border_px']    ?? 0)));
    $post_style_bc     = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['post_border_color'] ?? '')
                             ? $_POST['post_border_color'] : '#000000';
    $post_style_bg     = preg_match('/^#[0-9a-fA-F]{6}$/', $_POST['post_bg_color'] ?? '')
                             ? $_POST['post_bg_color'] : '#ffffff';
    $post_style_shadow = max(0, min(3, (int)($_POST['post_shadow'] ?? 0)));

    // per_image: arrays keyed by image_id (existing) and position (new uploads).
    $pi_style_sizes  = $_POST['img_size_pct']     ?? [];   // [image_id => value]
    $pi_style_bpx    = $_POST['img_border_px']    ?? [];
    $pi_style_bc     = $_POST['img_border_color'] ?? [];
    $pi_style_bg     = $_POST['img_bg_color']     ?? [];
    $pi_style_shadow = $_POST['img_shadow']       ?? [];
    $pi_style_crop   = $_POST['img_crop_mode']    ?? [];   // [image_id => fit|fill]
    // New-image parallel style arrays (position-indexed, parallel to new_img_files[])
    $new_style_sizes  = $_POST['new_img_size_pct']     ?? [];
    $new_style_bpx    = $_POST['new_img_border_px']    ?? [];
    $new_style_bc     = $_POST['new_img_border_color'] ?? [];
    $new_style_bg     = $_POST['new_img_bg_color']     ?? [];
    $new_style_shadow = $_POST['new_img_shadow']       ?? [];
    $new_style_alt    = $_POST['new_img_alt']          ?? [];   // per-new-image ALT

    // Belt-and-suspenders: ensure the ALT column exists (DDL before any txn).
    $pdo->exec("ALTER TABLE snap_images ADD COLUMN IF NOT EXISTS img_alt VARCHAR(500) NULL");

    // --- Update snap_posts ---
    $pdo->prepare("
        UPDATE snap_posts
        SET title = ?, description = ?, status = ?, created_at = ?,
            panorama_rows = ?, allow_comments = ?, allow_download = ?, download_url = ?,
            post_img_size_pct = ?, post_border_px = ?, post_border_color = ?,
            post_bg_color = ?, post_shadow = ?,
            fedi_enabled = ?, fedi_published_at = ?,
            is_pinned = ?, is_sensitive = ?, content_warning = ?,
            portfolio_post = ?, exclude_from_archive = ?, exclude_from_search = ?,
            exclude_from_feed = ?, primary_album_id = ?, primary_category_id = ?
        WHERE id = ?
    ")->execute([$title, $desc, $status, $post_date,
                 $pano_rows, $allow_cmt, $allow_dl, $dl_url,
                 $post_style_size, $post_style_bpx, $post_style_bc,
                 $post_style_bg,   $post_style_shadow,
                 $fedi_enabled, $fedi_pub,
                 $is_pinned, $is_sensitive, $content_warning,
                 $pf['portfolio_post'], $pf['exclude_from_archive'],
                 $pf['exclude_from_search'], $pf['exclude_from_feed'],
                 $pf['primary_album_id'], $pf['primary_category_id'],
                 $post_id]);

    // --- Cascade status + date to this post's images ---
    // The archive grid (smack-manage.php) and all status filters read
    // snap_images.img_status / img_date — NOT snap_posts.status. So a post-level
    // status change must cascade to the linked image rows, or "Published" saves
    // to snap_posts but the grid keeps showing the stale image status ("Draft").
    // Mirrors the new-image INSERT, which already writes img_status + img_date
    // together. The edit handler was updating only the post row.
    $pdo->prepare("UPDATE snap_images i
                   JOIN snap_post_images pi ON pi.image_id = i.id
                   SET i.img_status = ?, i.img_date = ?
                   WHERE pi.post_id = ?")
        ->execute([$status, $post_date, $post_id]);
    // Belt-and-suspenders: also cover images linked directly via snap_images.post_id.
    // Single posts and trigram slices (-l/-m/-r) may not carry a snap_post_images
    // pivot row, so the JOIN above updates nothing for them and "Published" never
    // reaches the grid. This direct update catches that path.
    $pdo->prepare("UPDATE snap_images SET img_status = ?, img_date = ? WHERE post_id = ?")
        ->execute([$status, $post_date, $post_id]);

    // --- Rebuild category / album maps (photoblog mode only) ---
    if (($settings['site_mode'] ?? 'photoblog') !== 'carousel') {
        $selected_cats   = $_POST['cat_ids']   ?? [];
        $selected_albums = $_POST['album_ids'] ?? [];
        $pdo->prepare("DELETE FROM snap_post_cat_map WHERE post_id = ?")->execute([$post_id]);
        foreach ($selected_cats as $cid) {
            $pdo->prepare("INSERT IGNORE INTO snap_post_cat_map (post_id, cat_id) VALUES (?,?)")
                ->execute([$post_id, (int)$cid]);
        }
        $pdo->prepare("DELETE FROM snap_post_album_map WHERE post_id = ?")->execute([$post_id]);
        foreach ($selected_albums as $aid) {
            $pdo->prepare("INSERT IGNORE INTO snap_post_album_map (post_id, album_id) VALUES (?,?)")
                ->execute([$post_id, (int)$aid]);
        }
    }

    // --- Remove images from post (unlink only; snap_images row is preserved) ---
    foreach ($remove_ids as $rm_id) {
        $pdo->prepare("DELETE FROM snap_post_images WHERE post_id = ? AND image_id = ?")
            ->execute([$post_id, $rm_id]);
        // Clear the FK on snap_images so the image appears as a standalone orphan
        $pdo->prepare("UPDATE snap_images SET post_id = NULL WHERE id = ?")
            ->execute([$rm_id]);
    }

    // --- Split: pull an image out into its OWN new single post (no reupload) ---
    // Copies the source post's caption + status + date, carries the image's
    // per-image style + crop, then unlinks it here. The reorder pass below
    // resequences whatever images remain.
    foreach ($split_ids as $sp_id) {
        $q = $pdo->prepare("SELECT pi.img_size_pct, pi.img_border_px, pi.img_border_color,
                                   pi.img_bg_color, pi.img_shadow, pi.img_crop_mode,
                                   pi.img_focus_x, pi.img_focus_y, pi.img_zoom,
                                   p.status AS src_status, p.created_at AS src_created,
                                   p.description AS src_desc
                            FROM snap_post_images pi
                            JOIN snap_posts p ON p.id = pi.post_id
                            WHERE pi.post_id = ? AND pi.image_id = ?");
        $q->execute([$post_id, $sp_id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) continue;
        $new_slug = 'ig-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(3)), 0, 4);
        $pdo->prepare("INSERT INTO snap_posts
                           (title, slug, description, post_type, status, created_at,
                            allow_comments, allow_download, download_url, panorama_rows,
                            post_img_size_pct, post_border_px, post_border_color,
                            post_bg_color, post_shadow)
                       VALUES ('', ?, ?, 'single', ?, ?, 1, 0, '', 1, 100, 0, '#000000', '#ffffff', 0)")
            ->execute([$new_slug, $r['src_desc'], $r['src_status'], $r['src_created']]);
        $new_pid = (int)$pdo->lastInsertId();
        // Unlink here FIRST — UNIQUE(image_id) allows only one pivot row per image.
        $pdo->prepare("DELETE FROM snap_post_images WHERE post_id = ? AND image_id = ?")
            ->execute([$post_id, $sp_id]);
        $pdo->prepare("INSERT INTO snap_post_images
                           (post_id, image_id, sort_position, is_cover,
                            img_size_pct, img_border_px, img_border_color, img_bg_color,
                            img_shadow, img_crop_mode, img_focus_x, img_focus_y, img_zoom)
                       VALUES (?, ?, 0, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$new_pid, $sp_id, $r['img_size_pct'], $r['img_border_px'],
                       $r['img_border_color'], $r['img_bg_color'], $r['img_shadow'],
                       $r['img_crop_mode'], $r['img_focus_x'], $r['img_focus_y'], $r['img_zoom']]);
        $pdo->prepare("UPDATE snap_images SET post_id = ? WHERE id = ?")->execute([$new_pid, $sp_id]);
    }

    // --- Reorder: apply sort_order[] → sort_position ---
    // sort_order[] contains image IDs in the desired order, submitted by the JS engine.
    if (!empty($sort_order)) {
        foreach ($sort_order as $pos => $img_id) {
            if ($new_photo($img_id) !== null) { $new_at[$new_photo($img_id)] = (int)$pos; continue; }
            $img_id   = (int)$img_id;
            $is_cover = ($img_id === $cover_img_id || ($pos === 0 && !$cover_img_id && $new_cover === null)) ? 1 : 0;
            $pdo->prepare("
                UPDATE snap_post_images
                SET sort_position = ?, is_cover = ?
                WHERE post_id = ? AND image_id = ?
            ")->execute([$pos, $is_cover, $post_id, $img_id]);
        }
    } elseif ($cover_img_id) {
        // No explicit sort order but cover changed: update is_cover flags
        $pdo->prepare("UPDATE snap_post_images SET is_cover = 0 WHERE post_id = ?")
            ->execute([$post_id]);
        $pdo->prepare("UPDATE snap_post_images SET is_cover = 1 WHERE post_id = ? AND image_id = ?")
            ->execute([$post_id, $cover_img_id]);
    }

    // --- Update per-image frame style on snap_post_images ---
    // Applied unconditionally (NOT gated by customise level) so the edit strip's
    // per-image widget — the same component the composer uses — always persists.
    // Crop mode (fit/fill), size, border, matte and shadow all key by image_id;
    // ranges mirror the widget (size 10–100, border 0–50).
    foreach ($pi_style_sizes as $img_id => $sz) {
        $img_id = (int)$img_id;
        $sz     = max(10, min(100, (int)$sz));
        $bpx    = max(0,  min(50,  (int)($pi_style_bpx[$img_id]    ?? 0)));
        $bc     = preg_match('/^#[0-9a-fA-F]{6}$/', $pi_style_bc[$img_id]    ?? '')
                      ? $pi_style_bc[$img_id]    : '#000000';
        $bg     = preg_match('/^#[0-9a-fA-F]{6}$/', $pi_style_bg[$img_id]    ?? '')
                      ? $pi_style_bg[$img_id]    : '#ffffff';
        $sh     = max(0, min(3, (int)($pi_style_shadow[$img_id]    ?? 0)));
        $cm     = (($pi_style_crop[$img_id] ?? 'fit') === 'fill') ? 'fill' : 'fit';
        $pdo->prepare("
            UPDATE snap_post_images
            SET img_size_pct = ?, img_border_px = ?, img_border_color = ?,
                img_bg_color = ?, img_shadow = ?, img_crop_mode = ?
            WHERE post_id = ? AND image_id = ?
        ")->execute([$sz, $bpx, $bc, $bg, $sh, $cm, $post_id, $img_id]);
    }

    // --- Update per-image square crop (focal point + zoom) ---
    // Always applies, independent of the customise level. Regenerate the square
    // thumbnail only when the crop actually changed.
    foreach ($pi_zoom as $crop_img_id => $z) {
        $crop_img_id = (int)$crop_img_id;
        $fx = max(0,   min(100, (int)($pi_fx[$crop_img_id] ?? 50)));
        $fy = max(0,   min(100, (int)($pi_fy[$crop_img_id] ?? 50)));
        $zm = max(100, min(300, (int)$z));
        $cur = $pdo->prepare("SELECT pi.img_focus_x, pi.img_focus_y, pi.img_zoom, i.img_file
                              FROM snap_post_images pi JOIN snap_images i ON i.id = pi.image_id
                              WHERE pi.post_id = ? AND pi.image_id = ?");
        $cur->execute([$post_id, $crop_img_id]);
        $crow = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$crow) continue;
        $pdo->prepare("UPDATE snap_post_images SET img_focus_x = ?, img_focus_y = ?, img_zoom = ?
                       WHERE post_id = ? AND image_id = ?")
            ->execute([$fx, $fy, $zm, $post_id, $crop_img_id]);
        if ((int)$crow['img_focus_x'] !== $fx || (int)$crow['img_focus_y'] !== $fy || (int)$crow['img_zoom'] !== $zm) {
            $t = snapsmack_generate_thumbs($crow['img_file'], __DIR__, SNAPSMACK_THUMB_SQUARE, SNAPSMACK_THUMB_ASPECT_LONG, $fx, $fy, $zm);
            if ($t && !empty($t['sq_path'])) {
                $pdo->prepare("UPDATE snap_images SET img_thumb_square = ? WHERE id = ?")
                    ->execute([$t['sq_path'], $crop_img_id]);
            }
        }
    }

    // --- Fediverse bake (p_) — regenerate for EVERY image on EVERY save ---
    // Unconditional on purpose: Save IS the "regen the pretty renders" action.
    // Bakes carry the freshly persisted style + crop (curated square, 1080²),
    // and sv_image_attachment federates them in preference to the raw file.
    if (function_exists('snapsmack_generate_fedi_bake')) {
        $bk = $pdo->prepare(
            "SELECT pi.img_size_pct, pi.img_border_px, pi.img_border_color,
                    pi.img_bg_color, pi.img_focus_x, pi.img_focus_y, pi.img_zoom,
                    i.img_file, i.id
             FROM snap_post_images pi JOIN snap_images i ON i.id = pi.image_id
             WHERE pi.post_id = ?"
        );
        $bk->execute([$post_id]);
        foreach ($bk->fetchAll(PDO::FETCH_ASSOC) as $brow) {
            snapsmack_generate_fedi_bake($brow['img_file'], __DIR__, [
                'size_pct'     => (int)$brow['img_size_pct'],
                'border_px'    => (int)$brow['img_border_px'],
                'border_color' => (string)$brow['img_border_color'],
                'bg_color'     => (string)$brow['img_bg_color'],
            ], (int)$brow['img_focus_x'], (int)$brow['img_focus_y'], (int)$brow['img_zoom'],
                metadataPdo: $pdo, imageId: (int)$brow['id']);
        }
    }

    // --- Update per-image EXIF overrides ---
    foreach ($exif_overrides as $img_id => $fields) {
        $img_id = (int)$img_id;
        $existing_exif_raw = $pdo->prepare("SELECT img_exif FROM snap_images WHERE id = ?");
        $existing_exif_raw->execute([$img_id]);
        $existing_exif = json_decode($existing_exif_raw->fetchColumn() ?: '{}', true) ?: [];

        $merged = array_merge($existing_exif, [
            'camera'   => strtoupper(trim($fields['camera']   ?? ($existing_exif['camera']   ?? ''))),
            'lens'     => trim($fields['lens']     ?? ($existing_exif['lens']     ?? '')),
            'focal'    => trim($fields['focal']    ?? ($existing_exif['focal']    ?? '')),
            'film'     => trim($fields['film']     ?? ($existing_exif['film']     ?? '')),
            'iso'      => trim($fields['iso']      ?? ($existing_exif['iso']      ?? '')),
            'aperture' => trim($fields['aperture'] ?? ($existing_exif['aperture'] ?? '')),
            'shutter'  => trim($fields['shutter']  ?? ($existing_exif['shutter']  ?? '')),
            'flash'    => $fields['flash']         ?? ($existing_exif['flash']    ?? 'No info'),
        ]);

        $pdo->prepare("UPDATE snap_images SET img_exif = ? WHERE id = ?")
            ->execute([json_encode($merged), $img_id]);
    }

    // --- Process new uploaded images (if any) ---
    if (!empty($_FILES['new_img_files']['tmp_name'])) {
        $files_count = count($_FILES['new_img_files']['tmp_name']);
        // Check how many images the post currently has after removes
        $current_count_stmt = $pdo->prepare("SELECT COUNT(*) FROM snap_post_images WHERE post_id = ?");
        $current_count_stmt->execute([$post_id]);
        $current_count = (int)$current_count_stmt->fetchColumn();

        // Get max existing sort_position so we append after it
        $max_pos_stmt = $pdo->prepare("SELECT COALESCE(MAX(sort_position), -1) FROM snap_post_images WHERE post_id = ?");
        $max_pos_stmt->execute([$post_id]);
        $next_pos = (int)$max_pos_stmt->fetchColumn() + 1;

        // Cap 10 TOTAL (cover included) — matches the composer's MAX_IMAGES and
        // Pixelfed's 10-photo carousel ceiling, so an edited post stays federable.
        for ($i = 0; $i < $files_count && $current_count < 10; $i++) {
            if ($_FILES['new_img_files']['error'][$i] !== UPLOAD_ERR_OK) continue;

            $tmp_name  = $_FILES['new_img_files']['tmp_name'][$i];
            $orig_name = $_FILES['new_img_files']['name'][$i];
            $mime      = mime_content_type($tmp_name);

            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'])) continue;

            $file_ext      = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
            $slug_base     = strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', $title));
            $img_slug      = $slug_base . '-add-' . ($i + 1) . '-' . time();
            $rel_dir       = 'img_uploads/' . date('Y') . '/' . date('m');
            $full_dir      = __DIR__ . '/' . $rel_dir;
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
            if (empty(snapsmack_image_admit($tmp_name)['ok'])) continue;
            if (!move_uploaded_file($tmp_name, $target_path)) continue;

            // EXIF extraction
            $camera = $lens = $focal = $iso = $aperture = $shutter = '';
            $flash  = 'No info';   // no flash tag in the file (SS-2177)
            if (in_array($file_ext, ['jpg', 'jpeg'])) {
                $exif_data = @exif_read_data($target_path);
                if ($exif_data) {
                    $camera   = $exif_data['Model']                      ?? '';
                    $focal    = $exif_data['FocalLength']                ?? '';
                    $iso      = $exif_data['ISOSpeedRatings']            ?? '';
                    $aperture = $exif_data['COMPUTED']['ApertureFNumber'] ?? '';
                    $shutter  = $exif_data['ExposureTime']               ?? '';
                    if (isset($exif_data['Flash'])) {
                        $flash = ($exif_data['Flash'] & 1) ? 'Yes' : 'No';
                    }
                }
            }
            $exif_json = json_encode([
                'camera' => strtoupper($camera), 'lens' => $lens, 'focal' => $focal,
                'film' => '', 'iso' => $iso, 'aperture' => $aperture,
                'shutter' => $shutter, 'flash' => $flash,
            ]);

            // Image processing (orientation + resize + thumbs)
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
                if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
                    $exif_orient = @exif_read_data($target_path, 'IFD0');
                    $orientation = $exif_orient ? ($exif_orient['Orientation'] ?? 1) : 1;
                    if ($orientation == 3) $src = imagerotate($src, 180, 0);
                    elseif ($orientation == 6) $src = imagerotate($src, -90, 0);
                    elseif ($orientation == 8) $src = imagerotate($src, 90, 0);
                    if (!snap_icc_encode($src, $target_path, 'image/jpeg', $jpeg_q, $icc)) {
                        unlink($target_path);
                        continue;
                    }
                    $src = imagecreatefromjpeg($target_path);
                }
                $orig_w = imagesx($src); $orig_h = imagesy($src);

                $d_w = $orig_w; $d_h = $orig_h; $needs_resize = false;
                if (($settings['image_resize_enabled'] ?? '1') === '0') { /* RESIZE OVERSIZED IMAGES is off: keep the photograph whole */ }
                elseif ($orig_w >= $orig_h && $orig_w > $max_w) { $d_w = $max_w; $d_h = round($orig_h * ($max_w / $orig_w)); $needs_resize = true; }
                elseif ($orig_h > $orig_w && $orig_h > $max_h) { $d_h = $max_h; $d_w = round($orig_w * ($max_h / $orig_h)); $needs_resize = true; }

                if ($needs_resize) {
                    $d_img = imagecreatetruecolor($d_w, $d_h);
                    if ($mime === 'image/png' || $mime === 'image/webp') { imagealphablending($d_img, false); imagesavealpha($d_img, true); }
                    imagecopyresampled($d_img, $src, 0, 0, 0, 0, $d_w, $d_h, $orig_w, $orig_h);
                    if (!snap_icc_encode($d_img, $target_path, $mime, $mime === 'image/png' ? 8 : $jpeg_q, $icc)) {
                        unlink($target_path);
                        continue;
                    }
                    if ($mime === 'image/jpeg') $src = imagecreatefromjpeg($target_path);
                    elseif ($mime === 'image/png') $src = imagecreatefrompng($target_path);
                    else $src = imagecreatefromwebp($target_path);
                    $orig_w = $d_w; $orig_h = $d_h;
                }

                $sq_size = 400; $sq_thumb = imagecreatetruecolor($sq_size, $sq_size);
                $min_dim = min($orig_w, $orig_h); $off_x = ($orig_w - $min_dim) / 2; $off_y = ($orig_h - $min_dim) / 2;
                if ($mime === 'image/png' || $mime === 'image/webp') { imagealphablending($sq_thumb, false); imagesavealpha($sq_thumb, true); }
                imagecopyresampled($sq_thumb, $src, 0, 0, $off_x, $off_y, $sq_size, $sq_size, $min_dim, $min_dim);
                $t_path = $thumb_dir_full . '/t_' . $new_file_name;
                snap_icc_encode($sq_thumb, $t_path, $mime, $mime === 'image/png' ? 8 : ($mime === 'image/jpeg' ? 82 : 78), $icc);
                $db_thumb_square = $rel_dir . '/thumbs/t_' . $new_file_name;

                // SS-1422: the library-wide long side (f52156d46, 30 July 2026).
                $al = SNAPSMACK_THUMB_ASPECT_LONG;
                if ($orig_w >= $orig_h) { $a_w = $al; $a_h = round($orig_h * ($al / $orig_w)); }
                else { $a_h = $al; $a_w = round($orig_w * ($al / $orig_h)); }
                if ($orig_w < $al && $orig_h < $al) { $a_w = $orig_w; $a_h = $orig_h; }
                $a_thumb = imagecreatetruecolor($a_w, $a_h);
                if ($mime === 'image/png' || $mime === 'image/webp') { imagealphablending($a_thumb, false); imagesavealpha($a_thumb, true); }
                imagecopyresampled($a_thumb, $src, 0, 0, 0, 0, $a_w, $a_h, $orig_w, $orig_h);
                $a_path = $thumb_dir_full . '/a_' . $new_file_name;
                snap_icc_encode($a_thumb, $a_path, $mime, $mime === 'image/png' ? 8 : ($mime === 'image/jpeg' ? 82 : 78), $icc);
                $db_thumb_aspect = $rel_dir . '/thumbs/a_' . $new_file_name;

                $db_checksum  = hash_file('sha256', $target_path);
                $palette      = snapsmack_extract_palette($target_path, 5);
                $palette_json = !empty($palette) ? json_encode(['palette' => $palette]) : null;
            }

            $auto_orient = 0;
            if ($orig_w == $orig_h) $auto_orient = 2;
            elseif ($orig_h > $orig_w) $auto_orient = 1;

            $new_img_alt_val = snap_sanitize_alt($new_style_alt[$i] ?? '');   // per-image ALT
            $pdo->prepare("
                INSERT INTO snap_images
                    (img_title, img_slug, img_file, img_description, img_alt, img_film, img_exif,
                     img_status, img_date, img_orientation, img_width, img_height,
                     allow_comments, allow_download, download_url,
                     img_thumb_square, img_thumb_aspect, img_checksum, img_display_options, post_id)
                VALUES (?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $title, $img_slug, $db_path, $desc, $new_img_alt_val, $exif_json,
                $status, $post_date, $auto_orient, $orig_w, $orig_h,
                $allow_cmt, $allow_dl, $dl_url,
                $db_thumb_square, $db_thumb_aspect, $db_checksum, $palette_json,
                $post_id
            ]);

            $new_img_id = (int)$pdo->lastInsertId();

            // Resolve style for this new image.
            if ($customize_level === 'per_image') {
                $ni_sz  = max(75, min(100, (int)($new_style_sizes[$i]  ?? 100)));
                $ni_bpx = max(0,  min(20,  (int)($new_style_bpx[$i]   ?? 0)));
                $ni_bc  = preg_match('/^#[0-9a-fA-F]{6}$/', $new_style_bc[$i]  ?? '')
                              ? $new_style_bc[$i]  : '#000000';
                $ni_bg  = preg_match('/^#[0-9a-fA-F]{6}$/', $new_style_bg[$i]  ?? '')
                              ? $new_style_bg[$i]  : '#ffffff';
                $ni_sh  = max(0, min(3, (int)($new_style_shadow[$i]   ?? 0)));
            } elseif ($customize_level === 'per_carousel') {
                $ni_sz = $post_style_size; $ni_bpx = $post_style_bpx;
                $ni_bc = $post_style_bc;   $ni_bg  = $post_style_bg;
                $ni_sh = $post_style_shadow;
            } else {
                $ni_sz = 100; $ni_bpx = 0; $ni_bc = '#000000'; $ni_bg = '#ffffff'; $ni_sh = 0;
            }

            $pdo->prepare("
                INSERT INTO snap_post_images
                    (post_id, image_id, sort_position, is_cover,
                     img_size_pct, img_border_px, img_border_color, img_bg_color, img_shadow)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([$post_id, $new_img_id, $new_at[$i] ?? $next_pos++, $i === $new_cover ? 1 : 0,
                         $ni_sz, $ni_bpx, $ni_bc, $ni_bg, $ni_sh]);

            $current_count++;
            gc_collect_cycles();
        }
    }

    // --- A post always has a cover ---
    // The public grid and the Light Table find a post by its cover, so a post
    // whose cover was taken out, or whose every photo was replaced, showed on
    // neither. The first photo takes over (SS-1190).
    $has_cover = $pdo->prepare("SELECT COUNT(*) FROM snap_post_images WHERE post_id = ? AND is_cover = 1");
    $has_cover->execute([$post_id]);
    if (!(int)$has_cover->fetchColumn()) {
        $pdo->prepare("UPDATE snap_post_images SET is_cover = 1 WHERE post_id = ?
                       ORDER BY sort_position < 0, sort_position, image_id LIMIT 1")
            ->execute([$post_id]);
    }

    // --- Update post_type to match actual image count after edits ---
    $final_count_stmt = $pdo->prepare("SELECT COUNT(*) FROM snap_post_images WHERE post_id = ?");
    $final_count_stmt->execute([$post_id]);
    $final_count = (int)$final_count_stmt->fetchColumn();
    if ($final_count <= 1) {
        $pdo->prepare("UPDATE snap_posts SET post_type = 'single' WHERE id = ? AND post_type = 'carousel'")
            ->execute([$post_id]);
    } elseif ($final_count > 1) {
        $pdo->prepare("UPDATE snap_posts SET post_type = 'carousel' WHERE id = ? AND post_type = 'single'")
            ->execute([$post_id]);
    }

    // Sync hashtags from the caption AND the dedicated TAGS field (cover image
    // carries the post's tags). Manual tags let you add discovery tags like
    // #catsofpixelfed without cluttering the visible caption.
    $cover_stmt = $pdo->prepare(
        "SELECT image_id FROM snap_post_images WHERE post_id = ? AND is_cover = 1 LIMIT 1"
    );
    $cover_stmt->execute([$post_id]);
    $cover_img_id = (int)$cover_stmt->fetchColumn();
    if (!$cover_img_id) {
        // No cover flag yet (e.g. a single promoted to carousel) — fall back to
        // the post's first image so tags never silently drop.
        $cover_img_id = (int)$pdo->query(
            "SELECT image_id FROM snap_post_images WHERE post_id = " . (int)$post_id
            . " ORDER BY sort_position ASC LIMIT 1"
        )->fetchColumn();
    }
    if ($cover_img_id) {
        snap_sync_tags($pdo, $cover_img_id, ($desc ?? '') . ' ' . $manual_tags);
    }

    // Federate the edit: if this post was already pushed to followers, send an
    // AP Update (or a Delete/Tombstone if it just went unpublished) so remote
    // copies reflect the change — caption, tags, media, status. First-time
    // publishes are left to the cron Create path. Enqueue-only.
    if (is_file(__DIR__ . '/core/fediverse.php')) {
        require_once __DIR__ . '/core/fediverse.php';
        if (function_exists('sv_federate_post_change')) {
            sv_federate_post_change($pdo, $settings, (int)$post_id);
        }
    }

    // Content changed — flush the page cache so the edit appears immediately.
    require_once __DIR__ . '/core/page-cache.php';
    page_cache_purge_all();

    $msg = 'Success: Post updated.';
}

// =============================================================================
// DATA RETRIEVAL
// =============================================================================

$post_stmt = $pdo->prepare("SELECT * FROM snap_posts WHERE id = ?");
$post_stmt->execute([$post_id]);
$post = $post_stmt->fetch();
if (!$post) die('Post not found.');

// Ensure the per-image crop columns exist before selecting them on GET render
// (canonical adds them on update; this guards a DB caught mid-migration).
try {
    $pdo->exec("ALTER TABLE snap_post_images
                ADD COLUMN IF NOT EXISTS img_focus_x TINYINT UNSIGNED NOT NULL DEFAULT 50,
                ADD COLUMN IF NOT EXISTS img_focus_y TINYINT UNSIGNED NOT NULL DEFAULT 50,
                ADD COLUMN IF NOT EXISTS img_zoom    SMALLINT UNSIGNED NOT NULL DEFAULT 100");
} catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }

// Load all images in this post, ordered by sort_position (including frame style columns)
$images_stmt = $pdo->prepare("
    SELECT i.*, pi.sort_position, pi.is_cover, pi.id AS pivot_id,
           pi.img_size_pct, pi.img_border_px, pi.img_border_color,
           pi.img_bg_color, pi.img_shadow, pi.img_crop_mode,
           pi.img_focus_x, pi.img_focus_y, pi.img_zoom
    FROM snap_post_images pi
    JOIN snap_images i ON i.id = pi.image_id
    WHERE pi.post_id = ? AND pi.sort_position >= 0
    ORDER BY pi.sort_position ASC
");
$images_stmt->execute([$post_id]);
$post_images = $images_stmt->fetchAll();

// Existing hashtags for the TAGS field — carried on the cover image, falling
// back to the first image if this post has no cover flag set yet.
$_tag_img_id = 0;
foreach ($post_images as $_pi) { if (!empty($_pi['is_cover'])) { $_tag_img_id = (int)$_pi['id']; break; } }
if (!$_tag_img_id && !empty($post_images)) { $_tag_img_id = (int)$post_images[0]['id']; }
$existing_tags     = $_tag_img_id ? snap_get_tags($pdo, $_tag_img_id) : [];
$existing_tags_str = implode(' ', array_map(function ($t) { return '#' . $t['slug']; }, $existing_tags));

// Load categories and albums (photoblog mode only)
$_edit_is_carousel = ($settings['site_mode'] ?? 'photoblog') === 'carousel';
$mapped_cats   = [];
$mapped_albums = [];
$all_cats      = [];
$all_albums    = [];
if (!$_edit_is_carousel) {
    $mapped_cats = $pdo->prepare("SELECT cat_id FROM snap_post_cat_map WHERE post_id = ?");
    $mapped_cats->execute([$post_id]);
    $mapped_cats = $mapped_cats->fetchAll(PDO::FETCH_COLUMN);

    $mapped_albums = $pdo->prepare("SELECT album_id FROM snap_post_album_map WHERE post_id = ?");
    $mapped_albums->execute([$post_id]);
    $mapped_albums = $mapped_albums->fetchAll(PDO::FETCH_COLUMN);

    $all_cats   = $pdo->query("SELECT * FROM snap_categories ORDER BY cat_name ASC")->fetchAll();
    $all_albums = $pdo->query("SELECT * FROM snap_albums ORDER BY album_name ASC")->fetchAll();
}

// Build EXIF map for JS (image_id → exif object)
$exif_map = [];
foreach ($post_images as $pimg) {
    $exif_map[$pimg['id']] = json_decode($pimg['img_exif'] ?: '{}', true) ?: [];
}

$page_title = 'Edit Post: ' . htmlspecialchars($post['title']);
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row header-row--ruled">
        <h2>EDIT POST: <?php echo htmlspecialchars($post['title']); ?></h2>
        <div class="header-actions">
            <span class="dim text-12 ls-1">
                <?php echo strtoupper($post['post_type']); ?>
                &nbsp;·&nbsp; <?php echo count($post_images); ?> IMAGE<?php echo count($post_images) !== 1 ? 'S' : ''; ?>
            </span>
        </div>
    </div>

    <?php if ($msg): ?>
        <div class="alert box alert-success"><?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <form id="ce-form" method="POST" enctype="multipart/form-data"
          data-customize-level="<?php echo htmlspecialchars($customize_level); ?>">

        <!-- New file input (populated by JS via DataTransfer before submit) -->
        <input type="file" name="new_img_files[]" multiple class="d-none" id="ce-new-file-hidden">

        <!-- ===================================================================
             SECTION 1: POST METADATA
             =================================================================== -->
        <div class="box">
            <div class="post-layout-grid">

                <div class="post-col-left">
                    <?php if (!$_edit_is_carousel): ?>
                    <div class="lens-input-wrapper">
                        <label>POST TITLE</label>
                        <input type="text" name="title" value="<?php echo htmlspecialchars($post['title']); ?>" required autofocus>
                    </div>
                    <?php endif; ?>

                    <?php if ($post['post_type'] === 'panorama'): ?>
                    <div class="lens-input-wrapper">
                        <label>PANORAMA ROWS</label>
                        <select name="panorama_rows" class="full-width-select">
                            <option value="1" <?php echo $post['panorama_rows'] == 1 ? 'selected' : ''; ?>>1 Row — 3 tiles</option>
                            <option value="2" <?php echo $post['panorama_rows'] == 2 ? 'selected' : ''; ?>>2 Rows — 6 tiles</option>
                            <option value="3" <?php echo $post['panorama_rows'] == 3 ? 'selected' : ''; ?>>3 Rows — 9 tiles</option>
                        </select>
                    </div>
                    <?php endif; ?>

                    <?php if (!$_edit_is_carousel): ?>
                    <div class="post-layout-grid">
                        <div class="flex-1">
                            <div class="lens-input-wrapper">
                                <label>CATEGORIES</label>
                                <div class="custom-multiselect">
                                    <div class="select-box" onclick="toggleDropdown('cat-items')">
                                        <span id="cat-label">Select Categories...</span><span class="arrow">▼</span>
                                    </div>
                                    <div class="dropdown-content" id="cat-items">
                                        <div class="dropdown-search-wrapper">
                                            <input type="text" placeholder="Filter..." onkeyup="filterRegistry(this, 'cat-list-box')">
                                        </div>
                                        <div class="dropdown-list" id="cat-list-box">
                                            <?php foreach ($all_cats as $c): ?>
                                                <label class="multi-cat-item">
                                                    <input type="checkbox" name="cat_ids[]"
                                                           value="<?php echo $c['id']; ?>"
                                                           <?php echo in_array($c['id'], $mapped_cats) ? 'checked' : ''; ?>
                                                           onchange="updateLabel('cat')">
                                                    <span class="cat-name-text"><?php echo htmlspecialchars($c['cat_name']); ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="flex-1">
                            <div class="lens-input-wrapper">
                                <label>ALBUMS</label>
                                <div class="custom-multiselect">
                                    <div class="select-box" onclick="toggleDropdown('album-items')">
                                        <span id="album-label">Select Albums...</span><span class="arrow">▼</span>
                                    </div>
                                    <div class="dropdown-content" id="album-items">
                                        <div class="dropdown-search-wrapper">
                                            <input type="text" placeholder="Filter..." onkeyup="filterRegistry(this, 'album-list-box')">
                                        </div>
                                        <div class="dropdown-list" id="album-list-box">
                                            <?php foreach ($all_albums as $a): ?>
                                                <label class="multi-cat-item">
                                                    <input type="checkbox" name="album_ids[]"
                                                           value="<?php echo $a['id']; ?>"
                                                           <?php echo in_array($a['id'], $mapped_albums) ? 'checked' : ''; ?>
                                                           onchange="updateLabel('album')">
                                                    <span class="cat-name-text"><?php echo htmlspecialchars($a['album_name']); ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="lens-input-wrapper post-description-wrap">
                        <label>CAPTION / STORY</label>
                        <div class="sc-toolbar" data-target="desc">
                            <div class="sc-row">
                                <button type="button" class="sc-btn" data-action="bold">B</button>
                                <button type="button" class="sc-btn" data-action="italic">I</button>
                                <button type="button" class="sc-btn" data-action="underline">U</button>
                                <button type="button" class="sc-btn" data-action="link" title="Insert Link (Ctrl+K)">LINK</button>
                                <span class="sc-sep"></span>
                                <button type="button" class="sc-btn" data-action="h2">H2</button>
                                <button type="button" class="sc-btn" data-action="h3">H3</button>
                                <button type="button" class="sc-btn" data-action="blockquote">BQ</button>
                                <span class="sc-sep"></span>
                                <button type="button" class="sc-btn" data-action="ul">UL</button>
                                <button type="button" class="sc-btn" data-action="ol">OL</button>
                            </div>
                        </div>
                        <textarea data-post-prose id="desc" name="desc" placeholder="Post-level description. EXIF notes go per image below."><?php echo htmlspecialchars($post['description']); ?></textarea>
                        <section id="long-image-blocks" data-target="desc" data-base="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>" class="quota-pages-s01">
                            <div class="quota-edit-carousel-s01">
                                <strong class="edit-carousel-q45-01">Image blocks</strong>
                                <span class="dim quota-edit-carousel-s02">Drag a block edge or use its width slider. Text stays in the smackcode editor.</span>
                            </div>
                            <div class="edit-carousel-q45-02" id="long-image-block-list"></div>
                        </section>
                    </div>

                    <div class="lens-input-wrapper post-tags-wrap">
                        <label>TAGS</label>
                        <input type="text" name="tags" placeholder="#catsofpixelfed #catsofmastodon — space-separated hashtags" value="<?php echo htmlspecialchars($existing_tags_str); ?>">
                    </div>
                </div>

                <div class="post-col-right">
                    <div class="lens-input-wrapper">
                        <label>PUBLICATION STATUS</label>
                        <select name="img_status" class="full-width-select">
                            <option value="published" <?php echo $post['status'] === 'published' ? 'selected' : ''; ?>>Published</option>
                            <option value="draft" <?php echo $post['status'] === 'draft' ? 'selected' : ''; ?>>Draft</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>INTERNAL TIMESTAMP</label>
                        <input type="datetime-local" name="img_date" class="full-width-select edit-timestamp"
                               onclick="this.showPicker()"
                               value="<?php echo date('Y-m-d\TH:i', strtotime($post['created_at'])); ?>">
                    </div>

                    <?php
                        // SS-1185. Same component as smack-post-long.php, and in
                        // its OWN block. Muse caught the first version rendering
                        // it INSIDE the comments wrapper, between that label and
                        // its select, so the screen showed portfolio controls
                        // under an "ALLOW PUBLIC COMMENTS?" heading.
                        require_once __DIR__ . '/core/portfolio-designation-controls.php';
                        snap_portfolio_controls_render(
                            is_array($post) ? $post : [],
                            array_map(static fn($a) => ['id' => $a['id'], 'name' => $a['album_name']], $all_albums ?? []),
                            array_map(static fn($c) => ['id' => $c['id'], 'name' => $c['cat_name']], $all_cats ?? []));
                    ?>

                    <div class="lens-input-wrapper">
                        <label>ALLOW PUBLIC COMMENTS?</label>
                        <select name="allow_comments" class="full-width-select">
                            <option value="1" <?php echo $post['allow_comments'] ? 'selected' : ''; ?>>ENABLED</option>
                            <option value="0" <?php echo !$post['allow_comments'] ? 'selected' : ''; ?>>DISABLED</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALLOW DOWNLOAD?</label>
                        <select name="allow_download" class="full-width-select">
                            <option value="0" <?php echo !$post['allow_download'] ? 'selected' : ''; ?>>DISABLED</option>
                            <option value="1" <?php echo $post['allow_download'] ? 'selected' : ''; ?>>ENABLED</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>DOWNLOAD URL (EXTERNAL)</label>
                        <input type="text" name="download_url" value="<?php echo htmlspecialchars($post['download_url'] ?? ''); ?>" placeholder="Google Drive, Dropbox, etc.">
                    </div>

                    <div class="lens-input-wrapper">
                        <label>PUSH TO FEDIVERSE?</label>
                        <select name="fedi_enabled" class="full-width-select">
                            <option value="1" <?php echo (!isset($post['fedi_enabled']) || $post['fedi_enabled']) ? 'selected' : ''; ?>>ENABLED</option>
                            <option value="0" <?php echo (isset($post['fedi_enabled']) && !$post['fedi_enabled']) ? 'selected' : ''; ?>>DISABLED &mdash; keep off the fediverse</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>FEDIVERSE DATE (LABEL ONLY &mdash; BLANK = POST DATE)</label>
                        <input type="datetime-local" name="fedi_published_at" class="full-width-select edit-timestamp"
                               onclick="this.showPicker()"
                               value="<?php echo !empty($post['fedi_published_at']) ? date('Y-m-d\TH:i', strtotime($post['fedi_published_at'])) : ''; ?>">
                    </div>

                    <div class="lens-input-wrapper">
                        <label>PIN TO PROFILE?</label>
                        <select name="is_pinned" class="full-width-select">
                            <option value="0" <?php echo empty($post['is_pinned']) ? 'selected' : ''; ?>>NO</option>
                            <option value="1" <?php echo !empty($post['is_pinned']) ? 'selected' : ''; ?>>YES &mdash; feature on the fediverse profile</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>SENSITIVE / CONTENT WARNING</label>
                        <select name="is_sensitive" class="full-width-select">
                            <option value="0" <?php echo empty($post['is_sensitive']) ? 'selected' : ''; ?>>NOT SENSITIVE</option>
                            <option value="1" <?php echo !empty($post['is_sensitive']) ? 'selected' : ''; ?>>MARK SENSITIVE &mdash; hide behind a warning</option>
                        </select>
                        <input type="text" name="content_warning" class="full-width-select mt-8"
                               maxlength="255" placeholder="Content-warning text (optional, shown before the image)"
                               value="<?php echo htmlspecialchars($post['content_warning'] ?? ''); ?>">
                    </div>
                </div>
            </div>
        </div>

        <!-- ===================================================================
             SECTION 1b: PER-CAROUSEL FRAME STYLE
             =================================================================== -->
        <?php if ($customize_level === 'per_carousel'): ?>
        <div class="box mt-30">
            <h3 class="m-0 mb-6">IMAGE FRAME STYLE</h3>
            <p class="skin-desc-text mb-16">
                Applied to every image in this post.
            </p>
            <div class="post-layout-grid quota-edit-carousel-s03">
                <div class="flex-1">
                    <div class="lens-input-wrapper">
                        <label>IMAGE SIZE</label>
                        <select name="post_img_size_pct" class="full-width-select">
                            <?php foreach ([100=>'100% — edge to edge',95=>'95%',90=>'90%',85=>'85%',80=>'80%',75=>'75%'] as $v=>$l): ?>
                            <option value="<?php echo $v; ?>" <?php echo ($post['post_img_size_pct']??100)==$v?'selected':''; ?>><?php echo $l; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="lens-input-wrapper">
                        <label>BORDER THICKNESS</label>
                        <select name="post_border_px" class="full-width-select">
                            <?php foreach ([0=>'None',1=>'1px',2=>'2px',3=>'3px',5=>'5px',8=>'8px',10=>'10px',15=>'15px',20=>'20px'] as $v=>$l): ?>
                            <option value="<?php echo $v; ?>" <?php echo ($post['post_border_px']??0)==$v?'selected':''; ?>><?php echo $l; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="lens-input-wrapper">
                        <label>DROP SHADOW</label>
                        <select name="post_shadow" class="full-width-select">
                            <?php foreach ([0=>'None',1=>'Soft',2=>'Medium',3=>'Heavy'] as $v=>$l): ?>
                            <option value="<?php echo $v; ?>" <?php echo ($post['post_shadow']??0)==$v?'selected':''; ?>><?php echo $l; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="flex-1">
                    <div class="lens-input-wrapper">
                        <label>BORDER COLOUR</label>
                        <input type="color" name="post_border_color"
                               value="<?php echo htmlspecialchars($post['post_border_color'] ?? '#000000'); ?>"
                               class="quota-edit-carousel-s04">
                    </div>
                    <div class="lens-input-wrapper">
                        <label>BACKGROUND COLOUR</label>
                        <input type="color" name="post_bg_color"
                               value="<?php echo htmlspecialchars($post['post_bg_color'] ?? '#ffffff'); ?>"
                               class="quota-edit-carousel-s04">
                    </div>
                </div>
            </div>
        </div>
        <?php else: ?>
            <?php /* per_grid: no form controls — style is resolved from Skin Admin at render time */ ?>
            <input type="hidden" name="post_img_size_pct" value="<?php echo (int)($post['post_img_size_pct'] ?? 100); ?>">
            <input type="hidden" name="post_border_px"    value="<?php echo (int)($post['post_border_px']    ?? 0); ?>">
            <input type="hidden" name="post_border_color" value="<?php echo htmlspecialchars($post['post_border_color'] ?? '#000000'); ?>">
            <input type="hidden" name="post_bg_color"     value="<?php echo htmlspecialchars($post['post_bg_color']     ?? '#ffffff'); ?>">
            <input type="hidden" name="post_shadow"       value="<?php echo (int)($post['post_shadow'] ?? 0); ?>">
        <?php endif; ?>

        <!-- ===================================================================
             SECTION 2: IMAGE STRIP
             =================================================================== -->
        <div class="box mt-30">
            <div class="quota-edit-carousel-s05">
                <h3 class="m-0">SOURCE ASSETS</h3>
                <div class="quota-edit-carousel-s06">
                    <span class="dim text-12 ls-1">
                        <?php echo count($post_images); ?> / 10 images
                    </span>
                    <button type="button" id="ce-add-toggle" class="btn-secondary">+ ADD MORE IMAGES</button>
                </div>
            </div>

            <p class="skin-desc-text">Drag thumbnails to reorder. Click COVER badge to promote. First image is always the grid cover.</p>

            <!-- Existing image strip -->
            <div id="ce-strip" class="cp-strip mb-20">
                <?php foreach ($post_images as $pimg):
                    $exif = json_decode($pimg['img_exif'] ?: '{}', true) ?: [];
                    $is_cover = $pimg['is_cover'] ? true : false;
                    $thumb_src = $pimg['img_thumb_square'] ?: $pimg['img_file'];
                ?>
                <div class="ce-strip-item cp-strip-item"
                     data-image-id="<?php echo $pimg['id']; ?>"
                     data-thumb="<?php echo htmlspecialchars($thumb_src); ?>"
                     data-aspect="<?php echo htmlspecialchars($pimg['img_thumb_aspect'] ?: $pimg['img_file']); ?>"
                     data-focus-x="<?php echo (int)($pimg['img_focus_x'] ?? 50); ?>"
                     data-focus-y="<?php echo (int)($pimg['img_focus_y'] ?? 50); ?>"
                     data-zoom="<?php echo (int)($pimg['img_zoom'] ?? 100); ?>"
                     data-crop="<?php echo ($pimg['img_crop_mode'] ?? 'fit') === 'fill' ? 'fill' : 'fit'; ?>"
                     data-size="<?php echo (int)($pimg['img_size_pct'] ?? 100); ?>"
                     data-bpx="<?php echo (int)($pimg['img_border_px'] ?? 0); ?>"
                     data-bcol="<?php echo htmlspecialchars($pimg['img_border_color'] ?? '#000000'); ?>"
                     data-bg="<?php echo htmlspecialchars($pimg['img_bg_color'] ?? '#ffffff'); ?>"
                     data-shadow="<?php echo (int)($pimg['img_shadow'] ?? 0); ?>">
                    <div class="ce-thumb-wrap cp-thumb-wrap">
                        <img src="<?php echo htmlspecialchars($thumb_src); ?>" class="ce-thumb cp-thumb" alt="">
                        <span class="ce-cover-badge cp-cover-badge" title="Click to make this the cover image"
                              style="display:<?php echo $is_cover ? 'flex' : 'none'; ?>; cursor:pointer;">
                            COVER
                        </span>
                        <span class="ce-pos-badge cp-pos-badge"><?php echo $pimg['sort_position'] + 1; ?></span>
                        <button type="button" class="ce-remove-btn cp-remove-btn" title="Remove from post">×</button>
                        <button type="button" class="edit-carousel-q45-03 ce-split-btn" title="Pull out into its own separate post" data-confirm="Pull this image out into its own separate post?">↗</button>
                        <button type="button" class="ce-edit-img-btn" title="Edit Image" onclick="SnapPhotoEditor.open('<?php echo htmlspecialchars($pimg['img_file'], ENT_QUOTES); ?>', <?php echo (int)$pimg['post_id']; ?>)">✎</button>
                    </div>
                    <div class="cp-item-label"><?php echo htmlspecialchars(basename($pimg['img_file'])); ?></div>

                    <!-- EXIF toggle + panel -->
                    <button type="button" class="ce-exif-toggle cp-exif-toggle">EXIF ▸</button>
                    <div class="ce-exif-panel cp-exif-panel" hidden>
                        <div class="cp-exif-grid">
                            <?php
                            $exif_fields = [
                                'camera'   => 'CAMERA',
                                'lens'     => 'LENS',
                                'focal'    => 'FOCAL',
                                'film'     => 'FILM',
                                'iso'      => 'ISO',
                                'aperture' => 'APERTURE',
                                'shutter'  => 'SHUTTER',
                            ];
                            foreach ($exif_fields as $field => $label):
                                $val = htmlspecialchars($exif[$field] ?? '');
                            ?>
                            <div class="lens-input-wrapper">
                                <label><?php echo $label; ?></label>
                                <input type="text" name="exif[<?php echo $pimg['id']; ?>][<?php echo $field; ?>]" value="<?php echo $val; ?>">
                            </div>
                            <?php endforeach; ?>
                            <div class="lens-input-wrapper">
                                <label>FLASH</label>
                                <select name="exif[<?php echo $pimg['id']; ?>][flash]">
                                    <option value="No info" <?php echo !in_array(($exif['flash'] ?? ''), ['No', 'Yes'], true) ? 'selected' : ''; ?>>No info</option>
                                    <option value="No" <?php echo ($exif['flash'] ?? '') === 'No' ? 'selected' : ''; ?>>No</option>
                                    <option value="Yes" <?php echo ($exif['flash'] ?? '') === 'Yes' ? 'selected' : ''; ?>>Yes</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <!-- Per-image style controls (square crop, zoom + pan, size,
                         border, matte, shadow) are injected by
                         ss-engine-carousel-edit.js as the .gp-style widget — the
                         SAME component the new-post composer uses. -->
                </div>
                <?php endforeach; ?>
            </div>

            <!-- Add-more section (collapsed by default) -->
            <div id="ce-add-zone" class="ce-add-zone" data-snap-scaledown hidden>
                <input type="file" id="ce-file-input" accept="image/jpeg,image/png,image/webp" multiple class="d-none">
                <div id="ce-drop-zone" class="cp-drop-zone">
                    <div class="cp-drop-icon">⊕</div>
                    <p class="cp-drop-label">DROP NEW IMAGES HERE or click to browse</p>
                    <p class="cp-drop-sub dim">JPG · PNG · WebP &nbsp;·&nbsp; Added to end of post</p>
                </div>
            </div>
        </div>

        <!-- ===================================================================
             SECTION 3: SUBMIT
             =================================================================== -->
        <div class="form-action-row">
            <button type="submit" class="master-update-btn">FIX UP YOUR @#$% UP</button>
        </div>

    </form>
</div>

<style>
/* Reuse cp- classes from smack-post-carousel.php for the strip UI.
   Additional overrides for the edit-specific elements. */
/* Title field is hidden in carousel mode — kill the leftover top margin on the
   now-first wrapper so the form doesn't open with a dead band of padding.
   Mirrors the same fix on the new-post composer (smack-post-gram.php). */
.post-col-left .post-description-wrap { margin-top: 0; }

/* Per-image style widget — same classes/markup as the new-post composer
   (smack-post-gram.php) so the edit strip controls look + behave identically. */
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
/* Strip / card layout — copied verbatim from the composer (smack-post-gram.php)
   so each source-asset card is the SAME clean 420px column with a square tile.
   These .cp-* classes were referenced by the markup but never defined here, which
   is why the strip sprawled and the cover badge orphaned. */
.cp-strip { display:flex; flex-wrap:wrap; gap:18px; margin-top:16px; }
.cp-strip:empty { margin-top:0; }
.cp-strip-item { width:420px; flex:0 0 420px; max-width:100%; padding:10px;
    background:rgba(255,255,255,0.03);
    border:1px solid var(--border-color,#333); border-radius:6px;
    cursor:grab; transition:opacity .15s, border-color .15s, transform .1s; }
.cp-strip-item.is-dragging { opacity:.4; cursor:grabbing; }
.cp-strip-item.drag-over { border-color:var(--accent,#b6ff1a); transform:translateY(-2px); }
.cp-thumb-wrap { position:relative; width:100%; aspect-ratio:1/1; box-sizing:border-box;
    border-radius:4px; overflow:hidden; background:#111;
    border:1px solid rgba(120,120,120,.55);
    display:flex; align-items:center; justify-content:center; }
.cp-thumb { display:block; max-width:100%; max-height:100%; transition:transform .15s; }
.cp-cover-badge { position:absolute; top:5px; left:5px; z-index:2;
    font-size:9px; font-weight:700; letter-spacing:.6px; padding:2px 6px;
    border-radius:3px; background:rgba(0,0,0,.72); color:#fff; cursor:pointer;
    box-shadow:0 1px 2px rgba(0,0,0,.35); }
.cp-pos-badge { position:absolute; bottom:5px; right:5px; z-index:2;
    font-size:10px; font-weight:600; min-width:18px; text-align:center;
    padding:1px 5px; border-radius:10px; background:rgba(0,0,0,.7); color:#fff; }
.cp-remove-btn { position:absolute; top:4px; right:4px; z-index:3;
    width:22px; height:22px; padding:0; line-height:20px; text-align:center;
    font-size:12px; border:none; border-radius:50%; cursor:pointer;
    background:rgba(0,0,0,.65); color:#fff; opacity:0; transition:opacity .15s; }
.cp-thumb-wrap:hover .cp-remove-btn { opacity:1; }
.cp-remove-btn:hover { background:#c0392b; }
.cp-item-label { margin-top:6px; font-size:11px; opacity:.7;
    white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
/* Edit-only buttons (no equivalent in the composer): pencil opens the photo
   editor; tuck it bottom-left so it clears cover/remove/pos/split. */
.ce-edit-img-btn { position:absolute; bottom:6px; left:6px; z-index:3;
    width:24px; height:24px; padding:0; line-height:22px; text-align:center;
    font-size:13px; border:0; border-radius:4px; cursor:pointer;
    background:rgba(0,0,0,.55); color:#fff; }
.ce-edit-img-btn:hover { background:rgba(0,0,0,.8); }
</style>

<script src="assets/js/ss-engine-admin-ui.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/smack-post-paragraphs.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/shortcode-toolbar.js"></script>
<script src="assets/js/smack-longform-image-blocks.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/ss-engine-carousel-edit.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script>
window.addEventListener('DOMContentLoaded', function () {
    if (typeof updateLabel === 'function') {
        updateLabel('cat');
        updateLabel('album');
    }
    // Wire FRAME toggle buttons for per_image style panels (PHP-rendered strip items).
    document.querySelectorAll('.ce-style-toggle').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var panel = this.nextElementSibling;
            if (!panel || !panel.classList.contains('ce-style-panel')) return;
            var open = panel.style.display !== 'none';
            panel.style.display = open ? 'none' : 'block';
            this.textContent = open ? 'FRAME ▸' : 'FRAME ▾';
        });
    });
});
</script>
<link rel="stylesheet" href="assets/css/ss-engine-photo-editor.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
<script src="assets/js/ss-engine-photo-editor.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<link rel="stylesheet" href="assets/css/ss-engine-ai-enrichment.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
<script src="assets/js/ss-engine-ai-enrichment.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
