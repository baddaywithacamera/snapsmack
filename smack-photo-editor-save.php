<?php
/**
 * SNAPSMACK - Edit Image: save
 *
 * The public door to core/photo-editor-save.php. The editor posted straight to
 * that file, but visitors and browsers cannot reach core/, so every save ended
 * in "Save failed" (SS-1974). The work, the sign-in check and the size limit
 * are all in core; this only makes the address reachable and runs it from the
 * site root, which the stored photo paths are relative to.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

chdir(__DIR__);
require __DIR__ . '/core/photo-editor-save.php';
// ===== SNAPSMACK EOF =====
