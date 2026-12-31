<?php
/**
 * SNAPSMACK - Multisite API Handler
 *
 * Handles inbound API requests from hub installations. Endpoints are routed
 * by api.php. All write endpoints require a valid Bearer API key. The
 * /handshake endpoint uses a one-time registration token instead.
 *
 * Route structure: multisite/{resource}/{sub-action}
 *   multisite/handshake
 *   multisite/heartbeat
 *   multisite/comments/pending
 *   multisite/comments/action
 *   multisite/posts/recent
 *   multisite/posts/create
 *   multisite/stats/daily
 *   multisite/updates/status
 *   multisite/updates/finalize
 *   multisite/backup/status
 *   multisite/backup/log
 *   multisite/auth/sso-token
 *   multisite/blogroll/list
 *   multisite/blogroll/sync
 *   multisite/disconnect
 *   multisite/ban-sync      — bidirectional ban hash exchange (Shield Tier 1)
 *   multisite/fediverse/status      — federation + relay state (fleet-join preflight)
 *   multisite/fediverse/relay-join  — hub-triggered relay join (fail-closed on handle)
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// --- ENVIRONMENT BOOTSTRAP ---
if (!defined('BASE_URL')) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    define('BASE_URL', $protocol . '://' . $_SERVER['HTTP_HOST'] . '/');
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/public-address.php'; // SS-2205: the one public-address check
require_once __DIR__ . '/constants.php';
require_once __DIR__ . '/mesh-helpers.php';
require_once __DIR__ . '/stats-logger.php';

// --- RESPONSE HELPERS ---
function ms_respond($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function ms_ok(array $data = []): void  { ms_respond(array_merge(['ok' => true], $data)); }
function ms_err(string $msg, int $code = 400): void { ms_respond(['ok' => false, 'error' => $msg], $code); }

// --- ROUTE PARSING ---
// Route arrives as the portion after 'api/' e.g. 'multisite/comments/pending'
$parts      = explode('/', trim($GLOBALS['route'] ?? ($_GET['route'] ?? ''), '/'));
$resource   = $parts[1] ?? '';   // heartbeat, comments, posts, etc.
$sub_action = $parts[2] ?? '';   // pending, action, recent, etc.
$method     = $_SERVER['REQUEST_METHOD'];

// --- SECAUDIT 064: the action-aware half of the breach write gate --------
// api.php deliberately does not gate 'multisite', because the front door
// cannot see which action this is and three of them MUST keep working on a
// breached site: the signed update (the way out), smackback/report (the
// alarm) and run-crons (the housekeeping -- SS-1055 says gating it in the
// wrong place takes fleet cron down). Now that the action is parsed, gate
// everything else. run-crons is matched by RESOURCE, not by method, because
// :530 below has no method check at all.
require_once __DIR__ . '/breach-write-gate.php';
snap_breach_write_gate_multisite($pdo, $resource, $sub_action, $method);

// --- SETTINGS ---
try {
    $settings = $pdo->query("SELECT setting_key, setting_val FROM snap_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (Exception $e) {
    ms_err('Database unavailable', 503);
}

// --- AUTHORIZATION HEADER HELPER ---
// nginx/PHP-FPM often strips HTTP_AUTHORIZATION from $_SERVER.
// Fall back to getallheaders() so Bearer auth works regardless of server config.
function ms_get_auth_header(): string {
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        $hdrs = getallheaders();
        foreach ($hdrs as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) { $h = $v; break; }
        }
    }
    return $h;
}

// --- HTTPS CHECK (handshake only) ---
// Handles direct HTTPS, reverse proxy (X-Forwarded-Proto), and Cloudflare Tunnel (CF-Visitor).
$is_https = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
         || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
         || (json_decode($_SERVER['HTTP_CF_VISITOR'] ?? '{}', true)['scheme'] ?? '') === 'https';

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/handshake
// One-time registration. Validates the reg token, issues API keys, stores node.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'handshake' && $method === 'POST') {
    if (!$is_https) {
        ms_err('HTTPS required for handshake');
    }

    $remote_url  = trim($_POST['site_url']  ?? '');
    $remote_name = trim($_POST['site_name'] ?? 'Unknown Hub');
    $token       = trim($_POST['token']     ?? '');

    if (!$remote_url || !$token) {
        ms_err('site_url and token are required');
    }

    // SECAUDIT 061 finding A. This endpoint used to ask one question -- does
    // the submitted value equal snap_settings.multisite_reg_token, and is it
    // unexpired -- which meant database-write authority was enough to
    // manufacture an enrollment. I read that comparison here before changing
    // it, so the gap is verified. SECAUDIT 061 also reports a 19 October
    // enrollment done this way with no password and no TOTP code, and Sean
    // recalls the event himself: "dingleberry joined a site to the hub
    // without user/pass and totp. sites aren't supposed to join a hub without
    // authentication." (29 October.) The date and which site remain the
    // report's and are not independently confirmed. His rule is the point of
    // this check: a site must never join a hub without password and 2FA.
    //
    // The MAC is now checked FIRST, against a key that lives in a file and
    // never in MariaDB, and the grant must name this spoke, the calling hub,
    // and the single action fleet.enroll. A row written by hand fails on
    // format before any comparison with the database happens. See
    // core/enrollment-grant.php for what this does and does not protect
    // against; it is not root-proof and is not described as such.
    require_once __DIR__ . '/enrollment-grant.php';

    $_verdict = snap_enrollment_grant_verify($token, [
        'spoke' => BASE_URL,
        'hub'   => $remote_url,
    ]);
    if (!$_verdict['ok']) {
        snap_enrollment_audit($pdo, 'rejected', [
            'reason'       => (string)$_verdict['reason'],
            'grant_digest' => snap_enrollment_grant_digest($token),
            'spoke_origin' => (string)BASE_URL,
            'hub_origin'   => $remote_url,
            'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
        // One message for every failure. A prober must not be able to tell a
        // wrong MAC from an expired grant from no grant at all.
        ms_err('Invalid or expired registration token', 401);
    }
    $_claims = (array)$_verdict['claims'];
    $_digest = snap_enrollment_grant_digest($token);

    // The stored row is the one-time STATE, and it is now a digest. Claiming
    // it atomically BEFORE issuing keys still does the job it always did: two
    // concurrent handshakes cannot both pass and both register, because the
    // conditional UPDATE matches for exactly one racer and the loser sees 0
    // rows. A valid grant whose digest is not the outstanding one -- replayed,
    // superseded, or already consumed -- fails here.
    $claim = $pdo->prepare("UPDATE snap_settings SET setting_val = '' WHERE setting_key = 'multisite_reg_token' AND setting_val = ?");
    $claim->execute([$_digest]);
    if ($claim->rowCount() < 1) {
        snap_enrollment_audit($pdo, 'rejected', [
            'reason'       => 'not_outstanding',
            'grant_digest' => $_digest,
            'nonce'        => (string)($_claims['nonce'] ?? ''),
            'spoke_origin' => (string)BASE_URL,
            'hub_origin'   => $remote_url,
            'admin_id'     => (int)($_claims['admin'] ?? 0),
            'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
        ms_err('Registration token already used', 401);
    }

    // Expiry is carried INSIDE the signed grant and was already checked, so
    // the settings expiry row is no longer load-bearing for authorization.
    // It is left in place and still written, because the admin page reads it
    // to show how long is left.

    // Generate a persistent key pair: hub calls us with api_key_local,
    // we call the hub with api_key_remote.
    $api_key_local  = bin2hex(random_bytes(32));  // hub → spoke auth (FULL)
    $api_key_remote = bin2hex(random_bytes(32));  // spoke → hub auth (returned to hub)
    // 0.7.261: least-privilege hub→spoke key, valid ONLY on multisite/backup/*.
    // SUYB presents this (instead of the full api_key_local) so the god key never
    // lands in a desktop profile. Additive: api_key_local still works everywhere.
    $api_key_backup = bin2hex(random_bytes(32));

    // Belt-and-suspenders: ensure the column exists even if a canonical sync was
    // skipped on this spoke. Harmless if it already exists / engine lacks IF NOT EXISTS.
    try {
        $pdo->exec("ALTER TABLE snap_multisite_nodes ADD COLUMN IF NOT EXISTS api_key_backup varchar(255) NOT NULL DEFAULT ''");
    } catch (\PDOException $e) { /* column already present, or unsupported syntax — canonical covers it */ }

    try {
        $pdo->prepare("
            INSERT INTO snap_multisite_nodes
                (role, site_url, site_name, api_key_local, api_key_remote, api_key_backup, status, connected_at)
            VALUES ('hub', ?, ?, ?, ?, ?, 'active', NOW())
            ON DUPLICATE KEY UPDATE
                role           = VALUES(role),
                api_key_local  = VALUES(api_key_local),
                api_key_remote = VALUES(api_key_remote),
                api_key_backup = VALUES(api_key_backup),
                site_name      = VALUES(site_name),
                status         = 'active',
                connected_at   = NOW()
        ")->execute([$remote_url, $remote_name, $api_key_local, $api_key_remote, $api_key_backup]);

        // Burn the one-time token
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, '') ON DUPLICATE KEY UPDATE setting_val = ''")->execute(['multisite_reg_token']);
        $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, '0') ON DUPLICATE KEY UPDATE setting_val = '0'")->execute(['multisite_reg_token_expires']);

        snap_enrollment_audit($pdo, 'consumed', [
            'grant_digest' => $_digest,
            'nonce'        => (string)($_claims['nonce'] ?? ''),
            'spoke_origin' => (string)BASE_URL,
            'hub_origin'   => $remote_url,
            'admin_id'     => (int)($_claims['admin'] ?? 0),
            'stepup_at'    => (int)($_claims['stepup_at'] ?? 0),
            'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);

        ms_ok([
            'api_key'          => $api_key_local,   // hub presents this when calling us (hub→spoke, FULL)
            'api_key_outbound' => $api_key_remote,  // we present this when calling hub (spoke→hub)
            'api_key_backup'   => $api_key_backup,  // hub presents this for backup-only pulls (0.7.261)
            'site_url'         => BASE_URL,
            'site_name'        => $settings['site_name'] ?? 'SNAPSMACK',
            'version'          => SNAPSMACK_VERSION,
        ]);
    } catch (\PDOException $e) {
        ms_err('Registration failed: ' . $e->getMessage());
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/ping
// Spoke-initiated connectivity check. Uses api_key_remote auth (the key the
// spoke generated during handshake, stored on the hub as api_key_remote).
// Normal Bearer auth uses api_key_local which is hub→spoke only.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'ping' && $method === 'GET') {
    $ping_key = '';
    if (preg_match('/^Bearer\s+(\S+)$/i', ms_get_auth_header(), $pm)) {
        $ping_key = $pm[1];
    }
    if (!$ping_key) ms_err('Authorization header required', 401);
    // SS-1417: a restored Recovery Kit dump can carry the redaction marker into
    // api_key_remote. Never let it authenticate.
    if (!ms_is_authenticating_fleet_key($ping_key)) ms_err('Invalid key', 401);

    $spoke_stmt = $pdo->prepare("
        SELECT id FROM snap_multisite_nodes
        WHERE api_key_remote = ? AND role = 'spoke'
        LIMIT 1
    ");
    $spoke_stmt->execute([$ping_key]);
    $spoke_row = $spoke_stmt->fetch(PDO::FETCH_ASSOC);
    if (!$spoke_row) {
        ms_err('Invalid key or spoke not registered', 401);
    }

    // Mark spoke as active — ping is the recovery path for offline spokes.
    $pdo->prepare("
        UPDATE snap_multisite_nodes
        SET status = 'active', last_seen_at = NOW()
        WHERE id = ?
    ")->execute([$spoke_row['id']]);

    // Mesh: if THIS install is a hub, include the canonical roster of peers
    // so the spoke can learn about its siblings. Excludes the caller from
    // the roster so they don't see themselves.
    $mesh_roster = [];
    if (($settings['multisite_role'] ?? '') === 'hub') {
        // Look up the calling spoke's URL so we exclude them.
        $caller_url_stmt = $pdo->prepare(
            "SELECT site_url FROM snap_multisite_nodes
             WHERE api_key_remote = ? AND role = 'spoke' LIMIT 1"
        );
        $caller_url_stmt->execute([$ping_key]);
        $caller_url = (string)($caller_url_stmt->fetchColumn() ?: '');
        $mesh_roster = ms_build_roster($pdo, $caller_url);
    }

    ms_ok([
        'version' => SNAPSMACK_VERSION,
        'mesh'    => [
            'role'   => $settings['multisite_role'] ?? '',
            'peers'  => $mesh_roster,
            'hub_url'=> ($settings['multisite_role'] ?? '') === 'hub' ? BASE_URL : '',
        ],
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/peers/list
// Hub-only. Returns the canonical roster for any authenticated peer that
// asks. Spokes use this on demand (e.g. from a "Sync Network Roster" button)
// in addition to the implicit roster delivery on ping.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'peers' && $sub_action === 'list' && $method === 'GET') {
    if (($settings['multisite_role'] ?? '') !== 'hub') {
        ms_err('Only the hub can serve the peer roster', 403);
    }

    $peers_key = '';
    if (preg_match('/^Bearer\s+(\S+)$/i', ms_get_auth_header(), $pm2)) {
        $peers_key = $pm2[1];
    }
    if (!$peers_key) ms_err('Authorization header required', 401);
    // SS-1417: reject the Recovery Kit redaction marker on api_key_remote.
    if (!ms_is_authenticating_fleet_key($peers_key)) ms_err('Invalid key', 401);

    $caller_stmt = $pdo->prepare(
        "SELECT site_url FROM snap_multisite_nodes
         WHERE api_key_remote = ? AND status = 'active' LIMIT 1"
    );
    $caller_stmt->execute([$peers_key]);
    $caller_url = (string)($caller_stmt->fetchColumn() ?: '');
    if ($caller_url === '') ms_err('Invalid key', 401);

    ms_ok([
        'hub_url' => BASE_URL,
        'peers'   => ms_build_roster($pdo, $caller_url),
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/search  (hub-proxied piggyback search — Option B)
// Spoke-initiated. A spoke borrows the hub's AUTHENTICATED Pixelfed/Mastodon
// search so the OAuth token never leaves the hub — one place to add/test/rotate,
// no secret fan-out to spoke DBs. Uses api_key_remote auth (spoke→hub), exactly
// like multisite/ping above; sits ABOVE the api_key_local block on purpose.
// Body: {"kind":"hashtag"|"query","term":"...","limit":40}
// Returns {ok, proxied, results}. proxied=false → hub has no usable accounts,
// so the spoke falls back to its own public unauthenticated search.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'search' && $method === 'POST') {
    $skey = '';
    if (preg_match('/^Bearer\s+(\S+)$/i', ms_get_auth_header(), $psm)) $skey = $psm[1];
    if (!$skey) ms_err('Authorization header required', 401);
    // SS-1417: reject the Recovery Kit redaction marker on api_key_remote.
    if (!ms_is_authenticating_fleet_key($skey)) ms_err('Invalid key', 401);

    $sstmt = $pdo->prepare(
        "SELECT id FROM snap_multisite_nodes WHERE api_key_remote = ? AND role = 'spoke' LIMIT 1"
    );
    $sstmt->execute([$skey]);
    if (!$sstmt->fetch(PDO::FETCH_ASSOC)) ms_err('Invalid key or spoke not registered', 401);

    if (($settings['multisite_role'] ?? '') !== 'hub') ms_err('This node is not a hub', 403);

    $body  = json_decode(file_get_contents('php://input') ?: '', true);
    $kind  = (is_array($body) && ($body['kind'] ?? '') === 'hashtag') ? 'hashtag' : 'query';
    $term  = is_array($body) ? trim((string)($body['term'] ?? '')) : '';
    $limit = is_array($body) ? (int)($body['limit'] ?? 40) : 40;
    if ($term === '') ms_err('term required', 400);

    if (!function_exists('sv_active_search_accounts')) { @require_once __DIR__ . '/fediverse.php'; }

    // No usable accounts (or FEDIVERSE off) → tell the spoke to fall back to public.
    if (($settings['fediverse_enabled'] ?? '0') !== '1'
        || !function_exists('sv_active_search_accounts')
        || !sv_active_search_accounts($pdo)) {
        ms_ok(['proxied' => false, 'results' => []]);
    }

    $results = ($kind === 'hashtag')
        ? sv_authed_hashtag_timeline($pdo, $settings, $term, $limit)
        : sv_authed_search($pdo, $settings, $term);
    ms_ok(['proxied' => true, 'results' => is_array($results) ? $results : []]);
}

// ─────────────────────────────────────────────────────────────────────────────
// BEARER TOKEN AUTH — all endpoints below require this
// ─────────────────────────────────────────────────────────────────────────────
$api_key = '';
if (preg_match('/^Bearer\s+(\S+)$/i', ms_get_auth_header(), $m)) {
    $api_key = $m[1];
}
if (!$api_key) {
    ms_err('Authorization header required', 401);
}
// SS-1417: a restored Recovery Kit dump can place the public redaction marker
// into api_key_local / api_key_remote / api_key_backup on an active node row.
// Reject it here, above BOTH the full-key lookup and the api_key_backup
// fallback below, so neither gate can be opened with it.
if (!ms_is_authenticating_fleet_key($api_key)) {
    ms_err('Invalid key', 401);
}

$node_stmt = $pdo->prepare("
    SELECT id, site_url, site_name, role
    FROM snap_multisite_nodes
    WHERE api_key_local = ? AND status = 'active'
    LIMIT 1
");
$node_stmt->execute([$api_key]);
$node = $node_stmt->fetch(PDO::FETCH_ASSOC);

// 0.7.261 — least-privilege backup key. If the presented Bearer is not the FULL
// api_key_local, accept it ONLY if it matches this node's api_key_backup, and ONLY
// for multisite/backup/* resources. Additive: api_key_local still reaches everything.
// try/catch so a pre-migration spoke (column not yet present) just falls through to 401.
$ms_key_scope = 'full';
if (!$node) {
    try {
        $bkp_stmt = $pdo->prepare("
            SELECT id, site_url, site_name, role
            FROM snap_multisite_nodes
            WHERE api_key_backup = ? AND api_key_backup <> '' AND status = 'active'
            LIMIT 1
        ");
        $bkp_stmt->execute([$api_key]);
        $node = $bkp_stmt->fetch(PDO::FETCH_ASSOC);
        if ($node) { $ms_key_scope = 'backup'; }
    } catch (\PDOException $e) {
        $node = false; // column missing on this spoke — fail closed to normal 401
    }
}

// The HUB itself has no node row (it is not its own spoke), so nothing above
// can authenticate a fleet tool asking the hub for its own heartbeat — the
// hub's discovery credential is a 'hub'-type key in snap_ohsnap_keys, which
// already reads every node's full key from suyb-data.php. Accept that same key
// here for the READ-ONLY heartbeat only, so CRONOMETER can show the hub next to
// its spokes instead of a permanent 401 (2026-09-14). Nothing else: the scope
// is 'heartbeat' and every other resource still needs a node key.
if (!$node && (($resource === 'heartbeat' && $method === 'GET') || ($resource === 'login-address' && $sub_action === '' && $method === 'GET') || ($resource === 'login-address' && $sub_action === 'rotate' && $method === 'POST'))
    && preg_match('/^[a-f0-9]{64}$/i', $api_key)) {
    try {
        $allowedTypes = ($resource === 'login-address' && $sub_action === '') ? "('hub', 'suyb')" : "('hub')";
        $hk = $pdo->prepare("SELECT id, expires_at FROM snap_ohsnap_keys
                             WHERE key_hash = ? AND is_active = 1 AND key_type IN {$allowedTypes} LIMIT 1");
        $hk->execute([hash('sha256', $api_key)]);
        $hk_row = $hk->fetch(PDO::FETCH_ASSOC);
        $hk_exp = $hk_row['expires_at'] ?? null;
        if ($hk_row && ($hk_exp === null || $hk_exp === '' || strtotime((string)$hk_exp) > time())) {
            $node = ['id' => 0, 'site_url' => rtrim((string)($settings['site_url'] ?? ''), '/'),
                     'site_name' => (string)($settings['site_name'] ?? ''), 'role' => 'self'];
            $ms_key_scope = ($resource === 'login-address' && $sub_action === 'rotate') ? 'full' : ($resource === 'login-address' ? 'tool' : 'heartbeat');
        }
    } catch (\PDOException $e) { $node = false; }
}

if (!$node) {
    ms_err('Invalid or revoked API key', 401);
}

// A backup-scoped key may touch NOTHING outside multisite/backup/* (plus read-only login-address discovery for SUYB).
if ($ms_key_scope === 'backup' && $resource !== 'backup' && !($resource === 'login-address' && $sub_action === '' && $method === 'GET')) {
    ms_err('This key is scoped to backup operations only', 403);
}

$node_id = $node['id'];

// Touch last_seen (a real node row only; the hub's self-heartbeat has none)
if ($node_id > 0) {
    $pdo->prepare("UPDATE snap_multisite_nodes SET last_seen_at = NOW() WHERE id = ?")->execute([$node_id]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/provision-key
// FULL (api_key_local) auth ONLY. The hub asks this spoke to mint a
// least-privilege TOOL key (default 'sybu') on the operator's behalf, so the
// desktop fleet is genuinely set-up-once — no per-site posting key made by hand.
// A backup-scoped key is already 403'd above; belt-and-braces re-checks 'full'.
// Idempotent by rotation: any prior HUB-provisioned key of the same type is
// revoked, then exactly one key is installed, so re-running Discover never piles
// keys up. This grants nothing api_key_local cannot already do.
//
// Two modes, distinguished by the body:
//   {"key_type":"suyb"}                        → MINT a fresh per-site key (legacy).
//   {"key_type":"suyb","key_value":"<64hex>"}  → INSTALL a caller-supplied value,
//        i.e. the ONE shared fleet key, so every site accepts the same backup key
//        (kills the per-site drift). The value is stored hashed exactly like a
//        minted key; the caller already holds it, so it is NOT echoed back.
// Returns: {ok, key_type, key_prefix, expires_at, shared, [api_key if minted]}
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'provision-key' && $method === 'POST') {
    // SECAUDIT: hub→spoke only. api_key_local is a symmetric secret the spoke
    // also holds; without this a spoke could replay its own key to mint a live
    // tool credential ON the hub. The matched row's role must be 'hub'.
    if ($node['role'] !== 'hub') ms_err('Only a hub may provision keys on this node', 403);
    if ($ms_key_scope !== 'full') {
        ms_err('A full hub key is required to provision tool keys', 403);
    }
    $pv_body = json_decode(file_get_contents('php://input') ?: '', true);
    $pv_type = is_array($pv_body) ? strtolower(trim((string)($pv_body['key_type'] ?? 'sybu'))) : 'sybu';
    // Only genuine per-site TOOL keys may be installed this way — never 'hub'.
    if (!in_array($pv_type, ['sybu', 'suyb', 'gyss', 'ohsnap', 'tyswy',
                              'unzucker', 'flkrfckr', 'smackpress', 'bloggerflogger'], true)) {
        ms_err('key_type not provisionable', 400);
    }
    // Optional caller-supplied value = the single shared fleet key. Must match the
    // Bearer-key format the login path validates (64 lowercase hex).
    $pv_supplied = is_array($pv_body) ? strtolower(trim((string)($pv_body['key_value'] ?? ''))) : '';
    if ($pv_supplied !== '' && !preg_match('/^[a-f0-9]{64}$/', $pv_supplied)) {
        ms_err('key_value must be 64 hexadecimal characters', 400);
    }
    $pv_shared = ($pv_supplied !== '');
    try {
        // A spoke that never opened Admin -> API Keys may lack the newer columns.
        foreach ([
            "ALTER TABLE snap_ohsnap_keys ADD COLUMN key_type VARCHAR(20) NOT NULL DEFAULT 'ohsnap' AFTER label",
            "ALTER TABLE snap_ohsnap_keys ADD COLUMN key_prefix VARCHAR(8) NOT NULL DEFAULT '' AFTER key_hash",
            "ALTER TABLE snap_ohsnap_keys ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER last_used_at",
        ] as $pv_alter) {
            try { $pdo->exec($pv_alter); } catch (\PDOException $e) { /* column already present */ }
        }
        $pv_label = $pv_shared
            ? 'HUB shared key (' . $pv_type . ')'
            : 'HUB auto-provisioned (' . $pv_type . ')';
        // Retire EVERY prior hub-provisioned key of this type (both the legacy
        // per-site 'auto-provisioned' label and any earlier shared one) so the
        // site converges on exactly one active hub key. A user's own manually
        // created key (any non-'HUB ' label) is left untouched, so a per-site
        // revoke on the admin page still means what it says.
        $pdo->prepare("UPDATE snap_ohsnap_keys SET is_active = 0 WHERE key_type = ? AND label LIKE 'HUB %'")
            ->execute([$pv_type]);
        $pv_raw     = $pv_shared ? $pv_supplied : bin2hex(random_bytes(32));
        $pv_hash    = hash('sha256', $pv_raw);
        $pv_prefix  = substr($pv_raw, 0, 8);
        $pv_expires = date('Y-m-d H:i:s', strtotime('+1 year'));
        $pdo->prepare("INSERT INTO snap_ohsnap_keys (label, key_type, key_hash, key_prefix, expires_at, user_id)
                       VALUES (?, ?, ?, ?, ?, NULL)")
            ->execute([$pv_label, $pv_type, $pv_hash, $pv_prefix, $pv_expires]);
        $pv_out = ['key_type' => $pv_type, 'key_prefix' => $pv_prefix,
                   'expires_at' => $pv_expires, 'shared' => $pv_shared];
        // Only echo a freshly MINTED key; never reflect a caller-supplied value.
        if (!$pv_shared) $pv_out['api_key'] = $pv_raw;
        ms_ok($pv_out);
    } catch (\Throwable $e) {
        ms_err('Provisioning failed', 500);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINTS: multisite/keys, multisite/keys/revoke, multisite/keys/delete
// Remote key ledger & lifecycle for KEYS PLEASE (SS-1398 / SS-1400).
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'keys' && $method === 'GET') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may inspect fleet keys', 403);
    if ($ms_key_scope !== 'full') ms_err('A full hub key is required', 403);
    require_once __DIR__ . '/ohsnap-keys-helpers.php';
    ms_ok(['keys' => snap_ohsnap_keys_list($pdo)]);
}

if (($resource === 'keys/revoke' || $resource === 'keys/delete') && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may manage keys on this node', 403);
    if ($ms_key_scope !== 'full') ms_err('A full hub key is required', 403);
    require_once __DIR__ . '/ohsnap-keys-helpers.php';
    require_once __DIR__ . '/reauth.php';

    $k_body = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
    $key_id = (int)($k_body['key_id'] ?? 0);
    $pw     = (string)($k_body['reauth_password'] ?? '');
    $totp   = (string)($k_body['reauth_totp'] ?? '');

    if (empty($_SESSION['user_id'])) {
        $admin_id = (int)$pdo->query(
            "SELECT id FROM snap_users WHERE user_role IN ('admin', 'owner') ORDER BY id ASC LIMIT 1"
        )->fetchColumn();
        if ($admin_id > 0) {
            $_SESSION['user_id'] = $admin_id;
        }
    }
    $ra = snap_ohsnap_keys_stepup($pdo, $pw, $totp);
    if (!$ra['ok']) {
        $code = !empty($ra['locked']) ? 429 : 403;
        ms_err((string)$ra['error'], $code);
    }

    $res = ($resource === 'keys/revoke')
        ? snap_ohsnap_key_revoke($pdo, $key_id)
        : snap_ohsnap_key_delete($pdo, $key_id);
    if (!$res['ok']) {
        ms_err((string)($res['error'] ?? 'Key action failed'), (int)$res['status']);
    }
    ms_ok(['key_id' => $key_id, 'action' => $resource === 'keys/revoke' ? 'revoked' : 'deleted']);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: multisite/run-crons
// Fleet cron driver. CRONOMETER (or any full-key caller) hits this so a site's
// due jobs run even with zero visitor traffic and no system crontab. It just
// invokes the same web-cron tick that fires on public page loads — RSS fetch and
// fediverse delivery run after the response flushes (register_shutdown_function),
// so the caller gets an immediate ok and never waits. Idempotent + self-throttled:
// the tick's own due-checks and DB locks mean a hit that isn't due does nothing.
// Requires FULL api_key_local auth (this sits below the Bearer gate above).
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'run-crons') {
    // SS-1055: only the hub's full management key for this site may run its
    // scheduled tasks. That key matches this site's role='hub' row; a spoke's
    // key, or a key the hub holds for a different site, does not. (Sean's yes,
    // PM 22754.) An old CRONOMETER profile without the site's full key may
    // need the site added again.
    if ($ms_key_scope !== 'full' || ($node['role'] ?? '') !== 'hub') {
        ms_err('Running scheduled tasks needs the hub\'s full management key for this site', 403);
    }
    $ran = [];
    if (is_file(__DIR__ . '/fediverse-webcron.php')) {
        require_once __DIR__ . '/fediverse-webcron.php';
        if (function_exists('sv_web_cron_tick')) {
            try {
                sv_web_cron_tick($pdo, $settings);
                $ran[] = 'web-cron tick scheduled';
                // Launcher-owned evidence for the dashboard. rss_last_run is
                // shared by CLI, RUN NOW, and this path, so it cannot identify
                // the hub by itself.
                $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('rss_hub_driver_last_tick', ?)
                    ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
                    ->execute([date('Y-m-d H:i:s')]);
            }
            catch (Throwable $e) { error_log('run-crons tick failed: ' . $e->getMessage()); }
        }
    }
    // The authenticated fleet driver is the fallback on hosts without system
    // cron. The monthly runner is normally a no-op; on a hub it sends one
    // consolidated message, while spokes explicitly delegate to that hub.
    if (($settings['multisite_role'] ?? '') === 'hub') register_shutdown_function(static function () use ($pdo) {
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        try {
            require_once __DIR__ . '/monthly-activity-summary.php';
            snap_monthly_activity_maybe_send($pdo);
        } catch (Throwable $e) {
            error_log('Monthly activity fallback failed: ' . $e->getMessage());
        }
    });
    ms_ok([
        'triggered'    => $ran,
        'rss_last_run' => $settings['rss_last_run'] ?? null,
        'fediverse_cron_last_run' => $settings['fediverse_cron_last_run'] ?? null,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/fediverse/status
// The hub asks this spoke where it stands before a fleet relay join: is
// federation on, what handle did the operator EXPLICITLY choose (blank means
// the blog is still answering under the legacy site-name fallback), and what
// is its current relay join state. Read-only. FULL api_key_local auth.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'fediverse' && $sub_action === 'status' && $method === 'GET') {
    require_once __DIR__ . '/fediverse.php';
    $fj_state = '';
    try {
        $fj = $pdo->prepare("SELECT state FROM snap_ap_following WHERE actor_url = ? LIMIT 1");
        $fj->execute([sv_relay_actor_url($settings)]);
        $fj_state = (string)($fj->fetchColumn() ?: '');
    } catch (Throwable $e) { /* following table absent = never joined */ }
    ms_ok([
        'enabled'          => sv_enabled($settings),
        'handle'           => trim((string)($settings['fediverse_handle'] ?? '')),
        'handle_effective' => sv_handle($settings),
        'domain'           => sv_domain($settings),
        'relay_url'        => sv_relay_actor_url($settings),
        'relay_joined'     => (string)($settings['photoblogs_relay_joined'] ?? '0') === '1',
        'join_state'       => $fj_state,
        'alias_enabled'    => function_exists('sv_alias_enabled') ? sv_alias_enabled($settings) : false,
        'acct'             => function_exists('sv_acct') ? sv_acct($settings) : '',
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/fediverse/relay-join
// The hub tells this spoke to join the network relay at relay_url. FAIL-CLOSED:
// refused unless federation is enabled AND the operator explicitly chose a
// handle — a blog must never enter the network answering under the legacy
// site-name/domain fallback (the trap the portal's blank+required handle field
// exists to prevent). The Follow is signed with THIS spoke's own key, exactly
// as if the operator pressed JOIN NETWORK on its portal. FULL api_key_local auth.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'fediverse' && $sub_action === 'relay-join' && $method === 'POST') {
    // SS-1055: hub->spoke only. One secret authenticates inbound at both ends, so
    // without this a spoke presenting the hub->spoke key could drive this spoke
    // into a relay join. The same role guard the posts/create path already uses.
    if ($node['role'] !== 'hub') ms_err('Only a hub may command a relay join on this node', 403);
    require_once __DIR__ . '/fediverse.php';
    if (!sv_enabled($settings)) {
        ms_err('Federation is not enabled on this blog.');
    }
    if (trim((string)($settings['fediverse_handle'] ?? '')) === '') {
        ms_err('No handle chosen — set this blog\'s fediverse handle before joining the network.');
    }
    $fj_relay = trim((string)($_POST['relay_url'] ?? ''));
    if ($fj_relay === '' || stripos($fj_relay, 'https://') !== 0) {
        ms_err('relay_url must be an https actor URL.');
    }
    // sv_relay_join() reads the relay actor from settings, so point it there first.
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('photoblogs_relay_url', ?)
                   ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")->execute([$fj_relay]);
    $settings['photoblogs_relay_url'] = $fj_relay;
    list($fj_ok, $fj_msg) = sv_relay_join($pdo, $settings);
    $fj_ok ? ms_ok(['message' => $fj_msg]) : ms_err($fj_msg);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/fediverse/relay-admit
// A management hub asks THIS install — which must actually BE the smackcast
// relay — to pre-admit one fleet domain, so that domain's Follow lands active
// instead of sitting pending. Before this, the FLEET join wrote to the
// EXECUTING hub's own allowlist, which admits nobody when the relay runs on a
// different install (foundtextures pushes, photoblogs.fyi is the relay).
// FAIL-CLOSED: refused on any install that is not the relay. FULL api_key_local
// auth — the caller is a mutually-authenticated fleet peer.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'fediverse' && $sub_action === 'relay-admit' && $method === 'POST') {
    // SS-1055: hub->spoke only. Its one caller is the hub (core/fediverse-admin-shared.php, pre-admitting a fleet site), with the
    // key it holds for this site, so the row it matches here is role='hub'. One
    // secret authenticates inbound at both ends; without this a spoke-role caller
    // could add a domain to this relay's allowlist.
    if (($node['role'] ?? '') !== 'hub') ms_err('Only a hub may admit a site to this relay', 403);
    require_once __DIR__ . '/smackcast-relay.php';
    if (!sc_relay_is_hub($settings)) {
        ms_err('This install is not the network relay — nothing to admit to.');
    }
    $fa_domain = strtolower(trim((string)($_POST['domain'] ?? '')));
    if ($fa_domain === '' || !preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/', $fa_domain)) {
        ms_err('domain must be a bare hostname (e.g. blog.example.ca).');
    }
    try {
        $fa_ins = $pdo->prepare("INSERT IGNORE INTO snap_relay_allowlist (domain, note) VALUES (?, 'fleet join')");
        $fa_ins->execute([$fa_domain]);
        ms_ok(['message' => $fa_ins->rowCount() > 0 ? 'Admitted.' : 'Already admitted.']);
    } catch (Throwable $e) {
        ms_err('Relay allowlist unavailable on this install.');
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/heartbeat
// Returns site vitals: version, counts, backup state.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'heartbeat' && $method === 'GET') {
    // Posts vs images, mode-agnostic (see snapsmack_content_counts). A post is
    // each standalone image (post_id NULL — SMACKONEOUT / Flickr imports, where
    // the image IS the post) plus each grouped post once (carousel/panorama).
    // snap_images is canonical; solo images aren't wrapped in snap_posts.
    $cc          = snapsmack_content_counts($pdo);
    $post_count  = $cc['posts'];
    $image_count = $cc['images'];
    $pending     = (int)$pdo->query("SELECT COUNT(*) FROM snap_comments WHERE is_approved = 0")->fetchColumn();

    // Installed skins (slug => version) so the hub only offers this spoke updates
    // for skins it actually has. Best-effort — an empty map just means the hub
    // won't gate (it falls back to offering, and the spoke would refuse an
    // uninstalled skin at reinstall time anyway).
    $installed_skins = [];
    if (!function_exists('skin_registry_local')) {
        @require_once __DIR__ . '/skin-registry.php';
    }
    if (function_exists('skin_registry_local')) {
        $_heartbeat_skins = skin_registry_local();
        // A FEDISTRUCTURE install is an infrastructure appliance, not a skin
        // collection.  Its picker already exposes only service skins (ONYX),
        // so its fleet heartbeat must apply the same boundary.  Otherwise old
        // directories left by an earlier build are advertised to the hub and
        // PUSH ALL SKINS keeps reinstalling skins the site cannot use.
        if (function_exists('snapsmack_skins_for_distribution')) {
            $_heartbeat_skins = snapsmack_skins_for_distribution($_heartbeat_skins);
        }
        foreach ($_heartbeat_skins as $_slug => $_meta) {
            // WITH ITS EPOCH ("1:0.7.47"), so the hub can tell a re-baselined
            // skin from an old one. A bare number made a site already on
            // RATIONAL GEO 0.7.47 indistinguishable from one that should be
            // offered it; skin_fleet_is_behind() reads both forms.
            $installed_skins[$_slug] = function_exists('snap_release_version_with_epoch')
                ? snap_release_version_with_epoch($_meta)
                : ($_meta['version'] ?? '0.0');
        }
    }

    // FEDIVERSE federation stats for the fleet rollup (best-effort).
    $sv_enabled_hb   = ($settings['fediverse_enabled'] ?? '0') === '1' ? 1 : 0;
    $sv_followers_hb = 0;
    $sv_following_hb = 0; $sv_likes_hb = 0; $sv_boosts_hb = 0; $sv_replies_hb = 0;
    if ($sv_enabled_hb) {
        try {
            $sv_followers_hb = (int)$pdo->query(
                "SELECT COUNT(*) FROM snap_ap_followers WHERE is_active = 1"
            )->fetchColumn();
            $sv_following_hb = (int)$pdo->query(
                "SELECT COUNT(*) FROM snap_ap_following WHERE state = 'accepted'"
            )->fetchColumn();
            // Typed engagement — same source the hub's own rollup reads for its
            // local site (snap_ap_notifications.ntype), so a spoke reports the
            // identical numbers the fleet board would compute if it were the hub.
            $_nt = $pdo->query(
                "SELECT ntype, COUNT(*) c FROM snap_ap_notifications GROUP BY ntype"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
            $sv_likes_hb   = (int)($_nt['like']  ?? 0);
            $sv_boosts_hb  = (int)($_nt['boost'] ?? 0);
            $sv_replies_hb = (int)($_nt['reply'] ?? 0) + (int)($_nt['mention'] ?? 0);
        } catch (Exception $e) { /* tables may not exist yet */ }
    }

    // Disk usage — uploads folder
    $upload_dir  = dirname(__DIR__) . '/uploads/';
    $disk_bytes  = 0;
    if (is_dir($upload_dir)) {
        $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($upload_dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iter as $f) { $disk_bytes += $f->getSize(); }
    }

    // CRONOMETER: per-job health for the fleet cron/job board. The client
    // (tools/cronometer) reads this optional 'jobs' block keyed by job name,
    // each { last_run, status }. Keys MUST match the client's JOB_SPECS.
    // ONLY the scheduled crons that EVERY site actually runs belong here —
    // fediverse, rss_fetch, version_check. Backups are NOT a cron (SUYB, a
    // desktop tool, does those), SMACKBACK just rides version-check, and
    // directory-feeds runs on the photoblogs.fyi host only — so none of those
    // are per-site cron jobs and listing them here produced false red/grey rows.
    // Backup freshness is still available above via last_backup_at/last_backup_status
    // for anyone who wants a separate (non-cron) indicator. Every value is a plain
    // snap_settings row written by the matching cron; a missing last_run leaves
    // that job 'unknown' (age-based on the client), never a false green.
    //
    // OPAUDIT 014: `last_run` is written by ANY launcher — the page-hit
    // fallback, RUN NOW, event kicks — so it kept CRONOMETER green on 36 sites
    // with no cron at all. `sched_last_fire` + `sched_state` are written only
    // when the scheduler itself launched the job (cron_job_verdict); a client
    // that sees them must judge on those and treat last_run as colour only.
    require_once __DIR__ . '/cron-register.php';
    $job_state = static function ($job, $last_run, $status) use ($settings) {
        $last_run = ($last_run ?? '') !== '' ? (string)$last_run : null;
        $status   = ($status   ?? '') !== '' ? (string)$status   : ($last_run !== null ? 'ok' : 'unknown');
        [$sched_state, $sched_fire, $sched_age] = cron_job_verdict($settings, $job);
        return ['last_run' => $last_run, 'status' => $status,
                'sched_last_fire' => $sched_fire !== '' ? $sched_fire : null,
                'sched_state'     => $sched_state,
                'sched_age_sec'   => $sched_age];
    };
    $jobs = [
        'fediverse'     => $job_state('fediverse',     $settings['fediverse_cron_last_run']   ?? null, $settings['fediverse_cron_last_status'] ?? null),
        'rss_fetch'     => $job_state('rss_fetch',     $settings['rss_last_run']                ?? null, $settings['rss_last_status']              ?? null),
        'version_check' => $job_state('version_check', $settings['last_update_check']           ?? null, $settings['version_check_last_status']    ?? null),
    ];

    ms_ok([
        'version'            => SNAPSMACK_VERSION_SHORT,
        'update_track'       => $settings['update_track'] ?? 'stable',
        'post_count'         => $post_count,
        'image_count'        => $image_count,
        'pending_comments'   => $pending,
        'last_backup_at'     => $settings['last_backup_at']     ?? null,
        'last_backup_size'   => $settings['last_backup_size']   ?? null,
        'last_backup_dest'   => $settings['last_backup_dest']   ?? null,
        'last_backup_status' => $settings['last_backup_status'] ?? 'unknown',
        'disk_usage_bytes'   => $disk_bytes,
        'site_tagline'       => $settings['site_tagline'] ?? '',
        'maintenance_mode'   => ($settings['maintenance_mode'] ?? '0') === '1' ? 1 : 0,
        'deploy_finalized_at'=> $settings['deploy_finalized_at'] ?? null,
        'smackback_status'   => $settings['smackback_status']   ?? (($settings['smackback_enabled'] ?? '0') === '1' ? 'pending' : 'unknown'),
        'smackback_breach_at'=> ($settings['smackback_breach_at'] ?? '') ?: null,
        'site_mode'          => $settings['site_mode']           ?? 'photoblog',
        'installed_skins'    => $installed_skins,
        'active_skin'        => $settings['active_skin'] ?? '',
        'fediverse_enabled' => $sv_enabled_hb,
        'fedboard_sso_enabled' => (($settings['multisite_allow_sso'] ?? '0') === '1') ? 1 : 0,
        'fediverse_followers' => $sv_followers_hb,
        'fediverse_following' => $sv_following_hb,
        'fediverse_likes'     => $sv_likes_hb,
        'fediverse_boosts'    => $sv_boosts_hb,
        'fediverse_replies'   => $sv_replies_hb,
        'jobs'               => $jobs,
        'timestamp'          => date('c'),
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// SMACK YOUR MOUTH: the moderation routes below read/write snap_comments.is_spam.
// Add it idempotently so a spoke that has not yet run sv_ensure_tables can still
// be moderated. SHOW COLUMNS works on every MySQL (no IF NOT EXISTS dependency).
// If the ALTER cannot run the routes degrade gracefully rather than 500 — a
// working /pending must never regress because a spoke could not upgrade.
// ─────────────────────────────────────────────────────────────────────────────
$has_spam_col = false;
if ($resource === 'comments') {
    try {
        $has_spam_col = (bool)$pdo->query("SHOW COLUMNS FROM snap_comments LIKE 'is_spam'")->fetchColumn();
        if (!$has_spam_col) {
            $pdo->exec("ALTER TABLE snap_comments ADD COLUMN is_spam tinyint(1) NOT NULL DEFAULT 0");
            $has_spam_col = true;
        }
    } catch (Throwable $e) { /* leave $has_spam_col false; routes tolerate its absence */ }
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/comments/pending
// Returns comments awaiting moderation (unapproved and not flagged spam) with
// the image title they're attached to.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'comments' && $sub_action === 'pending' && $method === 'GET') {
    // SECAUDIT: hub→spoke only (its sibling comments/list|get|action|reply all
    // gate this way). Without it a spoke could replay its key to read the hub's
    // un-moderated comments, including commenter email + IP.
    if ($node['role'] !== 'hub') ms_err('Only a hub may read comments on this node', 403);
    $spam_select = $has_spam_col ? 'c.is_spam,' : '';
    $spam_where  = $has_spam_col ? 'AND c.is_spam = 0' : '';
    $rows = $pdo->query("
        SELECT
            c.id,
            c.img_id,
            c.comment_author,
            c.comment_email,
            c.comment_text,
            c.comment_date,
            c.comment_ip,
            c.is_approved,
            {$spam_select}
            i.img_title,
            i.img_slug
        FROM snap_comments c
        LEFT JOIN snap_images i ON i.id = c.img_id
        WHERE c.is_approved = 0 {$spam_where}
        ORDER BY c.comment_date DESC
        LIMIT 100
    ")->fetchAll(PDO::FETCH_ASSOC);

    ms_ok(['comments' => $rows, 'count' => count($rows)]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/comments/list?status=&limit=&since=
// Approved + pending history for resumable sessions. status = all | approved |
// pending; optional numeric `since` cursor returns only rows newer than that id.
// Spam is excluded from 'all' and 'pending'. Purely additive — an old spoke that
// lacks this route makes the client fall back to /pending.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'comments' && $sub_action === 'list' && $method === 'GET') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may read comments on this spoke', 403);
    $status = (string)($_GET['status'] ?? 'all');
    $limit  = max(1, min(200, (int)($_GET['limit'] ?? 100)));
    $since  = (int)($_GET['since'] ?? 0);
    $spam_select = $has_spam_col ? 'c.is_spam,' : '';
    $where = [];
    if ($status === 'pending')      { $where[] = 'c.is_approved = 0'; if ($has_spam_col) $where[] = 'c.is_spam = 0'; }
    elseif ($status === 'approved') { $where[] = 'c.is_approved = 1'; }
    else /* all */                  { if ($has_spam_col) $where[] = 'c.is_spam = 0'; }
    if ($since > 0) $where[] = 'c.id > ' . (int)$since;
    $where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $rows = $pdo->query("
        SELECT
            c.id, c.img_id, c.comment_author, c.comment_email, c.comment_text,
            c.comment_date, c.comment_ip, c.is_approved, {$spam_select}
            i.img_title, i.img_slug
        FROM snap_comments c
        LEFT JOIN snap_images i ON i.id = c.img_id
        {$where_sql}
        ORDER BY c.id DESC
        LIMIT {$limit}
    ")->fetchAll(PDO::FETCH_ASSOC);
    ms_ok(['comments' => $rows, 'count' => count($rows)]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/comments/action
// Approve, delete, or mark-spam a comment by ID.
//   approve → publish it AND clear any spam flag (approve is "not spam"),
//             then federate the now-approved LOCAL comment out to followers.
//   spam    → non-destructive flag + unpublish (reversible via approve).
//   delete  → hard delete (unchanged).
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'comments' && $sub_action === 'action' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may moderate comments on this spoke', 403);
    $comment_id  = (int)($_POST['comment_id'] ?? 0);
    $action_type = $_POST['action'] ?? '';

    if (!$comment_id || !in_array($action_type, ['approve', 'delete', 'spam'], true)) {
        ms_err('comment_id and action (approve|delete|spam) required');
    }

    $cur = $pdo->prepare("SELECT is_approved, ap_source FROM snap_comments WHERE id = ?");
    $cur->execute([$comment_id]);
    $cur = $cur->fetch(PDO::FETCH_ASSOC);
    if (!$cur) {
        ms_err('Comment not found', 404);
    }

    if ($action_type === 'approve') {
        if ($has_spam_col) {
            $pdo->prepare("UPDATE snap_comments SET is_approved = 1, is_spam = 0 WHERE id = ?")->execute([$comment_id]);
        } else {
            $pdo->prepare("UPDATE snap_comments SET is_approved = 1 WHERE id = ?")->execute([$comment_id]);
        }
        // Federate ONLY on a real 0→1 transition of a LOCAL comment, mirroring
        // the CMS approval path — never re-queue an already-approved comment, and
        // never boomerang a fediverse comment. Best-effort: delivery lag must not
        // fail the moderation call.
        if ((int)($cur['is_approved'] ?? 0) !== 1 && ($cur['ap_source'] ?? 'local') !== 'fediverse') {
            try {
                require_once __DIR__ . '/fediverse.php';
                if (function_exists('sv_federate_comment')) sv_federate_comment($pdo, $comment_id, $settings);
            } catch (Throwable $e) { error_log('SMACK YOUR MOUTH approve-federate failed: ' . $e->getMessage()); }
        }
    } elseif ($action_type === 'spam') {
        if (!$has_spam_col) {
            // No is_spam column and the ensure could not add it. The honest,
            // non-destructive fallback is to leave it unapproved rather than
            // silently delete — report so the hub can retry after the upgrade.
            ms_err('Spam flag unavailable on this spoke (schema not upgraded yet)', 409);
        }
        $pdo->prepare("UPDATE snap_comments SET is_spam = 1, is_approved = 0 WHERE id = ?")->execute([$comment_id]);
    } else { // delete
        $pdo->prepare("DELETE FROM snap_comments WHERE id = ?")->execute([$comment_id]);
    }

    ms_ok(['comment_id' => $comment_id, 'action' => $action_type]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/comments/get?comment_id=
// Read a single comment's moderation state — the positive-verification read-back
// SMACK YOUR MOUTH uses to confirm an approve/spam/reply actually landed.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'comments' && $sub_action === 'get' && $method === 'GET') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may read moderation state on this spoke', 403);
    $comment_id = (int)($_GET['comment_id'] ?? 0);
    if (!$comment_id) ms_err('comment_id required');
    $spam_select = $has_spam_col ? 'c.is_spam,' : '';
    $q = $pdo->prepare("
        SELECT
            c.id, c.img_id, c.post_id, c.comment_author, c.comment_email,
            c.comment_text, c.comment_date, c.is_approved, {$spam_select}
            c.ap_source, c.ap_in_reply_to, c.ap_note_id, c.ap_object_id,
            i.img_title, i.img_slug
        FROM snap_comments c
        LEFT JOIN snap_images i ON i.id = c.img_id
        WHERE c.id = ? LIMIT 1
    ");
    $q->execute([$comment_id]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) ms_err('Comment not found', 404);
    if (!$has_spam_col) $row['is_spam'] = null; // report the field even when the column is absent

    // Replies threaded under this comment — the client uses these to positively
    // verify a posted reply. A comment's own Note id is ap_note_id (a local
    // comment, once federated) or ap_object_id (a fediverse comment); replies
    // carry it in ap_in_reply_to. Best-effort: an empty array simply makes the
    // client fall back to trusting the reply_id the reply route returned.
    $self_note = trim((string)($row['ap_note_id'] ?? '')) ?: trim((string)($row['ap_object_id'] ?? ''));
    $row['replies'] = [];
    if ($self_note !== '') {
        $rq = $pdo->prepare("SELECT id, comment_author, comment_text, comment_date, is_approved, ap_source
                             FROM snap_comments WHERE ap_in_reply_to = ? ORDER BY id ASC LIMIT 50");
        $rq->execute([$self_note]);
        $row['replies'] = $rq->fetchAll(PDO::FETCH_ASSOC);
    }
    ms_ok(['comment' => $row]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/comments/reply
// Post a LOCAL admin reply to a comment, threaded under it and (if FEDIVERSE is
// on) federated out. Single-actor rule: the reply is authored by the blog. The
// parent's fediverse Note id is what makes the reply thread on other servers.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'comments' && $sub_action === 'reply' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may reply to comments on this spoke', 403);
    $parent_id = (int)($_POST['comment_id'] ?? 0);
    // Client (moderation_api.py) sends 'reply_text' + optional 'author'; accept
    // 'text' as a fallback so a hand-rolled caller still works.
    $text      = trim((string)($_POST['reply_text'] ?? $_POST['text'] ?? ''));
    if (!$parent_id || $text === '') ms_err('comment_id and reply_text required');

    $ps = $pdo->prepare("SELECT id, img_id, post_id, ap_source, ap_object_id, ap_note_id
                         FROM snap_comments WHERE id = ? LIMIT 1");
    $ps->execute([$parent_id]);
    $parent = $ps->fetch(PDO::FETCH_ASSOC);
    if (!$parent) ms_err('Parent comment not found', 404);

    require_once __DIR__ . '/fediverse.php';
    // Guarantee the AP columns this route writes (ap_source, ap_in_reply_to,
    // post_id, …) exist even on a spoke that has not run this yet. Idempotent.
    if (function_exists('sv_ensure_tables')) { try { sv_ensure_tables($pdo); } catch (Throwable $e) { /* non-fatal */ } }
    $base = function_exists('sv_base') ? sv_base($settings) : BASE_URL;

    // The Note the reply threads under: a fediverse parent is identified by its
    // remote Note id (ap_object_id); a local parent by the Note id we assigned it
    // (ap_note_id), or the deterministic id it WOULD get on federation. Empty
    // falls back to the content's own Note inside sv_note_for_comment().
    $parent_note = trim((string)($parent['ap_object_id'] ?? ''));
    if ($parent_note === '') $parent_note = trim((string)($parent['ap_note_id'] ?? ''));
    if ($parent_note === '' && ($parent['ap_source'] ?? 'local') === 'local') {
        $parent_note = $base . 'ap/note/c/' . (int)$parent['id'];
    }

    // The reply is authored by the blog (single-actor rule). The operator's
    // chosen display name arrives as 'author'; fall back to the site's identity.
    $author = trim((string)($_POST['author'] ?? '')) ?: ($settings['fediverse_display_name'] ?? ($settings['site_name'] ?? 'Editor'));
    $ins = $pdo->prepare(
        "INSERT INTO snap_comments
            (img_id, post_id, comment_author, comment_text, comment_date,
             is_approved, ap_source, ap_in_reply_to)
         VALUES (?, ?, ?, ?, NOW(), 1, 'local', ?)"
    );
    $ins->execute([
        $parent['img_id'] !== null ? (int)$parent['img_id'] : null,
        $parent['post_id'] !== null ? (int)$parent['post_id'] : null,
        substr((string)$author, 0, 100),
        $text,
        $parent_note,
    ]);
    $reply_id = (int)$pdo->lastInsertId();

    // Federate it out — mints + persists the reply's own Note id and threads it
    // under the parent. Best-effort: the local reply stands even if delivery lags.
    $federated = false;
    try {
        if (function_exists('sv_federate_comment')) { sv_federate_comment($pdo, $reply_id, $settings); $federated = true; }
    } catch (Throwable $e) { error_log('SMACK YOUR MOUTH reply-federate failed: ' . $e->getMessage()); }

    // 'reply_id' is what the client reads back (moderation_api.py post_reply).
    ms_ok(['reply_id' => $reply_id, 'comment_id' => $reply_id, 'in_reply_to' => $parent_id, 'federated' => $federated]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/posts/recent
// Recent published posts with their primary image thumbnail.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'posts' && $sub_action === 'recent' && $method === 'GET') {
    // SS-1055: hub->spoke only. Its one caller is the hub (smack-multisite-posts.php), with the
    // key it holds for this site, so the row it matches here is role='hub'. One
    // secret authenticates inbound at both ends; without this a spoke-role caller
    // could read this site's recent posts through the fleet API.
    if (($node['role'] ?? '') !== 'hub') ms_err('Only a hub may read recent posts on this node', 403);
    $limit = min((int)($_GET['limit'] ?? 20), 100);

    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.title,
            p.slug,
            p.description,
            p.post_type,
            p.created_at,
            i.img_file,
            i.img_thumb_aspect,
            i.img_thumb_square,
            i.img_width,
            i.img_height
        FROM snap_posts p
        LEFT JOIN snap_images i ON i.post_id = p.id
        WHERE p.status = 'published'
        ORDER BY CASE WHEN p.sort_order > 0 THEN 1 ELSE 0 END ASC,
                 p.sort_order ASC, p.id DESC
        LIMIT ?
    ");
    $stmt->execute([$limit]);
    $posts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Prepend BASE_URL to image paths
    foreach ($posts as &$post) {
        if ($post['img_thumb_aspect']) {
            $post['thumb_url'] = BASE_URL . ltrim($post['img_thumb_aspect'], '/');
        } elseif ($post['img_file']) {
            $post['thumb_url'] = BASE_URL . ltrim($post['img_file'], '/');
        } else {
            $post['thumb_url'] = null;
        }
        $post['post_url'] = BASE_URL . ltrim($post['slug'], '/');
        unset($post['img_file'], $post['img_thumb_aspect'], $post['img_thumb_square']);
    }
    unset($post);

    ms_ok(['posts' => $posts, 'count' => count($posts)]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/stats/daily
// Pre-aggregated daily stats from snap_stats_daily.
// Optional &enriched=1 adds: top_images[], bot_total, top_day, period_totals.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'stats' && $sub_action === 'daily' && $method === 'GET') {
    // SS-1055: hub->spoke only. Its one caller is the hub (smack-multisite-stats.php and the monthly activity summary), with the
    // key it holds for this site, so the row it matches here is role='hub'. One
    // secret authenticates inbound at both ends; without this a spoke-role caller
    // could read this site's visitor statistics.
    if (($node['role'] ?? '') !== 'hub') ms_err('Only a hub may read statistics on this node', 403);
    $days     = (int)($_GET['days'] ?? 30);
    $all_time = ($days === 0);
    $enriched = !empty($_GET['enriched']);

    if ($all_time) {
        $stmt = $pdo->query("
            SELECT stat_date, total_views, unique_visitors, bot_views, top_referrer
            FROM snap_stats_daily
            ORDER BY stat_date DESC
        ");
    } else {
        $days = max(1, min($days, 3650));   // clamp 1–3650 days (~10 years)
        $stmt = $pdo->prepare("
            SELECT stat_date, total_views, unique_visitors, bot_views, top_referrer
            FROM snap_stats_daily
            WHERE stat_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
            ORDER BY stat_date DESC
        ");
        $stmt->execute([$days]);
    }
    $stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // TODAY is never in snap_stats_daily — the rollup only processes COMPLETED
    // days (see snapsmack_rollup_daily, defaults to yesterday). Without this, the
    // fleet stats / "pull current" always read exactly a day behind. Prepend
    // today's LIVE partial from raw snap_stats so the numbers are current-through-now.
    try {
        $today = date('Y-m-d');
        $has_today = false;
        foreach ($stats as $r) { if (($r['stat_date'] ?? '') === $today) { $has_today = true; break; } }
        if (!$has_today) {
            $tv = (int)$pdo->query("SELECT COUNT(*) FROM snap_stats WHERE hit_at >= CURDATE() AND hit_at < CURDATE() + INTERVAL 1 DAY AND is_bot=0")->fetchColumn();
            $tu = (int)$pdo->query("SELECT COUNT(DISTINCT ip_hash) FROM snap_stats WHERE hit_at >= CURDATE() AND hit_at < CURDATE() + INTERVAL 1 DAY AND is_bot=0")->fetchColumn();
            $tb = (int)$pdo->query("SELECT COUNT(*) FROM snap_stats WHERE hit_at >= CURDATE() AND hit_at < CURDATE() + INTERVAL 1 DAY AND is_bot=1")->fetchColumn();
            if ($tv || $tu || $tb) {
                array_unshift($stats, [
                    'stat_date'       => $today,
                    'total_views'     => $tv,
                    'unique_visitors' => $tu,
                    'bot_views'       => $tb,
                    'top_referrer'    => null,
                    'partial'         => true,   // today is in-progress, not a finished rollup
                ]);
            }
        }
    } catch (\Throwable $e) { /* stats are best-effort; never 500 the endpoint over a partial */ }

    $payload = ['stats' => $stats, 'period_days' => $days];

    // ── ENRICHED MODE ────────────────────────────────────────────────────────
    if ($enriched) {
        // Period totals + top_day from snap_stats_daily
        $bot_total   = 0;
        $top_day     = ['date' => null, 'views' => 0];
        $period_views  = 0;
        $period_unique = 0;
        foreach ($stats as $row) {
            $period_views  += (int)$row['total_views'];
            $period_unique += (int)$row['unique_visitors'];
            $bot_total     += (int)($row['bot_views'] ?? 0);
            if ((int)$row['total_views'] > $top_day['views']) {
                $top_day = ['date' => $row['stat_date'], 'views' => (int)$row['total_views']];
            }
        }

        // Top images from raw snap_stats — human traffic only, joined to snap_images
        $top_images = [];
        try {
            if ($all_time) {
                $img_stmt = $pdo->query("
                    SELECT s.image_id,
                           i.img_title, i.img_slug, i.img_file,
                           i.img_thumb_aspect, i.img_thumb_square,
                           COUNT(*) AS view_count
                    FROM snap_stats s
                    JOIN snap_images i ON i.id = s.image_id
                    WHERE s.is_bot = 0 AND s.image_id IS NOT NULL
                    GROUP BY s.image_id
                    ORDER BY view_count DESC
                    LIMIT 30
                ");
            } else {
                $img_stmt = $pdo->prepare("
                    SELECT s.image_id,
                           i.img_title, i.img_slug, i.img_file,
                           i.img_thumb_aspect, i.img_thumb_square,
                           COUNT(*) AS view_count
                    FROM snap_stats s
                    JOIN snap_images i ON i.id = s.image_id
                    WHERE s.is_bot = 0
                      AND s.image_id IS NOT NULL
                      AND s.hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY)
                    GROUP BY s.image_id
                    ORDER BY view_count DESC
                    LIMIT 30
                ");
                $img_stmt->execute([$days]);
            }
            $img_rows = $img_stmt->fetchAll(PDO::FETCH_ASSOC);
            $base = rtrim(BASE_URL, '/');
            require_once __DIR__ . '/bucket.php';
            // SS-1996: without these links the list still has its photographs and counts.
            $page_urls = [];
            try {
                $page_urls = snap_image_public_urls($pdo, (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'site_mode'")->fetchColumn(),
                    $base, array_column($img_rows, 'img_slug', 'image_id'));
            } catch (Throwable $e) {
                error_log('SnapSmack fleet stats: photo links unavailable: ' . $e->getMessage());
            }
            foreach ($img_rows as $img) {
                // Prefer aspect-ratio thumb, fallback to square, fallback to constructed path
                if (!empty($img['img_thumb_aspect'])) {
                    $thumb = $base . '/' . ltrim($img['img_thumb_aspect'], '/');
                } elseif (!empty($img['img_thumb_square'])) {
                    $thumb = $base . '/' . ltrim($img['img_thumb_square'], '/');
                } else {
                    $file = ltrim($img['img_file'], '/');
                    $thumb = $base . '/' . dirname($file) . '/thumbs/t_' . basename($file);
                }
                $top_images[] = [
                    'id'        => (int)$img['image_id'],
                    'title'     => $img['img_title'],
                    'slug'      => $img['img_slug'],
                    'thumb_url' => $thumb,
                    'page_url'  => $page_urls[(int)$img['image_id']] ?? '',
                    'views'     => (int)$img['view_count'],
                ];
            }
        } catch (\Exception $e) {
            // snap_stats may not have data yet; return empty array
        }

        $payload['top_images']    = $top_images;
        $payload['bot_total']     = $bot_total;
        $payload['top_day']       = $top_day;
        $payload['period_totals'] = [
            'views'  => $period_views,
            'unique' => $period_unique,
            'bot'    => $bot_total,
        ];
        $payload['site_url'] = rtrim(BASE_URL, '/');

        // ── BROWSERS ─────────────────────────────────────────────────────────
        try {
            if ($all_time) {
                $b_stmt = $pdo->query("SELECT browser, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND browser IS NOT NULL AND browser != '' GROUP BY browser ORDER BY hits DESC LIMIT 15");
            } else {
                $b_stmt = $pdo->prepare("SELECT browser, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND browser IS NOT NULL AND browser != '' AND hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY browser ORDER BY hits DESC LIMIT 15");
                $b_stmt->execute([$days]);
            }
            $payload['browsers'] = $b_stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) { $payload['browsers'] = []; }

        // ── OS ───────────────────────────────────────────────────────────────
        try {
            if ($all_time) {
                $os_stmt = $pdo->query("SELECT os, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND os IS NOT NULL AND os != '' GROUP BY os ORDER BY hits DESC LIMIT 15");
            } else {
                $os_stmt = $pdo->prepare("SELECT os, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND os IS NOT NULL AND os != '' AND hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY os ORDER BY hits DESC LIMIT 15");
                $os_stmt->execute([$days]);
            }
            $payload['os'] = $os_stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) { $payload['os'] = []; }

        // ── CATEGORIES ───────────────────────────────────────────────────────
        try {
            if ($all_time) {
                $cat_stmt = $pdo->query("SELECT c.cat_name, COUNT(*) AS views FROM snap_stats s JOIN snap_image_cat_map m ON s.image_id = m.image_id JOIN snap_categories c ON m.cat_id = c.id WHERE s.is_bot = 0 AND s.image_id IS NOT NULL GROUP BY c.id, c.cat_name ORDER BY views DESC LIMIT 15");
            } else {
                $cat_stmt = $pdo->prepare("SELECT c.cat_name, COUNT(*) AS views FROM snap_stats s JOIN snap_image_cat_map m ON s.image_id = m.image_id JOIN snap_categories c ON m.cat_id = c.id WHERE s.is_bot = 0 AND s.image_id IS NOT NULL AND s.hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY c.id, c.cat_name ORDER BY views DESC LIMIT 15");
                $cat_stmt->execute([$days]);
            }
            $payload['categories'] = $cat_stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) { $payload['categories'] = []; }

        // ── SEARCH TERMS ─────────────────────────────────────────────────────
        try {
            if ($all_time) {
                $st_stmt = $pdo->query("SELECT search_term, COUNT(*) AS uses FROM snap_stats WHERE is_bot = 0 AND search_term IS NOT NULL AND search_term != '' GROUP BY search_term ORDER BY uses DESC LIMIT 20");
            } else {
                $st_stmt = $pdo->prepare("SELECT search_term, COUNT(*) AS uses FROM snap_stats WHERE is_bot = 0 AND search_term IS NOT NULL AND search_term != '' AND hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY search_term ORDER BY uses DESC LIMIT 20");
                $st_stmt->execute([$days]);
            }
            $payload['search_terms'] = $st_stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) { $payload['search_terms'] = []; }

        // ── PEAK HOURS (dow 1=Sun..7=Sat, hour 0-23) ─────────────────────────
        try {
            if ($all_time) {
                $ph_stmt = $pdo->query("SELECT DAYOFWEEK(hit_at) AS dow, HOUR(hit_at) AS hour, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 GROUP BY DAYOFWEEK(hit_at), HOUR(hit_at)");
            } else {
                $ph_stmt = $pdo->prepare("SELECT DAYOFWEEK(hit_at) AS dow, HOUR(hit_at) AS hour, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY DAYOFWEEK(hit_at), HOUR(hit_at)");
                $ph_stmt->execute([$days]);
            }
            $payload['peak_hours'] = $ph_stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) { $payload['peak_hours'] = []; }

        // ── COUNTRIES ────────────────────────────────────────────────────────
        try {
            if ($all_time) {
                $co_stmt = $pdo->query("SELECT country, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND country IS NOT NULL AND country != '' GROUP BY country ORDER BY hits DESC LIMIT 20");
            } else {
                $co_stmt = $pdo->prepare("SELECT country, COUNT(*) AS hits FROM snap_stats WHERE is_bot = 0 AND country IS NOT NULL AND country != '' AND hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY) GROUP BY country ORDER BY hits DESC LIMIT 20");
                $co_stmt->execute([$days]);
            }
            $payload['countries'] = $co_stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $e) { $payload['countries'] = []; }

        // Engaged Scroll Time on GRAM landing / SMACKONEOUT archive (avg ms).
        // dwell_ms may not exist on older installs — fail soft to 0.
        try {
            if ($all_time) {
                $sc_stmt = $pdo->query("SELECT AVG(dwell_ms) AS a, COUNT(*) AS n FROM snap_stats WHERE is_bot = 0 AND dwell_ms >= 10000 AND page_type IN ('landing','archive')");
            } else {
                $sc_stmt = $pdo->prepare("SELECT AVG(dwell_ms) AS a, COUNT(*) AS n FROM snap_stats WHERE is_bot = 0 AND dwell_ms >= 10000 AND page_type IN ('landing','archive') AND hit_at >= DATE_SUB(NOW(), INTERVAL ? DAY)");
                $sc_stmt->execute([$days]);
            }
            $sc = $sc_stmt->fetch(PDO::FETCH_ASSOC);
            $payload['scroll_time_avg_ms'] = ($sc && (int)$sc['n'] > 0) ? (int)round((float)$sc['a']) : 0;
            $payload['scroll_time_n']      = $sc ? (int)$sc['n'] : 0;
        } catch (\Exception $e) { $payload['scroll_time_avg_ms'] = 0; $payload['scroll_time_n'] = 0; }

        // Live content inventory so the hub rollup + per-blog breakdown are fresh
        // on every stats load, independent of the last heartbeat sweep.
        $cc = snapsmack_content_counts($pdo);
        $payload['post_count']  = $cc['posts'];
        $payload['image_count'] = $cc['images'];

        // On-site heart rows are a separate signal from ActivityPub likes.
        // Count the rows that exist now; snap_likes has created_at, but this
        // headline fleet tile is inventory, not a traffic-period measure.
        try {
            $payload['site_likes'] = (int)$pdo->query(
                "SELECT COUNT(*) FROM snap_likes"
            )->fetchColumn();
        } catch (\Throwable $e) {
            // Older installs may not have the community table yet. Keep the
            // enriched stats endpoint available while they update.
            $payload['site_likes'] = 0;
        }

        // Optional exact content window for the hub's completed-month email.
        // Keep the general stats endpoint backward compatible: these fields
        // appear only when both strict ISO dates are supplied.
        $period_start = (string)($_GET['period_start'] ?? '');
        $period_end   = (string)($_GET['period_end'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $period_start)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $period_end)
            && $period_start < $period_end) {
            try {
                $pq = $pdo->prepare("SELECT COUNT(*) FROM snap_posts WHERE status='published' AND created_at >= ? AND created_at < ?");
                $pq->execute([$period_start, $period_end]);
                $payload['period_post_count'] = (int)$pq->fetchColumn();
                $iq = $pdo->prepare("SELECT COUNT(*) FROM snap_images WHERE img_status='published' AND img_date >= ? AND img_date < ?");
                $iq->execute([$period_start, $period_end]);
                $payload['period_image_count'] = (int)$iq->fetchColumn();
            } catch (Throwable $e) {
                $payload['period_post_count'] = 0;
                $payload['period_image_count'] = 0;
            }
        }
    }

    ms_ok($payload);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/updates/status
// Current version. Hub uses this to flag stale spokes.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'updates' && $sub_action === 'status' && $method === 'GET') {
    ms_ok([
        'version'          => SNAPSMACK_VERSION,
        'version_short'    => SNAPSMACK_VERSION_SHORT,
        'version_codename' => SNAPSMACK_VERSION_CODENAME,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/backup/status
// Current backup health from snap_settings.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'backup' && $sub_action === 'status' && $method === 'GET') {
    ms_ok([
        'last_backup_at'     => $settings['last_backup_at']     ?? null,
        'last_backup_size'   => $settings['last_backup_size']   ?? null,
        'last_backup_dest'   => $settings['last_backup_dest']   ?? null,
        'last_backup_status' => $settings['last_backup_status'] ?? 'unknown',
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/backup/log
// Last 10 backup events from snap_backup_log (if table exists).
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'backup' && $sub_action === 'log' && $method === 'GET') {
    try {
        $log = $pdo->query("
            SELECT created_at, status, size_bytes, destination, notes
            FROM snap_backup_log
            ORDER BY created_at DESC
            LIMIT 10
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {
        $log = [];   // table doesn't exist yet
    }
    ms_ok(['log' => $log]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/backup/config
// Returns this site's cloud provider, folder target, and site metadata so that
// SUYB can auto-populate profile fields without manual entry. Never exposes
// secrets (client_secret, refresh_token) — only the provider type and folder.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'backup' && $sub_action === 'config' && $method === 'GET') {
    $cloud_provider = 'none';
    if (!empty($settings['google_client_id']) && !empty($settings['google_refresh_token'])) {
        $cloud_provider = 'google_drive';
    } elseif (!empty($settings['onedrive_client_id']) && !empty($settings['onedrive_refresh_token'])) {
        $cloud_provider = 'onedrive';
    }

    ms_ok([
        'site_url'       => BASE_URL,
        'site_name'      => $settings['site_name'] ?? 'SNAPSMACK',
        'cloud_provider' => $cloud_provider,
        'cloud_folder_id'=> $settings['google_drive_folder_id'] ?? $settings['onedrive_folder_id'] ?? '',
        'version'        => SNAPSMACK_VERSION,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/backup/export
// Serves a SQL dump (schema or full) so SUYB on the hub can pull database
// exports from spokes without needing direct DB credentials.
//   ?dump=schema  — DDL only
//   ?dump=full    — schema + data (default)
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'backup' && $sub_action === 'export' && $method === 'GET') {
    // CONSENT GATE: pulling a full DB dump is powerful. Off unless this site's
    // owner explicitly enabled it (Multisite settings → hub permissions).
    if (($settings['multisite_allow_backup'] ?? '0') !== '1')
        ms_err('Backup pull is disabled on this site (enable it in Multisite settings).', 403);

    require_once __DIR__ . '/export-engine.php';

    $dump_type = $_GET['dump'] ?? 'full';
    if (!in_array($dump_type, ['schema', 'full'], true)) {
        ms_err('dump must be "schema" or "full"');
    }

    $exporter = new SnapSmackExport($pdo, dirname(__DIR__));
    $sql = $exporter->generateSqlDump($dump_type);

    $siteName = $settings['site_name'] ?? 'snapsmack';
    $siteSlug = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim($siteName));
    $siteSlug = trim($siteSlug, '_') ?: 'snapsmack';
    $timestamp = date('Y-m-d_H-i');

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . "{$siteSlug}_{$dump_type}_{$timestamp}.sql" . '"');
    header('Content-Length: ' . strlen($sql));
    echo $sql;
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/backup/report
// Lets SUYB record a completed hub-side backup pull onto this spoke's own
// snap_settings (the sanctioned "flip the backup-done bit"). Writes ONLY the
// last_backup_* keys — the scoped api_key_backup reaches nothing else. Mirrors
// the single-site suyb-complete.php contract. (0.7.261)
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'backup' && $sub_action === 'report' && $method === 'POST') {
    // SS-1055: hub->spoke only. The report is written by SUYB on the hub side; the
    // scoped backup key sits on this spoke's hub row, so a legitimate caller is
    // always role='hub'. The scope guard above already pins it to backup/*.
    if ($node['role'] !== 'hub') ms_err('Only a hub may report a backup on this node', 403);
    $b_status = in_array(($_POST['status'] ?? ''), ['ok', 'failed'], true) ? $_POST['status'] : 'ok';
    $b_size   = isset($_POST['size'])  ? (string)(int)$_POST['size'] : '';
    $b_dest   = substr(trim((string)($_POST['dest'] ?? '')), 0, 100);

    $set = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");
    $set->execute(['last_backup_at',     date('Y-m-d H:i:s')]);
    $set->execute(['last_backup_status', $b_status]);
    if ($b_size !== '') { $set->execute(['last_backup_size', $b_size]); }
    if ($b_dest !== '') { $set->execute(['last_backup_dest', $b_dest]); }

    ms_ok(['recorded' => true, 'last_backup_status' => $b_status]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/posts/create
// Cross-post: create a new image record from a hub-originated post.
// The hub sends metadata + a publicly accessible URL for the image file.
// This spoke fetches the image, saves it locally, and creates the record.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'posts' && $sub_action === 'create' && $method === 'POST') {
    // SECAUDIT: hub→spoke only, else a spoke could inject posts + files on the hub.
    if ($node['role'] !== 'hub') ms_err('Only a hub may create posts on this node', 403);
    $title      = trim($_POST['title']      ?? '');
    $img_url    = trim($_POST['img_url']    ?? '');
    $img_ext    = strtolower(trim($_POST['img_ext'] ?? 'jpg'));
    $img_status = in_array($_POST['img_status'] ?? '', ['published', 'draft']) ? $_POST['img_status'] : 'draft';
    $description = trim($_POST['description'] ?? '');
    $img_date   = trim($_POST['img_date']   ?? date('Y-m-d'));
    $film_val   = trim($_POST['film']       ?? '');

    if (!$title) ms_err('title is required');
    if (!$img_url || !filter_var($img_url, FILTER_VALIDATE_URL)) ms_err('valid img_url is required');
    if (!ms_is_safe_remote_url($img_url)) ms_err('img_url must be a public host — private/loopback addresses are not permitted', 403);

    // SECAUDIT: pin the vetted IP and refuse redirects. Without this a public
    // img_url could 302-redirect (or DNS-rebind after the check above) onto an
    // internal address, turning this fetch into an SSRF pivot into the LAN /
    // cloud-metadata. This matches the pin-the-IP discipline the engine uses
    // for every other outbound fetch.
    $img_parts = parse_url($img_url) ?: [];
    $img_host  = (string)($img_parts['host'] ?? '');
    $img_port  = (int)($img_parts['port'] ?? (strtolower((string)($img_parts['scheme'] ?? 'http')) === 'https' ? 443 : 80));
    $img_ip    = filter_var($img_host, FILTER_VALIDATE_IP) ? $img_host : (string)@gethostbyname($img_host);
    if (!snap_ip_is_public($img_ip)) { // SS-2205: shared range check
        ms_err('img_url must resolve to a public address', 403);
    }

    $allowed_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
    if (!in_array($img_ext, $allowed_exts)) ms_err('unsupported image format');

    // Fetch the image from the hub
    $fetch_ch = curl_init();
    curl_setopt_array($fetch_ch, [
        CURLOPT_URL            => $img_url,
        CURLOPT_RESOLVE        => ["{$img_host}:{$img_port}:{$img_ip}"],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $img_binary = curl_exec($fetch_ch);
    $fetch_code = curl_getinfo($fetch_ch, CURLINFO_HTTP_CODE);

    if (!$img_binary || $fetch_code !== 200) {
        ms_err('Could not fetch image from hub: HTTP ' . $fetch_code);
    }

    // Validate the fetched bytes are actually an image before saving.
    // SS-1805 / SS-1151: the shared admission check (content type, header
    // size, 16 MP), and the stored extension comes from the content, not
    // from the img_ext the caller posted.
    require_once __DIR__ . '/image-admit.php';
    $img_admit = snapsmack_image_admit_bytes((string)$img_binary);
    if (empty($img_admit['ok'])) {
        ms_err('Fetched content refused: ' . $img_admit['error']);
    }
    $img_ext = $img_admit['ext'];

    // Save the image
    $rel_dir  = 'img_uploads/' . date('Y') . '/' . date('m');
    $full_dir = __DIR__ . '/../' . $rel_dir;
    if (!is_dir($full_dir)) {
        @mkdir($full_dir, 0755, true);
    }

    $slug     = strtolower(preg_replace('/[^A-Za-z0-9-]+/', '-', $title)) . '-' . time();
    $filename = $slug . '.' . $img_ext;
    $db_path  = $rel_dir . '/' . $filename;
    $filepath = $full_dir . '/' . $filename;

    if (file_put_contents($filepath, $img_binary) === false) {
        ms_err('Could not save image to disk');
    }

    // Get image dimensions
    $img_w = $img_h = 0;
    $size = @getimagesize($filepath);
    if ($size) { $img_w = $size[0]; $img_h = $size[1]; }

    // Build EXIF from JPEG if possible
    $img_exif = null;
    if (in_array($img_ext, ['jpg', 'jpeg'])) {
        $exif_raw = @exif_read_data($filepath);
        if ($exif_raw) {
            $img_exif = json_encode([
                'camera'   => $exif_raw['Model']                       ?? '',
                'iso'      => $exif_raw['ISOSpeedRatings']             ?? '',
                'aperture' => $exif_raw['COMPUTED']['ApertureFNumber'] ?? '',
                'shutter'  => $exif_raw['ExposureTime']                ?? '',
                'focal'    => $exif_raw['FocalLength']                 ?? '',
            ]);
        }
    }

    // Create the image record
    try {
        // Photo + its post in one transaction (post model: a photo posted from
        // the hub is a post at birth, like one posted on the spoke itself).
        require_once __DIR__ . '/post-model.php';
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            INSERT INTO snap_images (
                img_title, img_slug, img_file, img_description,
                img_film, img_exif, img_status, img_date,
                img_width, img_height, allow_comments, allow_download
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 0)
        ");
        $stmt->execute([
            $title, $slug, $db_path, $description,
            $film_val, $img_exif, $img_status, $img_date,
            $img_w, $img_h,
        ]);
        $new_id = $pdo->lastInsertId();
        snap_postmodel_wrap_image($pdo, (int)$new_id);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        @unlink($filepath);  // Clean up saved image on DB failure
        ms_err('Database error: ' . $e->getMessage());
    }

    ms_ok([
        'img_id'     => (int)$new_id,
        'slug'       => $slug,
        'img_status' => $img_status,
        'post_url'   => BASE_URL . $slug,
    ]);
}

// NOTE: the multisite/auth/sso-token handler lives further down (search
// "sso-token") and is role-gated to the hub. An earlier DUPLICATE handler that
// sat here had NO role gate and, executing first, shadowed the gated one —
// removed 2026-06-15 so the role-gated version is the only one that runs.

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: GET multisite/blogroll/list
// Returns all active blogroll entries with their category names.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'blogroll' && $sub_action === 'list' && $method === 'GET') {
    // SS-1055: hub->spoke only. Its one caller is the hub (smack-multisite-blogroll.php), with the
    // key it holds for this site, so the row it matches here is role='hub'. One
    // secret authenticates inbound at both ends; without this a spoke-role caller
    // could read this site's blogroll through the fleet API.
    if (($node['role'] ?? '') !== 'hub') ms_err('Only a hub may read the blogroll on this node', 403);
    try {
        $rows = $pdo->query("
            SELECT b.id, b.peer_name, b.peer_url, b.peer_rss, b.peer_desc,
                   c.cat_name AS category
            FROM snap_blogroll b
            LEFT JOIN snap_blogroll_cats c ON b.cat_id = c.id
            ORDER BY c.cat_name ASC, b.peer_name ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Exception $e) {
        $rows = [];
    }
    ms_ok(['entries' => $rows, 'count' => count($rows)]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/blogroll/sync
// Hub pushes its blogroll to this spoke. Entries are tagged with
// the hub's site_url as their source and managed as a group: any prior
// hub-synced entries are removed before the new set is inserted.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'blogroll' && $sub_action === 'sync' && $method === 'POST') {
    // SECAUDIT: hub→spoke only, else a spoke could wipe and rewrite the hub's blogroll.
    if ($node['role'] !== 'hub') ms_err('Only a hub may sync the blogroll on this node', 403);
    $hub_url_raw = trim($_POST['hub_url']   ?? '');
    // Normalize to hostname-only form so storage and comparison always agree.
    // Migration 052 stamps source_hub_url the same way (substring after 'Hub: ').
    $hub_url     = preg_replace('~^https?://~i', '', rtrim($hub_url_raw, '/'));
    $entries_raw = trim($_POST['entries']   ?? '');

    if (!$hub_url_raw || !$hub_url) ms_err('hub_url required');

    $entries = json_decode($entries_raw, true);
    if (!is_array($entries)) ms_err('entries must be a JSON array');

    // Remove every entry previously synced from this hub. We track origin via
    // snap_blogroll.source_hub_url (added in migration 052) so re-syncs only
    // affect hub-pushed rows — the spoke's own locally-added peers stay put.
    // Graceful fallback: if migration 052 hasn't run, wipe all and re-import.
    $has_source_col = false;
    try {
        $pdo->prepare("DELETE FROM snap_blogroll WHERE source_hub_url = ?")
            ->execute([$hub_url]);
        $has_source_col = true;
    } catch (PDOException $e) {
        $pdo->exec("DELETE FROM snap_blogroll");
    }

    // Lookup existing categories on the spoke once, keyed by lowercase name,
    // so we can match the hub's category structure case-insensitively.
    $cats_existing = [];
    foreach ($pdo->query("SELECT id, cat_name FROM snap_blogroll_cats")->fetchAll(PDO::FETCH_ASSOC) as $_c) {
        $cats_existing[strtolower($_c['cat_name'])] = (int)$_c['id'];
    }
    $cat_create = $pdo->prepare("INSERT INTO snap_blogroll_cats (cat_name) VALUES (?)");

    // Resolve a category name to a cat_id, creating a new category on the
    // spoke when needed. Empty/missing category -> 0 (uncategorized).
    $resolve_cat = function (string $cat_name) use ($pdo, &$cats_existing, $cat_create): int {
        $cat_name = trim($cat_name);
        if ($cat_name === '') return 0;
        $key = strtolower($cat_name);
        if (isset($cats_existing[$key])) return $cats_existing[$key];
        $cat_create->execute([$cat_name]);
        $new_id = (int)$pdo->lastInsertId();
        $cats_existing[$key] = $new_id;
        return $new_id;
    };

    // Insert fresh entries — each carries its own category from the hub.
    $inserted = 0;
    if ($has_source_col) {
        $insert = $pdo->prepare("
            INSERT INTO snap_blogroll (peer_name, peer_url, peer_rss, peer_desc, cat_id, source_hub_url)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
    } else {
        $insert = $pdo->prepare("
            INSERT INTO snap_blogroll (peer_name, peer_url, peer_rss, peer_desc, cat_id)
            VALUES (?, ?, ?, ?, ?)
        ");
    }
    // WHICH CATEGORY IS THE OWNER'S OWN SITES. The hub knows; a spoke cannot
    // work it out. These arrive as ordinary rows in an ordinary category, and
    // source_hub_url marks EVERY hub-synced category, not just this one, so
    // after the sync the only thing distinguishing "My Blogs" from "Antiques"
    // is the text of the name -- and the name is configurable on the hub.
    //
    // So the hub now sends is_own on the entries it synthesises from the mesh,
    // and the spoke records their category name under the same settings key
    // the hub uses for it. A page can then ask "is this the owner's group?"
    // without any skin matching on a literal string.
    //
    // Backward compatible both ways: an older hub sends no is_own and the
    // spoke simply learns nothing new, keeping whatever it had.
    $own_cat_seen = '';
    foreach ($entries as $e) {
        $url = trim($e['peer_url'] ?? '');
        if (!$url || !filter_var($url, FILTER_VALIDATE_URL)) continue;
        if (!empty($e['is_own']) && trim((string)($e['category'] ?? '')) !== '') {
            $own_cat_seen = trim((string)$e['category']);
        }
        $entry_cat_id = $resolve_cat((string)($e['category'] ?? ''));
        $row = [
            substr(trim($e['peer_name'] ?? ''), 0, 255) ?: parse_url($url, PHP_URL_HOST),
            $url,
            substr(trim($e['peer_rss'] ?? ''), 0, 500),
            substr(trim($e['peer_desc'] ?? ''), 0, 500),
            $entry_cat_id,
        ];
        if ($has_source_col) $row[] = $hub_url;
        $insert->execute($row);
        $inserted++;
    }

    if ($own_cat_seen !== '') {
        $pdo->prepare(
            "INSERT INTO snap_settings (setting_key, setting_val)
             VALUES ('blogroll_my_blogs_cat', ?)
             ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
        )->execute([substr($own_cat_seen, 0, 100)]);
    }

    ms_ok(['inserted' => $inserted, 'hub_url' => $hub_url, 'own_category' => $own_cat_seen]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/disconnect
// Hub is revoking its own access. Wipe the node record.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'disconnect' && $method === 'POST') {
    // SS-1055: hub->spoke only. Only the hub may revoke its own access and wipe this
    // node row; a spoke-role caller must not delete the relationship from here. A
    // spoke that wants to leave uses the local disconnect_hub path, not this route.
    if ($node['role'] !== 'hub') ms_err('Only a hub may disconnect this node', 403);
    $pdo->prepare("DELETE FROM snap_multisite_nodes WHERE id = ?")->execute([$node_id]);

    require_once __DIR__ . '/enrollment-grant.php';
    snap_enrollment_audit($pdo, 'revoked', [
        'reason'       => 'hub_disconnect_api',
        'spoke_origin' => defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '',
        'hub_origin'   => rtrim((string)($node['site_url'] ?? ''), '/'),
        'remote_addr'  => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
    ]);

    // Clear all hub_controls_* flags — the spoke is now standalone and its settings
    // sections must no longer be locked. Idempotent: sets to '0' whether or not the
    // hub ever pushed a value.
    $clear_ctrl = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, '0')
         ON DUPLICATE KEY UPDATE setting_val = '0'"
    );
    foreach ([
        'hub_controls_timezone', 'hub_controls_imagesize', 'hub_controls_akismet', 'hub_controls_ai', 'hub_controls_aicrawl',
        'hub_controls_smackback', 'hub_controls_comments', 'hub_controls_email', 'hub_controls_footer',
        'hub_controls_netalert',
    ] as $_ctrl_key) {
        $clear_ctrl->execute([$_ctrl_key]);
    }

    ms_ok(['message' => 'Disconnected']);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/ban-sync
// Called BY the hub ON this spoke. Part of SnapSmack Shield Tier 1.
//
// Request body (JSON):
//   consolidated_bans — array of { ban_type, ban_value, reason } from the hub's
//                        shared registry; spoke merges these into snap_ban_list.
//
// Response:
//   new_bans — array of bans created on this spoke since ban_hub_last_sync_at.
//   merged   — count of bans merged from hub into local snap_ban_list.
//
// Idempotent: INSERT IGNORE + banned_at cursor mean repeated calls are safe.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'ban-sync' && $method === 'POST') {

    // Only the hub may initiate a ban sync
    if ($node['role'] !== 'hub') ms_err('Only a hub can initiate ban-sync', 403);

    // Respect the opt-in toggle; return empty (not error) if disabled so the
    // hub doesn't mark the spoke as broken
    if (empty($settings['hub_spoke_ban_sync'])) {
        ms_ok(['new_bans' => [], 'merged' => 0, 'status' => 'disabled']);
    }

    $body         = json_decode(file_get_contents('php://input'), true) ?: [];
    $consolidated = $body['consolidated_bans'] ?? [];
    $valid_types  = ['fingerprint', 'ip', 'email_hash'];

    // ── Merge hub's consolidated bans into local snap_ban_list ───────────────
    // Hub-sourced bans get a 'hub-sync:' reason prefix so the spoke never
    // echoes them back as its own "new" bans on the next sync cycle.

    $merged      = 0;
    $bans_to_store = [];
    $insert_stmt = $pdo->prepare("
        INSERT IGNORE INTO `snap_ban_list` (ban_type, ban_value, reason)
        VALUES (?, ?, ?)
    ");

    foreach ($consolidated as $ban) {
        $type        = $ban['ban_type']  ?? '';
        $value       = $ban['ban_value'] ?? '';
        $raw_reason  = $ban['reason']    ?? '';
        if (!in_array($type, $valid_types, true)) continue;
        // Value must be a SHA-256 hex string — 64 lowercase hex chars
        if (!preg_match('/^[0-9a-f]{64}$/i', $value)) continue;
        $reason = 'hub-sync:' . substr(preg_replace('/[^a-zA-Z0-9_\- ]/', '', $raw_reason), 0, 64);
        $bans_to_store[] = ['type' => $type, 'value' => $value, 'reason' => $reason];
    }

    foreach ($bans_to_store as $b) {
        $insert_stmt->execute([$b['type'], $b['value'], $b['reason']]);
        $merged++;
    }

    ms_ok(['imported' => $merged]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/updates/trigger
// Hub instructs this spoke to download and apply the latest release.
// Hub role required. Returns {ok, version, files_updated, migrations, errors[]}.
// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/updates/finalize
// Runs in a SECOND request after extraction. This is deliberately separate from
// updates/trigger: PHP keeps the old controller and updater functions in memory
// for the lifetime of the request that replaces them. A fresh request guarantees
// that post-update completion work executes the code that was just installed.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'updates' && $sub_action === 'finalize' && $method === 'POST') {
    if (($node['role'] ?? '') !== 'hub') ms_err('Only a hub may finalize spoke updates', 403);
    if (($settings['multisite_allow_update'] ?? '0') !== '1') {
        ms_err('Remote updates are disabled on this site (enable them in Multisite settings).', 403);
    }

    require_once __DIR__ . '/updater.php';
    $public_reconcile = updater_reconcile_public_site($pdo);
    $errors = array_values(array_map('strval', $public_reconcile['errors'] ?? []));
    if ($errors) {
        ms_err('Post-update finalization failed: ' . implode('; ', $errors), 500);
    }

    ms_ok([
        'status'      => 'finalized',
        'version'     => SNAPSMACK_VERSION_SHORT,
        'public_site' => $public_reconcile,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/jobs/run
// Hub tells this spoke to run its fediverse/relay sweep now — delivery, relay,
// and the roster pull that fills the FEDBOARD site-picker. Hub-authenticated
// only; NO per-site opt-in, because it runs only the spoke's OWN scheduled jobs
// (identical to its cron / web-cron), so it grants the hub no new reach. Lets the
// hub fill every spoke's picker in one action instead of visiting each site.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'jobs' && $sub_action === 'run' && $method === 'POST') {
    if (($node['role'] ?? '') !== 'hub') ms_err('Only a hub may run spoke jobs', 403);
    @set_time_limit(45);
    // Purpose: refresh THIS spoke's mesh roster so its FEDBOARD picker fills. That
    // is fast (one ping to the hub) and — unlike the full sv_run_sweep — is NOT
    // gated on fediverse being enabled, so every spoke's picker fills. Running the
    // whole delivery/relay sweep here made a single spoke grind through its entire
    // queue and outlast a locked-down hub's request window, hanging the fan-out on
    // the first slow site. Deliveries are drained separately by each spoke's own
    // cron / web-cron, so the picker refresh must not wait on them.
    require_once __DIR__ . '/mesh-helpers.php';
    $roster = ['added' => 0, 'updated' => 0, 'pruned' => 0, 'ok' => false];
    if (function_exists('ms_spoke_pull_roster')) {
        try { $roster = ms_spoke_pull_roster($pdo, $settings, true); } catch (Throwable $e) {}
    }
    ms_ok(['ran' => !empty($roster['ok']), 'roster' => $roster]);
}

if ($resource === 'updates' && $sub_action === 'track' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may set the update track', 403);
    if (($settings['multisite_allow_update'] ?? '0') !== '1')
        ms_err('Remote updates are disabled on this site (enable them in Multisite settings).', 403);

    $body  = json_decode(file_get_contents('php://input'), true) ?? [];
    $track = (string)($body['track'] ?? '');
    if (!in_array($track, ['stable', 'dev'], true)) {
        ms_err('track must be stable or dev', 400);
    }

    // Guard: a spoke must not silently strand itself. If THIS install runs a dev
    // build (version ends in D) and it is being moved to the stable track, its
    // updater will report up_to_date forever and code-level VAX fixes cannot
    // reach it. Refuse unless the one-shot force_track override is in the body.
    // Fetch-free — judged on this install's own version, no snapsmack.ca call.
    // Mirrors the hub-side guard in smack-multisite.php: the check belongs where
    // the state actually changes, not only on the hub path.
    //
    // D-suffix test is inlined (byte-identical to core updater's
    // updater_is_dev_version) deliberately: requiring updater.php here would run
    // its include-time .htaccess self-heal + pubkey plant on every track-set
    // request, which a track change must not trigger.
    $self_is_dev = (bool) preg_match('/\d[Dd]$/', trim(SNAPSMACK_VERSION_SHORT));
    if ($track === 'stable' && $self_is_dev && empty($body['force_track'])) {
        ms_err(
            'Refused: this site runs dev build ' . SNAPSMACK_VERSION_SHORT . ', which is ahead of the '
            . 'current stable release. Switching to the stable track would stop all updates and block '
            . 'code-level VAX fixes until a stable release passes ' . SNAPSMACK_VERSION_SHORT
            . '. To downgrade, reinstall a stable build. Resend with force_track=1 to override.',
            409
        );
    }

    $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('update_track', ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    )->execute([$track]);

    ms_ok(['update_track' => $track]);
}

if ($resource === 'updates' && $sub_action === 'trigger' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may trigger spoke updates', 403);
    // CONSENT GATE: remote code deploy. Off unless the owner enabled it.
    if (($settings['multisite_allow_update'] ?? '0') !== '1')
        ms_err('Remote updates are disabled on this site (enable it in Multisite settings).', 403);

    require_once __DIR__ . '/updater.php';

    @set_time_limit(120);

    $installed_version  = $settings['installed_version']  ?? SNAPSMACK_VERSION_SHORT;
    $installed_checksum = $settings['installed_checksum'] ?? '';

    // 1. Fetch release info from Smack Central
    $release_info = updater_fetch_release_info();
    if (!$release_info || isset($release_info['error'])) {
        ms_err('Could not fetch release info: ' . ($release_info['error'] ?? 'unknown'), 500);
    }

    // 2. Check whether an update is actually needed
    $status = updater_check_status($installed_version, $release_info, $installed_checksum);
    if ($status === 'up_to_date') {
        ms_ok(['status' => 'already_current', 'version' => $installed_version]);
    }

    // 3. Download
    $dl_error = '';
    $zip_path = updater_download($release_info['download_url'] ?? '', $dl_error);
    if (!$zip_path) ms_err('Download failed: ' . $dl_error, 500);

    // 4. Verify checksum + signature
    $verify_error = '';
    if (!updater_verify_package($zip_path, $release_info['checksum_sha256'] ?? '', $release_info['signature'] ?? '', $verify_error)) {
        @unlink($zip_path);
        ms_err('Verification failed: ' . $verify_error, 500);
    }

    // 5. Acquire maintenance lock
    updater_acquire_lock($pdo);

    // 6. Extract
    $extract = updater_extract($zip_path);

    if (!$extract['success']) {
        @unlink($zip_path);
        updater_release_lock();
        ms_err('Extraction failed: ' . implode('; ', $extract['errors']), 500);
    }

    // 6b. Set version + store checksum — MUST run BEFORE the SMACKBACK baseline
    // below. updater_set_version() rewrites core/constants.php with the stamped
    // version; if the baseline is taken first, constants.php drifts the instant it
    // is stamped and SMACKBACK false-breaches that one file on the next verify
    // (the remote-update lockout, 2026-06-19). The local path (smack-update.php)
    // stamps the version before baselining for exactly this reason — keep both
    // paths in this order. Do NOT move this back below the baseline.
    updater_set_version(
        $pdo,
        $release_info['version']         ?? $installed_version,
        $release_info['version_full']    ?? '',
        $release_info['codename']        ?? '',
        $release_info['checksum_sha256'] ?? ''
    );

    // 6b-2. Scoped orphan cleanup — the SAME curated, in-core whitelist the local
    // SYSTEM UPDATES path runs (UPDATER_DEPRECATED_FILES/_DIRS), nothing else.
    // Secaudit 029 kept ALL deletion out of this path because a hub-driven
    // removal is a fleet-wide deletion primitive; SECAUDIT 055 found the flip
    // side — junk that ships (or lingers) NEVER leaves, because the fleet only
    // ever updates through here: wip/ was marked for removal in 0.7.426 and was
    // still on every spoke in 2026-09. This keeps 029's real boundary intact:
    // the hub chooses WHEN an update runs, but WHAT gets deleted is fixed by
    // the signed core whitelist — never a hub input, never a tree scan, never
    // user content — and it runs only after Ed25519 verification, exactly like
    // the local path. Runs BEFORE the SMACKBACK re-baseline below so the
    // baseline captures the CLEANED tree (055: never re-bless the mess).
    $orphan_result = updater_remove_known_orphans($release_info['version'] ?? $installed_version);
    if (!empty($orphan_result['removed'])) {
        error_log('SnapSmack update: removed ' . count($orphan_result['removed']) . ' deprecated file(s)/dir(s): '
            . implode(', ', array_slice($orphan_result['removed'], 0, 10)));
    }

    // 6c. SMACKBACK: refresh the file-integrity manifest from the (Ed25519-
    // verified) update package — mirrors the local SYSTEM UPDATES path
    // (smack-update.php). Without this the spoke's freshly-replaced files no
    // longer match its OLD manifest, so SMACKBACK false-breaches on the next
    // scan.
    //
    // SS-1284: this block used to be wrapped in `if (file_exists($zip_path))` and
    // to DISCARD the return value of smackback_init_from_disk(). That gave two
    // silent skips stacked on each other: a package deleted by another vhost's
    // cleanup (shared temp dir, fixed at updater.php UPDATER_TEMP_DIR) skipped the
    // whole block, and a re-baseline that returned false was thrown away. Either
    // way the hub stamped the version, answered OK, and left the spoke with a
    // manifest describing its PRE-UPDATE files — which the next cron verify reads
    // as tampering. The re-baseline does not read the package, so it is no longer
    // gated on it; both failure modes are now reported to the hub instead.
    $smack_zip_missing = !file_exists($zip_path);
    $smack_ok          = false;
    require_once __DIR__ . '/smackback.php';
    // Re-baseline from the freshly-extracted, Ed25519-verified disk — NOT the
    // in-zip manifest. The signed manifest can't enumerate per-install files
    // (db.php, sc-config.php, release-pubkey.php), so baselining a hub-pushed
    // update from it left those reading UNEXPECTED under PARANOID → this is the
    // path that LOCKED THE WHOLE FLEET at once. Disk == the signed release here
    // (verified before staging); init_from_disk captures the full monitored state
    // and prunes orphans, so auto-clearing the stale breach is safe.
    // (See project_smackback_false_breach_lockout.)
    if (function_exists('smackback_init_from_disk')) {
        $smack_ok = smackback_init_from_disk();
    }
    // Auto-clear a stale breach only when we can vouch for the update. A package
    // that vanished mid-update means we cannot, so the breach stands.
    if ($smack_ok && !$smack_zip_missing && function_exists('smackback_resolve_breach')) {
        $smack_prev = $pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'smackback_status'")->fetchColumn();
        if ($smack_prev === 'breach') {
            smackback_resolve_breach('update');
        }
    }
    if ($smack_zip_missing) {
        error_log('SnapSmack hub update: package missing at finalize (' . $zip_path
            . ') — shared temp dir or premature cleanup. See SS-1284.');
    }
    if (!$smack_ok) {
        error_log('SnapSmack hub update: SMACKBACK re-baseline FAILED — the manifest '
            . 'still describes the PRE-UPDATE files and the next verify will '
            . 'false-breach this spoke. See SS-1284.');
    }
    // Reported to the hub so a spoke that updated but could not re-baseline is
    // visible on the fleet board instead of reading as a clean success.
    $smack_report = [
        'baseline_refreshed' => $smack_ok,
        'package_missing'    => $smack_zip_missing,
    ];

    @unlink($zip_path);

    // 7. Run migrations
    $migration_files = updater_find_migrations($pdo);
    // Canonical reconciliation is not conditional on loose migration files.
    // A release may add canonical columns without shipping a one-off SQL file;
    // skipping this call in that case leaves a spoke reporting the new version
    // while still running an older database contract.
    $mig_result = updater_run_migrations(
        $pdo,
        $migration_files,
        (string)($release_info['canonical_schema_url'] ?? ''),
        (string)($release_info['canonical_schema_sig'] ?? '')
    );

    // Fleet updates bypass the local updater UI. Reconcile the exact same public
    // routes and generated crawler files here after the new version is stamped.
    $public_reconcile = updater_reconcile_public_site($pdo);

    // 8. Release lock (version already stamped in step 6b, before the baseline)
    updater_release_lock();
    updater_cleanup();

    // Fleet updates bypass smack-update.php, so they must perform the same
    // post-extract cron repair here. Versioned/symlinked deploys can change the
    // absolute script path while the tagged crontab entry still points at the
    // previous release. Refresh only jobs the operator already enabled; absent
    // jobs remain absent.
    require_once __DIR__ . '/cron-register.php';
    $cron_refresh = cron_refresh_enabled_jobs(dirname(__DIR__));
    cron_stamp_deploy_finalized($pdo);   // post-deploy gate: every job must fire again within 15 min
    $cron_failures = array_values(array_filter(
        $cron_refresh,
        static fn(array $row): bool => empty($row['ok'])
    ));

    // 10. Phone home — now running with newly-extracted code, so ping fires even on
    //     the first update that introduces _updater_ping_home (bootstraps the counter).
    try {
        $new_version = preg_replace('/^[^0-9]+/', '', $release_info['version'] ?? $installed_version);
        $new_track   = updater_get_track($pdo);
        _updater_ping_home($pdo, $new_version, $new_track);
    } catch (Throwable $e) {}

    $mig_count = count(array_filter($mig_result, fn($r) => ($r['status'] ?? '') === 'ok'));

    ms_ok([
        'status'        => 'updated',
        'from_version'  => $installed_version,
        'to_version'    => preg_replace('/^[^0-9]+/', '', $release_info['version'] ?? ''),
        'files_updated' => $extract['files_updated'],
        'files_skipped' => $extract['files_skipped'],
        'migrations'    => $mig_count,
        'cron_refreshed'=> count($cron_refresh) - count($cron_failures),
        'cron_errors'   => array_values(array_map(
            static fn(array $row): string => (string)($row['tag'] ?? 'cron') . ': ' . (string)($row['message'] ?? 'refresh failed'),
            $cron_failures
        )),
        'public_site'   => $public_reconcile,
        // SS-1284: a spoke that updated but could not re-baseline is NOT a clean
        // success. The hub shows this so the next cron verify's false breach is
        // expected rather than alarming, and so the operator can act before it.
        'smackback'     => $smack_report,
        'errors'        => $extract['errors'],
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/maintenance/set
// Hub instructs this spoke to toggle its maintenance mode on or off.
// Hub role required. Body: {"mode": 1} or {"mode": 0}.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'maintenance' && $sub_action === 'set' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may set maintenance mode', 403);
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    if (!isset($body['mode'])) ms_err('mode parameter required', 400);
    $mode = $body['mode'] ? '1' : '0';
    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('maintenance_mode', ?)
                   ON DUPLICATE KEY UPDATE setting_val = ?")
        ->execute([$mode, $mode]);
    ms_ok(['maintenance_mode' => (int)$mode]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/smackback/report
// A spoke in paranoid mode calls this when it detects a breach.
// Hub records the breach on the spoke's node record and runs correlation:
// if ≥ 2 spokes are simultaneously in breach, a coordinated-attack alert fires.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'smackback' && $sub_action === 'report' && $method === 'POST') {
    if ($node['role'] !== 'spoke') ms_err('Only spokes may report a breach', 403);

    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) ms_err('Invalid JSON body', 400);

    $tampered    = array_values(array_filter((array)($body['tampered']  ?? []), 'is_string'));
    $missing     = array_values(array_filter((array)($body['missing']   ?? []), 'is_string'));
    $truncated   = array_values(array_filter((array)($body['truncated'] ?? []), 'is_string'));
    $corrupted   = array_values(array_filter((array)($body['corrupted'] ?? []), 'is_string'));
    $detected_at = date('Y-m-d H:i:s', strtotime($body['detected_at'] ?? 'now'));

    $all_files = array_merge(
        array_map(fn($p) => ['path' => $p, 'status' => 'tampered'],  $tampered),
        array_map(fn($p) => ['path' => $p, 'status' => 'missing'],   $missing),
        array_map(fn($p) => ['path' => $p, 'status' => 'truncated'], $truncated),
        array_map(fn($p) => ['path' => $p, 'status' => 'corrupted'], $corrupted)
    );

    // Store breach on this spoke's node record
    try {
        $pdo->prepare("
            UPDATE snap_multisite_nodes
            SET smackback_status      = 'breach',
                smackback_breach_at   = ?,
                smackback_breach_files = ?
            WHERE id = ?
        ")->execute([$detected_at, json_encode($all_files), $node['id']]);
    } catch (PDOException $e) {
        // Columns may not exist yet on older hubs — degrade gracefully
        error_log('SMACKBACK hub report: schema not ready — ' . $e->getMessage());
        ms_ok(['received' => true, 'correlated' => false, 'note' => 'hub schema pending migration']);
    }

    // Correlation: count spokes currently in breach
    $breach_count = (int)$pdo->query(
        "SELECT COUNT(*) FROM snap_multisite_nodes WHERE role = 'spoke' AND smackback_status = 'breach'"
    )->fetchColumn();

    // Fire coordinated-attack alert if ≥ 2 spokes are simultaneously in breach
    if ($breach_count >= 2) {
        $coord_settings = $pdo->query(
            "SELECT setting_key, setting_val FROM snap_settings
             WHERE setting_key IN ('admin_email', 'site_name', 'site_url')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);

        $to        = $coord_settings['admin_email'] ?? '';
        $site_name = $coord_settings['site_name']  ?? 'SNAPSMACK Hub';
        $site_url  = $coord_settings['site_url']   ?? '';

        if ($to) {
            $subject = "[{$site_name}] SMACKBACK — COORDINATED BREACH DETECTED ({$breach_count} spokes)";
            $body_txt = "SMACKBACK has detected a simultaneous breach on {$breach_count} spoke(s) in your network.\n\n"
                      . "This may indicate a coordinated attack or a shared infrastructure compromise.\n\n"
                      . "Log into your hub now to review the SMACKBACK panel on each spoke:\n"
                      . rtrim($site_url, '/') . "/smack-multisite.php\n\n"
                      . "--- Automated alert from SMACKBACK at " . date('Y-m-d H:i:s') . " ---\n";
            // Route through the central mailer so the alert leaves the hub via
            // Brevo (outbound HTTPS) when configured, else mail(). Sender name
            // stays SMACKBACK; from_email/site_url come from settings via $pdo.
            if (!function_exists('snapsmack_send_mail')) {
                require_once __DIR__ . '/mailer.php';
            }
            snapsmack_send_mail($to, $subject, $body_txt, ['pdo' => $pdo, 'from_name' => 'SMACKBACK']);
        }
    }

    ms_ok(['received' => true, 'breach_count' => $breach_count]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/skins/reinstall
// Hub instructs this spoke to download and (re)install a skin from the registry.
// Hub role required. Body: {"skin_slug":"chaplin","download_url":"https://...","signature":"..."}
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'skins' && $sub_action === 'reinstall' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may install skins on this spoke', 403);
    // CONSENT GATE: remote skin install writes files. Off unless the owner enabled it.
    if (($settings['multisite_allow_skin'] ?? '0') !== '1')
        ms_err('Remote skin install is disabled on this site (enable it in Multisite settings).', 403);

    $body         = json_decode(file_get_contents('php://input'), true) ?? [];
    $slug         = trim($body['skin_slug']    ?? '');
    $download_url = trim($body['download_url'] ?? '');
    $signature    = trim($body['signature']    ?? '');
    // The registry states download_size for every package. Passing it on is
    // what lets the spoke tell a half-published package from a network fault.
    $download_size = (int)($body['download_size'] ?? 0);

    if (!$slug || !$download_url)                         ms_err('skin_slug and download_url required');
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $slug))        ms_err('Invalid skin slug');
    if (!filter_var($download_url, FILTER_VALIDATE_URL))  ms_err('Invalid download_url');
    if (!ms_is_safe_remote_url($download_url))            ms_err('download_url must resolve to a public host', 403);

    require_once __DIR__ . '/skin-registry.php';
    require_once __DIR__ . '/release-pubkey.php';

    $public_key = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';
    $result     = skin_registry_install($slug, $download_url, $signature, $public_key, $download_size);

    // What is ACTUALLY on disk afterwards, version and epoch, so the hub can
    // verify the push instead of trusting "installed" (SS-1023 for the
    // single-skin path, room 11717). Read from the manifest the heartbeat reads.
    $on_disk = [];
    if ($result['success'] && defined('SKINS_DIR')) {
        $mf = json_decode((string)@file_get_contents(SKINS_DIR . '/' . $slug . '/manifest.json'), true);
        if (is_array($mf)) $on_disk = $mf;
    }
    if ($result['success']) ms_ok([
        'skin'              => $slug,
        'message'           => $result['message'],
        'version_installed' => trim((string)($on_disk['version'] ?? '')),
        'epoch_installed'   => (int)($on_disk['version_epoch'] ?? 0),
    ]);
    ms_err($result['message']);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/skins/reinstall-all
// Hub sends one batch of signed registry packages already known to be installed
// on this spoke. The same local consent gate and registry verifier used by the
// single-skin endpoint apply to every item.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'skins' && $sub_action === 'reinstall-all' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may install skins on this spoke', 403);
    if (($settings['multisite_allow_skin'] ?? '0') !== '1')
        ms_err('Remote skin install is disabled on this site (enable it in Multisite settings).', 403);

    $body     = json_decode(file_get_contents('php://input'), true) ?? [];
    $packages = $body['skins'] ?? null;
    if (!is_array($packages) || empty($packages)) ms_err('skins must be a non-empty array');
    if (count($packages) > 100) ms_err('Too many skins in one request');

    require_once __DIR__ . '/skin-registry.php';
    require_once __DIR__ . '/release-pubkey.php';
    $public_key = defined('SNAPSMACK_RELEASE_PUBKEY') ? SNAPSMACK_RELEASE_PUBKEY : '';
    $results    = [];
    $installed  = 0;
    $failed     = 0;

    // The version that is ACTUALLY on disk for one skin, read from the same
    // manifest the fleet heartbeat reads. A reinstall of a stale package
    // succeeds and reports success, so "installed" alone cannot tell the hub
    // whether the package it just published is the one now running here. Only
    // the resulting version can. (SS-1023.)
    $ms_skin_version_on_disk = static function (string $slug): string {
        if (!defined('SKINS_DIR')) return '';
        $manifest = SKINS_DIR . '/' . $slug . '/manifest.json';
        if (!is_file($manifest)) return '';
        $meta = json_decode((string)@file_get_contents($manifest), true);
        return is_array($meta) ? trim((string)($meta['version'] ?? '')) : '';
    };
    // ...and its epoch. Equal bare numbers are ambiguous once a skin has been
    // re-baselined (room 11705): 0.7.47 epoch 1 and a stray 0.7.47 epoch 0
    // read the same, so the hub needs this to call a push verified.
    $ms_skin_epoch_on_disk = static function (string $slug): int {
        if (!defined('SKINS_DIR')) return 0;
        $manifest = SKINS_DIR . '/' . $slug . '/manifest.json';
        if (!is_file($manifest)) return 0;
        $meta = json_decode((string)@file_get_contents($manifest), true);
        return is_array($meta) ? (int)($meta['version_epoch'] ?? 0) : 0;
    };

    foreach ($packages as $package) {
        $slug         = trim((string)($package['skin_slug'] ?? ''));
        // Carried by hubs from 0.7.964D. An older hub sends nothing, and the
        // empty string travels back so that hub can see it was not verified.
        $version_want = trim((string)($package['version'] ?? ''));
        $download_url = trim((string)($package['download_url'] ?? ''));
        $signature    = trim((string)($package['signature'] ?? ''));
        $download_size = (int)($package['download_size'] ?? 0);

        if (!$slug || !preg_match('/^[a-zA-Z0-9_-]+$/', $slug)) {
            $results[] = ['skin' => $slug, 'ok' => false, 'message' => 'Invalid skin slug'];
            $failed++;
            continue;
        }
        if (!filter_var($download_url, FILTER_VALIDATE_URL) || !ms_is_safe_remote_url($download_url)) {
            $results[] = ['skin' => $slug, 'ok' => false, 'message' => 'Invalid or unsafe download URL'];
            $failed++;
            continue;
        }

        $result = skin_registry_install($slug, $download_url, $signature, $public_key, $download_size);
        $ok     = !empty($result['success']);
        $results[] = [
            'skin'              => $slug,
            'ok'                => $ok,
            'message'           => $result['message'] ?? '',
            'version_requested' => $version_want,
            'version_installed' => $ms_skin_version_on_disk($slug),
            'epoch_installed'   => $ms_skin_epoch_on_disk($slug),
        ];
        if ($ok) $installed++; else $failed++;
    }

    ms_ok([
        'installed' => $installed,
        'failed'    => $failed,
        // Tells a hub that this spoke reports resulting versions at all, so a
        // hub talking to an older spoke can say "not verified" instead of
        // quietly counting it as a success.
        'reports_versions' => true,
        // Each result carries epoch_installed. A hub must not call an
        // epoch-bearing push verified by a spoke that omits it.
        'reports_epochs'   => true,
        'results'   => $results,
    ]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/settings/push
// Hub pushes a set of site settings to this spoke. Only keys on the explicit
// allowlist below are accepted — the hub cannot write arbitrary settings.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'settings' && $sub_action === 'push' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub can push settings', 403);

    // Explicit allowlist — keep this narrow.
    $allowed_keys = [
        'timezone', 'date_format',
        'max_width_landscape', 'max_height_portrait',
        // Fleet image-size (4K) push: the preset the ingest reads, the canonical
        // long-edge the desktop tools read, and the resize-on flag. Forward-only —
        // these cap FUTURE uploads; no stored image is touched. (SPEC image-sizing-4k)
        'image_max_resolution', 'max_long_edge', 'image_resize_enabled',
        'akismet_key',
        'ai_provider', 'ai_key_claude', 'ai_key_gemini', 'ai_key_openai', 'ai_key_deepseek', 'ai_key_kimi', 'ai_gemini_model', 'ai_openai_model', 'ai_deepseek_model', 'ai_kimi_model', 'ai_training_policy', 'ai_cost_accepted',
        'smackback_enabled', 'smackback_mode',
        'global_comments_enabled',
        'site_email', 'admin_email', 'email_from', 'email_from_name', 'brevo_api_key',
        'footer_slot_copyright', 'footer_slot_copyright_custom', 'footer_slot_theme', 'footer_slot_theme_custom',
        'footer_copyright_holder',
        'download_link_required', 'download_default_mode',
        'hub_controls_timezone', 'hub_controls_imagesize', 'hub_controls_akismet', 'hub_controls_ai', 'hub_controls_aicrawl',
        'hub_controls_smackback', 'hub_controls_comments', 'hub_controls_email', 'hub_controls_footer',
        'network_alert_receive', 'network_alert_send',
        'hub_controls_netalert',
        'network_alert_push_registered',
        // Social dock: enable + appearance + profile URLs, pushed as one group
        // from the hub's Network Settings Push (Social Dock).
        'social_dock_enabled',
        'social_dock_position', 'social_dock_color_light', 'social_dock_color_dark',
        'social_dock_color_mode', 'social_dock_icon_style', 'social_dock_shadow', 'social_dock_opacity',
        'social_dock_flickr', 'social_dock_smugmug', 'social_dock_instagram', 'social_dock_facebook',
        'social_dock_youtube', 'social_dock_500px', 'social_dock_vero', 'social_dock_threads',
        'social_dock_mastodon', 'social_dock_bluesky', 'social_dock_pinterest',
        'social_dock_tumblr', 'social_dock_deviantart', 'social_dock_behance', 'social_dock_linktree',
        'social_dock_pixelfed', 'social_dock_email', 'social_dock_website',
        'social_dock_own_fedi',
        'hub_controls_socialdock',
    ];

    $pairs_raw = trim($_POST['settings'] ?? '');
    $pairs     = json_decode($pairs_raw, true);
    if (!is_array($pairs) || empty($pairs)) ms_err('settings must be a non-empty JSON object');

    $applied = [];
    $skipped = [];
    $pending = [];
    $upsert  = $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
                               ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)");

    foreach ($pairs as $key => $val) {
        $key = (string)$key;
        if (!in_array($key, $allowed_keys, true)) {
            $skipped[] = $key;
            continue;
        }

        // Hub/spoke safety: disabling SMACKBACK remotely is high-risk.
        // A compromised hub could silence file integrity monitoring before attacking.
        // Store as pending — spoke admin must confirm locally before it takes effect.
        if ($key === 'smackback_enabled' && (string)$val === '0') {
            $upsert->execute(['smackback_hub_pending_disable', '1']);
            $pending[] = $key;
            continue;
        }

        // Gate smackback_mode downgrades (lockout → alert) — same threat model as disabling.
        // A compromised hub could weaken the protection mode before attacking.
        if ($key === 'smackback_mode'
            && ($settings['smackback_mode'] ?? 'lockout') === 'lockout'
            && (string)$val === 'alert') {
            $upsert->execute(['smackback_hub_pending_mode', 'alert']);
            $pending[] = $key;
            continue;
        }

        $upsert->execute([$key, (string)$val]);
        $applied[] = $key;
    }

    ms_ok(['applied' => $applied, 'skipped' => $skipped, 'pending_confirmation' => $pending]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINT: POST multisite/auth/sso-token
// Hub requests a one-time SSO token so it can bounce an admin's browser into
// this spoke's admin session. Token is 64 hex chars, valid 5 minutes, single-use.
// Hub role required.
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'auth' && $sub_action === 'sso-token' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub may request an SSO token', 403);
    // CONSENT GATE: SSO = admin session takeover. Off unless the owner enabled it.
    if (($settings['multisite_allow_sso'] ?? '0') !== '1')
        ms_err('Hub SSO is disabled on this site (enable it in Multisite settings).', 403);

    $destination = (string)($_POST['destination'] ?? 'admin');
    if (!in_array($destination, ['admin','fedboard'], true)) {
        ms_err('Unknown SSO destination', 422);
    }

    require_once __DIR__ . '/fedboard.php';
    fb_ensure_tables($pdo);
    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token);
    $pdo->prepare("DELETE FROM snap_multisite_sso_tokens WHERE expires_at < NOW()")->execute();
    $pdo->prepare("INSERT INTO snap_multisite_sso_tokens
        (token_hash,destination,requested_by,expires_at) VALUES (?,?,?,DATE_ADD(NOW(), INTERVAL 5 MINUTE))")
        ->execute([$hash, $destination, (string)($node['site_url'] ?? '')]);
    fb_audit($pdo, 'spoke', (string)($node['site_url'] ?? ''), $destination, 'issued', null);

    ms_ok(['sso_token' => $token, 'destination' => $destination]);
}

// ─────────────────────────────────────────────────────────────────────────────
// ENDPOINTS: multisite/login-address (GET), /check, /commit, /rotate (SS-1875)
// ─────────────────────────────────────────────────────────────────────────────
if ($resource === 'login-address' && $sub_action === '' && $method === 'GET') {
    if (!in_array($ms_key_scope, ['full', 'backup', 'tool'], true)) {
        ms_err('Valid API key required', 403);
    }
    require_once __DIR__ . '/login-address.php';
    $ls = snapsmack_login_settings($pdo);
    ms_ok([
        'login_slug'     => snapsmack_login_slug($ls),
        'chosen'         => snapsmack_login_slug_chosen($ls),
        'fleet_enabled'  => snapsmack_login_fleet_enabled($ls),
        'fleet_due_at'   => snapsmack_login_fleet_due_at($ls),
    ]);
}

if ($resource === 'login-address' && $sub_action === 'check' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub can check fleet login addresses', 403);
    if ($ms_key_scope !== 'full') ms_err('A full hub key is required', 403);
    require_once __DIR__ . '/login-address.php';
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    $slug = strtolower(trim((string)(is_array($body) ? ($body['slug'] ?? '') : ($_POST['slug'] ?? '')), " /\t\n\r"));
    $ls = snapsmack_login_settings($pdo);
    $problem = snapsmack_login_fleet_problem($slug, dirname(__DIR__), $pdo, $ls);
    if ($problem !== '') {
        ms_err($problem, 422);
    }
    ms_ok(['available' => true]);
}

if ($resource === 'login-address' && $sub_action === 'commit' && $method === 'POST') {
    if ($node['role'] !== 'hub') ms_err('Only a hub can commit fleet login addresses', 403);
    if ($ms_key_scope !== 'full') ms_err('A full hub key is required', 403);
    require_once __DIR__ . '/login-address.php';
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    $slug = strtolower(trim((string)(is_array($body) ? ($body['slug'] ?? '') : ($_POST['slug'] ?? '')), " /\t\n\r"));
    $interval = (int)(is_array($body) ? ($body['interval_months'] ?? 1) : ($_POST['interval_months'] ?? 1));
    $ls = snapsmack_login_settings($pdo);
    $problem = snapsmack_login_fleet_problem($slug, dirname(__DIR__), $pdo, $ls);
    if ($problem !== '') {
        ms_err($problem, 422);
    }
    $hubUrl  = (string)($node['site_url'] ?? '');
    $hubName = (string)($node['site_name'] ?? 'Hub');
    $nowTs   = time();
    snapsmack_login_fleet_apply($pdo, $slug, $interval, $hubUrl, $hubName, $nowTs);

    // Audit row (enrollment audit helper if available) + owner email (never naming old or new address).
    if (function_exists('snap_enrollment_audit')) {
        snap_enrollment_audit($pdo, 'fleet_login_changed', [
            'hub_origin' => $hubUrl,
            'remote_addr' => (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        ]);
    }
    error_log('SNAPSMACK SS-1875: login address changed by hub ' . $hubUrl . ' at ' . gmdate('Y-m-d H:i:s', $nowTs) . ' UTC');

    $to = trim((string)($ls['admin_email'] ?? ($ls['site_email'] ?? '')));
    if ($to === '') {
        $to = (string)$pdo->query("SELECT email FROM snap_users WHERE user_role IN ('admin','owner') ORDER BY id ASC LIMIT 1")->fetchColumn();
    }
    if ($to !== '' && function_exists('snapsmack_send_mail')) {
        $siteLabel = (string)($ls['site_name'] ?? 'your SNAPSMACK site');
        $subj = "[{$siteLabel}] Login address updated by hub";
        $msg  = "Your site's login address was updated by hub {$hubName} ({$hubUrl}) at "
              . gmdate('Y-m-d H:i:s', $nowTs) . " UTC.\n\n"
              . "The old login address is no longer active. For security, neither the old nor the new address is included in this email.\n"
              . "Check KeePassXC or your hub's fleet login rotation if needed.\n";
        @snapsmack_send_mail($to, $subj, $msg, ['pdo' => $pdo, 'from_name' => $siteLabel]);
    }
    ms_ok(['applied' => true, 'fleet_due_at' => snapsmack_login_fleet_due_at(snapsmack_login_settings($pdo))]);
}

if ($resource === 'login-address' && $sub_action === 'rotate' && $method === 'POST') {
    $is_hub_caller = ($node['role'] === 'hub') || ($node['role'] === 'self' && ($settings['multisite_role'] ?? '') === 'hub');
    if (!$is_hub_caller) ms_err('Only a hub can rotate fleet login addresses', 403);
    if ($ms_key_scope !== 'full') ms_err('A full hub key is required', 403);
    require_once __DIR__ . '/ohsnap-keys-helpers.php';
    require_once __DIR__ . '/reauth.php';
    require_once __DIR__ . '/login-address.php';
    require_once __DIR__ . '/fleet-login-pending.php';

    $body     = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
    $slug     = strtolower(trim((string)($body['slug'] ?? ''), " /\t\n\r"));
    $interval = (int)($body['interval_months'] ?? 1);
    $pw       = (string)($body['reauth_password'] ?? '');
    $totp     = (string)($body['reauth_totp'] ?? '');

    if (empty($_SESSION['user_id'])) {
        // Bearer-authenticated hub calls have no web session; bind step-up to the
        // primary admin (still requires that admin's password + TOTP).
        $admin_id = (int)$pdo->query("SELECT id FROM snap_users WHERE user_role IN ('admin', 'owner') ORDER BY id ASC LIMIT 1")->fetchColumn();
        if ($admin_id > 0) $_SESSION['user_id'] = $admin_id;
    }
    $ra = snap_ohsnap_keys_stepup($pdo, $pw, $totp);
    if (!$ra['ok']) {
        ms_err((string)$ra['error'], !empty($ra['locked']) ? 429 : 403);
    }

    $ls = snapsmack_login_settings($pdo);
    $problem = snapsmack_login_fleet_problem($slug, dirname(__DIR__), $pdo, $ls);
    if ($problem !== '') {
        ms_err($problem, 422);
    }

    $spokes = $pdo->query("SELECT id, site_url, site_name, api_key_local FROM snap_multisite_nodes WHERE role = 'spoke' AND status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
    $call_spoke = function (array $sp, string $ep, array $payload): array {
        $ch = curl_init(rtrim((string)$sp['site_url'], '/') . '/api.php?route=' . $ep);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . (string)$sp['api_key_local'],
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS     => json_encode($payload),
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        $data = is_string($resp) ? json_decode($resp, true) : null;
        return ['code' => $code, 'err' => $err, 'data' => is_array($data) ? $data : []];
    };

    // Phase 1: CHECK all reachable spokes
    $offline = [];
    foreach ($spokes as $sp) {
        $res = $call_spoke($sp, 'multisite/login-address/check', ['slug' => $slug]);
        if ($res['code'] === 0 || $res['err'] !== '') {
            $offline[] = ['id' => (int)$sp['id'], 'site_url' => $sp['site_url'], 'site_name' => $sp['site_name'], 'reason' => 'offline'];
            continue;
        }
        if ($res['code'] >= 400 || empty($res['data']['ok'])) {
            $msg = (string)($res['data']['error'] ?? ('Spoke rejected address (HTTP ' . $res['code'] . ')'));
            ms_err('Spoke ' . ($sp['site_name'] ?: $sp['site_url']) . ': ' . $msg, 422);
        }
    }

    // Phase 2: COMMIT on hub and all reachable spokes
    $hubUrl  = rtrim((string)($settings['site_url'] ?? ''), '/');
    $hubName = (string)($settings['site_name'] ?? 'Hub');
    // This request's rotation: the time the hub saves it, and which address.
    $rotation_at = time();
    $rotation = [(string)$rotation_at, hash('sha256', $slug)];
    snapsmack_login_fleet_apply($pdo, $slug, $interval, $hubUrl, $hubName, $rotation_at);

    $pending = $offline;
    foreach ($spokes as $sp) {
        $isOffline = false;
        foreach ($offline as $o) {
            if ($o['id'] === (int)$sp['id']) { $isOffline = true; break; }
        }
        if ($isOffline) continue;
        $res = $call_spoke($sp, 'multisite/login-address/commit', ['slug' => $slug, 'interval_months' => $interval]);
        if ($res['code'] === 0 || $res['code'] >= 400 || empty($res['data']['ok'])) {
            $pending[] = ['id' => (int)$sp['id'], 'site_url' => $sp['site_url'], 'site_name' => $sp['site_name'], 'reason' => 'commit_failed'];
        }
    }
    // The caller's answer keeps its 0.7.1052D shape: the stamps below stay on
    // the hub.
    $pendingReply = $pending;
    // SS-1905: stamp each entry with the rotation it missed, as Fleet Settings
    // does, so Fleet Settings can send the current address to it later.
    foreach ($pending as $i => $entry) {
        $pending[$i]['rotation'] = $rotation[0];
        $pending[$i]['address'] = $rotation[1];
    }
    // Written only while this request's rotation is still the hub's current one;
    // a newer rotation that finished meanwhile keeps its own list.
    fleet_settings_update_pending($pdo, static fn(array $list, array $ls): ?array =>
        fleet_settings_rotation_id($ls) === $rotation ? array_values($pending) : null);
    ms_ok([
        'rotated'        => true,
        'fleet_due_at'   => snapsmack_login_fleet_due_at(snapsmack_login_settings($pdo)),
        'pending_spokes' => $pendingReply,
    ]);
}

// Fell through -- unknown endpoint
ms_err('Unknown multisite endpoint', 404);
// ===== SNAPSMACK EOF =====
