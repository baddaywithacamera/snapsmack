<?php
/**
 * Static inline styles in the ADMIN, counted (PM room 15105, Sean 2026-12-08).
 *
 * Sean: the admin inline-CSS cleanup "was supposed to happen every update and
 * it hasn't". The agreed-rules gate held skins to zero static style="" but
 * nothing counted the admin, so 1,274 at 1020D was still 1,273 at 1031D.
 *
 * Two mechanisms use this file:
 *   - tests/agreed-rules-gate.php holds the count to a ratchet budget, so it
 *     can never rise and must be lowered in the commit that removes styles.
 *   - tools/release-flow.php tag-dev refuses a development release from
 *     0.7.1033D on unless the count is at least 50 below the previous
 *     development tag's. 1032D introduced the rule and carries no quota.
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

const ADMIN_STYLE_QUOTA = 50;
const ADMIN_STYLE_QUOTA_FROM = '0.7.1033D';

/**
 * One-release waiver of the 50-style minimum. Sean, 2026-12-22 21:33 MT, relayed
 * by the PM in room message 20004: "waive", for v0.7.1050D ONLY. Exact string
 * match, so no other version (0.7.1051D, 0.7.1050, 0.7.10500D) is covered.
 * It waives only the minimum moved; a release that ADDS static styles is still
 * refused. Do not add versions here without the owner's word.
 *
 * v0.7.1052D: the same one-release waiver, by the PM in room message 20540 under
 * Sean's grant (24 Dec 2026, 21:03 MT): "You have the discretion to waive the
 * rule as needed." Only 22 static admin styles remained at 0.7.1051D, so no
 * release could remove 50. Exact string; removing the 22 is a ticket of its own.
 */
const ADMIN_STYLE_QUOTA_WAIVED = ['0.7.1050D', '0.7.1052D'];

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

/**
 * Count at a commit, read from git, so a previous release is measured as it
 * was tagged and not as the working tree is now.
 * @param callable(array<int,string>):string $git runs git with these arguments, returns stdout
 */
function admin_inline_style_count_commit(callable $git, string $commit): array
{
    $list = $git(['ls-tree', '-r', '--name-only', $commit]);
    $paths = array_values(array_filter(
        preg_split('/\R/', trim($list)) ?: [],
        'admin_inline_style_path_matches'
    ));
    return admin_inline_style_count($paths, static fn(string $rel): string => $git(['show', $commit . ':' . $rel]));
}

/** Version strings like 0.7.1033D compared as numbers. */
function admin_inline_style_version_at_least(string $version, string $floor): bool
{
    return version_compare(rtrim($version, 'D'), rtrim($floor, 'D'), '>=');
}

/**
 * Why tag-dev must refuse this release, or '' when it may proceed.
 * $now is the count at the commit being tagged, $previous the count at the
 * previous development tag $previous_tag.
 */
function admin_inline_style_quota_problem(string $version, int $now, int $previous, string $previous_tag): string
{
    if (!admin_inline_style_version_at_least($version, ADMIN_STYLE_QUOTA_FROM)) return '';
    $removed = $previous - $now;
    if ($removed >= ADMIN_STYLE_QUOTA) return '';
    if ($removed >= 0 && in_array($version, ADMIN_STYLE_QUOTA_WAIVED, true)) return '';
    return "{$version} must carry at least " . ADMIN_STYLE_QUOTA . " static admin inline styles moved into "
        . "the admin master CSS (PM room 15105). {$previous_tag} had {$previous}, this commit has {$now}: "
        . ($removed >= 0 ? "{$removed} removed" : (-$removed) . " ADDED") . ". Move geometry to "
        . "assets/css/admin-theme-geometry-master.css and colour to the theme files, with the admin "
        . "screenshot gate passing unchanged, and lower the budget in tests/agreed-rules-gate.php.";
}

// ===== SNAPSMACK EOF =====
