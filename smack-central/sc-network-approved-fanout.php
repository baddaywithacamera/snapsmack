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

function na_push_registration_hash(array $registration): string {
    return hash('sha256', implode("\n", [
        $registration['site_url'],
        $registration['push_url'],
        $registration['push_token'],
    ]));
}

/**
 * Accept only the exact destination the owner saw when reviewing the roster.
 * Destination approval does not enroll the installation as a reporter.
 */
function na_change_push_approvals(PDO $db, int $actor, array $approve, array $revoke): void {
    if ($actor <= 0 || (!$approve && !$revoke)) {
        throw new InvalidArgumentException('Select at least one push destination to approve or revoke.');
    }
    if (!na_lock_alert_delivery($db)) {
        throw new InvalidArgumentException('A broadcast is in progress. Try the recipient change again when it finishes.');
    }
    try {
        $db->beginTransaction();
        $lookup = $db->prepare('SELECT site_url, push_url, push_token FROM sc_push_subscribers WHERE id = ? FOR UPDATE');
        $save = $db->prepare(
            'INSERT INTO sc_network_alert_push_approvals (subscriber_id, registration_hash, approved_by, approved_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE
             registration_hash = VALUES(registration_hash), approved_by = VALUES(approved_by), approved_at = VALUES(approved_at)'
        );
        foreach ($approve as $id => $expected) {
            if ((int)$id <= 0 || !is_string($expected) || !preg_match('/\A[0-9a-f]{64}\z/', $expected)) {
                throw new InvalidArgumentException('An approval is missing its reviewed registration.');
            }
            $lookup->execute([(int)$id]);
            $registration = $lookup->fetch(PDO::FETCH_ASSOC);
            if (!$registration || !hash_equals(na_push_registration_hash($registration), $expected)
                || !preg_match('/\A[0-9a-f]{64}\z/', $registration['push_token'])
                || na_registered_push_host($registration['site_url'], $registration['push_url']) === null) {
                throw new InvalidArgumentException('A selected registration changed or has an unsupported address. Reload and review it again.');
            }
            $save->execute([(int)$id, $expected, $actor]);
        }
        $remove = $db->prepare('DELETE FROM sc_network_alert_push_approvals WHERE subscriber_id = ? AND registration_hash = ?');
        foreach ($revoke as $id => $approvedHash) {
            if ((int)$id <= 0 || !is_string($approvedHash) || !preg_match('/\A[0-9a-f]{64}\z/', $approvedHash)) {
                throw new InvalidArgumentException('A revocation is missing its reviewed approval.');
            }
            $remove->execute([(int)$id, $approvedHash]);
            if ($remove->rowCount() !== 1) {
                throw new InvalidArgumentException('A selected approval changed. Reload the roster before revoking it.');
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    } finally {
        na_unlock_alert_delivery($db);
    }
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
        $finish = $db->prepare(
            "UPDATE sc_network_alert_outbox SET finished_at = UTC_TIMESTAMP(6),
             last_attempt_at = UTC_TIMESTAMP(6), last_error = '' WHERE id = ?"
        );
        $fail = $db->prepare(
            'UPDATE sc_network_alert_outbox SET last_attempt_at = UTC_TIMESTAMP(6), last_error = ? WHERE id = ?'
        );
        foreach ($pending as $entry) {
            try {
                $result = $deliver($entry);
            } catch (Throwable $error) {
                $fail->execute(['The delivery worker stopped before an accepted push could be confirmed.', $entry['id']]);
                throw $error;
            }
            if ($result['delivered'] < 1) {
                $message = $result['targets'] < 1
                    ? 'No approved destination was available. This broadcast remains queued.'
                    : 'No destination accepted the alert. This broadcast remains queued for retry.';
                $fail->execute([$message, $entry['id']]);
                // Preserve broadcast order while an earlier transition needs attention.
                break;
            }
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
