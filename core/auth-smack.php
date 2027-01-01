<?php
// SECAUDIT 050-B — direct-access guard: backend include, never a URL entry point.
// Refuse a direct HTTP request regardless of web server (the Apache deny-list is
// Apache-only and drifts). CLI and normal includes pass through untouched.
if (PHP_SAPI !== 'cli' && !empty($_SERVER['SCRIPT_FILENAME'])
    && @realpath($_SERVER['SCRIPT_FILENAME']) === @realpath(__FILE__)) {
    http_response_code(404);
    exit;
}
/**
 * SNAPSMACK - Core Authentication Guard
 *
 * Manages user sessions, login gates, and theme preferences. On each page
 * load, this file ensures a user's preferred skin is pulled from the database
 * and stored in the session, so theme switching persists across the admin
 * interface.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */




// --- ENVIRONMENT BOOTSTRAP ---
// Define BASE_URL if not already set by another file. This ensures all
// relative links work correctly regardless of subdirectory deployment.
if (!defined('BASE_URL')) {
    $is_https = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
             || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
    $protocol = $is_https ? "https" : "http";
    $host = $_SERVER['HTTP_HOST'];
    define('BASE_URL', $protocol . "://" . $host . "/");
}

// --- SESSION INITIALIZATION ---
// Start the session if it hasn't been started yet. Keep the admin
// logged in for a full day (86 400 seconds) so sessions don't expire
// mid-workflow.
//
// Why not just ini_set? On shared cPanel hosting the host runs its own
// cron job that purges /tmp/sess_* files every ~24 minutes regardless of
// PHP's gc_maxlifetime. We work around this by storing sessions in a
// private directory inside the SnapSmack install that the host cron never
// touches. session_set_cookie_params() is also more reliable than
// ini_set('session.cookie_lifetime') on shared hosts.
if (session_status() === PHP_SESSION_NONE) {
    // SS-1470: the directory and save_path now come from core/session-store.php
    // so that core/maintenance-gate.php reads the SAME store. It used to be
    // inline here, and the gate's own session_start() had no equivalent, so a
    // logged-in owner was invisible to the gate and got the holding page on
    // their own site.
    // The cookie params and gc_maxlifetime moved into the same helper, with
    // the same values. The gate needs them too on a host with
    // session.use_strict_mode on, where an unknown session id makes PHP mint a
    // new session and send a cookie; without them that cookie would leave a
    // public page carrying PHP's defaults.
    require_once __DIR__ . '/session-store.php';
    snap_use_private_session_store();
    session_start();
}

require_once __DIR__ . '/csrf.php';
require_once 'db.php';
// Admin pages read declarative skin metadata directly in several shared
// components (sidebar, footer, editors). Older generated db.php files do not
// necessarily load constants.php, so make the JSON manifest loader an explicit
// authentication-bootstrap dependency instead of relying on include order.
require_once __DIR__ . '/skin-manifest.php';

// --- ROLE HELPERS (SECAUDIT 047) ---
// SnapSmack ships a two-tier model: 'admin' (Full Access) and 'editor'
// (Content Only). Before SECAUDIT 047 the role was displayed but enforced on
// exactly one page, so any logged-in editor could open the settings, user,
// system, multisite, and federation tools — and self-promote to admin via
// smack-users.php / smack-edit-user.php. These helpers are the single
// enforcement point. 'administrator' and 'owner' are legacy synonyms for
// 'admin' (see install.php / break-glass.php).
if (!function_exists('smack_is_admin')) {
    function smack_is_admin() {
        return in_array((string)($_SESSION['user_role'] ?? ''), ['admin', 'administrator', 'owner'], true);
    }
}
if (!function_exists('smack_require_admin')) {
    function smack_require_admin() {
        if (smack_is_admin()) return;
        http_response_code(403);
        $is_xhr = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
               && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        if ($is_xhr) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'forbidden', 'msg' => 'Administrator access required.']);
        } else {
            $back = htmlspecialchars(BASE_URL, ENT_QUOTES) . 'smack-admin.php';
            echo '<!doctype html><meta charset="utf-8"><title>Administrator access required</title>'
               . '<div style="font:16px/1.55 system-ui,sans-serif;max-width:34rem;margin:16vh auto;padding:0 1.5rem;color:var(--text-muted, #222)">'
               . '<h1 style="font-size:1.4rem;margin:0 0 .6rem">Administrator access required</h1>'
               . '<p>This tool changes site-wide settings, accounts, or system state, so only administrator '
               . 'accounts can open it. Your account is signed in as an editor (content only).</p>'
               . '<p><a href="' . $back . '">Back to the dashboard</a></p></div>';
        }
        exit;
    }
}

// --- CSRF AUTOVALIDATE ---
// Pages that legitimately POST without a CSRF token (login form, public
// API endpoints, multisite hub-spoke traffic) call csrf_exempt() before
// including this file. Everything else gets enforced here so individual
// admin pages don't have to remember to call csrf_check() themselves.
csrf_check();

// --- LOGOUT HANDLER ---
// If the user clicks logout, destroy the session and redirect to login.
if (isset($_GET['logout'])) {
    // SECAUDIT 047: ignore forged cross-site background logout requests (e.g. an
    // <img src="...?logout=1"> in an attacker's page). A genuine logout is a
    // same-origin click or a real top-level navigation; only a cross-site
    // no-cors fetch is blocked. Browsers that don't send Sec-Fetch-* still work.
    $_sfs = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    $_sfm = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '';
    if ($_sfs === 'cross-site' && $_sfm !== '' && $_sfm !== 'navigate') {
        // Not a real logout — drop it and let the page load normally.
    } else {
        session_unset();
        session_destroy();
        // SS-1876: this request may come from someone with no session at all,
        // so it must not lead to the private login address. Before a choice
        // that is /snap-in, as before; after one, the site's home page.
        require_once __DIR__ . '/login-address.php';
        header("Location: " . snapsmack_login_public_href(snapsmack_login_settings($pdo)));
        exit;
    }
}

// --- LOGIN GATE ---
// Block unauthenticated users from seeing admin pages by redirecting to login.
// For XHR requests, return a 401 JSON response instead of the login page HTML
// so the client-side JS can detect the expired session and redirect cleanly.
if (!isset($_SESSION['user_login'])) {
    $is_xhr = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) &&
              strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
    if ($is_xhr) {
        header('HTTP/1.1 401 Unauthorized');
        header('Content-Type: application/json');
        echo json_encode(['status' => 'session_expired', 'msg' => 'Session expired. Please log in again.']);
        exit;
    }
    // Preserve the fixed app doorway through password and mandatory 2FA.
    // The value is server-chosen, never accepted from a request parameter.
    if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'smack-app.php') {
        $_SESSION['snapsmack_login_return'] = 'app';
    } elseif (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'pixelfed-api.php'
              && (string)($_GET['route'] ?? '') === 'oauth/authorize') {
        // Native clients open consent in a fresh browser that may not have an
        // admin session yet. Preserve only this server-owned, relative consent
        // URL through password + 2FA; never accept an arbitrary return target.
        $oauth_return = (string)($_SERVER['REQUEST_URI'] ?? '');
        if (preg_match('#^/oauth/authorize(?:\?|$)#', $oauth_return)) {
            $_SESSION['snapsmack_login_return'] = 'oauth';
            $_SESSION['snapsmack_oauth_return'] = $oauth_return;
        }
    }
    // SS-1677: the login answers at /snap-in until the owner chooses this
    // site's own address. A login_slug saved by the old Settings field never
    // worked and is not a choice, so it no longer sends people to a 404.
    require_once __DIR__ . '/login-address.php';
    $_la_gate_settings = snapsmack_login_settings($pdo);
    if (!snapsmack_login_slug_chosen($_la_gate_settings)) {
        header("Location: " . snapsmack_login_url($_la_gate_settings, BASE_URL));
        exit;
    }
    // SS-1876: once a private address is chosen, a visitor without a session
    // is NEVER sent to it. This gate used to redirect there, so one anonymous
    // request for any admin page read the private address back.
    //
    // The app doorway and the OAuth consent page keep their return target
    // (set just above) and say, without naming the address, to sign in first;
    // the owner signs in at their own saved address and is brought back.
    // Every other admin page answers as an ordinary missing page, exactly as
    // snap-in.php answers /snap-in once a choice exists, so a scanner learns
    // nothing.
    if (in_array($_SESSION['snapsmack_login_return'] ?? '', ['app', 'oauth'], true)) {
        http_response_code(401);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        echo '<!doctype html><meta charset="utf-8"><title>Sign in first</title>'
           . '<h1>Sign in first</h1>'
           . '<p>Open this site\'s login page in this browser and sign in. '
           . 'You will be brought back here.</p>';
        exit;
    }
    unset($_la_gate_settings);
    $_GET  = ['name' => 'snap-in'];
    $_POST = [];
    require dirname(__DIR__) . '/index.php';
    exit;
}

// --- FORCED PASSWORD CHANGE INTERCEPT ---
// Belt-and-suspenders: sync the DB flag both ways on every authenticated
// request (unless break-glass recovery owns the session flag) and redirect to
// the change-password screen until the user completes the reset. Fail closed on
// DB error so a failure never disables the gate.
$current_script = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
if (isset($_SESSION['user_login'])) {
    try {
        $_fpc_stmt = $pdo->prepare("SELECT force_password_change FROM snap_users WHERE username = ? LIMIT 1");
        $_fpc_stmt->execute([$_SESSION['user_login']]);
        $_fpc_val = $_fpc_stmt->fetchColumn();
        unset($_fpc_stmt);
        if ($_fpc_val === false || (int)$_fpc_val === 1) {
            $_SESSION['force_password_change'] = true;
        } elseif (empty($_SESSION['break_glass_recovery'])) {
            unset($_SESSION['force_password_change']);
        }
        unset($_fpc_val);
    } catch (PDOException $e) {
        error_log('force_password_change sync failed: ' . $e->getMessage());
        http_response_code(503);
        exit('Service temporarily unavailable.');
    }
}
if (isset($_SESSION['force_password_change'])) {
    if ($current_script !== 'smack-change-password.php') {
        header("Location: " . BASE_URL . "smack-change-password.php");
        exit;
    }
}

// --- LOGIN ADDRESS: 30 DAYS, THEN CHOOSE (SS-1677) ---
// Every install gets its own login address (Sean, 30 Nov). The 30-day clock
// starts the first time an admin page loads on this core. Past it, an admin
// is sent to choose one before anything else, the same way the forced
// password change works above. Editors are never forced: the address is the
// site owner's setting. XHR calls are left alone so a JSON endpoint is never
// answered with an HTML page.
$GLOBALS['snapsmack_login_address_days_left'] = null;
$GLOBALS['snapsmack_fleet_login_warning_days'] = null;
if (isset($_SESSION['user_login']) && empty($_SESSION['force_password_change']) && smack_is_admin()) {
    require_once __DIR__ . '/login-address.php';
    $_la_settings = snapsmack_login_settings($pdo);
    $GLOBALS['snapsmack_fleet_login_warning_days'] = snapsmack_login_fleet_warning_days($_la_settings);
    if (!snapsmack_login_slug_chosen($_la_settings)) {
        $_la_deadline = snapsmack_login_deadline($pdo, $_la_settings);
        $GLOBALS['snapsmack_login_address_days_left'] = snapsmack_login_days_left($_la_deadline);
        $_la_xhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $_la_exempt = ['smack-login-address.php', 'smack-update.php', 'smack-change-password.php', 'smack-2fa.php'];
        if (!$_la_xhr && snapsmack_login_choice_overdue($_la_settings, $_la_deadline)
            && !in_array(basename($_SERVER['SCRIPT_FILENAME'] ?? ''), $_la_exempt, true)) {
            header('Location: ' . BASE_URL . 'smack-login-address.php');
            exit;
        }
    } elseif (snapsmack_login_fleet_overdue($_la_settings)) {
        $_la_xhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        $_la_exempt = ['smack-login-address.php', 'smack-update.php', 'smack-change-password.php', 'smack-2fa.php'];
        $_la_next = 'smack-login-address.php';
        // SS-1904: only the hub can rotate the fleet address, and only on Fleet
        // Settings. Rotating still asks for the owner's password and 2FA there.
        if (($_la_settings['multisite_role'] ?? '') === 'hub') {
            $_la_exempt[] = 'smack-fleet-settings.php';
            $_la_next = 'smack-fleet-settings.php#fleet-login-address';
        }
        if (!$_la_xhr && !in_array(basename($_SERVER['SCRIPT_FILENAME'] ?? ''), $_la_exempt, true)) {
            header('Location: ' . BASE_URL . $_la_next);
            exit;
        }
    }
    unset($_la_settings, $_la_deadline, $_la_xhr, $_la_exempt, $_la_next);
}

// --- USER PREFERENCE SYNC ---
// Fetch the user's preferred skin from the database so theme switching
// persists. Store both user_id and preferred_skin in the session.
if (isset($_SESSION['user_login'])) {
    try {
        $stmt = $pdo->prepare("SELECT id, preferred_skin, ui_mode FROM snap_users WHERE username = ? LIMIT 1");
        $stmt->execute([$_SESSION['user_login']]);
        $u_data = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($u_data) {
            // Store user ID for save operations like theme switching
            $_SESSION['user_id'] = $u_data['id'];

            // Only set the session skin if it hasn't been defined yet.
            // Default to midnight-lime if the database field is empty.
            if (!isset($_SESSION['user_preferred_skin'])) {
                $_SESSION['user_preferred_skin'] = (!empty($u_data['preferred_skin'])) ? $u_data['preferred_skin'] : 'midnight-lime';
            }

            // Load UI mode (bigwheel / pimpmobile) from DB so it persists across sessions.
            if (!isset($_SESSION['user_ui_mode'])) {
                $_SESSION['user_ui_mode'] = (!empty($u_data['ui_mode'])) ? $u_data['ui_mode'] : 'bigwheel';
            }

            // Load per-user default closing signatures (light/dark) into session.
            // Inner try/catch keeps older un-migrated schemas working silently.
            if (!isset($_SESSION['user_default_signature_light_image_id'])
                || !isset($_SESSION['user_default_signature_dark_image_id'])) {
                try {
                    $sig_stmt = $pdo->prepare(
                        "SELECT default_signature_light_image_id, default_signature_dark_image_id
                         FROM snap_users WHERE id = ? LIMIT 1"
                    );
                    $sig_stmt->execute([$u_data['id']]);
                    $sig_data = $sig_stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $_SESSION['user_default_signature_light_image_id'] = !empty($sig_data['default_signature_light_image_id'])
                        ? (int)$sig_data['default_signature_light_image_id']
                        : 0;
                    $_SESSION['user_default_signature_dark_image_id'] = !empty($sig_data['default_signature_dark_image_id'])
                        ? (int)$sig_data['default_signature_dark_image_id']
                        : 0;
                } catch (PDOException $sig_e) {
                    $_SESSION['user_default_signature_light_image_id'] = 0;
                    $_SESSION['user_default_signature_dark_image_id']  = 0;
                }
            }
        }
    } catch (PDOException $e) {
        // Silent fail: a database hiccup should not lock the entire admin interface
    }

    // Refresh the session cookie expiry on every authenticated page load.
    // Without this the cookie (and therefore the session) ages from login
    // time. With this, it's always "24 hours from last activity".
    setcookie(
        session_name(),
        session_id(),
        [
            'expires'  => time() + 86400,
            'path'     => '/',
            'secure'   => snap_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]
    );
}

// --- FORCE TOTP 2FA ENROLMENT (post-grace) ---
// After installed_at + 30 days, every admin must have TOTP enrolled. Until they
// do, all admin pages redirect to the enrolment screen. The enrolment pages,
// the updater, change-password, and logout are exempt so nobody is bricked.
// Total-lockout recovery is handled by the signed, site-bound, one-use
// Break-Glass Card. The old release-2fa-override filename is intentionally
// ignored: accepting an arbitrary file as an authentication bypass made any
// webroot write primitive a 2FA bypass.
if (isset($_SESSION['user_login'])) {
    $_2fa_current = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
    $_2fa_exempt  = ['smack-2fa.php', 'smack-2fa-verify.php', 'smack-update.php', 'smack-change-password.php'];
    if (!empty($_SESSION['totp_enrol_required'])) {
        $_2fa_exempt = ['smack-2fa.php', 'smack-2fa-verify.php', 'smack-change-password.php'];
    }
    if (!in_array($_2fa_current, $_2fa_exempt, true)) {
        try {
            // BREAK THE GLASS sets this immediately. It overrides the normal
            // grace period because the old TOTP material was deliberately burned.
            if (!empty($_SESSION['totp_enrol_required'])) {
                $_totp_stmt = $pdo->prepare(
                    "SELECT totp_enabled FROM snap_users WHERE id = ? LIMIT 1"
                );
                $_totp_stmt->execute([$_SESSION['user_id'] ?? 0]);
                if (!(int)$_totp_stmt->fetchColumn()) {
                    header('Location: ' . BASE_URL . 'smack-2fa.php?enrol=required');
                    exit;
                }
                unset($_SESSION['totp_enrol_required'], $_totp_stmt);
            }

            $_installed_at = $pdo->query(
                "SELECT setting_val FROM snap_settings WHERE setting_key = 'installed_at' LIMIT 1"
            )->fetchColumn();
            // Defensive: stamp installed_at the first time it's missing. Upgraded
            // installs thus get a fresh 30-day clock from now — honest, and it can
            // never brick an existing admin mid-session.
            if (!$_installed_at) {
                $pdo->prepare(
                    "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('installed_at', NOW())
                     ON DUPLICATE KEY UPDATE setting_val = setting_val"
                )->execute();
                $_installed_at = date('Y-m-d H:i:s');
            }
            $_inst_ts = strtotime((string)$_installed_at);
            if ($_inst_ts && time() > $_inst_ts + (30 * 86400)) {
                $_totp_stmt = $pdo->prepare("SELECT totp_enabled FROM snap_users WHERE id = ? LIMIT 1");
                $_totp_stmt->execute([$_SESSION['user_id'] ?? 0]);
                if (!(int)$_totp_stmt->fetchColumn()) {
                    $_SESSION['totp_enrol_required'] = 1;
                    header('Location: ' . BASE_URL . 'smack-2fa.php?enrol=required');
                    exit;
                }
                unset($_totp_stmt);
            }
        } catch (PDOException $e) {
            // Non-fatal: a DB hiccup must never hard-lock the admin out.
        }
        unset($_installed_at, $_inst_ts);
    }
    unset($_2fa_current, $_2fa_exempt);
}

// --- ADMIN-ONLY PAGE GATE (SECAUDIT 047) ---
// Central enforcement of the admin/editor boundary. Editors keep every content
// tool (posting, media, galleries, albums, categories, comments, pages, DMs,
// groups, help, their own password/2FA). Everything that changes site-wide
// configuration, accounts, secrets, system/data state, the fleet, or federation
// is administrator-only. Denylist by design: a new *content* page is editor-
// reachable by default; a new *config/system* page must be added here.
if (isset($_SESSION['user_login']) && !smack_is_admin()) {
    $_admin_only = [
        // Accounts & security
        'smack-users.php', 'smack-edit-user.php', 'smack-community-users.php',
        'smack-api-keys.php', 'smack-fingerprints.php', 'smack-privacy.php',
        'smack-break-glass.php', 'smack-verify.php', 'smack-preflight.php',
        // Settings & site-wide configuration
        'smack-settings.php', 'smack-globalvibe.php', 'smack-community-settings.php',
        'smack-maintenance.php', 'smack-schema.php', 'smack-tools.php',
        'smack-scripts.php', 'smack-css.php', 'smack-shortcodes.php', 'smack-menu.php',
        'smack-social-dock.php', 'smack-sticky-header.php', 'smack-masthead.php',
        'smack-skin.php', 'smack-appearance-archive.php', 'smack-appearance-solo.php',
        'smack-appearance-static.php', 'smack-ai-test.php',
        // The songs a skin's player gives to every visitor.
        'smack-sound-library.php',
        // Data, backup, recovery, updates, transport
        'smack-backup.php', 'smack-multisite-backup.php', 'smack-disaster.php',
        'smack-back.php', 'smack-smackback.php', 'smack-update.php', 'smack-ftp.php',
        'smack-push-it.php',
        // Repair / analytics APIs that write site settings or archive data — consumed
        // by the admin backup tool (SYBU), never needed by a content editor. SECAUDIT
        // 2026-08-15: these were editor-reachable (missing from denylist) and each
        // writes snap_settings and/or snap_images with no internal admin check.
        'smack-audit.php', 'smack-backfill.php', 'smack-stats.php',
        // Writes the server's crontab and launches CLI jobs: system state, not
        // content. Was editor-reachable with no check of its own.
        'smack-cron.php',
        // Multisite / fleet
        'smack-multisite.php', 'smack-multisite-breaches.php', 'smack-multisite-blogroll.php', 'smack-multisite-comments.php',
        'smack-multisite-crosspost.php', 'smack-multisite-posts.php',
        'smack-multisite-settings.php', 'smack-multisite-sso.php', 'smack-multisite-stats.php',
        // Federation control. (Interactions / smack-fediverse.php is intentionally
        // NOT here: it's the conversation side — replies/follows — which an editor may
        // work, like comments. DMs and the admin Forum ARE admin-only: DMs are the
        // blog's private 1:1 identity, and the Forum auto-registers the install on the hub.)
        'smack-fediverse-portal.php', 'smack-sv-tools.php', 'smack-sv-followers.php',
        'smack-pixelfed.php', 'smack-photochallenge.php', 'smack-photochallenge-queue.php',
        'smack-photochallenge-queued.php', 'smack-directory.php',
        'smack-dms.php', 'smack-forum.php',
    ];
    if (in_array(basename($_SERVER['SCRIPT_FILENAME'] ?? ''), $_admin_only, true)) {
        smack_require_admin();
    }
    unset($_admin_only);
}

// --- SMACKBACK BREACH GATE ---
// In lockout or paranoid mode, redirect all admin pages to smack-back.php
// when a breach is active. smack-back.php and smack-update.php are exempt
// (they're how you resolve the breach). Alert mode: no redirect.
// Breach LOCKDOWN allowlist (Sean's spec #2): while locked down the admin can
// reach only — the breach screen (silence the flash; the red skin stays), the
// updater (replace bad files), the support forum (get help), and the backup
// utilities (grab a backup BEFORE replacing files). Everything else redirects
// to the breach screen, forcing the owner to deal with the tampering.
$_smack_current = basename($_SERVER['SCRIPT_FILENAME'] ?? '');
// Idempotent first authenticated owner request after an interrupted update.
// Advisory failures remain visible; this does not resolve any existing breach.
if (smack_is_admin()) {
    require_once __DIR__ . '/installer-cleanup.php';
    snapsmack_cleanup_installers(dirname(__DIR__), $pdo);
}
$_smack_exempt  = [
    'smack-back.php',             // breach detail + silence-flash
    'smack-update.php',           // updater — replace bad files
    'smack-forum.php',            // support forum — get help
    'smack-backup.php',           // backup util (solo)
    'smack-multisite-backup.php', // backup util (fleet)
    'smack-multisite-breaches.php', // read-only cached fleet breach status
];

if (!in_array($_smack_current, $_smack_exempt, true)) {
    try {
        $_smack_row = $pdo->query(
            "SELECT setting_key, setting_val FROM snap_settings
             WHERE setting_key IN ('smackback_enabled', 'smackback_mode', 'smackback_status')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        if (($_smack_row['smackback_enabled'] ?? '0') === '1'
            && ($_smack_row['smackback_status'] ?? 'clean') === 'breach') {
            if (($_smack_row['smackback_mode'] ?? 'lockout') !== 'alert') {
                header('Location: ' . BASE_URL . 'smack-back.php');
                exit;
            } else {
                // Alert mode: let admin through but flag a banner for admin-header.php
                $GLOBALS['_smackback_alert_breach'] = true;
            }
        }
    } catch (PDOException $e) { /* non-fatal */ }
}
unset($_smack_current, $_smack_exempt, $_smack_row);

// --- NETWORK ALERT STATUS CHECK (Layer 2 — SC global YELLOW only) ---
// Poll SC for current alert level (throttled to every 30 min).
// Sets banner globals picked up by admin-header.php.
// Entirely separate from the Layer 1 hub/spoke RED above.
if (!defined('NALERT_CHECK_DONE')) {
    define('NALERT_CHECK_DONE', true);
    try {
        require_once __DIR__ . '/network-alert.php';
        nalert_maybe_poll();
        $_na = nalert_get_local();
        if ($_na['receive'] && in_array($_na['status'], ['yellow_slow', 'yellow_fast'], true)) {
            $GLOBALS['_nalert_status']  = $_na['status'];
            $GLOBALS['_nalert_message'] = $_na['message'];
        }
        unset($_na);
    } catch (Throwable $e) { /* non-fatal — network alert must never break admin access */ }
}
// ===== SNAPSMACK EOF =====
