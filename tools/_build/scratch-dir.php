<?php
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
// Where test scripts write when no folder is given: outside the checkout, and a
// different place for every checkout. The name carries a mark made from the full
// path, because two checkouts may both be called "snapsmack".
// scratch-dir.cjs must give the same answer; the regression test compares them.
return static function (string $name, ?string $root = null): string {
    $root = str_replace('\\', '/', (string)realpath($root ?? dirname(__DIR__, 2)));
    $key = PHP_OS_FAMILY === 'Windows' ? strtr($root, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz') : $root;
    return str_replace('\\', '/', sys_get_temp_dir()) . '/snapsmack-scratch/' . basename($root) . '-' . substr(hash('sha256', $key), 0, 10) . '/' . $name;
};
// ===== SNAPSMACK EOF =====
