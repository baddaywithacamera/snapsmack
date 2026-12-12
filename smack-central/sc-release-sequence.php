<?php
/**
 * SMACK CENTRAL - development release sequence advisory.
 *
 * The refusal logic can be tested without loading the packager page.
 */

require_once dirname(__DIR__) . '/core/version-series.php';

function sc_dev_release_number(string $version): ?array {
    return snap_dev_release_parts(strtoupper(ltrim(trim($version), 'vV')));
}

function sc_dev_predecessor(string $version): ?string {
    $parts = sc_dev_release_number($version);
    if ($parts === null || $parts[2] < 1) return null;
    if ($parts[3] > 0) {
        $base = implode('.', array_slice($parts, 0, 3)) . 'D';
        return $parts[3] === 1 ? $base : $base . '.' . ($parts[3] - 1);
    }
    return $parts[0] . '.' . $parts[1] . '.' . ($parts[2] - 1) . 'D';
}

/** Check the exact tag annotation against the latest published dev artifact. */
function sc_hotfix_annotation_matches(string $version, string $commit, mixed $note, mixed $published): bool {
    if (!is_array($note) || !is_array($published)
        || ($note['version'] ?? null) !== $version
        || ($note['commit'] ?? null) !== $commit
        || ($published['version'] ?? null) !== sc_dev_predecessor($version)
        || empty($published['source_commit'])
        || ($note['parent'] ?? null) !== $published['source_commit']
        || !in_array($note['suite'] ?? null, ['candidate', 'exact-dev-delta'], true)) {
        return false;
    }
    foreach (['ticket', 'eligibility_reference', 'reviewer', 'review_reference', 'render_reference', 'target_test'] as $field) {
        if (!is_string($note[$field] ?? null) || trim($note[$field]) === '') return false;
    }
    return true;
}

/**
 * Describe missing predecessor evidence for the operator. This is advisory:
 * release packaging must remain available for the newest intended version.
 */
function sc_dev_sequence_refusal(
    string $requested,
    bool $predecessor_packaged,
    bool $predecessor_recorded,
    array $active_dev_versions
): string {
    $predecessor = sc_dev_predecessor($requested);
    if ($predecessor === null) {
        return "RELEASE SEQUENCE WARNING {$requested}: invalid development version.";
    }

    $missing = [];
    if (!$predecessor_packaged) $missing[] = "{$predecessor} is not in dev build history (not packaged)";
    if (!$predecessor_recorded) $missing[] = "{$predecessor} is not in the immutable release ledger (not recorded)";
    if (!$active_dev_versions) {
        $missing[] = 'no active development-track install has reported a deployed version';
    } else {
        $deployed = array_values(array_filter(
            $active_dev_versions,
            static fn (string $reported): bool => strcasecmp($reported, $predecessor) === 0
        ));
        if (!$deployed) {
            $counts = array_count_values($active_dev_versions);
            $summary = [];
            foreach ($counts as $reported => $count) $summary[] = "{$reported} x{$count}";
            $missing[] = "no active development install reports {$predecessor} deployed (reported: "
                . implode(', ', $summary) . ')';
        }
    }

    return $missing
        ? "RELEASE SEQUENCE WARNING {$requested}: immediate predecessor {$predecessor} was not fully packaged, recorded, and observed in deployment; "
            . implode('; ', $missing) . '. Packaging remains available.'
        : '';
}

// ===== SNAPSMACK EOF =====
