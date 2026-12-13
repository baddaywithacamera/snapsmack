<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

require_once __DIR__ . '/sc-auth.php';
require_once __DIR__ . '/sc-login-guard.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
$sc_page_title = 'Account Security';
$db = sc_db();
$admin = (int)$_SESSION['sc_admin_id'];
$csrf = $_SESSION['sc_account_security_csrf'] ??= bin2hex(random_bytes(32));
$pending = $_SESSION['sc_totp_setup'] ?? null;
if ($pending && ((int)$pending['admin'] !== $admin || (int)$pending['expires'] < time())) {
    unset($_SESSION['sc_totp_setup']);
    $pending = null;
}
$enrolled = sc_totp_is_enrolled($db, $admin);
$message = '';
$recovery = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
        http_response_code(403);
        exit('Invalid request.');
    }
    $ip = sc_login_ip();
    if (sc_login_is_locked($db, $ip)) {
        $message = 'Too many failed attempts. Try again after the sign-in lock expires.';
    } elseif (!$enrolled) {
        $getPassword = $db->prepare('SELECT password_hash FROM sc_admin_users WHERE id = ?');
        $getPassword->execute([$admin]);
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if (!password_verify($password, (string)$getPassword->fetchColumn())) {
            sc_login_record_failure($db, $ip);
            $message = 'Password did not match.';
        } elseif (isset($_POST['start_setup'])) {
            $pending = ['admin' => $admin, 'secret' => totp_generate_secret(), 'expires' => time() + 900];
            $_SESSION['sc_totp_setup'] = $pending;
        } elseif (isset($_POST['confirm_setup']) && $pending) {
            $code = is_string($_POST['totp_code'] ?? null) ? $_POST['totp_code'] : '';
            $recovery = sc_totp_enroll($db, $admin, $pending['secret'], $code);
            if ($recovery === null) {
                sc_login_record_failure($db, $ip);
                $message = 'The authenticator code did not match. Confirm the setup key and try again.';
            } else {
                sc_login_clear($db, $ip);
                session_regenerate_id(true);
                unset($_SESSION['sc_totp_setup']);
                $_SESSION['sc_admin_factor_verified'] = true;
                $pending = null;
                $enrolled = true;
            }
        }
    }
}

require __DIR__ . '/sc-layout-top.php';
?>
<div class="sc-page-header"><span class="sc-page-title">Account security</span></div>
<div class="sc-box">
  <div class="sc-box-header"><span class="sc-box-title">Authenticator</span></div>
  <div class="sc-box-body">
    <?php if ($message !== ''): ?>
      <p class="sc-alert sc-alert--error" role="alert"><?php echo htmlspecialchars($message); ?></p>
    <?php endif; ?>
    <?php if ($recovery !== null): ?>
      <p>Save these one-time recovery codes now. They will only be shown here once. Keep this session open while you verify a second sign-in.</p>
      <ul>
        <?php foreach ($recovery as $code): ?>
          <li><code><?php echo htmlspecialchars($code); ?></code></li>
        <?php endforeach; ?>
      </ul>
    <?php elseif ($enrolled): ?>
      <p>Authenticator sign-in is enabled. A recovery code and your password can open Central if your authenticator is unavailable.</p>
    <?php else: ?>
      <?php if ($pending): ?>
        <p>Add a time-based account named Smack Central to your authenticator. Enter this setup key.</p>
        <p><code><?php echo htmlspecialchars($pending['secret']); ?></code></p>
      <?php else: ?>
        <p>Your sign-in stays available while you set up your authenticator. Central enables it after you confirm a working code.</p>
      <?php endif; ?>
      <form method="post">
        <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($csrf); ?>">
        <label for="setup-password">Password</label>
        <input id="setup-password" type="password" name="password" autocomplete="current-password" required>
        <?php if ($pending): ?>
          <label for="setup-code">Authenticator code</label>
          <input id="setup-code" name="totp_code" inputmode="numeric" autocomplete="one-time-code" required>
          <button type="submit" name="confirm_setup" value="1" class="sc-btn">Confirm authenticator</button>
        <?php else: ?>
          <button type="submit" name="start_setup" value="1" class="sc-btn">Set up authenticator</button>
        <?php endif; ?>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/sc-layout-bottom.php'; ?>
<?php // ===== SNAPSMACK EOF =====
