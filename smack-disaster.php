<?php
/**
 * SNAPSMACK - Disaster Recovery (redirect stub)
 *
 * SS-1945 (C2): Disaster Recovery and Backup & Recovery were consolidated into
 * smack-backup.php. This stub preserves existing bookmarks, installer/tool
 * links, and admin-only access gating via core/auth-smack.php.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once 'core/auth-smack.php';

header('Location: smack-backup.php', true, 303);
exit;
// ===== SNAPSMACK EOF =====
