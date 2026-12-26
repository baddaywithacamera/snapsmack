<?php
/**
 * Static inline styles in the ADMIN, counted (PM room 15105, Sean 2026-12-08).
 *
 * Sean: the admin inline-CSS cleanup "was supposed to happen every update and
 * it hasn't". The agreed-rules gate held skins to zero static style="" but
 * nothing counted the admin, so 1,274 at 1020D was still 1,273 at 1031D.
 *
 * tests/agreed-rules-gate.php holds the count to a ratchet budget, so it can
 * never rise. The count reached 0 in 0.7.1053D (SS-2128), so the budget is 0:
 * any new static admin style fails the gate.
 *
 * The per-release minimum (at least 50 fewer per development release, from
 * 0.7.1033D) is REMOVED: with nothing left to remove it could only block
 * releases. Sean, 25 Dec 2026 01:27 MT, via the PM (room 20624): "remove if
 * you think so."
 *
 * WHAT COUNTS. A style attribute, double- or single-quoted, whose value holds
 * no PHP: no <?php or <?= tag, no $variable, no string concatenation. A style
 * carrying a PHP value is Sean's documented exception ("dynamic PHP styles
 * the only exception") and is not counted, the same rule as the skin gate.
 * A PHP variable named $style is not an attribute and is not counted.
 *
 * WHICH FILES. The admin pages: smack-*.php at the root, smack-central/*.php,
 * and core/admin*.php.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** True when a repository-relative path is an admin page this rule covers. */
function admin_inline_style_path_matches(string $rel): bool
{
    $rel = str_replace(chr(92), '/', $rel);
    return (bool)preg_match('~^(smack-[^/]+\.php|smack-central/[^/]+\.php|core/admin[^/]*\.php)$~', $rel);
}

/** Static style attributes in one file's source. */
function admin_inline_style_count_source(string $src): int
{
    if (!preg_match_all('/(?<![$\w-])style\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $src, $m, PREG_SET_ORDER)) {
        return 0;
    }
    $n = 0;
    foreach ($m as $hit) {
        $value = ($hit[1] ?? '') !== '' ? $hit[1] : ($hit[2] ?? '');
        // Generated: PHP output, a PHP or JavaScript join, or an interpolation.
        if (preg_match('/<\?|\$|\'\s*[.+]|[.+]\s*\'|"\s*[.+]|[.+]\s*"/', $value)) continue;
        // No colon declares no CSS: a smackcode's own style= parameter in help text.
        if (strpos($value, ':') === false) continue;
        $n++;
    }
    return $n;
}

/**
 * Count across a set of files.
 * @param iterable<string> $paths repository-relative paths
 * @param callable(string):string $read returns a file's source
 * @return array{0:int,1:array<string,int>} total and per-file counts
 */
function admin_inline_style_count(iterable $paths, callable $read): array
{
    $total = 0;
    $per = [];
    foreach ($paths as $rel) {
        if (!admin_inline_style_path_matches($rel)) continue;
        $n = admin_inline_style_count_source($read($rel));
        if ($n > 0) {
            $per[$rel] = $n;
            $total += $n;
        }
    }
    arsort($per);
    return [$total, $per];
}

/** Count in a working tree on disk. */
function admin_inline_style_count_dir(string $root): array
{
    $paths = [];
    foreach (array_merge(
        glob($root . '/smack-*.php') ?: [],
        glob($root . '/smack-central/*.php') ?: [],
        glob($root . '/core/admin*.php') ?: []
    ) as $file) {
        $paths[] = ltrim(str_replace(array($root, chr(92)), array('', '/'), $file), '/');
    }
    sort($paths, SORT_STRING);
    return admin_inline_style_count($paths, static fn(string $rel): string => (string)file_get_contents($root . '/' . $rel));
}

// ===== SNAPSMACK EOF =====
