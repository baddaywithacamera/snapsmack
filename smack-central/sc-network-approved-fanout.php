<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/** Validate a registered destination without contacting it. */
function na_registered_push_host(string $siteUrl, string $pushUrl): ?string {
    $siteUrl = rtrim($siteUrl, '/');
    if (!preg_match('#\Ahttps://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,63})(/[a-z0-9._~%/-]*)?\z#iD', $siteUrl, $match)
        || $pushUrl !== $siteUrl . '/network-alert-push.php') {
        return null;
    }
    $decodedPath = rawurldecode($match[2] ?? '');
    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x20\\\\]~', $decodedPath)) {
        return null;
    }
    return strtolower($match[1]);
}

function na_public_push_pin(string $host): ?string {
    if (!defined('FILTER_FLAG_GLOBAL_RANGE')) {
        return null;
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $addresses = [];
    foreach ($records ?: [] as $record) {
        $ip = $record['ip'] ?? $record['ipv6'] ?? null;
        if ($ip !== null) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                return null;
            }
            $addresses[] = $ip;
        }
    }
    if (!$addresses) {
        return null;
    }
    $address = $addresses[0];
    if (str_contains($address, ':')) {
        $address = '[' . $address . ']';
    }
    return $host . ':443:' . $address;
}

function na_approved_push_registrations(PDO $db): array {
    return $db->query(
        'SELECT s.id, s.site_url, s.push_url, s.push_token, a.registration_hash
         FROM sc_push_subscribers s
         JOIN sc_network_alert_push_approvals a ON a.subscriber_id = s.id
         WHERE s.push_failures < 5 AND a.registration_hash =
               CONVERT(SHA2(CONCAT_WS(CHAR(10), s.site_url, s.push_url, s.push_token), 256) USING ascii) COLLATE ascii_bin'
    )->fetchAll(PDO::FETCH_ASSOC);
}

function na_approved_push_targets(PDO $db): array {
    $candidates = na_approved_push_registrations($db);
    $approved = [];
    foreach ($candidates as $candidate) {
        $host = na_registered_push_host($candidate['site_url'], $candidate['push_url']);
        if ($host === null || !preg_match('/\A[0-9a-f]{64}\z/', $candidate['push_token'])) {
            continue;
        }
        $pin = na_public_push_pin($host);
        if ($pin !== null) {
            $candidate['pin'] = $pin;
            $approved[] = $candidate;
        }
    }
    return $approved;
}

/**
 * Reuse the same delivery ID if the worker restarts after dispatch.
 * Existing spokes deduplicate matching delivery IDs on receipt.
 */
function na_dispatch_alert_outbox(PDO $db, callable $deliver): int {
    if (!na_lock_alert_delivery($db)) {
        return 0;
    }
    $count = 0;
    try {
        $pending = $db->query(
            'SELECT id, delivery_key, level, message, central_since FROM sc_network_alert_outbox
             WHERE finished_at IS NULL ORDER BY id LIMIT 20'
        )->fetchAll(PDO::FETCH_ASSOC);
        $finish = $db->prepare('UPDATE sc_network_alert_outbox SET finished_at = UTC_TIMESTAMP(6) WHERE id = ?');
        foreach ($pending as $entry) {
            $deliver($entry);
            $finish->execute([$entry['id']]);
            $count++;
        }
    } finally {
        na_unlock_alert_delivery($db);
    }
    return $count;
}

function na_lock_alert_delivery(PDO $db): bool {
    $lock = $db->query("SELECT GET_LOCK(CONCAT('network-alert:', DATABASE()), 0)");
    return (int)$lock->fetchColumn() === 1;
}

function na_unlock_alert_delivery(PDO $db): void {
    $db->query("SELECT RELEASE_LOCK(CONCAT('network-alert:', DATABASE()))")->closeCursor();
}

// ===== SNAPSMACK EOF =====
