<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$generator = $root . '/tools/_build/generate-skin-parity-ledger.php';
$first = tempnam(sys_get_temp_dir(), 'skin-ledger-a-');
$second = tempnam(sys_get_temp_dir(), 'skin-ledger-b-');
if ($first === false || $second === false) {
    throw new RuntimeException('Could not allocate ledger fixtures.');
}

try {
    foreach ([$first, $second] as $destination) {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($generator)
            . ' ' . escapeshellarg('v0.7.772D') . ' ' . escapeshellarg($destination);
        passthru($command, $status);
        if ($status !== 0) {
            throw new RuntimeException('Skin parity ledger generator failed.');
        }
    }
    $firstJson = file_get_contents($first);
    $secondJson = file_get_contents($second);
    if ($firstJson === false || $firstJson !== $secondJson) {
        throw new RuntimeException('Skin parity ledger is not deterministic.');
    }
    $ledger = json_decode($firstJson, true, flags: JSON_THROW_ON_ERROR);
    $currentSkins = array_map(static fn (string $path): string => basename(dirname($path)), glob($root . '/skins/*/manifest.json') ?: []);
    sort($currentSkins, SORT_STRING);
    $baselineSkins = array_keys($ledger['skins'] ?? []);

    // The ledger's skins map is the INTERSECTION of the v0.7.772D baseline and
    // the current tree -- generate-skin-parity-ledger.php:119 is
    // array_intersect(), and skin_count counts that. It is NOT the current skin
    // count, and the two were equal only while the single difference was a
    // BASELINE-only skin (beatbox retired). COMRADE is the first CURRENT-only
    // skin, so `skin_count === count($currentSkins)` stopped being true the day
    // it landed. Both differences are pinned to exact sets below; neither side
    // is loosened to "any".
    $expectedBaselineOnly = [];            // beatbox was retired here and came back on 17 December 2026
    $expectedCurrentOnly  = ['comrade'];   // added after the baseline tag
    if (($ledger['baseline_only_skins'] ?? null) !== $expectedBaselineOnly
        || ($ledger['current_only_skins'] ?? null) !== $expectedCurrentOnly) {
        throw new RuntimeException(
            'The baseline/current skin difference is not exactly the expected retirement and addition.'
        );
    }
    $expectedLedgerSkins = array_values(array_diff($currentSkins, $expectedCurrentOnly));
    sort($expectedLedgerSkins, SORT_STRING);
    if (($ledger['skin_count'] ?? null) !== count($expectedLedgerSkins)
        || $baselineSkins !== $expectedLedgerSkins) {
        throw new RuntimeException('The baseline and current packaged skin inventories differ.');
    }
    foreach (['instant-camera', 'game-on', 'parade'] as $skin) {
        if (empty($ledger['skins'][$skin]['templates']) || empty($ledger['skins'][$skin]['dom_classes'])) {
            throw new RuntimeException("{$skin} is missing structural baseline evidence.");
        }
    }
    if (!in_array('request', $ledger['skins']['instant-camera']['authority_findings']['skin-profile.php'] ?? [], true)) {
        throw new RuntimeException('The ledger failed to preserve the Instant Camera authority finding.');
    }
    echo "Skin parity ledger regression: PASS\n";
} finally {
    @unlink($first);
    @unlink($second);
}

// ===== SNAPSMACK EOF =====
