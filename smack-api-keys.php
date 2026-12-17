<?php
/**
 * SNAPSMACK - API Key Management
 *
 * Generates and revokes API keys for SnapSmack desktop tools.
 * Keys are shown once at creation and stored as SHA-256 hashes — there is
 * no way to recover a key after the creation screen is dismissed.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


require_once 'core/auth-smack.php';

$msg         = '';
$new_key_raw = null;   // Set once after generation — shown to the user once only

// Ensure key_type and key_prefix columns exist
try { $pdo->query("SELECT key_type FROM snap_ohsnap_keys LIMIT 0");
} catch (PDOException $e) {
    $pdo->exec("ALTER TABLE snap_ohsnap_keys ADD COLUMN key_type VARCHAR(20) NOT NULL DEFAULT 'ohsnap' AFTER label");
}
try { $pdo->query("SELECT key_prefix FROM snap_ohsnap_keys LIMIT 0");
} catch (PDOException $e) {
    $pdo->exec("ALTER TABLE snap_ohsnap_keys ADD COLUMN key_prefix VARCHAR(8) NOT NULL DEFAULT '' AFTER key_hash");
}
try { $pdo->query("SELECT expires_at FROM snap_ohsnap_keys LIMIT 0");
} catch (PDOException $e) {
    $pdo->exec("ALTER TABLE snap_ohsnap_keys ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER last_used_at");
}
// Per-user binding (canonical owns it). Import keys act AS the bound user; the
// import API forces content ownership to this user. Defensive add for unsynced installs.
try { $pdo->query("SELECT user_id FROM snap_ohsnap_keys LIMIT 0");
} catch (PDOException $e) {
    $pdo->exec("ALTER TABLE snap_ohsnap_keys ADD COLUMN user_id INT UNSIGNED DEFAULT NULL AFTER is_active");
}

// Device-bound SNAP HQ authorization is separate from reusable tool API keys.
// Keep these defensive creates here so an older install can open this page and
// provision its first device before the next schema-sync run.
$pdo->exec("CREATE TABLE IF NOT EXISTS snap_desktop_activation_keys (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,key_hash CHAR(64) NOT NULL,key_prefix VARCHAR(12) NOT NULL,
 label VARCHAR(100) NOT NULL DEFAULT 'SNAP HQ device',created_by_user_id INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,expires_at DATETIME NOT NULL,
 consumed_at DATETIME NULL,consumed_device_id CHAR(36) NULL,PRIMARY KEY(id),UNIQUE KEY uq_desktop_activation_hash(key_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS snap_desktop_devices (
 id CHAR(36) NOT NULL,user_id INT UNSIGNED NULL,public_key VARCHAR(100) NOT NULL,fingerprint CHAR(64) NOT NULL,
 device_name VARCHAR(120) NOT NULL DEFAULT 'SNAP HQ device',locale_name VARCHAR(40) NULL,timezone_name VARCHAR(80) NULL,
 os_name VARCHAR(160) NULL,hq_version VARCHAR(40) NULL,first_ip VARCHAR(45) NULL,last_ip VARCHAR(45) NULL,
 status ENUM('active','disabled','blocked') NOT NULL DEFAULT 'active',created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 first_used_at DATETIME NULL,last_used_at DATETIME NULL,term_started_at DATETIME NOT NULL,expires_at DATETIME NOT NULL,
 grace_ends_at DATETIME NOT NULL,disabled_at DATETIME NULL,blocked_at DATETIME NULL,token_version INT UNSIGNED NOT NULL DEFAULT 1,
 PRIMARY KEY(id),UNIQUE KEY uq_desktop_device_fingerprint(fingerprint),KEY idx_desktop_device_status(status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

// --- SNAP HQ DEVICE ACTIVATION + MANAGEMENT ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_device_activation') {
    require_once 'core/reauth.php';
    $ra = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
    $active_devices = (int)$pdo->query("SELECT COUNT(*) FROM snap_desktop_devices WHERE status='active'")->fetchColumn();
    if (!$ra['ok']) {
        $msg = 'DEVICE KEY NOT GENERATED — ' . $ra['error'];
    } elseif ($active_devices >= 4) {
        $msg = 'DEVICE KEY NOT GENERATED — four devices are active. Disable one first.';
    } else {
        $new_key_raw = 'shq_' . bin2hex(random_bytes(32));
        $label = substr(trim((string)($_POST['device_label'] ?? 'SNAP HQ device')), 0, 100) ?: 'SNAP HQ device';
        $pdo->prepare("INSERT INTO snap_desktop_activation_keys(key_hash,key_prefix,label,created_by_user_id,expires_at)
                       VALUES(?,?,?,?,DATE_ADD(NOW(),INTERVAL 24 HOUR))")
            ->execute([hash('sha256', $new_key_raw), substr($new_key_raw, 0, 12), $label, (int)($_SESSION['user_id'] ?? 0) ?: null]);
        $msg = '> ONE-USE SNAP HQ ACTIVATION KEY. COPY IT NOW — IT EXPIRES IN 24 HOURS.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(($_POST['action'] ?? ''), ['disable_device','block_device','unblock_device','rename_device'], true)) {
    $device_id = trim((string)($_POST['device_id'] ?? ''));
    $action = (string)$_POST['action'];
    if ($device_id !== '') {
        if ($action === 'rename_device') {
            $name = substr(trim((string)($_POST['device_name'] ?? '')), 0, 120);
            if ($name !== '') $pdo->prepare('UPDATE snap_desktop_devices SET device_name=? WHERE id=?')->execute([$name,$device_id]);
        } elseif ($action === 'disable_device') {
            $pdo->prepare("UPDATE snap_desktop_devices SET status='disabled',disabled_at=NOW(),token_version=token_version+1 WHERE id=? AND status<>'blocked'")->execute([$device_id]);
        } elseif ($action === 'block_device') {
            $pdo->prepare("UPDATE snap_desktop_devices SET status='blocked',blocked_at=NOW(),disabled_at=COALESCE(disabled_at,NOW()),token_version=token_version+1 WHERE id=?")->execute([$device_id]);
        } else {
            // Unblocking does not silently grant a slot. The machine becomes
            // disabled and must consume a fresh one-use activation key.
            $pdo->prepare("UPDATE snap_desktop_devices SET status='disabled',blocked_at=NULL,token_version=token_version+1 WHERE id=? AND status='blocked'")->execute([$device_id]);
        }
    }
    header('Location: smack-api-keys.php?msg=' . urlencode('SNAP HQ device updated.'));
    exit;
}

// --- GENERATE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate') {
    // SS-1410. STEP-UP BEFORE A KEY IS MINTED.
    //
    // An API key is a credential that acts for this site from anywhere, for
    // weeks or months. Until now an authenticated admin session minted one
    // with no further proof: whoever reached this page with a live session got
    // a key. The password and 2FA boxes visible above belong to ENABLE OFFLINE
    // POSTING, which is why the gap read as covered and was not. Sean,
    // 2026-11-17: key generation must require the account password and a
    // current 2FA code.
    //
    // THE SAME HELPER EVERY OTHER STEP-UP ON THIS PAGE USES. Device
    // activation, bulk-import authorisation and offline posting all call
    // reauth_verify(); only the key generator did not. One implementation, so
    // a change to the policy reaches all four.
    //
    // FAIL CLOSED: the refusal returns before any key material is generated,
    // so a failed attempt creates no row, no hash and no prefix, and there is
    // nothing to display. The password and the code are never written
    // anywhere -- not to $msg, not to the log, not to the session.
    //
    // 2FA IS REQUIRED, NOT OPTIONAL-IF-ENABLED. core/reauth.php has refused a
    // password-only step-up since Sean's ruling of 2026-06-17, and an account
    // with no 2FA enrolled is told to enrol rather than waved through. Flagged
    // to the PM: the acceptance matrix lists a "correct password / no 2FA"
    // case, and on this site that case is a refusal by standing policy.
    require_once 'core/reauth.php';
    $ra = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
    if (!$ra['ok']) {
        $msg = 'KEY NOT GENERATED — ' . $ra['error'];
    } else {
    $label    = trim($_POST['label'] ?? '');
    $key_type = in_array($_POST['key_type'] ?? '', ['hub','ohsnap','smackpress','bloggerflogger','flkrfckr','gyss','unzucker','suyb','sybu','tyswy','smackthemup_publish']) ? $_POST['key_type'] : 'ohsnap';
    if (!$label) $label = match($key_type) {
        'hub'        => 'THE HUB — Fleet Setup',
        'smackpress' => 'SmackPress Key',
        'bloggerflogger' => 'BLOGGER FLOGGER Import',
        'flkrfckr'   => 'FLKR FCKR Import',
        'gyss'       => 'GET YOUR SHIT SORTED',
        'unzucker'   => 'Unzucker Import',
        'suyb'       => 'Smack Up Your Backup',
        'sybu'       => 'SMACK YOUR BATCH UP',
        'tyswy'      => 'TAKE YOUR SHIT WITH YOU',
        'smackthemup_publish' => 'SNAP SLAPPER — SMACKTHEMUP publishing',
        default      => 'Oh Snap! Key',
    };

    $raw_key    = bin2hex(random_bytes(32));
    $key_hash   = hash('sha256', $raw_key);
    $key_prefix = substr($raw_key, 0, 8);

    // Mandatory expiry — no "never" option. Import keys (BLOGGER FLOGGER,
    // flkrfckr/unzucker/gyss/ohsnap/smackpress) are one-shot migrations and stay
    // capped at 4 weeks (0.7.263).
    // Backup keys (suyb/sybu) + the hub fleet-setup key are standing infrastructure, not a migration: a 4-week
    // fuse meant every key in a fleet expired on the same day and backups stopped
    // silently. Those get 3 months and default to it. Server-side is authoritative —
    // '3m' only exists in the map for backup types, so it cannot be forced by POST.
    // 'tyswy' joins the standing-utility tier rather than the one-shot import tier:
    // a portable export is an owner-operated utility they may run repeatedly, and a
    // 4-week fuse would expire it between exports. Recommended validity is 3 months
    // (TYSWY spec section 5). Read-only, so a longer life is a smaller risk than an
    // import key with the same lifetime.
    $backup_key = in_array($key_type, ['suyb', 'sybu', 'tyswy', 'hub'], true);
    $expiry_map = ['1d' => '+1 day', '1w' => '+1 week', '2w' => '+2 weeks', '4w' => '+4 weeks'];
    if ($backup_key) $expiry_map['3m'] = '+3 months';
    $expiry_sel = (string)($_POST['expiry'] ?? '');
    if (!isset($expiry_map[$expiry_sel])) $expiry_sel = $backup_key ? '3m' : '4w'; // default + cap
    $expires_at = date('Y-m-d H:i:s', strtotime($expiry_map[$expiry_sel]));

    // Bind the key to its creator. Per-user keys: each user generates their own,
    // and the import API attributes all imported content to this user.
    $key_user_id = (int)($_SESSION['user_id'] ?? 0) ?: null;

    $pdo->prepare("
        INSERT INTO snap_ohsnap_keys (label, key_type, key_hash, key_prefix, expires_at, user_id)
        VALUES (?, ?, ?, ?, ?, ?)
    ")->execute([$label, $key_type, $key_hash, $key_prefix, $expires_at, $key_user_id]);

    $new_key_raw = $raw_key;
    $msg = '> KEY GENERATED. COPY IT NOW — IT WILL NOT BE SHOWN AGAIN.';
    }
}

// --- REVOKE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke') {
    $key_id = (int)($_POST['key_id'] ?? 0);
    if ($key_id > 0) {
        $pdo->prepare("UPDATE snap_ohsnap_keys SET is_active = 0 WHERE id = ?")
            ->execute([$key_id]);
        header('Location: smack-api-keys.php?msg=KEY+REVOKED');
        exit;
    }
}

// --- DELETE ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    require_once __DIR__ . '/core/ohsnap-keys-helpers.php';
    $key_id = (int)($_POST['key_id'] ?? 0);
    $del = snap_ohsnap_key_delete($pdo, $key_id);
    if (!$del['ok']) {
        header('Location: smack-api-keys.php?err=' . urlencode((string)($del['error'] ?? 'DELETE FAILED')));
        exit;
    }
    header('Location: smack-api-keys.php?msg=KEY+DELETED');
    exit;
}

// --- AUTHORIZE BULK IMPORT (step-up: password + TOTP) ---
// Flkr Fckr / Unzucker refuse to write to a site holding > 5 items unless the
// owner opens a short import window here. Enabling GRANTS access → requires
// re-auth; cancelling REDUCES access → no password needed.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'authorize_import') {
    require_once 'core/reauth.php';
    $ra = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
    if (!$ra['ok']) {
        $msg = 'IMPORT AUTHORIZATION BLOCKED — ' . $ra['error'];
    } else {
        $until = time() + 3600; // 1-hour window
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('import_authorized_until', ?)
                       ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute([(string)$until]);
        header('Location: smack-api-keys.php?msg=' . urlencode('Import authorized until ' . date('H:i', $until)));
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_import_auth') {
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('import_authorized_until', '0')
                   ON DUPLICATE KEY UPDATE setting_val = '0'")->execute();
    header('Location: smack-api-keys.php?msg=Import+authorization+cancelled');
    exit;
}

// --- OFFLINE POSTING (SMACK YOUR BATCH UP) consent gate ---
// Persistent owner opt-in: enabling lets the offline poster write to an
// already-populated gram site. Enabling GRANTS access → requires re-auth;
// disabling REDUCES access → no password. (SECAUDIT 2026-06-25 Finding 1.)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'enable_offline_posting') {
    require_once 'core/reauth.php';
    $ra = reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''), (string)($_POST['reauth_totp'] ?? ''));
    if (!$ra['ok']) {
        $msg = 'OFFLINE POSTING NOT ENABLED — ' . $ra['error'];
    } else {
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('gram_authoring_enabled', '1')
                       ON DUPLICATE KEY UPDATE setting_val = '1'")->execute();
        header('Location: smack-api-keys.php?msg=' . urlencode('Offline posting enabled for this site.'));
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'disable_offline_posting') {
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('gram_authoring_enabled', '0')
                   ON DUPLICATE KEY UPDATE setting_val = '0'")->execute();
    header('Location: smack-api-keys.php?msg=Offline+posting+disabled');
    exit;
}

// Disconnect a native Pixelfed client. Revocation only reduces access, so it
// needs CSRF (provided globally) but no password/2FA step-up.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_pixelix') {
    $app_id = (int)($_POST['app_id'] ?? 0);
    if ($app_id > 0) {
        try {
            $pdo->prepare('UPDATE snap_oauth_tokens SET revoked_at=NOW() WHERE app_id=? AND revoked_at IS NULL')->execute([$app_id]);
        } catch (PDOException $e) { /* client API has never been initialized */ }
    }
    header('Location: smack-api-keys.php?msg=Pixelix+connection+revoked');
    exit;
}

// --- FETCH ---
$keys         = $pdo->query("
    SELECT id, label, key_type, key_prefix, is_active, created_at, last_used_at, expires_at
    FROM snap_ohsnap_keys
    ORDER BY key_type ASC, created_at DESC
")->fetchAll(PDO::FETCH_ASSOC);
// An expired key (still is_active but past expires_at) is dead for auth — it
// must NOT appear under ACTIVE. Bucket it separately so the UI stops calling a
// dead key "active". is_active stays meaning "manually revoked", so expired and
// revoked remain distinct — which is what lets the API return a precise error.
$_key_expired = static function ($k): bool {
    return !empty($k['expires_at'])
        && ($_ts = strtotime((string)$k['expires_at'])) !== false
        && $_ts <= time();
};
$active_keys  = array_values(array_filter($keys, fn($k) =>  $k['is_active'] && !$_key_expired($k)));
$expired_keys = array_values(array_filter($keys, fn($k) =>  $k['is_active'] &&  $_key_expired($k)));
$revoked_keys = array_values(array_filter($keys, fn($k) => !$k['is_active']));

// Bulk-import authorization window state (set by the panel below).
$import_auth_until  = (int)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='import_authorized_until' LIMIT 1")->fetchColumn() ?: 0);
$import_auth_active = $import_auth_until > time();

// Offline-posting (SMACK YOUR BATCH UP) consent state.
$gram_authoring_on = ((string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='gram_authoring_enabled' LIMIT 1")->fetchColumn() ?: '0')) === '1';
$api_site_mode = (string)($pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key='site_mode' LIMIT 1")->fetchColumn() ?: 'photoblog');
$pixelix_apps = [];
if ($api_site_mode === 'carousel') {
    try {
        $pixelix_apps = $pdo->query("SELECT a.id,a.name,a.created_at,MAX(t.created_at) connected_at,MAX(t.refresh_expires_at) refresh_expires_at,
            SUM(CASE WHEN t.revoked_at IS NULL AND t.token_hash IS NOT NULL THEN 1 ELSE 0 END) active_tokens
            FROM snap_oauth_apps a LEFT JOIN snap_oauth_tokens t ON t.app_id=a.id
            GROUP BY a.id,a.name,a.created_at ORDER BY connected_at DESC")->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { $pixelix_apps = []; }
}
$desktop_devices = $pdo->query("SELECT * FROM snap_desktop_devices ORDER BY FIELD(status,'active','disabled','blocked'),COALESCE(last_used_at,created_at) DESC")->fetchAll(PDO::FETCH_ASSOC);
$desktop_active_count = count(array_filter($desktop_devices, fn($d) => $d['status'] === 'active'));
$desktop_pending_codes = (int)$pdo->query("SELECT COUNT(*) FROM snap_desktop_activation_keys WHERE consumed_at IS NULL AND expires_at>NOW()")->fetchColumn();

include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">

    <div class="header-row header-row--ruled">
        <h2>API KEYS</h2>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success">&gt; <?php echo htmlspecialchars($_GET['msg']); ?></div>
    <?php endif; ?>

    <?php if ($msg && !$new_key_raw): ?>
        <div class="alert alert-warn">&gt; <?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <?php if ($new_key_raw): ?>
        <div class="alert alert-warn mb-20">
            <strong><?php echo $msg; ?></strong><br><br>
            <code id="new-key-value" class="key-reveal"><?php echo htmlspecialchars($new_key_raw); ?></code>
            &nbsp;
            <button type="button" class="action-copy" onclick="
                navigator.clipboard.writeText(document.getElementById('new-key-value').textContent);
                this.textContent = 'COPIED';
                setTimeout(() => this.textContent = 'COPY', 2000);
            ">COPY</button>
        </div>
    <?php endif; ?>

    <div class="box mb-20">
        <h3>SNAP HQ DEVICES — <?php echo $desktop_active_count; ?> / 4 ACTIVE</h3>
        <p class="dim mb-20">Each computer needs its own one-use activation key. The key binds to that
            computer's cryptographic identity and cannot be reused. Disabling frees a slot; blocking also
            prevents that same device identity from returning. IP is displayed for auditing only.</p>
        <?php if ($desktop_pending_codes): ?><div class="alert alert-warn"><?php echo $desktop_pending_codes; ?> unused activation key(s) expire within 24 hours.</div><?php endif; ?>
        <?php if ($desktop_active_count < 4): ?>
        <form method="post" action="smack-api-keys.php">
            <input type="hidden" name="action" value="generate_device_activation">
            <div class="reauth-row">
                <div class="lens-input-wrapper"><label>DEVICE LABEL</label><input type="text" name="device_label" placeholder="E.G. OFFICE DESKTOP"></div>
                <div class="lens-input-wrapper"><label>PASSWORD</label><input type="password" name="reauth_password" autocomplete="off"></div>
                <div class="lens-input-wrapper"><label>2FA CODE (IF ENABLED)</label><input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off"></div>
            </div>
            <button type="submit" class="master-update-btn">MAKE ONE-USE DEVICE KEY</button>
        </form>
        <?php else: ?><div class="alert alert-warn">All four slots are occupied. Disable or block a device before adding another.</div><?php endif; ?>

        <div class="mt-20">
        <?php if (!$desktop_devices): ?><p class="dim">No SNAP HQ devices have been authorized.</p><?php endif; ?>
        <?php foreach ($desktop_devices as $device): ?>
            <div class="recent-item">
                <div class="item-details"><div class="item-text">
                    <strong><?php echo htmlspecialchars($device['device_name']); ?></strong>
                    <code class="slug-display"><?php echo strtoupper(htmlspecialchars($device['status'])); ?> &middot; <?php echo htmlspecialchars(substr($device['fingerprint'],0,12)); ?>…</code>
                    <div class="item-meta">
                        FIRST USED: <?php echo htmlspecialchars((string)($device['first_used_at'] ?: 'NEVER')); ?> &middot;
                        LAST USED: <?php echo htmlspecialchars((string)($device['last_used_at'] ?: 'NEVER')); ?> &middot;
                        IP: <?php echo htmlspecialchars((string)($device['last_ip'] ?: 'UNKNOWN')); ?> &middot;
                        <?php echo htmlspecialchars(trim((string)$device['locale_name'].' · '.(string)$device['timezone_name'].' · '.(string)$device['os_name'].' · HQ '.(string)$device['hq_version'], ' ·')); ?><br>
                        EXPIRES <?php echo htmlspecialchars($device['expires_at']); ?> &middot; GRACE TO <?php echo htmlspecialchars($device['grace_ends_at']); ?>
                    </div>
                </div></div>
                <div class="item-actions device-actions">
                    <form method="post" action="smack-api-keys.php" class="form-inline"><input type="hidden" name="action" value="rename_device"><input type="hidden" name="device_id" value="<?php echo htmlspecialchars($device['id']); ?>"><input type="text" name="device_name" placeholder="Rename" class="device-rename-input"><button class="action-edit">RENAME</button></form>
                    <?php if ($device['status'] === 'active'): ?><form method="post" action="smack-api-keys.php" class="form-inline"><input type="hidden" name="action" value="disable_device"><input type="hidden" name="device_id" value="<?php echo htmlspecialchars($device['id']); ?>"><button class="action-warning">DISABLE</button></form><?php endif; ?>
                    <?php if ($device['status'] !== 'blocked'): ?><form method="post" action="smack-api-keys.php" class="form-inline" onsubmit="return confirm('BLOCK THIS DEVICE IDENTITY?');"><input type="hidden" name="action" value="block_device"><input type="hidden" name="device_id" value="<?php echo htmlspecialchars($device['id']); ?>"><button class="action-delete">BLOCK</button></form>
                    <?php else: ?><form method="post" action="smack-api-keys.php" class="form-inline"><input type="hidden" name="action" value="unblock_device"><input type="hidden" name="device_id" value="<?php echo htmlspecialchars($device['id']); ?>"><button class="action-edit">UNBLOCK</button></form><?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
    </div>

    <!-- BULK IMPORT AUTHORIZATION (Flkr Fckr / Unzucker non-empty-site gate) -->
    <div class="box mb-20">
        <h3>BULK IMPORT AUTHORIZATION</h3>
        <p class="dim mb-20">
            The Flkr Fckr and Unzucker importers refuse to write to a site that already holds
            more than 5 items, to stop an accidental bulk import from clobbering an established
            site. Empty or new sites need no authorization. Authorizing requires your password
            (and 2FA code if enabled) and lasts one hour.
        </p>
        <?php if ($import_auth_active): ?>
            <div class="alert alert-success">
                &#10003; Import authorized until <?php echo date('H:i', $import_auth_until); ?>
                (about <?php echo max(1, (int)ceil(($import_auth_until - time()) / 60)); ?> min left).
            </div>
            <form method="post" action="smack-api-keys.php">
                <input type="hidden" name="action" value="cancel_import_auth">
                <button type="submit" class="btn-smack">CANCEL AUTHORIZATION</button>
            </form>
        <?php else: ?>
            <form method="post" action="smack-api-keys.php">
                <input type="hidden" name="action" value="authorize_import">
                <div class="reauth-row">
                    <div class="lens-input-wrapper">
                        <label>PASSWORD</label>
                        <input type="password" name="reauth_password" autocomplete="off">
                    </div>
                    <div class="lens-input-wrapper">
                        <label>2FA CODE (IF ENABLED)</label>
                        <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off">
                    </div>
                </div>
                <button type="submit" class="master-update-btn">AUTHORIZE IMPORT FOR 1 HOUR</button>
            </form>
        <?php endif; ?>
    </div>

    <!-- OFFLINE POSTING (SMACK YOUR BATCH UP) consent gate -->
    <div class="box mb-20">
        <h3>OFFLINE POSTING (SMACK YOUR BATCH UP<?php echo $api_site_mode === 'carousel' ? ' + PIXELIX' : ''; ?>)</h3>
        <p class="dim mb-20">
            <?php if ($api_site_mode === 'carousel'): ?>This enables both SMACK YOUR BATCH UP and native posting
            from the Pixelix Pixelfed client. Add this site's address as an account in Pixelix;
            SNAPSMACK handles its OAuth connection automatically.<?php else: ?>This enables the compatible offline tools
            for this install mode. Pixelix posting is available only in GRAMOFSMACK.<?php endif; ?> These tools write new posts
            via the API. On a site that already holds
            content, posting stays blocked until you enable it here — a one-time opt-in
            (no per-session re-authorizing). Enabling requires your password (and 2FA code if
            enabled). The server also caps offline posting at 300 images/hour regardless.
            Empty or new sites need no opt-in.
        </p>
        <?php if ($gram_authoring_on): ?>
            <div class="alert alert-success">&#10003; Offline posting is ENABLED for this site.</div>
            <form method="post" action="smack-api-keys.php">
                <input type="hidden" name="action" value="disable_offline_posting">
                <button type="submit" class="btn-smack">DISABLE OFFLINE POSTING</button>
            </form>
        <?php else: ?>
            <form method="post" action="smack-api-keys.php">
                <input type="hidden" name="action" value="enable_offline_posting">
                <div class="reauth-row">
                    <div class="lens-input-wrapper">
                        <label>PASSWORD</label>
                        <input type="password" name="reauth_password" autocomplete="off">
                    </div>
                    <div class="lens-input-wrapper">
                        <label>2FA CODE (IF ENABLED)</label>
                        <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off">
                    </div>
                </div>
                <button type="submit" class="master-update-btn">ENABLE OFFLINE POSTING</button>
            </form>
        <?php endif; ?>
        <?php if ($api_site_mode === 'carousel' && $pixelix_apps): ?>
            <div class="mt-20 offline-device-list">
                <h4 class="m-0 mb-10">CONNECTED PIXELIX CLIENTS</h4>
                <?php foreach ($pixelix_apps as $app): ?>
                    <div class="offline-device-row">
                        <div><strong><?php echo htmlspecialchars($app['name']); ?></strong><br>
                            <span class="dim"><?php echo (int)$app['active_tokens'] > 0 ? 'Connected' : 'Revoked'; ?>
                            &middot; <?php echo htmlspecialchars((string)($app['connected_at'] ?: $app['created_at'])); ?>
                            <?php if ((int)$app['active_tokens'] > 0 && $app['refresh_expires_at']): ?>&middot; Reconnect after <?php echo htmlspecialchars((string)$app['refresh_expires_at']); ?><?php endif; ?></span></div>
                        <?php if ((int)$app['active_tokens'] > 0): ?><form method="post" action="smack-api-keys.php">
                            <input type="hidden" name="action" value="revoke_pixelix">
                            <input type="hidden" name="app_id" value="<?php echo (int)$app['id']; ?>">
                            <button type="submit" class="btn-smack">DISCONNECT</button>
                        </form><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="post-layout-grid">

        <!-- LEFT: Generate form -->
        <div class="post-col-left">
            <div class="box">
                <h3>GENERATE NEW KEY</h3>

                <form method="post" action="smack-api-keys.php">
                    <input type="hidden" name="action" value="generate">

                    <div class="lens-input-wrapper">
                        <label>KEY TYPE</label>
                        <select name="key_type" id="key-type">
                            <option value="hub" data-standing data-expiry-note="The tool stops working when this key expires, until you give it a new one. The longest is 3 months.">THE HUB (FLEET SETUP &mdash; SETS UP EVERY TOOL)</option>
                            <option value="ohsnap" data-expiry-note="This key works until it expires or you revoke it. Pick 1 day for a single session. The longest is 4 weeks.">OH SNAP! (SKIN DESIGNER)</option>
                            <option value="smackpress" data-expiry-note="For a one-time import. Pick the shortest that covers it. The longest is 4 weeks.">SMACKPRESS (WP MIGRATION)</option>
                            <option value="bloggerflogger" data-expiry-note="For a one-time import. Pick the shortest that covers it. The longest is 4 weeks.">BLOGGER FLOGGER (BLOGGER MIGRATION)</option>
                            <option value="flkrfckr" data-expiry-note="For a one-time import. Pick the shortest that covers it. The longest is 4 weeks.">FLKR FCKR (FLICKR IMPORT)</option>
                            <option value="gyss" data-expiry-note="This key works until it expires or you revoke it. The longest is 4 weeks.">GET YOUR SHIT SORTED (PHOTO SORTER)</option>
                            <option value="unzucker" data-expiry-note="For a one-time import. Pick the shortest that covers it. The longest is 4 weeks.">UNZUCKER (INSTAGRAM IMPORT)</option>
                            <option value="suyb" data-standing data-expiry-note="The tool stops working when this key expires, until you give it a new one. The longest is 3 months.">SUYB (SMACK UP YOUR BACKUP)</option>
                            <option value="sybu" data-standing data-expiry-note="The tool stops working when this key expires, until you give it a new one. The longest is 3 months.">SYBU (SMACK YOUR BATCH UP)</option>
                            <option value="tyswy" data-standing data-expiry-note="The tool stops working when this key expires, until you give it a new one. The longest is 3 months.">TYSWY (TAKE YOUR SHIT WITH YOU &mdash; READ-ONLY EXPORT)</option>
                            <?php if (($settings['site_mode'] ?? '') === 'smackthemup'): ?>
                            <option value="smackthemup_publish" data-expiry-note="This key works until it expires or you revoke it. The longest is 4 weeks.">SNAP SLAPPER (SMACKTHEMUP &mdash; PUBLISH ONLY)</option>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="lens-input-wrapper mt-20">
                        <label>KEY LABEL</label>
                        <input type="text" name="label" value=""
                               placeholder="E.G. UNZUCKER ON DESKTOP">
                        <p class="field-hint">Give it a name so you remember what it's for.</p>
                    </div>

                    <div class="lens-input-wrapper mt-20">
                        <label>EXPIRES</label>
                        <select name="expiry" id="key-expiry">
                            <option value="1d">1 day</option>
                            <option value="1w">1 week</option>
                            <option value="2w">2 weeks</option>
                            <option value="4w" selected>4 weeks</option>
                            <option value="3m">3 months</option>
                        </select>
                        <p class="field-hint" id="key-expiry-note" aria-live="polite">The longest is 3 months for THE HUB, SUYB, SYBU and TYSWY, and 4 weeks for every other key.</p>
                    </div>

                    <?php /* SS-1410. The password and 2FA boxes above this point
                       belong to ENABLE OFFLINE POSTING, which is exactly why the
                       missing gate here read as covered. These two are this
                       form's own, posted with it, and the server refuses
                       without them. Same wrapper and label markup as the device
                       activation form above so the pending admin-input
                       normalisation themes all of them at once. */ ?>
                    <div class="reauth-row mt-20">
                        <div class="lens-input-wrapper"><label>YOUR PASSWORD</label><input type="password" name="reauth_password" autocomplete="off" required></div>
                        <div class="lens-input-wrapper"><label>2FA CODE</label><input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off" required></div>
                    </div>
                    <p class="field-hint">A key acts for this site from anywhere until it expires, so generating one asks for your password and a current authenticator code.</p>

                    <div class="lens-input-wrapper mt-20">
                        <button type="submit" class="master-update-btn">GENERATE KEY</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- RIGHT: Active keys list -->
        <div class="flex-1">
            <div class="box">
                <h3>ACTIVE KEYS</h3>

                <?php if (!$active_keys): ?>
                    <p class="dim empty-notice">No active keys.</p>
                <?php else: ?>
                    <?php foreach ($active_keys as $key): ?>
                        <div class="recent-item">
                            <div class="item-details">
                                <div class="item-text">
                                    <strong><?php echo htmlspecialchars($key['label']); ?></strong>
                                    <code class="slug-display"><?php echo htmlspecialchars($key['key_type'] ?? 'ohsnap'); ?> &middot; <?php echo htmlspecialchars($key['key_prefix']); ?>…</code>
                                    <div class="item-meta">
                                        CREATED <?php echo htmlspecialchars($key['created_at']); ?> &middot;
                                        LAST USED: <?php echo $key['last_used_at'] ? htmlspecialchars($key['last_used_at']) : 'NEVER'; ?>
                                        <?php if (!empty($key['expires_at'])):
                                            $exp_ts = strtotime($key['expires_at']); ?>
                                            &middot; <?php echo ($exp_ts && $exp_ts <= time())
                                                ? 'EXPIRED ' . htmlspecialchars($key['expires_at'])
                                                : 'EXPIRES ' . htmlspecialchars($key['expires_at']); ?>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="item-actions">
                                <form method="post" action="smack-api-keys.php" class="form-inline"
                                      onsubmit="return confirm('REVOKE THIS KEY?');">
                                    <input type="hidden" name="action" value="revoke">
                                    <input type="hidden" name="key_id" value="<?php echo (int)$key['id']; ?>">
                                    <button type="submit" class="btn-reset action-delete">REVOKE</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <?php if ($expired_keys): ?>
            <div class="box mt-20">
                <h3>EXPIRED KEYS</h3>
                <p class="dim expired-keys-note">These have passed their expiry and no longer authenticate. Generate a fresh key of the same type above, update the tool that used it, then revoke these.</p>
                <?php foreach ($expired_keys as $key): ?>
                    <div class="recent-item">
                        <div class="item-details">
                            <div class="item-text">
                                <strong class="dim"><?php echo htmlspecialchars($key['label']); ?></strong>
                                <code class="slug-display"><?php echo htmlspecialchars($key['key_type'] ?? 'ohsnap'); ?> &middot; <?php echo htmlspecialchars($key['key_prefix']); ?>…</code>
                                <div class="item-meta">
                                    CREATED <?php echo htmlspecialchars($key['created_at']); ?> &middot;
                                    LAST USED: <?php echo $key['last_used_at'] ? htmlspecialchars($key['last_used_at']) : 'NEVER'; ?> &middot;
                                    <span class="action-delete">EXPIRED <?php echo htmlspecialchars($key['expires_at']); ?></span>
                                </div>
                            </div>
                        </div>
                        <div class="item-actions">
                            <form method="post" action="smack-api-keys.php" class="form-inline"
                                  onsubmit="return confirm('REVOKE THIS EXPIRED KEY?');">
                                <input type="hidden" name="action" value="revoke">
                                <input type="hidden" name="key_id" value="<?php echo (int)$key['id']; ?>">
                                <button type="submit" class="btn-reset action-delete">REVOKE</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php if ($revoked_keys): ?>
            <div class="box mt-20">
                <h3>REVOKED KEYS</h3>
                <?php foreach ($revoked_keys as $key): ?>
                    <div class="recent-item">
                        <div class="item-details">
                            <div class="item-text">
                                <strong class="dim"><?php echo htmlspecialchars($key['label']); ?></strong>
                                <code class="slug-display"><?php echo htmlspecialchars($key['key_type'] ?? 'ohsnap'); ?> &middot; <?php echo htmlspecialchars($key['key_prefix']); ?>…</code>
                            </div>
                        </div>
                        <div class="item-actions">
                            <form method="post" action="smack-api-keys.php" class="form-inline"
                                  onsubmit="return confirm('PERMANENTLY DELETE THIS KEY RECORD?');">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="key_id" value="<?php echo (int)$key['id']; ?>">
                                <button type="submit" class="btn-reset action-delete">DELETE</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

        </div>
    </div>

</div>

<script>
/* SS-2024: the expiry list offers only what the chosen key type accepts. The
   server decides either way; this keeps the page from offering what it won't give. */
(function () {
    var type = document.getElementById('key-type');
    var expiry = document.getElementById('key-expiry');
    var note = document.getElementById('key-expiry-note');
    if (!type || !expiry || !note) return;
    function match() {
        var chosen = type.options[type.selectedIndex];
        var longest = expiry.querySelector('option[value="3m"]');
        var standing = chosen.hasAttribute('data-standing');
        longest.hidden = longest.disabled = !standing;
        if (!standing && expiry.value === '3m') expiry.value = '4w';
        note.textContent = chosen.getAttribute('data-expiry-note');
    }
    type.addEventListener('change', match);
    match();
})();
</script>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
