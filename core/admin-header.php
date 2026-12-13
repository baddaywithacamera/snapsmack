<?php
/**
 * SNAPSMACK - Admin Dashboard Header
 *
 * Outputs the HTML <head> and opening <body> tags for all admin pages.
 * Resolves the active theme from the user's session preference, loads the
 * appropriate theme CSS, and detects cron/PHP-CLI availability for scheduled
 * tasks.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', 86400);
    ini_set('session.cookie_lifetime', 86400);
    session_start();
}

// --- LOAD SETTINGS ---
// Fetch site settings from the database if not already in scope
if (!isset($settings)) {
    $settings_stmt = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
    $settings = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

// --- FEDISTRUCTURE site_mode SELF-HEAL ---
// A genuine FEDISTRUCTURE install (distribution='fedistructure') must run
// site_mode='fedistructure', or the hub / relay / directory gates stay dormant.
// The one-shot migration (migrate-fedistructure-site-mode.sql) ran once, no-op'd
// on installs whose distribution wasn't stamped at that moment, and never re-ran
// — leaving them at site_mode='photoblog'. Reconcile on every admin load instead:
// guarded to genuine fedistructure installs so a normal blog is NEVER touched,
// and idempotent (writes once, then the guard is false forever after).
if (($settings['distribution'] ?? '') === 'fedistructure'
    && ($settings['site_mode'] ?? '') === 'photoblog') {
    try {
        $pdo->prepare("UPDATE snap_settings SET setting_val = 'fedistructure' WHERE setting_key = 'site_mode'")->execute();
        $settings['site_mode'] = 'fedistructure';
    } catch (\Throwable $e) {
        error_log('SnapSmack: FEDISTRUCTURE site_mode self-heal skipped — ' . $e->getMessage());
    }
}

// --- CRON CAPABILITY DETECTION ---
// Capability is separate from whether a hub or local scheduler is active.
if (!isset($cron_capability_detail)) {
    require_once __DIR__ . '/cron-register.php';
    $cron_capability_detail = cron_capability_detail();
    $cron_supported = $cron_capability_detail['state'] === 'manageable';
    $php_cli_path = $cron_capability_detail['php_cli'];
}

// --- THEME RESOLUTION ---
// Photo-challenge nodes used to be pinned to Midnight Lime. That lock is gone —
// every install keeps per-user theme selection. Pinning the theme never reduced
// attack surface; it only stopped the owner choosing their own admin colours.
// Security alert themes may still override the choice below.
$_admin_is_photochallenge = ($settings['distribution_profile'] ?? '') === 'photo-challenge'
                         || ($settings['photochallenge_enabled'] ?? '0') === '1';
$active_theme = $_SESSION['user_preferred_skin'] ?? $settings['active_theme'] ?? 'midnight-lime';
if (!preg_match('/\A[a-z0-9-]+\z/', $active_theme)
    || !is_dir(dirname(__DIR__) . '/assets/adminthemes/' . $active_theme)) {
    $active_theme = 'midnight-lime';
}

// --- ALERT THEME OVERRIDE ---
// Hidden pulsing themes auto-applied on an active alert, replacing the user's
// theme entirely so the whole admin UI signals the state. A SmackBack breach
// outranks the Layer-2 network YELLOW. $settings is loaded above; $_nalert_status
// is set by core/auth-smack.php before this header is included. Reading
// smackback_status directly means breach pulses even in lockout mode, where the
// admin is forced to smack-back.php and no _smackback_alert_breach flag is set.
if (($settings['smackback_enabled'] ?? '0') === '1'
    && ($settings['smackback_status'] ?? 'clean') === 'breach') {
    $active_theme = 'alert-breach-red';
} elseif (!empty($GLOBALS['_nalert_status'])) {
    $active_theme = ($GLOBALS['_nalert_status'] === 'yellow_fast')
        ? 'alert-yellow-fast'
        : 'alert-yellow-slow';
}

$theme_base = "assets/adminthemes/{$active_theme}/";
$manifest_path = $theme_base . "{$active_theme}-manifest.php";

$colour_css_file = "admin-theme-colours-{$active_theme}.css";

// --- MANIFEST-DRIVEN CSS FILE ---
// Allow theme manifests to override the default CSS filename
if (file_exists($manifest_path)) {
    $m_data = include $manifest_path;
    if (isset($m_data['css_file'])) {
        $colour_css_file = $m_data['css_file'];
    }
}

$active_skin_path = $theme_base . $colour_css_file;

// Buffer the entire admin page so admin-footer.php can auto-inject CSRF
// tokens into every <form method="POST"> before flushing to the browser.
ob_start();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php require_once __DIR__ . '/csrf.php'; csrf_meta_tag(); ?>
    <?php /* SS-1151: display photos are offered a scale-down to 4000 px on the
             long side IN THE BROWSER, before upload (Sean, 5 Dec). Loaded in the
             head so its capture listeners run before any page's own upload
             handler; the limits come from the one place the server reads too. */
          require_once __DIR__ . '/image-limits.php'; ?>
    <meta name="snapsmack-image-limits" content="<?php echo htmlspecialchars(snapsmack_image_limits_json(), ENT_QUOTES); ?>">
    <script src="assets/js/ss-engine-upload-scaledown.js?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>"></script>
    <title><?php echo $page_title ?? 'Admin'; ?> | SNAPSMACK</title>

    <link rel="stylesheet" href="assets/css/admin-theme-geometry-master.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
    <link rel="stylesheet" href="assets/css/admin-quota.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
    <link rel="stylesheet" href="<?php echo $active_skin_path; ?>?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
    <link rel="stylesheet" href="assets/adminthemes/admin-theme-colours-shared.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
    <?php if (!empty($GLOBALS['SNAPSMACK_APP_COMPOSER'])): ?>
    <link rel="manifest" href="pwa-manifest.php">
    <meta name="theme-color" content="#0b0c0d">
    <link rel="apple-touch-icon" href="assets/pwa/apple-touch-icon.png">
    <link rel="stylesheet" href="assets/css/smack-app.css?v=<?php echo SNAPSMACK_VERSION_SHORT; ?>">
    <?php endif; ?>
</head>
<body class="admin-body<?php echo !empty($GLOBALS['SNAPSMACK_APP_COMPOSER']) ? ' smack-app-composer' : ''; ?>">
<?php if (!empty($GLOBALS['SNAPSMACK_APP_COMPOSER'])): ?>
<nav class="smack-app-badge" aria-label="App"><a href="./" aria-label="Back to Photogram">&larr;</a><strong>SMACK THAT APP UP</strong><a href="?logout=1" data-app-logout>OUT</a></nav>
<?php endif; ?>
<button class="sidebar-toggle" onclick="document.querySelector('.sidebar').classList.toggle('open'); document.querySelector('.sidebar-overlay').classList.toggle('open');">&#9776;</button>
<div class="sidebar-overlay" onclick="document.querySelector('.sidebar').classList.remove('open'); this.classList.remove('open');"></div>
<?php if (!empty($GLOBALS['_smackback_alert_breach'])): ?>
<style>#smackback-banner{margin-left:240px;}@media(max-width:1024px){#smackback-banner{margin-left:0;}}</style>
<div id="smackback-banner" style="background:var(--danger, #3a1000);border-bottom:3px solid var(--danger, #cc2200);padding:10px 24px;font-size:0.88rem;color:var(--danger, #ffccc0);display:flex;align-items:center;gap:16px;position:sticky;top:0;z-index:999;">
    <strong style="color:var(--warning, #ff6600);letter-spacing:1px;font-size:0.82rem;">&#9888; SMACKBACK</strong>
    File tampering or corruption detected. Admin functions are unrestricted (Alert mode).
    <a href="smack-back.php" style="color:var(--warning, #ff9900);text-decoration:none;border:1px solid var(--warning, #ff6600);padding:3px 10px;font-size:0.8rem;white-space:nowrap;">View Breach Detail &rarr;</a>
    <button id="smackback-silence-btn" onclick="document.body.classList.add('alarm-silenced');localStorage.setItem('smackback_alarm_silenced','1');this.style.display='none';" style="margin-left:auto;background:transparent;border:1px solid var(--warning, #884400);color:var(--warning, #ff9900);font-size:0.75rem;padding:3px 10px;cursor:pointer;white-space:nowrap;font-family:inherit;">&#128263; Silence Alarm</button>
</div>
<script>if(localStorage.getItem('smackback_alarm_silenced')==='1'){document.body.classList.add('alarm-silenced');var b=document.getElementById('smackback-silence-btn');if(b)b.style.display='none';}</script>
<?php endif; ?>
<?php if (($GLOBALS['snapsmack_login_address_days_left'] ?? null) !== null
          && basename($_SERVER['SCRIPT_FILENAME'] ?? '') !== 'smack-login-address.php'): ?>
<?php /* SS-1677: until this site has its own login address. */ ?>
<div class="alert alert-warning admin-top-notice" role="status">
    Choose a private login address for this site: it replaces the shared /snap-in.
    <?php echo (int)$GLOBALS['snapsmack_login_address_days_left']; ?> day(s) left before it is required.
    <a href="smack-login-address.php">Choose it now &rarr;</a>
</div>
<?php endif; ?>
<?php if (($GLOBALS['snapsmack_fleet_login_warning_days'] ?? null) !== null): ?>
<?php /* SS-1875: 7-day warning before fleet_login_due_at expires. */ ?>
<div class="alert alert-warning admin-top-notice" role="status">
    This site's login address expires in <?php echo (int)$GLOBALS['snapsmack_fleet_login_warning_days'] === 1 ? '1 day' : (int)$GLOBALS['snapsmack_fleet_login_warning_days'] . ' days'; ?>. Rotate it from your hub.
</div>
<?php endif; ?>
<?php if (!empty($GLOBALS['_nalert_status'])): ?>
<?php
    // Network alert banner (Layer 2 — SC global YELLOW). Separate from SMACKBACK RED above.
    require_once __DIR__ . '/network-alert.php';
    nalert_render_banner($GLOBALS['_nalert_status'], $GLOBALS['_nalert_message'] ?? '');
?>
<?php endif; ?>
<?php // ===== SNAPSMACK EOF =====
