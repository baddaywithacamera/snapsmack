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

/** The publisher independently checks the graph and the files changed by the final commit. */
function sc_hotfix_chain_problem(string $parent, string $head, string $version, callable $github_get): string {
    $chain = $github_get("compare/{$parent}...{$head}");
    $commits = $chain['commits'] ?? [];
    if (($chain['status'] ?? null) !== 'ahead'
        || ($chain['merge_base_commit']['sha'] ?? null) !== $parent
        || ($chain['ahead_by'] ?? null) !== 2
        || ($chain['behind_by'] ?? null) !== 0
        || !is_array($commits) || count($commits) !== 2) {
        return 'Hotfix must be exactly two commits ahead of the published parent.';
    }
    $fix = (string)($commits[0]['sha'] ?? '');
    if (!preg_match('/^[a-f0-9]{40}$/D', $fix)
        || array_column($commits[0]['parents'] ?? [], 'sha') !== [$parent]
        || ($commits[1]['sha'] ?? null) !== $head
        || array_column($commits[1]['parents'] ?? [], 'sha') !== [$fix]) {
        return 'Hotfix commits must form a linear fix and release metadata chain.';
    }
    $fix_delta = $github_get("compare/{$parent}...{$fix}");
    $metadata_delta = $github_get("compare/{$fix}...{$head}");
    $fix_files = $fix_delta['files'] ?? null;
    $metadata_files = $metadata_delta['files'] ?? null;
    if (!is_array($fix_files) || count($fix_files) < 1 || count($fix_files) >= 300
        || !is_array($metadata_files) || count($metadata_files) !== 2) {
        return 'Could not verify the complete fix and release metadata scopes.';
    }
    $metadata_paths = ['CHANGELOG.md', 'core/constants.php'];
    $changed = array_column($metadata_files, 'filename');
    sort($changed, SORT_STRING);
    if ($changed !== $metadata_paths || array_column($metadata_files, 'status') !== ['modified', 'modified']
        || array_intersect($metadata_paths, array_column($fix_files, 'filename'))
        || array_intersect($metadata_paths, array_column($fix_files, 'previous_filename'))) {
        return 'Only the final hotfix commit may change the changelog and version constants.';
    }
    $patch = array_column($metadata_files, 'patch', 'filename')['CHANGELOG.md'] ?? '';
    if (!is_string($patch) || !preg_match('/^\+## ' . preg_quote($version, '/') . '(?:\s|$)/m', $patch)) {
        return 'Hotfix changelog must add the complete version heading.';
    }
    $constants = [];
    foreach ([$fix, $head] as $source_commit) {
        $file = $github_get('contents/core/constants.php?ref=' . $source_commit);
        $constants[] = ($file['encoding'] ?? '') === 'base64' && is_string($file['content'] ?? null)
            ? base64_decode($file['content'], true) : false;
    }
    [$before, $after] = $constants;
    $literal = preg_quote($version, '~');
    $definition = "~(SNAPSMACK_VERSION(?:_SHORT)?',\s*')[^']*~";
    if ($before === false || $after === false
        || preg_replace($definition, '$1', $before) !== preg_replace($definition, '$1', $after)
        || !preg_match("~SNAPSMACK_VERSION_SHORT',\s*'{$literal}'~", $after)
        || !preg_match("~SNAPSMACK_VERSION',\s*'[^']*\b{$literal}'~", $after)) {
        return 'Hotfix metadata must change only the two version constants to the tag version.';
    }
    return '';
}

/** Read the independently pushed Git note, including Git notes fan-out layouts. */
function sc_hotfix_release_note(string $head, callable $github_get): ?array {
    $ref = $github_get('git/ref/notes/release-gates');
    $note_commit = (string)($ref['object']['sha'] ?? '');
    if (!preg_match('/^[a-f0-9]{40}$/D', $note_commit)) return null;
    $commit = $github_get("git/commits/{$note_commit}");
    $tree_sha = (string)($commit['tree']['sha'] ?? '');
    if (!preg_match('/^[a-f0-9]{40}$/D', $tree_sha)) return null;
    $tree = $github_get("git/trees/{$tree_sha}?recursive=1");
    if (($tree['truncated'] ?? true) !== false || !is_array($tree['tree'] ?? null)) return null;
    foreach ($tree['tree'] as $entry) {
        if (($entry['type'] ?? '') !== 'blob' || str_replace('/', '', (string)($entry['path'] ?? '')) !== $head) {
            continue;
        }
        $blob_sha = (string)($entry['sha'] ?? '');
        if (!preg_match('/^[a-f0-9]{40}$/D', $blob_sha)) return null;
        $blob = $github_get("git/blobs/{$blob_sha}");
        if (($blob['encoding'] ?? '') !== 'base64' || !is_string($blob['content'] ?? null)) return null;
        $raw = base64_decode($blob['content'], true);
        $record = $raw === false ? null : json_decode($raw, true);
        return is_array($record['hotfix_gate'] ?? null) ? $record['hotfix_gate'] : null;
    }
    return null;
}

function sc_write_dev_manifest_atomically(string $path, string $contents): bool {
    $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
    if (@file_put_contents($temporary, $contents, LOCK_EX) === strlen($contents)
        && @rename($temporary, $path)) {
        return true;
    }
    if (is_file($temporary)) @unlink($temporary);
    return false;
}

/** Preserve the live hotfix as a receipt before a new build can replace it. */
function sc_archive_live_hotfix_manifest(string $manifest_path): string {
    if (!file_exists($manifest_path)) return '';
    $current = @file_get_contents($manifest_path);
    $manifest = is_string($current) ? json_decode($current, true) : null;
    $version = $manifest['version'] ?? null;
    $parts = is_string($version) ? snap_dev_release_parts($version) : null;
    if ($parts === null) return 'Could not read the current development manifest.';
    if ($parts[3] === 0) return '';

    $receipt = dirname($manifest_path) . '/dev-hotfix-' . $version . '.json';
    if (file_exists($receipt)) {
        return @file_get_contents($receipt) === $current
            ? '' : 'Existing hotfix publication receipt disagrees with the current manifest.';
    }
    return sc_write_dev_manifest_atomically($receipt, $current)
        ? '' : 'Could not preserve the current hotfix publication receipt.';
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
