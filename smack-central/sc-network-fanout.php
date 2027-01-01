<?php
/**
 * SMACK CENTRAL — Network Alert Fan-out Helper
 *
 * Shared include for pushing alert level changes to all registered
 * sc_push_subscribers. Used by both sc-network-api.php (auto-escalation)
 * and sc-network-alert.php (manual level change).
 *
 * Not a routable page — include only.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

if (!defined('SC_DB_HOST')) {
    // Guard: must not be accessed directly
    http_response_code(403);
    exit;
}

if (function_exists('na_fanout')) return; // already loaded

/**
 * One row per broadcast, receiver and outcome. A repeat of the same outcome adds
 * to `attempts` and moves `last_recorded_at_utc`; recorded_at_utc stays the first
 * time. A row per try would grow for ever while one receiver stays unreachable
 * (SS-2230). The alert delivery lock keeps writers of one broadcast apart.
 * Audit write failure must not prevent an alert from reaching subscribers.
 * Central's Schema Manager installs the canonical audit table independently.
 */
function na_log_delivery(
    PDO $db, string $key, string $level, string $since, ?int $subscriber, string $outcome, ?int $httpCode
): void {
    try {
        $repeat = $db->prepare(
            'UPDATE sc_network_alert_delivery_history
             SET attempts = attempts + 1, http_code = ?, last_recorded_at_utc = UTC_TIMESTAMP(6)
             WHERE delivery_key = ? AND subscriber_id <=> ? AND outcome = ? ORDER BY id DESC LIMIT 1'
        );
        $repeat->execute([$httpCode, $key, $subscriber, $outcome]);
        if ($repeat->rowCount() === 0) {
            $db->prepare(
                "INSERT INTO sc_network_alert_delivery_history
                 (delivery_key, level, central_since, subscriber_id, outcome, http_code, recorded_at_utc, last_recorded_at_utc)
                 VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
            )->execute([$key, $level, $since, $subscriber, $outcome, $httpCode]);
        }
    } catch (PDOException $e) {
        error_log('Network Alert: unable to record Central delivery history');
    }
}

/**
 * Push current alert level to all registered subscribers in parallel.
 * curl_multi — all requests fire concurrently. Short timeouts, fire-and-forget.
 * Auto-prunes subscribers with 5+ consecutive delivery failures.
 */
function na_fanout(PDO $db, string $level, string $message, string $since, ?array $pinnedTargets = null, ?string $key = null): int {
    $key ??= bin2hex(random_bytes(32));
    na_log_delivery($db, $key, $level, $since, null, 'issued', null);
    if (!function_exists('curl_multi_init')) return 0;

    try {
        $subs = $pinnedTargets ?? $db->query(
            "SELECT id, push_url, push_token FROM sc_push_subscribers WHERE push_failures < 5"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { return 0; }

    if (empty($subs)) return 0;

    $payload = json_encode([
        'level' => $level,
        'message' => $message,
        'since' => $since,
        'delivery_key' => $key,
    ]);
    $mh      = curl_multi_init();
    $handles = [];
    $registrations = [];

    foreach ($subs as $sub) {
        $ch = curl_init($sub['push_url']);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $sub['push_token'],
                'User-Agent: SnapSmack-SC-Push/1.0',
            ],
        ]);
        if ($pinnedTargets !== null) {
            $registrations[(int)$sub['id']] = $sub['registration_hash'];
            $remaining = 65536;
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => [$sub['pin']],
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$remaining): int {
                    $length = strlen($data);
                    $remaining -= $length;
                    return $remaining >= 0 ? $length : 0;
                },
            ]);
            unset($remaining);
        }
        curl_multi_add_handle($mh, $ch);
        $handles[$sub['id']] = $ch;
    }

    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.5);
    } while ($running > 0);
    $results = [];
    while ($completed = curl_multi_info_read($mh)) {
        $results[spl_object_id($completed['handle'])] = $completed['result'];
    }

    $stamp_ok  = $db->prepare("UPDATE sc_push_subscribers SET push_failures = 0, last_push_at = NOW() WHERE id = ?");
    $stamp_err = $db->prepare("UPDATE sc_push_subscribers SET push_failures = push_failures + 1 WHERE id = ?");
    $prune     = $db->prepare("DELETE FROM sc_push_subscribers WHERE id = ? AND push_failures >= 5");
    $delivered = 0;

    foreach ($handles as $id => $ch) {
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ok = $code === 200 && ($results[spl_object_id($ch)] ?? CURLE_FAILED_INIT) === CURLE_OK;
        $delivered += (int)$ok;
        na_log_delivery($db, $key, $level, $since, (int)$id, $ok ? 'delivered' : 'failed', $code);
        curl_multi_remove_handle($mh, $ch);
        if ($pinnedTargets !== null && $ok) {
            // A concurrent re-registration must not inherit the previous delivery outcome.
            $db->prepare(
                "UPDATE sc_push_subscribers SET last_push_at = NOW()
                 WHERE id = ? AND SHA2(CONCAT_WS(CHAR(10), site_url, push_url, push_token), 256) = ?"
            )->execute([$id, $registrations[(int)$id]]);
        } elseif ($pinnedTargets !== null) {
            // Unattended sends do not apply the legacy manual failure cutoff.
            continue;
        } elseif ($ok) {
            $stamp_ok->execute([$id]);
        } else {
            $stamp_err->execute([$id]);
            $prune->execute([$id]);
        }
    }

    curl_multi_close($mh);
    return $delivered;
}
// ===== SNAPSMACK EOF =====
