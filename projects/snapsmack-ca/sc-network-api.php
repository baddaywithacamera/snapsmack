<?php
/**
 * SNAPSMACK.CA — Network Alert Public API
 *
 * Public endpoint — no admin session required.
 * This file lives at the snapsmack.ca web root so spokes can reach it at
 * https://snapsmack.ca/sc-network-api.php (the default network_alert_sc_url).
 *
 * Routes:
 *   GET  ?route=status  — Returns current alert level for polling installs.
 *   POST ?route=report  — Receives breach report from a SnapSmack install.
 *
 * Valid reports are retained. Automatic reactions require an approved site signature.
 * The owner can also set the level manually.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// NOTE: this file sits at the snapsmack.ca WEB ROOT, so smack-central/ is a direct
// subdirectory (__DIR__ . '/smack-central/'). Do NOT copy ping.php's '../smack-central'
// path — ping.php lives in releases/, one level deeper, where '../' is correct. Here it
// would resolve ABOVE the web root and fatal (500 → 0 subscribers, no yellow polling).
require_once __DIR__ . '/smack-central/sc-config.php';
require_once __DIR__ . '/smack-central/sc-db.php';
require_once __DIR__ . '/smack-central/sc-network-fanout.php';
require_once __DIR__ . '/smack-central/sc-network-signed-reports.php';
require_once __DIR__ . '/smack-central/sc-network-push-registration.php';
require_once __DIR__ . '/smack-central/sc-network-delivery.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache');

$route  = trim($_GET['route'] ?? '', '/');
$method = $_SERVER['REQUEST_METHOD'];

// ─── Helpers ──────────────────────────────────────────────────────────────────

function na_ok(array $data = []): never {
    echo json_encode(array_merge(['status' => 'ok'], $data));
    exit;
}

function na_err(string $msg, int $code = 400, string $reason = ''): never {
    http_response_code($code);
    $data = ['status' => 'error', 'message' => $msg];
    if ($reason !== '') {
        $data['reason'] = $reason;
    }
    echo json_encode($data);
    exit;
}

/** Get current alert state row (always returns a row; seeds if missing). */
function na_get_state(PDO $db): array {
    $row = $db->query("SELECT * FROM sc_network_alert_state WHERE id = 1")->fetch();
    if (!$row) {
        $db->exec("INSERT IGNORE INTO sc_network_alert_state (id,level,message,set_by) VALUES (1,'green','','init')");
        $row = ['id' => 1, 'level' => 'green', 'message' => '', 'set_at' => date('Y-m-d H:i:s'), 'set_by' => 'init'];
    }
    return $row;
}

$db = sc_db();

// ─── GET ?route=status ─────────────────────────────────────────────────────────

if ($route === 'status' && $method === 'GET') {
    $state = na_get_state($db);
    na_ok([
        'level'   => $state['level'],
        'message' => $state['message'],
        'since'   => $state['set_at'],
    ]);
}

// ─── POST ?route=report ────────────────────────────────────────────────────────

if ($route === 'report' && $method === 'POST') {
    $request_ip = substr(($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    $raw = file_get_contents('php://input');
    $body = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($body)) {
        na_err('Invalid JSON body.', 400);
    }

    $receipt = na_prepare_receipt($body, $request_ip);
    if ($receipt === null) {
        na_err('Report contains no useful data.', 422);
    }

    try {
        na_receive_report($db, $raw, $body, (string)($_SERVER['HTTP_X_SNAPSMACK_REPORT_SIGNATURE'] ?? ''), $receipt);
    } catch (Throwable $error) {
        error_log('Network Alert: failed to store a report receipt.');
        na_err('Report could not be stored.', 503);
    }

    na_ok(['received' => true]);
}

// ─── POST ?route=register ──────────────────────────────────────────────────────

if ($route === 'register' && $method === 'POST') {
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    $body = is_string($raw) && strlen($raw) <= 8192 ? json_decode($raw, true) : null;
    if (!is_array($body)) {
        na_err('Invalid registration data.', 400);
    }
    try {
        if (array_key_exists('key', $body)) {
            if (!na_register_verified_push($db, $body)) {
                na_err('Could not verify the current push registration.', 422);
            }
            na_ok(['registered' => true, 'verified' => true]);
        }
        $siteUrl = $body['site_url'] ?? null;
        $token = $body['push_token'] ?? null;
        if (!is_string($siteUrl) || !is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)
            || !na_refresh_push_registration($db, rtrim($siteUrl, '/'), $token)) {
            na_err('New registrations require an updated SnapSmack install.', 422);
        }
        na_ok(['registered' => true]);
    } catch (NetworkAlertIdentityRevoked $error) {
        na_err($error->getMessage(), 403, 'identity_revoked');
    } catch (InvalidArgumentException $error) {
        na_err('Could not verify the current push registration.', 422);
    } catch (Throwable $error) {
        error_log('Network Alert: push registration did not complete.');
        na_err('Registration temporarily unavailable.', 503);
    }
}

// ─── POST ?route=unregister ────────────────────────────────────────────────────

if ($route === 'unregister' && $method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    if (!is_array($body)) na_err('Invalid JSON.', 400);

    $site_url   = substr(trim((string)($body['site_url']   ?? '')), 0, 500);
    $push_token = preg_replace('/[^a-f0-9]/', '', strtolower((string)($body['push_token'] ?? '')));

    if (!$site_url || strlen($push_token) !== 64) na_err('Missing site_url or push_token.', 422);

    try {
        $stmt = $db->prepare("SELECT push_token FROM sc_push_subscribers WHERE site_url = ?");
        $stmt->execute([$site_url]);
        $row = $stmt->fetch();

        if (!$row || !hash_equals($row['push_token'], $push_token)) {
            na_ok(['unregistered' => true]); // Don't reveal whether record exists
        }

        $db->prepare("DELETE FROM sc_push_subscribers WHERE site_url = ? AND push_token = ?")
           ->execute([$site_url, $push_token]);

    } catch (PDOException $e) {
        na_err('Unregister failed.', 500);
    }

    na_ok(['unregistered' => true]);
}

// Unknown route
na_err('Unknown route.', 404);
// ===== SNAPSMACK EOF =====
