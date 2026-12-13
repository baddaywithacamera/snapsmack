<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

// Central ships independently. The bundled library is byte-identical to core/totp.php.
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/sc-login-guard.php';

function sc_totp_stepup(PDO $db, int $adminId, string $password, string $code): bool {
    $ip = sc_login_ip();
    if (sc_login_is_locked($db, $ip)) {
        return false;
    }
    $lookup = $db->prepare('SELECT password_hash FROM sc_admin_users WHERE id = ?');
    $lookup->execute([$adminId]);
    if (password_verify($password, (string)$lookup->fetchColumn()) && sc_totp_consume($db, $adminId, $code)) {
        sc_login_clear($db, $ip);
        return true;
    }
    sc_login_record_failure($db, $ip);
    return false;
}

function sc_totp_is_enrolled(PDO $db, int $adminId): bool {
    $lookup = $db->prepare('SELECT 1 FROM sc_admin_totp WHERE admin_id = ?');
    $lookup->execute([$adminId]);
    return $lookup->fetchColumn() !== false;
}

/**
 * After a fresh password check, prove the authenticator works before enabling it.
 * The seed is pending in the owner's server session until this point.
 */
function sc_totp_enroll(PDO $db, int $adminId, string $secret, string $code): ?array {
    if ($adminId <= 0 || !preg_match('/\A[A-Z2-7]{20}\z/', $secret)) {
        return null;
    }
    $step = totp_matching_step($secret, $code);
    if ($step === null || sc_totp_is_enrolled($db, $adminId)) {
        return null;
    }
    $codes = totp_generate_recovery_codes();
    try {
        $db->prepare(
            'INSERT INTO sc_admin_totp (admin_id, secret, recovery_codes, last_step, enrolled_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6))'
        )->execute([$adminId, $secret, json_encode($codes['hashed'], JSON_THROW_ON_ERROR), $step]);
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) === 1062) {
            return null;
        }
        throw $error;
    }
    return $codes['plain'];
}

/**
 * Consume an accepted factor while holding the account row lock. Recovery
 * codes are permitted for login only. Configure and enroll with live TOTP.
 */
function sc_totp_consume(PDO $db, int $adminId, string $code, bool $allowRecovery = false): bool {
    $submitted = strtoupper(preg_replace('/\s+/', '', $code));
    $isRecovery = $allowRecovery && preg_match('/\A[0-9A-F]{8}-[0-9A-F]{8}\z/', $submitted);
    if (!$isRecovery && !preg_match('/\A[0-9]{6}\z/', $submitted)) {
        return false;
    }
    $db->beginTransaction();
    try {
        $lookup = $db->prepare('SELECT secret, recovery_codes, last_step FROM sc_admin_totp WHERE admin_id = ? FOR UPDATE');
        $lookup->execute([$adminId]);
        $account = $lookup->fetch(PDO::FETCH_ASSOC);
        $accepted = false;
        if ($account && $isRecovery) {
            $codes = json_decode($account['recovery_codes'], true) ?? [];
            $index = totp_verify_recovery($submitted, $codes);
            if ($index >= 0) {
                unset($codes[$index]);
                $db->prepare('UPDATE sc_admin_totp SET recovery_codes = ? WHERE admin_id = ?')
                    ->execute([json_encode(array_values($codes), JSON_THROW_ON_ERROR), $adminId]);
                $accepted = true;
            }
        } elseif ($account) {
            $step = totp_matching_step($account['secret'], $submitted);
            if ($step !== null && $step > (int)$account['last_step']) {
                $db->prepare('UPDATE sc_admin_totp SET last_step = ? WHERE admin_id = ?')
                    ->execute([$step, $adminId]);
                $accepted = true;
            }
        }
        $db->commit();
        return $accepted;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

// ===== SNAPSMACK EOF =====
