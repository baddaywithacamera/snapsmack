<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/** Validate a registered destination without contacting it. */
function na_registered_push_host(string $siteUrl, string $pushUrl): ?string {
    if (na_registered_push_problem($siteUrl, $pushUrl) !== null) {
        return null;
    }
    return strtolower((string)parse_url($siteUrl, PHP_URL_HOST));
}

function na_registered_push_problem(string $siteUrl, string $pushUrl): ?string {
    $siteUrl = rtrim($siteUrl, '/');
    if (!preg_match('#\Ahttps://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\.[a-z]{2,63})(/[a-z0-9._~%/-]*)?\z#iD', $siteUrl, $match)) {
        return 'The registered site address needs HTTPS and a public domain name.';
    }
    $decodedPath = rawurldecode($match[2] ?? '');
    if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|[\x00-\x20\\\\]~', $decodedPath)) {
        return 'The registered site address contains an invalid path.';
    }
    if ($pushUrl !== $siteUrl . '/network-alert-push.php') {
        return 'The registered push address must match this site’s Network Alert endpoint.';
    }
    return null;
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

/**
 * The subscription roster is input data. A public DNS pin is a transport
 * safeguard, not another enrollment or a second opt-in.
 */
function na_registered_push_targets(PDO $db, ?callable $resolve = null): array {
    $resolve ??= 'na_public_push_pin';
    $registrations = $db->query(
        'SELECT id, site_url, push_url, push_token FROM sc_push_subscribers ORDER BY id'
    )->fetchAll(PDO::FETCH_ASSOC);
    $targets = [];
    $invalid = [];
    foreach ($registrations as $registration) {
        $host = na_registered_push_host($registration['site_url'], $registration['push_url']);
        $pin = $host === null ? null : $resolve($host);
        if ($pin === null || !preg_match('/\\A[0-9a-f]{64}\\z/', $registration['push_token'])) {
            $invalid[] = (int)$registration['id'];
            continue;
        }
        $registration['pin'] = $pin;
        $registration['registration_hash'] = hash('sha256', implode("\n", [
            $registration['site_url'], $registration['push_url'], $registration['push_token'],
        ]));
        $targets[] = $registration;
    }
    return ['targets' => $targets, 'invalid' => $invalid];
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
        $pending = $db->prepare(
            'SELECT id, delivery_key, delivery_mode, level, message, central_since FROM sc_network_alert_outbox
             WHERE finished_at IS NULL AND id > ? ORDER BY id LIMIT 1'
        );
        $finish = $db->prepare(
            "UPDATE sc_network_alert_outbox SET finished_at = UTC_TIMESTAMP(6),
             finish_reason = ?, last_attempt_at = UTC_TIMESTAMP(6), last_error = ?
             WHERE id = ? AND finished_at IS NULL"
        );
        $fail = $db->prepare(
            'UPDATE sc_network_alert_outbox SET last_attempt_at = UTC_TIMESTAMP(6), last_error = ?
             WHERE id = ? AND finished_at IS NULL'
        );
        $lastId = 0;
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $pending->execute([$lastId]);
            $entry = $pending->fetch(PDO::FETCH_ASSOC);
            $pending->closeCursor();
            if (!$entry) {
                break;
            }
            $lastId = $entry['id'];
            try {
                $result = $deliver($entry);
            } catch (Throwable $error) {
                $fail->execute(['The delivery worker stopped before an accepted push could be confirmed.', $entry['id']]);
                throw $error;
            }
            if ($result['delivered'] < 1) {
                if ($entry['delivery_mode'] === 'manual_clear') {
                    // Preserve the one-attempt behavior of an owner-initiated push.
                    $finish->execute([
                        'manual_attempted_without_delivery',
                        $result['targets'] < 1 ? 'No registered destination was available.' : 'No destination accepted the clear.',
                        $entry['id'],
                    ]);
                    continue;
                }
                $message = $result['targets'] < 1
                    ? 'No registered destination was available. This broadcast remains queued.'
                    : 'No destination accepted the alert. This broadcast remains queued for retry.';
                $fail->execute([$message, $entry['id']]);
                // Re-read the queue before the next attempt. A later transition
                // can supersede this entry while its delivery was in flight.
                continue;
            }
            $finish->execute(['delivered', '', $entry['id']]);
            $count++;
        }
    } finally {
        na_unlock_alert_delivery($db);
    }
    return $count;
}

function na_deliver_queued_alerts(PDO $db): int {
    if (!function_exists('curl_multi_init')) {
        throw new RuntimeException('cURL is required for Network Alert delivery.');
    }
    return na_dispatch_alert_outbox($db, static function (array $entry) use ($db): array {
        if ($entry['delivery_mode'] === 'manual_clear') {
            // Keep the existing owner-initiated recipient policy.
            $targets = null;
            $count = (int)$db->query('SELECT COUNT(*) FROM sc_push_subscribers WHERE push_failures < 5')->fetchColumn();
        } else {
            $registered = na_registered_push_targets($db);
            $targets = $registered['targets'];
            $count = count($targets) + count($registered['invalid']);
            foreach ($registered['invalid'] as $id) {
                na_log_delivery($db, $entry['delivery_key'], $entry['level'], $entry['central_since'], $id, 'failed', null);
            }
        }
        return [
            'targets' => $count,
            'delivered' => $count > 0 ? na_fanout(
                $db, $entry['level'], $entry['message'], $entry['central_since'], $targets, $entry['delivery_key']
            ) : 0,
        ];
    });
}

function na_lock_alert_delivery(PDO $db): bool {
    $lock = $db->query("SELECT GET_LOCK(CONCAT('network-alert:', DATABASE()), 0)");
    return (int)$lock->fetchColumn() === 1;
}

function na_unlock_alert_delivery(PDO $db): void {
    $db->query("SELECT RELEASE_LOCK(CONCAT('network-alert:', DATABASE()))")->closeCursor();
}

// ===== SNAPSMACK EOF =====
