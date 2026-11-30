<?php
/**
 * SNAPSMACK - Image metadata editor
 *
 * Allows modification of image titles, descriptions, EXIF metadata overrides,
 * publication status, and category/album associations.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




require_once 'core/auth-smack.php';
require_once 'core/snap-tags.php';
require_once 'core/skin-settings.php';
require_once 'core/alt-text.php';
require_once 'core/ai-provider.php';   // snap_ai_active() for the VISION FILL button

// Defensive column adds — harmless if migrations already ran.
$pdo->exec("ALTER TABLE snap_collection_items ADD COLUMN IF NOT EXISTS `item_type` ENUM('post','album','category') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'post'");
$pdo->exec("ALTER TABLE snap_collection_items ADD COLUMN IF NOT EXISTS `item_id`   INT UNSIGNED NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE snap_collection_items ADD COLUMN IF NOT EXISTS `sort_order` INT NOT NULL DEFAULT 0");

// Fediverse sensitivity fields (0.7.393) on snap_images. These are normally added
// by the FEDIVERSE canonical schema sync, but a self-hosted site deployed by
// direct code copy (bypassing the updater's schema diff) never gets them — yet
// the UPDATE below writes them unconditionally, which fatals with
// "Unknown column 'is_sensitive'". Belt-and-suspenders per the new-column checklist.
try {
    $pdo->exec("ALTER TABLE snap_images
                ADD COLUMN IF NOT EXISTS is_sensitive    TINYINT(1)   NOT NULL DEFAULT 0,
                ADD COLUMN IF NOT EXISTS content_warning VARCHAR(255) DEFAULT NULL,
                ADD COLUMN IF NOT EXISTS img_alt         VARCHAR(500) DEFAULT NULL");
} catch (Throwable $e) { /* already present, or engine lacks IF NOT EXISTS */ }

// Load and apply skin-aware settings early so the frame save handler and
// form rendering both use the actual skin defaults, not hardcoded fallbacks.
// admin-header.php checks isset($settings) and skips its own load if set.
$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
$_edit_active_skin = $settings['active_skin'] ?? '';
if ($_edit_active_skin) {
    snapsmack_apply_skin_settings($settings, $_edit_active_skin);
}
unset($_edit_active_skin);

// --- REQUEST VALIDATION ---
// Requires an image ID parameter to load the correct record.
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if (!$id) {
    header("Location: smack-manage.php");
    exit;
}

$msg = "";

// --- EDIT-PAGE ROUTING ---
// If the active skin declares a custom edit page via manifest 'edit_page',
// delegate entirely to smack-edit-{value}.php. That file has access to $id
// (already validated above) and handles both GET and POST.
// Falls through silently if the key is absent or the file is missing.
$_ss_settings_stmt = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
$_ss_settings = $_ss_settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
$_ss_active_skin = $_ss_settings['active_skin'] ?? '';
// Validate skin slug before using in path — only lowercase letters, digits, hyphens allowed.
if ($_ss_active_skin && preg_match('/^[a-z0-9][a-z0-9\-]*$/', $_ss_active_skin)) {
    $_ss_manifest_path = __DIR__ . '/skins/' . $_ss_active_skin . '/manifest.json';
    if (is_file($_ss_manifest_path)) {
        $_ss_manifest = snapsmack_load_manifest($_ss_manifest_path);
        $_ss_edit_override = $_ss_manifest['edit_page'] ?? '';
        // Validate edit_page slug — only lowercase letters, digits, hyphens; no slashes or dots.
        if ($_ss_edit_override && preg_match('/^[a-z0-9][a-z0-9\-]*$/', $_ss_edit_override)) {
            $_ss_edit_file = __DIR__ . '/smack-edit-' . $_ss_edit_override . '.php';
            if (is_file($_ss_edit_file)) {
                include $_ss_edit_file;
                exit;
            }
        }
    }
}
unset($_ss_settings_stmt, $_ss_settings, $_ss_active_skin,
      $_ss_manifest_path, $_ss_manifest, $_ss_edit_override, $_ss_edit_file);

// --- FORM SUBMISSION HANDLER ---
// Processes metadata updates and category/album reassignments.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $title = $_POST['title'];
    $desc = $_POST['desc'];
    $alt = snap_sanitize_alt($_POST['alt'] ?? '');   // accessibility ALT → img_alt
    $status = $_POST['img_status'] ?? 'published';
    $orientation = (int)($_POST['img_orientation'] ?? 0);

    // HTML5 datetime-local inputs use 'T' as separator; convert to SQL format.
    $raw_date = $_POST['img_date'] ?? '';
    $custom_date = !empty($raw_date) ? str_replace('T', ' ', $raw_date) : date('Y-m-d H:i:s');

    $allow_comments = (int)($_POST['allow_comments'] ?? 1);
    $allow_download = (int)($_POST['allow_download'] ?? 1);
    $download_url = trim($_POST['download_url'] ?? '');

    // Validate: if downloads are enabled and download link is required, block save
    if ($allow_download && ($settings['download_link_required'] ?? '0') === '1' && empty($download_url)) {
        $is_xhr = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
                  strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if ($is_xhr) {
            echo "Download link is required when downloads are enabled.";
            exit;
        }
        $edit_error = "Download link is required when downloads are enabled.";
    }

    $manual_tags = trim($_POST['tags'] ?? '');
    // Full-compat (0.7.393): sensitive / content-warning for the federated Note.
    $is_sensitive    = !empty($_POST['is_sensitive']) ? 1 : 0;
    $content_warning = substr(trim($_POST['content_warning'] ?? ''), 0, 255);
    $selected_cats        = $_POST['cat_ids']        ?? [];
    $selected_albums      = $_POST['album_ids']      ?? [];
    $selected_collections = $_POST['collection_ids'] ?? [];

    // Film stock field supports explicit "N/A" via checkbox.
    $film_val = $_POST['film_stock'] ?? '';
    if (isset($_POST['film_na'])) {
        $film_val = 'N/A';
    }

    // Compile metadata into JSON for storage.
    //
    // MERGE onto what is stored — do not rebuild from the form. img_exif also
    // holds latitude/longitude (imported photo locations) and anything a future
    // importer writes, none of which this form shows. Building the array from
    // the seven form fields alone silently deleted the GPS coordinates of every
    // imported photo on save. Location is preserved by policy.
    require_once __DIR__ . '/core/image-ingest.php';
    $exif_prev_stmt = $pdo->prepare("SELECT img_exif FROM snap_images WHERE id = ?");
    $exif_prev_stmt->execute([$id]);
    $existing_exif = json_decode((string)($exif_prev_stmt->fetchColumn() ?: ''), true);
    if (!is_array($existing_exif)) $existing_exif = [];

    $updated_exif = snap_exif_merge_edit($existing_exif, [
        'camera'   => strtoupper($_POST['camera_model'] ?? ''),
        'lens'     => $_POST['lens_info'] ?? '',
        'focal'    => $_POST['focal_length'] ?? '',
        'iso'      => $_POST['iso_speed'] ?? 'N/A',
        'aperture' => $_POST['aperture'] ?? '',
        'shutter'  => $_POST['shutter_speed'] ?? '',
        'flash'    => $_POST['flash_fire'] ?? 'No'
    ]);

    // --- FRAME & DISPLAY OPTIONS ---
    // Merge user-submitted frame/mat/bevel settings into img_display_options JSON.
    $disp_stmt = $pdo->prepare("SELECT img_display_options FROM snap_images WHERE id = ?");
    $disp_stmt->execute([$id]);
    $existing_display_raw = $disp_stmt->fetchColumn();
    $existing_display = json_decode($existing_display_raw ?: '{}', true) ?: [];

    if (isset($_POST['reset_frame_options'])) {
        // Reset: keep palette but clear frame overrides.
        $display_opts = [];
        if (!empty($existing_display['palette'])) {
            $display_opts['palette'] = $existing_display['palette'];
        }
    } else {
        // Skin defaults — only save a per-image override when the submitted
        // value actually differs from the skin's configured default.
        // This keeps img_display_options clean after a reset and prevents
        // the form from silently locking in stale hardcoded values.
        $sk_frame_color  = $settings['htbs_frame_color']  ?? '#2c2017';
        $sk_frame_width  = (int)($settings['htbs_frame_width']  ?? 8);
        $sk_mat_color    = $settings['htbs_mat_color']    ?? '#f5f0eb';
        $sk_mat_width    = (int)($settings['htbs_mat_width']    ?? 24);
        $sk_bevel_style  = $settings['htbs_bevel_style']  ?? 'single';

        $display_opts = $existing_display;

        if (isset($_POST['frame_color']) && $_POST['frame_color'] !== '' && $_POST['frame_color'] !== $sk_frame_color) {
            $display_opts['frame_color'] = $_POST['frame_color'];
        } else {
            unset($display_opts['frame_color']);
        }
        if (isset($_POST['frame_width']) && $_POST['frame_width'] !== '' && (int)$_POST['frame_width'] !== $sk_frame_width) {
            $display_opts['frame_width'] = (int)$_POST['frame_width'];
        } else {
            unset($display_opts['frame_width']);
        }
        if (isset($_POST['mat_color']) && $_POST['mat_color'] !== '' && $_POST['mat_color'] !== $sk_mat_color) {
            $display_opts['mat_color'] = $_POST['mat_color'];
        } else {
            unset($display_opts['mat_color']);
        }
        if (isset($_POST['mat_width']) && $_POST['mat_width'] !== '' && (int)$_POST['mat_width'] !== $sk_mat_width) {
            $display_opts['mat_width'] = (int)$_POST['mat_width'];
        } else {
            unset($display_opts['mat_width']);
        }
        if (isset($_POST['bevel_style']) && $_POST['bevel_style'] !== $sk_bevel_style) {
            $display_opts['bevel_style'] = $_POST['bevel_style'];
        } else {
            unset($display_opts['bevel_style']);
        }
    }
    $display_json = !empty($display_opts) ? json_encode($display_opts) : null;

    // Update the primary image record with all modified fields.
    $stmt = $pdo->prepare("UPDATE snap_images SET img_title = ?, img_description = ?, img_alt = ?, img_film = ?, img_exif = ?, img_status = ?, img_date = ?, img_orientation = ?, allow_comments = ?, allow_download = ?, download_url = ?, img_display_options = ?, is_sensitive = ?, content_warning = ? WHERE id = ?");
    $stmt->execute([$title, $desc, $alt, $film_val, json_encode($updated_exif), $status, $custom_date, $orientation, $allow_comments, $allow_download, $download_url, $display_json, $is_sensitive, $content_warning, $id]);

    // Sync hashtags from title + description + manual tags field.
    snap_sync_tags($pdo, $id, $title . ' ' . $desc . ' ' . $manual_tags);

    // Federate the edit to followers — Update if this image (or its parent post)
    // was already pushed, Delete/Tombstone if it just went unpublished. New
    // posts are seeded by the cron Create path. Enqueue-only.
    if (is_file(__DIR__ . '/core/fediverse.php')) {
        require_once __DIR__ . '/core/fediverse.php';
        if (function_exists('sv_federate_image_change')) {
            sv_federate_image_change($pdo, $settings, (int)$id);
        }
    }

    // Delete and re-populate category mappings.
    $pdo->prepare("DELETE FROM snap_image_cat_map WHERE image_id = ?")->execute([$id]);
    foreach ($selected_cats as $cid) {
        $pdo->prepare("INSERT INTO snap_image_cat_map (image_id, cat_id) VALUES (?, ?)")->execute([$id, (int)$cid]);
    }

    // Delete and re-populate album mappings.
    $pdo->prepare("DELETE FROM snap_image_album_map WHERE image_id = ?")->execute([$id]);
    foreach ($selected_albums as $aid) {
        $pdo->prepare("INSERT INTO snap_image_album_map (image_id, album_id) VALUES (?, ?)")->execute([$id, (int)$aid]);
    }

    // Delete and re-populate collection memberships (item_type='post').
    $pdo->prepare("DELETE FROM snap_collection_items WHERE item_type = 'post' AND item_id = ?")->execute([$id]);
    foreach ($selected_collections as $cid) {
        $max = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM snap_collection_items WHERE collection_id=?");
        $max->execute([(int)$cid]);
        $pdo->prepare("INSERT IGNORE INTO snap_collection_items (collection_id, item_type, item_id, sort_order) VALUES (?, 'post', ?, ?)")
            ->execute([(int)$cid, $id, (int)$max->fetchColumn()]);
    }

    // Content changed — flush the page cache so the edit appears immediately.
    require_once __DIR__ . '/core/page-cache.php';
    page_cache_purge_all();

    $msg = "Success: Mission parameters updated.";
}

// --- DATA RETRIEVAL ---
// Load the image record and its associated metadata for editing.
$stmt = $pdo->prepare("SELECT * FROM snap_images WHERE id = ?");
$stmt->execute([$id]);
$post = $stmt->fetch();
if (!$post) {
    die("Post not found.");
}

$exif = json_decode($post['img_exif'], true) ?? [];
$display_opts = json_decode($post['img_display_options'] ?? '{}', true) ?: [];
$palette = $display_opts['palette'] ?? [];

// Load the image's current category associations.
$mapped_cats = $pdo->prepare("SELECT cat_id FROM snap_image_cat_map WHERE image_id = ?");
$mapped_cats->execute([$id]);
$mapped_cats = $mapped_cats->fetchAll(PDO::FETCH_COLUMN);

// Load the image's current album associations.
$mapped_albums = $pdo->prepare("SELECT album_id FROM snap_image_album_map WHERE image_id = ?");
$mapped_albums->execute([$id]);
$mapped_albums = $mapped_albums->fetchAll(PDO::FETCH_COLUMN);

// Load all available categories, albums, and collections for the form selectors.
$all_cats        = $pdo->query("SELECT * FROM snap_categories ORDER BY cat_name ASC")->fetchAll();
$all_albums      = $pdo->query("SELECT * FROM snap_albums ORDER BY album_name ASC")->fetchAll();
$all_collections = $pdo->query("SELECT * FROM snap_collections ORDER BY title ASC")->fetchAll();

// Load the image's current collection memberships.
$mapped_collections_stmt = $pdo->prepare("SELECT collection_id FROM snap_collection_items WHERE item_type = 'post' AND item_id = ?");
$mapped_collections_stmt->execute([$id]);
$mapped_collections = $mapped_collections_stmt->fetchAll(PDO::FETCH_COLUMN);

// Load existing tags for this image (pre-populate the tags field).
$existing_tags = snap_get_tags($pdo, $id);
$existing_tags_str = implode(' ', array_map(function($t) { return '#' . $t['slug']; }, $existing_tags));

// Count likes and comments for display
$like_count = $pdo->prepare("SELECT COUNT(*) FROM snap_likes WHERE post_id = ?");
$like_count->execute([$id]);
$like_count = (int)$like_count->fetchColumn();

$comment_count = $pdo->prepare("SELECT COUNT(*) FROM snap_community_comments WHERE post_id = ? AND status = 'visible'");
$comment_count->execute([$id]);
$comment_count = (int)$comment_count->fetchColumn();

// Download count from the image record
$download_count = (int)($post['img_download_count'] ?? 0);

$page_title = "Edit Meta";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>EDIT METADATA: <?php echo htmlspecialchars($post['img_title']); ?></h2>
    </div>
    
    <?php if($msg) echo "<div class='alert box alert-success'>$msg</div>"; ?>

    <form id="smack-form-edit" method="POST">
        
        <div class="box">
            <div class="post-layout-grid">
                
                <div class="post-col-left">
                    <div class="lens-input-wrapper">
                        <label>IMAGE TITLE</label>
                        <input type="text" name="title" value="<?php echo htmlspecialchars($post['img_title']); ?>" required>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>CATEGORIES</label>
                        <div class="custom-multiselect">
                            <div class="select-box" onclick="toggleDropdown('cat-items')">
                                <span id="cat-label">Select Categories...</span><span class="arrow">▼</span>
                            </div>
                            <div class="dropdown-content" id="cat-items">
                                <div class="dropdown-search-wrapper"><input type="text" placeholder="Filter..." onkeyup="filterRegistry(this, 'cat-list-box')"></div>
                                <div class="dropdown-list" id="cat-list-box">
                                    <?php foreach($all_cats as $c): ?>
                                        <label class="multi-cat-item">
                                            <input type="checkbox" name="cat_ids[]" value="<?php echo $c['id']; ?>" <?php echo in_array($c['id'], $mapped_cats) ? 'checked' : ''; ?> onchange="updateLabel('cat')">
                                            <span class="cat-name-text"><?php echo htmlspecialchars($c['cat_name']); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALBUMS</label>
                        <div class="custom-multiselect">
                            <div class="select-box" onclick="toggleDropdown('album-items')">
                                <span id="album-label">Select Albums...</span><span class="arrow">▼</span>
                            </div>
                            <div class="dropdown-content" id="album-items">
                                <div class="dropdown-search-wrapper"><input type="text" placeholder="Filter..." onkeyup="filterRegistry(this, 'album-list-box')"></div>
                                <div class="dropdown-list" id="album-list-box">
                                    <?php foreach($all_albums as $a): ?>
                                        <label class="multi-cat-item">
                                            <input type="checkbox" name="album_ids[]" value="<?php echo $a['id']; ?>" <?php echo in_array($a['id'], $mapped_albums) ? 'checked' : ''; ?> onchange="updateLabel('album')">
                                            <span class="cat-name-text"><?php echo htmlspecialchars($a['album_name']); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>COLLECTIONS</label>
                        <?php if (empty($all_collections)): ?>
                            <p style="font-size:0.8rem;color:var(--text-muted,#888);margin:4px 0 0;">No collections yet — create one under <a href="smack-collections.php" class="text-accent">Collections</a>.</p>
                        <?php else: ?>
                        <div class="custom-multiselect">
                            <div class="select-box" onclick="toggleDropdown('collection-items')">
                                <span id="collection-label">Select Collections...</span><span class="arrow">▼</span>
                            </div>
                            <div class="dropdown-content" id="collection-items">
                                <div class="dropdown-search-wrapper"><input type="text" placeholder="Filter..." onkeyup="filterRegistry(this, 'collection-list-box')"></div>
                                <div class="dropdown-list" id="collection-list-box">
                                    <?php foreach($all_collections as $col): ?>
                                        <label class="multi-cat-item">
                                            <input type="checkbox" name="collection_ids[]" value="<?php echo $col['id']; ?>" <?php echo in_array($col['id'], $mapped_collections) ? 'checked' : ''; ?> onchange="updateLabel('collection')">
                                            <span class="cat-name-text"><?php echo htmlspecialchars($col['name']); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper post-description-wrap">
                        <label>DESCRIPTION / STORY</label>
                        <div class="sc-toolbar" data-target="desc">
                            <div class="sc-row">
                                <button type="button" class="sc-btn" data-action="bold" title="Bold (Ctrl+B)">B</button>
                                <button type="button" class="sc-btn" data-action="italic" title="Italic (Ctrl+I)">I</button>
                                <button type="button" class="sc-btn" data-action="underline" title="Underline (Ctrl+U)">U</button>
                                <button type="button" class="sc-btn" data-action="link" title="Insert Link (Ctrl+K)">LINK</button>
                                <span class="sc-sep"></span>
                                <button type="button" class="sc-btn" data-action="h2" title="Heading 2">H2</button>
                                <button type="button" class="sc-btn" data-action="h3" title="Heading 3">H3</button>
                                <button type="button" class="sc-btn" data-action="blockquote" title="Blockquote">BQ</button>
                                <button type="button" class="sc-btn" data-action="hr" title="Horizontal Rule">HR</button>
                                <span class="sc-sep"></span>
                                <button type="button" class="sc-btn" data-action="ul" title="Bullet List">UL</button>
                                <button type="button" class="sc-btn" data-action="ol" title="Numbered List">OL</button>
                            </div>
                            <div class="sc-row">
                                <button type="button" class="sc-btn" data-action="img" title="Insert Image Shortcode">IMG</button>
                                <button type="button" class="sc-btn" data-action="col2" title="2-Column Layout">COL 2</button>
                                <button type="button" class="sc-btn" data-action="col3" title="3-Column Layout">COL 3</button>
                                <button type="button" class="sc-btn" data-action="dropcap" title="Dropcap">DROP</button>
                                <button type="button" class="sc-btn" data-action="pullquote" title="Pullquote">PULL</button>
                                <button type="button" class="sc-btn" data-action="spacer" title="Vertical Spacer (1-100px)">SPACER</button>
                                <button type="button" class="sc-btn sc-btn-preview" data-action="preview" title="Preview in New Tab">PREVIEW</button>
                            </div>
                        </div>
                        <textarea data-post-prose id="desc" name="desc" placeholder="Plain text. Blank lines become paragraph breaks."><?php echo htmlspecialchars($post['img_description']); ?></textarea>
                        <section id="long-image-blocks" data-target="desc" data-base="<?php echo htmlspecialchars(BASE_URL, ENT_QUOTES); ?>" style="margin-top:18px;display:none;">
                            <div style="display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin-bottom:10px;">
                                <strong style="font-size:12px;letter-spacing:.06em;text-transform:uppercase;">Image blocks</strong>
                                <span class="dim" style="font-size:11px;">Drag a block edge or use its width slider. Text stays in the shortcode editor.</span>
                            </div>
                            <div id="long-image-block-list" style="display:grid;gap:12px;"></div>
                        </section>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALT TEXT <span class="lens-hint">— accessibility description for screen readers</span></label>
                        <input type="text" id="alt" name="alt" maxlength="500"
                               value="<?php echo htmlspecialchars($post['img_alt'] ?? ''); ?>"
                               placeholder="One plain sentence describing what's in the photo — for screen-reader users.">
                        <?php if (snap_ai_active()): ?>
                        <div class="sc-row mt-6">
                            <button type="button" class="sc-btn sc-btn-ai" id="btn-ai-vision"
                                    data-image-url="<?php echo htmlspecialchars(BASE_URL . ltrim($post['img_file'], '/')); ?>"
                                    title="Analyse this photo and fill any EMPTY fields (title, caption, ALT, tags) in one AI call — won't overwrite what you've typed">VISION FILL (EMPTY FIELDS)</button>
                            <button type="button" class="sc-btn sc-btn-ai" id="btn-ai-vision-rerun"
                                    data-image-url="<?php echo htmlspecialchars(BASE_URL . ltrim($post['img_file'], '/')); ?>"
                                    title="Discard the cached AI result and analyse the photo again (spends one more call)">RE-RUN</button>
                            <span id="ai-vision-status" class="ss-ai-enrich-status" aria-live="polite"></span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>TAGS</label>
                        <input type="text" name="tags" placeholder="#concrete #rust #peeling — space-separated hashtags" value="<?php echo htmlspecialchars($existing_tags_str); ?>">
                    </div>

                    <div class="lens-input-wrapper">
                        <label>SENSITIVE / CONTENT WARNING</label>
                        <select name="is_sensitive" class="full-width-select">
                            <option value="0" <?php echo empty($post['is_sensitive']) ? 'selected' : ''; ?>>NOT SENSITIVE</option>
                            <option value="1" <?php echo !empty($post['is_sensitive']) ? 'selected' : ''; ?>>MARK SENSITIVE &mdash; hide behind a warning</option>
                        </select>
                        <input type="text" name="content_warning" class="mt-8" maxlength="255"
                               placeholder="Content-warning text (optional, shown before the image)"
                               value="<?php echo htmlspecialchars($post['content_warning'] ?? ''); ?>">
                    </div>
                </div>

                <div class="post-col-right">
                    <div class="lens-input-wrapper">
                        <label>ENGAGEMENT METRICS</label>
                        <div class="engagement-stats">
                            <span class="stat-item">❤️ Likes: <strong><?php echo $like_count; ?></strong></span>
                            <span class="stat-item">💬 Transmissions: <strong><?php echo $comment_count; ?></strong></span>
                            <span class="stat-item">⬇️ Downloads: <strong><?php echo $download_count; ?></strong></span>
                        </div>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>PUBLICATION STATUS</label>
                        <select name="img_status" class="full-width-select">
                            <option value="published" <?php echo ($post['img_status'] === 'published') ? 'selected' : ''; ?>>Published</option>
                            <option value="draft" <?php echo ($post['img_status'] === 'draft') ? 'selected' : ''; ?>>Draft</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ORIENTATION OVERRIDE</label>
                        <select name="img_orientation" class="full-width-select">
                            <option value="0" <?php echo ($post['img_orientation'] == 0) ? 'selected' : ''; ?>>Landscape</option>
                            <option value="1" <?php echo ($post['img_orientation'] == 1) ? 'selected' : ''; ?>>Portrait</option>
                            <option value="2" <?php echo ($post['img_orientation'] == 2) ? 'selected' : ''; ?>>Square</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>INTERNAL TIMESTAMP</label>
                        <input type="datetime-local" name="img_date" class="full-width-select edit-timestamp" 
                               onclick="this.showPicker()"
                               value="<?php echo date('Y-m-d\TH:i', strtotime($post['img_date'])); ?>">
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALLOW PUBLIC COMMENTS?</label>
                        <select name="allow_comments" class="full-width-select">
                            <option value="1" <?php echo ($post['allow_comments'] == 1) ? 'selected' : ''; ?>>Oh hell yes!</option>
                            <option value="0" <?php echo ($post['allow_comments'] == 0) ? 'selected' : ''; ?>>Nope nope nope!</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ALLOW DOWNLOAD?</label>
                        <select name="allow_download" class="full-width-select">
                            <option value="1" <?php echo ($post['allow_download'] == 1) ? 'selected' : ''; ?>>ENABLED</option>
                            <option value="0" <?php echo ($post['allow_download'] == 0) ? 'selected' : ''; ?>>DISABLED</option>
                        </select>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>DOWNLOAD URL (EXTERNAL)<?php if (($settings['download_link_required'] ?? '0') === '1'): ?> <span style="color:var(--danger, #cc4444);">*</span><?php endif; ?></label>
                        <input type="text" name="download_url" value="<?php echo htmlspecialchars($post['download_url'] ?? ''); ?>" placeholder="Google Drive, Dropbox, etc. Leave blank for local file.">
                    </div>

                    <div class="lens-input-wrapper">
                        <label>REFERENCE SIGNAL</label>
                        <div class="preview-frame">
                            <img src="<?php echo $post['img_file']; ?>" class="swap-preview">
                        </div>
                        <button type="button" class="btn-smack mt-8" onclick="SnapPhotoEditor.open('<?php echo htmlspecialchars($post['img_file'], ENT_QUOTES); ?>', <?php echo (int)$post['post_id']; ?>)">Edit Image</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="box">
            <h3>FRAME & DISPLAY OPTIONS</h3>
            <p class="dim exif-hint">Per-image picture frame customisation for gallery skins. Leave at defaults to use skin-wide settings.</p>

            <div class="meta-grid">
                <div class="lens-input-wrapper">
                    <label>FRAME COLOUR</label>
                    <div class="frame-color-row">
                        <input type="color" name="frame_color" value="<?php echo htmlspecialchars($display_opts['frame_color'] ?? ($settings['htbs_frame_color'] ?? '#2c2017')); ?>" class="color-picker-input">
                        <?php if (!empty($palette)): ?>
                            <div class="palette-swatches" data-target="frame_color">
                                <?php foreach ($palette as $hex): ?>
                                    <span class="swatch" style="background:<?php echo htmlspecialchars($hex); ?>" data-color="<?php echo htmlspecialchars($hex); ?>" title="<?php echo htmlspecialchars($hex); ?>"></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="lens-input-wrapper">
                    <label>FRAME WIDTH <span class="range-val" id="frame-width-val"><?php echo (int)($display_opts['frame_width'] ?? ($settings['htbs_frame_width'] ?? 8)); ?>px</span></label>
                    <input type="range" name="frame_width" min="3" max="20" value="<?php echo (int)($display_opts['frame_width'] ?? ($settings['htbs_frame_width'] ?? 8)); ?>" oninput="document.getElementById('frame-width-val').textContent=this.value+'px'">
                </div>

                <div class="lens-input-wrapper">
                    <label>MAT COLOUR</label>
                    <div class="frame-color-row">
                        <input type="color" name="mat_color" value="<?php echo htmlspecialchars($display_opts['mat_color'] ?? ($settings['htbs_mat_color'] ?? '#f5f0eb')); ?>" class="color-picker-input">
                        <?php if (!empty($palette)): ?>
                            <div class="palette-swatches" data-target="mat_color">
                                <?php foreach ($palette as $hex): ?>
                                    <span class="swatch" style="background:<?php echo htmlspecialchars($hex); ?>" data-color="<?php echo htmlspecialchars($hex); ?>" title="<?php echo htmlspecialchars($hex); ?>"></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="lens-input-wrapper">
                    <label>MAT WIDTH <span class="range-val" id="mat-width-val"><?php echo (int)($display_opts['mat_width'] ?? ($settings['htbs_mat_width'] ?? 24)); ?>px</span></label>
                    <input type="range" name="mat_width" min="8" max="60" value="<?php echo (int)($display_opts['mat_width'] ?? ($settings['htbs_mat_width'] ?? 24)); ?>" oninput="document.getElementById('mat-width-val').textContent=this.value+'px'">
                </div>

                <div class="lens-input-wrapper">
                    <label>BEVEL STYLE</label>
                    <select name="bevel_style" class="full-width-select">
                        <?php $cur_bevel = $display_opts['bevel_style'] ?? ($settings['htbs_bevel_style'] ?? 'single'); ?>
                        <option value="none" <?php echo $cur_bevel === 'none' ? 'selected' : ''; ?>>None</option>
                        <option value="single" <?php echo $cur_bevel === 'single' ? 'selected' : ''; ?>>Single</option>
                        <option value="double" <?php echo $cur_bevel === 'double' ? 'selected' : ''; ?>>Double</option>
                    </select>
                </div>

                <div class="lens-input-wrapper">
                    <label>EXTRACTED PALETTE</label>
                    <?php if (!empty($palette)): ?>
                        <div class="palette-preview-row">
                            <?php foreach ($palette as $hex): ?>
                                <span class="palette-chip" style="background:<?php echo htmlspecialchars($hex); ?>" title="<?php echo htmlspecialchars($hex); ?> (click to copy)" onclick="navigator.clipboard.writeText('<?php echo htmlspecialchars($hex); ?>')"></span>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="dim">No palette extracted. Run backfill or re-upload.</p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-action-row mt-10">
                <button type="submit" name="reset_frame_options" value="1" class="btn-secondary" onclick="return confirm('Reset frame options to skin defaults?')">RESET TO DEFAULTS</button>
            </div>
        </div>

        <?php if (($settings['exif_display_enabled'] ?? '1') !== '0'): ?>
        <div class="box">
            <h3>TECHNICAL SPECIFICATIONS (EXIF OVERRIDES)</h3>

            <div class="meta-grid">
                <div class="lens-input-wrapper">
                    <label>CAMERA MODEL</label>
                    <input type="text" name="camera_model" value="<?php echo htmlspecialchars($exif['camera'] ?? ''); ?>">
                </div>
                
                <div class="lens-input-wrapper">
                    <label>LENS INFO</label>
                    <div class="input-control-row">
                        <input type="text" name="lens_info" id="meta-lens" value="<?php echo htmlspecialchars($exif['lens'] ?? ''); ?>" >
                        <label class="built-in-label" ><input type="checkbox" id="fixed-lens-check" <?php echo (($exif['lens'] ?? '') === 'Built-in') ? 'checked' : ''; ?>> Built-in</label>
                    </div>
                </div>
                
                <div class="lens-input-wrapper">
                    <label>FOCAL LENGTH</label>
                    <input type="text" name="focal_length" value="<?php echo htmlspecialchars($exif['focal'] ?? ''); ?>">
                </div>
                
                <div class="lens-input-wrapper">
                    <label>FILM STOCK</label>
                    <div class="input-control-row">
                        <input type="text" name="film_stock" id="meta-film" value="<?php echo htmlspecialchars($post['img_film'] ?? ''); ?>" >
                        <label class="built-in-label" ><input type="checkbox" name="film_na" id="film-na-check" <?php echo (($post['img_film'] ?? '') === 'N/A') ? 'checked' : ''; ?>> N/A</label>
                    </div>
                </div>
                
                <div class="lens-input-wrapper">
                    <label>ISO</label>
                    <input type="text" name="iso_speed" value="<?php echo htmlspecialchars($exif['iso'] ?? ''); ?>">
                </div>
                
                <div class="lens-input-wrapper">
                    <label>APERTURE</label>
                    <input type="text" name="aperture" value="<?php echo htmlspecialchars($exif['aperture'] ?? ''); ?>">
                </div>
                
                <div class="lens-input-wrapper">
                    <label>SHUTTER SPEED</label>
                    <input type="text" name="shutter_speed" value="<?php echo htmlspecialchars($exif['shutter'] ?? ''); ?>">
                </div>
                
                <div class="lens-input-wrapper">
                    <label>FLASH FIRED</label>
                    <select name="flash_fire" class="full-width-select">
                        <option value="No" <?php echo ($exif['flash'] ?? '') === 'No' ? 'selected' : ''; ?>>No</option>
                        <option value="Yes" <?php echo ($exif['flash'] ?? '') === 'Yes' ? 'selected' : ''; ?>>Yes</option>
                    </select>
                </div>
            </div>

        </div>
        <?php endif; ?>

            <button type="submit" class="master-update-btn">FIX UP YOUR @#$% UP</button>
    </form>
</div>

<style>
.frame-color-row { display: flex; align-items: center; gap: 8px; }
.color-picker-input { width: 50px; height: 34px; border: 1px solid #333; padding: 2px; cursor: pointer; background: #111; }
.palette-swatches { display: flex; gap: 4px; }
.palette-swatches .swatch { width: 24px; height: 24px; border-radius: 3px; cursor: pointer; border: 1px solid #444; transition: transform 0.15s; }
.palette-swatches .swatch:hover { transform: scale(1.2); border-color: #aaa; }
.palette-preview-row { display: flex; gap: 6px; }
.palette-chip { width: 36px; height: 36px; border-radius: 4px; cursor: pointer; border: 1px solid #444; transition: transform 0.15s; }
.palette-chip:hover { transform: scale(1.15); border-color: #aaa; }
.range-val { color: #888; font-size: 0.85em; margin-left: 6px; }
.btn-secondary { background: #333; color: #aaa; border: 1px solid #555; padding: 6px 14px; cursor: pointer; font-size: 0.8em; text-transform: uppercase; }
.btn-secondary:hover { background: #444; color: #fff; }
</style>
<script src="assets/js/ss-engine-admin-ui.js?v=<?php echo time(); ?>"></script>
<script>
    window.addEventListener('DOMContentLoaded', () => {
        if(typeof updateLabel === "function") {
            updateLabel('cat');
            updateLabel('album');
            updateLabel('collection');
        }
    });
</script>
<script src="assets/js/smack-post-paragraphs.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script src="assets/js/shortcode-toolbar.js"></script>
<script src="assets/js/smack-longform-image-blocks.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<script>
// Palette swatch click → set corresponding colour picker
document.querySelectorAll('.palette-swatches .swatch').forEach(s => {
    s.addEventListener('click', () => {
        const target = s.closest('.palette-swatches').dataset.target;
        const input = document.querySelector('input[name="' + target + '"]');
        if (input) input.value = s.dataset.color;
    });
});
</script>
<link rel="stylesheet" href="assets/css/ss-engine-photo-editor.css?v=079L">
<script src="assets/js/ss-engine-photo-editor.js?v=079L"></script>
<link rel="stylesheet" href="assets/css/ss-engine-ai-enrichment.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
<script src="assets/js/ss-engine-ai-enrichment.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
