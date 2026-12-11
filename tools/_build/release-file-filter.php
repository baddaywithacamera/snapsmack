<?php
/**
 * SNAPSMACK - which changed files the differential release builder refuses.
 *
 * Used by tools/_build/build-release.php and its regression test. Mirrors the
 * non-site and dev directories smack-central/sc-release.php already excludes
 * (SECAUDIT 055). It deliberately does NOT exclude migrations/ or database/:
 * this builder ships migration .sql files and the canonical schema on purpose.
 */

declare(strict_types=1);

/** A short reason when $file must not ship in a site update, else null. */
function build_release_skip_reason(string $file): ?string
{
    $file = ltrim(str_replace('\\', '/', $file), '/');
    if (str_starts_with($file, 'projects/')) {
        return 'separate deployable, not part of a site';
    }
    $not_site = [
        'tests/', 'core/tests/', 'tools/', 'smack-central/',
        '_review/', '_continuity/', '_spec/', 'wip/', 'docs/', 'screenshots/',
        'secaudits/', 'opaudits/', 'outputs/', 'reference/', 'logs/',
    ];
    foreach ($not_site as $dir) {
        if (str_starts_with($file, $dir)) {
            return 'development or tooling file, not part of a site';
        }
    }
    return null;
}

// ===== SNAPSMACK EOF =====
