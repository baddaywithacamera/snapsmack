<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

// ─────────────────────────────────────────────────────────────────────────────
// SECAUDIT 047 — BRUTE-FORCE LOCKOUT FOR THE HUB LOGIN
// The hub (Smack Central) controls the whole fleet, so an unthrottled
// password-guessing endpoint here is a fleet-wide compromise risk — exactly the
// protection the CMS login already has, applied to the higher-value target.
// Self-contained on the hub DB, keyed by REMOTE_ADDR (the hub is reached
// directly, so X-Forwarded-For is not trusted — matches sc-network-api.php).
// 5 failures / 15-minute window → 15-minute lockout.
// ─────────────────────────────────────────────────────────────────────────────
function sc_login_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}
function sc_login_ensure_table(PDO $db): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS sc_login_attempts (
                ip VARCHAR(45) NOT NULL PRIMARY KEY,
                attempts INT UNSIGNED NOT NULL DEFAULT 0,
                window_start DATETIME NOT NULL,
                locked_until DATETIME NULL
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (\Throwable $e) { /* best-effort — never block login on a DDL hiccup */ }
}
function sc_login_is_locked(PDO $db, string $ip): bool {
    sc_login_ensure_table($db);
    try {
        // The database wrote locked_until with its own clock, so it also reads
        // it. PHP may be set to another time zone. (SS-2228)
        $s = $db->prepare("SELECT 1 FROM sc_login_attempts WHERE ip = ? AND locked_until > NOW() LIMIT 1");
        $s->execute([$ip]);
        return (bool)$s->fetchColumn();
    } catch (\Throwable $e) { return false; }
}
function sc_login_record_failure(PDO $db, string $ip): void {
    sc_login_ensure_table($db);
    try {
        $db->prepare(
            "INSERT INTO sc_login_attempts (ip, attempts, window_start)
             VALUES (?, 1, NOW())
             ON DUPLICATE KEY UPDATE
               attempts     = IF(window_start < DATE_SUB(NOW(), INTERVAL 15 MINUTE), 1, attempts + 1),
               window_start = IF(window_start < DATE_SUB(NOW(), INTERVAL 15 MINUTE), NOW(), window_start)"
        )->execute([$ip]);
        $db->prepare(
            "UPDATE sc_login_attempts
                SET locked_until = DATE_ADD(NOW(), INTERVAL 15 MINUTE)
              WHERE ip = ? AND attempts >= 5"
        )->execute([$ip]);
    } catch (\Throwable $e) { /* best-effort */ }
}
function sc_login_clear(PDO $db, string $ip): void {
    try { $db->prepare("DELETE FROM sc_login_attempts WHERE ip = ?")->execute([$ip]); }
    catch (\Throwable $e) { /* best-effort */ }
}

// ===== SNAPSMACK EOF =====
