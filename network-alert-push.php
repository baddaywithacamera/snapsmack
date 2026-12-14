<?php
/**
 * SNAPSMACK — Network Alert Push Receiver
 *
 * Smack Central calls this endpoint to deliver an immediate alert push when
 * a network-wide breach is detected. This is only reached if the operator
 * opted in to push notifications in Admin → SMACKBACK → Network Alert.
 *
 * SC authenticates every push with the per-install push_token (64-char hex
 * generated locally at registration time and never transmitted to SC except
 * during the initial registration handshake). Constant-time comparison —
 * timing-safe against brute force.
 *
 * This file lives at the web root. It accepts POST only, no auth session
 * required (it IS the inbound channel from SC). Rate-limited by IP.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// No session, no admin include — must be lean and standalone.
// Only load what we need: DB access.

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ─── Bootstrap minimal DB access ─────────────────────────────────────────────

define('SNAPSMACK_PUSH_RECEIVER', true);

$cfg_path = __DIR__ . '/core/db.php';
if (!file_exists($cfg_path)) {
    http_response_code(503);
    echo json_encode(['ok' => false]);
    exit;
}
require_once $cfg_path;

// ─── Validate push token ──────────────────────────────────────────────────────

try {
    $rows = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN (
             'network_alert_push_enabled',
             'network_alert_push_token',
             'network_alert_push_registered'
         )"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
} catch (PDOException $e) {
    http_response_code(503);
    echo json_encode(['ok' => false]);
    exit;
}

// Must be opted in and registered
if (($rows['network_alert_push_enabled'] ?? '0') !== '1'
    || ($rows['network_alert_push_registered'] ?? '0') !== '1') {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

$stored_token = $rows['network_alert_push_token'] ?? '';

// Token comes in the Authorization header: "Bearer {token}"
$auth_header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
$sent_token  = '';
if (str_starts_with($auth_header, 'Bearer ')) {
    $sent_token = trim(substr($auth_header, 7));
}

// Constant-time comparison — must not short-circuit
if (!$stored_token
    || strlen($sent_token) !== 64
    || strlen($stored_token) !== 64
    || !hash_equals($stored_token, $sent_token)) {
    http_response_code(401);
    echo json_encode(['ok' => false]);
    exit;
}

// Count only authenticated pushes that were applied and recorded.
$ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
try {
    $rate = $pdo->prepare(
        "SELECT COUNT(*) FROM snap_network_alert_receipts
         WHERE request_ip = ? AND received_at_utc > UTC_TIMESTAMP(6) - INTERVAL 1 MINUTE"
    );
    $rate->execute([$ip]);
    if ((int)$rate->fetchColumn() >= 10) {
        http_response_code(429);
        echo json_encode(['ok' => false, 'error' => 'Rate limit exceeded.']);
        exit;
    }
} catch (PDOException $e) {
    http_response_code(503);
    echo json_encode(['ok' => false]);
    exit;
}

// ─── Parse push payload ───────────────────────────────────────────────────────

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid JSON.']);
    exit;
}

$valid_levels = ['green', 'yellow_slow', 'yellow_fast'];
$level        = in_array($body['level'] ?? '', $valid_levels, true) ? $body['level'] : null;

if ($level === null) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Missing or invalid level.']);
    exit;
}

$message = mb_strcut(trim((string)($body['message'] ?? '')), 0, 500, 'UTF-8');
$since   = substr(trim((string)($body['since']   ?? '')), 0, 50);
$now     = date('Y-m-d H:i:s');

// Central supplies one key per transition. Older Central builds omit it.
$delivery_key = $body['delivery_key'] ?? '';
if (!is_string($delivery_key) || preg_match('/\A[0-9a-f]{64}\z/', $delivery_key) !== 1) {
    $delivery_key = hash('sha256', json_encode([$level, $since, $message], JSON_INVALID_UTF8_SUBSTITUTE));
}
$received_at = DateTimeImmutable::createFromFormat(
    'U.u',
    sprintf('%.6F', $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))
)->format('Y-m-d H:i:s.u');

// Apply the alert and record its receipt as a single operation.
try {
    $pdo->beginTransaction();
    $receipt = $pdo->prepare(
        "INSERT INTO snap_network_alert_receipts
         (delivery_key, level, central_since, message, request_ip, received_at_utc)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    try {
        $receipt->execute([$delivery_key, $level, $since, $message, $ip, $received_at]);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) {
            throw $e;
        }
        $pdo->rollBack();
        http_response_code(200);
        echo json_encode(['ok' => true, 'level' => $level]);
        exit;
    }

    $upsert = $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    );
    $upsert->execute(['network_alert_status',       $level]);
    $upsert->execute(['network_alert_message',      $message]);
    $upsert->execute(['network_alert_since',        $since]);
    $upsert->execute(['network_alert_last_checked', $now]);
    $pdo->prepare(
        "UPDATE snap_network_alert_receipts SET applied_at_utc = UTC_TIMESTAMP(6) WHERE delivery_key = ?"
    )->execute([$delivery_key]);
    $pdo->commit();
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['ok' => false]);
    exit;
}

http_response_code(200);
echo json_encode(['ok' => true, 'level' => $level]);
// ===== SNAPSMACK EOF =====
