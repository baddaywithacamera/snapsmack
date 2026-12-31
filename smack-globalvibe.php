<?php
/**
 * SNAPSMACK - Global appearance and theme settings
 *
 * Manages public and admin theme selection, discovery, and activation.
 * Per-theme customization and CSS overrides are handled in smack-skin.php.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';
require_once 'core/svg-sanitizer.php';   // sanitize admin-uploaded SVG branding

// --- THEME DISCOVERY ---
// Scans available skins and admin themes, populating selector dropdowns.

$active_skin_db  = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'active_skin'")->fetchColumn();
$active_theme_db = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'active_theme'")->fetchColumn();

// --- PUBLIC SKIN DISCOVERY ---
$skin_dirs       = array_filter(glob('skins/*'), 'is_dir');
$available_skins = [];
foreach ($skin_dirs as $dir) {
    $slug = basename($dir);
    if (file_exists($dir . '/manifest.json')) {
        $temp_manifest = snapsmack_load_manifest($dir . '/manifest.json');
        if (is_array($temp_manifest)) {
            $available_skins[$slug] = $temp_manifest['name'] ?? ucfirst($slug);
        }
    }
}

$current_db_active = $active_skin_db ?: array_key_first($available_skins);
$manifest = [];
if ($current_db_active && skin_manifest_exists($current_db_active)) {
    $manifest = load_skin_manifest($current_db_active);
}

// --- PIMPOTRON ENGINE DETECTION ---
// If the active skin manifest declares engines.pimpotron, the Wall Engine
// Link control is disabled — Pimpotron owns the hero stage exclusively.
$pimpotron_active = !empty($manifest['engines']['pimpotron']);
$supports_wall    = !empty($manifest['features']['supports_wall']);
$wall_unavailable = $pimpotron_active || !$supports_wall;

// ── Footer slot helper ────────────────────────────────────────────────────────
function footer_slot_state($settings, $key, $default = 'on') {
    return $settings[$key] ?? $default;
}

// --- ADMIN THEME DISCOVERY ---
$admin_themes = [];
$theme_dirs   = array_filter(glob('assets/adminthemes/*'), 'is_dir');
foreach ($theme_dirs as $dir) {
    $slug          = basename($dir);
    $manifest_path = "{$dir}/{$slug}-manifest.php";
    $meta          = [];
    if (file_exists($manifest_path)) {
        $meta = include $manifest_path;
    }
    if (!is_array($meta)) {
        $meta = [
            'name'        => strtoupper(str_replace('-', ' ', $slug)),
            'version'     => '1.0',
            'description' => 'No valid manifest found. Fallback engaged.',
            'author'      => 'System'
        ];
    }
    // Skip hidden system themes (e.g. pulsing alert themes) — not user-selectable.
    if (!empty($meta['hidden'])) continue;
    $admin_themes[$slug] = $meta;
}

require_once 'core/shortcode-vocabulary.php';
$greymatter_locked = snap_greycodes_enabled($settings);
$session_theme     = $_SESSION['user_preferred_skin'] ?? null;
$db_admin_theme    = $session_theme ?: ($active_theme_db ? trim($active_theme_db) : 'midnight-lime');
$active_admin_slug = array_key_exists($db_admin_theme, $admin_themes) ? $db_admin_theme : 'midnight-lime';

$current_admin_meta = $admin_themes[$active_admin_slug] ?? [
    'name'        => $active_admin_slug,
    'description' => 'Admin theme manifest missing.',
    'version'     => '1.0',
    'author'      => 'System'
];

// -------------------------------------------------------------------------
// 2. POST HANDLER
// -------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_global_appearance'])) {

    // A. Handle Admin Theme Change
    if (!$greymatter_locked && isset($admin_themes[$_POST['active_admin_theme'] ?? ''])) {
        $chosen_theme = $_POST['active_admin_theme'];

        $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('active_theme', ?) ON DUPLICATE KEY UPDATE setting_val = ?");
        $stmt->execute([$chosen_theme, $chosen_theme]);

        $stmt = $pdo->prepare("UPDATE snap_users SET preferred_skin = ? WHERE username = ?");
        $stmt->execute([$chosen_theme, $_SESSION['user_login']]);

        $_SESSION['user_preferred_skin'] = $chosen_theme;
    }

    // B. Handle Global Settings (including Masthead, Image Engine, Footer, Wall)
    if (isset($_POST['settings']) && is_array($_POST['settings'])) {
        $v_settings = $_POST['settings'];

        // --- FAVICON UPLOAD (Image Engine) ---
        if (!empty($_FILES['favicon_upload']['name'])) {
            $target_dir = 'assets/img/';
            if (!is_dir($target_dir)) mkdir($target_dir, 0755, true);
            $fav_allowed_ext  = ['ico', 'png', 'svg'];
            $fav_allowed_mime = ['image/x-icon', 'image/vnd.microsoft.icon', 'image/png', 'image/svg+xml'];
            $fav_ext  = strtolower(pathinfo($_FILES['favicon_upload']['name'], PATHINFO_EXTENSION));
            $finfo    = finfo_open(FILEINFO_MIME_TYPE);
            $fav_mime = finfo_file($finfo, $_FILES['favicon_upload']['tmp_name']);
            finfo_close($finfo);
            if (in_array($fav_ext, $fav_allowed_ext) && in_array($fav_mime, $fav_allowed_mime)) {
                $fav_target = $target_dir . 'favicon.' . $fav_ext;
                if ($fav_ext === 'svg' || $fav_mime === 'image/svg+xml') {
                    // Never serve a raw admin SVG — strip scripts/entities/externals first.
                    $fav_clean = snapsmack_sanitize_branding_svg($_FILES['favicon_upload']['tmp_name'], $svg_err);
                    if ($fav_clean === null) {
                        $branding_err = 'Favicon rejected: ' . $svg_err;
                    } elseif (@file_put_contents($fav_target, $fav_clean, LOCK_EX) !== false) {
                        $v_settings['favicon_url'] = '/assets/img/favicon.' . $fav_ext;
                    }
                } elseif (move_uploaded_file($_FILES['favicon_upload']['tmp_name'], $fav_target)) {
                    $v_settings['favicon_url'] = '/assets/img/favicon.' . $fav_ext;
                }
            }
        }

        // --- MASTHEAD LOGO UPLOAD ---
        if (!empty($_FILES['site_logo_file']['name'])) {
            $upload_dir = 'assets/img/';
            if (!is_dir($upload_dir)) { mkdir($upload_dir, 0755, true); }

            $mast_allowed_ext  = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp'];
            $mast_allowed_mime = ['image/jpeg', 'image/png', 'image/gif', 'image/svg+xml', 'image/webp'];
            $mast_ext   = strtolower(pathinfo($_FILES['site_logo_file']['name'], PATHINFO_EXTENSION));
            $mast_finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mast_mime  = finfo_file($mast_finfo, $_FILES['site_logo_file']['tmp_name']);
            finfo_close($mast_finfo);

            if (in_array($mast_ext, $mast_allowed_ext) && in_array($mast_mime, $mast_allowed_mime)) {
                $file_name   = preg_replace("/[^a-zA-Z0-9\._-]/", "", basename($_FILES['site_logo_file']['name']));
                $target_file = $upload_dir . time() . '_' . $file_name;
                $logo_saved  = false;
                if ($mast_ext === 'svg' || $mast_mime === 'image/svg+xml') {
                    // Never serve a raw admin SVG — strip scripts/entities/externals first.
                    $logo_clean = snapsmack_sanitize_branding_svg($_FILES['site_logo_file']['tmp_name'], $svg_err);
                    if ($logo_clean === null) {
                        $branding_err = 'Logo rejected: ' . $svg_err;
                    } else {
                        $logo_saved = (@file_put_contents($target_file, $logo_clean, LOCK_EX) !== false);
                    }
                } else {
                    $logo_saved = move_uploaded_file($_FILES['site_logo_file']['tmp_name'], $target_file);
                }
                if ($logo_saved) {
                    $v_settings['site_logo'] = $target_file;
                    // Single source of truth for the logo: this is now the ONLY logo
                    // uploader (the duplicate Image Engine "HEADER LOGO ASSET" box is
                    // gone). Mirror to header_logo_url so every consumer picks it up —
                    // ALFRED/STANLEY/WWI header chains, photogram, and new-horizon's OG
                    // image all read header_logo_url. (0.7.399)
                    $v_settings['header_logo_url'] = '/' . ltrim($target_file, '/');
                }
            }
        }

        foreach ($v_settings as $vk => $vv) {
            $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
            $stmt->execute([$vk, $vv, $vv]);
        }
    }

    // C. Handle Sticky Header Settings
    if (isset($_POST['sticky_header_section'])) {
        $sh_stmt = $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?"
        );

        $sh_enabled = isset($_POST['sticky_header_enabled']) ? '1' : '0';
        $sh_stmt->execute(['sticky_header_enabled', $sh_enabled, $sh_enabled]);

        $sh_opacity = max(0, min(100, (int)($_POST['sticky_header_opacity'] ?? 12)));
        $sh_stmt->execute(['sticky_header_opacity', $sh_opacity, $sh_opacity]);

        $sh_blur = max(0, min(30, (int)($_POST['sticky_header_blur'] ?? 14)));
        $sh_stmt->execute(['sticky_header_blur', $sh_blur, $sh_blur]);
    }

    if (!empty($branding_err)) {
        header("Location: smack-globalvibe.php?msg=" . rawurlencode($branding_err));
        exit;
    }
    header("Location: smack-globalvibe.php?msg=CALIBRATED");
    exit;
}

// -------------------------------------------------------------------------
// 3. RENDER
// -------------------------------------------------------------------------

$page_title = "Global Vibe";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <h2>GLOBAL APPEARANCE SETTINGS</h2>

    <div class="box appearance-controller">
        <div class="skin-meta-wrap">
            <div class="theme-title-display">
                <?php echo strtoupper(htmlspecialchars($current_admin_meta['name'])); ?>
                <span class="theme-version-tag">v<?php echo htmlspecialchars($current_admin_meta['version']); ?></span>
            </div>
            <p class="skin-desc-text">
                <?php echo htmlspecialchars($current_admin_meta['description']); ?>
            </p>
            <div class="dim">
                BY <?php echo strtoupper(htmlspecialchars($current_admin_meta['author'])); ?>
                <?php if (!empty($current_admin_meta['support'])): ?>
                    | <a href="mailto:<?php echo htmlspecialchars($current_admin_meta['support']); ?>" class="support-link">SUPPORT</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="skin-selector-wrap">
            <form method="POST">
                <label>CORE ADMIN THEME</label>
                <?php if ($greymatter_locked): ?>
                    <div class="read-only-display">Greymatter classic</div>
                    <a href="smack-settings.php#greymatter-mode">Change editor vocabulary and admin colours in Configuration</a>
                <?php else: ?>
                <select name="active_admin_theme" onchange="this.form.submit()">
                    <?php foreach ($admin_themes as $slug => $meta): ?>
                        <option value="<?php echo htmlspecialchars($slug); ?>" <?php echo ($active_admin_slug == $slug) ? 'selected' : ''; ?>>
                            <?php echo strtoupper(htmlspecialchars($meta['name'])); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="save_global_appearance" value="1">
                <?php endif; ?>
            </form>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <?php if ($_GET['msg'] === 'CALIBRATED'): ?>
            <div class="alert alert-success">> SYSTEM APPEARANCE CALIBRATED</div>
        <?php else: ?>
            <div class="alert alert-error">> <?php echo htmlspecialchars($_GET['msg']); ?></div>
        <?php endif; ?>
    <?php endif; ?>

    <form method="POST" enctype="multipart/form-data">
        <div id="smack-skin-config-wrap">

            <div class="box">
                <h3>GLOBAL BRANDING (MASTHEAD)</h3>
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <label>MASTHEAD MODE</label>
                        <?php if (($settings['site_mode'] ?? 'photoblog') === 'carousel'): ?>
                        <div class="read-only-display">Plain Text — GramOfSmack mastheads are text-only</div>
                        <input type="hidden" name="settings[header_type]" value="text">
                        <?php else: ?>
                        <select name="settings[header_type]" onchange="document.getElementById('logo-upload-group').classList.toggle('d-none', this.value !== 'image');">
                            <option value="text" <?php echo (($settings['header_type'] ?? 'text') == 'text') ? 'selected' : ''; ?>>Plain Text (Public Skin Font)</option>
                            <option value="image" <?php echo (($settings['header_type'] ?? 'text') == 'image') ? 'selected' : ''; ?>>Custom Logo Image</option>
                        </select>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper<?php echo ((($settings['header_type'] ?? 'text') == 'image') && (($settings['site_mode'] ?? 'photoblog') !== 'carousel')) ? '' : ' d-none'; ?>" id="logo-upload-group">
                        <label>UPLOAD LOGO (PNG/SVG)</label>
                        <input type="file" name="site_logo_file" accept="image/*" class="file-input-raw">
                        <?php if (!empty($settings['site_logo'])): ?>
                            <div class="logo-preview-box">
                                <span class="dim">ACTIVE LOGO:</span><br>
                                <img src="<?php echo BASE_URL . htmlspecialchars($settings['site_logo']); ?>" class="logo-preview-img">
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>


            <div class="box">
                <h3>STICKY HEADER</h3>
                <input type="hidden" name="sticky_header_section" value="1">
                <div class="dash-grid">
                    <div class="lens-input-wrapper">
                        <label>
                            <input type="checkbox" name="sticky_header_enabled" value="1" <?php echo ($settings['sticky_header_enabled'] ?? '0') === '1' ? 'checked' : ''; ?>>
                            ENABLE STICKY HEADER <span class="field-tip" data-tip="Header stays pinned to the top on scroll. Goes transparent while idle, snaps back opaque on hover. Skins with their own fixed headers are automatically excluded.">ⓘ</span>
                        </label>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>BACKGROUND OPACITY (TRANSPARENT STATE) <span class="field-tip" data-tip="0% = fully see-through, 100% = fully opaque.">ⓘ</span></label>
                        <div class="flex-mid gap-10">
                            <input type="range" name="sticky_header_opacity" min="0" max="100" value="<?php echo htmlspecialchars($settings['sticky_header_opacity'] ?? '12'); ?>" class="quota-globalvibe-n01" oninput="this.nextElementSibling.textContent = this.value + '%'">
                            <span class="mw-40 mono"><?php echo htmlspecialchars($settings['sticky_header_opacity'] ?? '12'); ?>%</span>
                        </div>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>BACKDROP BLUR <span class="field-tip" data-tip="Glass-morphism blur. Higher = more frosted glass. 0 = no blur.">ⓘ</span></label>
                        <div class="flex-mid gap-10">
                            <input type="range" name="sticky_header_blur" min="0" max="30" value="<?php echo htmlspecialchars($settings['sticky_header_blur'] ?? '14'); ?>" class="quota-globalvibe-n02" oninput="this.nextElementSibling.textContent = this.value + 'px'">
                            <span class="mw-40 mono"><?php echo htmlspecialchars($settings['sticky_header_blur'] ?? '14'); ?>px</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ── FOOTER CONFIGURATION ──────────────────────────────────── -->
            <div class="box">
                <h3>FOOTER CONFIGURATION</h3>
                <p class="dim">Configure which elements appear in the public site footer. Each slot can be ON (default content), CUSTOM (your text), or OFF. RSS cannot be disabled.</p>

                <?php
                $footer_slots = [
                    ['key' => 'copyright', 'label' => 'COPYRIGHT',     'hint' => 'Default: &copy; {YEAR} {BLOG NAME}',                     'placeholder' => 'e.g. &copy; 2026 My Photo Blog',     'default' => 'on'],
                    ['key' => 'email',     'label' => 'EMAIL',         'hint' => 'Default: reverse-encoded site email (spam protection).', 'placeholder' => 'e.g. contact@example.com',            'default' => 'on'],
                    ['key' => 'theme',     'label' => 'CURRENT THEME', 'hint' => 'Default: shows active skin name.',                       'placeholder' => 'e.g. Designed by Example Studio',    'default' => 'on'],
                    ['key' => 'powered',   'label' => 'POWERED BY',    'hint' => 'Default: POWERED BY SNAPSMACK {VERSION}',                'placeholder' => 'e.g. Built with love and caffeine',   'default' => 'on'],
                ];
                ?>

                <div class="post-layout-grid">
                    <div class="post-col-left">
                        <?php foreach (array_slice($footer_slots, 0, 2) as $slot):
                            $state_key  = 'footer_slot_' . $slot['key'];
                            $custom_key = 'footer_slot_' . $slot['key'] . '_custom';
                            $state      = footer_slot_state($settings, $state_key, $slot['default']);
                            $custom_val = $settings[$custom_key] ?? '';
                        ?>
                        <div class="lens-input-wrapper">
                            <label><?php echo $slot['label']; ?> SLOT <span class="field-tip" data-tip="<?php echo htmlspecialchars(strip_tags($slot['hint'])); ?>">ⓘ</span></label>
                            <select name="settings[<?php echo $state_key; ?>]" class="footer-slot-toggle" data-target="<?php echo $custom_key; ?>">
                                <option value="on"     <?php echo ($state === 'on')     ? 'selected' : ''; ?>>ON (DEFAULT)</option>
                                <option value="custom" <?php echo ($state === 'custom') ? 'selected' : ''; ?>>CUSTOM TEXT</option>
                                <option value="off"    <?php echo ($state === 'off')    ? 'selected' : ''; ?>>OFF</option>
                            </select>
                            <div class="footer-custom-field<?php echo ($state === 'custom') ? '' : ' d-none'; ?>" id="field-<?php echo $custom_key; ?>">
                                <input type="text" name="settings[<?php echo $custom_key; ?>]"
                                       value="<?php echo htmlspecialchars($custom_val); ?>"
                                       placeholder="<?php echo $slot['placeholder']; ?>">
                            </div>
                        </div>
                        <?php if ($slot['key'] === 'copyright'): ?>
                        <div class="lens-input-wrapper">
                            <label for="footer-copyright-holder">COPYRIGHT HOLDER</label>
                            <input type="text" id="footer-copyright-holder" name="settings[footer_copyright_holder]"
                                   value="<?php echo htmlspecialchars($settings['footer_copyright_holder'] ?? ''); ?>">
                            <span class="dim text-0-82">Used when Copyright is On. Leave blank to use the blog name.</span>
                        </div>
                        <?php endif; ?>
                        <?php endforeach; ?>

                        <div class="lens-input-wrapper">
                            <label>RSS SLOT <span class="field-tip" data-tip="Links to your site RSS feed. Cannot be disabled.">ⓘ</span></label>
                            <div class="read-only-display">ALWAYS ON — CANNOT BE DISABLED</div>
                        </div>
                    </div>

                    <div class="post-col-right">
                        <?php foreach (array_slice($footer_slots, 2, 2) as $slot):
                            $state_key  = 'footer_slot_' . $slot['key'];
                            $custom_key = 'footer_slot_' . $slot['key'] . '_custom';
                            $state      = footer_slot_state($settings, $state_key, $slot['default']);
                            $custom_val = $settings[$custom_key] ?? '';
                        ?>
                        <div class="lens-input-wrapper">
                            <label><?php echo $slot['label']; ?> SLOT <span class="field-tip" data-tip="<?php echo htmlspecialchars(strip_tags($slot['hint'])); ?>">ⓘ</span></label>
                            <select name="settings[<?php echo $state_key; ?>]" class="footer-slot-toggle" data-target="<?php echo $custom_key; ?>">
                                <option value="on"     <?php echo ($state === 'on')     ? 'selected' : ''; ?>>ON (DEFAULT)</option>
                                <option value="custom" <?php echo ($state === 'custom') ? 'selected' : ''; ?>>CUSTOM TEXT</option>
                                <option value="off"    <?php echo ($state === 'off')    ? 'selected' : ''; ?>>OFF</option>
                            </select>
                            <div class="footer-custom-field<?php echo ($state === 'custom') ? '' : ' d-none'; ?>" id="field-<?php echo $custom_key; ?>">
                                <input type="text" name="settings[<?php echo $custom_key; ?>]"
                                       value="<?php echo htmlspecialchars($custom_val); ?>"
                                       placeholder="<?php echo $slot['placeholder']; ?>">
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="lens-input-wrapper mt-14">
                    <label>FOOTER TEXT CASE <span class="field-tip" data-tip="Render the entire footer bar in lowercase. Applies to every theme.">ⓘ</span></label>
                    <select name="settings[footer_lowercase]">
                        <option value="0" <?php echo (($settings['footer_lowercase'] ?? '0') === '1') ? '' : 'selected'; ?>>NORMAL (AS WRITTEN)</option>
                        <option value="1" <?php echo (($settings['footer_lowercase'] ?? '0') === '1') ? 'selected' : ''; ?>>all lowercase</option>
                    </select>
                </div>
            </div>

            <!-- ── IMAGE ENGINE ───────────────────────────────────────────── -->
            <div class="box">
                <h3>IMAGE ENGINE (SERVER-SIDE PROCESSING)</h3>
                <div class="post-layout-grid">
                    <div class="post-col-left">
                        <?php $res_pick = strtolower(trim((string)($settings['image_max_resolution'] ?? 'custom'))); ?>
                        <label>MAX RESOLUTION <span class="field-tip" data-tip="How large photos are stored. Full HD and 4K set the longest edge for you; Custom uses the width/height fields below. Bigger uploads are always scaled down to fit — never rejected.">ⓘ</span></label>
                        <select name="settings[image_max_resolution]">
                            <option value="fullhd" <?php echo $res_pick === 'fullhd' ? 'selected' : ''; ?>>FULL HD (1920 PX LONG EDGE)</option>
                            <option value="4k"     <?php echo $res_pick === '4k'     ? 'selected' : ''; ?>>4K (3840 PX LONG EDGE)</option>
                            <option value="custom" <?php echo ($res_pick !== 'fullhd' && $res_pick !== '4k') ? 'selected' : ''; ?>>CUSTOM (USE WIDTH / HEIGHT BELOW)</option>
                        </select>

                        <label>LANDSCAPE MAX WIDTH (PX)</label>
                        <input type="number" name="settings[max_width_landscape]" value="<?php echo htmlspecialchars($settings['max_width_landscape'] ?? 2500); ?>">

                        <label>PORTRAIT MAX HEIGHT (PX)</label>
                        <input type="number" name="settings[max_height_portrait]" value="<?php echo htmlspecialchars($settings['max_height_portrait'] ?? 1850); ?>">

                        <label>JPEG COMPRESSION (1-100) <span class="field-tip" data-tip="Only applied when the server actually re-encodes (a resize or rotation). With RE-COMPRESS off, this is used only when a resize forces an encode — otherwise your file's own compression is kept.">ⓘ</span></label>
                        <input type="number" name="settings[jpeg_quality]" value="<?php echo htmlspecialchars($settings['jpeg_quality'] ?? 85); ?>">

                        <label>RESIZE OVERSIZED IMAGES <span class="field-tip" data-tip="ON: downscale anything larger than the max width/height above. OFF: store at native size (even 4K/8K).">ⓘ</span></label>
                        <select name="settings[image_resize_enabled]">
                            <option value="1" <?php echo (($settings['image_resize_enabled'] ?? '1') === '0') ? '' : 'selected'; ?>>ON (DOWNSCALE TO LIMITS)</option>
                            <option value="0" <?php echo (($settings['image_resize_enabled'] ?? '1') === '0') ? 'selected' : ''; ?>>OFF (KEEP NATIVE SIZE)</option>
                        </select>

                        <label>RE-COMPRESS ON UPLOAD <span class="field-tip" data-tip="ON: re-encode every upload at the JPEG COMPRESSION above. OFF: pass the original through untouched — your bytes and metadata are preserved (a forced resize/rotation still re-encodes, at max quality). Set BOTH this and RESIZE to OFF for full pass-through.">ⓘ</span></label>
                        <select name="settings[image_recompress_enabled]">
                            <option value="1" <?php echo (($settings['image_recompress_enabled'] ?? '1') === '0') ? '' : 'selected'; ?>>ON (RE-ENCODE AT SET QUALITY)</option>
                            <option value="0" <?php echo (($settings['image_recompress_enabled'] ?? '1') === '0') ? 'selected' : ''; ?>>OFF (PASS ORIGINALS THROUGH)</option>
                        </select>

                        <?php if (($settings['site_mode'] ?? 'photoblog') === 'photoblog'): /* EXIF tags are SMACKONEOUT-only — GramOfSmack & SmackTalk don't write EXIF (IG strips it) */ ?>
                        <label>EXIF ARTIST TAG <span class="field-tip" data-tip="Written into the Artist field of every JPEG upload. Leave blank to skip.">ⓘ</span></label>
                        <input type="text" name="settings[exif_artist]" value="<?php echo htmlspecialchars($settings['exif_artist'] ?? ''); ?>" placeholder="e.g. Sean McCormick">

                        <label>EXIF COPYRIGHT TAG <span class="field-tip" data-tip="Written into the Copyright field of every JPEG upload. Leave blank to skip.">ⓘ</span></label>
                        <input type="text" name="settings[exif_copyright]" value="<?php echo htmlspecialchars($settings['exif_copyright'] ?? ''); ?>" placeholder="e.g. © 2026 Sean McCormick. All rights reserved.">
                        <?php endif; ?>
                    </div>
                    <div class="post-col-right">
                        <!-- The site logo has a single uploader now: GLOBAL BRANDING
                             (MASTHEAD) above. The old duplicate "HEADER LOGO ASSET" box
                             wrote a second key (header_logo_url) and confused which one
                             actually rendered — removed in 0.7.399. -->
                        <label>FAVICON</label>
                        <div class="file-upload-wrapper" onclick="document.getElementById('favicon-input').click()">
                            <div class="file-custom-btn">UPLOAD</div>
                            <div class="file-name-display" id="favicon-name">
                                <?php echo !empty($settings['favicon_url']) ? "CURRENT: " . basename($settings['favicon_url']) : "SELECT FILE (.ICO, .PNG, .SVG)"; ?>
                            </div>
                            <input type="file" name="favicon_upload" id="favicon-input" accept=".ico,.png,.svg,image/x-icon,image/png,image/svg+xml" class="file-input-hidden" onchange="document.getElementById('favicon-name').innerText = this.files[0].name;">
                        </div>
                    </div>
                </div>
            </div>

            <!-- ── FLOATING GALLERY ───────────────────────────────────────── -->
            <div class="box">
                <h3>FLOATING GALLERY</h3>
                <div class="dash-grid">

                    <div class="lens-input-wrapper">
                        <label>ENABLE FLOATING GALLERY <span class="field-tip" data-tip="Enables the gallery-wall.php page. Add the link to your nav via Menu Manager.">ⓘ</span></label>
                        <?php if ($wall_unavailable): ?>
                            <select disabled class="select-locked"><option>DISABLED BY SKIN</option></select>
                            <input type="hidden" name="settings[show_wall_link]" value="0">
                            <span class="dim"><?php echo $pimpotron_active ? 'PIMPOTRON IS ACTIVE &mdash; FLOATING GALLERY IS INCOMPATIBLE.' : 'ACTIVE SKIN DOES NOT SUPPORT THE FLOATING GALLERY.'; ?></span>
                        <?php else: ?>
                            <select name="settings[show_wall_link]">
                                <option value="1" <?php echo (($settings['show_wall_link'] ?? '1') == '1') ? 'selected' : ''; ?>>ENABLED</option>
                                <option value="0" <?php echo (($settings['show_wall_link'] ?? '1') == '0') ? 'selected' : ''; ?>>DISABLED</option>
                            </select>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>ROWS</label>
                        <?php if ($wall_unavailable): ?>
                            <select disabled class="select-locked"><option>DISABLED BY SKIN</option></select>
                            <input type="hidden" name="settings[wall_rows]" value="2">
                        <?php else: ?>
                            <select name="settings[wall_rows]">
                                <?php foreach ([2, 3, 4, 5] as $r): ?>
                                    <option value="<?php echo $r; ?>" <?php echo (($settings['wall_rows'] ?? '2') == $r) ? 'selected' : ''; ?>><?php echo $r; ?> ROWS</option>
                                <?php endforeach; ?>
                            </select>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>IMAGE GAP</label>
                        <?php if ($wall_unavailable): ?>
                            <input type="range" disabled min="4" max="120" value="24">
                            <input type="hidden" name="settings[wall_gap]" value="24">
                        <?php else: ?>
                            <div class="flex-mid gap-12">
                                <input type="range" name="settings[wall_gap]" min="4" max="120" step="2"
                                       value="<?php echo htmlspecialchars($settings['wall_gap'] ?? '24'); ?>"
                                       oninput="this.nextElementSibling.textContent = this.value + 'px'">
                                <span><?php echo htmlspecialchars($settings['wall_gap'] ?? '24'); ?>px</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>SCROLL FRICTION <span class="field-tip" data-tip="Higher = more coast. Lower = stops faster.">ⓘ</span></label>
                        <?php if ($wall_unavailable): ?>
                            <input type="range" disabled min="0.80" max="0.99" value="0.96">
                            <input type="hidden" name="settings[wall_friction]" value="0.96">
                        <?php else: ?>
                            <div class="flex-mid gap-12">
                                <input type="range" name="settings[wall_friction]" min="0.80" max="0.99" step="0.01"
                                       value="<?php echo htmlspecialchars($settings['wall_friction'] ?? '0.96'); ?>"
                                       oninput="this.nextElementSibling.textContent = this.value">
                                <span><?php echo htmlspecialchars($settings['wall_friction'] ?? '0.96'); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>DRAG WEIGHT <span class="field-tip" data-tip="How heavy the drag feels. Higher = more sluggish.">ⓘ</span></label>
                        <?php if ($wall_unavailable): ?>
                            <input type="range" disabled min="0.5" max="5.0" value="2.5">
                            <input type="hidden" name="settings[wall_dragweight]" value="2.5">
                        <?php else: ?>
                            <div class="flex-mid gap-12">
                                <input type="range" name="settings[wall_dragweight]" min="0.5" max="5.0" step="0.1"
                                       value="<?php echo htmlspecialchars($settings['wall_dragweight'] ?? '2.5'); ?>"
                                       oninput="this.nextElementSibling.textContent = this.value">
                                <span><?php echo htmlspecialchars($settings['wall_dragweight'] ?? '2.5'); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>REFLECTION <span class="field-tip" data-tip="Reflects the gallery off the floor.">ⓘ</span></label>
                        <?php if ($wall_unavailable): ?>
                            <select disabled class="select-locked"><option>DISABLED BY SKIN</option></select>
                            <input type="hidden" name="settings[wall_reflect]" value="0">
                        <?php else: ?>
                            <select name="settings[wall_reflect]">
                                <option value="1" <?php echo (($settings['wall_reflect'] ?? '0') == '1') ? 'selected' : ''; ?>>ENABLED</option>
                                <option value="0" <?php echo (($settings['wall_reflect'] ?? '0') == '0') ? 'selected' : ''; ?>>DISABLED</option>
                            </select>
                        <?php endif; ?>
                    </div>

                    <div class="lens-input-wrapper">
                        <label>WALL BACKGROUND COLOUR</label>
                        <?php if ($wall_unavailable): ?>
                            <input type="color" disabled value="#000000">
                        <?php else: ?>
                            <div class="color-picker-container">
                                <input type="color" name="settings[wall_theme]" value="<?php echo htmlspecialchars($settings['wall_theme'] ?? '#000000'); ?>">
                                <span class="hex-display"><?php echo strtoupper(htmlspecialchars($settings['wall_theme'] ?? '#000000')); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>

                </div>
            </div>

        </div>

        <div class="form-action-row">
            <button type="submit" name="save_global_appearance" class="master-update-btn">SAVE GLOBAL APPEARANCE SETTINGS</button>
        </div>
    </form>
</div>

<script src="assets/js/smack-globalvibe-footer.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
