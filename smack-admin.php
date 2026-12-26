<?php
/**
 * SNAPSMACK - System dashboard and administrative hub
 *
 * Displays content statistics, system vitals, and provides centralized access
 * to administrative tools. Manages cron job registration for RSS fetching.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';
require_once 'core/stats-logger.php';

// --- SETTINGS ---
// Must load before any logic that reads $settings (UI mode, offer card, etc.).
// admin-header.php also loads settings, but it runs during HTML output — too late
// for the pre-render PHP logic on this page.
if (!isset($settings)) {
    $_s = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
    $settings = $_s->fetchAll(PDO::FETCH_KEY_PAIR);
}

// --- SMACKBACK: full verify on login, breach gate on every load ---
if (($settings['smackback_enabled'] ?? '0') === '1') {
    require_once 'core/smackback.php';

    // Lockout/paranoid: redirect all admin pages to breach page if status = breach
    if (($settings['smackback_mode'] ?? 'lockout') !== 'alert' && smackback_is_breach()) {
        smackback_render_breach($settings);
        exit;
    }

    // Run a full verify whenever one is DUE (interval elapsed or never run).
    // This makes the verify cadence mandatory and host-independent — it holds
    // even where system cron is not configured. Cheap when not due (one read).
    if (smackback_verify_due()) {
        $smack_result = smackback_verify_all('admin-dashboard');
        // Stamp the verify time on EVERY run (clean or breach) so the interval
        // gate does not re-run the heavy scan on every subsequent page load.
        $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('smackback_last_full_verify', ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        )->execute([date('Y-m-d H:i:s')]);
        if ($smack_result['status'] === 'breach') {
            smackback_handle_breach(
                $smack_result['tampered'],
                $smack_result['missing'],
                $smack_result['truncated'] ?? [],
                $smack_result['corrupted'] ?? [],
                $smack_result['unexpected'] ?? [],
                'admin-dashboard'
            );
            // Reload $settings to pick up the new breach status
            $_s = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
            $settings = $_s->fetchAll(PDO::FETCH_KEY_PAIR);
            if (($settings['smackback_mode'] ?? 'lockout') !== 'alert') {
                smackback_render_breach($settings);
                exit;
            }
        }
    }
}

// --- EARLY CRON DETECTION ---
// Must run before any POST handlers that depend on $cron_supported.
// admin-header.php also sets these, but it loads after the handlers.
if (!isset($cron_supported)) {
    require_once __DIR__ . '/core/cron-register.php';
    $cron_capability_detail = cron_capability_detail();
    $cron_supported = $cron_capability_detail['state'] === 'manageable';
    $php_cli_path = $cron_capability_detail['php_cli'];
}

// --- UPDATE NOTIFICATION CHECK ---
// Load cached update check result for dashboard notifications.
// If no cached result exists OR cache is older than 24 hours, trigger a live
// check (lightweight fallback when cron is not configured).
$_update_notifications = null;
$_update_total = 0;
try {
    $stmt = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = 'update_check_result'");
    $stmt->execute();
    $_update_json = $stmt->fetchColumn();
    if ($_update_json) {
        $_update_notifications = json_decode($_update_json, true);
        if (is_array($_update_notifications)) {
            // Skin discovery is opt-in through the gallery/forums. Only core
            // and installed-skin updates belong in the dashboard warning.
            $_update_notifications['new_skins'] = [];
            $_update_total = (!empty($_update_notifications['core_update']) ? 1 : 0)
                + count($_update_notifications['updated_skins'] ?? []);
        }
    }

    // Check cache age — trigger live check if stale (>24h) and updater is available
    $stmt = $pdo->prepare("SELECT setting_val FROM snap_settings WHERE setting_key = 'last_update_check'");
    $stmt->execute();
    $_last_check = $stmt->fetchColumn();
    $_cache_stale = (!$_last_check || (time() - strtotime($_last_check)) > 86400);

    if ($_cache_stale && file_exists('core/updater.php')) {
        require_once 'core/updater.php';
        $_release = updater_fetch_release_info(true);
        $_skin_info = updater_check_skin_registry($pdo, true);
        // The fast check does not read the skin registry. Keep the skin updates
        // the last full check (cron or the Update page) found instead of saving
        // "none" over them; otherwise the banner drops to nothing on the first
        // visit of the day. SS-1511.
        if (isset($_skin_info['registry_checked']) && $_skin_info['registry_checked'] === false
            && is_array($_update_notifications)) {
            $_kept_skins = is_array($_update_notifications['updated_skins'] ?? null)
                ? $_update_notifications['updated_skins'] : [];
            $_skin_info = [
                'new_skins'           => [],
                'updated_skins'       => $_kept_skins,
                'total_notifications' => count($_kept_skins),
            ];
        }
        $_core_status = updater_check_status(SNAPSMACK_VERSION_SHORT ?? '0.0', $_release);

        $_core_update = null;
        if ($_core_status === 'update_available') {
            $_core_update = [
                'version'         => $_release['version']         ?? '',
                'version_full'    => $_release['version_full']    ?? '',
                'codename'        => $_release['codename']        ?? '',
                'released'        => $_release['released']        ?? '',
                'changelog'       => $_release['changelog']       ?? [],
                'schema_changes'  => $_release['schema_changes']  ?? false,
                'download_size'   => $_release['download_size']   ?? 0,
                'requires_php'    => $_release['requires_php']    ?? '8.3',
                'download_url'    => $_release['download_url']    ?? '',
                'checksum_sha256' => $_release['checksum_sha256'] ?? '',
                'signature'       => $_release['signature']       ?? '',
            ];
        }

        $_update_notifications = [
            'checked_at'          => date('c'),
            'core_status'         => $_core_status,
            'core_update'         => $_core_update,
            'new_skins'           => $_skin_info['new_skins'],
            'updated_skins'       => $_skin_info['updated_skins'],
            'skin_notifications'  => $_skin_info['total_notifications'],
            'total_notifications' => ($_core_update ? 1 : 0) + $_skin_info['total_notifications'],
        ];
        $_update_total = $_update_notifications['total_notifications'];

        // Cache the result
        $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_check_result', ?)
                               ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
        $stmt->execute([json_encode($_update_notifications, JSON_UNESCAPED_SLASHES)]);

        $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('last_update_check', ?)
                               ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
        $stmt->execute([date('Y-m-d H:i:s')]);
    }
} catch (PDOException $e) {
    // Silent — dashboard should never break because of update checks
}

// --- ADMIN THEME DISCOVERY ---
// Loads available admin themes from the theme directory to allow users to customize
// the admin panel interface.
$admin_themes = [];
$theme_dirs = array_filter(glob('assets/adminthemes/*'), 'is_dir');
foreach ($theme_dirs as $dir) {
    $slug = basename($dir);
    $manifest_path = "{$dir}/{$slug}-manifest.php";
    if (file_exists($manifest_path)) {
        $m = include $manifest_path;
        // Skip hidden system themes (e.g. pulsing alert themes) — not user-selectable.
        if (is_array($m) && !empty($m['hidden'])) continue;
        $admin_themes[$slug] = $m;
    }
}

$active_admin_slug = $settings['active_theme'] ?? 'midnight-lime';
$current_admin_meta = $admin_themes[$active_admin_slug] ?? [
    'name' => 'Midnight Lime',
    'description' => 'Tactical Interface.',
    'version' => '1.1',
    'author' => 'Sean McCormick'
];

// --- CONTENT STATISTICS ---
// Tallies published, scheduled, and draft posts to show content status at a glance.
// Uses PHP's local timestamp (not MySQL NOW()) to match the timezone used when
// posts are saved — same pattern as smack-manage.php.
$now_local     = date('Y-m-d H:i:s');
$_content_counts = snapsmack_content_status_counts($pdo, $now_local);
$count_pub       = $_content_counts['published'];
$count_pending   = $_content_counts['scheduled'];
$count_drafts    = $_content_counts['drafts'];

// Tallies pending and approved comments for the moderation queue.
$pending_count = $pdo->query("SELECT COUNT(*) FROM snap_comments WHERE is_approved = 0")->fetchColumn();
$live_count    = $pdo->query("SELECT COUNT(*) FROM snap_comments WHERE is_approved = 1")->fetchColumn();

// Fetches the most recent post for the dashboard preview.
$latest_img = $pdo->query("SELECT * FROM snap_images ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

// --- SYSTEM ENVIRONMENT ---
// Collects server metrics: PHP version, memory limits, CPU load, and disk usage.
$server_soft = $_SERVER['SERVER_SOFTWARE'] ?? 'N/A';
$php_ver     = phpversion();
$mem_limit   = ini_get('memory_limit');
// sys_getloadavg() does not exist on Windows, and an unguarded call is a FATAL
// error that takes the whole admin dashboard down -- measured 1 November 2026 on
// PHP 8.5.3/Windows: "Uncaught Error: Call to undefined function sys_getloadavg()
// in smack-admin.php:200". core/mayhem-data.php:54 already guards it and its
// comment says the vitals mirror this file; this is that same guard. SS-1155.
$load        = function_exists('sys_getloadavg') ? (sys_getloadavg() ?: [0, 0, 0]) : [0, 0, 0];
$disk_free   = disk_free_space("/") ?: 0;
$disk_total  = disk_total_space("/") ?: 1;
$disk_used_pct = ($disk_total > 0) ? round((($disk_total - $disk_free) / $disk_total) * 100, 1) : 0;

if (!function_exists('formatBytes')) {
    // Converts raw byte counts to human-readable format (KB, MB, GB, etc.)
    function formatBytes($bytes, $precision = 2) {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow   = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow   = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}

// Builds the thumbnail path for the latest post preview image.
$display_thumb = "";
if ($latest_img) {
    $path_parts = pathinfo($latest_img['img_file']);
    $display_thumb = $path_parts['dirname'] . '/thumbs/t_' . $path_parts['basename'];
}

// --- BLOGROLL NETWORK STATS ---
// Loads peer network statistics; disabled if the blogroll module is not available.
$blogroll_enabled = true;
try {
    $net_peers    = $pdo->query("SELECT COUNT(*) FROM snap_blogroll")->fetchColumn();
    $net_cats     = $pdo->query("SELECT COUNT(*) FROM snap_blogroll_cats")->fetchColumn();
    $net_rss      = $pdo->query("SELECT COUNT(*) FROM snap_blogroll WHERE peer_rss IS NOT NULL AND peer_rss != ''")->fetchColumn();
    $net_fetched  = $pdo->query("SELECT MAX(rss_last_fetched) FROM snap_blogroll WHERE rss_last_fetched IS NOT NULL")->fetchColumn();
} catch (PDOException $e) {
    $blogroll_enabled = false;
}

// --- CRON JOB MANAGEMENT ---
// Allows the user to register or remove the RSS fetcher from the system crontab.
// The job runs hourly to automatically fetch updates from peer feeds.
$cron_msg = '';
// One code path for every crontab write (core/cron-register.php): per-site
// lines, so this site's REGISTER/REMOVE never touches another site's job on a
// shared box (OPAUDIT 014). The raw crontab edit that used to live here was
// tag-only and overwrote whichever site registered last.
require_once __DIR__ . '/core/cron-register.php';
$rss_cron_script = realpath(__DIR__ . '/cron-rss-fetch.php') ?: (__DIR__ . '/cron-rss-fetch.php');
if ($cron_supported && isset($_POST['cron_action'])) {
    if ($_POST['cron_action'] === 'register') {
        [$ok, $msg] = cron_register_job('0 * * * *', $rss_cron_script, '# snapsmack-rss-fetch');
        $cron_msg = $ok ? 'RSS FETCH JOB REGISTERED. RUNS HOURLY. (Cron & Jobs shows when it actually fires.)' : 'FAILED TO REGISTER: ' . $msg;
    } elseif ($_POST['cron_action'] === 'remove') {
        [$ok, $msg] = cron_remove_job('# snapsmack-rss-fetch', $rss_cron_script);
        $cron_msg = $ok ? 'RSS FETCH JOB REMOVED.' : 'FAILED TO REMOVE: ' . $msg;
    }
}

// Is THIS site's RSS fetcher line in the crontab?
$rss_job_registered = $cron_supported && cron_job_registered('# snapsmack-rss-fetch', $rss_cron_script);
$rss_driver = cron_rss_driver_state($settings);
$rss_driver_when = $rss_driver['last_at']
    ? date('Y-m-d H:i:s', (int)$rss_driver['last_at'])
    : '';

// --- BIG WHEEL / PIMPMOBILE ---
// ui_mode is per-user — read from session (loaded at login from snap_users.ui_mode)
$_ui_pimpmobile = ($_SESSION['user_ui_mode'] ?? 'bigwheel') === 'pimpmobile';

// POST handler — mode switch and offer responses
if (isset($_POST['pimpmobile_action'])) {
    $_pm_action = $_POST['pimpmobile_action'];

    // Ensure ui_mode column exists — the SQL migration may not have run yet on
    // sites that haven't updated since 0.7.148. Swallow errno 1060 (duplicate
    // column) and 1091 (can't drop) which mean the column is already there.
    try {
        $_ps = $pdo->query("ALTER TABLE `snap_users` ADD COLUMN `ui_mode` VARCHAR(20) NOT NULL DEFAULT 'bigwheel' AFTER `preferred_skin`");
        if ($_ps !== false) $_ps->closeCursor();
    } catch (\PDOException $e) {
        if (!in_array((int)$e->errorInfo[1], [1060, 1091])) throw $e;
    }

    if ($_pm_action === 'switch_to_pimpmobile') {
        $pdo->prepare("UPDATE snap_users SET ui_mode = 'pimpmobile' WHERE id = ?")->execute([$_SESSION['user_id']]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('pimpmobile_last_offer_at',?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute([$count_pub]);
        $_SESSION['user_ui_mode'] = 'pimpmobile';
        $_ui_pimpmobile = true;

    } elseif ($_pm_action === 'switch_to_bigwheel') {
        $pdo->prepare("UPDATE snap_users SET ui_mode = 'bigwheel' WHERE id = ?")->execute([$_SESSION['user_id']]);
        $_SESSION['user_ui_mode'] = 'bigwheel';
        $_ui_pimpmobile = false;

    } elseif ($_pm_action === 'decline_pimpmobile_offer') {
        $_pm_declines = intval($settings['pimpmobile_offer_declines'] ?? 0) + 1;
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('pimpmobile_offer_declines',?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute([$_pm_declines]);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('pimpmobile_last_offer_at',?) ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute([$count_pub]);
        $settings['pimpmobile_offer_declines'] = $_pm_declines;
        $settings['pimpmobile_last_offer_at']  = $count_pub;

    } elseif ($_pm_action === 'never_show_pimpmobile') {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('pimpmobile_never_show','1') ON DUPLICATE KEY UPDATE setting_val=VALUES(setting_val)")->execute();
        $settings['pimpmobile_never_show'] = '1';
    }
}

// Determine whether the offer card should appear this visit.
// Cadence: every 100 posts; after 3 declines switches to every 200 posts.
$_pm_declines       = intval($settings['pimpmobile_offer_declines'] ?? 0);
$_pm_last_at        = intval($settings['pimpmobile_last_offer_at']  ?? 0);
$_pm_cadence        = ($_pm_declines >= 3) ? 200 : 100;
$_pimpmobile_offer  = (
    !$_ui_pimpmobile &&
    empty($settings['pimpmobile_never_show']) &&
    $count_pub > 0 &&
    $count_pub >= $_pm_last_at + $_pm_cadence
);
// "Never show again" button appears on the 3rd presentation (≥2 prior declines).
$_pm_show_never     = ($_pm_declines >= 2);

$page_title = "System Dashboard";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row header-row--ruled">
        <h2>SYSTEM DASHBOARD</h2>
    </div>
    <?php require_once __DIR__ . '/core/installer-cleanup.php'; snapsmack_render_installer_warning(); ?>
    <?php require __DIR__ . '/core/admin-smackback-alert-notice.php'; ?>

    <?php if ($_pimpmobile_offer): ?>
    <div class="pimpmobile-offer">
        <div class="pimpmobile-offer-header">
            <div class="pimpmobile-offer-body">
                <h3>READY TO TAKE THE WHEEL?</h3>
                <p>You've published <?php echo $count_pub; ?> posts — the full admin is standing by. Pimpmobile mode unlocks media management, community tools, custom CSS &amp; scripts, advanced backup options, traffic stats, and the full API. You can switch back any time.</p>
                <div class="pimpmobile-offer-actions">
                    <form class="quota-admin-m01" method="POST">
                        <input type="hidden" name="pimpmobile_action" value="switch_to_pimpmobile">
                        <button type="submit" class="btn-smack">LET'S PIMP THIS RIDE</button>
                    </form>
                    <form class="quota-admin-m01" method="POST">
                        <input type="hidden" name="pimpmobile_action" value="decline_pimpmobile_offer">
                        <button type="submit" class="btn-smack btn-smack-ghost">NOT YET</button>
                    </form>
                    <?php if ($_pm_show_never): ?>
                    <form class="quota-admin-m01" method="POST">
                        <input type="hidden" name="pimpmobile_action" value="never_show_pimpmobile">
                        <button type="submit" class="btn-smack btn-smack-ghost">LEAVE ME ALONE</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php
    // Dismiss handler — sets a session flag to hide the banner for this session
    if (isset($_GET['dismiss_update_notice'])) {
        $_SESSION['update_notice_dismissed'] = true;
        header('Location: smack-admin.php');
        exit;
    }
    ?>
    <?php if ($_update_total > 0 && empty($_SESSION['update_notice_dismissed'])): ?>
    <div class="alert-update">
        <div>
            <?php
            $_notices = [];
            if (!empty($_update_notifications['core_update'])) {
                $_notices[] = 'Core update available: v' . htmlspecialchars($_update_notifications['core_update']['version']);
            }
            $_upd_count = count($_update_notifications['updated_skins'] ?? []);
            if ($_upd_count > 0) $_notices[] = "{$_upd_count} skin update" . ($_upd_count > 1 ? 's' : '') . " available";
            echo strtoupper(implode(' — ', $_notices));
            ?>
        </div>
        <div class="quota-admin-m02">
            <a href="smack-update.php" class="btn-smack mt-0">VIEW UPDATES</a>
            <a href="smack-admin.php?dismiss_update_notice=1" class="btn-smack-ghost quota-admin-m03">DISMISS</a>
        </div>
    </div>
    <?php endif; ?>

    <div class="post-layout-grid">
        <div class="box">
            <h3>QUICK STRIKE</h3>
            <div class="quick-strike-grid">
                <?php $_np_target = match($settings['site_mode'] ?? 'photoblog') {
                    'carousel'  => 'smack-post-gram.php',
                    'smacktalk' => 'smack-post-long.php',
                    default     => 'smack-post-solo.php',
                }; ?>
                <a href="<?php echo $_np_target; ?>"><button class="btn-smack">NEW POST</button></a>
                <a href="smack-backup.php"><button class="btn-smack btn-backup">BACKUP</button></a>
                <a href="smack-settings.php"><button class="btn-smack btn-settings">SETTINGS</button></a>
                <a href="index.php" target="_blank"><button class="btn-smack btn-live">LIVE SITE</button></a>
            </div>
        </div>

        <div class="box">
            <h3>LATEST SMACK</h3>
            <?php if ($latest_img): ?>
                <div class="recent-item">
                    <div class="item-details">
                        <img src="<?php echo $display_thumb; ?>" 
                             class="archive-thumb" 
                             onerror="this.src='<?php echo $latest_img['img_file']; ?>';">
                        <div class="item-text">
                            <strong><?php echo htmlspecialchars($latest_img['img_title']); ?></strong>
                            <span class="dim"><?php echo date('M j, Y', strtotime($latest_img['img_date'])); ?></span>
                            <div class="item-actions mt-15 item-actions-left">
                                <a href="smack-edit.php?id=<?php echo $latest_img['id']; ?>" class="action-edit">EDIT ENTRY</a>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="dash-grid mt-30">
        <div class="box">
            <h3>LIBRARY & POSTS</h3>
            <label>PHOTOGRAPHY</label>
            <div class="stat-row"><span class="label">PUBLISHED:</span><span class="value"><?php echo $count_pub; ?></span></div>
            <div class="stat-row"><span class="label">PENDING:</span><span class="value"><?php echo $count_pending; ?></span></div>
            <div class="stat-row"><span class="label">DRAFTS:</span><span class="value"><?php echo $count_drafts; ?></span></div>
            <label class="mt-20">COMMENTS</label>
            <div class="stat-row"><span class="label">INCOMING:</span><span class="value highlight-green"><?php echo $pending_count; ?></span></div>
            <div class="stat-row"><span class="label">BROADCASTING:</span><span class="value"><?php echo $live_count; ?></span></div>
            <a href="smack-comments.php"><button class="btn-smack master-update-btn mt-25">MANAGE COMMENTS</button></a>
        </div>

        <?php if (smack_is_admin()): // SECAUDIT 048: infra details are admin-only (don't leak PHP/server/host to editors) ?>
        <div class="box">
            <h3>ENVIRONMENT</h3>
            <label>SERVER SOFTWARE</label>
            <div class="read-only-display"><?php echo $server_soft; ?></div>
            <label class="mt-30">PHP VERSION</label>
            <div class="read-only-display"><?php echo $php_ver; ?></div>
            <label class="mt-30">MEMORY LIMIT</label>
            <div class="read-only-display"><?php echo $mem_limit; ?></div>
        </div>
        <?php endif; ?>

        <div class="box">
            <h3>NETWORK STATUS</h3>
            <?php if ($blogroll_enabled): ?>
                <label>PEERS</label>
                <div class="stat-row"><span class="label">IN NETWORK:</span><span class="value"><?php echo $net_peers; ?></span></div>
                <div class="stat-row"><span class="label">CATEGORIES:</span><span class="value"><?php echo $net_cats; ?></span></div>
                <label class="mt-20">RSS FEEDS</label>
                <div class="stat-row"><span class="label">REGISTERED:</span><span class="value"><?php echo $net_rss; ?></span></div>
                <div class="stat-row"><span class="label">LAST FETCH:</span><span class="value"><?php echo $net_fetched ? date('M j, Y g:ia', strtotime($net_fetched)) : 'NEVER'; ?></span></div>
                <a href="smack-blogroll.php"><button class="btn-smack master-update-btn mt-25">MANAGE NETWORK</button></a>
            <?php else: ?>
                <p class="dim mt-20 text-sm">BLOGROLL NOT INSTALLED.</p>
            <?php endif; ?>
            <?php
            // FEDIVERSE federation — this blog's own fediverse reach.
            if (($settings['fediverse_enabled'] ?? '0') === '1'):
                $sv_followers = 0;
                try { $sv_followers = (int)$pdo->query("SELECT COUNT(*) FROM snap_ap_followers WHERE is_active = 1")->fetchColumn(); } catch (Exception $e) {}
            ?>
                <label class="mt-20">FEDIVERSE</label>
                <div class="stat-row"><span class="label">FOLLOWERS:</span><span class="value"><?php echo number_format($sv_followers); ?></span></div>
                <a href="smack-fediverse-portal.php"><button class="btn-smack master-update-btn mt-25">MANAGE FEDERATION</button></a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (smack_is_admin()): // SECAUDIT 048: system vitals + cron (disk, load, CLI path) are admin-only ?>
    <div class="post-layout-grid mt-30">
        <div class="box">
            <h3>SYSTEM VITALS</h3>
            <label>LOAD AVERAGE</label>
            <div class="read-only-display">
                <span class="highlight-green"><?php printf('%.2F', $load[0]); ?></span>
                / <?php printf('%.2F', $load[1]); ?> / <?php printf('%.2F', $load[2]); ?>
            </div>
            <label class="mt-30">DISK USAGE (<?php echo $disk_used_pct; ?>%)</label>
            <div class="read-only-display"><?php echo formatBytes($disk_total - $disk_free); ?> of <?php echo formatBytes($disk_total); ?></div>
            <div class="progress-container mt-20 d-block">
                <div class="progress-bar" style="width: <?php echo $disk_used_pct; ?>%;"></div>
            </div>
        </div>

        <div class="box">
            <h3>CRON STATUS</h3>
            <?php if ($cron_msg): ?>
                <div class="alert alert-success mb-25">&gt; <?php echo htmlspecialchars($cron_msg); ?></div>
            <?php endif; ?>
            <label>ACTIVE RSS DRIVER</label>
            <div class="read-only-display <?php echo in_array($rss_driver['state'], ['local', 'hub'], true) ? 'highlight-green' : ''; ?>">
                <?php echo htmlspecialchars($rss_driver['label']); ?>
            </div>
            <?php if ($rss_driver_when !== ''): ?>
                <p class="dim mt-10 text-sm">Last driver heartbeat: <?php echo htmlspecialchars($rss_driver_when); ?></p>
            <?php endif; ?>

            <label class="mt-30">LOCAL SCHEDULER</label>
            <?php if ($cron_supported): ?>
                <div class="read-only-display highlight-green">MANAGEABLE</div>
                <p class="dim mt-10 text-sm">PHP CLI: <?php echo htmlspecialchars($php_cli_path); ?></p>
                <label class="mt-30">RSS FEED FETCHER</label>
                <div class="read-only-display"><?php echo $rss_job_registered ? 'REGISTERED — RUNS HOURLY' : 'NOT REGISTERED'; ?></div>
                <?php if ($rss_driver['state'] === 'hub'): ?>
                    <p class="dim mt-10 text-sm">The hub is currently driving RSS. Registering a local job is safe: local cron becomes primary and the hub stands down while its heartbeat is fresh.</p>
                <?php endif; ?>
                <form method="POST" class="mt-25">
                    <div class="action-grid-dual">
                        <button type="submit" name="cron_action" value="register" class="btn-smack" <?php echo $rss_job_registered ? 'disabled' : ''; ?>>REGISTER RSS JOB</button>
                        <button type="submit" name="cron_action" value="remove" class="btn-smack" <?php echo !$rss_job_registered ? 'disabled' : ''; ?>>REMOVE RSS JOB</button>
                    </div>
                </form>
            <?php else: ?>
                <div class="read-only-display"><?php echo strtoupper(htmlspecialchars($cron_capability_detail['state'])); ?></div>
                <p class="dim mt-20 text-sm"><?php echo htmlspecialchars($cron_capability_detail['reason']); ?></p>
                <?php if (!in_array($rss_driver['state'], ['local', 'hub'], true)): ?>
                    <p class="alert alert-warn mt-20">&gt; RSS background updates are not currently running. Configure the hourly RSS command in your hosting control panel or ask your host to enable scheduled tasks.</p>
                <?php elseif ($rss_driver['state'] === 'hub'): ?>
                    <p class="dim mt-20 text-sm">RSS remains available because the authenticated hub driver is active.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; // SECAUDIT 048: end admin-only system vitals/cron ?>
</div>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
