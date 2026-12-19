<?php
/**
 * SNAPSMACK - The hub's list of blogs still waiting for the fleet login address (SS-2070)
 *
 * When a rotation leaves a blog on its old address (offline, not ticked, or
 * refused), the hub records it here, stamped with the rotation it missed, so
 * Fleet Settings can send the current address to it later. Two requests can
 * run at once (two tabs, two admins), so every change to the list is made
 * while holding the rows it depends on, and a send re-checks the blog's own
 * connection record before each request.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/login-address.php';

/** The hub's current rotation: when it was saved, and which address (hashed). */
function fleet_settings_rotation_id(array $ls): array {
    return [(string)($ls['fleet_login_set_at'] ?? ''), hash('sha256', snapsmack_login_slug($ls))];
}

/**
 * Change the stored pending-blog list without undoing another writer's change.
 * $change gets the list as stored NOW and the hub's current settings, and
 * returns the new list, or null to leave it alone.
 *
 * The read, the decision and the write happen while this request holds the
 * rows they depend on: the hub's address, its rotation time and the list
 * itself, locked in that order (the same order the hub's own rotation save
 * takes them). A rotation cannot be saved, and no other writer can change the
 * list, between the read and the write. The lock is taken by a no-op UPDATE,
 * which locks the rows on MySQL/InnoDB and takes the write lock on sqlite, so
 * one code path serves both. A lock conflict (deadlock, busy) rolls back and
 * tries again. Returns true when written (or nothing needed writing), null
 * when $change left it alone, false when it could not be written (logged,
 * without the list). It refuses to run inside a caller's transaction.
 */
function fleet_settings_update_pending(PDO $pdo, callable $change): ?bool {
    // Never inside a caller's transaction: starting one would fail, and the
    // retry would roll back the CALLER's work.
    if ($pdo->inTransaction()) {
        error_log('SNAPSMACK SS-2070: pending-blog list not changed: called inside an open transaction');
        return false;
    }
    for ($attempt = 0; $attempt < 8; ++$attempt) {
        try {
            $exists = $pdo->prepare("SELECT COUNT(*) FROM snap_settings WHERE setting_key = 'fleet_login_pending_spokes'");
            $exists->execute();
            if ((int)$exists->fetchColumn() === 0) {
                try {
                    $pdo->prepare("INSERT INTO snap_settings (setting_key, setting_val) VALUES ('fleet_login_pending_spokes', '[]')")->execute();
                } catch (Throwable $created) {
                    // Another writer created the row first.
                }
            }
            $pdo->beginTransaction();
            $lock = $pdo->prepare("UPDATE snap_settings SET setting_val = setting_val WHERE setting_key = ?");
            foreach (['login_slug', 'fleet_login_set_at', 'fleet_login_pending_spokes'] as $key) {
                $lock->execute([$key]);
            }
            $ls = snapsmack_login_settings($pdo);
            $raw = (string)($ls['fleet_login_pending_spokes'] ?? '[]');
            $list = json_decode($raw, true);
            $next = $change(is_array($list) ? $list : [], $ls);
            if ($next === null) {
                $pdo->rollBack();
                return null;
            }
            $json = json_encode(array_values($next), JSON_THROW_ON_ERROR);
            if ($json !== $raw) {
                // The bytes differ, so a present row always reports one change.
                // None means the row is missing: that is a failure, not a write.
                $write = $pdo->prepare("UPDATE snap_settings SET setting_val = ? WHERE setting_key = 'fleet_login_pending_spokes'");
                $write->execute([$json]);
                if ($write->rowCount() !== 1) {
                    throw new RuntimeException('the pending-blog list row is missing');
                }
            }
            $pdo->commit();
            return true;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // The reason only, never the list or any address.
            $reason = get_class($error) . ' ' . (string)$error->getCode() . ($error instanceof RuntimeException && !$error instanceof PDOException ? ': ' . $error->getMessage() : '');
            usleep(50000 * ($attempt + 1));
        }
    }
    error_log('SNAPSMACK SS-2070: pending-blog list not changed after 8 attempts: ' . ($reason ?? 'unknown'));
    return false;
}

/**
 * Is this blog still the same active connection that was approved? Re-reads
 * the hub's own record and compares the id, address and key.
 */
function fleet_settings_spoke_unchanged(PDO $pdo, array $spoke): bool {
    try {
        $row = $pdo->prepare("SELECT site_url, api_key_local FROM snap_multisite_nodes WHERE id = ? AND role = 'spoke' AND status = 'active'");
        $row->execute([(int)$spoke['id']]);
        $now = $row->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $error) {
        return false;
    }
    return is_array($now)
        && hash_equals((string)$spoke['site_url'], (string)$now['site_url'])
        && hash_equals((string)$spoke['api_key_local'], (string)$now['api_key_local']);
}

/** Is this stored entry the given blog, waiting for the given rotation? */
function fleet_settings_entry_waits(array $entry, array $spoke, array $rotation): bool {
    return (int)($entry['id'] ?? 0) === (int)$spoke['id']
        && (string)($entry['site_url'] ?? '') === (string)$spoke['site_url']
        && (string)($entry['rotation'] ?? '') === $rotation[0]
        && (string)($entry['address'] ?? '') === $rotation[1];
}
// ===== SNAPSMACK EOF =====
