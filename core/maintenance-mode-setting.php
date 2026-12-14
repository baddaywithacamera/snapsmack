<?php
// SNAPSMACK_EOF_HEADER: the final line is the canonical EOF marker.

/** Save the public maintenance switch shared by the two admin screens. */
function snap_save_maintenance_mode(PDO $pdo, mixed $value): bool {
    if (!in_array($value, ['0', '1'], true)) {
        return false;
    }

    $pdo->prepare(
        "INSERT INTO snap_settings (setting_key, setting_val) VALUES ('maintenance_mode', ?)
         ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)"
    )->execute([$value]);
    return true;
}

// ===== SNAPSMACK EOF =====
