<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * Store an effect as private data. No public renderer or skin export reads
 * this table. Keeping its source here neither runs it nor enables it.
 */
function snap_ohsnap_stage_private_effect(PDO $pdo, string $keyHash, string $source): ?array
{
    $effectId = hash('sha256', $source);
    $pdo->beginTransaction();
    try {
        $key = $pdo->prepare(
            "SELECT k.user_id FROM snap_ohsnap_keys AS k
             JOIN snap_users AS u ON u.id = k.user_id
             WHERE k.key_hash = ? AND k.is_active = 1 AND k.key_type = 'ohsnap'
               AND k.expires_at > CURRENT_TIMESTAMP AND u.user_role = 'admin'
             FOR UPDATE"
        );
        $key->execute([$keyHash]);
        $owner = $key->fetchColumn();
        if ($owner === false) {
            $pdo->rollBack();
            return null;
        }

        $store = $pdo->prepare(
            'INSERT INTO snap_ohsnap_private_effects (owner_id, effect_id, effect_source)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE effect_id = VALUES(effect_id)'
        );
        $store->execute([(int)$owner, $effectId, $source]);
        $pdo->commit();
        return ['id' => $effectId, 'enabled' => false];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

// ===== SNAPSMACK EOF =====
