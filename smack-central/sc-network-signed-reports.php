<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/**
 * Authenticate the exact request bytes using the active owner-approved key.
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

/**
 * Record ordinary, unverified and replayed receipts as well as verified reports.
 * The caller supplies validated receipt fields and holds an open transaction.
 *
 * @return array{receipt_id:int,verified:bool}
 */
function na_store_report(PDO $db, string $payload, array $report, string $signature, array $receipt): array {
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
        }
    }

    $db->prepare(
        'INSERT INTO sc_network_alert_reports
            (site_name, site_url, request_ip, affected_files, file_hashes, file_count,
             reported_at, receipt_status, report_id, reporting_site_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $receipt['site_name'], $receipt['site_url'], $receipt['request_ip'], $receipt['affected_files'],
        $receipt['file_hashes'], $receipt['file_count'], $detection, $status, $id, $site['id'] ?? null,
    ]);
    $receiptId = (int)$db->lastInsertId();

    if ($status === 'verified') {
        $db->prepare(
            'INSERT INTO sc_network_alert_report_votes (site_id, report_id, key_epoch, receipt_id, arrived_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6))'
        )->execute([$site['id'], $id, $site['key_epoch'], $receiptId]);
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
    ];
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
