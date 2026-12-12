<?php
/**
 * SNAPSMACK - Release workflow regression checks.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
$failures = [];

function rel_expect(bool $condition, string $message): void {
    global $failures;
    if (!$condition) $failures[] = $message;
}

$policy = file_get_contents($root . '/RELEASING.md') ?: '';
$notes = file_get_contents($root . '/CLAUDE.md') ?: '';
$packager = file_get_contents($root . '/smack-central/sc-release.php') ?: '';
$updater = file_get_contents($root . '/core/updater.php') ?: '';
$fedup = file_get_contents($root . '/fedup.php') ?: '';
$guard = file_get_contents($root . '/tools/release-flow.php') ?: '';
$constants = file_get_contents($root . '/core/constants.php') ?: '';
$changelog = file_get_contents($root . '/CHANGELOG.md') ?: '';
$declaredLedger = file_get_contents($root . '/smack-central/release-identifier-declarations.ndjson') ?: '';
require_once $root . '/smack-central/sc-release-sequence.php';
require_once $root . '/tools/release-flow.php';

rel_expect(str_contains($packager, "'assets/ASSET-INVENTORY.json'"),
    'release packages must include the runtime asset inventory used by the fail-closed skin policy');

rel_expect(str_contains($policy, 'All ordinary implementation pushes go to `dev` only'),
    'policy must make dev the ordinary push branch');
rel_expect(str_contains($policy, 'Never create the plain and `D` tags together'),
    'policy must prohibit simultaneous stable/dev tagging');
rel_expect(str_contains($policy, 'unchanged saved settings')
    && str_contains($policy, 'unchanged content')
    && str_contains($policy, 'pre-strip reference'),
    'release policy must preserve identical rendering for unchanged skin inputs');
rel_expect(str_contains($policy, 'must not be described as')
    && str_contains($policy, '"authoritative."'),
    'release policy must prohibit relabelling a regression as authoritative output');
rel_expect(!str_contains($notes, 'Always force-move the version tag on'),
    'working notes must not retain the stale force-move instruction');
rel_expect(str_contains($packager, 'latest-fedistructure-dev.json'),
    'packager must publish a separate FEDISTRUCTURE dev manifest');
rel_expect(str_contains($packager, 'snap_dev_release_parts($version) === null'),
    'packager must reject non-D dev builds');
rel_expect(str_contains($packager, 'Stable releases require a plain tag and version.'),
    'packager must reject D tags in the stable panel');
rel_expect(str_contains($updater, 'UPDATER_API_URL_FEDISTRUCTURE_DEV'),
    'FEDISTRUCTURE updater must know its dev channel');
rel_expect(str_contains($fedup, "\$_GET['track']"),
    'FEDUP must require an explicit dev-track request');
rel_expect(str_contains($guard, "if (\$command === 'push-dev')"),
    'release guard must provide ordinary dev pushes');
rel_expect(str_contains($guard, "if (\$command === 'promote-stable')"),
    'release guard must provide guarded stable promotion');
// Was `=== 2`. A count is not the property: adding a THIRD caller -- gate-note,
// which proves the note it has just written with the same check the tag uses --
// made this red for doing more checking, not less. Assert the thing that
// matters instead, which is that each gated command carries the call.
$rel_command_block = static function (string $source, string $command): string {
    $start = strpos($source, "if (\$command === '{$command}')");
    if ($start === false) return '';
    $next = strpos($source, "if (\$command === '", $start + 10);
    return $next === false ? substr($source, $start) : substr($source, $start, $next - $start);
};
foreach (['tag-dev', 'promote-stable'] as $rel_gated) {
    $rel_block = $rel_command_block($guard, $rel_gated);
    rel_expect($rel_block !== '', "the release guard no longer provides {$rel_gated}");
    rel_expect(str_contains($rel_block, 'rf_require_release_gate('),
        "{$rel_gated} no longer requires a release gate at all");
    // WHICH COMMIT each one asks about, because that is the whole distinction.
    // tag-dev tags the commit in hand, so it asks about HEAD. A promotion's HEAD
    // is the CANDIDATE, which can never carry a note (gate-note refuses off dev,
    // promote-stable refuses on dev, and dev may not move in between), so it
    // asks the DEV TAG. Asserting the bare no-argument form for both is what
    // made this test demand the deadlock.
    if ($rel_gated === 'promote-stable') {
        rel_expect(str_contains($rel_block, 'rfc_promotion_gate_commit($version)'),
            'promote-stable no longer derives its gate commit from the dev tag');
        rel_expect(str_contains($rel_block, 'rf_require_release_gate($gate_commit)'),
            'promote-stable no longer passes the dev tag commit to the gate check');
    } else {
        rel_expect(str_contains($rel_block, "rf_require_release_gate(null, 'dev');"),
            "{$rel_gated} no longer asks about the commit in hand");
    }
    rel_expect(str_contains($rel_block, 'rf_tests();'),
        "{$rel_gated} no longer runs the regression suite");
}
rel_expect(substr_count($guard, 'rf_require_release_gate(') >= 2,
    'the release gate is required by fewer than two commands');
rel_expect(str_contains($guard, "glob(dirname(__DIR__) . '/skins/*/manifest.json')"),
    'release gate must derive the complete packaged skin inventory');
rel_expect(str_contains($guard, "['skin_inventory_sha256']"),
    'release gate must bind parity evidence to the exact packaged skin inventory');
rel_expect(str_contains($guard, 'release-reservations.json'),
    'release guard must preserve deliberately retired identifiers');
rel_expect(str_contains($guard, 'release-identifier-declarations.ndjson'),
    'release guard must consult the append-only declared release ledger');
rel_expect(str_contains($guard, 'rf_require_packaged_tag_alignment($version);'),
    'tagging must refuse while Git tags are ahead of the public packaged version');
rel_expect(str_contains($guard, 'https://snapsmack.ca/releases/latest-dev.json'),
    'tagging must verify the authoritative public dev manifest and fail closed');
rel_expect(str_contains($guard, "in_array('https', stream_get_wrappers(), true)")
    && str_contains($guard, 'curl --fail --silent --show-error'),
    'public manifest verification must work on release hosts whose PHP build omits the HTTPS wrapper');
rel_expect(str_contains($guard, 'package and deploy every existing tag in order before creating another tag'),
    'tag refusal must explain an existing tagged/package gap');
$reservations = json_decode((string)file_get_contents($root . '/tools/release-reservations.json'), true);
rel_expect(is_array($reservations) && isset($reservations['0.7.791']),
    'the reverted 0.7.791 identifier must remain retired');
rel_expect(str_contains($guard, "'authority_review' => 'approved'"),
    'release gate must require explicit authority review approval');
rel_expect(str_contains($guard, "'skin_render_parity' => 'pass'"),
    'release gate must require exact-commit skin render parity evidence');
rel_expect(str_contains($guard, "array_key_exists('skin_render_changes', \$gate)"),
    'release gate must require an explicit intentional-render-change ledger');
foreach (['skin', 'reason', 'pre_strip_reference'] as $render_change_field) {
    rel_expect(str_contains($guard, "['skin', 'reason', 'pre_strip_reference']")
        && str_contains($guard, "\$change[\$field]"),
        'intentional skin render changes must declare ' . $render_change_field);
}
rel_expect(str_contains($packager, 'sc_release_identifier_used'),
    'packager must refuse an already-published release identifier');
rel_expect(str_contains($packager, 'release-identifiers.json'),
    'packager must retain an immutable release ledger');
rel_expect(str_contains($packager, "'source_commit'"),
    'published manifests must record the exact source commit');
rel_expect(str_contains($packager, 'sc_record_release_identifier'),
    'packager must record checksum and signature before publication');
rel_expect(str_contains($packager, 'function sc_delete_older_release_versions')
    && str_contains($packager, "['stable', 'dev']"),
    'release packager must offer guarded per-track cleanup of older versions');
rel_expect(str_contains($packager, "!hash_equals(\$keep_file, \$manifest_file)"),
    'bulk cleanup must fail closed when history and the live manifest disagree');
rel_expect(str_contains($packager, "DELETE FROM {\$table} WHERE id <> ?")
    && str_contains($packager, 'release-identifiers.json'),
    'bulk cleanup must preserve the newest row and immutable identifier ledger');
rel_expect(substr_count($packager, '>Delete all older</button>') === 2,
    'stable and development histories must each expose bulk cleanup');
rel_expect(str_contains($packager, '$dev_build_notice = sc_dev_sequence_notice(sc_db(), $version)'),
    'dev packager must expose predecessor drift as a non-blocking operator notice');
rel_expect(sc_dev_predecessor('0.7.837D') === '0.7.836D',
    'development predecessor must be calculated without skipping a number');
rel_expect(sc_dev_predecessor('0.7.1040D.1') === '0.7.1040D'
    && sc_dev_predecessor('0.7.1040D.2') === '0.7.1040D.1',
    'a hotfix follows the previous hotfix or its regular development base');
rel_expect(rf_release_state_refusal('0.7.1041', '0.7.1040D.2', '0.7.1040D.2') === '',
    'the regular development sequence can continue after a packaged hotfix');
rel_expect(rf_release_state_refusal('0.7.1041', '0.7.1040D.2', '0.7.1040D.1') !== '',
    'the regular development sequence refuses an unpublished hotfix tag');
$publishedBase = ['version' => '0.7.1040D', 'source_commit' => str_repeat('a', 40)];
$hotfixCandidate = str_repeat('b', 40);
$hotfixAnnotation = [
    'version' => '0.7.1040D.1', 'commit' => $hotfixCandidate, 'parent' => $publishedBase['source_commit'],
    'suite' => 'candidate', 'ticket' => 'SS-1911', 'eligibility_reference' => 'room 1',
    'reviewer' => 'Muse', 'review_reference' => 'room 2', 'render_reference' => 'room 3',
    'target_test' => 'tests/example.php',
];
rel_expect(sc_hotfix_annotation_matches('0.7.1040D.1', $hotfixCandidate, $hotfixAnnotation, $publishedBase),
    'publisher accepts the reviewed hotfix on the current released parent');
rel_expect(!sc_hotfix_annotation_matches('0.7.1040D.1', str_repeat('c', 40), $hotfixAnnotation, $publishedBase),
    'publisher refuses a hotfix annotation for a different target');
$parent = $publishedBase['source_commit'];
$fix = str_repeat('e', 40);
$metadata = [
    ['filename' => 'CHANGELOG.md', 'status' => 'modified', 'patch' => "+## 0.7.1040D.1 — Hotfix\n"],
    ['filename' => 'core/constants.php', 'status' => 'modified'],
];
$api = [
    "compare/{$parent}...{$hotfixCandidate}" => [
        'status' => 'ahead', 'merge_base_commit' => ['sha' => $parent], 'ahead_by' => 2, 'behind_by' => 0,
        'commits' => [
            ['sha' => $fix, 'parents' => [['sha' => $parent]]],
            ['sha' => $hotfixCandidate, 'parents' => [['sha' => $fix]]],
        ],
    ],
    "compare/{$parent}...{$fix}" => ['files' => [['filename' => 'core/affected.php']]],
    "compare/{$fix}...{$hotfixCandidate}" => ['files' => $metadata],
];
$get = static function (string $endpoint) use (&$api): array|false {
    return $api[$endpoint] ?? false;
};
$constantsFixture = static fn (string $version, bool $extra = false): array => [
    'encoding' => 'base64',
    'content' => base64_encode("<?php\ndefine('SNAPSMACK_VERSION_SHORT', '{$version}');\n"
        . "define('SNAPSMACK_VERSION', 'Alpha {$version}');\n" . ($extra ? "define('OTHER', true);\n" : '')),
];
$api["contents/core/constants.php?ref={$fix}"] = $constantsFixture('0.7.1040D');
$api["contents/core/constants.php?ref={$hotfixCandidate}"] = $constantsFixture('0.7.1040D.1');
rel_expect(sc_hotfix_chain_problem($parent, $hotfixCandidate, '0.7.1040D.1', $get) === '',
    'publisher accepts only the expected verified fix and metadata chain');
rel_expect(str_contains(sc_hotfix_chain_problem($parent, $hotfixCandidate, '0.7.1040D.2', $get), 'changelog'),
    'publisher names the missing version heading');
$api["contents/core/constants.php?ref={$hotfixCandidate}"] = $constantsFixture('0.7.1040D.1', true);
rel_expect(sc_hotfix_chain_problem($parent, $hotfixCandidate, '0.7.1040D.1', $get) !== '',
    'publisher refuses unrelated constant changes');
$api["contents/core/constants.php?ref={$hotfixCandidate}"] = $constantsFixture('0.7.1040D.1');
rel_expect(sc_hotfix_chain_problem($parent, $hotfixCandidate, '0.7.1040D.2', $get) !== '',
    'publisher refuses missing version heading');
$api["compare/{$parent}...{$hotfixCandidate}"]['behind_by'] = 1;
rel_expect(sc_hotfix_chain_problem($parent, $hotfixCandidate, '0.7.1040D.1', $get) !== '',
    'publisher refuses a diverged hotfix chain');
$api["compare/{$parent}...{$hotfixCandidate}"]['behind_by'] = 0;
$api["compare/{$fix}...{$hotfixCandidate}"]['files'][0]['filename'] = 'core/unrelated.php';
rel_expect(sc_hotfix_chain_problem($parent, $hotfixCandidate, '0.7.1040D.1', $get) !== '',
    'publisher refuses unrelated changes on the release metadata commit');

$noteCommit = str_repeat('1', 40);
$noteTree = str_repeat('2', 40);
$noteBlob = str_repeat('3', 40);
$api['git/ref/notes/release-gates'] = ['object' => ['sha' => $noteCommit]];
$api["git/commits/{$noteCommit}"] = ['tree' => ['sha' => $noteTree]];
$api["git/trees/{$noteTree}?recursive=1"] = ['truncated' => false, 'tree' => [
    ['type' => 'blob', 'path' => substr($hotfixCandidate, 0, 2) . '/' . substr($hotfixCandidate, 2), 'sha' => $noteBlob],
]];
$api["git/blobs/{$noteBlob}"] = ['encoding' => 'base64', 'content' => base64_encode(json_encode(['hotfix_gate' => $hotfixAnnotation]))];
rel_expect(sc_hotfix_release_note($hotfixCandidate, $get) === $hotfixAnnotation,
    'publisher reads the separately pushed note from its Git fan-out path');
rel_expect(sc_hotfix_release_note(str_repeat('4', 40), $get) === null,
    'publisher cannot substitute a different candidate note');
$receiptDir = sys_get_temp_dir() . '/snap-hotfix-receipt-' . bin2hex(random_bytes(8));
mkdir($receiptDir);
$liveManifest = $receiptDir . '/latest-dev.json';
$receipt = $receiptDir . '/dev-hotfix-0.7.1040D.1.json';
$liveBytes = json_encode(['version' => '0.7.1040D.1', 'source_commit' => $hotfixCandidate]);
try {
    rel_expect(sc_write_dev_manifest_atomically($liveManifest, $liveBytes),
        'the publisher can write the first live hotfix manifest');
    mkdir($receipt);
    rel_expect(sc_archive_live_hotfix_manifest($liveManifest) !== ''
        && file_get_contents($liveManifest) === $liveBytes,
        'an inaccessible receipt blocks supersession and leaves the live manifest readable');
    rmdir($receipt);
    rel_expect(sc_archive_live_hotfix_manifest($liveManifest) === ''
        && file_get_contents($receipt) === $liveBytes,
        'supersession preserves the exact currently published hotfix bytes');
    rel_expect(sc_archive_live_hotfix_manifest($liveManifest) === '',
        'a retry accepts an already preserved matching receipt');
    rel_expect(sc_write_dev_manifest_atomically($liveManifest, '{"version":"0.7.1041D"}')
        && file_get_contents($receipt) === $liveBytes,
        'a new live manifest does not change preserved hotfix evidence');
} finally {
    if (is_dir($receipt)) rmdir($receipt);
    if (is_file($receipt)) unlink($receipt);
    if (is_file($liveManifest)) unlink($liveManifest);
    rmdir($receiptDir);
}
$publishedBase['source_commit'] = str_repeat('d', 40);
rel_expect(!sc_hotfix_annotation_matches('0.7.1040D.1', $hotfixCandidate, $hotfixAnnotation, $publishedBase),
    'publisher refuses a hotfix after its parent changes');
$skip_refusal = sc_dev_sequence_refusal('0.7.838D', false, false, ['0.7.836D']);
rel_expect(str_contains($skip_refusal, 'RELEASE SEQUENCE WARNING 0.7.838D'),
    'an attempted skipped package must produce an explicit warning');
rel_expect(str_contains($skip_refusal, '0.7.837D is not in dev build history'),
    'refusal must identify the missing predecessor package');
rel_expect(str_contains($skip_refusal, 'no active development install reports'),
    'refusal must identify predecessor deployment drift');
rel_expect(str_contains($skip_refusal, 'Packaging remains available.'),
    'sequence drift must not block packaging the current intended release');
rel_expect(sc_dev_sequence_refusal('0.7.837D', true, true, ['0.7.836D', '0.7.836D']) === '',
    'next package may proceed only when its predecessor is packaged, deployed, and recorded');
rel_expect(sc_dev_sequence_refusal('0.7.837D', true, true, ['0.7.836D', '0.7.700D']) === '',
    'an unmanaged older dev install must not veto a predecessor deployment proven by the managed fleet');
$declaredVersions = [];
foreach (array_filter(explode("\n", trim($declaredLedger))) as $line) {
    $entry = json_decode($line, true);
    if (is_array($entry) && isset($entry['version'])) $declaredVersions[$entry['version']] = $entry['record_kind'] ?? '';
}
foreach (['0.7.826D','0.7.830D','0.7.831D','0.7.832D','0.7.833D','0.7.834D','0.7.835D'] as $gap) {
    rel_expect(($declaredVersions[$gap] ?? '') === 'declared_gap', "{$gap} must remain a declared gap");
}
rel_expect(($declaredVersions['0.7.836D'] ?? '') === 'deployed_baseline',
    '0.7.836D must remain the immutable deployed baseline');
rel_expect(str_contains($policy, 'Several fixes may be bundled into one numbered release')
    && str_contains($policy, 'deploy it, and check'),
    'release policy must permit documented bundles and require deployment/checking before the next release');
if (preg_match("/SNAPSMACK_VERSION_SHORT',\\s*'([^']+)'/", $constants, $version_match)) {
    rel_expect(str_contains($changelog, '## ' . $version_match[1] . ' '),
        'the source version must have a versioned changelog section before tagging');
} else {
    rel_expect(false, 'source version constant must be readable');
}

if ($failures) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}

echo "PASS: Release workflow regression suite\n";
// ===== SNAPSMACK EOF =====
