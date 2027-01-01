<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/**
 * Authenticate the exact request bytes using the active enrolled key.
 * Receipt data stays separate from the verified site identity.
 */
function na_verify_report(string $payload, array $report, string $signature, array $site): bool {
    if (!function_exists('sodium_crypto_sign_verify_detached')) {
        return false;
    }
    $reportId = $report['report_id'] ?? null;
    $siteUrl = $report['site_url'] ?? null;
    $publicKey = $site['public_key'] ?? null;
    if (!is_string($reportId) || !preg_match('/\A[0-9a-f]{32}\z/', $reportId)
        || !is_string($siteUrl) || $siteUrl !== ($site['site_url'] ?? null)
        || !is_string($publicKey) || !preg_match('/\A[0-9a-f]{64}\z/', $publicKey)
        || !preg_match('/\A[0-9a-f]{128}\z/', $signature)
        || !empty($site['revoked_at'])) {
        return false;
    }
    return sodium_crypto_sign_verify_detached(
        hex2bin($signature),
        "SnapSmack Network Alert report v1\n" . $payload,
        hex2bin($publicKey)
    );
}

/** Keep one reporting identity across equivalent HTTPS addresses. */
function na_reporting_identity(string $siteUrl): string {
    $parts = strlen($siteUrl) <= 500 && filter_var($siteUrl, FILTER_VALIDATE_URL) ? parse_url($siteUrl) : false;
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment']) || ($parts['port'] ?? 443) !== 443) {
        throw new InvalidArgumentException('An HTTPS site address is required.');
    }
    $path = rtrim($parts['path'] ?? '', '/');
    if (preg_match('#(?:^|/)\.{1,2}(?:/|$)|[\x00-\x20\\\\]#', rawurldecode($path))
        || preg_match('/%(?:2f|5c)/i', $path)) {
        throw new InvalidArgumentException('Enter the site address without ambiguous path segments.');
    }
    $path = preg_replace_callback('/%[0-9a-f]{2}/i', static function (array $segment): string {
        $decoded = rawurldecode($segment[0]);
        return preg_match('/^[a-z0-9._~-]$/i', $decoded) ? $decoded : strtoupper($segment[0]);
    }, $path);
    return hash('sha256', 'https://' . strtolower(rtrim($parts['host'], '.')) . $path);
}

function na_reporting_site(PDO $db, string $identity): ?array {
    $find = $db->prepare('SELECT * FROM sc_network_alert_reporting_sites WHERE site_identity = ?');
    $find->execute([$identity]);
    return $find->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Save a proven key. Automatic proof cannot overturn a newer enrollment. */
function na_store_reporting_key(PDO $db, int $actorId, string $siteUrl, string $publicKey, ?array $before = null): void {
    if (!preg_match('/\A[0-9a-f]{64}\z/', $publicKey)) {
        throw new InvalidArgumentException('A 64-digit reporting key is required.');
    }
    $identity = na_reporting_identity($siteUrl);
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT * FROM sc_network_alert_reporting_sites WHERE site_identity = ? FOR UPDATE');
        $find->execute([$identity]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing && $existing['public_key'] === $publicKey && $existing['site_url'] === $siteUrl) {
            $db->commit();
            return;
        }
        if ($actorId === 0 && (($existing['key_epoch'] ?? null) !== ($before['key_epoch'] ?? null)
            || ($existing['revoked_at'] ?? null) !== ($before['revoked_at'] ?? null))) {
            throw new RuntimeException('Reporting enrollment changed during verification.');
        }
        if ($existing) {
            $db->prepare(
                'UPDATE sc_network_alert_reporting_sites
                 SET site_url = ?, public_key = ?, key_epoch = key_epoch + 1,
                     approved_by = ?, approved_at = UTC_TIMESTAMP(6) WHERE id = ?'
            )->execute([$siteUrl, $publicKey, $actorId, $existing['id']]);
            $siteId = (int)$existing['id'];
        } else {
            $db->prepare(
                'INSERT INTO sc_network_alert_reporting_sites (site_url, site_identity, public_key, approved_by, approved_at)
                 VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6))'
            )->execute([$siteUrl, $identity, $publicKey, $actorId]);
            $siteId = (int)$db->lastInsertId();
        }
        $db->prepare(
            'INSERT INTO sc_network_alert_approved_keys (public_key, site_id, approved_by, approved_at)
             VALUES (?, ?, ?, UTC_TIMESTAMP(6))'
        )->execute([$publicKey, $siteId, $actorId]);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        if ($error instanceof PDOException && (int)($error->errorInfo[1] ?? 0) === 1062) {
            throw new InvalidArgumentException('This key was already enrolled. Generate a new site key to rotate or re-enroll.');
        }
        throw $error;
    }
}

/** Undo an administrator's revocation only for the exact state shown in the console. */
function na_restore_reporting_site(PDO $db, int $id, int $epoch, string $revokedAt, int $actor): bool {
    if ($id <= 0 || $epoch <= 0 || $actor <= 0 || $revokedAt === '') {
        return false;
    }
    $restore = $db->prepare(
        'UPDATE sc_network_alert_reporting_sites
         SET revoked_at = NULL, key_epoch = key_epoch + 1, approved_by = ?, approved_at = UTC_TIMESTAMP(6)
         WHERE id = ? AND key_epoch = ? AND revoked_at = ?'
    );
    $restore->execute([$actor, $id, $epoch, $revokedAt]);
    return $restore->rowCount() === 1;
}

/** Ask only the reporting proof endpoint over pinned, public HTTPS. */
function na_fetch_reporting_proof(string $siteUrl, string $key, string $nonce, ?string $registrationHash = null): ?string {
    $base = rtrim($siteUrl, '/');
    $host = na_registered_push_host($base, $base . '/network-alert-push.php');
    if ($host === null || preg_match('/%(?:2f|5c|25)/i', $base) || !function_exists('curl_init')) {
        return null;
    }
    $pin = na_public_push_pin($host);
    if ($pin === null) {
        return null;
    }

    // Use the validated authority and a fixed endpoint. Never return remote response bodies.
    $url = 'https://' . $host . (parse_url($base, PHP_URL_PATH) ?? '') . '/network-alert-identity.php';
    $body = '';
    $payload = ['key' => $key, 'nonce' => $nonce];
    if ($registrationHash !== null) {
        $payload['push_registration_hash'] = $registrationHash;
    }
    $request = curl_init($url);
    curl_setopt_array($request, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_RESOLVE => [$pin],
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_PROXY => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
            if (strlen($body) + strlen($chunk) > 256) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (!curl_exec($request) || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200) {
        return null;
    }
    $response = json_decode($body, true);
    return is_string($response['proof'] ?? null) ? $response['proof'] : null;
}

function na_enroll_reporting_key(PDO $db, string $siteUrl, string $key, ?callable $challenge = null): bool {
    if (!function_exists('sodium_crypto_sign_verify_detached') || !preg_match('/\A[0-9a-f]{64}\z/', $key)) {
        return false;
    }
    $identity = na_reporting_identity($siteUrl);
    $before = na_reporting_site($db, $identity);
    if ($before && $before['public_key'] === $key && $before['site_url'] === $siteUrl) {
        return true;
    }
    $used = $db->prepare('SELECT 1 FROM sc_network_alert_approved_keys WHERE public_key = ?');
    $used->execute([$key]);
    if ($used->fetchColumn()) {
        return false;
    }
    // Allow one in-flight proof per site so duplicate enrollments cannot fan out.
    // Per site, not per domain: neighbours on one domain must not block each other.
    $lock = 'nalert-proof:' . substr($identity, 0, 51);
    $acquire = $db->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lock]);
    if ((int)$acquire->fetchColumn() !== 1) {
        return false;
    }
    try {
        $nonce = bin2hex(random_bytes(32));
        $challenge ??= 'na_fetch_reporting_proof';
        $proof = $challenge($siteUrl, $key, $nonce);
        if (!is_string($proof) || !preg_match('/\A[0-9a-f]{128}\z/', $proof)
            || !sodium_crypto_sign_verify_detached(
                hex2bin($proof), "SnapSmack Network Alert enrollment v1\n{$nonce}\n{$key}\n{$siteUrl}", hex2bin($key)
            )) {
            return false;
        }
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    }
    na_store_reporting_key($db, 0, $siteUrl, $key, $before);
    return true;
}

/**
 * Bound the stored fields without changing signed bytes. Older senders use
 * plain paths, while current senders include a path and a status per file.
 */
function na_prepare_receipt(array $report, string $requestIp): ?array {
    $text = static fn($value, int $limit): string =>
        is_string($value) ? mb_strcut(trim($value), 0, $limit, 'UTF-8') : '';
    $siteName = $text($report['site_name'] ?? null, 255);
    $siteUrl = $text($report['site_url'] ?? null, 500);
    $fileList = $report['affected_files'] ?? null;
    $files = [];
    foreach (is_array($fileList) ? array_slice($fileList, 0, 200) : [] as $file) {
        if (is_array($file)) {
            $path = $text($file['path'] ?? null, 500);
            if ($path !== '') {
                $files[] = ['path' => $path, 'status' => $text($file['status'] ?? null, 24)];
            }
        } elseif ($text($file, 500) !== '') {
            $files[] = $text($file, 500);
        }
    }
    if ($siteName === '' && $siteUrl === '' && !$files) {
        return null;
    }
    $hashList = $report['file_hashes'] ?? null;
    $hashes = [];
    foreach (is_array($hashList) ? array_slice($hashList, 0, 200, true) : [] as $path => $value) {
        if (is_string($value)) {
            $hashes[$text((string)$path, 500)] = $text($value, 128);
        }
    }
    return [
        'site_name' => $siteName,
        'site_url' => $siteUrl,
        'request_ip' => $requestIp,
        'affected_files' => $files ? json_encode($files, JSON_THROW_ON_ERROR) : null,
        'file_hashes' => $hashes ? json_encode($hashes, JSON_THROW_ON_ERROR) : null,
        'file_count' => count($files),
    ];
}

class NetworkAlertUnsignedRateLimit extends RuntimeException {}

/**
 * Keep the receipt and replay record durable even if writing an alert fails.
 * A deadlock can abort the entire transaction, in which case the caller
 * returns an explicit storage failure to the sender.
 */
function na_receive_report(PDO $db, string $payload, array $report, string $signature, array $receipt): void {
    $arrival = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true)))
        ->format('Y-m-d H:i:s.u');
    $unsignedSource = null;
    $db->beginTransaction();
    try {
        $stored = na_store_report($db, $payload, $report, $signature, $receipt, $arrival, $unsignedSource);
        if ($stored['verified']) {
            $db->exec('SAVEPOINT network_alert_reaction');
            try {
                na_queue_automatic_clear($db, $stored['receipt_id']);
                na_queue_verified_alert($db);
            } catch (Throwable $error) {
                if (!$db->inTransaction()) {
                    throw $error;
                }
                $db->exec('ROLLBACK TO SAVEPOINT network_alert_reaction');
                error_log('Network Alert: verified receipt saved, but the alert reaction could not be queued.');
            }
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    } finally {
        if ($unsignedSource !== null) {
            $db->prepare("DO RELEASE_LOCK(SHA2(CONCAT('snap-network-report:', DATABASE(), ':', ?), 256))")
                ->execute([$unsignedSource]);
        }
    }
}

/**
 * Record ordinary, unverified and replayed receipts as well as verified reports.
 * The caller supplies validated receipt fields and holds an open transaction.
 *
 * @return array{receipt_id:int,verified:bool}
 */
function na_store_report(
    PDO $db,
    string $payload,
    array $report,
    string $signature,
    array $receipt,
    string $arrival,
    ?string &$unsignedSource
): array {
    if (!$db->inTransaction()) {
        throw new LogicException('Report authorization and storage must share a transaction.');
    }
    $id = $report['report_id'] ?? null;
    $id = is_string($id) && preg_match('/\A[0-9a-f]{32}\z/', $id) ? $id : null;
    $detection = $report['detected_at'] ?? null;
    $detection = is_string($detection) ? mb_strcut($detection, 0, 64, 'UTF-8') : null;
    $status = $signature === '' ? 'unsigned' : 'unverified';
    $site = null;
    $url = $report['site_url'] ?? null;

    if ($signature !== '' && $id !== null && is_string($url) && strlen($url) <= 500
        && preg_match('/\A[\x21-\x7e]+\z/', $url)) {
        $lookup = $db->prepare(
            'SELECT id, site_url, public_key, key_epoch, revoked_at
             FROM sc_network_alert_reporting_sites WHERE site_url = ? FOR UPDATE'
        );
        $lookup->execute([$url]);
        $candidate = $lookup->fetch(PDO::FETCH_ASSOC);
        if ($candidate && na_verify_report($payload, $report, $signature, $candidate)) {
            $site = $candidate;
            $seen = $db->prepare(
                'SELECT 1 FROM sc_network_alert_report_votes WHERE site_id = ? AND report_id = ? FOR UPDATE'
            );
            $seen->execute([$site['id'], $id]);
            $status = $seen->fetchColumn() === false ? 'verified' : 'replay';
            if ($status === 'verified') {
                // Give owner clears and verified arrivals one ordering across both routes.
                na_lock_alert_control($db);
            }
        }
    }

    if ($site === null) {
        // Serialize only unauthenticated writes from the same source on both routes.
        $source = $receipt['request_ip'];
        $lock = $db->prepare("SELECT GET_LOCK(SHA2(CONCAT('snap-network-report:', DATABASE(), ':', ?), 256), 2)");
        $lock->execute([$source]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new RuntimeException('Could not lock the unsigned report source.');
        }
        $unsignedSource = $source;
        $recent = $db->prepare(
            "SELECT COUNT(*) FROM sc_network_alert_reports
             WHERE request_ip = ? AND received_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)
               AND receipt_status IN ('unsigned', 'unverified')"
        );
        $recent->execute([$source]);
        if ((int)$recent->fetchColumn() >= 3) {
            throw new NetworkAlertUnsignedRateLimit();
        }
    }

    $db->prepare(
        'INSERT INTO sc_network_alert_reports
            (site_name, site_url, request_ip, affected_files, file_hashes, file_count,
             reported_at, arrival_utc, receipt_status, report_id, reporting_site_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $receipt['site_name'], $receipt['site_url'], $receipt['request_ip'], $receipt['affected_files'],
        $receipt['file_hashes'], $receipt['file_count'], $detection, $arrival, $status, $id, $site['id'] ?? null,
    ]);
    $receiptId = (int)$db->lastInsertId();

    if ($status === 'verified') {
        $db->prepare(
            'INSERT INTO sc_network_alert_report_votes (site_id, report_id, key_epoch, receipt_id, arrived_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$site['id'], $id, $site['key_epoch'], $receiptId, $arrival]);
    }
    return ['receipt_id' => $receiptId, 'verified' => $status === 'verified'];
}

function na_preferred_settings(): array {
    return [
        'slow_threshold' => 2,
        'fast_threshold' => 5,
        'window_minutes' => 120,
        'repeat_minutes' => 0,
        'owner_weighting' => 0,
        'auto_clear_hours' => 24,
    ];
}

function na_lock_alert_control(PDO $db): array {
    $db->exec('INSERT INTO sc_network_alert_control (id) VALUES (1) ON DUPLICATE KEY UPDATE id = id');
    $row = $db->query('SELECT * FROM sc_network_alert_control WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new RuntimeException('Alert control row is unavailable.');
    }
    return $row;
}

/**
 * Copy and remove only the same locked receipt IDs. A failed copy keeps the
 * complete batch in the recent table and leaves an owner-visible warning.
 */
function na_archive_old_receipts(PDO $db): int {
    $columns = 'id, site_name, site_url, request_ip, affected_files, file_hashes, file_count,
                received_at, reviewed, reported_at, arrival_utc, receipt_status, report_id, reporting_site_id';
    $db->beginTransaction();
    try {
        $ids = $db->query(
            'SELECT id FROM sc_network_alert_reports
             WHERE received_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 90 DAY)
             ORDER BY received_at, id LIMIT 250 FOR UPDATE'
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($ids) {
            $slots = implode(',', array_fill(0, count($ids), '?'));
            $copy = $db->prepare(
                "INSERT INTO sc_network_alert_receipt_archive ({$columns})
                 SELECT {$columns} FROM sc_network_alert_reports WHERE id IN ({$slots})"
            );
            $copy->execute($ids);
            if ($copy->rowCount() !== count($ids)) {
                throw new RuntimeException('Receipt archive copy count does not match.');
            }
            $db->prepare("DELETE FROM sc_network_alert_reports WHERE id IN ({$slots})")->execute($ids);
        }
        $db->exec(
            "INSERT INTO sc_network_alert_archive_state (id, last_run_at, last_error)
             VALUES (1, UTC_TIMESTAMP(6), '')
             ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), last_error = ''"
        );
        $db->commit();
        return count($ids);
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Network Alert: receipt archive failed. Source receipts were retained.');
        try {
            $db->exec(
                "INSERT INTO sc_network_alert_archive_state (id, last_run_at, last_error)
                 VALUES (1, UTC_TIMESTAMP(6), 'Archiving failed. Source receipts were retained.')
                 ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at), last_error = VALUES(last_error)"
            );
        } catch (PDOException $statusError) {
            error_log('Network Alert: could not save archive failure status.');
        }
        throw $error;
    }
}

function na_alert_control(PDO $db): array {
    return $db->query('SELECT * FROM sc_network_alert_control WHERE id = 1')->fetch(PDO::FETCH_ASSOC)
        ?: na_preferred_settings() + ['cleared_through_receipt' => 0, 'cleared_at' => null, 'last_reaction_at' => null];
}

function na_recent_verified_sites(PDO $db, array $settings): array {
    $query = $db->prepare(
        'SELECT s.id, s.site_url, COUNT(*) AS reports, MAX(v.arrived_at) AS last_arrival, MAX(v.receipt_id) AS last_receipt
         FROM sc_network_alert_report_votes v
         JOIN sc_network_alert_reporting_sites s ON s.id = v.site_id AND s.key_epoch = v.key_epoch
         WHERE s.revoked_at IS NULL AND v.receipt_id > ?
           AND (? IS NULL OR v.arrived_at > ?)
           AND v.arrived_at >= DATE_SUB(UTC_TIMESTAMP(6), INTERVAL ? MINUTE)
         GROUP BY s.id, s.site_url ORDER BY last_arrival DESC, s.id'
    );
    $query->execute([
        (int)$settings['cleared_through_receipt'], $settings['cleared_at'], $settings['cleared_at'],
        (int)$settings['window_minutes'],
    ]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function na_save_alert_settings(PDO $db, int $actorId, array $submitted): void {
    $settings = [];
    foreach (na_preferred_settings() as $field => $default) {
        $input = $submitted[$field] ?? ($field === 'auto_clear_hours' ? $default : null);
        $value = filter_var($input, FILTER_VALIDATE_INT);
        if ($value === false || $value < 0 || $value > 2147483647) {
            throw new InvalidArgumentException('Enter a valid whole number for each setting.');
        }
        $settings[$field] = $value;
    }
    if ($settings['slow_threshold'] < 1 || $settings['fast_threshold'] <= $settings['slow_threshold']
        || $settings['window_minutes'] < 1 || $settings['auto_clear_hours'] < 1 || $settings['owner_weighting'] !== 0) {
        throw new InvalidArgumentException('Fast must exceed slow. The voting and clear windows must be positive. Owner weighting is unavailable.');
    }
    $db->beginTransaction();
    try {
        $current = na_lock_alert_control($db);
        $before = array_map('intval', array_intersect_key($current, $settings));
        if ($before !== $settings) {
            $db->prepare(
                'UPDATE sc_network_alert_control
                 SET slow_threshold = ?, fast_threshold = ?, window_minutes = ?, repeat_minutes = ?, owner_weighting = ?, auto_clear_hours = ?
                 WHERE id = 1'
            )->execute(array_values($settings));
            $db->prepare(
                'INSERT INTO sc_network_alert_settings_history (actor_id, changed_at, old_values, new_values)
                 VALUES (?, UTC_TIMESTAMP(6), ?, ?)'
            )->execute([$actorId, json_encode($before, JSON_THROW_ON_ERROR), json_encode($settings, JSON_THROW_ON_ERROR)]);
        }
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function na_enqueue_alert(PDO $db, string $level, string $message, string $since, bool $manualClear = false): void {
    $db->prepare(
        'INSERT INTO sc_network_alert_outbox (delivery_key, delivery_mode, level, message, central_since, queued_at)
         VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6))'
    )->execute([bin2hex(random_bytes(32)), $manualClear ? 'manual_clear' : 'automatic', $level, $message, $since]);
}

function na_supersede_pending_alerts(PDO $db, string $reason): void {
    $db->prepare(
        'UPDATE sc_network_alert_outbox SET finished_at = UTC_TIMESTAMP(6), finish_reason = ?
         WHERE finished_at IS NULL'
    )->execute([$reason]);
}

function na_automatic_yellow_message(int $count, int $minutes): string {
    $window = $minutes % 3 === 0 ? rtrim(rtrim(number_format($minutes / 60, 2, '.', ''), '0'), '.') : "{$minutes}/60";
    return "YELLOW ALERT. SMACK CENTRAL raised this alert automatically. {$count} SNAPSMACK sites reported changed files in the last {$window} hours. "
        . 'Nobody has reviewed these reports. We do not know if your site is affected. Please check your site now.';
}

function na_manual_alert_message(string $level, string $reason): string {
    $prefix = $level === 'green'
        ? 'Yellow Alert cleared by the SMACK CENTRAL administrator.'
        : 'YELLOW ALERT. Raised by the SMACK CENTRAL administrator.';
    $reason = trim($reason);
    return $reason === '' ? $prefix : $prefix . ' ' . mb_strcut($reason, 0, 499 - strlen($prefix), 'UTF-8');
}

/** Called inside the same transaction that records a new verified vote. */
function na_queue_verified_alert(PDO $db): ?string {
    $settings = na_lock_alert_control($db);
    $state = $db->query('SELECT level, message, set_at, set_by FROM sc_network_alert_state WHERE id = 1 FOR UPDATE')
        ->fetch(PDO::FETCH_ASSOC);
    if (!$state) {
        throw new RuntimeException('Network Alert state is unavailable.');
    }
    $sites = na_recent_verified_sites($db, $settings);
    if ($state['level'] === 'green' && $state['set_by'] === 'auto'
        && max([0, ...array_column($sites, 'last_receipt')]) <= (int)$settings['auto_cleared_through_receipt']) {
        return null;
    }
    $elapsed = 0;
    if ($settings['last_reaction_at'] !== null) {
        $clock = $db->prepare('SELECT TIMESTAMPDIFF(MINUTE, ?, UTC_TIMESTAMP(6))');
        $clock->execute([$settings['last_reaction_at']]);
        $elapsed = (int)$clock->fetchColumn();
    }
    $level = na_report_reaction($state['level'], count($sites), $settings, $elapsed);
    if ($level === null) {
        return null;
    }
    if ($level === $state['level']) {
        // Missing receivers can keep retrying without suppressing a configured repeat.
        $pending = $db->prepare(
            "SELECT 1 FROM sc_network_alert_outbox o
             WHERE o.level = ? AND o.finished_at IS NULL AND NOT EXISTS (
                 SELECT 1 FROM sc_network_alert_delivery_history d
                 WHERE d.delivery_key = o.delivery_key AND d.outcome = 'delivered' AND d.subscriber_id IS NOT NULL
             ) LIMIT 1"
        );
        $pending->execute([$level]);
        if ($pending->fetchColumn()) {
            return null;
        }
    }

    $message = $state['message'];
    $since = (string)$state['set_at'];
    if ($level !== $state['level']) {
        $message = na_automatic_yellow_message(count($sites), (int)$settings['window_minutes']);
        na_start_yellow_clock($db, $state);
        $db->prepare(
            "UPDATE sc_network_alert_state SET level = ?, message = ?, set_by = 'auto',
             set_at = CURRENT_TIMESTAMP WHERE id = 1"
        )->execute([$level, $message]);
        $since = (string)$db->query('SELECT set_at FROM sc_network_alert_state WHERE id = 1')->fetchColumn();
        na_supersede_pending_alerts($db, 'superseded_by_newer_level');
    } elseif ($state['set_by'] === 'auto') {
        $message = na_automatic_yellow_message(count($sites), (int)$settings['window_minutes']);
        $db->prepare('UPDATE sc_network_alert_state SET message = ?, set_at = set_at WHERE id = 1')->execute([$message]);
    }
    na_enqueue_alert($db, $level, $message, $since);
    $db->exec('UPDATE sc_network_alert_control SET last_reaction_at = UTC_TIMESTAMP(6) WHERE id = 1');
    return $level;
}

/** A Green starts a fresh voting window while preserving every stored receipt. */
function na_clear_voting_window(PDO $db): void {
    $db->exec(
        'UPDATE sc_network_alert_control SET last_reaction_at = NULL, yellow_started_at = NULL,
         auto_cleared_through_receipt = 0, cleared_at = UTC_TIMESTAMP(6),
         cleared_through_receipt = (SELECT COALESCE(MAX(receipt_id), 0) FROM sc_network_alert_report_votes)
         WHERE id = 1'
    );
}

/** Keep the original Yellow start even if the warning changes severity. */
function na_start_yellow_clock(PDO $db, array $state): void {
    if ($state['level'] === 'green') {
        $db->exec('UPDATE sc_network_alert_control SET yellow_started_at = CURRENT_TIMESTAMP WHERE id = 1');
    } else {
        $db->prepare(
            'UPDATE sc_network_alert_control SET yellow_started_at = COALESCE(yellow_started_at, ?) WHERE id = 1'
        )->execute([$state['set_at']]);
    }
}

/** Evaluated under the same control lock taken by verified report intake. */
function na_queue_automatic_clear(PDO $db, ?int $newReceiptId = null): bool {
    $settings = na_lock_alert_control($db);
    $check = $db->prepare(
        'SELECT level, UNIX_TIMESTAMP() - UNIX_TIMESTAMP(COALESCE(?, set_at)) AS age_seconds
         FROM sc_network_alert_state WHERE id = 1 FOR UPDATE'
    );
    $check->execute([$settings['yellow_started_at']]);
    $alert = $check->fetch(PDO::FETCH_ASSOC);
    $hours = (int)$settings['auto_clear_hours'];
    if (!$alert || $alert['level'] === 'green' || (int)$alert['age_seconds'] < 3600 * $hours) {
        return false;
    }

    $message = "Yellow Alert cleared automatically. {$hours} hours since the alert was raised. Nobody reviewed the original reports. "
        . 'If you found a problem on your own site, it still needs fixing.';
    $db->prepare(
        "UPDATE sc_network_alert_state SET level = 'green', message = ?, set_by = 'auto',
         set_at = CURRENT_TIMESTAMP WHERE id = 1"
    )->execute([$message]);
    $when = (string)$db->query('SELECT set_at FROM sc_network_alert_state WHERE id = 1')->fetchColumn();
    // Keep the still-current votes for a fresh warning. A worker tick alone
    // must not raise the same warning again without a new verified receipt.
    $db->prepare(
        'UPDATE sc_network_alert_control SET last_reaction_at = NULL, yellow_started_at = NULL,
         auto_cleared_through_receipt = (
             SELECT COALESCE(MAX(receipt_id), 0) FROM sc_network_alert_report_votes
             WHERE (? IS NULL OR receipt_id < ?)
         ) WHERE id = 1'
    )->execute([$newReceiptId, $newReceiptId]);
    na_supersede_pending_alerts($db, 'superseded_by_automatic_clear');
    na_enqueue_alert($db, 'green', $message, $when);
    return true;
}

/**
 * Clear the voting window on a manual Green without deleting received evidence.
 * A queued manual Green takes effect immediately and keeps its manual recipients.
 */
function na_set_manual_alert(PDO $db, string $level, string $message, bool $queueClear = false): string {
    $db->beginTransaction();
    try {
        na_lock_alert_control($db);
        if ($level !== 'green') {
            $state = $db->query('SELECT level, set_at FROM sc_network_alert_state WHERE id = 1 FOR UPDATE')
                ->fetch(PDO::FETCH_ASSOC);
            na_start_yellow_clock($db, $state);
        }
        $db->prepare(
            "UPDATE sc_network_alert_state SET level = ?, message = ?, set_by = 'manual',
             set_at = CURRENT_TIMESTAMP WHERE id = 1"
        )->execute([$level, $message]);
        if ($level === 'green') {
            na_clear_voting_window($db);
        } else {
            $db->exec('UPDATE sc_network_alert_control SET last_reaction_at = UTC_TIMESTAMP(6) WHERE id = 1');
        }
        na_supersede_pending_alerts($db, $level === 'green' ? 'superseded_by_manual_clear' : 'superseded_by_manual_level');
        $since = (string)$db->query('SELECT set_at FROM sc_network_alert_state WHERE id = 1')->fetchColumn();
        if ($level === 'green' && $queueClear) {
            na_enqueue_alert($db, $level, $message, $since, true);
        }
        $db->commit();
        return $since;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

/**
 * Preserve the existing progression and the manual clear behavior.
 * Repeats are evaluated only for a current Yellow level still warranted by reports.
 */
function na_report_reaction(string $currentLevel, int $verifiedSites, array $settings, int $elapsedMinutes): ?string {
    $desired = 'green';
    if ($verifiedSites >= $settings['fast_threshold']) {
        $desired = 'yellow_fast';
    } elseif ($verifiedSites >= $settings['slow_threshold']) {
        $desired = 'yellow_slow';
    }
    if ($desired === 'green') {
        return null;
    }
    if ($currentLevel === 'green' || ($currentLevel === 'yellow_slow' && $desired === 'yellow_fast')) {
        return $desired;
    }
    if ($currentLevel === $desired && $settings['repeat_minutes'] > 0
        && $elapsedMinutes >= $settings['repeat_minutes']) {
        return $desired;
    }
    return null;
}

// ===== SNAPSMACK EOF =====
