<?php
/**
 * SNAPSMACK - First-Run Installer
 *
 * Single-file setup wizard for fresh SnapSmack deployments. Checks the server
 * environment, creates the database schema, sets up the first admin user, and
 * generates configuration files. Self-deletes on completion.
 *
 * This file has no external dependencies — all CSS is inline.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// A configured site never runs this one-shot entry point, even when its
// database is unavailable. Refuse before includes, sessions or state writers.
// URL decoding is the web server's job; every path resolving here gets this gate.
if (file_exists(__DIR__ . '/core/db.php')) {
    http_response_code(404);
    exit;
}

// --- PHP VERSION GATE ---
// Step 1 shows an environment check and hides the Continue button when PHP is
// too old. That is the UI only: $step comes from the request, so a POST of
// step=1b walks straight past it. Refuse here instead, before any step runs,
// so there is one answer and no way around it.
//
// Known limit, and it is worth knowing rather than discovering: this file uses
// PHP 8 syntax (str_starts_with, among others), so on PHP 7 it fails to compile
// and the owner sees a blank page instead of this message. setup.php -- the
// normal path -- is deliberately kept PHP 7-parseable and refuses properly
// there. This gate is for 8.0 through 8.2, which parse fine and are the
// versions a host is actually likely to be running.
define('INSTALL_PHP_MINIMUM', '8.3.0');
if (version_compare(PHP_VERSION, INSTALL_PHP_MINIMUM, '<')) {
    http_response_code(500);
    die('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>SNAPSMACK</title>'
      . '<style>body{background:#0e0e0e;color:#d0d0d0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;'
      . 'font-size:15px;line-height:1.6;margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
      . 'padding:40px 20px}.wrap{width:100%;max-width:560px}h1{font-size:1.4rem;color:#a0ff90;letter-spacing:2px;'
      . 'text-transform:uppercase;margin:0 0 4px}h1 span{color:#555;font-weight:300}.sub{color:#555;font-size:.8rem;'
      . 'letter-spacing:1px;margin:0 0 32px}p{color:#999;margin:0 0 20px}strong{color:#d0d0d0}</style>'
      . '</head><body><div class="wrap">'
      . '<h1>SNAPSMACK <span>INSTALLER</span></h1><p class="sub">Cannot install on this server</p>'
      . '<p>SNAPSMACK needs <strong>PHP ' . INSTALL_PHP_MINIMUM . '</strong> or newer. '
      . 'This server is running <strong>PHP ' . PHP_VERSION . '</strong>.</p>'
      . '<p>Nothing has been installed and no database has been touched. Ask your host to move '
      . 'this site to a newer PHP version, then open this page again. Most hosts have a PHP '
      . 'version switch in their control panel.</p>'
      . '</div></body></html>');
}

// --- CONFIGURATION ---
// The version is READ from core/constants.php. There is deliberately no
// fallback any more.
//
// SS-1078. This carried a hardcoded 0.7.191 -- a February 2026 number -- as a
// "safety net" with a comment saying it should never be needed. That was an
// assumption about the package enforced nowhere: the codebase gate below
// checked core/parser.php and not this file, so an incomplete extraction
// passed, kept the fallback, and the installer then GENERATED a new
// core/constants.php declaring the site to be 0.7.191 on top of whatever code
// was actually on disk.
//
// The worst of what followed was not the wrong number on screen. An update is
// offered whenever the remote version is greater than the installed one, and
// 0.7.670 is greater than 0.7.191 -- so a site running current code would be
// told the old stable build was NEWER and would take it. The updater's one
// protection, never going backwards, defeated by a version string that lies.
//
// Raising the number would have hidden the symptom and kept the fault: the
// installer would still be guessing its own version. It cannot know what it is
// installing without this file, so if the file is not there it stops. The gate
// below now names it.
$installer_version       = '';
$installer_version_label = '';
if (file_exists(__DIR__ . '/core/constants.php') && !defined('SNAPSMACK_VERSION_SHORT')) {
    require_once __DIR__ . '/core/constants.php';
}
if (defined('SNAPSMACK_VERSION_SHORT')) {
    $installer_version       = SNAPSMACK_VERSION_SHORT;
    $installer_version_label = SNAPSMACK_VERSION;
}

// The Release Packager injects this marker only into the separately signed
// FEDISTRUCTURE artifact. Normal setup.php installs never see service profiles.
if (is_file(__DIR__ . '/core/fedistructure-package.php')) {
    require_once __DIR__ . '/core/fedistructure-package.php';
}
$installer_is_fedistructure = defined('SNAPSMACK_DISTRIBUTION')
                           && SNAPSMACK_DISTRIBUTION === 'fedistructure';

// --- WHICH SITE MODES THE INSTALLER MAY OFFER (SS-1197) ---
// ONE list. It draws the cards AND it validates the POST, because two copies of
// "which modes are ready" is how SMACKTHEMUP came to be offered on the install
// screen before it had been tested: the card existed, the accepted-values array
// listed it separately, and nothing tied them together.
//
// SMACKTHEMUP is deliberately absent. It is a real mode -- core recognises it,
// it has a label and a default skin -- but a new owner must not be able to
// choose it during installation until it has been tested, because the mode
// decides the whole shape of their site and is not a casual thing to undo.
function install_selectable_site_modes(): array {
    return ['photoblog', 'carousel', 'smacktalk'];
}

function install_mode_is_selectable(string $mode): bool {
    return in_array($mode, install_selectable_site_modes(), true);
}

/**
 * The mode that may actually be written to the database.
 *
 * Re-checked here and not only at the POST, because a session can outlive the
 * list: a stale 'smackthemup' left in $_SESSION by an earlier build, or by a
 * half-finished install, would otherwise be carried into persisted site_mode
 * without ever passing the gate again.
 *
 * 'fedistructure' is allowed through and is NOT in the selectable list on
 * purpose. The installer sets it from the package it was shipped in, never from
 * a card, so it is not something a visitor can post.
 */
function install_persistable_site_mode(string $mode): string {
    if ($mode === 'fedistructure') {
        return $mode;
    }
    return install_mode_is_selectable($mode) ? $mode : 'photoblog';
}

// --- INSTALLER SKIN FETCH HELPERS ---
// Used by the Step 5 skin fetch block. Standalone so there's no dependency on
// core/skin-registry.php (which has smackback ties not safe at install time).
if (!function_exists('_install_rmdir')) {
    function _install_rmdir(string $dir): void {
        if (!is_dir($dir)) return;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) { $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath()); }
        rmdir($dir);
    }
    function _install_copy_dir(string $src, string $dst): void {
        if (!is_dir($dst)) mkdir($dst, 0755, true);
        foreach (array_diff(scandir($src), ['.', '..']) as $item) {
            $s = $src . '/' . $item; $d = $dst . '/' . $item;
            is_dir($s) ? _install_copy_dir($s, $d) : copy($s, $d);
        }
    }
}

// --- HTTPS DETECTION ---
// Defined here rather than relying on core/constants.php, which does not exist
// on a fresh install. Must be available before the form renders on step 5.
if (!function_exists('snap_is_https')) {
    function snap_is_https(): bool {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') return true;
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') return true;
        if (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') return true;
        return false;
    }
}

// --- SESSION INIT ---
session_start();

// Some reverse-proxy/PHP combinations fail to return the installer session
// cookie on the next POST. Keep installer state server-side so a successful
// schema step cannot strand the following admin-user step. The file is
// executable PHP (not web-readable JSON/INI), owner-only, expires quickly,
// and is deleted when installation completes.
$installer_state_path = __DIR__ . '/core/.snapsmack-installer-state.php';
if (is_file($installer_state_path)) {
    if ((int)@filemtime($installer_state_path) < time() - 21600) {
        @unlink($installer_state_path);
    } else {
        $installer_db_state = @include $installer_state_path;
        if (is_array($installer_db_state)) {
            foreach ($installer_db_state as $installer_db_key => $installer_db_value) {
                if (!array_key_exists($installer_db_key, $_SESSION)) {
                    $_SESSION[$installer_db_key] = $installer_db_value;
                }
            }
        }
        unset($installer_db_state, $installer_db_key, $installer_db_value);
    }
}
register_shutdown_function(static function () use ($installer_state_path): void {
    // Successful completion self-deletes install.php and explicitly removes the
    // state file; do not recreate it during shutdown in that case.
    if (!is_file(__FILE__)) return;
    $installer_state_php = "<?php\n// Temporary installer state. Deleted automatically on completion.\nreturn "
        . var_export($_SESSION, true)
        . ";\n";
    if (@file_put_contents($installer_state_path, $installer_state_php, LOCK_EX) !== false) {
        @chmod($installer_state_path, 0600);
    }
});

// --- CODEBASE CHECK ---
// The installer configures an existing codebase — it doesn't deploy one.
// If key files are missing, redirect to setup.php (the bootstrap deployer).
// SS-1078: core/constants.php is checked HERE, beside core/parser.php, because
// it is the file the installer reads its own version from. A tree without it
// is an incomplete extraction, and the installer must say so rather than
// invent a version and write it to disk.
if (!file_exists(__DIR__ . '/core/parser.php') || !is_dir(__DIR__ . '/core')
    || !file_exists(__DIR__ . '/core/constants.php') || $installer_version === '') {
    // A tree WITH core/ but missing constants.php is not a missing codebase,
    // it is a broken one. Sending it to the bootstrap deployer would be wrong
    // twice over: the deployer refuses outright when core/ exists, so the
    // operator would bounce between two files, neither of which explains it.
    if (is_dir(__DIR__ . '/core')
        && (!file_exists(__DIR__ . '/core/constants.php') || $installer_version === '')) {
        die('<!DOCTYPE html><html><head><meta charset="utf-8"><title>SNAPSMACK</title></head>'
          . '<body style="background:#111;color:#eee;font-family:monospace;padding:60px;text-align:center;">'
          . '<h1>INCOMPLETE EXTRACTION</h1>'
          . '<p><code>core/constants.php</code> is missing or unreadable, so this installer '
          . 'cannot tell which version of SNAPSMACK it is installing.</p>'
          . '<p>Nothing has been installed and nothing has been written. '
          . 'Delete this directory, extract the release package again, and open '
          . '<code>install.php</code>.</p>'
          . '<p style="color:#888">The installer will not guess a version: a wrong one '
          . 'would be published to the fediverse and to your hub, and would make the '
          . 'updater offer an older build as an upgrade.</p>'
          . '</body></html>');
    }
    if (file_exists(__DIR__ . '/setup.php')) {
        header('Location: setup.php');
        exit;
    }
    die('<!DOCTYPE html><html><head><meta charset="utf-8"><title>SNAPSMACK</title></head><body style="background:#111;color:#eee;font-family:monospace;padding:60px;text-align:center;"><h1>CODEBASE NOT FOUND</h1><p>The SNAPSMACK application files are missing. Upload <code>setup.php</code> to this directory and open it in a browser — it will fetch and verify the latest signed release package from snapsmack.ca and hand off to this installer automatically.</p></body></html>');
}

// --- RECOVERY MODE DETECTION ---
// Allow recovery mode to bypass the safety lock when ?mode=recovery is set.
$recovery_mode = ($_GET['mode'] ?? $_POST['mode'] ?? '') === 'recovery';
$has_existing_db = false;

// --- SAFETY LOCK ---
// If SnapSmack is already installed, refuse to run (unless recovery mode or patch action).
$patch_action = ($_GET['action'] ?? '') === 'patch_schema';

if (file_exists(__DIR__ . '/core/db.php')) {
    try {
        require_once __DIR__ . '/core/db.php';
        $check = $pdo->query("SELECT COUNT(*) FROM snap_settings")->fetchColumn();
        if ($check > 0) {
            $has_existing_db = true;

            // ===== SECAUDIT 2026-08-15: INSTALLER KILL-SWITCH =====
            // install.php was reachable unauthenticated, and ?mode=recovery /
            // ?action=patch_schema bypassed this "already installed" lock — handing
            // ANY anonymous visitor the recovery/file-restore console and unauth
            // database DDL. Once a site is installed, the installer now refuses
            // EVERYTHING. Real recovery is admin-only via smack-disaster.php (which
            // requires a logged-in admin). Both bypass guards below are forced off
            // so these back doors can never open again on an installed site.
            // --- SCHEMA PATCH ACTION (DISABLED on installed sites) ---
            if (false) { // patch_schema via installer permanently disabled — see kill-switch above
                $patch_results = [];
                $patch_errors  = [];

                $patches = [
                    // snap_users — recovery + 2FA columns
                    "ALTER TABLE `snap_users`
                        ADD COLUMN IF NOT EXISTS `recovery_code_hash`    VARCHAR(255) DEFAULT NULL      AFTER `preferred_skin`,
                        ADD COLUMN IF NOT EXISTS `force_password_change` TINYINT(1)   NOT NULL DEFAULT 0 AFTER `recovery_code_hash`,
                        ADD COLUMN IF NOT EXISTS `totp_secret`           VARCHAR(32)  DEFAULT NULL      AFTER `force_password_change`,
                        ADD COLUMN IF NOT EXISTS `totp_enabled`          TINYINT(1)   NOT NULL DEFAULT 0 AFTER `totp_secret`,
                        ADD COLUMN IF NOT EXISTS `totp_recovery_json`    TEXT         DEFAULT NULL      AFTER `totp_enabled`",
                ];
                $patch_labels = [
                    'snap_users — recovery_code_hash, force_password_change, totp_secret, totp_enabled, totp_recovery_json',
                ];

                foreach ($patches as $i => $sql) {
                    try {
                        $pdo->exec($sql);
                        $patch_results[] = $patch_labels[$i];
                    } catch (PDOException $e) {
                        $patch_errors[] = $patch_labels[$i] . ' — ' . $e->getMessage();
                    }
                }

                $all_ok = empty($patch_errors);
                echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>SNAPSMACK Schema Patch</title>'
                   . '<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#0e0e0e;color:#d0d0d0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;font-size:15px;line-height:1.6;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:40px 20px}.wrap{width:100%;max-width:580px}h1{font-size:1.4rem;color:#a0ff90;letter-spacing:2px;text-transform:uppercase;margin-bottom:4px}h1 span{color:#555;font-weight:300}.sub{color:#555;font-size:.8rem;letter-spacing:1px;margin-bottom:32px}h2{font-size:1rem;color:#eee;margin-bottom:14px;padding-bottom:8px;border-bottom:1px solid #2a2a2a}ul{list-style:none;margin:0 0 20px}ul li{padding:8px 0;border-bottom:1px solid #1a1a1a;font-size:.88rem}.ok{color:#a0ff90}.err{color:#ff6b6b}.tag{display:inline-block;font-size:.7rem;text-transform:uppercase;letter-spacing:1px;padding:2px 6px;border-radius:2px;margin-right:8px}.tag-ok{background:#0d2b0d;color:#a0ff90}.tag-err{background:#2a0a0a;color:#ff6b6b}.box{padding:14px 18px;margin-bottom:20px;border-radius:3px;font-size:.88rem}.box-ok{background:#0d2b0d;border:1px solid #a0ff90;color:#a0ff90}.box-err{background:#2a0a0a;border:1px solid #ff6b6b;color:#ff9999}.btn{display:inline-block;padding:10px 24px;background:#a0ff90;color:#0e0e0e;border:none;font-size:.88rem;font-weight:700;text-transform:uppercase;letter-spacing:1px;cursor:pointer;border-radius:3px;text-decoration:none;margin-top:8px}.btn:hover{background:#c0ffb0}</style>'
                   . '</head><body><div class="wrap">'
                   . '<h1>SNAPSMACK <span>SCHEMA PATCH</span></h1><p class="sub">install.php — schema repair</p>';

                if (!empty($patch_results)) {
                    echo '<h2>Applied</h2><ul>';
                    foreach ($patch_results as $r) {
                        echo '<li class="ok"><span class="tag tag-ok">PATCHED</span>' . htmlspecialchars($r) . '</li>';
                    }
                    echo '</ul>';
                }
                if (!empty($patch_errors)) {
                    echo '<h2>Errors</h2><ul>';
                    foreach ($patch_errors as $e) {
                        echo '<li class="err"><span class="tag tag-err">ERROR</span>' . htmlspecialchars($e) . '</li>';
                    }
                    echo '</ul>';
                }

                if ($all_ok) {
                    echo '<div class="box box-ok">Schema is up to date. You can now delete install.php.</div>';
                } else {
                    echo '<div class="box box-err">Some patches failed. Check errors above.</div>';
                }

                echo '<a class="btn" href="smack-admin.php">Go to Admin</a>';
                echo '</div></body></html>';
                exit;
            }

            if (true) { // installed = always locked; recovery_mode bypass removed (kill-switch above)
                die('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>SNAPSMACK</title>'
                  . '<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#0e0e0e;color:#d0d0d0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;font-size:15px;line-height:1.6;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:40px 20px}.wrap{width:100%;max-width:560px}h1{font-size:1.4rem;color:#a0ff90;letter-spacing:2px;text-transform:uppercase;margin-bottom:4px}h1 span{color:#555;font-weight:300}.sub{color:#555;font-size:.8rem;letter-spacing:1px;margin-bottom:32px}p{color:#999;margin-bottom:20px}a{color:#a0ff90}.btn{display:inline-block;padding:10px 24px;background:#1a1a1a;color:#a0ff90;border:1px solid #333;font-size:.88rem;font-weight:600;text-transform:uppercase;letter-spacing:1px;cursor:pointer;border-radius:3px;text-decoration:none;margin-right:12px;margin-bottom:10px}.btn:hover{border-color:#a0ff90}</style>'
                  . '</head><body><div class="wrap">'
                  . '<h1>SNAPSMACK <span>INSTALLER</span></h1><p class="sub">Locked — already installed</p>'
                  . '<p>SNAPSMACK is already running on this server. This installer is locked and will not run recovery or schema patches.</p>'
                  . '<p>To recover a broken site, log in and use the <strong>Backup &amp; Recovery</strong> page in the admin (Boring Ass Stuff &rarr; Backup &amp; Recovery).</p>'
                  . '<p><a href="smack-backup.php" class="btn">Go to Backup &amp; Recovery</a></p>'
                  . '<p style="font-size:.8rem;color:#555">For security, install.php no longer opens recovery or runs database changes once a site is set up. You can safely delete install.php and setup.php.</p>'
                  . '</div></body></html>');
            }
        }
    } catch (Exception $e) {
        // db.php exists but connection fails or table missing — safe to continue
    }
}

// --- RATE LIMITING ---
// Track failed DB connection attempts to prevent brute-forcing credentials.
if (!isset($_SESSION['db_attempts'])) $_SESSION['db_attempts'] = 0;
if (!isset($_SESSION['db_lockout_until'])) $_SESSION['db_lockout_until'] = 0;

// --- STEP TRACKING ---
// The installer progresses linearly. Each step validates before advancing.
// Recovery steps use string prefixes (r2, r3, r4) so we cannot blindly cast to int.
$raw_step = $_POST['step'] ?? 0;
// '1b' = edition chooser (between env check and DB config)
// 'r*' = recovery mode steps
$step = (is_string($raw_step) && (str_starts_with($raw_step, 'r') || in_array($raw_step, ['1b', 'greymatter', '4b', 'secopt'], true)))
    ? $raw_step
    : (int)$raw_step;
$errors = [];
$success = [];


// --- STEP PROCESSORS ---

if ($step === 'greymatter' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($recovery_mode || $installer_is_fedistructure || ($_SESSION['site_mode'] ?? '') !== 'smacktalk') {
        $step = $recovery_mode ? 'r2' : '1b';
    } else {
        $_SESSION['greymatter_mode'] = ($_POST['greymatter_mode'] ?? '0') === '1' ? '1' : '0';
        $step = 2;
    }
}

// =====================================================================
// STEP 2 HANDLER: Edition selection and database connection test
// =====================================================================
if ($step === 2 && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($errors)) {

    // Both forms post step 2. Only the database form sends credential fields,
    // including when the user leaves them empty.
    $db_submitted = array_key_exists('db_name', $_POST) || array_key_exists('db_user', $_POST);
    if ($db_submitted && time() < $_SESSION['db_lockout_until']) {
        $wait = $_SESSION['db_lockout_until'] - time();
        $errors[] = "Too many failed attempts. Please wait {$wait} seconds.";
        $step = 2;
    } else {
        // Capture the immutable product/profile choice from the edition screen.
        // The edition ('1b') form stores it in the session; later step-2 posts
        // (the DB-credentials form) do NOT resubmit distribution_profile, so read
        // POST first and fall back to the already-chosen session value — without
        // this, submitting DB creds re-demands a profile that was picked two
        // screens back and dead-ends the FEDISTRUCTURE install.
        if ($installer_is_fedistructure) {
            $profile = (string)($_POST['distribution_profile'] ?? $_SESSION['distribution_profile'] ?? '');
            if (!in_array($profile, ['photo-challenge', 'daily-photo', 'mirror-project', 'smackcast'], true)) {
                $errors[] = 'Choose a FEDISTRUCTURE service profile.';
                $step = 2;
            } else {
                $_SESSION['distribution'] = 'fedistructure';
                $_SESSION['distribution_profile'] = $profile;
                $_SESSION['node_role'] = $profile === 'smackcast' ? 'hub' : 'spoke';
                $_SESSION['site_mode'] = 'fedistructure';
            }
        } else {
        $posted_mode = $_POST['site_mode'] ?? '';
        if (install_mode_is_selectable($posted_mode)) {
            // Mode-vs-content safety: refuse to set a mode that mismatches the
            // database's dominant existing content (e.g. choosing GRAMOFSMACK on a
            // DB full of SmackTalk essays). A normal re-install is already blocked
            // above, so this only ever fires in recovery mode against a populated
            // DB. It never deletes — it stops the silent mis-render at the door.
            $mode_conflict = null;
            if ($has_existing_db && isset($pdo)) {
                require_once __DIR__ . '/core/mode-guard.php';
                $mode_conflict = snap_mode_conflict($pdo, $posted_mode);
            }
            if ($mode_conflict) {
                $errors[] = $mode_conflict['message'];
                $step = 2; // stay on this step; do not adopt the conflicting mode
            } else {
                $_SESSION['site_mode'] = $posted_mode;
                if (!$db_submitted && !$recovery_mode) {
                    unset($_SESSION['greymatter_mode']);
                    if ($posted_mode === 'smacktalk') $step = 'greymatter';
                }
            }
        } elseif (empty($_SESSION['site_mode'])) {
            $_SESSION['site_mode'] = 'photoblog'; // safe default
        }
        }
    }

    if ($db_submitted && empty($errors)) {
        $db_host   = trim($_POST['db_host'] ?? 'localhost');
        $db_name   = trim($_POST['db_name'] ?? '');
        $db_user   = trim($_POST['db_user'] ?? '');
        $db_pass   = $_POST['db_pass'] ?? '';
        $db_prefix = 'snap_'; // Fixed — not user-configurable.

        if (empty($db_name) || empty($db_user)) {
            $errors[] = 'Database name and username are required.';
            $step = 2;
        } else {
            try {
                $test_dsn = "mysql:host={$db_host};dbname={$db_name};charset=utf8mb4";
                $test_pdo = new PDO($test_dsn, $db_user, $db_pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                // Connection succeeded — store in session and advance
                $_SESSION['db_host']   = $db_host;
                $_SESSION['db_name']   = $db_name;
                $_SESSION['db_user']   = $db_user;
                $_SESSION['db_pass']   = $db_pass;
                $_SESSION['db_prefix'] = $db_prefix;
                $installer_state_php = "<?php\n// Temporary installer state. Deleted automatically on completion.\nreturn "
                    . var_export([
                        'db_host'   => $db_host,
                        'db_name'   => $db_name,
                        'db_user'   => $db_user,
                        'db_pass'   => $db_pass,
                        'db_prefix' => $db_prefix,
                    ], true)
                    . ";\n";
                if (@file_put_contents($installer_state_path, $installer_state_php, LOCK_EX) === false) {
                    throw new RuntimeException('Could not preserve installer database state. Check that core/ is writable.');
                }
                @chmod($installer_state_path, 0600);
                unset($installer_state_php);
                $_SESSION['db_attempts'] = 0;
                $step = 3;
            } catch (Throwable $e) {
                $_SESSION['db_attempts']++;
                if ($_SESSION['db_attempts'] >= 5) {
                    $_SESSION['db_lockout_until'] = time() + 60;
                    $_SESSION['db_attempts'] = 0;
                    $errors[] = 'Too many failed attempts. Locked out for 60 seconds.';
                } else {
                    $msg = $e->getMessage();
                    if (strpos($msg, 'Access denied') !== false) {
                        $errors[] = 'Access denied — check your username and password.';
                    } elseif (strpos($msg, 'Unknown database') !== false) {
                        $errors[] = "Database '{$db_name}' does not exist. Create it first in your hosting control panel.";
                    } elseif (strpos($msg, 'getaddrinfo') !== false || strpos($msg, 'No such host') !== false) {
                        $errors[] = "Cannot reach host '{$db_host}'. Check the hostname.";
                    } else {
                        $errors[] = 'Connection failed. Check your credentials and hostname, then try again.';
                    }
                }
                $step = 2;
            }
        }
    }
}

// =====================================================================
// STEP 3 HANDLER: Schema Creation
// =====================================================================
if ($step === 3 && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($errors)) {

    // Re-establish connection from session
    $prefix = $_SESSION['db_prefix'];
    try {
        $dsn = "mysql:host={$_SESSION['db_host']};dbname={$_SESSION['db_name']};charset=utf8mb4";
        $pdo = new PDO($dsn, $_SESSION['db_user'], $_SESSION['db_pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        $errors[] = 'Database connection lost. Go back and re-enter credentials.';
        $step = 2;
    }

    if (empty($errors)) {
        // ── SCHEMA CREATION ──────────────────────────────────────────────────────
        // Execute the canonical schema file rather than maintaining a duplicate
        // DDL list here. On prefix change, swap snap_ for the chosen prefix.
        // ─────────────────────────────────────────────────────────────────────────
        $created = [];
        $failed  = [];
        $canonical_path = __DIR__ . '/database/schema/snapsmack_canonical.sql';

        if (!file_exists($canonical_path)) {
            $errors[] = 'Canonical schema file missing: database/schema/snapsmack_canonical.sql. Re-download the release package.';
            $step = 3;
        } else {
            $raw = file_get_contents($canonical_path);

            // Strip /* ... */ block comments (safe — our schema has none inside literals).
            $raw = preg_replace('/\/\*.*?\*\//s', '', $raw);
            // Strip -- line comments that are NOT inside string literals.
            $raw = preg_replace('/--[^\n]*/', '', $raw);

            // Split on statement-terminating semicolons, ignoring semicolons inside
            // single-quoted string literals (e.g. COMMENT 'foo; bar'). A simple
            // explode(';') would break on any semicolon inside a COMMENT value.
            $statements = [];
            $buf        = '';
            $in_str     = false;
            $len        = strlen($raw);
            for ($i = 0; $i < $len; $i++) {
                $ch = $raw[$i];
                if ($ch === "'" && !$in_str) {
                    $in_str = true;
                    $buf .= $ch;
                } elseif ($ch === "'" && $in_str) {
                    // Handle escaped quote ''
                    if (isset($raw[$i + 1]) && $raw[$i + 1] === "'") {
                        $buf .= "''";
                        $i++;
                    } else {
                        $in_str = false;
                        $buf .= $ch;
                    }
                } elseif ($ch === ';' && !$in_str) {
                    $trimmed = trim($buf);
                    if ($trimmed !== '') {
                        $statements[] = $trimmed;
                    }
                    $buf = '';
                } else {
                    $buf .= $ch;
                }
            }
            $trimmed = trim($buf);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }

            foreach ($statements as $sql) {
                try {
                    $pdo->exec($sql);
                    if (preg_match('/CREATE\s+TABLE\s+(?:IF NOT EXISTS\s+)?`([^`]+)`/i', $sql, $m)) {
                        $created[] = $m[1];
                    }
                } catch (PDOException $e) {
                    $failed[] = preg_replace('/\s+/', ' ', substr($sql, 0, 80)) . '…: ' . $e->getMessage();
                }
            }
        }

        // Keep the old $tables symbol alive so the "tables created" UI still works.
        $tables = []; // (replaced by canonical SQL execution above — kept for template compat)

        // --- LEGACY BLOCK REMOVED ---
        // The CREATE TABLE definitions that used to live here are now maintained
        // exclusively in database/schema/snapsmack_canonical.sql.
        // Do not add table DDL here — update the canonical file instead.

        $ignored_tables = []; // (kept for future use)

        // LEGACY DDL — kept for syntax validity, never executed.
        // All CREATE TABLE definitions are now in database/schema/snapsmack_canonical.sql.
        // Do not add table DDL here.
        $_dead_tables = [
            "{$prefix}images" => "CREATE TABLE IF NOT EXISTS `{$prefix}images` (
                `id` int NOT NULL AUTO_INCREMENT,
                `img_title` varchar(255) NOT NULL,
                `img_slug` varchar(255) NOT NULL,
                `img_description` text,
                `img_film` varchar(100) DEFAULT NULL,
                `img_date` datetime NOT NULL,
                `img_file` varchar(255) NOT NULL,
                `img_exif` text,
                `img_download_url` varchar(500) DEFAULT NULL,
                `img_download_count` int unsigned NOT NULL DEFAULT '0',
                `img_width` int DEFAULT '0',
                `img_height` int DEFAULT '0',
                `img_status` enum('published','draft') DEFAULT 'published',
                `img_orientation` int DEFAULT '0',
                `allow_comments` tinyint(1) DEFAULT '1',
                `allow_download` tinyint(1) NOT NULL DEFAULT '1',
                `download_url` varchar(512) NOT NULL DEFAULT '',
                `img_thumb_square` varchar(255) DEFAULT NULL COMMENT 'Relative path to 400x400 square thumbnail (t_ prefix)',
                `img_thumb_aspect` varchar(255) DEFAULT NULL COMMENT 'Relative path to aspect-ratio thumbnail (a_ prefix)',
                `img_thumb_medium` varchar(255) DEFAULT NULL COMMENT 'Relative path to ~600px aspect-ratio thumbnail (m_ prefix, SS-1386)',
                `img_checksum` varchar(64) DEFAULT NULL COMMENT 'SHA-256 hash of main image file for recovery verification',
                `img_display_options` text DEFAULT NULL COMMENT 'JSON: per-image frame/mat/bevel overrides and extracted colour palette',
                `post_id` int DEFAULT NULL COMMENT 'FK to snap_posts — populated when image is wrapped in a post',
                `sort_order` int NOT NULL DEFAULT '0' COMMENT 'Manual display order. Lower = earlier in feed. 0 = unset (falls back to img_date DESC).',
                `img_source_file` varchar(255) DEFAULT NULL COMMENT 'Original filename from batch upload source, used by Fix Your Batch Up for recovery matching.',
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- CATEGORIES ---
            "{$prefix}categories" => "CREATE TABLE IF NOT EXISTS `{$prefix}categories` (
                `id` int NOT NULL AUTO_INCREMENT,
                `cat_name` varchar(100) NOT NULL,
                `cat_slug` varchar(100) NOT NULL,
                `cat_description` text,
                `cover_image_id` int DEFAULT NULL COMMENT 'Optional manual cover override — FK to snap_images',
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- ALBUMS ---
            "{$prefix}albums" => "CREATE TABLE IF NOT EXISTS `{$prefix}albums` (
                `id` int NOT NULL AUTO_INCREMENT,
                `album_name` varchar(255) NOT NULL,
                `album_description` text,
                `cover_image_id` int DEFAULT NULL COMMENT 'Optional manual cover override — FK to snap_images',
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- IMAGE-TO-CATEGORY MAP ---
            "{$prefix}image_cat_map" => "CREATE TABLE IF NOT EXISTS `{$prefix}image_cat_map` (
                `image_id` int NOT NULL,
                `cat_id` int NOT NULL,
                PRIMARY KEY (`image_id`, `cat_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- IMAGE-TO-ALBUM MAP ---
            "{$prefix}image_album_map" => "CREATE TABLE IF NOT EXISTS `{$prefix}image_album_map` (
                `image_id` int NOT NULL,
                `album_id` int NOT NULL,
                PRIMARY KEY (`image_id`, `album_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- STATIC PAGES ---
            "{$prefix}pages" => "CREATE TABLE IF NOT EXISTS `{$prefix}pages` (
                `id`           int          NOT NULL AUTO_INCREMENT,
                `slug`         varchar(100) NOT NULL,
                `title`        varchar(255) NOT NULL,
                `content`      longtext,
                `image_asset`  varchar(255) DEFAULT '',
                `image_size`   varchar(20)  NOT NULL DEFAULT 'full',
                `image_align`  varchar(20)  NOT NULL DEFAULT 'center',
                `image_shadow` tinyint(1)   NOT NULL DEFAULT 0,
                `is_active`    tinyint(1)   DEFAULT '1',
                `menu_order`   int          DEFAULT '0',
                `created_at`   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- SETTINGS (KEY-VALUE STORE) ---
            "{$prefix}settings" => "CREATE TABLE IF NOT EXISTS `{$prefix}settings` (
                `setting_key` varchar(100) NOT NULL,
                `setting_val` text,
                PRIMARY KEY (`setting_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- COMMENTS ---
            "{$prefix}comments" => "CREATE TABLE IF NOT EXISTS `{$prefix}comments` (
                `id` int NOT NULL AUTO_INCREMENT,
                `img_id` int NOT NULL,
                `comment_author` varchar(100) DEFAULT NULL,
                `comment_email` varchar(150) DEFAULT NULL,
                `comment_text` text,
                `comment_date` datetime DEFAULT CURRENT_TIMESTAMP,
                `comment_ip` varchar(45) DEFAULT NULL,
                `is_approved` tinyint(1) DEFAULT '0',
                PRIMARY KEY (`id`),
                KEY `img_id` (`img_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- USERS ---
            "{$prefix}users" => "CREATE TABLE IF NOT EXISTS `{$prefix}users` (
                `id`                    int          NOT NULL AUTO_INCREMENT,
                `username`              varchar(50)  NOT NULL,
                `password_hash`         varchar(255) NOT NULL,
                `user_role`             varchar(20)  NOT NULL DEFAULT 'editor',
                `email`                 varchar(100) DEFAULT NULL,
                `preferred_skin`        varchar(100) DEFAULT 'default-dark',
                `recovery_code_hash`    varchar(255) DEFAULT NULL,
                `force_password_change` tinyint(1)   NOT NULL DEFAULT 0,
                `totp_secret`           varchar(32)  DEFAULT NULL,
                `totp_enabled`          tinyint(1)   NOT NULL DEFAULT 0,
                `totp_recovery_json`    text         DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `username` (`username`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- BLOGROLL CATEGORIES ---
            "{$prefix}blogroll_cats" => "CREATE TABLE IF NOT EXISTS `{$prefix}blogroll_cats` (
                `id`       int         NOT NULL AUTO_INCREMENT,
                `cat_name` varchar(100) NOT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- BLOGROLL ---
            "{$prefix}blogroll" => "CREATE TABLE IF NOT EXISTS `{$prefix}blogroll` (
                `id` int NOT NULL AUTO_INCREMENT,
                `peer_name` varchar(255) NOT NULL,
                `peer_url` varchar(255) NOT NULL,
                `cat_id` int DEFAULT NULL,
                `peer_rss` varchar(255) DEFAULT NULL,
                `peer_desc` text,
                `sort_order` int NOT NULL DEFAULT '0',
                `rss_last_fetched` datetime DEFAULT NULL,
                `rss_last_updated` datetime DEFAULT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- MEDIA ASSETS ---
            "{$prefix}assets" => "CREATE TABLE IF NOT EXISTS `{$prefix}assets` (
                `id` int NOT NULL AUTO_INCREMENT,
                `asset_name` varchar(255) NOT NULL,
                `asset_path` varchar(500) NOT NULL,
                `asset_checksum` varchar(64) DEFAULT NULL COMMENT 'SHA-256 hash for recovery verification',
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- MIGRATION TRACKING ---
            "{$prefix}migrations" => "CREATE TABLE IF NOT EXISTS `{$prefix}migrations` (
                `id`         int unsigned NOT NULL AUTO_INCREMENT,
                `migration`  varchar(200) NOT NULL,
                `applied_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_migration` (`migration`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- RATE LIMITER (community prerequisite) ---
            "{$prefix}rate_limits" => "CREATE TABLE IF NOT EXISTS `{$prefix}rate_limits` (
                `id`           int unsigned NOT NULL AUTO_INCREMENT,
                `ip`           varchar(45)  NOT NULL,
                `action`       varchar(50)  NOT NULL,
                `count`        int unsigned NOT NULL DEFAULT 1,
                `window_start` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ip_action` (`ip`, `action`),
                KEY `idx_window` (`window_start`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- COMMUNITY USERS ---
            "{$prefix}community_users" => "CREATE TABLE IF NOT EXISTS `{$prefix}community_users` (
                `id`             int unsigned NOT NULL AUTO_INCREMENT,
                `username`       varchar(50)  NOT NULL,
                `display_name`   varchar(100) DEFAULT NULL,
                `email`          varchar(150) NOT NULL,
                `password_hash`  varchar(255) NOT NULL,
                `avatar_url`     varchar(500) DEFAULT NULL,
                `bio`            text         DEFAULT NULL,
                `status`         enum('active','unverified','suspended') NOT NULL DEFAULT 'unverified',
                `email_verified` tinyint(1)   NOT NULL DEFAULT 0,
                `last_seen_at`   datetime     DEFAULT NULL,
                `created_at`     datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_username` (`username`),
                UNIQUE KEY `uq_email`    (`email`),
                KEY `idx_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- COMMUNITY SESSIONS ---
            "{$prefix}community_sessions" => "CREATE TABLE IF NOT EXISTS `{$prefix}community_sessions` (
                `id`         int unsigned NOT NULL AUTO_INCREMENT,
                `user_id`    int unsigned NOT NULL,
                `token`      varchar(64)  NOT NULL,
                `expires_at` datetime     NOT NULL,
                `ip`         varchar(45)  DEFAULT NULL,
                `user_agent` varchar(500) DEFAULT NULL,
                `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_token`      (`token`),
                KEY `idx_user_id`    (`user_id`),
                KEY `idx_expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- COMMUNITY TOKENS (email verify / password reset) ---
            "{$prefix}community_tokens" => "CREATE TABLE IF NOT EXISTS `{$prefix}community_tokens` (
                `id`         int unsigned NOT NULL AUTO_INCREMENT,
                `user_id`    int unsigned NOT NULL,
                `token`      varchar(64)  NOT NULL,
                `type`       varchar(30)  NOT NULL,
                `expires_at` datetime     NOT NULL,
                `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_token`      (`token`),
                KEY `idx_user_type` (`user_id`, `type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- LIKES ---
            "{$prefix}likes" => "CREATE TABLE IF NOT EXISTS `{$prefix}likes` (
                `id`         int unsigned NOT NULL AUTO_INCREMENT,
                `post_id`    int unsigned NOT NULL,
                `user_id`    int unsigned NOT NULL,
                `created_at` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_post_user` (`post_id`, `user_id`),
                KEY `idx_post_id` (`post_id`),
                KEY `idx_user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- REACTIONS ---
            "{$prefix}reactions" => "CREATE TABLE IF NOT EXISTS `{$prefix}reactions` (
                `id`            int unsigned NOT NULL AUTO_INCREMENT,
                `post_id`       int unsigned NOT NULL,
                `user_id`       int unsigned NOT NULL,
                `reaction_code` varchar(20)  NOT NULL,
                `created_at`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_post_user` (`post_id`, `user_id`),
                KEY `idx_post_id` (`post_id`),
                KEY `idx_user_id` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- COMMUNITY COMMENTS (separate from legacy snap_comments) ---
            "{$prefix}community_comments" => "CREATE TABLE IF NOT EXISTS `{$prefix}community_comments` (
                `id`           int unsigned NOT NULL AUTO_INCREMENT,
                `post_id`      int unsigned NOT NULL,
                `user_id`      int unsigned NULL DEFAULT NULL,
                `guest_name`   varchar(100) NULL DEFAULT NULL,
                `guest_email`  varchar(200) NULL DEFAULT NULL,
                `comment_text` text         NOT NULL,
                `status`       enum('visible','hidden','deleted') NOT NULL DEFAULT 'visible',
                `ip`           varchar(45)  NULL DEFAULT NULL,
                `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `edited_at`    datetime     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_post_status` (`post_id`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- POSTS (container layer wrapping one or more images) ---
            "{$prefix}posts" => "CREATE TABLE IF NOT EXISTS `{$prefix}posts` (
                `id`              int          NOT NULL AUTO_INCREMENT,
                `title`           varchar(500) NOT NULL,
                `slug`            varchar(600) NOT NULL,
                `description`     text         DEFAULT NULL,
                `post_type`       enum('single','carousel','panorama') NOT NULL DEFAULT 'single',
                `status`          varchar(20)  NOT NULL DEFAULT 'published',
                `created_at`      datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`      datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `allow_comments`  tinyint(1)   NOT NULL DEFAULT 1,
                `allow_download`  tinyint(1)   NOT NULL DEFAULT 0,
                `download_url`    varchar(500) DEFAULT NULL,
                `download_count`  int          NOT NULL DEFAULT 0,
                `panorama_rows`   tinyint      NOT NULL DEFAULT 1,
                `import_source`   varchar(50)  DEFAULT NULL,
                `import_id`       varchar(200) DEFAULT NULL,
                `post_img_size_pct`   tinyint unsigned NOT NULL DEFAULT 100,
                `post_border_px`      tinyint unsigned NOT NULL DEFAULT 0,
                `post_border_color`   char(7)          NOT NULL DEFAULT '#000000',
                `post_bg_color`       char(7)          NOT NULL DEFAULT '#ffffff',
                `post_shadow`         tinyint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_slug`   (`slug`),
                UNIQUE KEY `uq_import` (`import_source`, `import_id`),
                KEY `idx_status`       (`status`),
                KEY `idx_created_at`   (`created_at`),
                KEY `idx_post_type`    (`post_type`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- POST-TO-IMAGE MAP ---
            "{$prefix}post_images" => "CREATE TABLE IF NOT EXISTS `{$prefix}post_images` (
                `id`               int          NOT NULL AUTO_INCREMENT,
                `post_id`          int          NOT NULL,
                `image_id`         int          NOT NULL,
                `sort_position`    smallint     NOT NULL DEFAULT 0,
                `is_cover`         tinyint(1)   NOT NULL DEFAULT 0,
                `grid_col`         tinyint      DEFAULT NULL,
                `grid_row`         tinyint      DEFAULT NULL,
                `img_size_pct`     tinyint unsigned NOT NULL DEFAULT 100,
                `img_border_px`    tinyint unsigned NOT NULL DEFAULT 0,
                `img_border_color` char(7)          NOT NULL DEFAULT '#000000',
                `img_bg_color`     char(7)          NOT NULL DEFAULT '#ffffff',
                `img_shadow`       tinyint unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_image`  (`image_id`),
                KEY `idx_post_id` (`post_id`),
                KEY `idx_sort`    (`post_id`, `sort_position`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- POST-TO-CATEGORY MAP ---
            "{$prefix}post_cat_map" => "CREATE TABLE IF NOT EXISTS `{$prefix}post_cat_map` (
                `post_id` int NOT NULL,
                `cat_id`  int NOT NULL,
                PRIMARY KEY (`post_id`, `cat_id`),
                KEY `idx_cat_id` (`cat_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- POST-TO-ALBUM MAP ---
            "{$prefix}post_album_map" => "CREATE TABLE IF NOT EXISTS `{$prefix}post_album_map` (
                `post_id`  int NOT NULL,
                `album_id` int NOT NULL,
                PRIMARY KEY (`post_id`, `album_id`),
                KEY `idx_album_id` (`album_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- HASHTAGS ---
            "{$prefix}tags" => "CREATE TABLE IF NOT EXISTS `{$prefix}tags` (
                `id`         int unsigned AUTO_INCREMENT PRIMARY KEY,
                `tag`        varchar(100) NOT NULL,
                `slug`       varchar(100) NOT NULL,
                `use_count`  int unsigned DEFAULT 0,
                `created_at` timestamp    DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- IMAGE-TO-TAG MAP ---
            "{$prefix}image_tags" => "CREATE TABLE IF NOT EXISTS `{$prefix}image_tags` (
                `id`         int unsigned AUTO_INCREMENT PRIMARY KEY,
                `image_id`   int unsigned NOT NULL,
                `tag_id`     int unsigned NOT NULL,
                `created_at` timestamp    DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_image_tag` (`image_id`, `tag_id`),
                KEY `idx_tag_id`   (`tag_id`),
                KEY `idx_image_id` (`image_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- STATS (raw hit log) ---
            "{$prefix}stats" => "CREATE TABLE IF NOT EXISTS `{$prefix}stats` (
                `id`            int unsigned  NOT NULL AUTO_INCREMENT,
                `hit_at`        datetime      NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `page_type`     varchar(50)   NOT NULL DEFAULT 'unknown',
                `page_slug`     varchar(600)  DEFAULT NULL,
                `image_id`      int unsigned  DEFAULT NULL,
                `referrer`      varchar(500)  DEFAULT NULL,
                `referrer_host` varchar(255)  DEFAULT NULL,
                `user_agent`    varchar(500)  DEFAULT NULL,
                `browser`       varchar(100)  DEFAULT NULL,
                `os`            varchar(100)  DEFAULT NULL,
                `country`       varchar(10)   DEFAULT NULL,
                `ip_hash`       varchar(64)   DEFAULT NULL,
                `is_bot`        tinyint(1)    NOT NULL DEFAULT 0,
                `search_term`   varchar(255)  DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_hit_at`   (`hit_at`),
                KEY `idx_is_bot`   (`is_bot`),
                KEY `idx_image_id` (`image_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- STATS DAILY (rolled-up aggregates) ---
            "{$prefix}stats_daily" => "CREATE TABLE IF NOT EXISTS `{$prefix}stats_daily` (
                `id`              int unsigned NOT NULL AUTO_INCREMENT,
                `stat_date`       date         NOT NULL,
                `total_views`     int unsigned NOT NULL DEFAULT 0,
                `unique_visitors` int unsigned NOT NULL DEFAULT 0,
                `bot_views`       int unsigned NOT NULL DEFAULT 0,
                `top_image_id`    int unsigned DEFAULT NULL,
                `top_referrer`    varchar(255) DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_stat_date` (`stat_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- PIMPOTRON SLIDESHOWS ---
            "{$prefix}pimpotron_slideshows" => "CREATE TABLE IF NOT EXISTS `{$prefix}pimpotron_slideshows` (
                `id`                  int unsigned NOT NULL AUTO_INCREMENT,
                `name`                varchar(255) NOT NULL,
                `slug`                varchar(300) NOT NULL,
                `default_speed_ms`    int          NOT NULL DEFAULT 5000,
                `glitch_frequency`    varchar(30)  NOT NULL DEFAULT 'occasional',
                `glitch_intensity`    varchar(30)  NOT NULL DEFAULT 'normal',
                `stage_shift_enabled` tinyint(1)   NOT NULL DEFAULT 0,
                `stage_shift_max_px`  int          NOT NULL DEFAULT 8,
                `stage_scale_max`     float        NOT NULL DEFAULT 1.015,
                `slideshow_font`      varchar(100) NOT NULL DEFAULT 'Stalinist One',
                `is_active`           tinyint(1)   NOT NULL DEFAULT 1,
                `created_at`          datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- PIMPOTRON SLIDES ---
            "{$prefix}pimpotron_slides" => "CREATE TABLE IF NOT EXISTS `{$prefix}pimpotron_slides` (
                `id`                   int unsigned NOT NULL AUTO_INCREMENT,
                `slideshow_id`         int unsigned NOT NULL,
                `slide_type`           varchar(30)  NOT NULL DEFAULT 'image',
                `snap_image_id`        int unsigned DEFAULT NULL,
                `external_image_url`   varchar(500) DEFAULT NULL,
                `video_url`            varchar(500) DEFAULT NULL,
                `video_autoplay`       tinyint(1)   NOT NULL DEFAULT 0,
                `video_loop`           tinyint(1)   NOT NULL DEFAULT 0,
                `video_muted`          tinyint(1)   NOT NULL DEFAULT 1,
                `bg_color_hex`         char(7)      NOT NULL DEFAULT '#000000',
                `rain_speed`           int          DEFAULT NULL,
                `rain_density`         int          DEFAULT NULL,
                `rain_color_hex`       char(7)      DEFAULT NULL,
                `image_glitch_enabled` tinyint(1)   NOT NULL DEFAULT 0,
                `overlay_text`         text         DEFAULT NULL,
                `text_animation_type`  varchar(30)  NOT NULL DEFAULT 'staccato',
                `word_delay_ms`        int          NOT NULL DEFAULT 200,
                `font_color_hex`       char(7)      NOT NULL DEFAULT '#FFFFFF',
                `pos_x_pct`            int          NOT NULL DEFAULT 50,
                `pos_y_pct`            int          NOT NULL DEFAULT 50,
                `display_duration_ms`  int          DEFAULT NULL,
                `glitch_frequency`     varchar(30)  DEFAULT NULL,
                `glitch_intensity`     varchar(30)  DEFAULT NULL,
                `stage_shift_enabled`  tinyint(1)   NOT NULL DEFAULT 0,
                `is_active`            tinyint(1)   NOT NULL DEFAULT 1,
                `sort_order`           int          NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_slideshow_id` (`slideshow_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- PASSWORD RESETS ---
            "{$prefix}password_resets" => "CREATE TABLE IF NOT EXISTS `{$prefix}password_resets` (
                `id`     int          NOT NULL AUTO_INCREMENT,
                `email`  varchar(255) NOT NULL,
                `token`  varchar(64)  NOT NULL,
                `expiry` datetime     NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_password_resets_email` (`email`),
                KEY `idx_password_resets_token` (`token`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- IP BANS (Probe Guard + brute-force banning) ---
            "{$prefix}ip_bans" => "CREATE TABLE IF NOT EXISTS `{$prefix}ip_bans` (
                `id`         int unsigned NOT NULL AUTO_INCREMENT,
                `ip`         varchar(45)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `reason`     varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'auto:brute_force',
                `banned_at`  datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `expires_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ip` (`ip`),
                KEY `idx_expires` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- BAN LIST (centralised fingerprint/IP/email-hash bans) ---
            "{$prefix}ban_list" => "CREATE TABLE IF NOT EXISTS `{$prefix}ban_list` (
                `id`          int unsigned NOT NULL AUTO_INCREMENT,
                `ban_type`    enum('fingerprint','ip','email_hash') COLLATE utf8mb4_unicode_ci NOT NULL,
                `ban_value`   varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `reason`      varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `banned_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `banned_by`   int unsigned DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ban` (`ban_type`, `ban_value`),
                KEY `idx_type_val` (`ban_type`, `ban_value`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- SEMANTIC ANALYSIS ---
            "{$prefix}comments_semantic" => "CREATE TABLE IF NOT EXISTS `{$prefix}comments_semantic` (
                `id`               int unsigned NOT NULL AUTO_INCREMENT,
                `comment_id`       int unsigned NOT NULL,
                `fingerprint_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `comment_text`     longtext     COLLATE utf8mb4_unicode_ci NOT NULL,
                `tfidf_vector`     json         DEFAULT NULL,
                `created_at`       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_fingerprint` (`fingerprint_hash`),
                KEY `idx_created`     (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "{$prefix}keywords" => "CREATE TABLE IF NOT EXISTS `{$prefix}keywords` (
                `id`         int unsigned NOT NULL AUTO_INCREMENT,
                `keyword`    varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
                `match_type` enum('exact','substring','regex') COLLATE utf8mb4_unicode_ci DEFAULT 'substring',
                `severity`   enum('flag','reject') COLLATE utf8mb4_unicode_ci DEFAULT 'flag',
                `reason`     varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `added_at`   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `added_by`   varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_keyword` (`keyword`),
                KEY `idx_keyword` (`keyword`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- SMACK THE ENEMY reputation scores ---
            "{$prefix}ste_scores" => "CREATE TABLE IF NOT EXISTS `{$prefix}ste_scores` (
                `ban_type`     varchar(20)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `ban_hash`     varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `score`        float        NOT NULL DEFAULT 0,
                `colour_level` varchar(10)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'green',
                `last_updated` datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`ban_type`, `ban_hash`),
                KEY `idx_colour` (`colour_level`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- OH SNAP API KEYS ---
            "{$prefix}ohsnap_keys" => "CREATE TABLE IF NOT EXISTS `{$prefix}ohsnap_keys` (
                `id`           int          NOT NULL AUTO_INCREMENT,
                `label`        varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
                `key_hash`     varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `key_prefix`   varchar(8)   COLLATE utf8mb4_unicode_ci NOT NULL,
                `is_active`    tinyint(1)   NOT NULL DEFAULT 1,
                `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_used_at` datetime     DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_key_hash` (`key_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- MULTISITE ---
            "{$prefix}multisite_nodes" => "CREATE TABLE IF NOT EXISTS `{$prefix}multisite_nodes` (
                `id`                 int unsigned NOT NULL AUTO_INCREMENT,
                `role`               enum('hub','spoke') COLLATE utf8mb4_unicode_ci NOT NULL,
                `site_url`           varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
                `site_name`          varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `api_key_local`      varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `api_key_remote`     varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
                `software_version`   varchar(50)  COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `last_seen_at`       datetime     DEFAULT NULL,
                `ban_sync_cursor`    datetime     DEFAULT NULL,
                `post_count`         int unsigned DEFAULT 0,
                `image_count`        int unsigned DEFAULT 0,
                `pending_comments`   int unsigned DEFAULT 0,
                `last_backup_at`     datetime     DEFAULT NULL,
                `last_backup_size`   bigint unsigned DEFAULT NULL,
                `last_backup_dest`   varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `last_backup_status` enum('ok','failed','unknown') COLLATE utf8mb4_unicode_ci DEFAULT 'unknown',
                `disk_usage_bytes`   bigint unsigned DEFAULT NULL,
                `status`             enum('active','offline','disconnected') COLLATE utf8mb4_unicode_ci DEFAULT 'active',
                `connected_at`       datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_site_url` (`site_url`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "{$prefix}multisite_queue" => "CREATE TABLE IF NOT EXISTS `{$prefix}multisite_queue` (
                `id`           int unsigned NOT NULL AUTO_INCREMENT,
                `node_id`      int unsigned NOT NULL,
                `action`       varchar(50)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `payload`      text         COLLATE utf8mb4_unicode_ci,
                `status`       enum('pending','processing','completed','failed') COLLATE utf8mb4_unicode_ci DEFAULT 'pending',
                `attempts`     tinyint unsigned DEFAULT 0,
                `created_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `processed_at` datetime     DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_node_status` (`node_id`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "{$prefix}hub_shared_bans" => "CREATE TABLE IF NOT EXISTS `{$prefix}hub_shared_bans` (
                `id`           int unsigned NOT NULL AUTO_INCREMENT,
                `ban_type`     enum('fingerprint','ip','email_hash') COLLATE utf8mb4_unicode_ci NOT NULL,
                `ban_value`    char(64)     COLLATE utf8mb4_unicode_ci NOT NULL,
                `reason`       varchar(64)  COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
                `reported_by`  varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
                `first_seen`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `last_seen`    datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `report_count` int unsigned NOT NULL DEFAULT 1,
                `removed`      tinyint(1)   NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_ban_type_value` (`ban_type`, `ban_value`),
                KEY `idx_removed` (`removed`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- MOSAICS ---
            "{$prefix}mosaics" => "CREATE TABLE IF NOT EXISTS `{$prefix}mosaics` (
                `id`         int unsigned  NOT NULL AUTO_INCREMENT,
                `title`      varchar(150)  COLLATE utf8mb4_unicode_ci NOT NULL,
                `asset_ids`  longtext      COLLATE utf8mb4_unicode_ci NOT NULL,
                `focus_positions` longtext COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `gap`        tinyint       NOT NULL DEFAULT 4,
                `created_at` timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            // --- COLLECTIONS ---
            "{$prefix}collections" => "CREATE TABLE IF NOT EXISTS `{$prefix}collections` (
                `id`               int unsigned NOT NULL AUTO_INCREMENT,
                `name`             varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
                `slug`             varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
                `description`      text         COLLATE utf8mb4_unicode_ci DEFAULT NULL,
                `featured_post_id` int unsigned DEFAULT NULL,
                `created_at`       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_slug` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "{$prefix}collection_items" => "CREATE TABLE IF NOT EXISTS `{$prefix}collection_items` (
                `id`            int unsigned NOT NULL AUTO_INCREMENT,
                `collection_id` int unsigned NOT NULL,
                `item_type`     enum('post','album','category') COLLATE utf8mb4_unicode_ci NOT NULL,
                `item_id`       int unsigned NOT NULL,
                `sort_order`    int          NOT NULL DEFAULT 0,
                `added_at`      timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_collection_item` (`collection_id`, `item_type`, `item_id`),
                KEY `idx_collection` (`collection_id`),
                CONSTRAINT `fk_ci_collection`
                    FOREIGN KEY (`collection_id`) REFERENCES `{$prefix}collections` (`id`)
                    ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        if (!empty($failed)) {
            $errors = $failed;
            $step = 3;
        } else {
            $_SESSION['tables_created'] = $created;

            // Stamp every shipped migration as already applied.
            // A fresh install gets the FULL schema from canonical.sql, so the
            // migration runner must not re-apply any of them on first admin login,
            // and the Schema Recovery panel must not list them as pending.
            //
            // THIS GLOB WAS DEAD FOR SIX MONTHS. It looked for
            // migrations/[0-9][0-9][0-9]_*.php — the numbered PHP scheme used up to
            // 0.7.159 (027_multisite_tables.php and friends). When migrations were
            // converted to migrate-*.sql the installer's stamp was not converted
            // with them, so the glob matched NOTHING and a fresh install recorded
            // NOT ONE migration. Every new site then showed all ~41 known
            // migrations PENDING from its first login, for ever, with a perfectly
            // correct database. The comment that used to sit here claimed the list
            // "never needs manual updating", which is why nobody looked at it.
            // Measured on dev 2026-11-10: 38 .sql files, 0 matching the old glob.
            $migration_files = glob(__DIR__ . '/migrations/migrate*.sql') ?: [];
            sort($migration_files);
            $stamp = $pdo->prepare(
                "INSERT IGNORE INTO `{$prefix}migrations` (migration, applied_at)
                 VALUES (?, NOW())"
            );
            foreach ($migration_files as $mf) {
                // The updater records migrations by full filename (basename with
                // the .sql extension). Stamp the same string or the two never
                // match and the pending list never clears.
                $stamp->execute([basename($mf)]);
            }

            $step = 4; // Advance to admin user creation
        }
    }
}

// =====================================================================
// STEP 4 HANDLER: Admin User Creation
// =====================================================================
if ($step === 4 && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_user']) && empty($errors)) {

    // Safety check: if an admin user already exists this is not a fresh install.
    // Block step 4 entirely to prevent creating a backdoor account that bypasses 2FA.
    try {
        $dsn_check = "mysql:host={$_SESSION['db_host']};dbname={$_SESSION['db_name']};charset=utf8mb4";
        $pdo_check = new PDO($dsn_check, $_SESSION['db_user'], $_SESSION['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $prefix_check = $_SESSION['db_prefix'];
        $existing_admin = $pdo_check->query("SELECT COUNT(*) FROM `{$prefix_check}users` WHERE user_role = 'admin' LIMIT 1")->fetchColumn();
        if ($existing_admin > 0) {
            $errors[] = 'An admin account already exists on this database. The installer cannot create another. Delete install.php and log in normally.';
            $step = 4;
        }
    } catch (PDOException $e) {
        // Table doesn't exist yet — fresh install, safe to continue
    }

    $site_name    = trim($_POST['site_name'] ?? '');
    $site_tagline = trim($_POST['site_tagline'] ?? '');
    $site_url     = rtrim(trim($_POST['site_url'] ?? ''), '/');
    $admin_user   = trim($_POST['admin_user'] ?? '');
    $admin_email = trim($_POST['admin_email'] ?? '');
    $admin_pass  = $_POST['admin_pass'] ?? '';
    $admin_pass2 = $_POST['admin_pass2'] ?? '';

    if (empty($site_name)) $errors[] = 'Site name is required.';
    if (empty($admin_user)) $errors[] = 'Username is required.';
    if (empty($admin_email) || !filter_var($admin_email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
    if (strlen($admin_pass) < 12) $errors[] = 'Password must be at least 12 characters.';
    if ($admin_pass !== $admin_pass2) $errors[] = 'Passwords do not match.';

    if (empty($errors)) {
        $prefix = $_SESSION['db_prefix'];
        try {
            $dsn = "mysql:host={$_SESSION['db_host']};dbname={$_SESSION['db_name']};charset=utf8mb4";
            $pdo = new PDO($dsn, $_SESSION['db_user'], $_SESSION['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);

            $hash = password_hash($admin_pass, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("INSERT IGNORE INTO `{$prefix}users` (username, email, password_hash, user_role, preferred_skin) VALUES (?, ?, ?, 'admin', 'midnight-lime')");
            $stmt->execute([$admin_user, $admin_email, $hash]);

            $_SESSION['admin_created'] = true;
            $_SESSION['site_name']    = $site_name;
            $_SESSION['site_tagline'] = $site_tagline;
            $_SESSION['site_url']     = $site_url;
            $_SESSION['admin_email']  = $admin_email;
            // Divert to the security opt-in screen (string sub-step, like '4b').
            // The security form then POSTs step=5 to run the final write handler
            // below. Do NOT fall straight through to step 5 here.
            $step = 'secopt';
        } catch (PDOException $e) {
            $errors[] = 'Failed to create admin user: ' . htmlspecialchars($e->getMessage());
            $step = 4;
        }
    } else {
        $step = 4;
    }
}

// =====================================================================
// STEP 5 HANDLER: Generate Config, Seed Settings, Create Dirs, Finish
// =====================================================================
if ($step === 5 && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($errors)) {

    $prefix = $_SESSION['db_prefix'];

    // --- SECURITY OPT-IN (from the Step 6 security screen) ---
    // Unchecked checkboxes are not posted, so absence = opt-out ('0'). The
    // screen pre-checks every box, so a normal user opts IN by default; a
    // forged/direct POST that skips the screen correctly defaults to OFF and
    // never silently enables off-box data sharing. Consent is always recorded.
    $sec_smackback  = isset($_POST['smackback_enabled'])          ? '1' : '0';
    $sec_na_receive = isset($_POST['network_alert_receive'])      ? '1' : '0';
    $sec_na_send    = isset($_POST['network_alert_send'])         ? '1' : '0';
    $sec_na_push    = isset($_POST['network_alert_push_enabled']) ? '1' : '0';
    $sec_forum      = $installer_is_fedistructure
                    ? '0'
                    : (isset($_POST['forum_enabled']) ? '1' : '0');
    // AI cost acceptance can NOT be a signing event at install time (2FA isn't
    // enrolled yet), so the installer never enables AI. Enabling is a signed admin
    // action (password + TOTP) in Settings → AI. The installer checkbox is now
    // informational only. See [[project_ai_responsibility_requires_signing]].
    $sec_ai_cost    = '0';
    $sec_consent    = json_encode([
        'smackback_enabled'          => $sec_smackback  === '1',
        'network_alert_receive'      => $sec_na_receive === '1',
        'network_alert_send'         => $sec_na_send    === '1',
        'network_alert_push_enabled' => $sec_na_push    === '1',
        'forum_enabled'              => $sec_forum      === '1',
        'ai_cost_accepted'           => $sec_ai_cost    === '1',
    ]);
    $sec_consent_at = gmdate('Y-m-d H:i:s'); // UTC, server clock

    // --- GENERATE core/db.php ---
    $db_php = '<?php
/**
 * SNAPSMACK - Core Database Connection
 * ' . $installer_version_label . '
 *
 * Establishes PDO connection to the MySQL database with proper error handling
 * and security settings. Loads constants first to ensure availability across
 * the application.
 */

require_once __DIR__ . \'/constants.php\';

// --- DATABASE CREDENTIALS ---
$host    = ' . var_export($_SESSION['db_host'], true) . ';
$db      = ' . var_export($_SESSION['db_name'], true) . ';
$user    = ' . var_export($_SESSION['db_user'], true) . ';
$pass    = ' . var_export($_SESSION['db_pass'], true) . ';
$charset = \'utf8mb4\';

// --- CONNECTION SETUP ---
// Configure PDO to throw exceptions on errors, use associative arrays,
// and use prepared statements for security
$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

// --- ESTABLISH CONNECTION ---
// Fatal error handling: if the database is unreachable, display a safe
// error message without exposing credentials to the user
try {
     $pdo = new PDO($dsn, $user, $pass, $options);
} catch (\PDOException $e) {
     die("<div style=\'background:#200;color:#f99;padding:20px;border:1px solid red;font-family:monospace;\'><h3>DATABASE_LINK_FAILURE</h3>The connection to the data vault was interrupted.</div>");
}
';

    $wrote_db = @file_put_contents(__DIR__ . '/core/db.php', $db_php);
    if ($wrote_db === false) {
        $errors[] = 'Could not write core/db.php — check that the core/ directory is writable.';
    } else {
        @chmod(__DIR__ . '/core/db.php', 0644);
    }

    // --- core/constants.php: NOT regenerated by the installer (SECAUDIT 026) ---
    // The shipped package file is canonical: correct version + EOF marker, and it
    // matches the SMACKBACK integrity baseline. A previous installer template
    // regenerated it and drifted (wrong codename, reordered blocks, no EOF marker),
    // false-breaching every fresh install on first login. Do NOT add a generator
    // here; SNAPSMACK_TABLE_PREFIX, its only dynamic value, is dead (all queries
    // hardcode snap_). 2026-06-18 incident; the dead installer constants template
    // was removed 2026-11-10 (SECAUDIT 026 cleanup).

    // --- SEED DEFAULT SETTINGS ---
    if (empty($errors)) {
        try {
            $dsn = "mysql:host={$_SESSION['db_host']};dbname={$_SESSION['db_name']};charset=utf8mb4";
            $pdo = new PDO($dsn, $_SESSION['db_user'], $_SESSION['db_pass'], [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);

            // SS-1197: re-gated, not trusted. A stale session value from an
            // earlier build cannot become a persisted site_mode.
            $install_mode     = install_persistable_site_mode((string)($_SESSION['site_mode'] ?? 'photoblog'));
            $install_distribution = $_SESSION['distribution'] ?? 'blog';
            $install_profile  = $_SESSION['distribution_profile'] ?? '';
            $install_role     = $_SESSION['node_role'] ?? '';
            $is_carousel      = ($install_mode === 'carousel');
            // Default skin per mode — fetched from snapsmack.ca during install.
            // carousel → the-grid, smacktalk → alfred (proven longform skin),
            // smackthemup → the-grid (renders through the GRAMOFSMACK grid family),
            // everything else → new-horizon.
            $default_skin     = match($install_mode) {
                'carousel'    => 'the-grid',
                'smackthemup' => 'the-grid',
                'smacktalk'   => 'alfred',
                default       => 'new-horizon',
            };
            $default_variant  = '';

            // SS-1076. For updater_track_for_version(). Pulled in here the way
            // the installer pulls in mode-guard above, rather than duplicating
            // the rule -- two copies of "what counts as a dev package" is how
            // a rule drifts. Including the updater also self-heals .htaccess
            // and .user.ini, which the installer writes anyway.
            require_once __DIR__ . '/core/updater.php';

            $defaults = [
                'site_name'                 => $_SESSION['site_name'] ?? 'My SNAPSMACK Site',
                'site_tagline'              => $_SESSION['site_tagline'] ?? '',
                'site_url'                  => $_SESSION['site_url'] ?? '',
                'site_email'                => $_SESSION['admin_email'] ?? '',
                'site_mode'                 => $install_mode,
                'greymatter_mode'           => $install_mode === 'smacktalk' && ($_SESSION['greymatter_mode'] ?? '0') === '1' ? '1' : '0',
                'distribution'              => $install_distribution,
                'distribution_profile'      => $install_profile,
                'node_role'                 => $install_role,
                'active_skin'               => $default_skin,
                'active_skin_variant'       => $default_variant,
                'active_theme'              => 'midnight-lime',
                'fediverse_enabled'        => $installer_is_fedistructure ? '1' : '0',
                'photochallenge_enabled'    => in_array($install_profile, ['photo-challenge', 'daily-photo', 'mirror-project'], true) ? '1' : '0',
                'photochallenge_tag'        => $install_profile === 'daily-photo' ? 'aphotoeveryday' : ($install_profile === 'mirror-project' ? 'mirrorproject' : 'photofri'),
                'photochallenge_window_mode'=> $install_profile === 'daily-photo' ? 'daily' : ($install_profile === 'mirror-project' ? 'open' : 'weekly'),
                'photochallenge_open_since' => $install_profile === 'mirror-project' ? gmdate('Y-m-d H:i:s') : '',
                'photochallenge_open_week_key'=> $install_profile === 'mirror-project' ? 'mirror-project' : '',
                'photochallenge_entry_limit'=> $install_profile === 'mirror-project' ? '0' : '5',
                'photochallenge_boost_enabled'=> in_array($install_profile, ['photo-challenge', 'daily-photo', 'mirror-project'], true) ? '1' : '0',
                'smackcast_inbox_policy'     => $install_profile === 'smackcast' ? 'relay' : 'standard',
                'smackcast_relay_enabled'    => '0',
                'smackcast_admission_mode'   => 'allowlist',
                'smackcast_outbox_recovery_enabled'=> '0',
                'timezone'                  => 'UTC',
                'date_format'               => 'F j, Y',
                'header_type'               => 'text',
                'header_logo_url'           => '',
                'favicon_url'               => '',
                'global_comments_enabled'   => '1',
                'global_downloads_enabled'  => '0',
                'exif_display_enabled'      => '1',
                'blogroll_enabled'          => '1',
                'jpeg_quality'              => '85',
                'max_width_landscape'       => '2500',
                'max_height_portrait'       => '1850',
                'image_resize_enabled'      => '1',
                'image_recompress_enabled'  => '1',
                'exif_artist'               => '',
                'exif_copyright'            => '',
                'footer_slot_copyright'         => 'on',
                'footer_slot_copyright_custom'  => '',
                'footer_slot_email'             => 'on',
                'footer_slot_email_custom'      => '',
                'footer_slot_theme'             => 'on',
                'footer_slot_theme_custom'      => '',
                'footer_slot_powered'           => 'on',
                'footer_slot_powered_custom'    => '',
                'nav_slot_1'                => '0',
                'nav_slot_2'                => '0',
                'nav_slot_3'                => '0',
                'nav_slot_4'                => '0',
                'custom_css_public'         => '',
                'custom_css_admin'          => '',
                'footer_injection_scripts'  => '',
                'skin_registry_url'         => 'https://snapsmack.ca/releases/skins/tracks/registry.json',
                'site_description'          => '',
                'albums_link_enabled'       => '0',
                // Community accounts (visitor sign-ups for likes/comments)
                // ship OFF: the fediverse already provides logged-in interaction and
                // guest comments cover everyone else, so a new site isn't running the
                // extra account/login surface unless the owner turns it on.
                'community_enabled'         => '0',
                'community_likes_enabled'   => '1',
                'community_comments_enabled' => '1',
                'community_require_verification' => '1',
                'community_session_days'    => '30',
                'social_dock_enabled'       => '0',
                'social_dock_own_fedi'      => '0',
                'social_dock_position'      => 'left',
                'social_dock_icon_style'    => 'solid',
                'social_dock_opacity'       => '50',
                'forum_enabled'             => $sec_forum,
                'search_enabled'            => '1',
                'homepage_mode'             => 'latest',
                'sticky_header_enabled'     => '1',
                'installed_version'         => $installer_version,
                'install_timestamp'         => date('Y-m-d H:i:s'),
                // --- ARCHIVE ---
                'archive_layout'            => 'square',
                'archive_layouts_available' => 'square,cropped,masonry',
                // --- PRIVACY POLICY ---
                'privacy_policy_enabled'    => '0',
                'privacy_policy_title'      => 'Privacy Policy',
                'privacy_policy_content'    => '',
                // Visit-level traffic records expire automatically. Aggregate
                // daily counts may remain; the product ceiling is one year.
                'stats_retention_days'      => '365',
                // (The legacy shared tool_api_key was retired in 0.7.261 — tools
                //  now use per-tool scoped keys minted on smack-api-keys.php.)
                // --- SECURITY OPT-IN (installer Step 6) ---
                'smackback_enabled'            => $sec_smackback,
                'smackback_mode'               => 'lockout',
                'network_alert_receive'        => $sec_na_receive,
                'network_alert_send'           => $sec_na_send,
                'network_alert_push_enabled'   => $sec_na_push,
                'network_alert_consent_choice' => $sec_consent,
                'network_alert_consent_at'     => $sec_consent_at,
                // AI cost responsibility — AI features stay OFF until this is '1'.
                'ai_cost_accepted'             => $sec_ai_cost,
                // Install timestamp — starts the 30-day Force-2FA grace clock (spec #1).
                'installed_at'                 => date('Y-m-d H:i:s'),
                // SECAUDIT 047: per-install secret salt. Keys FTP-password at-rest
                // encryption and the HMAC download tokens. MUST be unique per site —
                // never ship a shared default (the old code fell back to a public
                // constant, letting anyone forge download tokens).
                'download_salt'                => bin2hex(random_bytes(32)),

                // SS-1076. This row did not exist, and updater_get_track()
                // answers 'stable' when it is missing -- so every new site was
                // born subscribed to stable whatever it was installed from. A
                // site installed from a dev package was then never offered
                // anything at all, because the updater only offers a NEWER
                // remote version and stable is older than what it is running.
                // Stranded from install day, with nothing to say so.
                //
                // No new question is asked: the installer already knows which
                // package this is. See updater_track_for_version().
                'update_track'                 => updater_track_for_version($installer_version),
            ];

            $stmt = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_val) VALUES (?, ?)");
            foreach ($defaults as $key => $val) {
                $stmt->execute([$key, $val]);
            }
        } catch (PDOException $e) {
            $errors[] = 'Failed to seed settings: ' . htmlspecialchars($e->getMessage());
        }
    }

    // --- NETWORK ALERT: register immediate-push if opted in ---
    // Non-blocking by design (spec §8): a failure here must never stop the
    // install. site_url / site_name were just seeded above; nalert_register_push
    // reads them from snap_settings and reconciles via the admin-load retry path
    // if SC is unreachable now.
    if (empty($errors) && $sec_na_push === '1' && file_exists(__DIR__ . '/core/network-alert.php')) {
        require_once __DIR__ . '/core/network-alert.php';
        if (function_exists('nalert_register_push')) {
            try { nalert_register_push('https://snapsmack.ca'); }
            catch (\Throwable $e) { /* soft-fail: retry on next admin load */ }
        }
    }

    // --- CREATE DIRECTORIES ---
    if (empty($errors)) {
        $dirs = [
            __DIR__ . '/img_uploads',
            __DIR__ . '/img_uploads/thumbs',
            __DIR__ . '/assets/img',
            __DIR__ . '/media_assets',
        ];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                if (!@mkdir($dir, 0755, true)) {
                    $errors[] = "Could not create directory: " . basename($dir);
                }
            }
        }

        // Block PHP execution inside the uploads directory. SS-1154: this used
        // to write a bare Apache 2.2 "Order Deny,Allow" block, which is a FATAL
        // .htaccess error where mod_access_compat is not loaded, so every photo
        // in img_uploads answered 500 until the first upload rewrote the file.
        // Write the canonical guard instead -- the same one image ingest keeps
        // current (core/image-ingest.php) -- which wraps both forms in IfModule.
        require_once __DIR__ . '/core/upload-execution-guard.php';
        snapsmack_write_upload_execution_guard(__DIR__ . '/img_uploads');

        // Generate or append SnapSmack rules to root .htaccess
        // Uses a marker comment so we can detect if our rules are already present
        $htaccess_marker = '# SNAPSMACK-HTACCESS-RULES';
        $htaccess_path = __DIR__ . '/.htaccess';
        $existing = file_exists($htaccess_path) ? file_get_contents($htaccess_path) : '';

        // The canonical template is the source of truth for fresh installs too.
        // Keep the inline block below only as a last-resort fallback for an
        // incomplete package, never as a second independently maintained router.
        $canonical_template_path = __DIR__ . '/core/htaccess-template';
        $canonical_template = is_file($canonical_template_path)
            ? rtrim((string)@file_get_contents($canonical_template_path))
            : '';
        if ($canonical_template !== '' && strpos($canonical_template, $htaccess_marker) !== false) {
            $host_rules = $existing;
            if (strpos($host_rules, $htaccess_marker) !== false) {
                $host_rules = preg_replace('/' . preg_quote($htaccess_marker, '/') . '.*$/s', '', $host_rules);
            }
            $desired_htaccess = rtrim((string)$host_rules) . "\n\n" . $canonical_template . "\n";
            if (@file_put_contents($htaccess_path, ltrim($desired_htaccess), LOCK_EX) === false) {
                $errors[] = 'Could not write the canonical .htaccess rules.';
            }
        } elseif (strpos($existing, $htaccess_marker) === false) {
            $snapsmack_rules = <<<'HTACCESS'

# ─────────────────────────────────────────────────────────────
# SNAPSMACK-HTACCESS-RULES
# Do not remove the marker above — the installer uses it to
# detect whether these rules have already been added.
# ─────────────────────────────────────────────────────────────

# ─── FORCE HTTPS ─────────────────────────────────────────────
# Redirects HTTP → HTTPS. Safe behind Cloudflare Tunnel and any
# other SSL-terminating reverse proxy: the X-Forwarded-Proto check
# prevents redirect loops when the edge already speaks HTTPS.
RewriteEngine On
RewriteCond %{HTTP:X-Forwarded-Proto} !=https
RewriteCond %{HTTPS} !=on
RewriteRule ^(.*)$ https://%{HTTP_HOST}/$1 [R=301,L]

# ─── PHP LIMITS ──────────────────────────────────────────────
# Only mod_php understands php_value; on php-fpm / CGI it is a FATAL .htaccess
# error and Apache 500s every request. .user.ini carries the same limits there.
# SS-1154.
<IfModule mod_php.c>
php_value upload_max_filesize 64M
php_value post_max_size 64M
php_value memory_limit 128M
php_value max_execution_time 120
</IfModule>
<IfModule mod_php7.c>
php_value upload_max_filesize 64M
php_value post_max_size 64M
php_value memory_limit 128M
php_value max_execution_time 120
</IfModule>
<IfModule mod_php5.c>
php_value upload_max_filesize 64M
php_value post_max_size 64M
php_value memory_limit 128M
php_value max_execution_time 120
</IfModule>
# The three blocks above name mod_php by SOURCE FILENAME. The two below name it
# by MODULE IDENTIFIER, which is what Apache actually reports: measured on the
# live fleet 1 November 2026, CT101 through CT106 all run Apache with
# "php_module (shared)". A source-filename guard that does not match would skip
# these limits silently, and .user.ini cannot cover it because only the CGI and
# FastCGI SAPIs read .user.ini -- mod_php ignores it. The upload limit would
# have fallen back to the host default fleet-wide, which a 4K photograph
# exceeds. Only one PHP module is ever loaded, so only one block ever applies.
<IfModule php_module>
php_value upload_max_filesize 64M
php_value post_max_size 64M
php_value memory_limit 128M
php_value max_execution_time 120
</IfModule>
<IfModule php7_module>
php_value upload_max_filesize 64M
php_value post_max_size 64M
php_value memory_limit 128M
php_value max_execution_time 120
</IfModule>

# ─── CLEAN URL ROUTER ────────────────────────────────────────
# Keep substitutions relative to this install directory.

RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d

# /archive belongs to the front controller, which resolves it by name.
# This rule used to hand it to archive.php, and when archive.php's own
# redirect target was also /archive the two bounced off each other --
# six live sites answered archive.php with an endless 301 in October.
# archive.php has refused to redirect to its own address since 0.7.870D,
# so an existing site that still has this line is safe; it just keeps
# serving the legacy archive at /archive instead of the controller one.
# RewriteRule ^archive$ archive.php [L,QSA]
RewriteRule ^sitemap\.xml$ sitemap.php [L,QSA]
RewriteRule ^rss$ rss.php [L,QSA]
RewriteRule ^feed$ rss.php [L,QSA]
RewriteRule ^snap-in$ snap-in.php [L,QSA]
RewriteRule ^app/?$ smack-app.php [L,QSA]
RewriteRule ^api/desktop-auth/(activate|enroll|status|renew)/?$ api.php?route=desktop-auth/$1 [L,QSA]
RewriteRule ^api/v([12])/(.*)$ pixelfed-api.php?route=api/v$1/$2 [L,QSA]
RewriteRule ^api/v1\.1/(.*)$ pixelfed-api.php?route=api/v1.1/$1 [L,QSA]
RewriteRule ^api/pixelfed/v1/(.*)$ pixelfed-api.php?route=api/pixelfed/v1/$1 [L,QSA]
RewriteRule ^oauth/(authorize|token|revoke)$ pixelfed-api.php?route=oauth/$1 [L,QSA]
RewriteRule ^\.well-known/webfinger$ fediverse.php?ap=webfinger [L,QSA]
RewriteRule ^\.well-known/nodeinfo$ fediverse.php?ap=nodeinfo [L,QSA]
RewriteRule ^nodeinfo/2\.0$ fediverse.php?ap=nodeinfo2 [L,QSA]
RewriteRule ^ap/(.+)$ fediverse.php?appath=$1 [L,QSA]

# PORTFOLIO PATHS: /<album>/<category>/<slug>  (SS-1185)
#
# THREE SEGMENTS ONLY, AND IT HAS TO BE HERE. The catch-all below matches a
# SINGLE segment -- no slash in its character class -- so a three-segment path
# matched nothing at all and Apache 404'd it before PHP ever ran. The resolver
# in core/portfolio-route.php was therefore unreachable on every live site.
# Measured, not assumed: php -S showed PATH_INFO unset, which sent me to look
# at what actually routes these addresses.
#
# It passes the joined path in ?name, the SAME mechanism the single-segment
# rule uses, because index.php reads $_GET['name'] on these installs
# (PATH_INFO is empty here -- the rewrite does not produce one). Reusing the
# existing mechanism beats introducing a second one.
#
# TWO SEGMENTS ARE DELIBERATELY NOT ROUTED. Nothing serves them today, so
# adding them would turn an Apache 404 into a PHP 404 for addresses that have
# never meant anything -- a behaviour change nobody asked for. The resolver
# falls through for one and two segments anyway.
RewriteRule ^([a-zA-Z0-9_-]+)/([a-zA-Z0-9_-]+)/([a-zA-Z0-9_-]+)$ index.php?name=$1/$2/$3 [L,QSA]


RewriteRule ^([a-zA-Z0-9_-]+)$ index.php?name=$1 [L,QSA]

# ─── SECURITY HEADERS ────────────────────────────────────────
<IfModule mod_headers.c>
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set X-Content-Type-Options "nosniff"
    Header always set Referrer-Policy "strict-origin-when-cross-origin"
    Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
</IfModule>

# ─── BLOCK SENSITIVE FILES ───────────────────────────────────
<FilesMatch "(^\.ht|\.sql$|\.log$|\.bak$|\.inc$|\.sh$|\.env$|\.sbc$)">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order Allow,Deny
        Deny from all
    </IfModule>
</FilesMatch>

<FilesMatch "^(db|auth|constants|release-pubkey|updater|skin-registry|manifest-inventory)\.php$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order Allow,Deny
        Deny from all
    </IfModule>
</FilesMatch>

# ─── NO DIRECTORY LISTINGS ───────────────────────────────────
Options -Indexes

# ─── STATIC ASSET CACHING ───────────────────────────────────
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresByType image/jpeg "access plus 30 days"
    ExpiresByType image/png "access plus 30 days"
    ExpiresByType image/gif "access plus 30 days"
    ExpiresByType image/webp "access plus 30 days"
    ExpiresByType text/css "access plus 7 days"
    ExpiresByType application/javascript "access plus 7 days"
    ExpiresByType font/ttf "access plus 30 days"
    ExpiresByType font/woff2 "access plus 30 days"
</IfModule>

# ─── GZIP COMPRESSION ───────────────────────────────────────
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml
</IfModule>
HTACCESS;
            // Append to existing or create new
            @file_put_contents($htaccess_path, $existing . $snapsmack_rules, LOCK_EX);
        }

        // .user.ini — PHP limits honored by php-fpm/CGI where .htaccess php_value
        // is ignored (managed / Cloudflare-tunnel hosts). Ensures 4K photo uploads
        // (~4MB) aren't rejected by a low host default. The updater self-heals this
        // on existing sites; this covers a fresh install.
        $user_ini_path = __DIR__ . '/.user.ini';
        if (!is_file($user_ini_path)) {
            @file_put_contents($user_ini_path,
                "; SNAPSMACK-PHP-LIMITS\n"
              . "upload_max_filesize = 64M\n"
              . "post_max_size = 64M\n"
              . "memory_limit = 128M\n"
              . "max_execution_time = 120\n", LOCK_EX);
        }

        // Publish crawler-facing files immediately. A new site must not require
        // a later Global Configuration save before robots.txt, llms.txt, and
        // security.txt exist or before the sitemap cache starts clean.
        require_once __DIR__ . '/core/site-files.php';
        try {
            $site_file_result = snapsmack_reconcile_site_files($pdo);
            foreach ($site_file_result['files'] as $site_file => $written) {
                if (!$written) $errors[] = "Could not write {$site_file} site file.";
            }
        } catch (\Throwable $e) {
            $errors[] = 'Could not generate crawler-facing site files: ' . htmlspecialchars($e->getMessage());
        }
    }

    // --- FETCH MODE-APPROPRIATE SKINS FROM SNAPSMACK.CA ---
    // Skins are no longer bundled in the release zip. The installer fetches the
    // correct skin(s) for the chosen install mode directly from snapsmack.ca.
    // Non-fatal: if the fetch fails, the site still installs — user can install
    // a skin from the Skin Gallery after logging in.
    $skin_fetch_results = [];
    $skin_fetch_warning = '';
    if (empty($errors)) {
        $install_mode_str = $_SESSION['site_mode'] ?? 'photoblog';
        $manifest_url = 'https://snapsmack.ca/install-manifest.php?mode=' . urlencode($install_mode_str);

        // FEDISTRUCTURE is incompatible install mode 4.0. The profile selects the
        // hub/spoke product skin inside that mode; it is never served as a blog.
        $install_profile_str = $_SESSION['distribution_profile'] ?? '';
        if ($install_profile_str !== '') {
            $manifest_url .= '&profile=' . urlencode($install_profile_str);
        }

        $manifest_json = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($manifest_url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'SnapSmack-Installer/' . $installer_version,
            ]);
            $manifest_json = curl_exec($ch);
            $mcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($mcode !== 200) $manifest_json = false;
        }

        if ($manifest_json) {
            $skin_manifest    = json_decode($manifest_json, true);
            $skins_to_install = $skin_manifest['skins'] ?? [];

            foreach ($skins_to_install as $skin_entry) {
                $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', $skin_entry['slug'] ?? '');
                $url  = $skin_entry['download_url'] ?? '';
                $sig  = $skin_entry['signature'] ?? '';
                if (!$slug || !$url) continue;

                // Download zip
                $zip_bytes = false;
                if (function_exists('curl_init')) {
                    $ch2 = curl_init($url);
                    curl_setopt_array($ch2, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_TIMEOUT        => 60,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_USERAGENT      => 'SnapSmack-Installer/' . $installer_version,
                    ]);
                    $zip_bytes = curl_exec($ch2);
                    $zcode     = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
                    if ($zcode !== 200 || strlen((string)$zip_bytes) < 500) $zip_bytes = false;
                }

                if ($zip_bytes === false) {
                    $skin_fetch_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Download failed'];
                    continue;
                }

                // Skins contain executable PHP templates. Never install one
                // unless its complete ZIP verifies against the release key.
                require_once __DIR__ . '/core/release-pubkey.php';
                $pub = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';
                if (!function_exists('sodium_crypto_sign_verify_detached')
                    || !preg_match('/^[a-f0-9]{128}$/i', $sig)
                    || !preg_match('/^[a-f0-9]{64}$/i', $pub)) {
                    $skin_fetch_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Missing signature verification support'];
                    continue;
                }
                try {
                    $signature_ok = sodium_crypto_sign_verify_detached(
                        sodium_hex2bin($sig),
                        $zip_bytes,
                        sodium_hex2bin($pub)
                    );
                } catch (Throwable $e) {
                    $signature_ok = false;
                }
                if (!$signature_ok) {
                    $skin_fetch_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Signature verification failed'];
                    continue;
                }

                // Write + extract
                $tmp = sys_get_temp_dir() . '/snapsmack-skin-' . $slug . '-' . time() . '.zip';
                file_put_contents($tmp, $zip_bytes);

                $zip = new ZipArchive();
                if ($zip->open($tmp) !== true) {
                    @unlink($tmp);
                    $skin_fetch_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Zip open failed'];
                    continue;
                }

                $unsafe_zip = false;
                for ($zi = 0; $zi < $zip->numFiles; $zi++) {
                    $entry = str_replace('\\', '/', (string)$zip->getNameIndex($zi));
                    $parts = explode('/', $entry);
                    if ($entry === '' || str_contains($entry, "\0") || str_starts_with($entry, '/')
                        || preg_match('/^[a-zA-Z]:\//', $entry) || in_array('..', $parts, true)) {
                        $unsafe_zip = true;
                        break;
                    }
                }
                if ($unsafe_zip) {
                    $zip->close();
                    @unlink($tmp);
                    $skin_fetch_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Unsafe path in ZIP archive'];
                    continue;
                }

                // Detect single wrapper folder
                $first   = $zip->getNameIndex(0);
                $wrapper = ($first !== false && substr($first, -1) === '/' && substr_count(rtrim($first, '/'), '/') === 0) ? $first : '';
                $staging = sys_get_temp_dir() . '/snapsmack-skin-stg-' . $slug . '-' . time();
                $zip->extractTo($staging);
                $zip->close();
                @unlink($tmp);

                $source = $staging;
                if ($wrapper) {
                    $inner = $staging . '/' . rtrim($wrapper, '/');
                    if (is_dir($inner) && file_exists($inner . '/manifest.json')) $source = $inner;
                }

                if (!file_exists($source . '/manifest.json')) {
                    _install_rmdir($staging);
                    $skin_fetch_results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'No manifest.json'];
                    continue;
                }

                $target = __DIR__ . '/skins/' . $slug;
                if (is_dir($target)) _install_rmdir($target);
                if (!@rename($source, $target)) {
                    _install_copy_dir($source, $target);
                }
                _install_rmdir($staging);

                $ok = file_exists($target . '/manifest.json');
                $skin_fetch_results[] = ['slug' => $slug, 'ok' => $ok, 'msg' => $ok ? 'Installed' : 'Extraction failed'];
            }
        } else {
            $skin_fetch_warning = 'Could not reach snapsmack.ca to fetch skins. Log in and install a skin from the Skin Gallery before your site goes live.';
        }

        // Check we have at least one working skin
        $any_skin = !empty(array_filter($skin_fetch_results, fn($r) => $r['ok']))
                    || is_dir(__DIR__ . '/skins/new-horizon')
                    || is_dir(__DIR__ . '/skins/50-shades-of-noah-grey');
        if (!$any_skin && !$skin_fetch_warning) {
            $skin_fetch_warning = 'No skins were installed. Log in and install a skin from the Skin Gallery before your site goes live.';
        }
        $_SESSION['skin_fetch_results'] = $skin_fetch_results;
        $_SESSION['skin_fetch_warning'] = $skin_fetch_warning;
    }

    // --- BREAK-GLASS CARD ---
    // Generate the one-use, site-bound recovery artifact while the installer
    // still has the newly-created administrator and database in hand. The card
    // itself lives only in this response; the site stores its public verifier.
    $break_glass_install_card  = null;
    $break_glass_install_error = '';
    if (empty($errors)) {
        try {
            require_once __DIR__ . '/core/break-glass.php';
            $admin_id = (int)$pdo->query(
                "SELECT id FROM `{$prefix}users`
                 WHERE user_role IN ('admin','administrator','owner')
                 ORDER BY id ASC LIMIT 1"
            )->fetchColumn();
            if ($admin_id < 1) {
                throw new RuntimeException('The new administrator could not be found.');
            }
            $break_glass_install_card = break_glass_generate($pdo, $admin_id);
        } catch (Throwable $e) {
            // Do not strand a fully-created site inside a half-deleted
            // installer. Finish honestly, block the normal login affordance
            // below, and direct the owner to create the card after 2FA enrolment.
            $break_glass_install_error = $e->getMessage();
            error_log('SnapSmack installer Break-Glass generation failed: ' . $e->getMessage());
        }
    }

    // --- FTP-FRIENDLY PERMISSIONS ---
    // chmod all files to 664 and directories to 775 so the FTP user can
    // overwrite any file after install, provided they share a group with
    // the web server user (www-data, apache, etc.).
    if (empty($errors)) {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iter as $item) {
            @chmod($item->getPathname(), $item->isDir() ? 0775 : 0664);
        }
        @chmod(__DIR__, 0775);
        @chmod(__DIR__ . '/core/db.php', 0644);
    }

    // --- SMACKBACK: Baseline from disk ---
    // Hash all monitored files post-extraction. Files on disk came from
    // an Ed25519-verified package, so this is a trusted baseline.
    if (empty($errors)) {
        require_once __DIR__ . '/core/smackback.php';
        // The active fresh installer owns its completion/self-delete response.
        smackback_init_from_disk(false);
    }

    // --- SELF-DELETE ---
    $self_deleted = false;
    if (empty($errors)) {
        @unlink($installer_state_path);
        $self_deleted = @unlink(__FILE__);
    }

    // If we got here with no errors, we're done
    if (empty($errors)) {
        $step = 'complete';
        // The completion response carries the only downloadable copy of the
        // Break-Glass Card. Never allow a browser/proxy cache to retain it.
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
}


// =====================================================================
// RECOVERY MODE STEP HANDLERS
// =====================================================================

// Recovery Step R2: SQL Dump Import
if ($recovery_mode && $step === 'r2' && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($errors)) {

    if ($has_existing_db) {
        // Existing DB — skip import, go straight to file restoration
        $_SESSION['recovery_db_ready'] = true;
        $step = 'r3';
    } else {
        // Need DB credentials first
        $db_host   = trim($_POST['db_host'] ?? 'localhost');
        $db_name   = trim($_POST['db_name'] ?? '');
        $db_user   = trim($_POST['db_user'] ?? '');
        $db_pass   = $_POST['db_pass'] ?? '';

        if (empty($db_name) || empty($db_user)) {
            $errors[] = 'Database name and username are required.';
            $step = 'r2';
        } else {
            try {
                $dsn = "mysql:host={$db_host};dbname={$db_name};charset=utf8mb4";
                $pdo = new PDO($dsn, $db_user, $db_pass, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]);

                $_SESSION['db_host']   = $db_host;
                $_SESSION['db_name']   = $db_name;
                $_SESSION['db_user']   = $db_user;
                $_SESSION['db_pass']   = $db_pass;

                // Import the SQL dump
                if (isset($_FILES['sql_dump']) && $_FILES['sql_dump']['error'] === UPLOAD_ERR_OK) {
                    require_once __DIR__ . '/core/recovery-engine.php';
                    $engine = new SnapSmackRecovery($pdo, __DIR__);
                    $result = $engine->importSqlDump($_FILES['sql_dump']['tmp_name']);

                    if (!empty($result['errors'])) {
                        $errors = array_merge($errors, array_slice($result['errors'], 0, 10));
                        $step = 'r2';
                    } else {
                        $_SESSION['recovery_db_ready'] = true;
                        $_SESSION['recovery_imported'] = $result['imported'];

                        // Generate db.php if it doesn't exist
                        if (!file_exists(__DIR__ . '/core/db.php')) {
                            $db_php = '<?php
/**
 * SNAPSMACK - Core Database Connection
 * ' . $installer_version_label . ' (generated by recovery)
 */

require_once __DIR__ . \'/constants.php\';

$host    = ' . var_export($db_host, true) . ';
$db      = ' . var_export($db_name, true) . ';
$user    = ' . var_export($db_user, true) . ';
$pass    = ' . var_export($db_pass, true) . ';
$charset = \'utf8mb4\';
$dsn = "mysql:host=$host;dbname=$db;charset=$charset";
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
try { $pdo = new PDO($dsn, $user, $pass, $options); } catch (\PDOException $e) { die("<div style=\'background:#200;color:#f99;padding:20px;border:1px solid red;font-family:monospace;\'><h3>DATABASE_LINK_FAILURE</h3>The connection to the data vault was interrupted.</div>"); }
';
                            @file_put_contents(__DIR__ . '/core/db.php', $db_php);
                            @chmod(__DIR__ . '/core/db.php', 0644);
                        }

                        // core/constants.php is shipped canonical and is NOT generated here (SECAUDIT 026,
                        // 2026-06-18 incident): a hand-built copy drifted, marker-less, and false-breached
                        // on first login. If the package's file is genuinely missing the package is broken;
                        // that surfaces on its own rather than being papered over with a bad copy. The dead
                        // installer constants template here was removed 2026-11-10.

                        $step = 'r3';
                    }
                } else {
                    $errors[] = 'Please upload a SQL dump file.';
                    $step = 'r2';
                }
            } catch (PDOException $e) {
                $errors[] = 'Database connection failed: ' . htmlspecialchars($e->getMessage());
                $step = 'r2';
            }
        }
    }
}

// Recovery Step R3 → R4: Execute file restoration
if ($recovery_mode && $step === 'r4' && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($errors)) {
    $image_mode = $_POST['image_mode'] ?? 'in_place';
    if (!in_array($image_mode, ['in_place', 'flat'], true)) {
        $image_mode = 'in_place';
    }
    $flat_path = trim($_POST['flat_path'] ?? '');

    // Sanitize flat path — no directory traversal
    $flat_path = str_replace(['..', "\0"], '', $flat_path);

    $_SESSION['recovery_image_mode'] = $image_mode;
    $_SESSION['recovery_flat_path']  = $flat_path;
    $step = 'r4_exec';
}

// =====================================================================
// HTML OUTPUT
// =====================================================================
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SNAPSMACK Installer</title>
    <style>
        /* --- INSTALLER THEME --- */
        /* Self-contained dark theme inspired by the SnapSmack admin panel. */
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            background: #0e0e0e;
            color: #d0d0d0;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, sans-serif;
            font-size: 15px;
            line-height: 1.6;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 40px 20px;
        }
        .installer {
            width: 100%;
            max-width: 640px;
        }
        h1 {
            font-size: 1.6rem;
            color: #a0ff90;
            letter-spacing: 2px;
            text-transform: uppercase;
            margin-bottom: 6px;
        }
        h1 span { color: #555; font-weight: 300; }
        .subtitle {
            color: #666;
            font-size: 0.85rem;
            margin-bottom: 40px;
            letter-spacing: 1px;
        }
        h2 {
            font-size: 1.1rem;
            color: #eee;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 1px solid #2a2a2a;
        }
        .step-indicator {
            display: flex;
            gap: 8px;
            margin-bottom: 30px;
        }
        .step-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: #2a2a2a;
        }
        .step-dot.active { background: #a0ff90; }
        .step-dot.done { background: #4a7a40; }

        /* --- FORMS --- */
        label {
            display: block;
            color: #999;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-bottom: 4px;
            margin-top: 16px;
        }
        label:first-of-type { margin-top: 0; }
        .pass-wrap { display: flex; gap: 8px; align-items: stretch; }
        .pass-wrap input { flex: 1; }
        .pass-toggle {
            background: #1a1a1a; border: 1px solid #333; color: #666;
            font-size: 0.75rem; font-weight: 700; letter-spacing: 1px;
            padding: 0 12px; cursor: pointer; white-space: nowrap;
        }
        .pass-toggle:hover { color: #a0ff90; border-color: #a0ff90; }
        input[type="text"],
        input[type="password"],
        input[type="email"] {
            width: 100%;
            padding: 10px 12px;
            background: #1a1a1a;
            border: 1px solid #333;
            color: #eee;
            font-size: 0.95rem;
            font-family: monospace;
            border-radius: 3px;
        }
        input:focus {
            outline: none;
            border-color: #a0ff90;
        }
        .hint {
            color: #555;
            font-size: 0.78rem;
            margin-top: 3px;
        }

        /* --- BUTTONS --- */
        button, .btn {
            display: inline-block;
            padding: 12px 30px;
            background: #a0ff90;
            color: #0e0e0e;
            border: none;
            font-size: 0.9rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
            cursor: pointer;
            border-radius: 3px;
            margin-top: 28px;
        }
        button:hover, .btn:hover { background: #c0ffb0; }
        button:disabled {
            background: #333;
            color: #666;
            cursor: not-allowed;
        }

        /* --- CHECK LIST --- */
        .check-list { list-style: none; margin: 20px 0; }
        .check-list li {
            padding: 8px 0;
            border-bottom: 1px solid #1a1a1a;
            display: flex;
            justify-content: space-between;
        }
        .pass { color: #a0ff90; }
        .fail { color: #ff6b6b; }
        .warn { color: #ffd866; }

        /* --- MESSAGES --- */
        .error-box {
            background: #2a0a0a;
            border: 1px solid #ff6b6b;
            color: #ff9999;
            padding: 14px 18px;
            margin-bottom: 20px;
            border-radius: 3px;
            font-size: 0.9rem;
        }
        .success-box {
            background: #0a2a0a;
            border: 1px solid #a0ff90;
            color: #c0ffb0;
            padding: 14px 18px;
            margin-bottom: 20px;
            border-radius: 3px;
            font-size: 0.9rem;
        }
        .warn-box {
            background: #2a2200;
            border: 1px solid #ffd866;
            color: #ffe088;
            padding: 14px 18px;
            margin-bottom: 20px;
            border-radius: 3px;
            font-size: 0.9rem;
        }

        /* --- EDITION CHOOSER --- */
        .install-mode-cards {
            display: flex;
            flex-direction: column;
            gap: 12px;
            margin: 20px 0 28px;
        }
        .install-mode-card {
            cursor: pointer;
        }

        .install-mode-card input[type="radio"] {
            position: absolute;
            opacity: 0;
            width: 0;
            height: 0;
        }
        .install-mode-card-inner {
            border: 2px solid #2a2a2a;
            border-radius: 4px;
            padding: 18px 20px;
            transition: border-color 0.15s, background 0.15s;
            background: #0d0d0d;
            display: flex;
            align-items: flex-start;
            gap: 20px;
        }
        .install-mode-card input[type="radio"]:checked + .install-mode-card-inner {
            border-color: #a0ff90;
            background: #081a08;
        }
        .install-mode-card:hover .install-mode-card-inner {
            border-color: #444;
        }
        /* SS-1197: a mode that is shown but not offered. It must not look
           clickable, because a card that looks selectable and does nothing
           reads as a broken installer rather than an unfinished feature. */
        .install-mode-card-unavailable {
            cursor: default;
            opacity: 0.45;
        }
        .install-mode-card-unavailable:hover .install-mode-card-inner {
            border-color: #2a2a2a;
        }
        .install-mode-soon {
            font-size: 0.7rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            border: 1px solid #555;
            border-radius: 3px;
            padding: 2px 6px;
            margin-left: 10px;
            vertical-align: middle;
            white-space: nowrap;
        }
        .install-mode-version {
            font-size: 2rem;
            font-weight: 700;
            color: #a0ff90;
            line-height: 1;
            min-width: 48px;
            padding-top: 2px;
        }

        .install-mode-body {
            flex: 1;
        }
        .install-mode-name {
            font-size: 1rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            margin-bottom: 6px;
            color: #eee;
        }
        .install-mode-desc {
            font-size: 0.85rem;
            color: #888;
            line-height: 1.5;
        }

        /* --- TABLE LIST --- */
        .table-list {
            list-style: none;
            margin: 10px 0 20px 0;
            columns: 2;
        }
        .table-list li {
            padding: 3px 0;
            font-family: monospace;
            font-size: 0.85rem;
            color: #a0ff90;
        }
        .table-list li::before {
            content: '+ ';
            color: #4a7a40;
        }

        /* --- COMPLETION --- */
        .complete-box {
            text-align: center;
            padding: 40px 20px;
        }
        .complete-box h2 {
            color: #a0ff90;
            border: none;
            font-size: 1.4rem;
        }
        .complete-box p { margin: 10px 0; }
        .complete-box a {
            display: inline-block;
            margin-top: 24px;
            padding: 14px 40px;
            background: #a0ff90;
            color: #0e0e0e;
            text-decoration: none;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
            border-radius: 3px;
        }
        .complete-box a:hover { background: #c0ffb0; }

        /* --- INLINE STYLES MOVED TO CLASSES --- */
        .install-desc-note {
            color: #888;
            margin-bottom: 20px;
        }
        .install-divider-label {
            margin-top: 28px;
            padding-top: 16px;
            border-top: 1px solid #2a2a2a;
        }
        .install-file-input {
            color: #ccc;
        }
        .install-recovery-note {
            color: #888;
            margin-bottom: 20px;
        }
        .install-image-count-label {
            color: #888;
            margin-bottom: 20px;
        }
        .install-count-highlight {
            color: #a0ff90;
        }
        .install-radio-label {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-top: 20px;
            cursor: pointer;
        }
        .install-radio-input {
            margin-top: 4px;
        }
        .install-radio-text {
            color: #eee;
        }
        .install-flat-path-label {
            margin-top: 16px;
        }
        /* The password-match hint and the Break-Glass gate. These were set from
           JavaScript as element.style; the JavaScript moved to its own file and
           the appearance belongs here. */
        .hint--ok  { color: #a0ff90; }
        .hint--bad { color: #ff6b6b; }
        #install-login-link { pointer-events: none; opacity: .35; }
        #install-login-link.is-armed { pointer-events: auto; opacity: 1; }
    </style>
    <?php // Installer form helpers, extracted to their own file 29 October 2026
          // (SS-1041): the SHOW/HIDE password toggles, the password-match check and
          // the Break-Glass gate. Wired by data attribute, so no onclick= either. ?>
    <script src="assets/js/ss-password-fields.js" defer></script>
    <script src="assets/js/ss-install-forms.js" defer></script>
</head>
<body>
<div class="installer">

    <h1>SNAPSMACK <span>INSTALLER</span></h1>
    <p class="subtitle"><?php echo $installer_version_label; ?></p>

    <?php
    // --- STEP DOTS ---
    // Visual steps: 1=Env Check, 2=Edition, 3=Database, 4=Admin, 5=Security, 6=Done
    // Internal step 3 (schema) is processing-only and skips straight to 4.
    // Visual mapping: 1→1, 1b→2, 2→3, 3→3, 4/4b→4, secopt→5, complete→done
    $total_steps = $recovery_mode ? 3 : 6;
    if ($step === 'complete') {
        $current_num = $total_steps + 1; // all dots "done"
    } elseif ($recovery_mode) {
        $recovery_map = ['r2' => 1, 'r3' => 2, 'r4' => 3, 'r4_exec' => 3];
        $current_num = $recovery_map[$step] ?? 1;
    } elseif ($step === '1b' || $step === 'greymatter') {
        $current_num = 2;
    } elseif ($step === 2) {
        $current_num = 3;
    } elseif ($step === 3) {
        $current_num = 3;
    } elseif ($step === 4 || $step === '4b') {
        $current_num = 4;
    } elseif ($step === 'secopt') {
        $current_num = 5;
    } elseif (is_int($step) && $step >= 4) {
        $current_num = $step;
    } else {
        $current_num = is_int($step) ? $step : 1; // 1→1
    }
    echo '<div class="step-indicator">';
    for ($i = 1; $i <= $total_steps; $i++) {
        if ($i < $current_num) echo '<div class="step-dot done"></div>';
        elseif ($i == $current_num) echo '<div class="step-dot active"></div>';
        else echo '<div class="step-dot"></div>';
    }
    echo '</div>';
    ?>

    <?php if (!empty($errors)): ?>
        <div class="error-box">
            <?php foreach ($errors as $e): ?>
                <div><?php echo htmlspecialchars($e); ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // STEP 0: Security Advice ?>
    <?php // ============================================================= ?>
    <?php if ($step === 0): ?>
        <h2>Before You Begin</h2>
        <div style="background:#1a1a1a;border:1px solid #333;border-radius:6px;padding:28px 32px;max-width:640px;margin:0 auto;">

            <h3 style="margin:0 0 18px;font-size:1rem;letter-spacing:.08em;text-transform:uppercase;color:#e0e0e0;">&#128274; Use a Strong, Unique Password</h3>
            <p style="margin:0 0 14px;line-height:1.65;color:#aaa;">Your SNAPSMACK admin password should be <strong style="color:#ddd;">unique to this site</strong> — never reused from another account. If one site gets compromised, reused passwords expose everything else.</p>
            <p style="margin:0 0 20px;line-height:1.65;color:#aaa;">The easiest way to manage multiple strong passwords is a password manager. <a href="https://bitwarden.com" target="_blank" rel="noopener noreferrer" style="color:#7ec8e3;">Bitwarden</a> is free, open source, and works across all your devices.</p>

            <h3 style="margin:0 0 18px;font-size:1rem;letter-spacing:.08em;text-transform:uppercase;color:#e0e0e0;">&#128272; Consider a Passphrase</h3>
            <p style="margin:0 0 20px;line-height:1.65;color:#aaa;">A passphrase — four or more random words strung together — is both strong and memorable. <a href="https://xkcd.com/936/" target="_blank" rel="noopener noreferrer nofollow" style="color:#7ec8e3;">Here&rsquo;s why it works.</a></p>

            <h3 style="margin:0 0 18px;font-size:1rem;letter-spacing:.08em;text-transform:uppercase;color:#e0e0e0;">&#128241; Set Up Two-Factor Authentication</h3>
            <p style="margin:0 0 24px;line-height:1.65;color:#aaa;">Once your install is done, head to <strong style="color:#ddd;">Two-Factor Auth</strong> in your admin sidebar and set up TOTP 2FA with an app like Bitwarden Authenticator, Aegis (Android), or any standard TOTP app. It takes two minutes and makes brute-force attacks useless.</p>

            <form method="POST">
                <input type="hidden" name="step" value="1">
                <button type="submit" style="background:#4caf50;color:#fff;border:none;padding:12px 32px;font-size:0.9rem;letter-spacing:.1em;text-transform:uppercase;cursor:pointer;border-radius:4px;">Got It &mdash; Start Installation &rarr;</button>
            </form>
        </div>

    <?php // STEP 1: Environment Check ?>
    <?php // ============================================================= ?>
    <?php elseif ($step === 1): ?>
        <h2>Step 1 — Environment Check</h2>

        <?php
        $checks = [];
        $all_pass = true;

        // PHP Version
        // The hard refusal at the top of this file already stopped anything
        // below the minimum, so this row is here to be seen, not to decide.
        $php_ok = version_compare(PHP_VERSION, INSTALL_PHP_MINIMUM, '>=');
        $checks[] = ['PHP Version (' . PHP_VERSION . ')', $php_ok, 'Requires ' . INSTALL_PHP_MINIMUM . '+'];
        if (!$php_ok) $all_pass = false;

        // PDO MySQL
        $pdo_ok = extension_loaded('pdo_mysql');
        $checks[] = ['PDO MySQL Extension', $pdo_ok, 'Required for database access'];
        if (!$pdo_ok) $all_pass = false;

        // GD Library
        $gd_ok = extension_loaded('gd');
        $checks[] = ['GD Library', $gd_ok, 'Required for image processing'];
        if (!$gd_ok) $all_pass = false;

        // EXIF
        $exif_ok = function_exists('exif_read_data');
        $checks[] = ['EXIF Support', $exif_ok, 'Required for reading photo metadata'];
        if (!$exif_ok) $all_pass = false;

        // Libsodium
        $sodium_ok = function_exists('sodium_crypto_sign_verify_detached');
        $checks[] = ['Libsodium', $sodium_ok, 'Required for verifying signed updates'];
        if (!$sodium_ok) $all_pass = false;

        // Write permissions
        $dirs_to_check = [
            '.' => 'Application root',
            'core' => 'core/',
        ];
        foreach ($dirs_to_check as $dir => $label) {
            $writable = is_writable(__DIR__ . '/' . $dir);
            $checks[] = ["Write: {$label}", $writable, ''];
            if (!$writable) $all_pass = false;
        }
        ?>

        <ul class="check-list">
        <?php foreach ($checks as $c): ?>
            <li>
                <span><?php echo $c[0]; ?></span>
                <span class="<?php echo $c[1] ? 'pass' : 'fail'; ?>">
                    <?php echo $c[1] ? 'PASS' : 'FAIL'; ?>
                </span>
            </li>
        <?php endforeach; ?>
        </ul>

        <?php if ($all_pass): ?>
            <form method="post">
                <input type="hidden" name="step" value="1b">
                <button type="submit">Continue</button>
            </form>
        <?php else: ?>
            <div class="error-box">One or more requirements are not met. Fix the issues above and reload this page.</div>
        <?php endif; ?>

    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // STEP 1b: Choose Edition ?>
    <?php // ============================================================= ?>
    <?php if ($step === '1b'): ?>
        <h2>What's your pleasure, Mr. Cotton?</h2>
        <p class="install-desc-note">(Choose wisely. This cannot be changed after installation.)</p>

        <form method="post">
            <input type="hidden" name="step" value="2">

            <div class="install-mode-cards">
                <?php if ($installer_is_fedistructure): ?>
                <label class="install-mode-card">
                    <input type="radio" name="distribution_profile" value="photo-challenge" checked>
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">SPOKE</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">PHOTOFRI.DAY</div>
                            <div class="install-mode-desc">A weekly, hashtag-qualified photo challenge. One actor follows participants and boosts their qualifying original single-image posts into followers' own feeds.</div>
                        </div>
                    </div>
                </label>
                <label class="install-mode-card">
                    <input type="radio" name="distribution_profile" value="daily-photo">
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">SPOKE</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">APHOTOEVERY.DAY</div>
                            <div class="install-mode-desc">A daily photo-discovery actor with configurable qualifying tags, boost cadence, entry limits, and public feed pages.</div>
                        </div>
                    </div>
                </label>
                <label class="install-mode-card">
                    <input type="radio" name="distribution_profile" value="mirror-project">
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">SPOKE</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">MIRRORPROJECT.FYI</div>
                            <div class="install-mode-desc">A Fediverse-only revival of the original Mirror Project. Share photographs of yourself—or anything else—captured in a reflective surface. Contributions are unlimited, with occasional themed challenges. The project actor discovers and boosts qualifying posts into followers' feeds.</div>
                        </div>
                    </div>
                </label>
                <label class="install-mode-card">
                    <input type="radio" name="distribution_profile" value="smackcast">
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">HUB</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">SMACKCAST</div>
                            <div class="install-mode-desc">The dedicated Fediverse relay service. Public-only fan-out, paced delivery, and relay administration on the shared FEDISTRUCTURE foundation.</div>
                        </div>
                    </div>
                </label>
                <?php else: ?>
                <label class="install-mode-card">
                    <input type="radio" name="site_mode" value="photoblog" checked>
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">1.0</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">SMACKONEOUT</div>
                            <div class="install-mode-desc">One image, one post, chronological, yours. The classic Pixelpost experience — the photoblogging format that defined the early web and quietly disappeared when the platforms took over. Solo image posting done the way it was always supposed to be done.</div>
                        </div>
                    </div>
                </label>
                <label class="install-mode-card">
                    <input type="radio" name="site_mode" value="carousel">
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">2.0</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">GRAMOFSMACK</div>
                            <div class="install-mode-desc">The 2016 Instagram experience — before the algorithm ate it. Multiple images per post, carousel layout, curated grid. Post up to 30 images at a time in carousel rows, panorama layout included. Your grid, your order, no Reels, no suggested posts, no one deciding what your followers see.</div>
                        </div>
                    </div>
                </label>
                <label class="install-mode-card">
                    <input type="radio" name="site_mode" value="smacktalk">
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">3.0</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">SMACKTALK</div>
                            <div class="install-mode-desc">For photographers who write. Longform photo essays, diary entries, personal narratives — writing and images at equal billing, the way the web was supposed to work before everything became a feed. No follower counts. No algorithm deciding who reads you. Just a blog, a domain you own, and a place to put words and pictures together the way you mean them.</div>
                        </div>
                    </div>
                </label>
                <?php /* SS-1197: SHOWN, NOT OFFERED. No input, so there is nothing
                         to post, nothing for Tab to land on and nothing for Space
                         to select; and not a <label>, so a click has no control to
                         activate either. It stays on the page because a new owner
                         deciding between modes should see what is coming, and
                         because quietly deleting the card would make the roadmap
                         less honest, not the installer safer. The only way to
                         re-enable it is to add it to install_selectable_site_modes(),
                         which is also what the server validates against. */ ?>
                <div class="install-mode-card install-mode-card-unavailable" aria-disabled="true">
                    <div class="install-mode-card-inner">
                        <div class="install-mode-version">4.0</div>
                        <div class="install-mode-body">
                            <div class="install-mode-name">SMACKTHEMUP <span class="install-mode-soon">Not available yet</span></div>
                            <div class="install-mode-desc">Build your public scrapbook, no fediverse. Publish photographs by dragging them from SNAP SLAPPER, organize and curate them with GYSS, moderate comments with SHOTS FIRED, and display them through any GRAMOFSMACK skin in a public three-across gallery-blog. Public web pages, desktop publishing, and no social network to join.</div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <button type="submit">Continue</button>
        </form>

    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // STEP 2: Database Configuration ?>
    <?php // ============================================================= ?>
    <?php if ($step === 'greymatter'): ?>
        <h2>SMACKTALK interface</h2>
        <p>You can change this later in Configuration under Site Identity &amp; Branding.</p>
        <form method="post">
            <input type="hidden" name="step" value="greymatter">
            <div class="install-mode-grid">
                <label class="install-mode-card">
                    <input type="radio" name="greymatter_mode" value="0" checked>
                    <span class="install-mode-card-inner"><span class="install-mode-name">SNAPSMACK default interface</span></span>
                </label>
                <label class="install-mode-card">
                    <input type="radio" name="greymatter_mode" value="1">
                    <span class="install-mode-card-inner"><span class="install-mode-name">Throwback: Greymatter colour scheme + greycodes in the editor</span></span>
                </label>
            </div>
            <button type="submit">Continue</button>
        </form>
    <?php endif; ?>
    <?php if ($step === 2): ?>
        <h2>Step 3 — Database Configuration</h2>
        <p class="install-desc-note">Enter the database credentials from your hosting control panel. The database must already exist.</p>

        <form method="post">
            <input type="hidden" name="step" value="2">
            <?php if ($installer_is_fedistructure): ?>
            <?php // Belt-and-suspenders: carry the FEDISTRUCTURE profile chosen on the
                  // edition (1b) screen THROUGH the DB form so the gate never depends on
                  // session persistence alone. The step-2 handler reads POST first, then
                  // session — this makes the POST path self-sufficient. ?>
            <input type="hidden" name="distribution_profile" value="<?php echo htmlspecialchars($_SESSION['distribution_profile'] ?? 'photo-challenge'); ?>"><?php endif; ?>

            <label for="db_host">Database Host</label>
            <input type="text" id="db_host" name="db_host" value="<?php echo htmlspecialchars($_POST['db_host'] ?? 'localhost'); ?>">
            <div class="hint">Usually "localhost" on shared hosting</div>

            <label for="db_name">Database Name</label>
            <input type="text" id="db_name" name="db_name" value="<?php echo htmlspecialchars($_POST['db_name'] ?? ''); ?>" autofocus>

            <label for="db_user">Database Username</label>
            <input type="text" id="db_user" name="db_user" value="<?php echo htmlspecialchars($_POST['db_user'] ?? ''); ?>">

            <label for="db_pass">Database Password</label>
            <div class="pass-wrap">
                <input type="password" id="db_pass" name="db_pass" autocomplete="current-password">
                <button type="button" class="pass-toggle" data-toggle-pass="db_pass">SHOW</button>
            </div>

            <label for="db_prefix">Table Prefix</label>
            <input type="text" id="db_prefix" name="db_prefix" value="<?php echo htmlspecialchars($_POST['db_prefix'] ?? 'snap_'); ?>">
            <div class="hint">Letters, numbers, underscores only. Default: snap_</div>

            <button type="submit">Test Connection &amp; Continue</button>
        </form>

    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // STEP 3: Schema Created — Show Results + Admin User Form ?>
    <?php // ============================================================= ?>
    <?php if ($step === 4 && !isset($_POST['admin_user'])): ?>
        <h2>Step 4 — Database Created</h2>

        <div class="success-box">All tables created successfully.</div>

        <ul class="table-list">
        <?php foreach ($_SESSION['tables_created'] ?? [] as $t): ?>
            <li><?php echo htmlspecialchars($t); ?></li>
        <?php endforeach; ?>
        </ul>

        <form method="post">
            <input type="hidden" name="step" value="4b">
            <button type="submit">Continue</button>
        </form>

    <?php endif; ?>

    <?php if ($step === '4b' || ($step === 4 && isset($_POST['admin_user']))): ?>
        <h2>Step 5 — Your Site &amp; Admin Account</h2>

        <form method="post">
            <input type="hidden" name="step" value="4">

            <label for="site_name">Site Name</label>
            <input type="text" id="site_name" name="site_name" value="<?php echo htmlspecialchars($_POST['site_name'] ?? ''); ?>" autofocus>
            <div class="hint">The name of your photo blog. Shown in the header and browser tab.</div>

            <label for="site_tagline">Tagline</label>
            <input type="text" id="site_tagline" name="site_tagline" value="<?php echo htmlspecialchars($_POST['site_tagline'] ?? ''); ?>">
            <div class="hint">Optional. A short description or subtitle.</div>

            <label for="site_url">Site URL</label>
            <input type="text" id="site_url" name="site_url" value="<?php echo htmlspecialchars($_POST['site_url'] ?? ((snap_is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/'))); ?>" placeholder="https://example.com">
            <div class="hint">The full URL to your SNAPSMACK site. No trailing slash.</div>

            <label for="admin_user" class="install-divider-label">Admin Username</label>
            <input type="text" id="admin_user" name="admin_user" value="<?php echo htmlspecialchars($_POST['admin_user'] ?? ''); ?>">

            <label for="admin_email">Admin Email</label>
            <input type="email" id="admin_email" name="admin_email" value="<?php echo htmlspecialchars($_POST['admin_email'] ?? ''); ?>">

            <label for="admin_pass">Password</label>
            <div class="pass-wrap">
                <input type="password" id="admin_pass" name="admin_pass" autocomplete="new-password">
                <button type="button" class="pass-toggle" data-toggle-pass="admin_pass">SHOW</button>
            </div>
            <div class="hint">Minimum 12 characters. Length is security.</div>

            <label for="admin_pass2">Confirm Password</label>
            <div class="pass-wrap">
                <input type="password" id="admin_pass2" name="admin_pass2" autocomplete="new-password">
                <button type="button" class="pass-toggle" data-toggle-pass="admin_pass2">SHOW</button>
            </div>
            <div id="pass-match-msg" class="hint" hidden></div>

            <button type="submit" id="btn-finish">Create Account &amp; Continue &rarr;</button>
        </form>

    <?php endif; ?>


    <?php // Step 4 validation error re-display is handled by the combined 4b block above ?>


    <?php // ============================================================= ?>
    <?php // STEP 6: Security Opt-In (SmackBack + SmackAttack) ?>
    <?php // Non-blocking. Every box pre-checked. Submits step=5 to finish. ?>
    <?php // ============================================================= ?>
    <?php if ($step === 'secopt'): ?>
        <h2>Step 6 — Security &amp; Community</h2>
        <p style="color:#aaa;max-width:640px;margin:0 auto 8px;line-height:1.65;">Recommended — leave these on. SNAPSMACK works best as a network, not an island.</p>
        <p style="color:#777;max-width:640px;margin:0 auto 22px;font-size:.88rem;line-height:1.65;">Everything here can be changed later in <strong style="color:#999;">SmackBack</strong> and <strong style="color:#999;">Settings</strong>.</p>

        <form method="post" style="max-width:640px;margin:0 auto;text-align:left;">
            <input type="hidden" name="step" value="5">

            <!-- SmackBack -->
            <div style="background:#1a1a1a;border:1px solid #333;border-radius:6px;padding:22px 26px;margin-bottom:18px;">
                <label style="display:flex;align-items:flex-start;gap:12px;cursor:pointer;margin:0;">
                    <input type="checkbox" name="smackback_enabled" value="1" checked style="margin-top:4px;flex-shrink:0;">
                    <span>
                        <strong style="color:#e0e0e0;display:block;margin-bottom:4px;">SmackBack &mdash; File Integrity Monitoring</strong>
                        <span style="color:#999;font-size:.9rem;line-height:1.6;">Hashes your PHP, CSS, and JS and re-checks them on admin login to catch tampering from a compromised FTP account. <strong style="color:#bbb;">All alerts stay on this server &mdash; nothing leaves the box.</strong></span>
                    </span>
                </label>
            </div>

            <!-- SmackAttack -->
            <div style="background:#1a1a1a;border:1px solid #333;border-radius:6px;padding:22px 26px;margin-bottom:18px;">
                <strong style="color:#e0e0e0;display:block;margin-bottom:6px;">SmackAttack &mdash; Network Alerts</strong>
                <p style="color:#777;font-size:.85rem;line-height:1.6;margin:0 0 16px;"><strong style="color:#999;">We&rsquo;re stronger together.</strong> Every install that shares breach signals makes the whole network harder to hit. When one site spots an attack pattern, every opted-in site gets warned &mdash; including yours.</p>

                <label style="display:flex;align-items:flex-start;gap:12px;cursor:pointer;margin:0 0 16px;">
                    <input type="checkbox" name="network_alert_receive" value="1" checked style="margin-top:4px;flex-shrink:0;">
                    <span><strong style="color:#ddd;">Receive network warnings</strong><span style="color:#999;font-size:.9rem;display:block;line-height:1.6;">Show Smack Central alerts in your admin panel when something hits the network. Poll-only &mdash; sends nothing.</span></span>
                </label>

                <label style="display:flex;align-items:flex-start;gap:12px;cursor:pointer;margin:0 0 16px;">
                    <input type="checkbox" name="network_alert_send" value="1" checked style="margin-top:4px;flex-shrink:0;">
                    <span><strong style="color:#ddd;">Contribute breach reports</strong><span style="color:#999;font-size:.9rem;display:block;line-height:1.6;">Share breach indicators with the network so other installs get protected too. This is how the network gets smarter &mdash; each install that contributes makes the signal cleaner for everyone.</span></span>
                </label>

                <label style="display:flex;align-items:flex-start;gap:12px;cursor:pointer;margin:0;">
                    <input type="checkbox" name="network_alert_push_enabled" value="1" checked style="margin-top:4px;flex-shrink:0;">
                    <span><strong style="color:#ddd;">Immediate breach push</strong><span style="color:#999;font-size:.9rem;display:block;line-height:1.6;">Get pushed alerts the moment a coordinated breach is detected, instead of waiting for the next poll.</span></span>
                </label>

                <div style="margin-top:18px;padding:12px 16px;background:#111;border-left:3px solid #cc9900;font-size:.82rem;line-height:1.75;color:#999;">
                    <strong style="color:#ddd;display:block;margin-bottom:4px;">&#9432; What gets shared</strong>
                    Reports contain site name, server IP, affected file paths, timestamps, and SHA-256 hashes. No visitor data, no post content. Immediate push additionally transmits your site URL and site name and stores a locally-generated push token at Smack Central. You can change or revoke any of this later in SmackBack.
                </div>
            </div>

            <!-- Community Forum -->
            <?php if (!$installer_is_fedistructure): ?>
            <div style="background:#1a1a1a;border:1px solid #333;border-radius:6px;padding:22px 26px;margin-bottom:22px;">
                <label style="display:flex;align-items:flex-start;gap:12px;cursor:pointer;margin:0;">
                    <input type="checkbox" name="forum_enabled" value="1" checked style="margin-top:4px;flex-shrink:0;">
                    <span>
                        <strong style="color:#e0e0e0;display:block;margin-bottom:4px;">Community Forum &mdash; SNAPSMACK Hub</strong>
                        <span style="color:#999;font-size:.9rem;line-height:1.6;">Connects your admin panel to the SNAPSMACK community forum at Smack Central. This is the primary way we share news, updates, tips, and security notices &mdash; one post reaches every connected install at once, which is far more reliable than email. <strong style="color:#bbb;">We strongly recommend leaving this on</strong> so you don&rsquo;t miss anything important.</span>
                    </span>
                </label>
            </div>
            <?php endif; ?>

            <!-- AI cost responsibility — OFF by default; not pre-checked (liability acceptance must be a deliberate choice) -->
            <div style="background:#1a1a1a;border:1px solid #4a3a00;border-radius:6px;padding:22px 26px;margin-bottom:22px;">
                <strong style="color:#e0e0e0;display:block;margin-bottom:6px;">AI Features &mdash; Off by Default</strong>
                <p style="color:#777;font-size:.85rem;line-height:1.6;margin:0 0 16px;">SNAPSMACK&rsquo;s optional AI helpers use <strong style="color:#999;">your own</strong> third-party API key (Claude, Gemini, or OpenAI). Those services bill <strong style="color:#bbb;">per use</strong> &mdash; an uncapped key can run up a real bill. AI stays disabled until you accept responsibility.</p>
                <p style="color:#999;font-size:.85rem;line-height:1.6;margin:0;">You&rsquo;ll enable AI <strong style="color:#bbb;">after install</strong> from <strong style="color:#bbb;">Settings &rarr; AI</strong>. Turning it on is a <strong style="color:#bbb;">signed action</strong> &mdash; it requires your password and authenticator code so the cost-responsibility acceptance is recorded and auditable. (Set up two-factor first if you haven&rsquo;t.)</p>
            </div>

            <button type="submit" style="background:#4caf50;color:#fff;border:none;padding:12px 32px;font-size:.9rem;letter-spacing:.1em;text-transform:uppercase;cursor:pointer;border-radius:4px;">Finish Installation &rarr;</button>
        </form>
    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // COMPLETE ?>
    <?php // ============================================================= ?>
    <?php if ($step === 'complete'): ?>
        <div class="complete-box">
            <h2>INSTALLATION COMPLETE</h2>
            <p>SNAPSMACK <?php echo $installer_version_label; ?> is ready.</p>

            <?php /* SS-1076, acceptance point 3. The track decides what this
            site will ever be OFFERED, and until now nothing anywhere stated
            it -- which is how a wrong value could sit unnoticed for weeks.
            Said once, in plain words, at the only moment the operator is
            certainly looking. */ ?>
            <p class="dim">This site follows the
                <strong><?php echo (function_exists('updater_track_for_version')
                    && updater_track_for_version($installer_version) === 'dev')
                    ? 'BITCHIN&rsquo; (dev)' : 'BORING (stable)'; ?></strong>
                update track, because that is the package it was installed from.
                You can change it later in Settings.</p>

            <?php if (!empty($skin_warning)): ?>
                <div class="warn-box"><?php echo $skin_warning; ?></div>
            <?php endif; ?>

            <?php if (!$self_deleted): ?>
                <div class="warn-box">
                    <strong>Security Warning:</strong> Could not delete install.php automatically.
                    Delete this file from your server manually before doing anything else.
                </div>
            <?php else: ?>
                <div class="success-box">install.php has been deleted automatically.</div>
            <?php endif; ?>

            <?php if (!empty($break_glass_install_card)): ?>
                <div class="warn-box" style="margin-top:20px;text-align:left;">
                    <strong>Save your Break-Glass Card before logging in.</strong><br>
                    This signed, site-bound file is the recovery hatch if your password,
                    authenticator, and recovery codes are all gone. SNAPSMACK does not keep
                    another copy. Store it offline and never reveal which site it opens.
                </div>
                <p>
                    <a id="break-glass-download"
                       download="<?php echo htmlspecialchars($break_glass_install_card['filename']); ?>"
                       href="data:application/octet-stream;base64,<?php echo base64_encode($break_glass_install_card['contents']); ?>">
                        DOWNLOAD BREAK-GLASS CARD
                    </a>
                </p>
                <label style="display:block;margin:18px auto;max-width:520px;text-align:left;color:#ccc;">
                    <input type="checkbox" id="break-glass-saved" disabled>
                    I downloaded the card and put it somewhere offline.
                </label>
                <a href="snap-in" id="install-login-link">Log In</a>
            <?php else: ?>
                <div class="warn-box">
                    <strong>The required Break-Glass Card was not generated.</strong><br>
                    <?php echo htmlspecialchars($break_glass_install_error ?: 'Unknown generation error.'); ?>
                    Log in, enrol 2FA, and download the automatically generated card before
                    treating recovery setup as complete.
                </div>
                <a href="snap-in">Log In to Finish Recovery Setup</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // RECOVERY: Step R1 — Mode Selection ?>
    <?php // ============================================================= ?>
    <?php if ($recovery_mode && $step === 1): ?>
        <h2>Recovery Mode</h2>
        <div class="warn-box">
            You are restoring an existing SNAPSMACK installation. This process will use your
            database records to verify and relocate image files, regenerate missing thumbnails,
            and compute integrity checksums.
        </div>

        <?php if ($has_existing_db): ?>
            <div class="success-box">
                Existing database connection found. Your data is intact — proceeding to file restoration.
            </div>
            <form method="post">
                <input type="hidden" name="step" value="r3">
                <input type="hidden" name="mode" value="recovery">
                <button type="submit">Continue to File Restoration</button>
            </form>
        <?php else: ?>
            <p class="install-recovery-note">No existing database found. You'll need to provide credentials and a SQL dump file.</p>
            <form method="post">
                <input type="hidden" name="step" value="r2">
                <input type="hidden" name="mode" value="recovery">
                <button type="submit">Begin Recovery</button>
            </form>
        <?php endif; ?>

    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // RECOVERY: Step R2 — Database Credentials + SQL Import ?>
    <?php // ============================================================= ?>
    <?php if ($recovery_mode && $step === 'r2'): ?>
        <h2>Recovery — Database &amp; SQL Import</h2>
        <p class="install-recovery-note">Enter your database credentials and upload the SQL dump from your backup.</p>

        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="step" value="r2">
            <input type="hidden" name="mode" value="recovery">

            <label for="db_host">Database Host</label>
            <input type="text" id="db_host" name="db_host" value="<?php echo htmlspecialchars($_POST['db_host'] ?? 'localhost'); ?>">

            <label for="db_name">Database Name</label>
            <input type="text" id="db_name" name="db_name" value="<?php echo htmlspecialchars($_POST['db_name'] ?? ''); ?>" autofocus>

            <label for="db_user">Database Username</label>
            <input type="text" id="db_user" name="db_user" value="<?php echo htmlspecialchars($_POST['db_user'] ?? ''); ?>">

            <label for="db_pass">Database Password</label>
            <div class="pass-wrap">
                <input type="password" id="db_pass" name="db_pass" autocomplete="current-password">
                <button type="button" class="pass-toggle" data-toggle-pass="db_pass">SHOW</button>
            </div>

            <label for="sql_dump" class="install-divider-label">SQL Dump File</label>
            <input type="file" id="sql_dump" name="sql_dump" accept=".sql" class="install-file-input">
            <div class="hint">The .sql file from Backup &amp; Recovery → Full Database export.</div>

            <button type="submit">Import &amp; Continue</button>
        </form>

    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // RECOVERY: Step R3 — Image Source Selection ?>
    <?php // ============================================================= ?>
    <?php if ($recovery_mode && $step === 'r3'): ?>
        <h2>Recovery — Locate Image Files</h2>

        <?php if (!empty($_SESSION['recovery_imported'])): ?>
            <div class="success-box">SQL dump imported successfully (<?php echo $_SESSION['recovery_imported']; ?> statements executed).</div>
        <?php endif; ?>

        <?php
        // Show a quick count of what's in the database
        try {
            $img_count = $pdo->query("SELECT COUNT(*) FROM snap_images")->fetchColumn();
            $asset_count = 0;
            try { $asset_count = $pdo->query("SELECT COUNT(*) FROM snap_assets")->fetchColumn(); } catch (Exception $e) {}
        } catch (Exception $e) { $img_count = '?'; }
        ?>
        <p class="install-image-count-label">
            Found <strong class="install-count-highlight"><?php echo $img_count; ?></strong> image records
            <?php if ($asset_count > 0): ?> and <strong class="install-count-highlight"><?php echo $asset_count; ?></strong> media assets<?php endif; ?>
            in the database.
        </p>

        <form method="post">
            <input type="hidden" name="step" value="r4">
            <input type="hidden" name="mode" value="recovery">

            <label class="install-radio-label">
                <input type="radio" name="image_mode" value="in_place" checked class="install-radio-input">
                <div>
                    <strong class="install-radio-text">Images are already in the correct directory structure</strong>
                    <div class="hint">Files are in <code>img_uploads/YYYY/MM/</code> with thumbs in subdirectories. Just verify and regenerate missing thumbs.</div>
                </div>
            </label>

            <label class="install-radio-label">
                <input type="radio" name="image_mode" value="flat" class="install-radio-input">
                <div>
                    <strong class="install-radio-text">All images are in one flat folder</strong>
                    <div class="hint">All image files were dumped into a single directory. The recovery engine will use the database paths to sort them into the correct <code>img_uploads/YYYY/MM/</code> structure.</div>
                </div>
            </label>

            <label for="flat_path" class="install-flat-path-label">Flat folder path (relative to site root)</label>
            <input type="text" id="flat_path" name="flat_path" placeholder="e.g. recovery/ or img_dumps/" value="">
            <div class="hint">Only needed if you selected "flat folder" above.</div>

            <button type="submit">Begin Restoration</button>
        </form>

    <?php endif; ?>


    <?php // ============================================================= ?>
    <?php // RECOVERY: Step R4 — Execute Restoration (streaming) ?>
    <?php // ============================================================= ?>
    <?php if ($recovery_mode && $step === 'r4_exec'): ?>
        <?php
        // Close the installer HTML wrapper and stream recovery progress directly
        echo '</div></body></html>';

        // Begin streaming output
        header('Content-Type: text/html; charset=utf-8');
        echo "<!DOCTYPE html><html><head><title>SNAPSMACK Recovery</title>";
        echo "<style>body{background:#0e0e0e;color:#ccc;font-family:monospace;padding:30px;font-size:13px;line-height:1.7;}";
        echo ".success{color:#39FF14;} .info{color:#00bfff;} .warn{color:#ffaa00;} .error{color:#ff6b6b;}";
        echo "h2{color:#a0ff90;letter-spacing:2px;} h3{color:#eee;margin-top:24px;} hr{border-color:#333;margin:16px 0;}";
        echo ".summary{background:#1a1a1a;border:1px solid #333;padding:14px;margin:10px 0;border-radius:4px;}";
        echo "a{color:#a0ff90;}</style></head><body>";
        echo "<h2>SNAPSMACK RECOVERY ENGINE</h2><hr>";
        flush();

        // Ensure we have a PDO connection
        if (!isset($pdo)) {
            if (file_exists(__DIR__ . '/core/db.php')) {
                require_once __DIR__ . '/core/db.php';
            } else {
                echo "<span class='error'>ERROR:</span> No database connection available.<br>";
                echo "</body></html>";
                exit;
            }
        }

        require_once __DIR__ . '/core/recovery-engine.php';
        $engine = new SnapSmackRecovery($pdo, __DIR__);

        $image_mode = $_SESSION['recovery_image_mode'] ?? 'in_place';
        $flat_path  = $_SESSION['recovery_flat_path'] ?? '';
        $flat_dir   = ($image_mode === 'flat' && !empty($flat_path)) ? __DIR__ . '/' . ltrim($flat_path, '/') : null;

        // 1. Ensure directory structure
        echo "<h3>PHASE 1: DIRECTORY STRUCTURE</h3>";
        $engine->ensureDirectories();
        echo "<span class='success'>OK:</span> Upload directories verified.<br>";
        flush();

        // 2. Restore image files
        echo "<h3>PHASE 2: IMAGE FILES</h3>";
        $img_result = $engine->restoreImages($flat_dir);
        echo "<div class='summary'>";
        echo "Restored: {$img_result['restored']} | Already in place: {$img_result['in_place']} | Missing: {$img_result['missing']}";
        // SS-1806: refused and blocked files are counted and listed, never silent.
        if (!empty($img_result['refused'])) echo " | Refused (not an admissible image): " . (int)$img_result['refused'];
        foreach (($img_result['errors'] ?? []) as $e) echo "<br>" . htmlspecialchars((string)$e);
        echo "</div>";
        flush();

        // 3. Regenerate thumbnails and compute checksums
        echo "<h3>PHASE 3: THUMBNAILS &amp; CHECKSUMS</h3>";
        $thumb_result = $engine->regenerateAndChecksum();
        echo "<div class='summary'>";
        echo "Regenerated: {$thumb_result['generated']} | Skipped: {$thumb_result['skipped']}";
        if (!empty($thumb_result['errors'])) {
            echo "<br>Errors: " . count($thumb_result['errors']);
        }
        echo "</div>";
        flush();

        // 4. Restore media assets
        echo "<h3>PHASE 4: MEDIA ASSETS</h3>";
        $asset_result = $engine->restoreMediaAssets($flat_dir);
        echo "<div class='summary'>";
        echo "Restored: {$asset_result['restored']} | In place: {$asset_result['in_place']} | Missing: {$asset_result['missing']}";
        // SS-1806: refused and blocked files are counted and listed, never silent.
        if (!empty($asset_result['refused'])) echo " | Refused (not an admissible image): " . (int)$asset_result['refused'];
        foreach (($asset_result['errors'] ?? []) as $e) echo "<br>" . htmlspecialchars((string)$e);
        echo "</div>";
        flush();

        // 5. Restore branding
        echo "<h3>PHASE 5: BRANDING</h3>";
        $brand_result = $engine->restoreBranding($flat_dir);
        echo "<div class='summary'>";
        echo "Restored: {$brand_result['restored']} | In place: {$brand_result['in_place']} | Missing: {$brand_result['missing']}";
        // SS-1806: refused and blocked files are counted and listed, never silent.
        if (!empty($brand_result['refused'])) echo " | Refused (not an admissible image): " . (int)$brand_result['refused'];
        foreach (($brand_result['errors'] ?? []) as $e) echo "<br>" . htmlspecialchars((string)$e);
        echo "</div>";
        flush();

        // 6. Restore images uploaded in a skin's settings (SS-2042)
        echo "<h3>PHASE 6: SKIN IMAGES</h3>";
        $skin_img_result = $engine->restoreSkinImages($flat_dir);
        echo "<div class='summary'>";
        echo "Restored: {$skin_img_result['restored']} | In place: {$skin_img_result['in_place']} | Missing: {$skin_img_result['missing']}";
        if (!empty($skin_img_result['refused'])) echo " | Refused (not an admissible image): " . (int)$skin_img_result['refused'];
        if (!empty($skin_img_result['blocked'])) echo " | Blocked (path outside the site): " . (int)$skin_img_result['blocked'];
        foreach (($skin_img_result['errors'] ?? []) as $e) echo "<br>" . htmlspecialchars((string)$e);
        echo "</div>";
        flush();

        // Final summary
        $total_restored = $img_result['restored'] + $asset_result['restored'] + $brand_result['restored'] + $skin_img_result['restored'];
        $total_missing  = $img_result['missing'] + $asset_result['missing'] + $brand_result['missing'] + $skin_img_result['missing'];

        echo "<hr><h2 style='margin-top:20px;'>RECOVERY COMPLETE</h2>";
        echo "<div class='summary'>";
        echo "<span class='success'>Files restored: {$total_restored}</span><br>";
        echo "<span class='success'>Thumbnails regenerated: {$thumb_result['generated']}</span><br>";
        if ($total_missing > 0) {
            echo "<span class='warn'>Files still missing: {$total_missing}</span><br>";
        }
        echo "</div>";

        echo "<p style='margin-top:20px;'><a href='login.php' style='display:inline-block;padding:12px 30px;background:#a0ff90;color:#0e0e0e;text-decoration:none;font-weight:700;text-transform:uppercase;letter-spacing:1px;border-radius:3px;'>Log In</a></p>";
        echo "<p class='warn' style='margin-top:16px;'>Delete <code>install.php</code> from your server when you're done.</p>";
        echo "</body></html>";
        exit;
        ?>
    <?php endif; ?>

</div>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
