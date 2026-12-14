<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

final class NetworkAlertIdentityRevoked extends DomainException {}

/** Legacy clients can refresh an existing subscription using its current token. */
function na_refresh_push_registration(PDO $db, string $siteUrl, string $token): bool {
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT id, push_token FROM sc_push_subscribers WHERE site_url = ? FOR UPDATE');
        $find->execute([$siteUrl]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        $match = $row && hash_equals($row['push_token'], $token);
        if ($match) {
            $db->prepare('UPDATE sc_push_subscribers SET push_failures = 0 WHERE id = ?')->execute([$row['id']]);
        }
        $db->commit();
        return $match;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

/** Preserve the existing roster while an updated install proves its current subscription. */
function na_register_verified_push(PDO $db, array $payload, ?callable $challenge = null): bool {
    $siteUrl = $payload['site_url'] ?? null;
    $key = $payload['key'] ?? null;
    $token = $payload['push_token'] ?? null;
    $name = $payload['site_name'] ?? '';
    $uid = $payload['uid'] ?? '';
    if (!is_string($siteUrl) || !is_string($key) || !preg_match('/\A[0-9a-f]{64}\z/', $key)
        || !is_string($token) || !preg_match('/\A[0-9a-f]{64}\z/', $token)
        || !is_string($name) || !is_string($uid) || !preg_match('/\A[0-9a-f]{0,32}\z/', $uid)
        || !function_exists('sodium_crypto_sign_verify_detached')) {
        return false;
    }
    $identity = na_reporting_identity($siteUrl);
    $site = na_reporting_site($db, $identity);
    $base = rtrim($siteUrl, '/');
    $pushUrl = $base . '/network-alert-push.php';
    if (!$site || $site['site_url'] !== $siteUrl || $site['public_key'] !== $key
        || na_registered_push_host($base, $pushUrl) === null) {
        return false;
    }

    if ($site['revoked_at'] !== null) {
        throw new NetworkAlertIdentityRevoked('Smack Central has revoked this site identity.');
    }

    $find = $db->prepare('SELECT id, site_url, push_token FROM sc_push_subscribers WHERE site_url = ?');
    $find->execute([$base]);
    $before = $find->fetch(PDO::FETCH_ASSOC);
    $nonce = bin2hex(random_bytes(32));
    $name = mb_strcut($name, 0, 255, 'UTF-8');
    $registrationHash = hash('sha256', json_encode([$uid, $name, $token], JSON_THROW_ON_ERROR));
    $challenge ??= 'na_fetch_reporting_proof';
    $proof = $challenge($siteUrl, $key, $nonce, $registrationHash);
    if (!is_string($proof) || !preg_match('/\A[0-9a-f]{128}\z/', $proof) || !sodium_crypto_sign_verify_detached(
        hex2bin($proof), "SnapSmack Network Alert push registration v1\n{$nonce}\n{$key}\n{$siteUrl}\n{$registrationHash}", hex2bin($key)
    )) {
        return false;
    }

    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT * FROM sc_network_alert_reporting_sites WHERE site_identity = ? FOR UPDATE');
        $find->execute([$identity]);
        $current = $find->fetch(PDO::FETCH_ASSOC);
        if (!$current || $current['key_epoch'] !== $site['key_epoch'] || $current['revoked_at'] !== null) {
            $db->rollBack();
            return false;
        }
        $find = $db->prepare('SELECT id, site_url, push_token FROM sc_push_subscribers WHERE site_url = ? FOR UPDATE');
        $find->execute([$base]);
        $existing = $find->fetch(PDO::FETCH_ASSOC);
        if ($existing !== $before || ($existing && na_reporting_identity($existing['site_url']) !== $identity)) {
            $db->rollBack();
            return false;
        }
        if ($existing) {
            $db->prepare(
                'UPDATE sc_push_subscribers SET uid = ?, site_name = ?, push_token = ?, push_url = ?,
                 push_failures = 0 WHERE id = ?'
            )->execute([$uid, $name, $token, $pushUrl, $existing['id']]);
        } else {
            $db->prepare(
                'INSERT INTO sc_push_subscribers (uid, site_url, site_name, push_token, push_url) VALUES (?, ?, ?, ?, ?)'
            )->execute([$uid, $base, $name, $token, $pushUrl]);
        }
        $db->commit();
        return true;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

// ===== SNAPSMACK EOF =====
