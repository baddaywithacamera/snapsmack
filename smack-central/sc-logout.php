<?php
/**
 * SMACK CENTRAL - Sign out.
 *
 * Opens the session exactly as sc-auth.php and sc-login.php do (their own
 * save path, name and cookie), so the session that is ended is the one that
 * is signed in, then removes its cookie.
 */
require_once __DIR__ . '/sc-config.php';
if (session_status() === PHP_SESSION_NONE) {
    $_sc_sess_dir = __DIR__ . '/.sc-sessions';
    if (!is_dir($_sc_sess_dir)) {
        @mkdir($_sc_sess_dir, 0700, true);
    }
    session_save_path($_sc_sess_dir);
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
$_SESSION = [];
session_destroy();
setcookie(SC_SESSION_NAME, '', [
    'expires'  => time() - 3600,
    'path'     => '/',
    'secure'   => true,
    'httponly' => true,
    'samesite' => 'Lax',
]);
header('Location: sc-login.php');
exit;
// EOF
