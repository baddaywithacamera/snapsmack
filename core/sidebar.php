<?php
/**
 * SNAPSMACK - Admin Sidebar Navigation
 *
 * Accordion-style sidebar with four collapsible sections.
 * "The Good Shit" opens by default; whichever section contains
 * the current page auto-opens instead when navigating.
 * Only one section is open at a time.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




$current_page = basename($_SERVER['PHP_SELF']);

// FEDISTRUCTURE photo-challenge installs deliberately expose a reduced control
// surface. Keep the shared SnapSmack pages and federation machinery, but do not
// advertise blog-only archive structures or the general help system.
$_sidebar_photochallenge = ($settings['distribution_profile'] ?? '') === 'photo-challenge'
                        || ($settings['photochallenge_enabled'] ?? '0') === '1';
if ($_sidebar_photochallenge) {
    require __DIR__ . '/sidebar-photochallenge.php';
    return;
}

// --- UI MODE ---
// ui_mode is per-user — stored in snap_users, loaded into session at login
$_ui_pimpmobile    = ($_SESSION['user_ui_mode'] ?? 'bigwheel') === 'pimpmobile';
$_longform_enabled = ($settings['enable_longform'] ?? '0')        === '1';
$_site_is_carousel = ($settings['site_mode']      ?? 'photoblog') === 'carousel';
$_site_is_smacktalk = ($settings['site_mode']     ?? 'photoblog') === 'smacktalk';
// SMACKTHEMUP publishes from SNAP SLAPPER only — no browser composer (spec §5.1),
// so the "New Post" nav link is hidden. It still renders/organizes like the
// GRAMOFSMACK grid family otherwise.
$_site_is_smackthemup = ($settings['site_mode']   ?? 'photoblog') === 'smackthemup';

// --- CONDITIONAL PIMPOTRON DETECTION ---
$_sidebar_pimpotron = false;
$_sidebar_crossover = false;
if (!empty($settings['active_skin'])) {
    $_sidebar_skin_slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $settings['active_skin']);
    $_sidebar_manifest_path = "skins/{$_sidebar_skin_slug}/manifest.json";
    if (file_exists($_sidebar_manifest_path)) {
        try {
            $_sidebar_manifest = snapsmack_load_manifest($_sidebar_manifest_path);
        } catch (\Throwable $_e) {
            $_sidebar_manifest = [];
            error_log("SnapSmack: failed to load manifest {$_sidebar_manifest_path} — " . $_e->getMessage());
        }
        if (is_array($_sidebar_manifest)) {
            $_sidebar_pimpotron = !empty($_sidebar_manifest['engines']['pimpotron']);
            // 1015D: THE OTHER SIDE screen is listed only for a crossover skin.
            $_sidebar_crossover = ($_sidebar_manifest['crossover'] ?? false) === true;
        }
    }
}

// --- MASTHEAD COVER GATING ---
// The "Masthead Cover" page (smack-masthead.php) configures the full-bleed profile
// COVER image — a feature only skins with a cover masthead use. Today that's Slickr;
// other skins' "masthead" settings (rational-geo, chaplin) are TITLE typography, not
// a cover. Gate the nav link so it only appears for skins that actually render one.
// Prefers a manifest features.masthead_cover flag; falls back to a known slug list so
// no skin file has to change to enable it today.
$_skin_has_masthead = !empty($_sidebar_manifest['features']['masthead_cover'])
                   || in_array(($_sidebar_skin_slug ?? ''), ['slickr'], true);

// --- SECTION / PAGE MAP ---
// Determine which accordion section to auto-open based on the current page.
$_section_map = [
    'good-shit'  => ['smack-admin.php','smack-post-solo.php','smack-post-long.php','smack-manage.php','smack-edit.php','smack-lighttable.php','smack-lt-gram.php','smack-slicer.php','smack-cats.php','smack-albums.php','smack-collections.php','smack-mosaics.php','smack-media.php','smack-sound-library.php','smack-gallery.php','smack-comments.php','smack-fediverse.php','smack-blogroll.php','smack-pages.php','smack-shortcodes.php','smack-privacy.php','smack-tools.php'],
    'fediverse'  => ['smack-pixelfed.php','smack-dms.php','smack-fediverse-portal.php','smack-relay-status.php','smack-sv-followers.php','smack-sv-tools.php','smack-sv-delivery-log.php','smack-directory.php','smack-photochallenge.php'],
    'pimp'       => ['smack-globalvibe.php','smack-other-side.php','smack-masthead.php','smack-skin.php','smack-menu.php','smack-social-dock.php','smack-css.php','smack-scripts.php','smack-appearance-archive.php','smack-appearance-solo.php','smack-appearance-static.php'],
    'boring'     => ['smack-settings.php','smack-users.php','smack-profile.php','smack-community-settings.php','smack-community-users.php','smack-maintenance.php','smack-cron.php','smack-fingerprints.php','smack-backup.php','smack-break-glass.php','smack-ftp.php','smack-2fa.php','smack-verify.php','smack-update.php','smack-schema.php','smack-stats.php','smack-api-keys.php','smack-back.php','smack-multisite.php','smack-multisite-breaches.php','smack-multisite-comments.php','smack-multisite-posts.php','smack-multisite-backup.php','smack-multisite-stats.php','smack-multisite-crosspost.php','smack-multisite-blogroll.php','smack-fleet-settings.php'],
    'help'       => ['smack-help.php','smack-forum.php'],
];
$_active_section = 'good-shit'; // default
foreach ($_section_map as $sec => $_sec_pages) {
    if (in_array($current_page, $_sec_pages)) {
        $_active_section = $sec;
        break;
    }
}
?>

<div class="sidebar">
    <div class="sidebar-top">
        <a href="smack-admin.php" class="sidebar-brand">SNAPSMACK</a>

        <nav class="sidebar-accordion">

            <!-- SECTION 1: The Good Shit -->
            <div class="nav-section<?php echo ($_active_section === 'good-shit') ? ' open' : ''; ?>" data-section="good-shit">
                <button type="button" class="nav-section-toggle">
                    <span class="nav-section-label">The Good Shit</span>
                    <span class="nav-section-arrow"></span>
                </button>
                <ul class="nav-section-links">
                    <li class="<?php echo ($current_page == 'smack-admin.php') ? 'active' : ''; ?>">
                        <a href="smack-admin.php">Dashboard</a>
                    </li>
                    <?php
                    // NEW POST routes by install mode: SMACKTALK → longform editor,
                    // GRAMOFSMACK (carousel) → gram composer, SMACKONEOUT → solo.
                    // (Matches smack-admin.php's dashboard routing.)
                    $_new_post_href  = $_site_is_smacktalk ? 'smack-post-long.php'
                                     : ($_site_is_carousel ? 'smack-post-gram.php' : 'smack-post-solo.php');
                    $_new_post_pages = $_site_is_smacktalk ? ['smack-post-long.php']
                                     : ['smack-post-solo.php','smack-post-gram.php'];
                    ?>
                    <?php // SMACKTHEMUP has no browser composer — publishing is SNAP SLAPPER only (spec §5.1). ?>
                    <?php if (!$_site_is_smackthemup): ?>
                    <li class="<?php echo in_array($current_page, $_new_post_pages) ? 'active' : ''; ?>">
                        <a href="<?php echo $_new_post_href; ?>">New Post</a>
                    </li>
                    <?php endif; ?>
                    <?php // Separate longform link only for non-SMACKTALK sites that enabled longform as an add-on
                          // (on a SMACKTALK site NEW POST already IS the longform editor). ?>
                    <?php if ($_ui_pimpmobile && $_longform_enabled && !$_site_is_smacktalk && !$_site_is_smackthemup): ?>
                    <li class="<?php echo ($current_page == 'smack-post-long.php') ? 'active' : ''; ?>">
                        <a href="smack-post-long.php">New Longform Post</a>
                    </li>
                    <?php endif; ?>
                    <li class="<?php echo ($current_page == 'smack-manage.php' || $current_page == 'smack-edit.php') ? 'active' : ''; ?>">
                        <a href="smack-manage.php">Manage Archive</a>
                    </li>
                    <?php if ($_site_is_carousel): ?>
                    <li class="<?php echo ($current_page == 'smack-lt-gram.php') ? 'active' : ''; ?>">
                        <a href="smack-lt-gram.php">Feed Order</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-slicer.php') ? 'active' : ''; ?>">
                        <a href="smack-slicer.php">Panorama Slicer</a>
                    </li>
                    <?php else: ?>
                    <li class="<?php echo ($current_page == 'smack-lighttable.php') ? 'active' : ''; ?>">
                        <a href="smack-lighttable.php">Light Table</a>
                    </li>
                    <?php endif; ?>
                    <?php if (!$_site_is_carousel): ?>
                    <li class="<?php echo ($current_page == 'smack-cats.php') ? 'active' : ''; ?>">
                        <a href="smack-cats.php">Categories</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-albums.php') ? 'active' : ''; ?>">
                        <a href="smack-albums.php">Albums</a>
                    </li>
                    <?php endif; ?>
                    <?php if ($_ui_pimpmobile && !$_site_is_carousel): ?>
                    <li class="<?php echo ($current_page == 'smack-collections.php') ? 'active' : ''; ?>">
                        <a href="smack-collections.php">Collections</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-mosaics.php') ? 'active' : ''; ?>">
                        <a href="smack-mosaics.php">Mosaic</a>
                    </li>
                    <?php endif; ?>
                    <?php if ($_ui_pimpmobile): ?>
                    <li class="<?php echo ($current_page == 'smack-media.php') ? 'active' : ''; ?>">
                        <a href="smack-media.php">Media Library</a>
                    </li>
                    <?php endif; ?>
                    <?php if (!empty($_sidebar_manifest['features']['music_player'])): ?>
                    <li class="<?php echo ($current_page == 'smack-sound-library.php') ? 'active' : ''; ?>">
                        <a href="smack-sound-library.php">Sound Library</a>
                    </li>
                    <?php endif; ?>
                    <?php if ($_ui_pimpmobile): ?>
                    <li class="<?php echo ($current_page == 'smack-gallery.php') ? 'active' : ''; ?>">
                        <a href="smack-gallery.php">Post Photos</a>
                    </li>
                    <?php endif; ?>

                    <li class="<?php echo ($current_page == 'smack-comments.php') ? 'active' : ''; ?>">
                        <a href="smack-comments.php">Comments</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-fediverse.php') ? 'active' : ''; ?>">
                        <a href="smack-fediverse.php">Interactions</a>
                    </li>

                    <?php if ($_ui_pimpmobile): ?>
                    <li class="<?php echo ($current_page == 'smack-blogroll.php') ? 'active' : ''; ?>">
                        <a href="smack-blogroll.php">Blogroll</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-pages.php') ? 'active' : ''; ?>">
                        <a href="smack-pages.php">Static Pages</a>
                    </li>
                    <?php if (($settings['site_mode'] ?? 'photoblog') !== 'carousel'): ?>
                    <li class="<?php echo ($current_page == 'smack-shortcodes.php') ? 'active' : ''; ?>">
                        <a href="smack-shortcodes.php"><?php echo !empty($greycodes_enabled) ? 'Greycodes' : 'Smackcodes'; ?></a>
                    </li>
                    <?php endif; ?>
                    <li class="<?php echo ($current_page == 'smack-privacy.php') ? 'active' : ''; ?>">
                        <a href="smack-privacy.php">Privacy Policy</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-tools.php') ? 'active' : ''; ?>">
                        <a href="smack-tools.php">Desktop Tools</a>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>

            <?php // FEDIVERSE CONFIG: every item here is administrator-only, so the
                  // whole section is hidden from editor accounts (they can't open any of
                  // it anyway — the denylist in auth-smack.php 403s them). Internal key
                  // stays 'fediverse' for JS/state. ?>
            <?php if (smack_is_admin()): ?>
            <div class="nav-section<?php echo ($_active_section === 'fediverse') ? ' open' : ''; ?>" data-section="fediverse">
                <button type="button" class="nav-section-toggle">
                    <span class="nav-section-label">Set up by the Feds</span>
                    <span class="nav-section-arrow"></span>
                </button>
                <ul class="nav-section-links">
                    <li>
                        <a href="gateway.php" target="_blank" rel="noopener"><?php echo $_site_is_smacktalk ? 'Mastodon Gateway' : 'Pixelfed Gateway'; ?> &#8599;</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-dms.php') ? 'active' : ''; ?>">
                        <a href="smack-dms.php">Messages</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-fediverse-portal.php') ? 'active' : ''; ?>">
                        <a href="smack-fediverse-portal.php">Fediverse Settings</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-relay-status.php') ? 'active' : ''; ?>">
                        <a href="smack-relay-status.php">Relay Status</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-sv-followers.php') ? 'active' : ''; ?>">
                        <a href="smack-sv-followers.php">Followers</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-sv-tools.php') ? 'active' : ''; ?>">
                        <a href="smack-sv-tools.php">Fediverse Publishing Tools</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-sv-delivery-log.php') ? 'active' : ''; ?>">
                        <a href="smack-sv-delivery-log.php">Delivery Log</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-directory.php') ? 'active' : ''; ?>">
                        <a href="smack-directory.php">Photoblogs Directory</a>
                    </li>
                    <?php if (($settings['photochallenge_enabled'] ?? '0') === '1'
                              || ($settings['distribution_profile'] ?? '') === 'photo-challenge'): ?>
                    <li class="<?php echo ($current_page == 'smack-photochallenge.php') ? 'active' : ''; ?>">
                        <a href="smack-photochallenge.php">Photo Challenge</a>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>
            <?php endif; // smack_is_admin — Fediverse Config is admin-only ?>

            <!-- SECTION 2: Pimp Your Ride -->
            <div class="nav-section<?php echo ($_active_section === 'pimp') ? ' open' : ''; ?>" data-section="pimp">
                <button type="button" class="nav-section-toggle">
                    <span class="nav-section-label">Pimp Your Ride</span>
                    <span class="nav-section-arrow"></span>
                </button>
                <ul class="nav-section-links">
                    <li class="<?php echo ($current_page == 'smack-globalvibe.php') ? 'active' : ''; ?>">
                        <a href="smack-globalvibe.php">Global Vibe</a>
                    </li>
                    <?php if ($_sidebar_crossover && smack_is_admin()): ?>
                    <li class="<?php echo ($current_page == 'smack-other-side.php') ? 'active' : ''; ?>">
                        <a href="smack-other-side.php">Other Side Config</a>
                    </li>
                    <?php endif; ?>
                    <?php if ($_skin_has_masthead): ?>
                    <li class="<?php echo ($current_page == 'smack-masthead.php') ? 'active' : ''; ?>">
                        <a href="smack-masthead.php">Masthead Cover</a>
                    </li>
                    <?php endif; ?>
                    <li class="<?php echo ($current_page == 'smack-skin.php') ? 'active' : ''; ?>">
                        <a href="smack-skin.php">Smooth Your Skin</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-menu.php') ? 'active' : ''; ?>">
                        <a href="smack-menu.php">Menu Manager</a>
                    </li>
                    <?php /* Pimpotron nav removed 2026-06-18 — KIOSK engine retired (secaudit 026). */ ?>
                    <?php if ($_ui_pimpmobile): ?>
                    <li class="<?php echo ($current_page == 'smack-social-dock.php') ? 'active' : ''; ?>">
                        <a href="smack-social-dock.php">Social Dock</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-css.php') ? 'active' : ''; ?>">
                        <a href="smack-css.php">Smack Your CSS Up!</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-scripts.php') ? 'active' : ''; ?>">
                        <a href="smack-scripts.php">Smack Your Scripts Up!</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-appearance-archive.php') ? 'active' : ''; ?>">
                        <a href="smack-appearance-archive.php">Archive Appearance</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-appearance-solo.php') ? 'active' : ''; ?>">
                        <a href="smack-appearance-solo.php">Solo Image Appearance</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-appearance-static.php') ? 'active' : ''; ?>">
                        <a href="smack-appearance-static.php">Static Page Appearance</a>
                    </li>
                    <?php endif; ?>
                </ul>
            </div>

            <!-- SECTION 3: Boring Ass Stuff. Label stays saucy in BOTH modes —
                 Big Wheel only trims the item list, it does NOT tame names. -->
            <div class="nav-section<?php echo ($_active_section === 'boring') ? ' open' : ''; ?>" data-section="boring">
                <button type="button" class="nav-section-toggle">
                    <span class="nav-section-label">Boring Ass Stuff</span>
                    <span class="nav-section-arrow"></span>
                </button>
                <ul class="nav-section-links">
                    <li class="<?php echo ($current_page == 'smack-settings.php') ? 'active' : ''; ?>">
                        <a href="smack-settings.php">Configuration</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-update.php') ? 'active' : ''; ?>">
                        <a href="smack-update.php">System Updates</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-schema.php') ? 'active' : ''; ?>">
                        <a href="smack-schema.php">Database Schema</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-back.php') ? 'active' : ''; ?>">
                        <a href="smack-back.php">SMACKBACK Security</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-verify.php') ? 'active' : ''; ?>">
                        <a href="smack-verify.php">Verify Integrity</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-profile.php') ? 'active' : ''; ?>">
                        <a href="smack-profile.php">My Profile</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-2fa.php') ? 'active' : ''; ?>">
                        <a href="smack-2fa.php">Two-Factor Auth</a>
                    </li>
                    <?php if ($_ui_pimpmobile): ?>
                    <li class="<?php echo ($current_page == 'smack-users.php') ? 'active' : ''; ?>">
                        <a href="smack-users.php">User Manager</a>
                    </li>
                    <li class="<?php echo in_array($current_page, ['smack-community-settings.php','smack-community-users.php'], true) ? 'active' : ''; ?>">
                        <a href="smack-community-settings.php">Community</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-maintenance.php') ? 'active' : ''; ?>">
                        <a href="smack-maintenance.php">Site Upkeep</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-cron.php') ? 'active' : ''; ?>">
                        <a href="smack-cron.php">Cron &amp; Jobs</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-fingerprints.php') ? 'active' : ''; ?>">
                        <a href="smack-fingerprints.php">Fingerprints &amp; Bans</a>
                    </li>
                    <li class="<?php echo in_array($current_page, ['smack-backup.php','smack-ftp.php']) ? 'active' : ''; ?>">
                        <a href="smack-backup.php">Backup &amp; Recovery</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-break-glass.php') ? 'active' : ''; ?>">
                        <a href="smack-break-glass.php">Break the Glass</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-stats.php') ? 'active' : ''; ?>">
                        <a href="smack-stats.php">Traffic Stats</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-api-keys.php') ? 'active' : ''; ?>">
                        <a href="smack-api-keys.php">API Keys</a>
                    </li>
                    <?php $fleet_locked = ($settings['multisite_role'] ?? '') === 'hub'
                        && ($settings['smackback_enabled'] ?? '0') === '1'
                        && ($settings['smackback_status'] ?? 'clean') === 'breach'
                        && ($settings['smackback_mode'] ?? 'lockout') !== 'alert'; ?>
                    <li class="<?php echo in_array($current_page, ['smack-multisite.php', 'smack-multisite-breaches.php'], true) ? 'active' : ''; ?>">
                        <a href="<?php echo $fleet_locked ? 'smack-multisite-breaches.php' : 'smack-multisite.php'; ?>">Multisite Management<?php echo $fleet_locked ? ' — Status' : ''; ?></a>
                    </li>
                    <?php endif; // pimpmobile ?>
                </ul>
            </div>

            <!-- SECTION 4: Help -->
            <div class="nav-section<?php echo ($_active_section === 'help') ? ' open' : ''; ?>" data-section="help">
                <button type="button" class="nav-section-toggle">
                    <span class="nav-section-label">Help, I Need Somebody!</span>
                    <span class="nav-section-arrow"></span>
                </button>
                <ul class="nav-section-links">
                    <li class="<?php echo ($current_page == 'smack-help.php') ? 'active' : ''; ?>">
                        <a href="smack-help.php">User Manual</a>
                    </li>
                    <li class="<?php echo ($current_page == 'smack-forum.php') ? 'active' : ''; ?>">
                        <a href="smack-forum.php">Community Forum</a>
                    </li>
                </ul>
            </div>

            <!-- MODE TOGGLE — styled as section header, no drawer, direct form submit -->
            <div class="nav-section nav-section--mode-toggle">
                <form method="POST" action="smack-admin.php">
                    <input type="hidden" name="pimpmobile_action"
                           value="<?php echo $_ui_pimpmobile ? 'switch_to_bigwheel' : 'switch_to_pimpmobile'; ?>">
                    <button type="submit" class="nav-section-toggle">
                        <span class="nav-section-label"><?php echo $_ui_pimpmobile ? 'Switch to Big Wheel' : 'Unlock Pimpmobile'; ?></span>
                    </button>
                </form>
            </div>

        </nav>

    </div>

    <div class="sidebar-bottom">
        <a href="logout.php" class="logout">Logout</a>
        <div class="credits-admin">&copy; 2026 Sean McCormick</div>
    </div>

</div>
<?php // ===== SNAPSMACK EOF =====
