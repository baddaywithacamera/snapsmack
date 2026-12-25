<?php
/**
 * SMACK CENTRAL - Login
 */

require_once __DIR__ . '/sc-config.php';
require_once __DIR__ . '/sc-db.php';
if (file_exists(__DIR__ . '/sc-version.php')) require_once __DIR__ . '/sc-version.php';

if (session_status() === PHP_SESSION_NONE) {
    $_sc_sess_dir = __DIR__ . '/.sc-sessions';
    if (!is_dir($_sc_sess_dir)) {
        @mkdir($_sc_sess_dir, 0700, true);
    }
    session_save_path($_sc_sess_dir);
    ini_set('session.gc_maxlifetime', 28800);
    session_name(SC_SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 28800,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Already logged in — go to dashboard.
if (!empty($_SESSION['sc_admin_id'])) {
    header('Location: sc-dashboard.php');
    exit;
}

require_once __DIR__ . '/sc-login-guard.php';
require_once __DIR__ . '/sc-totp.php';

$error = '';
$db = sc_db();
$csrf = $_SESSION['sc_login_csrf'] ??= bin2hex(random_bytes(32));
if ((int)($_SESSION['sc_pending_factor']['expires'] ?? 0) < time()) {
    unset($_SESSION['sc_pending_factor']);
}

$next = is_string($_GET['next'] ?? null) ? $_GET['next'] : '';
if (!preg_match('~\A/?(?:[a-z0-9_-]+/)*(sc-[a-z-]+\.php)(\?[^\x00-\x20\x7f]*)?\z~i', $next, $destination)) {
    $next = 'sc-dashboard.php';
} else {
    $next = $destination[1] . ($destination[2] ?? '');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = sc_login_ip();
    $submittedCsrf = $_POST['csrf'] ?? null;
    if (!is_string($submittedCsrf) || !hash_equals($csrf, $submittedCsrf)) {
        http_response_code(403);
        $error = 'Reload the sign-in page and try again.';
    } elseif (isset($_POST['cancel_factor'])) {
        unset($_SESSION['sc_pending_factor']);
        header('Location: sc-login.php?next=' . urlencode($next));
        exit;
    } elseif (sc_login_is_locked($db, $ip)) {
        $error = 'Too many failed attempts. Please wait a few minutes and try again.';
    } else {
        $pending = $_SESSION['sc_pending_factor'] ?? null;
        $user = null;
        $factor = null;
        $needsCode = false;
        if ($pending !== null) {
            $code = is_string($_POST['factor_code'] ?? null) ? $_POST['factor_code'] : '';
            $factor = sc_totp_consume_for_login($db, (int)$pending['id'], $code);
            if ($factor !== null) {
                $lookup = $db->prepare('SELECT id, username FROM sc_admin_users WHERE id = ?');
                $lookup->execute([$pending['id']]);
                $user = $lookup->fetch() ?: null;
                $next = $pending['next'];
            }
        } else {
            $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
            $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
            if ($username !== '' && $password !== '') {
                $lookup = $db->prepare('SELECT id, username, password_hash FROM sc_admin_users WHERE username = ?');
                $lookup->execute([$username]);
                $account = $lookup->fetch();
                if (password_verify($password, $account['password_hash'] ?? '$2y$10$usesomesillystringforsalt0000000000000000000000000000000e')
                    && $account) {
                    if (sc_totp_is_enrolled($db, (int)$account['id'])) {
                        session_regenerate_id(true);
                        $_SESSION['sc_pending_factor'] = ['id' => (int)$account['id'], 'expires' => time() + 300, 'next' => $next];
                        $needsCode = true;
                    } else {
                        $user = $account;
                    }
                }
            }
        }
        if ($user !== null) {
            sc_login_clear($db, $ip);
            session_regenerate_id(true);
            unset($_SESSION['sc_pending_factor'], $_SESSION['sc_login_csrf']);
            $_SESSION['sc_admin_id'] = $user['id'];
            $_SESSION['sc_admin_name'] = $user['username'];
            $_SESSION['sc_admin_factor_version'] = $factor['version'] ?? null;
            if (!empty($factor['recovered'])) {
                $_SESSION['sc_admin_recovery_until'] = (int)$pending['expires'];
            } else {
                unset($_SESSION['sc_admin_recovery_until']);
            }
            $_SESSION['sc_expires_at'] = time() + 28800;
            $db->prepare('UPDATE sc_admin_users SET last_login_at = NOW() WHERE id = ?')->execute([$user['id']]);
            header('Location: ' . $next);
            exit;
        }
        if (!$needsCode) {
            sc_login_record_failure($db, $ip);
            $error = 'Invalid credentials.';
        }
    }
}
$askingForCode = isset($_SESSION['sc_pending_factor']);

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>SMACK CENTRAL â Login</title>
<?php $sc_v = defined('SC_VERSION') ? SC_VERSION : '0'; ?>
<link rel="stylesheet" href="assets/css/sc-geometry.css?v=<?php echo $sc_v; ?>">
<link rel="stylesheet" href="assets/css/sc-colours.css?v=<?php echo $sc_v; ?>">
<link rel="stylesheet" href="assets/css/sc-admin.css?v=<?php echo $sc_v; ?>">
</head>
<body class="sc-login-page">
<div class="sc-login-wrap">
  <div class="sc-login-box">
    <div class="sc-login-brand">SMACK CENTRAL</div>
    <div class="sc-login-sub">Hub Administration</div>
    <?php if ($error): ?>
    <div class="sc-alert sc-alert--error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>
    <form method="post" action="sc-login.php?next=<?php echo urlencode($next); ?>">
      <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
      <?php if ($askingForCode): ?>
      <div class="sc-field">
        <label for="factor-code">Authenticator or recovery code</label>
        <input id="factor-code" type="text" name="factor_code" autofocus autocomplete="one-time-code" required>
      </div>
      <button type="submit" class="sc-btn sc-btn--full">Verify and sign in</button>
      <button type="submit" name="cancel_factor" value="1" class="sc-btn sc-btn--full" formnovalidate>Back to sign in</button>
      <?php else: ?>
      <div class="sc-field">
        <label for="username">Username</label>
        <input id="username" type="text" name="username" autofocus autocomplete="username" required
               value="<?php echo htmlspecialchars(is_string($_POST['username'] ?? null) ? $_POST['username'] : ''); ?>">
      </div>
      <div class="sc-field">
        <label for="password">Password</label>
        <input id="password" type="password" name="password" autocomplete="current-password" required>
      </div>
      <button type="submit" class="sc-btn sc-btn--full">Sign in</button>
      <?php endif; ?>
    </form>
  </div>
</div>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
