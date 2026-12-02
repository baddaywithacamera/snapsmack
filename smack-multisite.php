<?php
// EOF marker required (SNAPSMACK_EOF_HEADER): file must end with `// ===== SNAPSMACK EOF =====`. If that line is missing, the file was truncated.
/**
 * SNAPSMACK - Multisite Management
 *
 * Hub and spoke site management interface. Allows admins to set up
 * multi-site configurations, register new spokes, and monitor their status.
 */

require_once 'core/auth-smack.php';

// FALLBACK for installs whose core/constants.php does not define
// snap_reading_age(). SS-1337: THE FLEET BOARD STOPPED LISTING SPOKES.
//
// SS-1145 added snap_reading_age() to core/constants.php and called it from
// the spoke row below. On a fresh tree that is fine. On an install upgraded
// from 0.7.159 or earlier it is not: that install's own
// protected_paths.json still lists core/constants.php, and
// protected_paths.json is ITSELF in the protected list, so the 2026-08-15
// decision to stop protecting constants.php never reached it. Its
// constants.php is frozen, snap_reading_age() does not exist, and the row
// loop dies on the FIRST spoke with an undefined-function Error -- the hub
// self-row renders because it never calls it, and the remaining spokes never
// render at all. The CONNECTED SPOKES count is computed before the table, so
// it still says 27 while two rows are drawn.
//
// This is the same fallback smack-update.php and cron-version-check.php
// already carry for snap_version_compare(), for the same reason. The lesson
// is that a new helper in constants.php cannot be assumed present on an
// upgraded install, and a page that needs one must carry it.
if (!function_exists('snap_reading_age')) {
    function snap_reading_age(int $last_seen_ts, int $now, int $stale_after = 86400): array {
        if ($last_seen_ts <= 0) {
            return ['known' => false, 'phrase' => 'never', 'stale' => true, 'seconds' => 0];
        }
        if ($now < $last_seen_ts) {
            return ['known' => false, 'phrase' => 'clock skew', 'stale' => true, 'seconds' => 0];
        }
        $age = $now - $last_seen_ts;
        if ($age < 60) {
            $phrase = 'just now';
        } elseif ($age < 3600) {
            $phrase = intdiv($age, 60) . 'm ago';
        } elseif ($age < 86400) {
            $phrase = intdiv($age, 3600) . 'h ago';
        } else {
            $phrase = intdiv($age, 86400) . 'd ago';
        }
        return ['known' => true, 'phrase' => $phrase,
                'stale' => $age >= $stale_after, 'seconds' => $age];
    }
}
require_once 'core/skin-registry.php';

// Load settings early so multisite_role is available to all POST handlers.
$settings       = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
$multisite_role = $settings['multisite_role'] ?? '';

// Defensive column add — harmless if migrate-spoke-maintenance-mode.sql already ran.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `maintenance_mode` TINYINT(1) NOT NULL DEFAULT 0");
// Installed-skins cache (0.7.343) — reported by heartbeat; gates skin-update pushes.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `installed_skins` TEXT DEFAULT NULL");
// Active-skin cache — reported by heartbeat; drives the Fleet skin-status board.
// Empty for spokes that haven't heartbeated on a build that reports it yet.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `active_skin` VARCHAR(64) NOT NULL DEFAULT ''");
// FEDIVERSE federation stats cache (0.7.343) — reported by heartbeat; fleet rollup.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fediverse_enabled` TINYINT(1) NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fedboard_sso_enabled` TINYINT(1) NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fediverse_followers` INT UNSIGNED NOT NULL DEFAULT 0");
// FEDIVERSE engagement rollup (0.7.391) — reported by heartbeat; summed on the
// Fleet board so Following/Likes/Boosts/Replies aren't hub-local-only.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fediverse_following` INT UNSIGNED NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fediverse_likes` INT UNSIGNED NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fediverse_boosts` INT UNSIGNED NOT NULL DEFAULT 0");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `fediverse_replies` INT UNSIGNED NOT NULL DEFAULT 0");
// Defensive adds for SMACKBACK Phase 2 columns (harmless if migration already ran).
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `smackback_status` VARCHAR(20) NOT NULL DEFAULT 'unknown'");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `smackback_breach_at` DATETIME NULL");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `smackback_breach_files` MEDIUMTEXT NULL");
// Defensive add for branching track column.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `update_track` VARCHAR(10) NOT NULL DEFAULT 'stable'");
// Defensive add for install mode column.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `site_mode` VARCHAR(20) NOT NULL DEFAULT 'photoblog'");
// Backup-freshness cache — written by suyb-complete.php + the spoke heartbeat,
// read by the dashboard and the Fleet board (SELECT at the node query below
// references last_backup_at directly). These are in canonical but had NO
// defensive guard here, so a hub whose schema hadn't synced them (e.g. right
// after the 0.7.381 Fleet-board deploy) fataled the whole page with a
// missing-column error → HTTP 500. Guarded now so it self-heals on load.
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `last_backup_at` datetime DEFAULT NULL");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `last_backup_size` bigint unsigned DEFAULT NULL");
$pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS `last_backup_status` enum('ok','failed','unknown') DEFAULT 'unknown'");

// Coerce any reported backup status into enum('ok','failed','unknown') before it
// touches the column. SUYB / suyb-complete.php speak a richer vocabulary —
// 'clean'/'partial'/'failed', default 'clean' — but the node column is a 3-value
// enum, so writing a spoke's reported 'clean' TRUNCATES and fatals the whole page
// under strict SQL mode. (This is the hub-500 that surfaced after 0.7.381, once
// the fixed backup-complete ping actually started landing a status.) Map, don't
// trust: clean/partial → ok, failed → failed, anything else → unknown.
if (!function_exists('ms_norm_backup_status')) {
    function ms_norm_backup_status($s): string {
        $s = strtolower(trim((string)$s));
        if ($s === 'failed') return 'failed';
        if ($s === 'ok' || $s === 'clean' || $s === 'partial') return 'ok';
        return 'unknown';
    }
}

// --- SSRF GUARD ---
// Returns true if the URL resolves to a private/loopback/reserved address.
// Used to prevent admin-initiated cURL requests from probing internal services.
function snap_is_private_url(string $url): bool {
    $host = parse_url($url, PHP_URL_HOST);
    if (!$host) return true;
    // Block by hostname pattern first (avoids DNS lookup for obvious cases)
    $h = strtolower($host);
    if (in_array($h, ['localhost', 'ip6-localhost', 'ip6-loopback', '::1', '0.0.0.0'], true)) return true;
    // Resolve hostname and check against private/reserved ranges
    $ip = gethostbyname($host);
    if ($ip === $host) return false; // DNS failed — allow, let cURL fail naturally
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
}

// --- FORM SUBMISSION HANDLERS ---

// Enable as Hub
if (isset($_POST['enable_hub'])) {
    $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
    $stmt->execute(['multisite_role', 'hub', 'hub']);
    $msg = "Enabled as Hub. You can now register spoke sites.";
}

// Connect to Hub (spoke mode)
if (isset($_POST['enable_spoke'])) {
    $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
    $stmt->execute(['multisite_role', 'spoke', 'spoke']);
    $settings['multisite_role'] = 'spoke';
    $multisite_role = 'spoke';
    $msg = "Enabled as Spoke. You can now generate a registration token.";
}

// Generate registration token
if (isset($_POST['gen_reg_token'])) {
    // JOINING a hub grants a remote party admin-level access to this site, so it
    // is gated by step-up auth (password + 2FA when enrolled). LEAVING a hub is
    // deliberately NOT gated — see disconnect_hub — because it only reduces
    // access and may be needed in an emergency.
    require_once 'core/reauth.php';
    $username = trim((string)($_POST['reauth_username'] ?? ''));
    $session_username = (string)($_SESSION['user_login'] ?? '');
    $ra = $username !== '' && strcasecmp($username, $session_username) === 0
        ? reauth_verify($pdo, (string)($_POST['reauth_password'] ?? ''),
            (string)($_POST['reauth_totp'] ?? ''))
        : ['ok' => false, 'error' => 'Enter the username you signed in with.'];

    if (!$ra['ok']) {
        $err = 'Token generation blocked: ' . $ra['error'];
    } else {
        // SECAUDIT 061 finding A. This used to mint a bare random token and
        // write it straight into snap_settings, which made the row BOTH the
        // registration state AND the only evidence that this step-up had
        // happened. Writing that row by hand therefore manufactured the
        // authorization. SECAUDIT 061 reports that on 2026-10-19 a site
        // joined the fleet exactly that way, and Sean recalls it: an agent
        // joined a site to the hub without a password and a 2FA code, and he
        // objected at the time. The date and which site are still the
        // report's. The gap in the code was verified by reading it, and his
        // rule is why this gate exists: no site joins a hub unauthenticated.
        //
        // Now the step-up mints a SIGNED, SCOPED grant whose key lives in a
        // file and never in MariaDB, and snap_settings keeps only its digest.
        // See core/enrollment-grant.php, including what this does not protect
        // against.
        require_once 'core/enrollment-grant.php';
        $_grant_hub = trim((string)($_POST['grant_hub_url'] ?? ''));
        $_issued = snap_enrollment_grant_issue(
            BASE_URL, $_grant_hub, (int)($_SESSION['user_id'] ?? 0), time());

        if (!$_issued['ok']) {
            $err = 'Token generation blocked: ' . $_issued['error'];
        } else {
            $expires = (int)$_issued['expires'];

            // The DIGEST goes in the row, never the grant. A reader of this
            // table cannot enroll with what they find there.
            $stmt = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?");
            $stmt->execute(['multisite_reg_token', $_issued['digest'], $_issued['digest']]);
            $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
                ->execute(['multisite_reg_token_expires', $expires, $expires]);

            // Update in-memory $settings so the display below is correct on
            // this same page load. $settings was loaded before this handler
            // ran, so it is stale without this.
            $settings['multisite_reg_token']         = $_issued['digest'];
            $settings['multisite_reg_token_expires'] = (string)$expires;

            // The grant itself exists ONLY here, in the session of the admin
            // who just authenticated, and is shown once.
            $_SESSION['multisite_reg_token'] = $_issued['grant'];
            $_SESSION['multisite_reg_token_expires'] = $expires;

            snap_enrollment_audit($pdo, 'issued', [
                'grant_digest' => $_issued['digest'],
                'nonce'        => (string)($_issued['claims']['nonce'] ?? ''),
                'spoke_origin' => (string)($_issued['claims']['spoke'] ?? ''),
                'hub_origin'   => (string)($_issued['claims']['hub'] ?? ''),
                'admin_id'     => (int)($_issued['claims']['admin'] ?? 0),
                'stepup_at'    => (int)($_issued['claims']['stepup_at'] ?? 0),
                'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            ]);

            $msg = 'Enrollment grant generated for '
                . htmlspecialchars((string)($_issued['claims']['hub'] ?? ''))
                . '. Valid for 15 minutes, usable only by that hub, and shown once.';
        }
    }
}

// Register spoke (hub mode)
if (isset($_POST['register_spoke'])) {
    $spoke_url = trim($_POST['spoke_url'] ?? '');
    $spoke_token = trim($_POST['spoke_token'] ?? '');
    $spoke_name = trim($_POST['spoke_name'] ?? '');

    // SS-1053. ADDING A SPOKE HAD NO STEP-UP GATE AT ALL. In this same file
    // gen_reg_token calls reauth_verify() and the hub permissions block calls
    // reauth_verify(); this path called nothing, so an authenticated admin
    // session could add a fleet member without re-entering a password or a
    // 2FA code. Found while verifying SECAUDIT 061 finding B against source
    // rather than trusting the report, which had not noticed it.
    //
    // It is the same class of action as generating a token, in the other
    // direction: joining a hub grants that hub admin-level access to a site,
    // and adding a spoke grants THIS hub admin-level access to another one.
    // Both are fleet blast-radius actions by 061's own definition.
    //
    // Sean ruled on 29 October that his laptop is assumed to be him -- see
    // the trust-boundary note in secaudits/2026-10-29-061-remediation-status
    // -- and asked for this gate anyway: a password and 2FA prompt still
    // applies on his own laptop. The assumption is about PRESENCE, not about
    // skipping the ceremony.
    //
    // Setting $err here is enough to block the write: the handshake call and
    // the snap_multisite_nodes insert below both sit inside the existing
    // `if (!isset($err))` guard, so a failed step-up never reaches the spoke
    // and never touches the table.
    require_once 'core/reauth.php';
    require_once 'core/enrollment-grant.php';
    $_spoke_auth = reauth_verify($pdo,
        (string)($_POST['reauth_password'] ?? ''),
        (string)($_POST['reauth_totp'] ?? ''));

    $_spoke_token_digest = ($spoke_token !== '') ? snap_enrollment_grant_digest($spoke_token) : '';
    $_hub_origin         = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
    $_hub_admin_id       = (int)($_SESSION['user_id'] ?? 0);
    $_hub_remote_addr    = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $_hub_stepup_at      = 0;
    $_reg_reject_reason  = '';

    if (!$_spoke_auth['ok']) {
        $err = 'Spoke registration blocked: ' . $_spoke_auth['error'];
        $_reg_reject_reason = 'reauth_failed';
    } elseif (empty($spoke_url) || empty($spoke_token)) {
        $_hub_stepup_at = time();
        $err = "Spoke URL and registration token are required.";
        $_reg_reject_reason = 'missing_input';
    } else {
        $_hub_stepup_at = time();
        // Normalize URL
        if (!preg_match('~^https?://~i', $spoke_url)) {
            $spoke_url = 'https://' . $spoke_url;
        }
        $spoke_url = rtrim($spoke_url, '/');

        // SSRF guard — reject private/loopback addresses
        if (snap_is_private_url($spoke_url)) {
            $err = "Spoke URL must be a publicly accessible HTTPS address.";
            $_reg_reject_reason = 'private_url';
        }

        if (!isset($err)) {
        // Call the spoke's handshake endpoint
        $handshake_data = [
            'site_url' => BASE_URL,
            'site_name' => $settings['site_name'] ?? 'SnapSmack Hub',
            'token' => $spoke_token
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $spoke_url . '/api.php?route=multisite/handshake',
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($handshake_data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json'
            ]
        ]);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err = curl_error($ch);
        curl_close($ch);

        if ($http_code === 401) {
            $err = 'The spoke rejected the registration token. Generate a fresh token in Multisite Management on the spoke for this hub address.';
            $_reg_reject_reason = 'spoke_rejected_401';
        } elseif (!$response || $http_code !== 200) {
            $err = "Failed to contact spoke: " . ($curl_err ?: "HTTP $http_code");
            $_reg_reject_reason = 'spoke_unreachable';
        } else {
            $response_data = json_decode($response, true);

            if (empty($response_data['ok']) || empty($response_data['api_key'])) {
                $err = "Handshake failed: " . ($response_data['error'] ?? 'Unknown error');
                $_reg_reject_reason = 'handshake_failed';
            } else {
                // api_key     = key hub presents when calling spoke (hub→spoke auth, FULL)
                // api_key_outbound = key spoke presents when calling hub (spoke→hub auth)
                // api_key_backup = least-privilege hub→spoke key for backup/* only (0.7.261)
                $api_key_local  = $response_data['api_key'];
                $api_key_remote = $response_data['api_key_outbound'] ?? '';
                $api_key_backup = $response_data['api_key_backup']  ?? '';

                // Belt-and-suspenders: ensure the column exists on this hub.
                try {
                    $pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS api_key_backup varchar(255) NOT NULL DEFAULT ''");
                } catch (PDOException $e) { /* present already, or unsupported syntax — canonical covers it */ }

                // Store the spoke
                $stmt = $pdo->prepare("
                    INSERT INTO snap_multisite_nodes
                    (role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status, connected_at)
                    VALUES (?, ?, ?, ?, ?, ?, 'active', NOW())
                    ON DUPLICATE KEY UPDATE
                        role           = VALUES(role),
                        api_key_local  = VALUES(api_key_local),
                        api_key_remote = VALUES(api_key_remote),
                        api_key_backup = VALUES(api_key_backup),
                        status         = 'active',
                        site_name      = VALUES(site_name),
                        connected_at   = NOW()
                ");

                try {
                    $stmt->execute(['spoke', $spoke_url, $spoke_name, $api_key_local, $api_key_remote, $api_key_backup]);
                    // SECAUDIT 061 (B + C): retain hub-side approval provenance
                    // (grant digest, approving admin, step-up timestamp) alongside
                    // the enrollment event.
                    snap_enrollment_audit($pdo, 'consumed', [
                        'grant_digest' => $_spoke_token_digest,
                        'spoke_origin' => $spoke_url,
                        'hub_origin'   => $_hub_origin,
                        'admin_id'     => $_hub_admin_id,
                        'stepup_at'    => $_hub_stepup_at,
                        'remote_addr'  => $_hub_remote_addr,
                    ]);
                    $msg = "Spoke registered successfully: {$spoke_name}";
                } catch (PDOException $e) {
                    $err = "Database error: " . $e->getMessage();
                    $_reg_reject_reason = 'db_error';
                }
            }
        }
        } // end SSRF guard
    }

    if (isset($err)) {
        snap_enrollment_audit($pdo, 'rejected', [
            'reason'       => $_reg_reject_reason !== '' ? $_reg_reject_reason : 'register_failed',
            'grant_digest' => $_spoke_token_digest,
            'spoke_origin' => $spoke_url,
            'hub_origin'   => $_hub_origin,
            'admin_id'     => $_hub_admin_id,
            'stepup_at'    => $_hub_stepup_at,
            'remote_addr'  => $_hub_remote_addr,
        ]);
    }
}

// Manual ping a spoke (hub-initiated heartbeat for a single node)
// POST-only: prevents CSRF via crafted links
if (isset($_POST['ping']) && isset($_POST['ping_id'])) {
    $node_id = (int)$_POST['ping_id'];
    $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke' LIMIT 1");
    $stmt->execute([$node_id]);
    $n = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($n) {
        $url = rtrim($n['site_url'], '/') . '/api.php?route=multisite/heartbeat';
        $ch  = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $n['api_key_local'],
                'Accept: application/json',
            ],
        ]);
        $hb_raw  = curl_exec($ch);
        $hb_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($hb_raw && $hb_code === 200) {
            $hb = json_decode($hb_raw, true);
            if (!empty($hb['ok'])) {
                $pdo->prepare("
                    UPDATE snap_multisite_nodes SET
                        software_version   = ?,
                        post_count         = ?,
                        image_count        = ?,
                        pending_comments   = ?,
                        last_backup_at     = ?,
                        last_backup_size   = ?,
                        last_backup_dest   = ?,
                        last_backup_status = ?,
                        disk_usage_bytes   = ?,
                        site_tagline       = ?,
                        update_track       = ?,
                        installed_skins    = ?,
                        active_skin        = ?,
                        fediverse_enabled    = ?,
                        fedboard_sso_enabled   = ?,
                        fediverse_followers  = ?,
                        fediverse_following  = ?,
                        fediverse_likes      = ?,
                        fediverse_boosts     = ?,
                        fediverse_replies    = ?,
                        last_seen_at       = NOW(),
                        status             = 'active'
                    WHERE id = ?
                ")->execute([
                    preg_replace('/^[^0-9]+/', '', $hb['version'] ?? '') ?: null,
                    $hb['post_count']         ?? 0,
                    $hb['image_count']        ?? 0,
                    $hb['pending_comments']   ?? 0,
                    $hb['last_backup_at']     ?? null,
                    $hb['last_backup_size']   ?? null,
                    $hb['last_backup_dest']   ?? null,
                    ms_norm_backup_status($hb['last_backup_status'] ?? 'unknown'),
                    $hb['disk_usage_bytes']   ?? null,
                    $hb['site_tagline']       ?? null,
                    $hb['update_track']       ?? 'stable',
                    isset($hb['installed_skins']) && is_array($hb['installed_skins'])
                        ? json_encode($hb['installed_skins']) : null,
                    (string)($hb['active_skin'] ?? ''),
                    (int)($hb['fediverse_enabled'] ?? 0),
                    (int)($hb['fedboard_sso_enabled'] ?? 0),
                    (int)($hb['fediverse_followers'] ?? 0),
                    (int)($hb['fediverse_following'] ?? 0),
                    (int)($hb['fediverse_likes'] ?? 0),
                    (int)($hb['fediverse_boosts'] ?? 0),
                    (int)($hb['fediverse_replies'] ?? 0),
                    $n['id'],
                ]);
                $msg = "Ping OK — {$n['site_name']} is online (HTTP {$hb_code}).";
            } else {
                $msg = "Ping reached {$n['site_name']} but got an error response.";
            }
        } else {
            $pdo->prepare("UPDATE snap_multisite_nodes SET status = 'offline' WHERE id = ?")->execute([$node_id]);
            $err = "Could not reach {$n['site_name']} — HTTP {$hb_code}.";
        }
    } else {
        $err = "Spoke not found.";
    }
}

// Disconnect spoke (POST-only: prevents CSRF via crafted links)
if (isset($_POST['disconnect'])) {
    $node_id = (int)$_POST['disconnect'];

    // Get the spoke info
    $stmt = $pdo->prepare("SELECT site_url, api_key_local FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke'");
    $stmt->execute([$node_id]);
    $node = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($node) {
        // SS-1054: this used to be fire-and-forget — it discarded the curl result
        // and deleted the hub's record regardless. If the spoke was down, slow or
        // returned an error, the hub forgot it while the spoke kept its row and a
        // LIVE api_key_local, so the admin was told access was revoked when it was
        // not. Remove our side only once the spoke CONFIRMS it wiped its record
        // (HTTP 200). Otherwise keep the relationship and say plainly that the
        // spoke's key is still live, so the owner retries rather than trusting a
        // revocation that did not happen.
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => rtrim($node['site_url'], '/') . '/api.php?route=multisite/disconnect',
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $node['api_key_local'],
                'Accept: application/json',
            ],
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $dc_resp = curl_exec($ch);
        $dc_code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $dc_err  = curl_error($ch);
        curl_close($ch);

        if ($dc_code === 200) {
            // Spoke confirmed: it deleted its record and cleared the keys. Safe
            // to delete our side — clean slate for re-registration.
            $pdo->prepare("DELETE FROM snap_multisite_nodes WHERE id = ?")->execute([$node_id]);
            require_once 'core/enrollment-grant.php';
            snap_enrollment_audit($pdo, 'revoked', [
                'reason'       => 'hub_disconnect',
                'spoke_origin' => rtrim((string)$node['site_url'], '/'),
                'hub_origin'   => defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '',
                'admin_id'     => (int)($_SESSION['user_id'] ?? 0),
                'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
            ]);
            $msg = "Spoke disconnected and removed. The spoke confirmed and revoked its key.";
        } else {
            // Do NOT delete: the spoke still holds a live api_key_local, and
            // forgetting it here would leave that key valid with no record of it.
            $err = "Not removed: the spoke did not confirm the disconnect ("
                 . ($dc_err !== '' ? $dc_err : "HTTP {$dc_code}")
                 . "). Its key is still live. Retry when the spoke is reachable; "
                 . "if it is permanently gone, rotate the relationship keys or take "
                 . "the spoke down so the key cannot be used.";
        }
    }
}

// Disconnect from hub
if (isset($_POST['disconnect_hub'])) {
    $_hub_row = $pdo->query("SELECT site_url FROM snap_multisite_nodes WHERE role = 'hub' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("DELETE FROM snap_multisite_nodes WHERE role = 'hub' LIMIT 1")->execute();
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
        ->execute(['multisite_reg_token', '', '']);
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = ?")
        ->execute(['multisite_reg_token_expires', '0', '0']);
    require_once 'core/enrollment-grant.php';
    snap_enrollment_audit($pdo, 'revoked', [
        'reason'       => 'spoke_disconnect',
        'spoke_origin' => defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '',
        'hub_origin'   => rtrim((string)($_hub_row['site_url'] ?? ''), '/'),
        'admin_id'     => (int)($_SESSION['user_id'] ?? 0),
        'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
    ]);
    $msg = "Disconnected from hub.";
}

// --- SPOKE: hub-permission consent gates ------------------------------------
// Powerful inbound hub actions (update / skin / sso / backup-pull) are OFF by
// default. Switching one ON requires step-up auth (password + 2FA when enrolled)
// so a hijacked session or compromised hub can't quietly grant itself access.
// Turning things OFF is always allowed (it reduces access).
if (isset($_POST['save_hub_perms']) && $multisite_role === 'spoke') {
    $perm_map = [
        'perm_update' => 'multisite_allow_update',
        'perm_skin'   => 'multisite_allow_skin',
        'perm_sso'    => 'multisite_allow_sso',
        'perm_backup' => 'multisite_allow_backup',
    ];

    // Is this submission turning anything ON that is currently off?
    $enabling = false;
    foreach ($perm_map as $field => $skey) {
        $new = !empty($_POST[$field]) ? '1' : '0';
        if ($new === '1' && (($settings[$skey] ?? '0') !== '1')) { $enabling = true; break; }
    }

    $allowed = true;
    if ($enabling) {
        require_once 'core/reauth.php';
        $ra = reauth_verify($pdo,
            (string)($_POST['reauth_password'] ?? ''),
            (string)($_POST['reauth_totp'] ?? ''));
        if (!$ra['ok']) {
            $allowed = false;
            $err = 'Permission change blocked: ' . $ra['error'];
        }
    }

    if ($allowed) {
        $up = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
        foreach ($perm_map as $field => $skey) {
            $val = !empty($_POST[$field]) ? '1' : '0';
            $up->execute([$skey, $val]);
            $settings[$skey] = $val;
        }
        $msg = 'Hub permissions updated.';
    }
}

// --- PUSH UPDATE TO SPOKE(S) ---
// Hub triggers a remote update on one or all behind-spokes.
$is_ajax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');
if (isset($_POST['set_spoke_track'])) {
    if ($multisite_role !== 'hub') {
        $err = "Only a hub can set a spoke's update track.";
    } else {
        $spoke_id = (int)($_POST['spoke_id'] ?? 0);
        $track    = (string)($_POST['update_track'] ?? '');
        if (!in_array($track, ['stable', 'dev'], true)) {
            $err = 'Invalid update track.';
        } else {
            $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke' LIMIT 1");
            $stmt->execute([$spoke_id]);
            $tn = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$tn) {
                $err = 'Spoke not found.';
            } else {
                // Guard: never let a dev-build spoke be silently stranded on the
                // stable track. If it runs a dev build (version ends in D) and the
                // hub is flipping it to BORING (stable), the updater will report
                // up_to_date forever (stable trails the dev build) and code-level
                // VAX fixes cannot reach it. Refuse unless the one-shot force_track
                // override is present. Fetch-free: judged on the spoke's reported
                // version with no snapsmack.ca round-trip, so the flip never depends
                // on SC being reachable.
                // Dev build = version ends in a digit + D (mirrors core updater's
                // updater_is_dev_version(), inlined deliberately: requiring
                // core/updater.php here would run its include-time .htaccess
                // self-heal + pubkey plant on every flip, which a track change
                // must not trigger).
                $spoke_ver    = (string)($tn['software_version'] ?? '');
                $spoke_is_dev = (bool) preg_match('/\d[Dd]$/', trim($spoke_ver));
                if ($track === 'stable' && $spoke_is_dev && empty($_POST['force_track'])) {
                    $err = 'Refused: ' . ($tn['site_name'] ?? $tn['site_url']) . ' runs dev build '
                         . $spoke_ver . ', which is ahead of the current stable release. Moving it to '
                         . 'the BORING (stable) track would stop all updates AND block code-level VAX '
                         . 'fixes until a stable release passes ' . $spoke_ver . '. To actually downgrade, '
                         . 'reinstall a stable build on that spoke. (Re-submit with the force override to '
                         . 'proceed anyway.)';
                } else {
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/updates/track',
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => json_encode(!empty($_POST['force_track']) ? ['track' => $track, 'force_track' => 1] : ['track' => $track]),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: Bearer ' . $tn['api_key_local'],
                        'Content-Type: application/json',
                        'Accept: application/json',
                    ],
                ]);
                $raw  = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $cerr = curl_error($ch);
                curl_close($ch);
                $data = json_decode((string)$raw, true);

                // The track endpoint first shipped in 0.7.456. If an older
                // spoke does not know it, bring that spoke to the current
                // stable maintenance release, then retry the requested track
                // change. This keeps the hub selector usable across the
                // version boundary instead of exposing an "unknown endpoint"
                // dead end to the owner.
                $legacy_track_endpoint = (
                    !$cerr
                    && $code === 404
                    && stripos((string)($data['error'] ?? ''), 'unknown multisite endpoint') !== false
                );
                if ($legacy_track_endpoint) {
                    $uch = curl_init();
                    curl_setopt_array($uch, [
                        CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/updates/trigger',
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => '',
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_SSL_VERIFYPEER => true,
                        CURLOPT_TIMEOUT        => 120,
                        CURLOPT_HTTPHEADER     => [
                            'Authorization: Bearer ' . $tn['api_key_local'],
                            'Accept: application/json',
                            'Content-Length: 0',
                        ],
                    ]);
                    $uraw  = curl_exec($uch);
                    $ucode = curl_getinfo($uch, CURLINFO_HTTP_CODE);
                    $ucerr = curl_error($uch);
                    curl_close($uch);
                    $udata = json_decode((string)$uraw, true);

                    if (!$ucerr && $ucode === 200 && !empty($udata['ok'])) {
                        if (!empty($udata['to_version'])) {
                            $clean_ver = preg_replace('/^[^0-9]+/', '', $udata['to_version']);
                            $pdo->prepare("UPDATE snap_multisite_nodes SET software_version = ? WHERE id = ?")
                                ->execute([$clean_ver, $spoke_id]);
                        }

                        $rch = curl_init();
                        curl_setopt_array($rch, [
                            CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/updates/track',
                            CURLOPT_POST           => true,
                            CURLOPT_POSTFIELDS     => json_encode(!empty($_POST['force_track']) ? ['track' => $track, 'force_track' => 1] : ['track' => $track]),
                            CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_SSL_VERIFYPEER => true,
                            CURLOPT_TIMEOUT        => 15,
                            CURLOPT_HTTPHEADER     => [
                                'Authorization: Bearer ' . $tn['api_key_local'],
                                'Content-Type: application/json',
                                'Accept: application/json',
                            ],
                        ]);
                        $raw  = curl_exec($rch);
                        $code = curl_getinfo($rch, CURLINFO_HTTP_CODE);
                        $cerr = curl_error($rch);
                        curl_close($rch);
                        $data = json_decode((string)$raw, true);
                    } else {
                        $update_detail = $ucerr ?: ($udata['error'] ?? ('HTTP ' . $ucode));
                        $cerr = 'The spoke must update before its track can be changed: ' . $update_detail;
                    }
                }

                if ($cerr || $code !== 200 || empty($data['ok'])) {
                    $detail = $cerr ?: ($data['error'] ?? ('HTTP ' . $code));
                    $err = 'Could not change track for ' . ($tn['site_name'] ?? $tn['site_url']) . ': ' . $detail;
                } else {
                    $pdo->prepare("UPDATE snap_multisite_nodes SET update_track = ? WHERE id = ?")
                        ->execute([$track, $spoke_id]);
                    $msg = ($tn['site_name'] ?? $tn['site_url']) . ' is now on the '
                         . ($track === 'dev' ? "BITCHIN'" : 'BORING') . ' track.';
                }
                }
            }
        }
    }
}

// --- RUN FEDIVERSE JOBS ON SPOKE(S) (fills the FEDBOARD picker) ---
// Tell a spoke to run its own fediverse/relay sweep, which pulls the mesh roster
// and fills its site-picker. run_jobs (single spoke_id) is the AJAX endpoint the
// progress driver calls once per spoke so a 20-spoke run never blocks on one slow
// site; run_jobs_all is the no-JS fallback that loops server-side. Same hub->spoke
// key + endpoint pattern as push_update.
if ((isset($_POST['run_jobs']) || isset($_POST['run_jobs_all'])) && $multisite_role === 'hub') {
    if (isset($_POST['run_jobs_all'])) {
        $job_nodes = $pdo->query(
            "SELECT id, site_url, site_name, api_key_local FROM snap_multisite_nodes
             WHERE role = 'spoke' AND status = 'active'"
        )->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $pdo->prepare(
            "SELECT id, site_url, site_name, api_key_local FROM snap_multisite_nodes
             WHERE id = ? AND role = 'spoke' LIMIT 1"
        );
        $stmt->execute([(int)($_POST['spoke_id'] ?? 0)]);
        $job_nodes = array_filter([$stmt->fetch(PDO::FETCH_ASSOC)]);
    }

    $job_results = []; $job_ok = 0; $job_fail = 0;
    foreach ($job_nodes as $tn) {
        if (!$tn) continue;
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/jobs/run',
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $tn['api_key_local'],
                'Accept: application/json',
                'Content-Length: 0',
            ],
        ]);
        $raw  = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data   = json_decode((string)$raw, true);
        $ok     = ($code === 200 && !empty($data['ok']));
        $ok ? $job_ok++ : $job_fail++;
        $roster = $data['roster'] ?? null;
        $job_results[] = [
            'name'  => $tn['site_name'] ?? $tn['site_url'],
            'ok'    => $ok,
            'added' => is_array($roster) ? (int)($roster['added'] ?? 0) : 0,
        ];
    }

    // AJAX (per-spoke progress driver): return JSON, skip full page render.
    if ($is_ajax) {
        if (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json');
        echo json_encode(['results' => $job_results]);
        exit;
    }
    $msg = sprintf(
        'Ran fediverse jobs on %d spoke(s)%s — site-pickers refreshed.',
        $job_ok, $job_fail ? " ($job_fail unreachable — retry those)" : ''
    );
}

if (isset($_POST['push_update']) || isset($_POST['push_update_all'])) {
    if ($multisite_role !== 'hub') {
        $err = "Only a hub can push updates.";
    } else {
        // Build list of spoke IDs to update
        if (isset($_POST['push_update_all'])) {
            // All spokes that are behind the hub version (strictly older, not just different)
            $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE role = 'spoke' AND status = 'active' AND (software_version IS NULL OR software_version != ?)");
            $stmt->execute([SNAPSMACK_VERSION_SHORT]);
            $all_different = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $target_nodes = array_filter($all_different, fn($n) =>
                empty($n['software_version']) || snap_version_compare(SNAPSMACK_VERSION_SHORT, $n['software_version'], '>')
            );
        } else {
            $spoke_id = (int)($_POST['spoke_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke' LIMIT 1");
            $stmt->execute([$spoke_id]);
            $target_nodes = array_filter([$stmt->fetch(PDO::FETCH_ASSOC)]);
        }

        $update_results = [];
        foreach ($target_nodes as $tn) {
            if (!$tn) continue;
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/updates/trigger',
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => '',
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_TIMEOUT        => 120,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $tn['api_key_local'],
                    'Accept: application/json',
                    'Content-Length: 0',
                ],
            ]);
            $raw  = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cerr = curl_error($ch);
            curl_close($ch);

            $result = ['name' => $tn['site_name'] ?? $tn['site_url']];
            if ($cerr) {
                $result['ok'] = false;
                $result['detail'] = 'cURL error: ' . $cerr;
            } elseif ($code !== 200) {
                $data = json_decode($raw, true);
                $result['ok'] = false;
                $result['detail'] = 'HTTP ' . $code . ': ' . ($data['error'] ?? $raw);
            } else {
                $data = json_decode($raw, true);
                $result['ok'] = true;
                $result['status']   = $data['status'] ?? '';
                $result['from']     = $data['from_version'] ?? '';
                $result['to']       = $data['to_version'] ?? '';
                $result['files']    = $data['files_updated'] ?? 0;
                $result['migs']     = $data['migrations'] ?? 0;
                $result['errors']   = $data['errors'] ?? [];

                // SS-1284: HTTP 200 is not "clean". A spoke can update, stamp its
                // version and answer OK while its SMACKBACK manifest still
                // describes the PRE-UPDATE files — which is exactly how
                // strathmore.pics reached LOCKOUT with the fleet board showing
                // green. The spoke now reports this; consume it, or the report
                // is decoration.
                //
                // A spoke that has not yet taken this fix sends no 'smackback'
                // key at all. Treat that as UNKNOWN, not as a failure: it is the
                // behaviour we have always had, and painting 27 old spokes amber
                // would bury the real ones.
                $sb = (isset($data['smackback']) && is_array($data['smackback'])) ? $data['smackback'] : null;
                if ($sb === null) {
                    $result['smackback'] = null;
                } else {
                    $baseline_refreshed = !empty($sb['baseline_refreshed']);
                    $package_missing    = !empty($sb['package_missing']);
                    $result['smackback'] = [
                        'baseline_refreshed' => $baseline_refreshed,
                        'package_missing'    => $package_missing,
                    ];
                    if (!$baseline_refreshed || $package_missing) {
                        // The update itself succeeded, so this is not ok=false —
                        // but it must NOT read as a clean success on the board.
                        $result['warn']        = true;
                        $result['warn_detail'] = !$baseline_refreshed
                            ? 'Updated, but the SMACKBACK baseline was NOT refreshed — this spoke will false-breach on its next verify. See SS-1284.'
                            : 'Updated, but the package was missing at finalize; an existing breach was not cleared. See SS-1284.';
                        error_log('SnapSmack hub: spoke ' . (string)($tn['site_url'] ?? $tn['id'])
                            . ' updated with a SMACKBACK problem — ' . $result['warn_detail']);
                    }
                }
                // Refresh DB version
                if (!empty($data['to_version'])) {
                    $clean_ver = preg_replace('/^[^0-9]+/', '', $data['to_version']);
                    $pdo->prepare("UPDATE snap_multisite_nodes SET software_version = ?, status = 'active', last_seen_at = NOW() WHERE id = ?")
                        ->execute([$clean_ver, $tn['id']]);
                }

                // Extraction ran inside the spoke's OLD PHP request. Make a
                // second authenticated request so completion hooks execute from
                // the newly installed controller/updater instead of stale
                // in-memory code. A version match is not deployment completion.
                $fch = curl_init();
                curl_setopt_array($fch, [
                    CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/updates/finalize',
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => '',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_TIMEOUT        => 30,
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: Bearer ' . $tn['api_key_local'],
                        'Accept: application/json',
                        'Content-Length: 0',
                    ],
                ]);
                $fraw  = curl_exec($fch);
                $fcode = (int)curl_getinfo($fch, CURLINFO_HTTP_CODE);
                $fcerr = curl_error($fch);
                curl_close($fch);
                $fdata = json_decode((string)$fraw, true);

                if ($fcerr || $fcode !== 200 || empty($fdata['ok'])) {
                    $result['ok'] = false;
                    $result['status'] = 'updated_not_finalized';
                    $result['detail'] = $fcerr ?: ($fdata['error'] ?? ('Finalize HTTP ' . $fcode));
                } else {
                    $result['finalized'] = true;
                    $result['public_site'] = $fdata['public_site'] ?? null;
                }
            }
            $update_results[] = $result;
        }
        // AJAX: return JSON, skip full page render
        if ($is_ajax) {
            if (ob_get_level()) ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['results' => $update_results]);
            exit;
        }
    }
}

// --- PUSH MAINTENANCE MODE TO SPOKE(S) ---
if (isset($_POST['push_maintenance']) || isset($_POST['push_maintenance_all'])) {
    if ($multisite_role !== 'hub') {
        $err = "Only a hub can set spoke maintenance mode.";
    } else {
        $mode = (int)($_POST['maintenance_mode'] ?? 0); // 1 = on, 0 = off

        if (isset($_POST['push_maintenance_all'])) {
            $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE role = 'spoke' AND status = 'active'");
            $stmt->execute();
            $target_nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $spoke_id = (int)($_POST['spoke_id'] ?? 0);
            $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke' LIMIT 1");
            $stmt->execute([$spoke_id]);
            $target_nodes = array_filter([$stmt->fetch(PDO::FETCH_ASSOC)]);
        }

        $maintenance_results = [];
        foreach ($target_nodes as $tn) {
            if (!$tn) continue;
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/maintenance/set',
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode(['mode' => $mode]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $tn['api_key_local'],
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
            ]);
            $raw  = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cerr = curl_error($ch);
            curl_close($ch);

            $result = ['name' => $tn['site_name'] ?? $tn['site_url'], 'id' => $tn['id']];
            if ($cerr || $code !== 200) {
                $result['ok']     = false;
                $result['detail'] = $cerr ?: ('HTTP ' . $code);
            } else {
                $data = json_decode($raw, true);
                $result['ok']   = !empty($data['ok']);
                $result['mode'] = $data['maintenance_mode'] ?? $mode;
                if ($result['ok']) {
                    $pdo->prepare("UPDATE snap_multisite_nodes SET maintenance_mode = ? WHERE id = ?")
                        ->execute([$mode, $tn['id']]);
                }
            }
            $maintenance_results[] = $result;
        }

        // Auto-heal the blogroll: any spoke that just flipped maintenance state
        // must be added to / removed from every peer's snapshot immediately,
        // without the operator visiting the blogroll page and clicking Push.
        if (array_filter($maintenance_results, fn($r) => !empty($r['ok']))) {
            require_once 'core/blogroll-push.php';
            blogroll_push_to_all_spokes($pdo, $settings);
        }

        if ($is_ajax) {
            if (ob_get_level()) ob_end_clean();
            header('Content-Type: application/json');
            echo json_encode(['results' => $maintenance_results]);
            exit;
        }
    }
}

// --- PUSH ALL INSTALLED SKINS TO ALL ACTIVE SPOKES ---
// One hub request per spoke. Each spoke receives only registry packages for
// skins it has reported as installed, then performs the signed reinstalls
// locally and returns a per-skin result set.
if (isset($_POST['push_all_skins_all_spokes'])) {
    if ($multisite_role !== 'hub') {
        $err = "Only a hub can push skin reinstalls.";
    } else {
        // Default is "only what is behind". A full reinstall is a separate,
        // explicit action, because it costs every site a download of every
        // skin it has and the owner asked for one button that updates only
        // what is older. (SS-1034.)
        $bulk_force   = !empty($_POST['push_all_skins_force']);
        $registry_url = $settings['skin_registry_url'] ?? SKIN_REGISTRY_DEFAULT_URL;
        // FRESH, never the session cache. Publishing a package warms that
        // cache, and publishing then pushing is the owner's actual sequence,
        // so a cached registry handed every spoke the PREVIOUS download URL
        // and signature while the hub reported a clean push. (SS-1023.)
        $reg          = skin_registry_fetch($registry_url, true);
        $bulk_registry = $reg['skins'] ?? [];

        if (empty($bulk_registry)) {
            $err = "Skin registry unavailable -- no packages were pushed.";
        } else {
            $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE role = 'spoke' AND status = 'active'");
            $stmt->execute();
            $target_nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $skin_results = [];

            // THE HUB IS PART OF THE FLEET. SS-1072 fixed the single-skin fleet
            // push (push_skin_all) to install on the hub too; this bulk handler
            // -- "Update Every Spoke That Is Behind" (push_all_skins_all_spokes)
            // -- is the sibling path and had the SAME gap: its target query is
            // role='spoke' only, and nothing installed on the hub, so a bulk
            // update left the hub on the old skins while every spoke moved. Same
            // rule as the single push: the hub installs its OWN stale skins
            // first (all of them under force), from the same fresh registry,
            // before the spokes. The hub is never freshly given a skin it does
            // not already have on disk. multisite_allow_skin is not consulted:
            // this is the owner on their own hub admin, not a remote write.
            require_once __DIR__ . '/core/skin-manifest.php';
            require_once __DIR__ . '/core/skin-registry.php';
            require_once __DIR__ . '/core/release-pubkey.php';
            $hub_key   = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';
            $hub_label = (string)($settings['site_name'] ?? '') !== ''
                       ? (string)$settings['site_name'] . ' (this hub)' : 'This hub';
            $hub_updated = [];   // slug vX -> vY actually installed
            $hub_current = [];   // already on the registry version
            $hub_unknown = [];   // version could not be compared, sent anyway
            $hub_failed  = [];   // install refused or errored
            foreach (glob(__DIR__ . '/skins/*/manifest.json') ?: [] as $hub_mf_path) {
                $hub_slug = basename(dirname($hub_mf_path));
                $rskin = $bulk_registry[$hub_slug] ?? null;
                if (!$rskin || empty($rskin['download_url'])) continue;  // not a registry skin
                $hub_mf  = load_skin_manifest($hub_slug);
                $hub_ver = trim((string)($hub_mf['version'] ?? ''));
                $reg_ver = trim((string)($rskin['version'] ?? ''));
                if (!$bulk_force) {
                    if ($reg_ver === '' || $hub_ver === '') {
                        $hub_unknown[] = $hub_slug;        // fall through and install
                    } elseif (!skin_fleet_is_behind($rskin, snap_release_version_with_epoch($hub_mf))) {
                        // Epoch-aware: a bare compare called the hub's own
                        // RATIONAL GEO 2.1.46 "current" against 0.7.47 epoch 1.
                        $hub_current[] = $hub_slug . ' v' . $hub_ver;
                        continue;
                    }
                }
                $hub_res = skin_registry_install(
                    $hub_slug, $rskin['download_url'], $rskin['signature'] ?? '',
                    $hub_key, (int)($rskin['download_size'] ?? 0));
                if (empty($hub_res['success'])) {
                    $hub_failed[] = $hub_slug . ': ' . (string)($hub_res['message'] ?? 'install failed');
                    continue;
                }
                $installed_manifest = json_decode((string)@file_get_contents($hub_mf_path), true);
                $installed_version = trim((string)($installed_manifest['version'] ?? ''));
                $installed_epoch = (int)($installed_manifest['version_epoch'] ?? 0);
                $reg_epoch       = (int)($rskin['version_epoch'] ?? 0);
                if ($reg_ver !== '' && $reg_ver === $installed_version && $installed_epoch !== $reg_epoch) {
                    $hub_failed[] = $hub_slug . ': version not verified (expected epoch ' . $reg_epoch . ':' . $reg_ver
                        . ', found ' . $installed_epoch . ':' . $installed_version . ')';
                    continue;
                }
                if ($reg_ver === '' || $reg_ver !== $installed_version) {
                    $hub_failed[] = $hub_slug . ': version not verified (expected ' . ($reg_ver ?: 'unknown')
                        . ', found ' . ($installed_version ?: 'unknown') . ')';
                    continue;
                }
                $hub_updated[] = $hub_slug . ' v' . $installed_version;
            }
            if ($hub_updated || $hub_failed || $hub_current || $hub_unknown) {
                $hub_detail = $hub_updated
                    ? (count($hub_updated) . ' skin' . (count($hub_updated) === 1 ? '' : 's') . ' updated.')
                    : 'Nothing to do.';
                if ($hub_current) $hub_detail .= ' Already current: ' . implode(', ', $hub_current) . '.';
                if ($hub_unknown) $hub_detail .= ' Version could not be compared, so reinstalled anyway: ' . implode(', ', $hub_unknown) . '.';
                if ($hub_failed)  $hub_detail .= ' FAILED: ' . implode('; ', $hub_failed) . '.';
                $skin_results[] = [
                    'name'    => $hub_label,
                    'ok'      => empty($hub_failed),
                    'skipped' => empty($hub_updated) && empty($hub_failed),
                    'detail'  => $hub_detail,
                ];
                if ($hub_updated) skin_registry_clear_cache();
            }

            foreach ($target_nodes as $tn) {
                $installed_raw = $tn['installed_skins'] ?? '';
                $installed     = ($installed_raw === '' || $installed_raw === null)
                    ? null
                    : json_decode($installed_raw, true);

                if (!is_array($installed)) {
                    $skin_results[] = [
                        'name'    => $tn['site_name'] ?? $tn['site_url'],
                        'ok'      => false,
                        'skipped' => true,
                        'detail'  => 'Skipped -- installed skins not reported yet; run a heartbeat first.',
                    ];
                    continue;
                }

                // ONLY WHAT IS ACTUALLY BEHIND. The bulk push used to package
                // every skin a spoke had installed and reinstall all of them,
                // whatever version they were already on, so a fleet of 25
                // sites re-downloaded and re-unpacked dozens of unchanged
                // skins to deliver one changed file. The hub already knows
                // each spoke's installed version: the heartbeat stores
                // installed_skins as {slug: version}. Compare it with the
                // registry and send only the ones that are older. FORCE
                // remains available as its own action for a deliberate full
                // reinstall. (SS-1034.)
                //
                // OLDER MUST READ THE EPOCH. This compared bare numbers until
                // the multisite false-success fix, so after the 27 Nov
                // re-baseline every spoke on RATIONAL GEO 2.1.46 was "already
                // current" against 0.7.47 epoch 1, skipped, and reported OK.
                // skin_fleet_is_behind() is the comparison the per-site Skin
                // Updates screen uses.
                $packages   = [];
                $current    = [];   // already on the registry version
                $unknown    = [];   // spoke or registry did not say
                foreach ($installed as $slug => $installedVersion) {
                    $rskin = $bulk_registry[$slug] ?? null;
                    if (!$rskin || empty($rskin['download_url'])) continue;
                    $registryVersion = trim((string)($rskin['version'] ?? ''));
                    $spokeVersion    = trim((string)($installedVersion ?? ''));
                    if (!$bulk_force) {
                        if ($registryVersion === '' || $spokeVersion === '') {
                            // Never silently skip on an absent version. Send it,
                            // and say it could not be compared, so "skipped"
                            // always means "checked and already current".
                            $unknown[] = $slug;
                        } elseif (!skin_fleet_is_behind($rskin, $spokeVersion)) {
                            $current[] = $slug . ' v' . skin_fleet_version_label($spokeVersion);
                            continue;
                        }
                    }
                    $packages[] = [
                        'skin_slug'    => $slug,
                        'download_url' => $rskin['download_url'],
                        'signature'    => $rskin['signature'] ?? '',
                        // What this push is FOR. The spoke echoes it back
                        // beside the version it actually ended up running, so
                        // the hub can tell a real update from a reinstall of
                        // the same old package.
                        'version'      => (string)($rskin['version'] ?? ''),
                        // And its epoch, which the hub verifies against the
                        // spoke's epoch_installed (room 11705).
                        'version_epoch' => (int)($rskin['version_epoch'] ?? 0),
                        // Carried so a spoke can tell a half-published
                        // package from a network fault it does not have.
                        'download_size' => (int)($rskin['download_size'] ?? 0),
                    ];
                }

                if (empty($packages)) {
                    $skin_results[] = [
                        'name'    => $tn['site_name'] ?? $tn['site_url'],
                        'ok'      => true,
                        'skipped' => true,
                        'detail'  => $current
                            ? 'Nothing to do -- already current: ' . implode(', ', $current) . '.'
                            : 'Skipped -- no installed skins have registry packages.',
                    ];
                    continue;
                }

                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/skins/reinstall-all',
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => json_encode(['skins' => $packages]),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_TIMEOUT        => max(120, count($packages) * 120),
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: Bearer ' . $tn['api_key_local'],
                        'Content-Type: application/json',
                        'Accept: application/json',
                    ],
                ]);
                $raw  = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $cerr = curl_error($ch);
                curl_close($ch);

                $result = ['name' => $tn['site_name'] ?? $tn['site_url']];
                if ($cerr || $code !== 200) {
                    $data             = $raw ? (json_decode($raw, true) ?? []) : [];
                    $result['ok']     = false;
                    $result['detail'] = $cerr ?: ('HTTP ' . $code . (isset($data['error']) ? ': ' . $data['error'] : ''));
                } else {
                    $data     = json_decode($raw, true) ?? [];
                    $ok_count = (int)($data['installed'] ?? 0);
                    $fail_count = (int)($data['failed'] ?? 0);

                    // A COUNT IS NOT A VERIFICATION. A spoke that reinstalled
                    // last week's package answers installed=N, failed=0 --
                    // byte for byte the same answer as one that took the
                    // package published a minute ago. That is what let the
                    // owner push the fleet, be told it worked, and then find
                    // sites still on the old skin and install them by hand.
                    // So compare what came back against what was asked for,
                    // and where a spoke cannot say, report NOT VERIFIED
                    // rather than counting it as done. (SS-1023.)
                    // Judged against the HUB's own packages -- slug, version
                    // and epoch -- never the spoke's echo. Each package needs
                    // exactly one successful row for its own slug; a stray,
                    // duplicate or missing row leaves the site unverified
                    // (rooms 11705, 11713).
                    $verdict = skin_fleet_verify_push($packages, (array)($data['results'] ?? []));
                    $stale             = $verdict['stale'];
                    $unverified        = $verdict['unverified'];
                    $epoch_unconfirmed = $verdict['epoch_unconfirmed'];

                    $result['stale']      = $stale;
                    $result['unverified'] = $unverified;
                    $result['epoch_unconfirmed'] = $epoch_unconfirmed;
                    $result['ok'] = $fail_count === 0
                        && $ok_count === count($packages)
                        && count($verdict['verified']) === count($packages)
                        && empty($stale)
                        && empty($unverified)
                        && empty($epoch_unconfirmed);
                    $result['detail'] = $ok_count . ' skin' . ($ok_count === 1 ? '' : 's') . ' updated'
                        . ($fail_count ? '; ' . $fail_count . ' failed' : '') . '.';
                    // Say what was NOT sent and why, so a small number here
                    // reads as "nothing else needed doing" rather than as
                    // work that quietly went missing.
                    if ($current) {
                        $result['detail'] .= ' Already current: ' . implode(', ', $current) . '.';
                    }
                    if ($unknown) {
                        $result['detail'] .= ' Version could not be compared, so sent anyway: '
                            . implode(', ', $unknown) . '.';
                    }
                    if ($stale) {
                        $result['detail'] .= ' STILL ON THE OLD PACKAGE: ' . implode('; ', $stale) . '.';
                    }
                    if ($unverified) {
                        $result['detail'] .= ' NOT VERIFIED (this site did not report which version it ended up on): '
                            . implode(', ', $unverified) . '.';
                    }
                    if ($epoch_unconfirmed) {
                        $result['detail'] .= ' NOT VERIFIED (the version number matches, but this site\'s core does not'
                            . ' report the version epoch, so the new release cannot be told from the old one): '
                            . implode(', ', $epoch_unconfirmed) . '.';
                    }
                    if ($fail_count && !empty($data['results']) && is_array($data['results'])) {
                        $first_failure = null;
                        foreach ($data['results'] as $skin_result) {
                            if (empty($skin_result['ok'])) {
                                $first_failure = $skin_result;
                                break;
                            }
                        }
                        if ($first_failure) {
                            $result['detail'] .= ' First error'
                                . (!empty($first_failure['skin']) ? ' (' . $first_failure['skin'] . ')' : '')
                                . ': ' . ($first_failure['message'] ?? 'unknown error');
                        }
                    }
                }
                $skin_results[] = $result;
            }
        }
    }
}

// --- PUSH SKIN REINSTALL TO SPOKE(S) ---
if (isset($_POST['push_skin']) || isset($_POST['push_skin_all'])) {
    if ($multisite_role !== 'hub') {
        $err = "Only a hub can push skin reinstalls.";
    } else {
        $skin_slug    = trim($_POST['skin_slug']    ?? '');
        $download_url = trim($_POST['download_url'] ?? '');
        $signature    = trim($_POST['signature']    ?? '');
        $download_size = (int)($_POST['download_size'] ?? 0);

        if (!$skin_slug || !$download_url) {
            $err = "Skin slug and download URL are required.";
        } else {
            // WHICH RELEASE THIS PUSH IS FOR -- version and epoch, from the
            // registry entry whose download_url is this package. Every result
            // below is verified against it; without it a result is NOT
            // VERIFIED, never done. This path used to report whatever "ok" the
            // site returned (room 11717, same fault as SS-1023).
            $push_pkg = skin_registry_package_for_push(
                $skin_slug, $download_url,
                $settings['skin_registry_url'] ?? SKIN_REGISTRY_DEFAULT_URL);
            $push_verify = static function (array $reply) use ($push_pkg): array {
                if ($push_pkg === null) {
                    return [false, ' NOT VERIFIED (the hub could not match this package to a registry release, so it cannot tell which version should now be installed).'];
                }
                // The reply's OWN skin slug is judged, never filled in from
                // the request: a reply naming another skin at the same
                // version must not pass (Codex, room 11721).
                $v = skin_fleet_verify_push([$push_pkg], [['ok' => true] + $reply]);
                if (count($v['verified']) === 1) {
                    return [true, ' Verified: ' . $v['verified'][0] . ($push_pkg['version_epoch'] > 0 ? ' (epoch ' . $push_pkg['version_epoch'] . ')' : '') . '.'];
                }
                if ($v['stale'])             return [false, ' STILL ON THE OLD PACKAGE: ' . $v['stale'][0] . '.'];
                if ($v['epoch_unconfirmed']) return [false, ' NOT VERIFIED (the version number matches, but this site\'s core does not report the version epoch): ' . $v['epoch_unconfirmed'][0] . '.'];
                if ($v['unverified'] && !str_contains(implode(' ', $v['unverified']), 'no result came back')) {
                    return [false, ' NOT VERIFIED: ' . implode('; ', $v['unverified']) . '.'];
                }
                return [false, ' NOT VERIFIED (this site did not report which skin and version it ended up on).'];
            };
            if (isset($_POST['push_skin_all'])) {
                $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE role = 'spoke' AND status = 'active'");
                $stmt->execute();
                $target_nodes = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $spoke_id = (int)($_POST['spoke_id'] ?? 0);
                $stmt = $pdo->prepare("SELECT * FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke' LIMIT 1");
                $stmt->execute([$spoke_id]);
                $target_nodes = array_filter([$stmt->fetch(PDO::FETCH_ASSOC)]);
            }

            // GATE: only push a skin update to spokes that ACTUALLY have the
            // skin installed (Sean, 0.7.343). The heartbeat caches each spoke's
            // installed_skins (JSON {slug: version}); a spoke that doesn't have
            // the skin is skipped, not freshly installed. This also naturally
            // mode-gates — a solo blog without a carousel skin simply isn't a
            // target. null = spoke hasn't reported yet (pre-0.7.343 or no sweep):
            // skipped and told to heartbeat first, so we never guess.
            $node_has_skin = function (array $node, string $slug): ?bool {
                $raw = $node['installed_skins'] ?? '';
                if ($raw === '' || $raw === null) return null;
                $map = json_decode($raw, true);
                if (!is_array($map)) return null;
                return array_key_exists($slug, $map);
            };

            // "Update all that are behind" (Fleet skin-status board): with
            // only_stale set we skip any spoke already on skin_version, so a
            // fleet-wide push only touches the spokes that actually need it.
            $only_stale   = !empty($_POST['only_stale']);
            $skin_version = trim($_POST['skin_version'] ?? '');
            // The version to push AS AN ENTRY, epoch included. The board now
            // posts skin_version_epoch beside skin_version. A page rendered
            // before that field existed posts none, so the registry (session
            // copy) supplies the epoch when it describes the same version:
            // without it 0.7.47 epoch 1 read as older than 2.1.46 and every
            // spoke still on 2.1.46 was skipped as "already up to date".
            $skin_want = ['version' => $skin_version,
                          'version_epoch' => (int)($_POST['skin_version_epoch'] ?? 0)];
            if ($only_stale && $skin_version !== '' && $skin_want['version_epoch'] === 0) {
                $stale_reg = skin_registry_fetch($settings['skin_registry_url'] ?? SKIN_REGISTRY_DEFAULT_URL);
                $stale_entry = $stale_reg['skins'][$skin_slug] ?? null;
                if (is_array($stale_entry) && trim((string)($stale_entry['version'] ?? '')) === $skin_version) {
                    $skin_want['version_epoch'] = (int)($stale_entry['version_epoch'] ?? 0);
                }
            }
            $node_skin_ver = function (array $node, string $slug): ?string {
                $raw = $node['installed_skins'] ?? '';
                if ($raw === '' || $raw === null) return null;
                $map = json_decode($raw, true);
                return is_array($map) ? ($map[$slug] ?? null) : null;
            };

            $skin_results = [];
            $eligible     = [];
            foreach ($target_nodes as $tn) {
                if (!$tn) continue;
                $has = $node_has_skin($tn, $skin_slug);
                if ($has === true) {
                    if ($only_stale && $skin_version !== '') {
                        $cur = (string)($node_skin_ver($tn, $skin_slug) ?? '');
                        if ($cur !== '' && skin_fleet_is_behind($skin_want, $cur) === false) {
                            $skin_results[] = ['name' => $tn['site_name'] ?? $tn['site_url'], 'ok' => true, 'skipped' => true,
                                'detail' => 'Skipped — already up to date (v' . skin_fleet_version_label($cur) . ').'];
                            continue;
                        }
                    }
                    $eligible[] = $tn;
                } elseif ($has === false) {
                    $skin_results[] = ['name' => $tn['site_name'] ?? $tn['site_url'], 'ok' => false, 'skipped' => true,
                        'detail' => 'Skipped — this skin is not installed on that spoke.'];
                } else {
                    $skin_results[] = ['name' => $tn['site_name'] ?? $tn['site_url'], 'ok' => false, 'skipped' => true,
                        'detail' => 'Skipped — spoke has not reported its installed skins yet (needs a heartbeat once it is on 0.7.343+).'];
                }
            }

            // SS-1072: THE HUB IS PART OF THE FLEET AND WAS NOT IN THE BATCH.
            //
            // Both selects above read role = 'spoke', and the hub is not a row
            // in snap_multisite_nodes at all, so a fleet-wide skin push has
            // never touched the site running it. Found Textures is the observed
            // case: it served TRUE GRIT 1.3.24 while the published package was
            // 1.3.25, and nothing was broken -- it was simply never a target.
            // Sean asked twice for fleet updates to include the hub.
            //
            // NO HTTP TO ITSELF. A spoke is instructed over its API because it
            // is a different machine; the hub already has the installer in
            // process, so it calls skin_registry_install() directly -- the same
            // function core/multisite-api.php's reinstall endpoint calls, with
            // the same signature verification against the same release public
            // key. Pushing to our own URL would add a network round trip, a
            // second authentication and a new failure mode to do what a
            // function call does.
            //
            // THE TWO GATES ARE THE SPOKE GATES, READ LOCALLY. A spoke's
            // installed_skins comes from its heartbeat; the hub's own answer is
            // on disk, so "already has the skin" is its manifest existing and
            // "is behind" is that manifest's version against the package. The
            // hub is never freshly given a skin it does not have, exactly as no
            // spoke is.
            //
            // ONLY ON A FLEET PUSH. push_skin names one spoke the operator
            // chose, and silently adding the hub to a single-site action would
            // install something they did not ask for.
            //
            // The remote-consent flag multisite_allow_skin is deliberately NOT
            // consulted. It exists because a REMOTE instruction writes files to
            // a site; this is the owner, authenticated on their own hub admin,
            // pressing their own button. Requiring a remote-consent setting for
            // a local action would read as the hub refusing its own operator.
            if (isset($_POST['push_skin_all'])) {
                $hub_label    = (string)($settings['site_name'] ?? '') !== ''
                              ? (string)$settings['site_name'] . ' (this hub)'
                              : 'This hub';
                $hub_manifest = __DIR__ . '/skins/' . $skin_slug . '/manifest.json';
                if (!is_file($hub_manifest)) {
                    $skin_results[] = ['name' => $hub_label, 'ok' => false, 'skipped' => true,
                        'detail' => 'Skipped — this skin is not installed on the hub.'];
                } else {
                    require_once __DIR__ . '/core/skin-manifest.php';
                    $hub_mf  = load_skin_manifest($skin_slug);
                    $hub_ver = (string)($hub_mf['version'] ?? '');
                    if ($only_stale && $skin_version !== '' && $hub_ver !== ''
                        && skin_fleet_is_behind($skin_want, snap_release_version_with_epoch($hub_mf)) === false) {
                        $skin_results[] = ['name' => $hub_label, 'ok' => true, 'skipped' => true,
                            'detail' => 'Skipped — already up to date (v' . $hub_ver . ').'];
                    } else {
                        require_once __DIR__ . '/core/skin-registry.php';
                        require_once __DIR__ . '/core/release-pubkey.php';
                        $hub_key = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';
                        $hub_res = skin_registry_install($skin_slug, $download_url, $signature,
                                                         $hub_key, $download_size);
                        $hub_ok     = !empty($hub_res['success']);
                        $hub_detail = (string)($hub_res['message'] ?? '')
                                    . ($hub_ver !== '' ? ' (was v' . $hub_ver . ')' : '');
                        if ($hub_ok) {
                            // The hub's own result is verified from its manifest
                            // the same way a spoke's is.
                            $hub_after = json_decode((string)@file_get_contents($hub_manifest), true);
                            [$hub_ok, $hub_note] = $push_verify([
                                // The slug of the directory actually read.
                                'skin'              => basename(dirname($hub_manifest)),
                                'version_installed' => trim((string)($hub_after['version'] ?? '')),
                                'epoch_installed'   => (int)($hub_after['version_epoch'] ?? 0),
                            ]);
                            $hub_detail .= $hub_note;
                        }
                        $skin_results[] = [
                            'name'   => $hub_label,
                            'ok'     => $hub_ok,
                            'detail' => $hub_detail,
                        ];
                    }
                }
            }

            foreach ($eligible as $tn) {
                if (!$tn) continue;
                $ch = curl_init();
                curl_setopt_array($ch, [
                    CURLOPT_URL            => rtrim($tn['site_url'], '/') . '/api.php?route=multisite/skins/reinstall',
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => json_encode(['skin_slug' => $skin_slug, 'download_url' => $download_url, 'signature' => $signature, 'download_size' => $download_size,
                                                       'version' => $push_pkg['version'] ?? '', 'version_epoch' => $push_pkg['version_epoch'] ?? 0]),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_TIMEOUT        => 120,
                    CURLOPT_HTTPHEADER     => [
                        'Authorization: Bearer ' . $tn['api_key_local'],
                        'Content-Type: application/json',
                        'Accept: application/json',
                    ],
                ]);
                $raw  = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $cerr = curl_error($ch);
                curl_close($ch);

                $result = ['name' => $tn['site_name'] ?? $tn['site_url']];
                if ($cerr || $code !== 200) {
                    $data            = $raw ? (json_decode($raw, true) ?? []) : [];
                    $result['ok']    = false;
                    $result['detail']= $cerr ?: ('HTTP ' . $code . (isset($data['error']) ? ': ' . $data['error'] : ''));
                } else {
                    $data            = json_decode($raw, true) ?? [];
                    $result['ok']    = !empty($data['ok']);
                    $result['detail']= $data['message'] ?? '';
                    if ($result['ok']) {
                        // "ok" from the site means the install ran, not that
                        // the release asked for is the one now running.
                        $reply = array_intersect_key($data, ['skin' => 1, 'version_installed' => 1, 'epoch_installed' => 1]);
                        [$result['ok'], $note] = $push_verify($reply);
                        $result['detail'] .= $note;
                    }
                }
                $skin_results[] = $result;
            }

            if ($is_ajax) {
                if (ob_get_level()) ob_end_clean();
                header('Content-Type: application/json');
                echo json_encode(['results' => $skin_results]);
                exit;
            }
        }
    }
}

// --- VERIFY CONNECTION (spoke → hub heartbeat) ---
if (isset($_POST['verify_hub'])) {
    $hub = $pdo->query("SELECT * FROM snap_multisite_nodes WHERE role = 'hub' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($hub) {
        $url = rtrim($hub['site_url'], '/') . '/api.php?route=multisite/ping';
        $ch  = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $hub['api_key_remote'],
                'Accept: application/json',
            ],
        ]);
        $raw       = curl_exec($ch);
        $code      = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err  = curl_error($ch);
        curl_close($ch);

        if ($raw && $code === 200) {
            $hb = json_decode($raw, true);
            if (!empty($hb['ok'])) {
                $pdo->prepare("UPDATE snap_multisite_nodes SET last_seen_at = NOW(), status = 'active' WHERE id = ?")
                    ->execute([$hub['id']]);

                // Mesh: hub returns the canonical roster of peers. Ingest it
                // so this spoke knows about its siblings and can talk to them.
                $roster_msg = '';
                if (!empty($hb['mesh']['peers']) && is_array($hb['mesh']['peers'])) {
                    require_once __DIR__ . '/core/mesh-helpers.php';
                    $hub_url = rtrim($hub['site_url'], '/');
                    $r = ms_ingest_roster($pdo, $hub_url, $hb['mesh']['peers']);
                    $roster_msg = sprintf(
                        ' Mesh roster updated — %d added, %d updated, %d pruned.',
                        $r['added'], $r['updated'], $r['pruned']
                    );
                }
                $msg = "Connection verified — hub responded OK (version "
                     . htmlspecialchars($hb['version'] ?? 'unknown') . ")."
                     . $roster_msg;
            } else {
                $err = "Hub responded but returned an error: " . htmlspecialchars($hb['error'] ?? 'unknown');
            }
        } else {
            $err = "Could not reach hub — HTTP {$code}" . ($curl_err ? " ({$curl_err})" : "") . ".";
        }
    } else {
        $err = "No hub configured.";
    }
}

// Backup freshness → dashboard dot class + human label, keyed on the AGE of the
// last successful backup (not a status string). Thresholds (Sean): <=7d fresh
// (green), <=14d aging (yellow), <=28d stale (red), >28d or never = critical
// (black, pulsing red).
function ss_backup_dot(int $ts): array {
    if ($ts <= 0) {
        return ['backup-dot--critical', 'never backed up'];
    }
    $age  = time() - $ts;
    $days = (int) floor($age / 86400);
    if      ($age <=  7 * 86400) $class = 'backup-dot--fresh';
    elseif  ($age <= 14 * 86400) $class = 'backup-dot--aging';
    elseif  ($age <= 28 * 86400) $class = 'backup-dot--stale';
    else                         $class = 'backup-dot--critical';
    if      ($days <= 0)  $label = 'today';
    elseif  ($days === 1) $label = '1 day ago';
    else                  $label = $days . ' days ago';
    return [$class, $label];
}

// --- DATA LOADING ---
// (settings + multisite_role loaded at top of file before POST handlers)

// Load connected nodes — fetch UNIX_TIMESTAMP to avoid strtotime/timezone issues
$nodes = $pdo->query("SELECT *, UNIX_TIMESTAMP(last_seen_at) AS last_seen_ts, UNIX_TIMESTAMP(last_backup_at) AS last_backup_ts FROM snap_multisite_nodes ORDER BY role ASC, site_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Hub self-entry data — shown as first row in Connected Spokes table
require_once __DIR__ . '/core/stats-logger.php';
$hub_post_count      = snapsmack_content_counts($pdo)['posts'];
$hub_pending         = (int)$pdo->query("SELECT COUNT(*) FROM snap_comments WHERE is_approved = 0")->fetchColumn();
$hub_backup_status   = ms_norm_backup_status($settings['last_backup_status']  ?? 'unknown');
$hub_backup_ts       = !empty($settings['last_backup_at']) ? (int)strtotime((string)$settings['last_backup_at']) : 0;
$hub_site_name       = $settings['site_name']            ?? 'Hub';
$hub_site_url        = rtrim($settings['site_url']       ?? '', '/');
$hub_smackback       = $settings['smackback_status']     ?? (($settings['smackback_enabled'] ?? '0') === '1' ? 'pending' : 'unknown');
$hub_site_mode       = $settings['site_mode']            ?? 'photoblog';
$hub_update_track    = $settings['update_track']         ?? 'stable';

// --- HEARTBEAT SWEEP (hub only, once per page load) ---
// Calls each active spoke's heartbeat endpoint and caches the stats locally.
if ($multisite_role === 'hub') {
    $blogroll_needs_repush = false;   // set when any spoke's maintenance flips
    foreach ($nodes as &$n) {
        if ($n['role'] !== 'spoke' || $n['status'] === 'disconnected') continue;

        $url = rtrim($n['site_url'], '/') . '/api.php?route=multisite/heartbeat';
        $hb_ch = curl_init();
        curl_setopt_array($hb_ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $n['api_key_local'],
                'Accept: application/json',
            ],
        ]);
        $hb_raw  = curl_exec($hb_ch);
        $hb_code = curl_getinfo($hb_ch, CURLINFO_HTTP_CODE);
        curl_close($hb_ch);

        if ($hb_raw && $hb_code === 200) {
            $hb = json_decode($hb_raw, true);
            if (!empty($hb['ok'])) {
                $pdo->prepare("
                    UPDATE snap_multisite_nodes SET
                        software_version   = ?,
                        post_count         = ?,
                        image_count        = ?,
                        pending_comments   = ?,
                        last_backup_at     = ?,
                        last_backup_size   = ?,
                        last_backup_dest   = ?,
                        last_backup_status = ?,
                        disk_usage_bytes   = ?,
                        site_tagline       = ?,
                        update_track          = ?,
                        maintenance_mode      = ?,
                        smackback_status      = ?,
                        smackback_breach_at   = ?,
                        site_mode             = ?,
                        installed_skins       = ?,
                        active_skin           = ?,
                        fediverse_enabled    = ?,
                        fedboard_sso_enabled   = ?,
                        fediverse_followers  = ?,
                        fediverse_following  = ?,
                        fediverse_likes      = ?,
                        fediverse_boosts     = ?,
                        fediverse_replies    = ?,
                        last_seen_at          = NOW(),
                        status                = 'active'
                    WHERE id = ?
                ")->execute([
                    preg_replace('/^[^0-9]+/', '', $hb['version'] ?? '') ?: null,
                    $hb['post_count']         ?? 0,
                    $hb['image_count']        ?? 0,
                    $hb['pending_comments']   ?? 0,
                    $hb['last_backup_at']     ?? null,
                    $hb['last_backup_size']   ?? null,
                    $hb['last_backup_dest']   ?? null,
                    ms_norm_backup_status($hb['last_backup_status'] ?? 'unknown'),
                    $hb['disk_usage_bytes']   ?? null,
                    $hb['site_tagline']       ?? null,
                    $hb['update_track']       ?? 'stable',
                    (int)($hb['maintenance_mode'] ?? 0),
                    $hb['smackback_status']   ?? 'unknown',
                    $hb['smackback_breach_at'] ?? null,
                    $hb['site_mode']          ?? 'photoblog',
                    isset($hb['installed_skins']) && is_array($hb['installed_skins'])
                        ? json_encode($hb['installed_skins']) : null,
                    (string)($hb['active_skin'] ?? ''),
                    (int)($hb['fediverse_enabled'] ?? 0),
                    (int)($hb['fedboard_sso_enabled'] ?? 0),
                    (int)($hb['fediverse_followers'] ?? 0),
                    (int)($hb['fediverse_following'] ?? 0),
                    (int)($hb['fediverse_likes'] ?? 0),
                    (int)($hb['fediverse_boosts'] ?? 0),
                    (int)($hb['fediverse_replies'] ?? 0),
                    $n['id'],
                ]);
                // Update local array so the table renders fresh data without a reload
                $n['software_version']    = preg_replace('/^[^0-9]+/', '', $hb['version'] ?? '') ?: $n['software_version'];
                $n['post_count']          = $hb['post_count']         ?? $n['post_count'];
                $n['image_count']         = $hb['image_count']        ?? $n['image_count'];
                $n['pending_comments']    = $hb['pending_comments']   ?? $n['pending_comments'];
                $n['last_backup_status']  = ms_norm_backup_status($hb['last_backup_status'] ?? ($n['last_backup_status'] ?? 'unknown'));
                $n['update_track']        = $hb['update_track']       ?? 'stable';
                // Detect a maintenance flip (old $n value vs the fresh heartbeat)
                // BEFORE overwriting it — a change means peers' blogroll snapshots
                // are now stale and must be re-pushed once the sweep finishes.
                if ((int)($n['maintenance_mode'] ?? 0) !== (int)($hb['maintenance_mode'] ?? 0)) {
                    $blogroll_needs_repush = true;
                }
                $n['maintenance_mode']    = (int)($hb['maintenance_mode'] ?? 0);
                $n['smackback_status']    = $hb['smackback_status']   ?? 'unknown';
                $n['smackback_breach_at'] = $hb['smackback_breach_at'] ?? null;
                $n['site_mode']           = $hb['site_mode']           ?? 'photoblog';
                $n['active_skin']         = $hb['active_skin']         ?? ($n['active_skin'] ?? '');
            }
        } else {
            // Only mark offline if the spoke hasn't been seen recently.
            // A single failed heartbeat could be a transient blip (restart,
            // brief downtime) — don't take the whole fleet dark on one bad curl.
            // Require 10 minutes of silence before flipping status.
            $grace_seconds = 600;
            $last_seen_ts  = isset($n['last_seen_ts']) ? (int)$n['last_seen_ts'] : 0;
            if ($last_seen_ts === 0 || (time() - $last_seen_ts) >= $grace_seconds) {
                $pdo->prepare("UPDATE snap_multisite_nodes SET status = 'offline' WHERE id = ?")->execute([$n['id']]);
                $n['status'] = 'offline';
            }
            // else: spoke was active recently — leave status unchanged, treat as blip
        }
    }
    unset($n);

    // A spoke changed maintenance state this sweep → self-heal every peer's
    // blogroll snapshot (add the recovered site back, drop the downed one).
    if ($blogroll_needs_repush) {
        require_once 'core/blogroll-push.php';
        blogroll_push_to_all_spokes($pdo, $settings);
    }

    // Reload nodes so status changes are reflected
    $nodes = $pdo->query("SELECT *, UNIX_TIMESTAMP(last_seen_at) AS last_seen_ts, UNIX_TIMESTAMP(last_backup_at) AS last_backup_ts FROM snap_multisite_nodes ORDER BY role ASC, site_name ASC")->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch skin registry for push-skin UI (hub only; session-cached 10 min)
$registry_skins = [];
if ($multisite_role === 'hub') {
    $registry_url   = $settings['skin_registry_url'] ?? SKIN_REGISTRY_DEFAULT_URL;
    $reg            = skin_registry_fetch($registry_url);
    $registry_skins = $reg['skins'] ?? [];
}

// Fleet skin-status resolver — turn a spoke's cached installed_skins (JSON
// {slug: version}) plus its reported active_skin into badge-ready rows compared
// against the registry's latest. Reused by the board below. A spoke that hasn't
// reported installed_skins yet returns reported=false ("not reported yet");
// a spoke on an older build reports installed_skins but an empty active_skin,
// so the board still shows update-ready badges, just without the ACTIVE flag.
$skin_status_for_node = function (array $node) use ($registry_skins) {
    $raw    = $node['installed_skins'] ?? '';
    $map    = ($raw === '' || $raw === null) ? null : json_decode($raw, true);
    $active = trim((string)($node['active_skin'] ?? ''));
    if (!is_array($map)) {
        return ['reported' => false, 'active' => $active, 'skins' => []];
    }
    $rows = [];
    foreach ($map as $slug => $ver) {
        $reg    = $registry_skins[$slug] ?? null;
        $latest = $reg['version'] ?? null;
        if ($reg === null) {
            $state = 'custom';   // not in the registry — forked/local, no push offered
        } elseif ($latest !== null && skin_fleet_is_behind($reg, (string)$ver)) {
            // Epoch-aware, like the pushes: a bare compare showed spokes on
            // RATIONAL GEO 2.1.46 as current against 0.7.47 epoch 1.
            $state = 'update';
        } else {
            $state = 'current';
        }
        $rows[$slug] = [
            'slug'      => $slug,
            'name'      => $reg['name'] ?? $slug,
            'version'   => skin_fleet_version_label((string)$ver),
            'latest'    => $latest,
            'latest_epoch' => (int)($reg['version_epoch'] ?? 0),
            'state'     => $state,
            'is_active' => ($active !== '' && $active === $slug),
            'url'       => $reg['download_url'] ?? '',
            'sig'       => $reg['signature']    ?? '',
            'size'      => (int)($reg['download_size'] ?? 0),
        ];
    }
    // Active skin first, then update-ready, then current, then custom.
    uasort($rows, function ($a, $b) {
        if ($a['is_active'] !== $b['is_active']) return $a['is_active'] ? -1 : 1;
        $rank = ['update' => 0, 'current' => 1, 'custom' => 2];
        $ra = $rank[$a['state']] ?? 3;
        $rb = $rank[$b['state']] ?? 3;
        if ($ra !== $rb) return $ra <=> $rb;
        return strcasecmp($a['name'], $b['name']);
    });
    return ['reported' => true, 'active' => $active, 'skins' => $rows];
};

// Get registration token if it exists and is still valid (read from DB, not session)
// SECAUDIT 061: snap_settings holds only the grant's DIGEST now, so the
// bearer value can come from exactly one place -- the session of the admin who
// passed step-up to mint it. A page opened in another session, or after this
// one ends, shows no grant and the owner mints a new one. That is correct
// behaviour for a one-time value, not a regression: it should not be
// re-readable out of storage for fifteen minutes.
require_once 'core/enrollment-grant.php';
$reg_token         = (string)($_SESSION['multisite_reg_token'] ?? '');
$reg_token_expires = (int)($_SESSION['multisite_reg_token_expires'] ?? 0);
$_reg_digest       = (string)($settings['multisite_reg_token'] ?? '');
// And it is only shown while the stored digest still matches, so a grant that
// has already been consumed, replaced or cleared stops being displayed.
$reg_token_valid   = $reg_token !== ''
    && time() < $reg_token_expires
    && $_reg_digest !== ''
    && hash_equals($_reg_digest, snap_enrollment_grant_digest($reg_token));

$page_title = "Multisite Management";
include 'core/admin-header.php';
include 'core/sidebar.php';
?>

<div class="main">
    <div class="header-row">
        <h2>MULTISITE MANAGEMENT</h2>
    </div>

    <?php if(isset($msg)): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($msg); ?></div>
    <?php endif; ?>

    <?php if(isset($err)): ?>
        <div class="alert alert-error">> <?php echo htmlspecialchars($err); ?></div>
    <?php endif; ?>

    <?php if (empty($multisite_role)): ?>
        <!-- INITIAL CHOICE: Neither hub nor spoke -->
        <div class="box">
            <h3>ENABLE MULTISITE MANAGEMENT</h3>
            <p style="margin-bottom:20px; color:var(--text-muted,#888);">
                This installation can operate as a Hub (manage multiple sites) or as a Spoke (managed by a hub).
                Choose your role to get started.
            </p>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:20px;">
                <div style="padding:20px; border:1px solid var(--border,#333); background:var(--input-bg,#111);">
                    <h4>SPOKE MODE</h4>
                    <p style="font-size:0.9rem; color:var(--text-muted,#888); margin-bottom:15px;">
                        Connect this site to a central hub for remote monitoring and management.
                    </p>
                    <form method="POST" class="m-0">
                        <button type="submit" name="enable_spoke" class="master-update-btn w-100">
                            ENABLE AS SPOKE
                        </button>
                    </form>
                </div>

                <div style="padding:20px; border:1px solid var(--border,#333); background:var(--input-bg,#111);">
                    <h4>HUB MODE</h4>
                    <p style="font-size:0.9rem; color:var(--text-muted,#888); margin-bottom:15px;">
                        Manage and monitor multiple SnapSmack installations from a central dashboard.
                    </p>
                    <form method="POST" class="m-0">
                        <button type="submit" name="enable_hub" class="master-update-btn w-100">
                            ENABLE AS HUB
                        </button>
                    </form>
                </div>
            </div>
        </div>

    <?php elseif ($multisite_role === 'hub'): ?>

        <!-- HUB QUICK NAV -->
        <?php
            $total_pending_fleet = array_sum(array_column(
                array_filter($nodes, fn($n) => $n['role'] === 'spoke' && $n['status'] === 'active'),
                'pending_comments'
            ));
        ?>
        <div class="signal-control-header mb-20">
            <div class="signal-nav-group">
                <a href="smack-multisite.php"          class="btn-clear active">DASHBOARD</a>
                <a href="smack-multisite-comments.php" class="btn-clear">
                    SIGNALS<?php echo $total_pending_fleet > 0 ? ' (' . $total_pending_fleet . ')' : ''; ?>
                </a>
                <a href="smack-multisite-posts.php"    class="btn-clear">POSTS</a>
                <a href="smack-multisite-backup.php"      class="btn-clear">BACKUP DOCK</a>
                <a href="smack-multisite-stats.php"       class="btn-clear">STATS</a>
                <a href="smack-multisite-crosspost.php"   class="btn-clear">CROSS-POST</a>
                <a href="smack-multisite-blogroll.php"    class="btn-clear">BLOGROLL</a>
                <a href="smack-multisite-settings.php"   class="btn-clear">SETTINGS</a>
                <a href="smack-push-it.php"               class="btn-clear">FLEET SETTINGS PUSH</a>
            </div>
        </div>

        <!-- HUB MODE: Manage spokes -->
        <div class="box">
            <?php
                // Match the dashboard's meaning of connected: registered spoke
                // rows that have not been explicitly disconnected.
                $connected_spoke_count = count(array_filter($nodes, fn($n) =>
                    ($n['role'] ?? '') === 'spoke' && ($n['status'] ?? '') !== 'disconnected'
                ));
            ?>
            <h3>CONNECTED SPOKES — <?php echo $connected_spoke_count; ?></h3>

            <?php
                // Count spokes that are behind and active (eligible for bulk update)
                $behind_count = count(array_filter($nodes, fn($n) =>
                    $n['role'] === 'spoke' && $n['status'] === 'active' &&
                    !empty($n['software_version']) &&
                    snap_version_compare(SNAPSMACK_VERSION_SHORT, $n['software_version'], '>')
                ));
                // Same predicate as $behind_count, kept as IDs so the browser can walk
                // them one request at a time instead of one 18-spoke server-side loop.
                $behind_ids = array_values(array_map(
                    fn($n) => (int)$n['id'],
                    array_filter($nodes, fn($n) =>
                        $n['role'] === 'spoke' && $n['status'] === 'active' &&
                        !empty($n['software_version']) &&
                        snap_version_compare(SNAPSMACK_VERSION_SHORT, $n['software_version'], '>')
                    )
                ));
            ?>

            <div id="update-progress-live" class="mb-6"></div>
            <?php if (!empty($update_results)): ?>
                <div id="update-progress-php" style="margin-bottom:18px;">
                    <?php foreach ($update_results as $ur): ?>
                        <?php if (!empty($ur['ok']) && !empty($ur['warn'])): ?>
                            <?php /* SS-1284: ok+warn is checked BEFORE clean ok. The spoke
                                      updated, but it told us its SMACKBACK baseline was not
                                      refreshed (or the package vanished at finalize), so it
                                      WILL false-breach on its next verify. A checkmark and
                                      alert-success here is the non-AJAX twin of the green
                                      fleet board that let strathmore.pics reach LOCKOUT
                                      unnoticed. This is the plain-POST path and the
                                      no-JavaScript fallback for UPDATE ALL. */ ?>
                            <div class="alert alert-warning mb-6">
                                &#9888; <strong><?php echo htmlspecialchars($ur['name']); ?></strong>
                                updated <?php echo htmlspecialchars($ur['from']); ?> &rarr; <?php echo htmlspecialchars($ur['to']); ?>
                                (<?php echo (int)$ur['files']; ?> files<?php echo $ur['migs'] > 0 ? ', ' . (int)$ur['migs'] . ' migration' . ($ur['migs'] !== 1 ? 's' : '') : ''; ?>)
                                &mdash; <strong>WARNING:</strong>
                                <?php echo htmlspecialchars($ur['warn_detail'] ?? 'The SMACKBACK baseline was not refreshed. See SS-1284.'); ?>
                                <?php if (!empty($ur['errors'])): ?>
                                    Errors: <?php echo htmlspecialchars(implode('; ', $ur['errors'])); ?>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($ur['ok']): ?>
                            <?php if (($ur['status'] ?? '') === 'already_current'): ?>
                                <div class="alert alert-success mb-6">
                                    ✓ <strong><?php echo htmlspecialchars($ur['name']); ?></strong> — already on current version.
                                </div>
                            <?php else: ?>
                                <div class="alert alert-success mb-6">
                                    ✓ <strong><?php echo htmlspecialchars($ur['name']); ?></strong>
                                    updated <?php echo htmlspecialchars($ur['from']); ?> → <?php echo htmlspecialchars($ur['to']); ?>
                                    (<?php echo (int)$ur['files']; ?> files<?php echo $ur['migs'] > 0 ? ', ' . (int)$ur['migs'] . ' migration' . ($ur['migs'] !== 1 ? 's' : '') : ''; ?>)<?php
                                    if (!empty($ur['errors'])): ?> — <span style="color:var(--warning,#f90);">warnings: <?php echo htmlspecialchars(implode('; ', $ur['errors'])); ?></span><?php endif; ?>
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="alert alert-error mb-6">
                                ✗ <strong><?php echo htmlspecialchars($ur['name']); ?></strong> — <?php echo htmlspecialchars($ur['detail']); ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (empty($nodes) || count(array_filter($nodes, fn($n) => $n['role'] === 'spoke')) === 0): ?>
                <p class="text-muted">No spokes connected yet. Register one below.</p>
            <?php else: ?>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
                    <?php if ($behind_count > 0): ?>
                        <form method="POST" id="update-all-form" data-behind-ids='<?php echo htmlspecialchars(json_encode($behind_ids), ENT_QUOTES, "UTF-8"); ?>'>
                            <button type="submit" name="push_update_all" class="btn-smack btn-auto">
                                UPDATE ALL BEHIND (<?php echo $behind_count; ?>)
                            </button>
                        </form>
                    <?php else: ?>
                        <button type="button" class="btn-smack" disabled style="width:auto;height:auto;margin-top:0;padding:8px 18px;opacity:0.4;cursor:default;">
                            ALL UP TO DATE
                        </button>
                    <?php endif; ?>
                    <form method="POST">
                        <input type="hidden" name="maintenance_mode" value="1">
                        <button type="submit" name="push_maintenance_all" class="btn-smack btn-warning btn-auto"
                               
                                onclick="return confirm('Put ALL active spokes into maintenance mode?');">
                            MAINTENANCE ALL ON
                        </button>
                    </form>
                    <form method="POST">
                        <input type="hidden" name="maintenance_mode" value="0">
                        <button type="submit" name="push_maintenance_all" class="btn-smack btn-auto"
                               
                                onclick="return confirm('Take ALL active spokes out of maintenance mode?');">
                            MAINTENANCE ALL OFF
                        </button>
                    </form>
                    <form method="POST" id="run-jobs-form" data-spoke-ids='<?php echo htmlspecialchars(json_encode(array_values(array_map(fn($n) => (int)$n['id'], array_filter($nodes, fn($n) => $n['role'] === 'spoke' && ($n['status'] ?? '') === 'active')))), ENT_QUOTES, "UTF-8"); ?>'>
                        <button type="submit" name="run_jobs_all" class="btn-smack btn-auto"
                                onclick="return confirm('Run fediverse jobs on ALL active spokes now? This fills every site-picker.');">
                            RUN JOBS — ALL SPOKES
                        </button>
                    </form>
                </div>
                <div id="run-jobs-progress-live" class="mb-6"></div>
                <script>
                /* RUN JOBS - ALL SPOKES: client-driven, one spoke per request with live
                   progress. Mirrors the UPDATE ALL BEHIND driver so a 20-spoke run never
                   blocks on one slow site and the operator sees status as it goes. No-JS
                   falls back to the server-side loop (name="run_jobs_all"). */
                (function () {
                    var form = document.getElementById("run-jobs-form");
                    if (!form || !window.fetch) return;   // no JS/fetch -> plain POST still works
                    var live = document.getElementById("run-jobs-progress-live");
                    var btn  = form.querySelector("button[type='submit']");
                    var ids;
                    try { ids = JSON.parse(form.getAttribute("data-spoke-ids") || "[]"); }
                    catch (e) { ids = []; }
                    if (!ids.length) return;

                    var total = ids.length, done = 0, okCount = 0, failCount = 0, added = 0, queue = [];

                    function paint() {
                        if (!live) return;
                        var pct = Math.round((done / total) * 100);
                        live.innerHTML =
                            '<div>RUNNING ' + Math.min(done + 1, total) + ' OF ' + total +
                              ' <span class="text-muted">(' + okCount + ' ok, ' + failCount + ' failed)</span></div>' +
                            '<div class="cloud-progress-track"><div class="cloud-progress-fill" style="width:' + pct + '%"></div></div>';
                    }
                    function finish() {
                        if (btn) btn.textContent = "DONE";
                        if (!live) return;
                        live.innerHTML = '<div class="alert ' + (failCount ? 'alert-warning' : 'alert-success') +
                            '">Finished — ' + okCount + ' spoke(s) run, ' + added + ' peer(s) added' +
                            (failCount ? ', ' + failCount + ' failed' : '') +
                            '. <a href="#" onclick="location.reload();return false;">Reload</a> to refresh the picker.</div>';
                    }
                    function next() {
                        if (!queue.length) { finish(); return; }
                        var id = queue.shift();
                        paint();
                        var fd = new FormData();
                        fd.append("run_jobs", "1");
                        fd.append("spoke_id", id);
                        fetch(window.location.href, {
                            method: "POST", body: fd, credentials: "same-origin",
                            headers: { "X-Requested-With": "XMLHttpRequest" }
                        })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            var res = (d && d.results && d.results[0]) || {};
                            if (res.ok) { okCount++; added += (res.added || 0); } else { failCount++; }
                        })
                        .catch(function () { failCount++; })
                        .then(function () { done++; paint(); next(); });
                    }
                    form.addEventListener("submit", function (e) {
                        e.preventDefault();
                        if (btn) { btn.disabled = true; btn.textContent = "RUNNING…"; }
                        done = 0; okCount = 0; failCount = 0; added = 0;
                        queue = ids.slice();
                        next();
                    });
                })();
                </script>

                <script>
                /* UPDATE ALL BEHIND - client-driven sequential run (0.7.452).
                   Was: one POST looped every behind-spoke server-side at up to 120s of
                   cURL each. At ~18 spokes that can exceed max_execution_time and die
                   mid-loop - the spokes already done stay done, but the operator sees
                   no result at all and cannot tell what completed.
                   Now: the browser drives ONE spoke per request against the same
                   single-spoke AJAX endpoint that already existed, so nothing times
                   out, one dead spoke cannot take the batch down, and progress shows. */
                (function () {
                    var form = document.getElementById("update-all-form");
                    if (!form || !window.fetch) return;   // no JS/fetch -> plain POST still works
                    var live = document.getElementById("update-progress-live");
                    var btn  = form.querySelector("button[type='submit']");
                    var ids;
                    try { ids = JSON.parse(form.getAttribute("data-behind-ids") || "[]"); }
                    catch (e) { ids = []; }
                    if (!ids.length) return;

                    // SS-1284: warnCount is its own tally. A spoke that updated but could
                    // not refresh its SMACKBACK baseline is NOT an "ok" — counting it as
                    // one produced "Finished — N updated, 0 failed" in green over a fleet
                    // that was about to false-breach.
                    var total = ids.length, done = 0, okCount = 0, warnCount = 0, failCount = 0;
                    var warnLines = [];
                    var queue = ids.slice();

                    function esc(v) {
                        var d = document.createElement("div");
                        d.textContent = (v == null) ? "" : String(v);
                        return d.innerHTML;
                    }
                    function rowMark(id, colour) {
                        var row = document.getElementById("spoke-row-" + id);
                        if (row) row.style.outline = colour ? ("2px solid " + colour) : "";
                    }
                    function paint(current) {
                        if (!live) return;
                        var pct = Math.round((done / total) * 100);
                        live.innerHTML =
                            '<div style="margin-bottom:6px;font-size:0.85rem;letter-spacing:1px;">' +
                              'UPDATING ' + Math.min(done + 1, total) + ' OF ' + total +
                              (current ? ' &mdash; ' + esc(current) : '') +
                              '  <span class="text-muted">(' + okCount +
                              ' ok, ' + warnCount + ' with warnings, ' + failCount + ' failed)</span></div>' +
                            '<div style="height:6px;background:rgba(255,255,255,0.12);border-radius:3px;overflow:hidden;">' +
                              '<div style="height:100%;width:' + pct + '%;background:var(--accent,#00d4d4);transition:width .2s;"></div>' +
                            '</div>';
                    }
                    function finish() {
                        if (btn) btn.textContent = "DONE";   // stays disabled; reload via the link
                        if (live) {
                            // SS-1284: a run with warnings is never alert-success, and the
                            // warned spokes are listed by name with their reason. An amber
                            // row outline and a hidden tooltip under a green "0 failed"
                            // banner is exactly the kind of reassuring summary that let a
                            // live site go into LOCKOUT without anyone noticing.
                            var cls = failCount ? "alert-error" : (warnCount ? "alert-warning" : "alert-success");
                            // Wording is deliberately neutral (PM ruling, SS-1284). The
                            // earlier shouted wording overstated it: the update itself
                            // succeeded and the files are correct. What is wrong is the
                            // integrity BOOKKEEPING, and the per-spoke warn_detail is the
                            // place that says which — baseline not refreshed, or package
                            // missing. A summary that shouts does not help the operator
                            // decide anything; the detail line does.
                            var body = 'Finished &mdash; ' + okCount + ' updated, '
                                     + warnCount + ' with warnings, ' + failCount + ' failed.';
                            if (warnCount) {
                                body += '<div style="margin-top:8px;"><strong>These spokes updated with SMACKBACK '
                                      + 'warnings:</strong><ul style="margin:6px 0 0 18px;">';
                                for (var i = 0; i < warnLines.length; i++) {
                                    body += '<li>' + warnLines[i] + '</li>';
                                }
                                body += '</ul></div>';
                            }
                            body += ' <a href="#" onclick="location.reload();return false;">Reload</a> to refresh the board.';
                            live.innerHTML = '<div class="alert ' + cls + '">' + body + '</div>';
                        }
                    }
                    function next() {
                        if (!queue.length) { finish(); return; }
                        var id  = queue.shift();
                        var row = document.getElementById("spoke-row-" + id);
                        var nm  = (row && row.cells[0]) ? row.cells[0].textContent.trim() : ("#" + id);
                        rowMark(id, "var(--accent,#00d4d4)");
                        paint(nm);

                        var fd = new FormData();
                        fd.append("push_update", "1");
                        fd.append("spoke_id", id);

                        fetch(window.location.href, {
                            method: "POST",
                            body: fd,
                            credentials: "same-origin",
                            headers: { "X-Requested-With": "XMLHttpRequest" }
                        })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            var res = (d && d.results && d.results[0]) || {};
                            if (res.ok && res.warn) {
                                // SS-1284: the update landed, but the spoke told us its
                                // SMACKBACK baseline was not refreshed (or the package
                                // vanished at finalize). It WILL false-breach on its next
                                // verify. It is counted separately from ok, named in the
                                // final summary, and the summary is not alert-success —
                                // an outline and a tooltip are not a report.
                                warnCount++;
                                warnLines.push('<strong>' + esc(nm) + '</strong> &mdash; '
                                    + esc(res.warn_detail || "Updated, but the SMACKBACK baseline was not refreshed. See SS-1284."));
                                rowMark(id, "var(--warning,#e08c00)");
                                var vw = document.getElementById("spoke-ver-" + id);
                                if (vw && res.to) vw.textContent = String(res.to).replace(/^[^0-9]+/, "");
                                var rw = document.getElementById("spoke-row-" + id);
                                if (rw) rw.title = res.warn_detail || "Updated, but the SMACKBACK baseline was not refreshed. See SS-1284.";
                            } else if (res.ok) {
                                okCount++;
                                rowMark(id, "var(--success,#2e9e4f)");
                                var vc = document.getElementById("spoke-ver-" + id);
                                if (vc && res.to) vc.textContent = String(res.to).replace(/^[^0-9]+/, "");
                            } else {
                                failCount++;
                                rowMark(id, "var(--danger,#c0392b)");
                            }
                        })
                        .catch(function () {
                            failCount++;
                            rowMark(id, "var(--danger,#c0392b)");
                        })
                        .then(function () { done++; paint(null); next(); });
                    }

                    form.addEventListener("submit", function (e) {
                        e.preventDefault();
                        if (btn) { btn.disabled = true; btn.textContent = "UPDATING\u2026"; }
                        paint(null);
                        next();
                    });
                })();
                </script>

                <div class="ox-auto">
                    <table class="multisite-table">
                        <thead>
                            <tr>
                                <th>NAME</th>
                                <th>URL</th>
                                <th class="col-center">VERSION</th>
                                <th class="col-center">MODE</th>
                                <th class="col-center">TRACK</th>
                                <th class="col-center">STATUS</th>
                                <th class="col-center">LAST SEEN</th>
                                <th class="col-center">POSTS</th>
                                <th class="col-center">PENDING</th>
                                <th class="col-center">BACKUP</th>
                                <th class="col-center">SMACKBACK</th>
                                <th class="col-center">ACTION</th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- HUB SELF-ROW -->
                            <tr style="border-bottom:2px solid var(--accent,#f90); opacity:0.85;">
                                <td>
                                    <strong><?php echo htmlspecialchars($hub_site_name); ?></strong>
                                    <span style="margin-left:6px; font-size:0.7rem; font-weight:700; letter-spacing:1px; color:var(--accent,#f90); opacity:0.8;">HUB</span>
                                </td>
                                <td>
                                    <?php if ($hub_site_url): ?>
                                        <a href="<?php echo htmlspecialchars($hub_site_url); ?>" target="_blank">
                                            <?php echo htmlspecialchars(preg_replace('~^https?://~i', '', $hub_site_url)); ?>
                                        </a>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td class="col-center" style="font-family:monospace; font-size:0.85rem;"><?php echo htmlspecialchars(SNAPSMACK_VERSION_SHORT); ?></td>
                                <td class="col-center">
                                    <?php
                                        $hub_mode_map = ['photoblog' => '1.0', 'carousel' => '2.0', 'smacktalk' => '3.0'];
                                        $hub_mode_lbl = $hub_mode_map[$hub_site_mode] ?? '1.0';
                                        echo '<span style="font-size:0.75rem;font-family:monospace;" title="' . htmlspecialchars($hub_site_mode) . '">' . $hub_mode_lbl . '</span>';
                                    ?>
                                </td>
                                <td class="col-center">
                                    <?php if ($hub_update_track === 'dev'): ?>
                                        <span style="font-size:0.7rem; font-weight:700; letter-spacing:1px; color:var(--warning, #f90);">BITCHIN'</span>
                                    <?php else: ?>
                                        <span style="font-size:0.7rem; font-weight:700; letter-spacing:1px; color:var(--text-muted,#888);">BORING</span>
                                    <?php endif; ?>
                                </td>
                                <td class="col-center">
                                    <span class="status-dot status-dot--active" title="active"></span>
                                    <span class="status-label status-label--active">ACTIVE</span>
                                </td>
                                <td class="col-center">just now</td>
                                <td class="col-center"><?php echo $hub_post_count; ?></td>
                                <td class="col-center"><?php echo $hub_pending; ?></td>
                                <td class="col-center">
                                    <?php [$hub_bk_class, $hub_bk_label] = ss_backup_dot($hub_backup_ts); ?>
                                    <span class="status-dot status-dot--lg <?php echo $hub_bk_class; ?>" title="Backup: <?php echo htmlspecialchars($hub_bk_label); ?>"></span>
                                </td>
                                <td class="col-center">
                                    <?php if ($hub_smackback === 'breach'): ?>
                                        <span class="smackback-badge smackback-breach">BREACH</span>
                                    <?php elseif ($hub_smackback === 'clean'): ?>
                                        <span class="smackback-badge smackback-clean">CLEAN</span>
                                    <?php elseif ($hub_smackback === 'pending'): ?>
                                        <span class="smackback-badge" style="color:var(--warning,#c55400);" title="Enabled — awaiting first run">PENDING</span>
                                    <?php else: ?>
                                        <span class="smackback-badge smackback-unknown">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="col-center" style="font-size:0.75rem; color:var(--text-muted,#888); letter-spacing:1px;">THIS SITE</td>
                            </tr>
                            <?php foreach ($nodes as $n): ?>
                                <?php if ($n['role'] !== 'spoke') continue; ?>
                                <?php $node_status    = $n['status'] ?? 'unknown'; ?>
                                <?php $backup_status  = $n['last_backup_status'] ?? 'unknown'; ?>
                                <?php $backup_ts      = isset($n['last_backup_ts']) ? (int)$n['last_backup_ts'] : 0; ?>
                                <?php $in_maintenance = !empty($n['maintenance_mode']); ?>
                                <tr id="spoke-row-<?php echo $n['id']; ?>">
                                    <td><strong><?php echo htmlspecialchars($n['site_name'] ?? 'Unknown'); ?></strong></td>
                                    <td>
                                        <a href="<?php echo htmlspecialchars($n['site_url']); ?>" target="_blank">
                                            <?php echo htmlspecialchars(preg_replace('~^https?://~i', '', $n['site_url'])); ?>
                                        </a>
                                    </td>
                                    <td class="col-center" id="spoke-ver-<?php echo $n['id']; ?>" style="font-family:monospace; font-size:0.85rem;">
                                        <?php
                                            $spoke_ver = $n['software_version'] ?? '';
                                            // SS-1145: the age of the reading travels with the version.
                                            // A failed heartbeat leaves software_version untouched, so
                                            // without this line a value recorded seven weeks and three
                                            // releases ago is printed exactly like one taken a minute
                                            // ago. The hub cannot know what is installed now; it can
                                            // only say what it was last told, and when.
                                            $ver_age  = snap_reading_age(
                                                isset($n['last_seen_ts']) ? (int)$n['last_seen_ts'] : 0,
                                                time()
                                            );
                                            $ver_text = $spoke_ver !== '' ? htmlspecialchars($spoke_ver) : '—';
                                            $ver_cls  = ($spoke_ver !== '' && $ver_age['stale']) ? ' version-stale' : '';
                                            $ver_ttl  = $ver_age['stale']
                                                ? 'Last heard ' . $ver_age['phrase'] . ' — the last version this spoke reported, not a reading taken now.'
                                                : 'Reported ' . $ver_age['phrase'] . '.';
                                            echo '<span id="spoke-ver-val-' . (int)$n['id'] . '" class="version-value' . $ver_cls . '"'
                                               . ' title="' . htmlspecialchars($ver_ttl) . '">' . $ver_text . '</span>';
                                            if ($spoke_ver && snap_version_compare(SNAPSMACK_VERSION_SHORT, $spoke_ver, '>')) {
                                                echo ' <span class="version-behind" title="Behind hub version ' . htmlspecialchars(SNAPSMACK_VERSION_SHORT) . '">&#x25B2;</span>';
                                            }
                                            // KNOWN LIMIT: the UPDATE push below writes the new
                                            // version over this whole cell, which takes the age
                                            // line with it until the page is reloaded. The code
                                            // that does it is inside the SS-1041 allowlisted
                                            // inline script, which the agreed-rules gate says is
                                            // moved to assets/js/ rather than edited in place.
                                            // SS-1338, and the regression is mine from SS-1145. This
                                            // line printed under EVERY spoke. .version-age is display:block
                                            // and the VERSION column is narrow, so "read just now" wrapped
                                            // and every row in the fleet table grew by two lines, squeezing
                                            // the ACTION column until its buttons stacked. Sean saw it the
                                            // moment he built 0.7.995D.
                                            //
                                            // A fresh reading carries no information a reader needs in the
                                            // table: the version is simply current. Only a STALE or unknown
                                            // reading changes what the number means, so only that prints.
                                            // The fresh phrase is still in the .version-value tooltip above,
                                            // which says "Reported just now."
                                            //
                                            // snap_reading_age() returns stale=true for both "never" and
                                            // clock skew, so this one test covers every case worth showing.
                                            if ($ver_age['stale']) {
                                                echo '<span class="version-age' . $ver_cls . '" id="spoke-ver-age-' . (int)$n['id'] . '">'
                                                   . ($ver_age['known'] ? 'read ' . htmlspecialchars($ver_age['phrase']) : htmlspecialchars($ver_age['phrase']))
                                                   . '</span>';
                                            }
                                        ?>
                                    </td>
                                    <td class="col-center">
                                        <?php
                                            $mode_map = ['photoblog' => '1.0', 'carousel' => '2.0', 'smacktalk' => '3.0'];
                                            $mode_val = $n['site_mode'] ?? 'photoblog';
                                            $mode_lbl = $mode_map[$mode_val] ?? '1.0';
                                            echo '<span style="font-size:0.75rem;font-family:monospace;" title="' . htmlspecialchars($mode_val) . '">' . $mode_lbl . '</span>';
                                        ?>
                                    </td>
                                    <td class="col-center">
                                        <?php $spoke_track = $n['update_track'] ?? 'stable'; ?>
                                        <form method="POST" class="spoke-track-form">
                                            <input type="hidden" name="spoke_id" value="<?php echo (int)$n['id']; ?>">
                                            <input type="hidden" name="set_spoke_track" value="1">
                                            <select name="update_track"
                                                    class="spoke-track-select spoke-track-select--<?php echo $spoke_track === 'dev' ? 'dev' : 'stable'; ?>"
                                                    aria-label="Update track for <?php echo htmlspecialchars($n['site_name'] ?? $n['site_url']); ?>"
                                                    onchange="this.form.requestSubmit();">
                                                <option value="stable" <?php echo $spoke_track === 'stable' ? 'selected' : ''; ?>>BORING</option>
                                                <option value="dev" <?php echo $spoke_track === 'dev' ? 'selected' : ''; ?>>BITCHIN'</option>
                                            </select>
                                        </form>
                                    </td>
                                    <td class="col-center">
                                        <span class="status-dot status-dot--<?php echo htmlspecialchars($node_status); ?>" title="<?php echo htmlspecialchars($node_status); ?>"></span>
                                        <span class="status-label status-label--<?php echo htmlspecialchars($node_status); ?>"><?php echo strtoupper($node_status); ?></span>
                                    </td>
                                    <td class="col-center">
                                        <?php
                                            // Use UNIX_TIMESTAMP from MySQL to avoid PHP/MySQL timezone mismatch
                                            $last_seen_ts = isset($n['last_seen_ts']) ? (int)$n['last_seen_ts'] : 0;
                                            if ($last_seen_ts > 0) {
                                                $diff = time() - $last_seen_ts;
                                                if ($diff < 60) {
                                                    echo "just now";
                                                } elseif ($diff < 3600) {
                                                    echo floor($diff / 60) . "m ago";
                                                } elseif ($diff < 86400) {
                                                    echo floor($diff / 3600) . "h ago";
                                                } else {
                                                    echo floor($diff / 86400) . "d ago";
                                                }
                                            } else {
                                                echo "never";
                                            }
                                        ?>
                                    </td>
                                    <td class="col-center"><?php echo (int)$n['post_count']; ?></td>
                                    <td class="col-center"><?php echo (int)$n['pending_comments']; ?></td>
                                    <td class="col-center">
                                        <?php [$bk_class, $bk_label] = ss_backup_dot($backup_ts); ?>
                                        <span class="status-dot status-dot--lg <?php echo $bk_class; ?>" title="Backup: <?php echo htmlspecialchars($bk_label); ?>"></span>
                                    </td>
                                    <td class="col-center">
                                        <?php
                                            $sb_status = $n['smackback_status'] ?? 'unknown';
                                            $sb_at     = $n['smackback_breach_at'] ?? null;
                                            if ($sb_status === 'breach') {
                                                $since = $sb_at ? date('M j H:i', strtotime($sb_at)) : '';
                                                echo '<span class="smackback-badge smackback-breach" title="Breach detected' . ($since ? ' ' . htmlspecialchars($since) : '') . '">BREACH</span>';
                                                if ($since) echo '<br><span style="font-size:0.7rem;color:var(--text-muted,#888);">' . htmlspecialchars($since) . '</span>';
                                            } elseif ($sb_status === 'clean') {
                                                echo '<span class="smackback-badge smackback-clean">CLEAN</span>';
                                            } elseif ($sb_status === 'pending') {
                                                echo '<span class="smackback-badge" style="color:var(--warning,#c55400);" title="Enabled — awaiting first run">PENDING</span>';
                                            } else {
                                                echo '<span class="smackback-badge smackback-unknown">—</span>';
                                            }
                                        ?>
                                    </td>
                                    <td class="col-center" id="spoke-act-<?php echo $n['id']; ?>">
                                        <div class="spoke-act-wrap">
                                        <?php if ($n['status'] === 'active'): ?>
                                            <a href="<?php echo htmlspecialchars(csrf_url('smack-multisite-sso.php?sat=' . (int)$n['id'])); ?>"
                                               target="_blank"
                                               class="action-authorize"
                                               title="Open spoke admin as primary admin user">REMOTE LOGIN</a>
                                        <?php else: ?>
                                            <form method="POST">
                                            <input type="hidden" name="ping_id" value="<?php echo $n['id']; ?>">
                                            <button type="submit" name="ping" class="action-view" title="Manually ping this spoke">PING</button>
                                        </form>
                                        <?php endif; ?>
                                        <?php
                                            $spoke_ver_action = $n['software_version'] ?? '';
                                            if ($n['status'] === 'active' && $spoke_ver_action && snap_version_compare(SNAPSMACK_VERSION_SHORT, $spoke_ver_action, '>')):
                                        ?>
                                            <form method="POST" class="spoke-update-form" data-spoke-id="<?php echo $n['id']; ?>" data-spoke-name="<?php echo htmlspecialchars($n['site_name'] ?? $n['site_url']); ?>">
                                                <input type="hidden" name="spoke_id" value="<?php echo $n['id']; ?>">
                                                <button type="submit" name="push_update" class="action-update" title="Push update to this spoke">UPDATE</button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($n['status'] === 'active'): ?>
                                            <form method="POST">
                                                <input type="hidden" name="spoke_id" value="<?php echo $n['id']; ?>">
                                                <input type="hidden" name="maintenance_mode" value="<?php echo $in_maintenance ? '0' : '1'; ?>">
                                                <button type="submit" name="push_maintenance"
                                                        class="<?php echo $in_maintenance ? 'action-warning' : 'action-view'; ?>"
                                                        title="<?php echo $in_maintenance ? 'Take out of maintenance mode' : 'Put into maintenance mode'; ?>"
                                                        <?php echo $in_maintenance ? '' : 'onclick="return confirm(\'Put this spoke into maintenance mode?\')"'; ?>>
                                                    <?php echo $in_maintenance ? 'DISABLE MAINT' : 'ENABLE MAINT'; ?>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="POST" onsubmit="return confirm('Disconnect this spoke?');">
                                            <input type="hidden" name="disconnect" value="<?php echo $n['id']; ?>">
                                            <button type="submit" class="action-delete">DISCONNECT</button>
                                        </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- REGISTER NEW SPOKE -->
        <div class="box">
            <h3>REGISTER NEW SPOKE</h3>
            <form method="POST">
                <label>SPOKE NAME</label>
                <input type="text" name="spoke_name" placeholder="e.g., Travel Blog" required>

                <label>SPOKE URL</label>
                <input type="url" name="spoke_url" placeholder="https://example.com" required>

                <label>REGISTRATION TOKEN</label>
                <input type="text" name="spoke_token" placeholder="Obtained from the spoke's dashboard" required>

                <p style="font-size:0.85rem; color:var(--text-muted,#888); margin:10px 0;">
                    Ask the spoke admin to generate a token at their Multisite Management page and give it to you.
                    They will be asked which hub the grant is for &mdash; that is this site's address.
                </p>

                <?php /* SS-1053: adding a spoke grants this hub admin-level access to
                         another site, so it needs the same step-up the token generator
                         has always had. It had none at all. */ ?>
                <label>YOUR PASSWORD</label>
                <input type="password" name="reauth_password" autocomplete="off" required>

                <label>YOUR 2FA CODE</label>
                <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off" required>

                <p style="font-size:0.85rem; color:var(--text-muted,#888); margin:10px 0;">
                    Adding a spoke gives this hub admin-level access to that site, so it
                    asks for your password and 2FA code even on your own laptop.
                </p>

                <button type="submit" name="register_spoke" class="master-update-btn">REGISTER SPOKE</button>
            </form>
        </div>

        <!-- PUSH SKIN TO SPOKES -->
        <?php
            $active_spokes = array_filter($nodes, fn($n) => $n['role'] === 'spoke' && $n['status'] === 'active');
            $spoke_skin_status = [];
            $fleet_updates     = [];
            $fleet_skin_jobs   = 0;
            foreach ($active_spokes as $sp) {
                $st = $skin_status_for_node($sp);
                $spoke_skin_status[$sp['id']] = $st;
                $fleet_skin_jobs += count($st['skins']);
                foreach ($st['skins'] as $sk) {
                    if ($sk['state'] !== 'update' || $sk['url'] === '') continue;
                    if (!isset($fleet_updates[$sk['slug']])) {
                        $fleet_updates[$sk['slug']] = [
                            'name' => $sk['name'], 'latest' => (string)$sk['latest'],
                            'url' => $sk['url'], 'sig' => $sk['sig'], 'count' => 0,
                        ];
                    }
                    $fleet_updates[$sk['slug']]['count']++;
                }
            }
        ?>
        <?php if (!empty($active_spokes)): ?>
        <div class="box skin-deploy">
            <div class="skin-deploy-head">
                <div>
                    <h3>SKIN DEPLOYMENT</h3>
                    <p>Deploy signed packages without changing which skins each site has installed.</p>
                </div>
                <div class="skin-deploy-counts">
                    <strong><?php echo count($active_spokes); ?></strong> active spokes
                    <span><?php echo $fleet_skin_jobs; ?> installed-skin targets</span>
                </div>
            </div>
            <p style="font-size:0.9rem; color:var(--text-muted,#888); margin-bottom:16px;">
                Push a skin update to spokes that already have it installed. Spokes without the
                skin are skipped, not freshly installed — so a solo blog never gets a carousel
                skin it doesn't run. (A spoke reports its installed skins on its heartbeat; one
                that hasn't reported yet is skipped until it does.) No version bump required.
            </p>

            <?php if (!empty($skin_results)): ?>
                <div class="mb-14">
                    <?php foreach ($skin_results as $sr): ?>
                        <?php if (!empty($sr['skipped'])): ?>
                            <div class="alert alert-muted mb-6">
                                – <strong><?php echo htmlspecialchars($sr['name']); ?></strong> — <?php echo htmlspecialchars($sr['detail']); ?>
                            </div>
                        <?php elseif ($sr['ok']): ?>
                            <div class="alert alert-success mb-6">
                                ✓ <strong><?php echo htmlspecialchars($sr['name']); ?></strong> — <?php echo htmlspecialchars($sr['detail'] ?: 'Skin installed successfully.'); ?>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-error mb-6">
                                ✗ <strong><?php echo htmlspecialchars($sr['name']); ?></strong> — <?php echo htmlspecialchars($sr['detail']); ?>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($registry_skins)): ?>
            <div class="skin-deploy-primary">
            <form method="POST"
                  onsubmit="return confirm('Update this hub and every spoke that is behind on any skin? Skins already on the current version are not touched.');">
                <button type="submit" name="push_all_skins_all_spokes" class="master-update-btn">
                    UPDATE HUB AND SPOKES THAT ARE BEHIND
                </button>
            </form>
            <p>The hub updates its own installed skins and sends one authenticated batch per spoke, carrying only the skins whose
               registry version is newer than the version that spoke reports.
               A skin already on the current version is not sent. Custom and
               uninstalled skins are left alone. Each site reports what it
               updated, what was already current, and anything whose version
               could not be compared.</p>
            <form method="POST"
                  onsubmit="return confirm('REINSTALL every installed registry skin on this hub and every active spoke, including ones already up to date? This downloads every skin again and may take several minutes.');">
                <input type="hidden" name="push_all_skins_force" value="1">
                <button type="submit" name="push_all_skins_all_spokes" class="btn-secondary">
                    Force a full reinstall instead
                </button>
            </form>
            </div>
            <details class="skin-deploy-advanced">
                <summary>Deploy one skin instead</summary>
            <form method="POST" id="push-skin-form" class="skin-deploy-form">
                <label>SKIN</label>
                <select name="skin_slug" id="push-skin-select" required
                        onchange="(function(s){var o=s.options[s.selectedIndex];document.getElementById('push-skin-url').value=o.getAttribute('data-url')||'';document.getElementById('push-skin-sig').value=o.getAttribute('data-sig')||'';document.getElementById('push-skin-size').value=o.getAttribute('data-size')||'';})(this)">
                    <option value="">-- choose a skin --</option>
                    <?php foreach ($registry_skins as $rslug => $rskin): ?>
                        <?php if (empty($rskin['download_url'])) continue; ?>
                        <option value="<?php echo htmlspecialchars($rslug); ?>"
                                data-url="<?php echo htmlspecialchars($rskin['download_url']); ?>"
                                data-size="<?php echo (int)($rskin['download_size'] ?? 0); ?>"
                                data-sig="<?php echo htmlspecialchars($rskin['signature'] ?? ''); ?>">
                            <?php echo htmlspecialchars($rskin['name'] ?? $rslug); ?><?php echo !empty($rskin['version']) ? ' v' . htmlspecialchars($rskin['version']) : ''; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <input type="hidden" name="download_url" id="push-skin-url">
                <input type="hidden" name="signature"    id="push-skin-sig">
                <input type="hidden" name="download_size" id="push-skin-size">

                <label>TARGET SPOKE</label>
                <select name="spoke_id">
                    <?php foreach ($active_spokes as $n): ?>
                        <option value="<?php echo $n['id']; ?>"><?php echo htmlspecialchars($n['site_name'] ?: $n['site_url']); ?></option>
                    <?php endforeach; ?>
                </select>

                <div class="skin-deploy-buttons">
                    <button type="submit" name="push_skin" class="btn-smack btn-auto"
                           >
                        PUSH TO SPOKE
                    </button>
                    <button type="submit" name="push_skin_all" class="btn-smack btn-auto"
                           
                            onclick="return confirm('Push this skin to ALL active spokes?');">
                        PUSH TO ALL SPOKES
                    </button>
                </div>
            </form>
            </details>
            <?php else: ?>
                <p class="text-muted">Skin registry unavailable -- check your connection to snapsmack.ca.</p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($active_spokes)): ?>
        <div class="box">
            <h3>SKIN INVENTORY</h3>
            <p style="font-size:0.9rem; color:var(--text-muted,#888); margin-bottom:16px;">
                Each spoke's active skin and how its installed skins compare to the registry.
                <strong>Update ready</strong> means a newer version is published — hit UPDATE to send the
                signed reinstall (the same gated path as PUSH SKIN, so a skin a spoke doesn't run is never
                forced on). A spoke that hasn't reported its skins yet shows <em>not reported</em>.
            </p>
            <?php if (empty($registry_skins)): ?>
                <p style="color:var(--text-muted,#888); font-size:0.85rem;">Registry unavailable — installed versions shown, but update badges need the registry.</p>
            <?php endif; ?>

            <?php
                // Resolve every spoke once, and roll up update-ready skins across
                // the fleet so one click can update every spoke behind on a skin.
                $spoke_skin_status = [];
                $fleet_updates     = [];
                foreach ($active_spokes as $sp) {
                    $st = $skin_status_for_node($sp);
                    $spoke_skin_status[$sp['id']] = $st;
                    foreach ($st['skins'] as $sk) {
                        if ($sk['state'] !== 'update' || $sk['url'] === '') continue;
                        if (!isset($fleet_updates[$sk['slug']])) {
                            $fleet_updates[$sk['slug']] = [
                                'name'   => $sk['name'],
                                'latest' => (string)$sk['latest'],
                                'latest_epoch' => (int)$sk['latest_epoch'],
                                'url'    => $sk['url'],
                                'sig'    => $sk['sig'],
                                'count'  => 0,
                            ];
                        }
                        $fleet_updates[$sk['slug']]['count']++;
                    }
                }
            ?>
            <?php if (!empty($fleet_updates)): ?>
            <div style="margin-bottom:16px; padding:12px 14px; border:1px solid rgba(200,140,0,0.35); border-radius:6px; background:rgba(200,140,0,0.06);">
                <div style="font-size:0.78rem; letter-spacing:0.05em; color:var(--warning, #e0a020); margin-bottom:10px;">UPDATES READY ACROSS THE FLEET</div>
                <?php foreach ($fleet_updates as $fslug => $fu): ?>
                <div style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap; padding:5px 0;">
                    <span class="text-0-9">
                        <?php echo htmlspecialchars($fu['name']); ?> &rarr; v<?php echo htmlspecialchars($fu['latest']); ?>
                        <span style="color:var(--text-muted,#888); font-size:0.82rem;">
                            — <?php echo (int)$fu['count']; ?> spoke<?php echo $fu['count'] === 1 ? '' : 's'; ?> behind
                        </span>
                    </span>
                    <form method="POST" class="m-0">
                        <input type="hidden" name="skin_slug"    value="<?php echo htmlspecialchars($fslug); ?>">
                        <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($fu['url']); ?>">
                        <input type="hidden" name="signature"    value="<?php echo htmlspecialchars($fu['sig']); ?>">
                        <input type="hidden" name="download_size" value="<?php echo (int)($fu['size'] ?? 0); ?>">
                        <input type="hidden" name="skin_version" value="<?php echo htmlspecialchars($fu['latest']); ?>">
                        <input type="hidden" name="skin_version_epoch" value="<?php echo (int)($fu['latest_epoch'] ?? 0); ?>">
                        <input type="hidden" name="only_stale"   value="1">
                        <button type="submit" name="push_skin_all" class="btn-smack"
                                style="width:auto;height:auto;margin-top:0;padding:4px 14px;font-size:0.75rem;"
                                onclick="return confirm('Update this skin on all <?php echo (int)$fu['count']; ?> spoke(s) that are behind?');">
                            UPDATE ALL
                        </button>
                    </form>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div style="display:flex; flex-direction:column; gap:14px;">
            <?php foreach ($active_spokes as $sp): ?>
                <?php $st = $spoke_skin_status[$sp['id']] ?? $skin_status_for_node($sp); ?>
                <div style="border:1px solid var(--border,#333); border-radius:6px; padding:12px 14px;">
                    <div style="display:flex; justify-content:space-between; align-items:baseline; gap:10px; flex-wrap:wrap;">
                        <strong style="font-size:1rem;"><?php echo htmlspecialchars($sp['site_name'] ?: $sp['site_url']); ?></strong>
                        <span style="font-size:0.8rem; color:var(--text-muted,#888);">
                            <?php if ($st['active'] !== ''): ?>
                                active: <code><?php echo htmlspecialchars($st['active']); ?></code>
                            <?php else: ?>
                                active skin not reported yet
                            <?php endif; ?>
                        </span>
                    </div>

                    <?php if (!$st['reported']): ?>
                        <p style="margin:8px 0 0; font-size:0.85rem; color:var(--text-muted,#888);">
                            Not reported yet — this spoke needs a heartbeat on 0.7.343+ to list its skins.
                        </p>
                    <?php elseif (empty($st['skins'])): ?>
                        <p style="margin:8px 0 0; font-size:0.85rem; color:var(--text-muted,#888);">No skins reported.</p>
                    <?php else: ?>
                        <table class="skin-inventory-table">
                            <colgroup>
                                <col class="skin-col-name">
                                <col class="skin-col-version">
                                <col class="skin-col-status">
                                <col class="skin-col-action">
                            </colgroup>
                        <?php foreach ($st['skins'] as $sk): ?>
                            <tr style="border-top:1px solid var(--border,#2a2a2a);">
                                <td style="padding:6px 8px 6px 0;">
                                    <?php echo htmlspecialchars($sk['name']); ?>
                                    <?php if ($sk['is_active']): ?>
                                        <span style="margin-left:6px; font-size:0.7rem; padding:1px 6px; border-radius:3px; background:rgba(93,234,93,0.15); color:var(--success, #5dea5d);">ACTIVE</span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:6px 8px; color:var(--text-muted,#888); white-space:nowrap;">
                                    v<?php echo htmlspecialchars($sk['version']); ?><?php if ($sk['state'] === 'update'): ?> &rarr; v<?php echo htmlspecialchars((string)$sk['latest']); ?><?php endif; ?>
                                </td>
                                <td style="padding:6px 8px; white-space:nowrap;">
                                    <?php if ($sk['state'] === 'update'): ?>
                                        <span style="font-size:0.72rem; padding:2px 8px; border-radius:3px; background:rgba(200,140,0,0.18); color:var(--warning, #e0a020);">UPDATE READY</span>
                                    <?php elseif ($sk['state'] === 'current'): ?>
                                        <span style="font-size:0.72rem; padding:2px 8px; border-radius:3px; background:rgba(93,234,93,0.12); color:var(--success, #5dea5d);">UP TO DATE</span>
                                    <?php else: ?>
                                        <span style="font-size:0.72rem; padding:2px 8px; border-radius:3px; background:rgba(150,150,150,0.15); color:var(--text-muted, #999);">NOT IN REGISTRY</span>
                                    <?php endif; ?>
                                </td>
                                <td style="padding:6px 0 6px 8px; text-align:right; white-space:nowrap;">
                                    <?php if ($sk['state'] === 'update' && $sk['url'] !== ''): ?>
                                        <form method="POST" style="display:inline; margin:0;">
                                            <input type="hidden" name="spoke_id"     value="<?php echo (int)$sp['id']; ?>">
                                            <input type="hidden" name="skin_slug"    value="<?php echo htmlspecialchars($sk['slug']); ?>">
                                            <input type="hidden" name="download_url" value="<?php echo htmlspecialchars($sk['url']); ?>">
                                            <input type="hidden" name="signature"    value="<?php echo htmlspecialchars($sk['sig']); ?>">
                                            <input type="hidden" name="download_size" value="<?php echo (int)($sk['size'] ?? 0); ?>">
                                            <button type="submit" name="push_skin" class="btn-smack"
                                                    style="width:auto;height:auto;margin-top:0;padding:4px 12px;font-size:0.75rem;">
                                                UPDATE
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </table>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

    <?php elseif ($multisite_role === 'spoke'): ?>
        <!-- SPOKE MODE: Connected to a hub -->

        <?php $hub_node = array_filter($nodes, fn($n) => $n['role'] === 'hub'); ?>

        <div class="box">
            <h3>HUB CONNECTION STATUS</h3>

            <?php if (empty($hub_node)): ?>
                <p style="color:var(--text-muted,#888); margin-bottom:12px;">
                    Not connected to a hub. Generate a registration token below and share it with your hub administrator.
                </p>

                <div style="padding:12px 15px; background:rgba(200,140,0,0.12); border:1px solid rgba(200,140,0,0.45); border-radius:4px; margin-bottom:20px;">
                    <p style="margin:0; font-size:0.85rem; color:var(--warning, #c88c00);">
                        <strong>⚠ Security note:</strong> Only connect to a hub you personally own and control.
                        The hub will have admin-level access to this site — including the ability to push settings, deploy updates, and trigger maintenance mode.
                        Never connect to a hub operated by a third party.
                    </p>
                </div>

                <?php if ($reg_token_valid): ?>
                    <div style="padding:15px; background:var(--input-bg,#111); border:1px solid var(--border,#333); border-radius:4px; margin-bottom:20px;">
                        <p style="font-size:0.85rem; color:var(--text-muted,#888); margin-bottom:10px;">
                            <strong>Active Registration Token (valid for <?php echo max(1, ceil(($reg_token_expires - time()) / 60)); ?> more minutes):</strong>
                        </p>
                        <input id="reg-token-display" type="text" readonly
                               value="<?php echo htmlspecialchars($reg_token); ?>"
                               style="width:100%; box-sizing:border-box; font-family:monospace; font-size:1rem;
                                      letter-spacing:2px; padding:12px 14px; margin-bottom:8px;
                                      background:var(--input-bg,#111); border:1px solid var(--border,#333);
                                      border-radius:4px; color:var(--text, #e0e0e0); cursor:text;"
                               onclick="this.select();">
                        <button type="button" class="btn-smack" id="copy-token-btn" style="width:100%; margin-bottom:10px;"
                                onclick="navigator.clipboard.writeText(document.getElementById('reg-token-display').value).then(function(){ var b=document.getElementById('copy-token-btn'); b.textContent='COPIED ✓'; setTimeout(function(){ b.textContent='COPY'; }, 2000); });">
                            COPY
                        </button>
                        <p style="font-size:0.8rem; color:var(--accent,#aaa); margin-top:10px;">
                            Give this token to your hub administrator. It expires at <?php echo date('H:i:s', $reg_token_expires); ?>.
                        </p>
                    </div>
                <?php else: ?>
                    <form method="POST" class="mb-20">
                        <p class="dim" style="font-size:0.82rem; margin-bottom:12px;">
                            Joining a hub grants it admin-level access to this site, so it needs your password
                            and a current 2FA code. Leaving a hub never needs a password.
                            The grant is issued for the one hub you name and expires in 15 minutes.
                        </p>
                        <div class="lens-input-wrapper">
                            <label for="enrollment-hub"><strong>HUB ADDRESS</strong></label>
                            <input id="enrollment-hub" type="url" name="grant_hub_url" autocomplete="off"
                                   placeholder="https://hub.example.com" class="field-input" required>
                        </div>
                        <div class="reauth-row">
                            <div class="lens-input-wrapper">
                                <label for="enrollment-username">USERNAME</label>
                                <input id="enrollment-username" type="text" name="reauth_username" autocomplete="username"
                                       value="<?php echo htmlspecialchars((string)($_SESSION['user_login'] ?? '')); ?>" required>
                            </div>
                            <div class="lens-input-wrapper">
                                <label for="enrollment-password">PASSWORD</label>
                                <input id="enrollment-password" type="password" name="reauth_password"
                                       autocomplete="current-password" required>
                            </div>
                            <div class="lens-input-wrapper">
                                <label for="enrollment-totp">2FA CODE</label>
                                <input id="enrollment-totp" type="text" name="reauth_totp" inputmode="numeric"
                                       autocomplete="one-time-code" class="input-code" required>
                            </div>
                        </div>
                        <button type="submit" name="gen_reg_token" class="master-update-btn">
                            GENERATE REGISTRATION TOKEN
                        </button>
                    </form>
                <?php endif; ?>

            <?php else: ?>
                <?php $hub = current($hub_node); ?>
                <div class="hub-connected-border" style="padding:15px; background:var(--input-bg,#111);">
                    <p><strong>Connected to Hub:</strong> <?php echo htmlspecialchars($hub['site_name']); ?></p>
                    <p style="color:var(--text-muted,#888); font-size:0.9rem;">
                        URL: <a href="<?php echo htmlspecialchars($hub['site_url']); ?>" target="_blank" class="text-accent">
                            <?php echo htmlspecialchars($hub['site_url']); ?>
                        </a>
                    </p>
                    <p style="color:var(--text-muted,#888); font-size:0.9rem;">
                        Connected at: <?php echo date('Y-m-d H:i:s', strtotime($hub['connected_at'])); ?>
                    </p>
                </div>

                <div style="margin-top:20px; display:flex; gap:10px; align-items:center;">
                    <form method="POST">
                        <button type="submit" name="verify_hub" class="btn-smack btn-mt-0">
                            VERIFY CONNECTION
                        </button>
                    </form>
                    <form method="POST">
                        <button type="submit" name="disconnect_hub" class="btn-smack btn-mt-0 btn-danger" onclick="return confirm('Disconnect from hub? The hub will no longer be able to monitor this site.');">
                            DISCONNECT FROM HUB
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>

        <!-- WHAT THIS SITE LETS ITS HUB DO (consent gates) -->
        <div class="box">
            <h3>WHAT THIS SITE LETS ITS HUB DO</h3>
            <p class="dim" style="font-size:0.85rem; margin-bottom:16px;">
                These powerful hub actions are OFF by default. Turn on only what you want your hub to be able to do
                to this site. Switching one ON needs your password (plus your 2FA code if you use it). Turning things
                off is always allowed.
            </p>
            <?php
                $perm_defs = [
                    'perm_update' => ['multisite_allow_update', 'Install software updates on this site'],
                    'perm_skin'   => ['multisite_allow_skin',   'Install or re-install skins on this site'],
                    'perm_sso'    => ['multisite_allow_sso',    'Open an admin login session on this site (SSO)'],
                    'perm_backup' => ['multisite_allow_backup', 'Pull a full database backup from this site'],
                ];
            ?>
            <form method="POST">
                <div style="display:flex; flex-direction:column; gap:10px; margin-bottom:18px;">
                    <?php foreach ($perm_defs as $field => $def): ?>
                    <label style="display:flex; align-items:center; gap:10px; font-size:0.9rem; cursor:pointer;">
                        <input type="checkbox" name="<?php echo $field; ?>" value="1"
                               <?php echo (($settings[$def[0]] ?? '0') === '1') ? 'checked' : ''; ?>>
                        <?php echo htmlspecialchars($def[1]); ?>
                    </label>
                    <?php if ($field === 'perm_sso'): ?>
                    <p class="dim" style="font-size:0.78rem;margin:-5px 0 3px 27px;max-width:760px;">
                        Allows your authenticated hub to open this site's administration and FEDBOARD pages with a short-lived, one-time ticket. It does not let the hub publish or interact as this site without opening its local page.
                        <?php if (($settings['multisite_allow_sso'] ?? '0') !== '1'): ?><br>FEDBOARD switching into this site is off. The site remains connected to the multisite network.<?php endif; ?>
                    </p>
                    <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <div style="display:flex; gap:12px; flex-wrap:wrap; align-items:flex-end;">
                    <div>
                        <label class="overline">PASSWORD (to enable)</label>
                        <input type="password" name="reauth_password" autocomplete="off"
                               class="field-input">
                    </div>
                    <div>
                        <label class="overline">2FA CODE (if enabled)</label>
                        <input type="text" name="reauth_totp" inputmode="numeric" autocomplete="off"
                               class="field-input-120">
                    </div>
                    <button type="submit" name="save_hub_perms" class="btn-smack btn-mt-0" style="padding:8px 20px;">SAVE PERMISSIONS</button>
                </div>
            </form>
        </div>

        <!-- API ACCESS LOG -->
        <div class="box">
            <h3>API ACCESS LOG (Last 50 Calls)</h3>
            <?php
                $log = $pdo->query("
                    SELECT created_at FROM snap_multisite_queue
                    ORDER BY created_at DESC
                    LIMIT 50
                ")->fetchAll(PDO::FETCH_ASSOC);
            ?>
            <?php if (empty($log)): ?>
                <p class="text-muted">No API calls recorded yet.</p>
            <?php else: ?>
                <div class="ox-auto">
                    <table class="data-table">
                        <thead>
                            <tr class="border-b">
                                <th class="cell-l">TIMESTAMP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($log as $entry): ?>
                                <tr class="border-b">
                                    <td class="p-8">
                                        <?php echo htmlspecialchars(date('Y-m-d H:i:s', strtotime($entry['created_at']))); ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php endif; ?>

</div>

<style>
.smackback-badge { display:inline-block; font-size:0.7rem; letter-spacing:.08em; padding:2px 7px; border-radius:3px; font-weight:600; }
.smackback-breach { background:#7a1a1a; color:#ffaaaa; }
.smackback-clean  { background:#1a4a2a; color:#88ffaa; }
.smackback-unknown { color:var(--text-muted,#888); }

/* Action column — keep buttons in a stable flex row so they line up across all spoke rows */
.spoke-act-wrap { display:flex; align-items:center; justify-content:flex-end; gap:6px; white-space:nowrap; }
.spoke-act-wrap form { display:contents; } /* form is transparent to flex layout */
.spoke-act-wrap .action-authorize { min-width:105px; text-align:center; }
.spoke-act-wrap .action-view,
.spoke-act-wrap .action-warning   { min-width:118px; text-align:center; }
.spoke-act-wrap .action-delete    { min-width:95px;  text-align:center; }
.spoke-act-wrap .action-update    { min-width:72px;  text-align:center; }
.spoke-track-form { margin:0; }
.spoke-track-select {
    display:inline-block;
    width:112px;
    min-width:112px;
    height:30px;
    min-height:0;
    padding:0 22px 0 8px;
    border:1px solid var(--border,#555);
    background:var(--input-bg,#111);
    color:var(--text-muted,#888);
    font:700 0.68rem/30px monospace;
    letter-spacing:1px;
    cursor:pointer;
}
.spoke-track-select--dev { color:var(--warning,#f90); }

/* Skin deployment: fleet action first, surgical controls deliberately quiet. */
.skin-deploy-head { display:flex; justify-content:space-between; align-items:flex-start; gap:24px; margin-bottom:18px; }
.skin-deploy-head h3 { margin-bottom:5px; }
.skin-deploy-head p { margin:0; color:var(--text-muted,#888); font-size:.9rem; }
.skin-deploy-counts { min-width:180px; text-align:right; color:var(--text-muted,#888); font-size:.78rem; line-height:1.5; }
.skin-deploy-counts strong { display:block; color:var(--text,#eee); font-size:1.65rem; line-height:1; }
.skin-deploy-counts span { display:block; }
.skin-deploy-primary { display:flex; align-items:center; gap:18px; padding:18px; border:1px solid rgba(93,234,93,.32); border-radius:6px; background:rgba(93,234,93,.06); }
.skin-deploy-primary form { margin:0; }
.skin-deploy-primary .master-update-btn { width:auto; margin:0; white-space:nowrap; }
.skin-deploy-primary p { margin:0; color:var(--text-muted,#888); font-size:.82rem; }
.skin-deploy-advanced { margin-top:14px; border-top:1px solid var(--border,#333); padding-top:12px; }
.skin-deploy-advanced summary { cursor:pointer; color:var(--text-muted,#888); font-size:.82rem; text-transform:uppercase; letter-spacing:.06em; }
.skin-deploy-form { display:grid; grid-template-columns:minmax(220px,1fr) minmax(220px,1fr); gap:12px 18px; margin-top:14px; }
.skin-deploy-form label { margin:0; }
.skin-deploy-buttons { grid-column:1/-1; display:flex; gap:8px; flex-wrap:wrap; }
.skin-deploy-buttons .btn-smack { width:auto; height:auto; margin:0; padding:8px 18px; }
.skin-inventory-table { width:100%; table-layout:fixed; border-collapse:collapse; margin-top:10px; font-size:.88rem; }
.skin-inventory-table .skin-col-name { width:42%; }
.skin-inventory-table .skin-col-version { width:20%; }
.skin-inventory-table .skin-col-status { width:23%; }
.skin-inventory-table .skin-col-action { width:15%; }
@media (max-width:700px) {
    .skin-deploy-head, .skin-deploy-primary { flex-direction:column; }
    .skin-deploy-counts { text-align:left; }
    .skin-deploy-form { grid-template-columns:1fr; }
    .skin-inventory-table .skin-col-name { width:38%; }
    .skin-inventory-table .skin-col-version { width:24%; }
    .skin-inventory-table .skin-col-status { width:38%; }
    .skin-inventory-table .skin-col-action { width:0; }
}
</style>

<?php include 'core/admin-footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
