<?php
/**
 * SNAPSMACK - Two-Factor Authentication Verification
 *
 * Interstitial step between successful password authentication and full
 * session grant. Shown only when the user has 2FA enabled. Accepts either
 * a live TOTP code or a one-time 2FA recovery code.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/db.php';

// SS-2061. This step answers only through the login address (?step=2fa), which
// snap-in.php serves. Asked for by its own .php name it is an ordinary missing
// page: Sean, 28 December 2026, "no SS login page should ever respond to .php
// on the end". Do not remove or loosen this without Sean's yes.
if (!defined('SNAPSMACK_2FA_AT_LOGIN_ADDRESS')) {
    $_GET  = ['name' => 'smack-2fa-verify'];
    $_POST = [];
    require __DIR__ . '/index.php';
    exit;
}

require_once 'core/totp.php';

// --- SESSION INITIALIZATION ---
// Must match the session config in snap-in.php and core/auth-smack.php exactly.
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

function snapsmack_2fa_destination(): string {
    if (($_SESSION['snapsmack_login_return'] ?? '') === 'app') return 'app';
    $oauth = (string)($_SESSION['snapsmack_oauth_return'] ?? '');
    if (($_SESSION['snapsmack_login_return'] ?? '') === 'oauth'
        && preg_match('#^/oauth/authorize(?:\?|$)#', $oauth)) return $oauth;
    return 'smack-admin.php';
}

// --- LOGIN ADDRESS ---
// Back to the login form, wherever it answers now: /snap-in until the owner
// chooses this site's own address, then that address (SS-1677). Built from
// the install's base path, so a site in a subfolder is not sent to the root.
require_once __DIR__ . '/core/login-address.php';
$login_settings_2fa = snapsmack_login_settings($pdo);
$login_url = snapsmack_login_path($login_settings_2fa);

// --- GUARD ---
// Only reachable if snap-in.php planted a pending user ID.
// If it's missing, the user hasn't passed password verification — send them back.
//
// SS-1876: a visitor here with no pending login has not given a password, so
// they must not be told the private login address. Before a choice, /snap-in
// as before; after one, this page answers as an ordinary missing page, the
// same as snap-in.php answers /snap-in. ($login_url below is used only once a
// correct password has planted the pending user.)
if (empty($_SESSION['totp_pending_user_id'])) {
    if (!snapsmack_login_slug_chosen($login_settings_2fa)) {
        header('Location: ' . $login_url);
        exit;
    }
    $_GET  = ['name' => 'snap-in'];
    $_POST = [];
    require __DIR__ . '/index.php';
    exit;
}

// Also block already-authenticated users.
if (isset($_SESSION['user_login'])) {
    header('Location: ' . snapsmack_2fa_destination());
    exit;
}

// --- BRUTE-FORCE PROTECTION ---
// Allow at most 5 failed TOTP attempts per pending session before expiring
// the pending session entirely. This prevents online brute-force of the
// 6-digit code space (1,000,000 possibilities) within the 30-second window.
if (!isset($_SESSION['totp_fail_count'])) {
    $_SESSION['totp_fail_count'] = 0;
}

if ($_SESSION['totp_fail_count'] >= 5) {
    // Too many failures — wipe the pending session and force a fresh login.
    session_unset();
    session_destroy();
    header('Location: ' . $login_url . '?err=2fa_locked');
    exit;
}

// --- TOTP TRUST COOKIE CHECK ---
// If the user has a valid ss_totp_trust cookie, verify it against the DB and,
// if good, skip the TOTP interstitial entirely and grant a full session now.
// This is the "remember this device for N days" fast-path.
function ss_totp_trust_days(PDO $pdo): int {
    $val = $pdo->query(
        "SELECT setting_val FROM snap_settings WHERE setting_key = 'totp_trust_days' LIMIT 1"
    )->fetchColumn();
    $days = (int)($val ?: 30);
    return max(1, min(90, $days));
}

function ss_totp_grant_trust(PDO $pdo, int $user_id, string $ua): string {
    $token      = bin2hex(random_bytes(32));   // 64-char hex raw token
    $token_hash = hash('sha256', $token);
    $days       = ss_totp_trust_days($pdo);
    // Defensive CREATE in case migration hasn't run yet on older installs
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `snap_totp_devices` (
            `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id`     INT UNSIGNED NOT NULL,
            `token_hash`  CHAR(64) NOT NULL,
            `device_hint` VARCHAR(120) NOT NULL DEFAULT '',
            `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `expires_at`  DATETIME NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_token_hash` (`token_hash`),
            KEY `idx_user_expires` (`user_id`, `expires_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    // Derive a friendly device hint from the UA string
    $hint = substr(preg_replace('/[^\x20-\x7E]/', '', $ua), 0, 120);
    $pdo->prepare(
        "INSERT INTO snap_totp_devices (user_id, token_hash, device_hint, expires_at)
         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? DAY))"
    )->execute([$user_id, $token_hash, $hint, $days]);
    return $token;
}

function ss_totp_check_trust(PDO $pdo, int $user_id): bool {
    $token = $_COOKIE['ss_totp_trust'] ?? '';
    if (strlen($token) !== 64) return false;
    $hash = hash('sha256', $token);
    try {
        $row = $pdo->prepare(
            "SELECT id FROM snap_totp_devices
             WHERE user_id = ? AND token_hash = ? AND expires_at > NOW() LIMIT 1"
        );
        $row->execute([$user_id, $hash]);
        return (bool)$row->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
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

// --- LOAD PENDING USER ---
$pending_id = (int) $_SESSION['totp_pending_user_id'];
$stmt = $pdo->prepare(
    "SELECT id, username, user_role, preferred_skin, force_password_change,
            totp_secret, totp_recovery_json
     FROM snap_users WHERE id = ? LIMIT 1"
);
$stmt->execute([$pending_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$user) {
    unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
    require_once __DIR__ . '/core/login-address.php';
    header('Location: ' . snapsmack_login_public_path($pdo));
    exit;
}

if (empty($user['totp_secret'])) {
    require_once __DIR__ . '/core/login-address.php';
    if (snapsmack_login_fleet_spoke_expired($pdo)) {
        unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
        $error = "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.";
    } else {
        // Shouldn't happen, but if the user no longer has 2FA active just log them in.
        unset($_SESSION['totp_pending_user_id']);
        $_SESSION['user_login']          = $user['username'];
        $_SESSION['user_role']           = $user['user_role'] ?: 'editor';
        $_SESSION['user_preferred_skin'] = $user['preferred_skin'] ?: null;
        $_SESSION['user_id']             = $user['id'];
        header('Location: ' . snapsmack_2fa_destination());
        exit;
    }
}

// --- TOTP TRUST COOKIE CHECK ---
// Trusted-device fast-path: if a valid ss_totp_trust cookie matches this user,
// grant a full session now and skip the code prompt. MUST run here, AFTER the
// pending user is loaded — $pending_id and $user are both defined at this point.
// (Previously this ran before they existed and fataled on PHP 8 with a null→int
// TypeError on ss_totp_check_trust(), locking every 2FA user out of the admin.)
if (ss_totp_check_trust($pdo, $pending_id)) {
    require_once __DIR__ . '/core/login-address.php';
    if (snapsmack_login_fleet_spoke_expired($pdo)) {
        unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
        $error = "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.";
    } else {
        // Trusted device — grant full session, no TOTP needed.
        session_regenerate_id(true);
        unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
        $_SESSION['user_login']          = $user['username'];
        $_SESSION['user_role']           = $user['user_role'] ?: 'editor';
        $_SESSION['user_preferred_skin'] = $user['preferred_skin'] ?: null;
        $_SESSION['user_id']             = $user['id'];
        if (!empty($user['force_password_change'])) {
            $_SESSION['force_password_change'] = true;
            header("Location: smack-change-password.php");
            exit;
        }
        header('Location: ' . snapsmack_2fa_destination());
        exit;
    }
}

$error      = $error ?? '';
$active_tab = 'totp'; // 'totp' or 'recovery'

// --- VERIFICATION HANDLER ---
if (empty($error) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $verify_type = $_POST['verify_type'] ?? 'totp';

    // ── Live TOTP code ───────────────────────────────────────────────────────
    if ($verify_type === 'totp') {
        $submitted = trim($_POST['totp_code'] ?? '');
        if (totp_verify($user['totp_secret'], $submitted)) {
            require_once __DIR__ . '/core/login-address.php';
            if (snapsmack_login_fleet_spoke_expired($pdo)) {
                unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
                $error = "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.";
            } else {
                // Code is good — regenerate session ID to prevent session fixation,
                // then clear the pending state and grant a full session.
                session_regenerate_id(true);
                unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
                $_SESSION['user_login']          = $user['username'];
                $_SESSION['user_role']           = $user['user_role'] ?: 'editor';
                $_SESSION['user_preferred_skin'] = $user['preferred_skin'] ?: null;
                $_SESSION['user_id']             = $user['id'];

            // Issue long-lived trust cookie if user checked "Trust this device"
            if (!empty($_POST['trust_device'])) {
                $trust_token = ss_totp_grant_trust($pdo, $user['id'], $_SERVER['HTTP_USER_AGENT'] ?? '');
                $trust_days  = ss_totp_trust_days($pdo);
                $is_https    = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
                            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
                setcookie('ss_totp_trust', $trust_token, [
                    'expires'  => time() + ($trust_days * 86400),
                    'path'     => '/',
                    'secure'   => $is_https,
                    'httponly' => true,
                    'samesite' => 'Strict',
                ]);
            }

            if (!empty($user['force_password_change'])) {
                $_SESSION['force_password_change'] = true;
                header("Location: smack-change-password.php");
                exit;
            }

            header('Location: ' . snapsmack_2fa_destination());
            exit;
            }
        } else {
            $_SESSION['totp_fail_count']++;
            $error      = 'Incorrect code. Check your authenticator app and try again.';
            $active_tab = 'totp';
        }

    // ── 2FA recovery code ────────────────────────────────────────────────────
    } elseif ($verify_type === 'recovery') {
        $active_tab  = 'recovery';
        $submitted   = strtoupper(trim($_POST['recovery_code'] ?? ''));
        $hashed_json = $user['totp_recovery_json'] ?? '';
        $hashed      = $hashed_json ? json_decode($hashed_json, true) : [];

        $matched_index = ($hashed && is_array($hashed)) ? totp_verify_recovery($submitted, $hashed) : -1;

        if ($matched_index >= 0) {
            require_once __DIR__ . '/core/login-address.php';
            if (snapsmack_login_fleet_spoke_expired($pdo)) {
                unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
                $error = "This site's login address has expired. Log in to your hub and rotate it under Fleet Settings, Fleet login address.";
            } else {
                // Burn the used recovery code, and record that a new password is
                // owed. core/auth-smack.php reads the column on every request,
                // so the session flag below is not enough on its own (SS-2225).
                array_splice($hashed, $matched_index, 1);
                $pdo->prepare("UPDATE snap_users SET totp_recovery_json = ?, force_password_change = 1 WHERE id = ?")
                    ->execute([json_encode(array_values($hashed)), $user['id']]);

                // Regenerate session ID before granting access.
                session_regenerate_id(true);
                unset($_SESSION['totp_pending_user_id'], $_SESSION['totp_fail_count']);
                $_SESSION['user_login']            = $user['username'];
                $_SESSION['user_role']             = $user['user_role'] ?: 'editor';
                $_SESSION['user_preferred_skin']   = $user['preferred_skin'] ?: null;
                $_SESSION['user_id']               = $user['id'];
                // Force a password change — burning a recovery code means something
                // went wrong with the authenticator and the admin should be aware.
                $_SESSION['force_password_change'] = true;

                header("Location: smack-change-password.php");
                exit;
            }
        } else {
            $_SESSION['totp_fail_count']++;
            $error = 'Invalid recovery code.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Two-Factor Authentication | SNAPSMACK Admin</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap">
    <link rel="stylesheet" href="assets/css/admin-theme-geometry-master.css">
    <link rel="stylesheet" href="assets/css/admin-quota.css">
    <link rel="stylesheet" href="<?php echo htmlspecialchars($active_skin_path); ?>">
</head>
<body class="login-body">
    <div class="login-container">
        <div class="login-box">
            <h1>SNAPSMACK</h1>
            <p class="quota-2fa-verify-n01">Two-Factor Authentication</p>

            <?php if ($error): ?>
                <div class="alert alert-error">&gt; <?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <div class="login-tabs">
                <button type="button" class="login-tab <?php echo $active_tab === 'totp' ? 'active' : ''; ?>"
                        data-tab="totp" onclick="switchTab('totp')">Authenticator Code</button>
                <button type="button" class="login-tab <?php echo $active_tab === 'recovery' ? 'active' : ''; ?>"
                        data-tab="recovery" onclick="switchTab('recovery')">Recovery Code</button>
            </div>

            <!-- TOTP CODE -->
            <div id="panel-totp" class="login-panel <?php echo $active_tab === 'totp' ? 'active' : ''; ?>">
                <form method="POST">
                    <input type="hidden" name="verify_type" value="totp">
                    <div class="control-group">
                        <label>6-DIGIT CODE</label>
                        <input type="text" name="totp_code" maxlength="6" pattern="\d{6}"
                               inputmode="numeric" autocomplete="one-time-code"
                               placeholder="000000"
                               <?php echo $active_tab === 'totp' ? 'autofocus' : ''; ?>
                               required>
                    </div>
                    <div class="control-group quota-2fa-verify-n02">
                        <label class="quota-2fa-verify-n03">
                            <input type="checkbox" name="trust_device" value="1" class="quota-2fa-verify-n04">
                            TRUST THIS DEVICE FOR <?php echo ss_totp_trust_days($pdo); ?> DAYS
                        </label>
                    </div>
                    <button type="submit" class="master-update-btn">VERIFY &amp; CONTINUE</button>
                </form>
            </div>

            <!-- 2FA RECOVERY CODE -->
            <div id="panel-recovery" class="login-panel <?php echo $active_tab === 'recovery' ? 'active' : ''; ?>">
                <form method="POST">
                    <input type="hidden" name="verify_type" value="recovery">
                    <p class="login-hint">Enter one of the recovery codes you saved when you set up 2FA. Each code works once and will be removed after use.</p>
                    <div class="control-group">
                        <label>RECOVERY CODE</label>
                        <input type="text" name="recovery_code" required autocomplete="off"
                               placeholder="XXXXXXXX-XXXXXXXX"
                               class="quota-2fa-verify-n05"
                               <?php echo $active_tab === 'recovery' ? 'autofocus' : ''; ?>>
                    </div>
                    <button type="submit" class="master-update-btn">USE RECOVERY CODE</button>
                </form>
            </div>

            <a href="<?php echo htmlspecialchars($login_url, ENT_QUOTES); ?>" class="login-aux-link">&larr; BACK TO LOGIN</a>
        </div>
    </div>
    <script src="assets/js/smack-login.js"></script>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
