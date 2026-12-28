<?php
/**
 * SNAPSMACK - Admin login portal
 *
 * Until the owner chooses this site's login address, it answers at /snap-in.
 * Once an address is chosen (SS-1677, core/login-address.php), index.php
 * serves this file at that address and every other path is handed to
 * index.php as an ordinary missing page.
 *
 * IT NEVER ANSWERS AT A .php ADDRESS (SS-2061, Sean, 28 December 2026):
 * /snap-in.php, however it is spelled, is a missing page, before and after a
 * choice. The refusal lives in snapsmack_login_entry_allowed(). Do not remove
 * or loosen it without Sean's yes; if it causes a lockout or a blank page, fix
 * that and keep the refusal. (It was removed once before, on 27 Sep 2026 in
 * 8b773fbc, together with the ?key= recovery redirect, which stays gone.)
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/db.php';

// SS-1677 and SS-2061. A .php address never reaches the login, and once this
// site has its own login address /snap-in is shut too: both answer exactly as
// any missing page does, by handing the request to index.php's 404, so a
// scanner learns nothing.
require_once __DIR__ . '/core/login-address.php';
if (!snapsmack_login_entry_allowed($_SERVER, snapsmack_login_settings($pdo))) {
    $_GET = ['name' => 'snap-in'];
    $_POST = [];
    require __DIR__ . '/index.php';
    exit;
}

require_once 'core/auth-recovery.php';
require_once 'core/totp.php';
require_once 'core/client-ip.php';

// SECAUDIT 049: the login portal must emit the same security headers as every
// other page. snap-in.php does not load the core/constants.php -> skin-manifest.php
// chain that pulls these in elsewhere, so without this the CSP/HSTS are absent on
// the login response for installs that rely on the PHP headers rather than server
// config. Idempotent (guarded by SNAPSMACK_SECURITY_HEADERS_EMITTED); must stay
// above any output so headers_sent() is still false.
require_once 'core/http-security-headers.php';

// ─────────────────────────────────────────────────────────────────────────────
// LOGIN PROTECTION HELPERS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Resolve the real client IP.
 *
 * SECAUDIT 035: this used to prefer X-Forwarded-For unconditionally. Because
 * nothing verified that the request actually ARRIVED through a proxy, any
 * visitor could set the header and choose which address the login gate and the
 * brute-force counter would act on — evading the five-strike ban by varying it,
 * or banning a chosen victim (including the owner) by repeating it.
 *
 * Resolution now lives in core/client-ip.php and honours forwarded headers only
 * when the peer is a configured trusted proxy. The name is kept so existing
 * call sites are unchanged.
 */
function snap_client_ip(): string {
    global $pdo;
    return snap_trusted_client_ip(isset($pdo) && $pdo instanceof PDO ? $pdo : null);
}

/**
 * Record a failed login attempt for the given IP.
 * The counter is enforced only on login submissions. It must never write the
 * address into the site-wide ban table: doing that made the login page itself
 * return 403 for seven days and locked the owner out of the recovery UI.
 *
 * Threshold : 5 failures
 * Window    : 10 minutes
 * Cooldown   : remainder of the 10-minute window
 */
function snap_record_login_failure(PDO $pdo, string $ip): void {
    // Upsert failure counter — reset if the existing window is stale
    $pdo->prepare(
        "INSERT INTO snap_rate_limits (ip, action, count, window_start)
         VALUES (?, 'login_fail', 1, NOW())
         ON DUPLICATE KEY UPDATE
           count        = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), 1, count + 1),
           window_start = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), NOW(), window_start)"
    )->execute([$ip]);

}

/** Is this address still inside the short login-only cooldown? */
function snap_login_is_rate_limited(PDO $pdo, string $ip): bool {
    $row = $pdo->prepare(
        "SELECT count FROM snap_rate_limits
         WHERE ip = ? AND action = 'login_fail'
           AND window_start >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
         LIMIT 1"
    );
    $row->execute([$ip]);
    return (int)($row->fetchColumn() ?: 0) >= 5;
}

/** Record a failed recovery-code attempt without affecting password login. */
function snap_record_recovery_failure(PDO $pdo, string $ip): void {
    $pdo->prepare(
        "INSERT INTO snap_rate_limits (ip, action, count, window_start)
         VALUES (?, 'recovery_fail', 1, NOW())
         ON DUPLICATE KEY UPDATE
           count        = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), 1, count + 1),
           window_start = IF(window_start < DATE_SUB(NOW(), INTERVAL 10 MINUTE), NOW(), window_start)"
    )->execute([$ip]);
}

/** Is this address inside the recovery-code-only cooldown? */
function snap_recovery_is_rate_limited(PDO $pdo, string $ip): bool {
    $row = $pdo->prepare(
        "SELECT count FROM snap_rate_limits
         WHERE ip = ? AND action = 'recovery_fail'
           AND window_start >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)
         LIMIT 1"
    );
    $row->execute([$ip]);
    return (int)($row->fetchColumn() ?: 0) >= 5;
}

/** A successful method clears only its own failure counter. */
function snap_clear_auth_failures(PDO $pdo, string $ip, string $action): void {
    if (!in_array($action, ['login_fail', 'recovery_fail'], true)) return;
    $pdo->prepare("DELETE FROM snap_rate_limits WHERE ip = ? AND action = ?")
        ->execute([$ip, $action]);
}

// Do not refuse GET access based on the requested filename or User-Agent.
// Those heuristics provided no credential protection and could hide the login
// and recovery form behind an unexplained 403 on legitimate browsers. Actual
// authentication attempts are rate-limited below; manual IP bans remain
// enforced by the following gate.

// --- IP BAN GATE ---
// Resolve client IP and check for an active ban before doing anything else.
$_snap_ip = snap_client_ip();
try {
    snap_ip_ban_maintenance($pdo);
    $_ban_check = $pdo->prepare(
        "SELECT expires_at FROM snap_ip_bans WHERE ip = ? AND expires_at > NOW() LIMIT 1"
    );
    $_ban_check->execute([$_snap_ip]);
    if ($_ban_check->fetchColumn()) {
        http_response_code(403);
        exit;
    }
} catch (PDOException $e) {
    // Table may not exist yet on older installs — fail open so login still works
}
unset($_ban_check);

// --- SESSION INITIALIZATION ---
if (session_status() === PHP_SESSION_NONE) {
    $ss_session_dir = __DIR__ . '/data/sessions';
    if (!is_dir($ss_session_dir)) {
        @mkdir($ss_session_dir, 0700, true);
        @file_put_contents($ss_session_dir . '/.htaccess', "Order deny,allow\nDeny from all\n");
    }
    if (is_dir($ss_session_dir) && is_writable($ss_session_dir)) {
        session_save_path($ss_session_dir);
    }
    session_set_cookie_params([
        'lifetime' => 86400,
        'path'     => '/',
        'secure'   => (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
                   || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.gc_maxlifetime', 86400);
    session_start();
}

// SS-2061. The 2FA step answers at the login address itself (?step=2fa), never
// at smack-2fa-verify.php: Sean, 28 December 2026, "no SS login page should
// ever respond to .php on the end". It sits HERE, after the entry gate (which
// has refused every .php spelling and, after a choice, anything but the chosen
// address), after the IP ban gate (a banned address never reaches the code
// form) and after the session is started with the login's own settings.
if (($_GET['step'] ?? '') === '2fa') {
    define('SNAPSMACK_2FA_AT_LOGIN_ADDRESS', true);
    require __DIR__ . '/smack-2fa-verify.php';
    exit;
}

if (!function_exists('snapsmack_login_destination')) {
    function snapsmack_login_destination(): string {
        if (($_SESSION['snapsmack_login_return'] ?? '') === 'app') return 'app';
        $oauth = (string)($_SESSION['snapsmack_oauth_return'] ?? '');
        if (($_SESSION['snapsmack_login_return'] ?? '') === 'oauth'
            && preg_match('#^/oauth/authorize(?:\?|$)#', $oauth)) return $oauth;
        return 'smack-admin.php';
    }
}

// --- REDIRECT FOR EXISTING SESSIONS ---
if (isset($_SESSION['user_login'])) {
    header('Location: ' . snapsmack_login_destination());
    exit;
}

// --- ADMIN THEME RESOLUTION ---
if (!isset($settings)) {
    $settings_stmt = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
    $settings = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

$active_theme    = $settings['active_theme'] ?? 'midnight-lime';
$theme_base      = "assets/adminthemes/{$active_theme}/";
$manifest_path   = $theme_base . "{$active_theme}-manifest.php";
$colour_css_file = "admin-theme-colours-{$active_theme}.css";

if (file_exists($manifest_path)) {
    $m_data = include $manifest_path;
    if (isset($m_data['css_file'])) {
        $colour_css_file = $m_data['css_file'];
    }
}

$active_skin_path = $theme_base . $colour_css_file;

$error      = '';
$active_tab = (($_GET['tab'] ?? '') === 'recovery') ? 'recovery' : 'password';

if (($_GET['err'] ?? '') === '2fa_locked') {
    $error = 'Too many failed 2FA attempts. Please log in again.';
}

// --- AUTHENTICATION HANDLER ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login_type = $_POST['login_type'] ?? 'password';

    if ($login_type === 'password') {
        $active_tab = 'password';
        if (snap_login_is_rate_limited($pdo, $_snap_ip)) {
            http_response_code(429);
            $error = "TOO MANY PASSWORD ATTEMPTS: Wait ten minutes or use a recovery code now.";
        } else {
            $user_input = trim($_POST['username'] ?? '');
            $pass_input = $_POST['password'] ?? '';

        $stmt = $pdo->prepare("SELECT id, username, password_hash, user_role, preferred_skin, force_password_change, totp_enabled, totp_secret FROM snap_users WHERE username = ?");
        $stmt->execute([$user_input]);
        $user = $stmt->fetch();

        // SECAUDIT 047: when the username doesn't exist, still run one bcrypt
        // verify against a fixed dummy hash so the response time doesn't reveal
        // which usernames are valid (timing-based user enumeration).
        if (!$user) {
            password_verify($pass_input, '$2y$10$usesomesillystringforsalt0000000000000000000000000000000e');
        }

        if ($user && password_verify($pass_input, $user['password_hash'])) {
            try { snap_clear_auth_failures($pdo, $_snap_ip, 'login_fail'); } catch (PDOException $e) {}
            if (!empty($user['totp_enabled']) && !empty($user['totp_secret'])) {
                // Check for a valid long-lived TOTP trust cookie before sending
                // the user through the interstitial. If the cookie is good, skip
                // 2FA entirely and grant the session directly.
                $ss_trust_skip = false;
                $ss_trust_token = $_COOKIE['ss_totp_trust'] ?? '';
                if (strlen($ss_trust_token) === 64) {
                    $ss_trust_hash = hash('sha256', $ss_trust_token);
                    try {
                        $ss_trust_row = $pdo->prepare(
                            "SELECT id FROM snap_totp_devices
                             WHERE user_id = ? AND token_hash = ? AND expires_at > NOW() LIMIT 1"
                        );
                        $ss_trust_row->execute([$user['id'], $ss_trust_hash]);
                        $ss_trust_skip = (bool)$ss_trust_row->fetchColumn();
                    } catch (PDOException $e) { /* table may not exist yet on older installs */ }
                }

                if ($ss_trust_skip) {
                    if (snapsmack_login_fleet_spoke_expired($pdo)) {
                        $error = "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.";
                    } else {
                        // Trusted device -- grant full session without TOTP.
                        session_regenerate_id(true);
                        $_SESSION['user_login']          = $user['username'];
                        $_SESSION['user_role']           = $user['user_role'] ?: 'editor';
                        $_SESSION['user_preferred_skin'] = $user['preferred_skin'] ?: null;
                        $_SESSION['user_id']             = $user['id'];
                        if (!empty($user['force_password_change'])) {
                            $_SESSION['force_password_change'] = true;
                            header('Location: smack-change-password.php');
                            exit;
                        }
                        header('Location: ' . snapsmack_login_destination());
                        exit;
                    }
                } else {
                    session_regenerate_id(true);
                    $_SESSION['totp_pending_user_id'] = $user['id'];
                    // SS-2061: the 2FA step is this same login address with
                    // ?step=2fa. A relative reference keeps whatever address
                    // the login answered at, /snap-in or the private one,
                    // in a subfolder or not.
                    header('Location: ?step=2fa');
                    exit;
                }
            } elseif (snapsmack_login_fleet_spoke_expired($pdo)) {
                $error = "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.";
            } else {

                session_regenerate_id(true);
                $_SESSION['user_login']          = $user['username'];
                $_SESSION['user_role']           = $user['user_role'] ?: 'editor';
                $_SESSION['user_preferred_skin'] = $user['preferred_skin'] ?: null;
                $_SESSION['user_id']             = $user['id'];

                if (!empty($user['force_password_change'])) {
                    $_SESSION['force_password_change'] = true;
                    header("Location: smack-change-password.php");
                    exit;
                }

                header('Location: ' . snapsmack_login_destination());
                exit;
            }
        } else {
            $error = "ACCESS DENIED: Invalid credentials.";
            try { snap_record_login_failure($pdo, $_snap_ip); } catch (PDOException $e) {}
        }
        }

    } elseif ($login_type === 'recovery') {
        $active_tab = 'recovery';
        if (snap_recovery_is_rate_limited($pdo, $_snap_ip)) {
            http_response_code(429);
            $error = "TOO MANY RECOVERY CODE ATTEMPTS: Wait ten minutes or use your password now.";
        } else {
            $rec_user   = trim($_POST['rec_username'] ?? '');
            $rec_code   = strtoupper(trim($_POST['rec_code'] ?? ''));

        $user = snapsmack_validate_recovery_code($pdo, $rec_user, $rec_code);

        if ($user) {
            try { snap_clear_auth_failures($pdo, $_snap_ip, 'recovery_fail'); } catch (PDOException $e) {}
            snapsmack_consume_recovery_code(
                $pdo,
                (int)$user['id'],
                (string)($user['_snapsmack_recovery_kind'] ?? 'account'),
                isset($user['_snapsmack_recovery_index']) ? (int)$user['_snapsmack_recovery_index'] : null
            );
            session_regenerate_id(true);
            $_SESSION['user_login']            = $user['username'];
            $_SESSION['user_role']             = $user['user_role'] ?: 'editor';
            $_SESSION['user_preferred_skin']   = $user['preferred_skin'] ?: null;
            $_SESSION['user_id']               = $user['id'];
            $_SESSION['force_password_change'] = true;
            header("Location: smack-change-password.php");
            exit;
        } else {
            $error = "ACCESS DENIED: Invalid username or recovery code.";
            try { snap_record_recovery_failure($pdo, $_snap_ip); } catch (PDOException $e) {}
        }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login | SNAPSMACK Admin</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" href="assets/css/admin-theme-geometry-master.css">
    <link rel="stylesheet" href="<?php echo htmlspecialchars($active_skin_path); ?>">
</head>
<body class="login-page">

<div class="login-wrap">
    <div class="login-box">

        <div class="login-logo">
            <span class="logo-text">SNAPSMACK</span>
        </div>

        <?php if ($error): ?>
        <div class="login-error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <div class="login-tabs">
            <button class="login-tab <?php echo $active_tab === 'password' ? 'active' : ''; ?>"
                    data-tab="login-password">PASSWORD</button>
            <button class="login-tab <?php echo $active_tab === 'recovery' ? 'active' : ''; ?>"
                    data-tab="login-recovery">RECOVERY CODE</button>
        </div>

        <!-- PASSWORD TAB -->
        <div class="login-panel <?php echo $active_tab === 'password' ? 'active' : ''; ?>" id="login-password">
            <form method="POST" action="" autocomplete="off">
                <input type="hidden" name="login_type" value="password">

                <div class="control-group">
                    <label for="username">USERNAME</label>
                    <input type="text" id="username" name="username"
                           value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>"
                           autocomplete="username" required>
                </div>

                <div class="control-group">
                    <label for="password">PASSWORD</label>
                    <input type="password" id="password" name="password"
                           autocomplete="current-password" required>
                </div>

                <button type="submit" class="btn-smack btn-login">AUTHORIZE ACCESS</button>
            </form>
        </div>

        <!-- RECOVERY CODE TAB -->
        <div class="login-panel <?php echo $active_tab === 'recovery' ? 'active' : ''; ?>" id="login-recovery">
            <form method="POST" action="" autocomplete="off">
                <input type="hidden" name="login_type" value="recovery">

                <div class="control-group">
                    <label for="rec_username">USERNAME</label>
                    <input type="text" id="rec_username" name="rec_username"
                           value="<?php echo htmlspecialchars($_POST['rec_username'] ?? ''); ?>"
                           autocomplete="username" required>
                </div>

                <div class="control-group">
                    <label for="rec_code">RECOVERY CODE</label>
                    <input type="text" id="rec_code" name="rec_code"
                           placeholder="SNAP-XXXX-XXXX-XXXX or XXXXXXXX-XXXXXXXX"
                           autocomplete="off" required>
                    <span class="field-tip" data-tip="Use a saved 2FA recovery code or the one-time account recovery code generated by User Manager.">&#9432;</span>
                </div>

                <button type="submit" class="btn-smack btn-login">AUTHORIZE ACCESS</button>
            </form>
        </div>

        <div class="login-aux">
            <a href="?tab=recovery" class="login-aux-link">Forgot password?</a>
        </div>

        <div style="text-align:center; margin-top:14px; padding-top:14px; border-top:1px solid var(--border,rgba(255,255,255,0.08));">
            <a href="/" class="login-aux-link">&larr; RETURN TO SITE</a>
    </div><!-- /.login-box -->

</div><!-- /.login-wrap -->

<script src="<?php echo (defined('BASE_URL') ? BASE_URL : '/'); ?>assets/js/ss-snap-in-tabs.js?v=<?php echo (defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '1'); ?>" defer></script>

</body>
</html>
<?php // ===== SNAPSMACK EOF =====
