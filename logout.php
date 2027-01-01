<?php
/**
 * SNAPSMACK - Logout and session destruction
 *
 * Clears administrative session data and destroys session cookies.
 * Redirects user to login screen.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// SECAUDIT 047: ignore forged cross-site background logout requests (e.g. an
// <img src="logout.php"> on an attacker's page). Genuine logout is a same-origin
// click or a real navigation; only a cross-site no-cors fetch is dropped.
// Browsers that don't send Sec-Fetch-* are unaffected.
$_sfs = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
$_sfm = $_SERVER['HTTP_SEC_FETCH_MODE'] ?? '';
if ($_sfs === 'cross-site' && $_sfm !== '' && $_sfm !== 'navigate') {
    header("Location: ./");
    exit;
}

// --- SESSION INITIALIZATION ---
// Start session to access and destroy it. It has to be this site's own store and
// cookie path, or there is nothing here to destroy.
require_once __DIR__ . '/core/session-store.php';
snap_use_private_session_store();
session_start();

// --- SESSION CLEANUP ---
// Wipe all session variables from the superglobal
$_SESSION = array();

// --- COOKIE INVALIDATION ---
// If session uses cookies, expire the session cookie manually for clean exit
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}

// --- SESSION DESTRUCTION ---
// Destroy the session on the server
session_destroy();

// --- REDIRECT ---
// SS-1876: anyone can request this page, session or not, so it must never
// lead to the private login address. Before an address is chosen the login
// is the shared /snap-in, as before; once one is chosen, the home page.
// (It used to send everyone to smack-admin.php, whose login gate then
// redirected to the private address.)
$logout_to = './';
try {
    if (!is_file(__DIR__ . '/core/db.php')) throw new RuntimeException('not installed');
    require_once __DIR__ . '/core/db.php';
    require_once __DIR__ . '/core/login-address.php';
    if (isset($pdo) && $pdo instanceof PDO) {
        $logout_to = snapsmack_login_public_href(snapsmack_login_settings($pdo));
    }
} catch (Throwable $e) {
    // No database answer: the home page is always a safe place to land.
}
header("Location: " . $logout_to);
exit;
// ===== SNAPSMACK EOF =====
