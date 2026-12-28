<?php
/**
 * SNAPSMACK - Password Reset
 *
 * Two-step email-based password reset.
 * Step 1: Enter email address → receive reset link.
 * Step 2: Click link → set new password.
 * No admin login required — this is the "locked out" path.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/db.php';
require_once 'core/auth-recovery.php';
require_once 'core/client-ip.php';
require_once 'core/login-address.php';
require_once 'core/mail-address-limit.php'; // SS-1105
// "Back to login" goes wherever the login answers now (SS-1677).
// SS-1876: this page needs no login, so its "Back to login" links must never
// carry the private login address: /snap-in before a choice, the home page after.
$login_href = htmlspecialchars(snapsmack_login_public_href(snapsmack_login_settings($pdo)), ENT_QUOTES);
$login_label = snapsmack_login_slug_chosen(snapsmack_login_settings($pdo)) ? '&larr; Back to the site' : '&larr; Back to login';

// --- SESSION, BEFORE ANY TOKEN IS ASKED FOR (SS-1603) ---
// THE FAULT, AND IT IS THE OPPOSITE OF A MISSING CHECK. This page already
// verified a token: csrf_verify() below on the request, csrf_field() in the
// form. What it never did was START A SESSION. csrf_token() returns '' without
// one, so csrf_field() rendered an EMPTY hidden input, and csrf_verify() then
// refused the submission with "no session" -- 403 before the reset mail could
// even be requested. The guard was working perfectly and refusing every
// legitimate person, which is still a defect: this is the locked-out path, so
// the people it turned away were people who could not get in by any other
// route.
//
// THE BOOTSTRAP IS THE SHARED ONE, not a bare session_start(). SS-1470 moved
// the save path, cookie params and gc_maxlifetime into
// core/session-store.php precisely so every entry point reads the SAME store:
// core/auth-smack.php and core/maintenance-gate.php both call it, and the
// gate's own bare session_start() once made a logged-in owner invisible to it.
// On a host with session.use_strict_mode an unknown id makes PHP mint a new
// session and send a cookie, and without these params that cookie would leave
// this PUBLIC page carrying PHP's defaults.
if (session_status() === PHP_SESSION_NONE) {
    require_once 'core/session-store.php';
    snap_use_private_session_store();
    session_start();
}

require_once 'core/csrf.php'; // SECAUDIT 048

$settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
$site_name = $settings['site_name'] ?? 'SNAPSMACK';
$site_url  = rtrim($settings['site_url'] ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')), '/') . '/';

$token   = trim($_GET['token'] ?? '');
$step    = $token ? 'reset' : 'request';
$msg     = '';
$err     = '';
$success = false;

// ─── STEP 2: Validate token + set new password ───────────────────────────────
if ($step === 'reset' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $token     = trim($_POST['token'] ?? '');
    $new_pass  = $_POST['password']  ?? '';
    $confirm   = $_POST['confirm']   ?? '';

    if (empty($new_pass) || strlen($new_pass) < 8) {
        $err = 'Password must be at least 8 characters.';
    } elseif ($new_pass !== $confirm) {
        $err = 'Passwords do not match.';
    } else {
        $user = snapsmack_validate_reset_token($pdo, $token);
        if (!$user) {
            $err = 'This reset link has expired or already been used. Please request a new one.';
            $step = 'request';
        } else {
            $hash = password_hash($new_pass, PASSWORD_BCRYPT, ['cost' => 12]);
            $pdo->prepare("UPDATE snap_users SET password_hash = ?, force_password_change = 0 WHERE id = ?")
                ->execute([$hash, $user['id']]);
            snapsmack_consume_reset_token($pdo, $token);
            $success = true;
            $msg     = 'Password updated. You can now log in.';
        }
    }
}

// ─── STEP 1: Request reset link ──────────────────────────────────────────────
if ($step === 'request' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify(); // SECAUDIT 048 — reset request must carry the session CSRF token
    // Rate limit: max 5 admin reset requests per IP per hour.
    $rl_ip     = snap_trusted_client_ip($pdo);
    $rl_action = 'admin_password_reset';
    $rl_window = date('Y-m-d H:i:00', floor(time() / 3600) * 3600);
    try {
        $pdo->prepare("
            INSERT INTO snap_rate_limits (ip, action, count, window_start)
            VALUES (?, ?, 1, ?)
            ON DUPLICATE KEY UPDATE count = count + 1
        ")->execute([$rl_ip, $rl_action, $rl_window]);
        $rl_stmt = $pdo->prepare("SELECT count FROM snap_rate_limits WHERE ip = ? AND action = ? AND window_start = ? LIMIT 1");
        $rl_stmt->execute([$rl_ip, $rl_action, $rl_window]);
        $rl_count = (int)$rl_stmt->fetchColumn();
    } catch (Exception $e) {
        $rl_count = 0; // If rate limit table is unavailable, allow through
    }

    if ($rl_count > 5) {
        $err = 'Too many reset requests. Please wait an hour before trying again.';
    } else {
        $email = strtolower(trim($_POST['email'] ?? ''));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $err = 'Please enter a valid email address.';
        } else {
            // Always show the same message whether the email exists or not
            // (prevents user enumeration), and whether the SS-1105 cap held
            // the mail back.
            $msg = 'If that email address is registered, a reset link has been sent. Check your inbox and spam folder.';

            // Look up username for personalised email
            $u = $pdo->prepare("SELECT username FROM snap_users WHERE LOWER(email) = ?");
            $u->execute([$email]);
            $username = $u->fetchColumn();

            // SS-1105 (Sean, 28 Dec 2026): at most 3 reset or verification
            // emails per address per hour. Counted only for a registered
            // address, before a token is made; a failed limiter allows it.
            if ($username !== false && snap_mail_address_allowed($pdo, $email)) {
                $reset_token = snapsmack_generate_reset_token($pdo, $email);
                if ($reset_token) {
                    snapsmack_send_reset_email($email, $username ?: 'User', $reset_token, $site_name, $site_url);
                }
            }
        }
    }
}

// Re-validate token for GET display of step 2
if ($step === 'reset' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $user = snapsmack_validate_reset_token($pdo, $token);
    if (!$user) {
        $err  = 'This reset link has expired or already been used.';
        $step = 'request';
        $token = '';
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($site_name); ?> — Password Reset</title>
<style>
*, *::before, *::after { box-sizing: border-box; }
body   { margin: 0; background: #111; color: #ccc; font-family: 'Segoe UI', system-ui, sans-serif;
         display: flex; align-items: center; justify-content: center; min-height: 100vh; }
.card  { width: 100%; max-width: 400px; padding: 40px 36px; background: #1a1a1a;
         border: 1px solid #2e2e2e; }
h1    { margin: 0 0 6px; font-size: 0.75rem; letter-spacing: 2px; text-transform: uppercase;
        color: #fff; }
.sub  { font-size: 0.8rem; color: #666; margin: 0 0 28px; }
label { display: block; font-size: 0.7rem; letter-spacing: 1px; text-transform: uppercase;
        color: #888; margin-bottom: 6px; }
input { width: 100%; padding: 10px 14px; background: #111; border: 1px solid #333;
        color: #eee; font-size: 0.9rem; margin-bottom: 16px; }
input:focus { outline: none; border-color: #666; }
button { width: 100%; padding: 12px; background: #333; color: #fff; border: none;
         font-size: 0.72rem; letter-spacing: 1.5px; text-transform: uppercase; cursor: pointer; }
button:hover { background: #444; }
.msg  { padding: 12px 14px; font-size: 0.82rem; margin-bottom: 20px; }
.ok   { background: #1a3a1a; border: 1px solid #2d6a2d; color: #8fca8f; }
.err  { background: #3a1a1a; border: 1px solid #6a2d2d; color: #ca8f8f; }
.back { display: block; margin-top: 20px; font-size: 0.75rem; color: #555;
        text-decoration: none; text-align: center; }
.back:hover { color: #aaa; }
</style>
</head>
<body>
<div class="card">
    <h1><?php echo htmlspecialchars($site_name); ?></h1>
    <p class="sub"><?php echo $step === 'reset' ? 'Set a new password' : 'Reset your password'; ?></p>

    <?php if ($msg): ?>
        <div class="msg ok"><?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>
    <?php if ($err): ?>
        <div class="msg err"><?php echo htmlspecialchars($err); ?></div>
    <?php endif; ?>

    <?php if ($success): ?>
        <a href="<?php echo $login_href; ?>" class="back"><?php echo $login_label; ?></a>

    <?php elseif ($step === 'reset'): ?>
        <form method="POST">
            <input type="hidden" name="token" value="<?php echo htmlspecialchars($token); ?>">
            <label>New Password</label>
            <input type="password" name="password" minlength="8" required autofocus>
            <label>Confirm Password</label>
            <input type="password" name="confirm" minlength="8" required>
            <button type="submit">Set New Password</button>
        </form>
        <a href="<?php echo $login_href; ?>" class="back"><?php echo $login_label; ?></a>

    <?php else: ?>
        <form method="POST">
            <?php csrf_field(); // SECAUDIT 048 ?>
            <label>Email Address</label>
            <input type="email" name="email" required autofocus
                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>">
            <button type="submit">Send Reset Link</button>
        </form>
        <a href="<?php echo $login_href; ?>" class="back"><?php echo $login_label; ?></a>
    <?php endif; ?>
</div>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
