<?php
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

require_once __DIR__ . '/core/auth-smack.php';
smack_require_admin();
header('Location: smack-fleet-settings.php', true, 303);
exit;

// ===== SNAPSMACK EOF =====
