<?php
/**
 * SNAPSMACK - per-address cap on password-reset and verification mail
 *
 * SS-1105. Every throttle on a route that sends mail was keyed on the client IP
 * and the action, never on the address the mail goes to. So nothing limited
 * how many reset or verification emails ONE address received: anyone could
 * use the site to send a third party a lot of mail, a little at a time from
 * many sources.
 *
 * SEAN'S RULING, 28 December 2026: "yes" to a cap of 3 password-reset or
 * verification emails per address per hour, with password recovery still
 * working if the limiter itself fails.
 *
 * WHAT THIS DOES:
 *   - One count per address, across admin password reset, community password
 *     reset and community verification together. Three mails in an hour, then
 *     nothing more to that address until the hour since its first mail ends.
 *   - The address is never stored. The row key is a SHA-256 prefix of the
 *     lower-cased address, in the existing snap_rate_limits table; the
 *     table's daily cleanup removes old rows as it already does.
 *   - IF THE LIMITER FAILS (table missing, database error), the mail is
 *     allowed. Failing closed would lock an owner out of their own recovery
 *     route; the ruling chose recovery. The failure is logged.
 *
 * WHAT IT DOES NOT DO: the page still answers every request the same way,
 * whether the address exists, whether a mail went out, or whether the cap
 * held it back, so the cap tells nobody anything about an address.
 *
 * KNOWN TRADE-OFF, stated so nobody re-finds it: anyone who knows an address
 * can spend its three for the hour, and its owner then waits up to an hour
 * for their own reset. That is the cost of any per-address cap; the IP limits
 * on each route still apply on top.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

const SNAP_MAIL_PER_ADDRESS_PER_HOUR = 3;

/** The snap_rate_limits key for an address: never the address itself. */
function snap_mail_address_key(string $email): string
{
    return 'm:' . substr(hash('sha256', strtolower(trim($email))), 0, 40);
}

/**
 * Count one mail to $email and say whether it may be sent.
 *
 * Call it only when a mail is about to go to a real recipient, so requests
 * for unknown addresses spend nothing. True: send it. False: the address has
 * had its three this hour; send nothing and answer the page as usual.
 */
function snap_mail_address_allowed(PDO $pdo, string $email): bool
{
    $key = snap_mail_address_key($email);
    try {
        // One statement, so two requests at once cannot both read "2" and
        // both send. The window is the hour since this address's first mail;
        // an older window starts again at 1. MySQL assigns left to right, so
        // count is decided on the OLD window_start before window_start moves.
        $pdo->prepare("
            INSERT INTO snap_rate_limits (ip, action, count, window_start)
            VALUES (?, 'mail_to_address', 1, NOW())
            ON DUPLICATE KEY UPDATE
                count        = IF(window_start < DATE_SUB(NOW(), INTERVAL 1 HOUR), 1, count + 1),
                window_start = IF(window_start < DATE_SUB(NOW(), INTERVAL 1 HOUR), NOW(), window_start)
        ")->execute([$key]);
        $stmt = $pdo->prepare("SELECT count FROM snap_rate_limits WHERE ip = ? AND action = 'mail_to_address' LIMIT 1");
        $stmt->execute([$key]);
        $count = $stmt->fetchColumn();
        if ($count === false) {
            throw new RuntimeException('the counted row was not found');
        }
        return (int)$count <= SNAP_MAIL_PER_ADDRESS_PER_HOUR;
    } catch (Throwable $e) {
        error_log('SnapSmack mail-per-address limiter unavailable, mail allowed (SS-1105 ruling): ' . $e->getMessage());
        return true;
    }
}
// ===== SNAPSMACK EOF =====
