<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * Copy a file and, when it fails, say WHY in words an operator can act on.
 *
 * SS-1820. The SMACK CENTRAL updater on snapsmack.ca stopped with "Could not
 * deploy trusted skin authority file: core/manifest-inventory.php" and nothing
 * else. copy() returns false and PHP's reason went nowhere, so the screen could
 * not say whether it was permission, a read-only file or a full disk -- and the
 * file before it, in the same folder, had copied fine.
 *
 * Returns '' on success, otherwise one line: PHP's own message, then the facts
 * that decide it (does the target exist, can this process write it and its
 * folder, its mode and owner, who this process runs as, free space). Facts that
 * cannot be read on this system are left out rather than guessed.
 */
function sc_copy_or_reason(string $src, string $dst): string
{
    error_clear_last();
    if (@copy($src, $dst)) {
        return '';
    }
    $why = [];
    $last = error_get_last();
    if (is_array($last) && trim((string)($last['message'] ?? '')) !== '') {
        // PHP's message names the function; keep only what follows it.
        $why[] = trim((string)preg_replace('/^copy\([^)]*\):\s*/', '', (string)$last['message']));
    }
    if (!is_file($src)) {
        $why[] = 'the source file is missing';
    }
    $dir = dirname($dst);
    if (file_exists($dst)) {
        $facts = 'target exists, ' . (is_writable($dst) ? 'writable' : 'NOT writable') . ' by this process';
        $perms = @fileperms($dst);
        if ($perms !== false) $facts .= ', mode ' . substr(sprintf('%o', $perms), -4);
        $owner = @fileowner($dst);
        if ($owner !== false) $facts .= ', owner ' . sc_copy_user_name((int)$owner);
        $why[] = $facts;
    } else {
        $why[] = 'target does not exist yet';
    }
    $why[] = 'folder ' . (is_dir($dir) ? (is_writable($dir) ? 'writable' : 'NOT writable') : 'missing');
    if (function_exists('posix_geteuid')) {
        $why[] = 'this process runs as ' . sc_copy_user_name((int)posix_geteuid());
    }
    $free = is_dir($dir) ? @disk_free_space($dir) : false;
    if ($free !== false) {
        $why[] = sprintf('%.1f MB free', $free / 1048576);
    }
    return implode('; ', array_values(array_filter($why, static fn($w) => $w !== '')));
}

/** A user ID as "name (uid)" where the name can be read, else the number. */
function sc_copy_user_name(int $uid): string
{
    if (function_exists('posix_getpwuid')) {
        $info = @posix_getpwuid($uid);
        if (is_array($info) && ($info['name'] ?? '') !== '') {
            return $info['name'] . ' (' . $uid . ')';
        }
    }
    return (string)$uid;
}
// ===== SNAPSMACK EOF =====
