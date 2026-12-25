<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

require_once __DIR__ . '/core/network-alert-reporting-key.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$payload = file_get_contents('php://input', false, null, 0, 513);
$challenge = is_string($payload) && strlen($payload) <= 512 ? json_decode($payload, true) : null;
$key = $challenge['key'] ?? null;
$nonce = $challenge['nonce'] ?? null;
$registrationHash = $challenge['push_registration_hash'] ?? null;
if (!is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key)
    || !is_string($nonce) || !preg_match('/\A[0-9a-f]{64}\z/', $nonce)
    || ($registrationHash !== null && (!is_string($registrationHash) || !preg_match('/\A[0-9a-f]{64}\z/', $registrationHash)))) {
    http_response_code(400);
    exit;
}

$config = __DIR__ . '/core/db.php';
if (!is_file($config)) {
    http_response_code(503);
    exit;
}
require_once $config;

try {
    $rows = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN ('site_url', 'network_alert_send', 'network_alert_reporting_key',
                               'network_alert_push_enabled', 'network_alert_push_token', 'site_name', 'thomas_uid')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $send = ($rows['network_alert_send'] ?? '0') === '1';
    $push = ($rows['network_alert_push_enabled'] ?? '0') === '1';
    $token = $rows['network_alert_push_token'] ?? '';
    $uid = substr(preg_replace('/[^a-f0-9]/', '', strtolower($rows['thomas_uid'] ?? '')), 0, 32);
    $name = mb_strcut($rows['site_name'] ?? '', 0, 255, 'UTF-8');
    $allowed = $registrationHash === null
        ? ($send || $push)
        : ($push && strlen($token) === 64 && hash_equals(hash('sha256', json_encode([$uid, $name, $token], JSON_THROW_ON_ERROR)), $registrationHash));
    $proof = $allowed
        ? nalert_reporting_proof($rows['site_url'] ?? '', $rows['network_alert_reporting_key'] ?? '', $key, $nonce, $registrationHash)
        : null;
    if ($proof === null) {
        http_response_code(404);
        exit;
    }
    echo json_encode(['proof' => $proof], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    http_response_code(503);
}

// ===== SNAPSMACK EOF =====
