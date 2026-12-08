<?php
declare(strict_types=1);
/**
 * The WEB Skin Packager refuses a version at 1.0 or above (PM room 15212/15217).
 *
 * On 8 Dec 2026 SMACK CENTRAL's Skin Packager published aurora 1.0.62,
 * instant-camera 1.0.64, parade 1.2.59, sudden-impact 1.0.29 and the-grid
 * 1.3.65. The series gate existed, but only the command-line packager called
 * it, and the test that said "the Skin Packager must refuse 0.8 or above" ran
 * that command-line tool. Nothing exercised the page Sean actually uses.
 *
 * This runs the page's REAL decision code: the block of sc-skins.php from the
 * version read to the step check is cut out by its source markers and executed
 * against fixture manifests and registry entries. A check that only looked for
 * the function name in the file would pass after the call was moved below the
 * step check or wrapped in a dead branch; this one would not.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/core/version-series.php';

$failures = [];
$checks = 0;
$expect = static function (bool $ok, string $what) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) $failures[] = $what;
};

$page = (string)file_get_contents($root . '/smack-central/sc-skins.php');
$from = strpos($page, "\$version      = \$meta['version'];");
$to = strpos($page, "\$screenshot = trim(\$_POST['screenshot'][\$slug] ?? '');");
$expect($from !== false && $to !== false && $from < $to, 'the build decision block is where the page keeps it');
$block = $from !== false && $to !== false ? substr($page, $from, $to - $from) : '';
$seriesAt = strpos($block, 'snap_version_series_problem(');
$stepAt = strpos($block, 'snap_skin_publish_step_problem(');
$expect($seriesAt !== false && $stepAt !== false && $seriesAt < $stepAt,
    'the series gate runs before the step rule in the build block');

if (!defined('RELEASES_DIR')) define('RELEASES_DIR', sys_get_temp_dir() . '/web-1x-' . bin2hex(random_bytes(4)));
if (!defined('RELEASES_URL')) define('RELEASES_URL', 'https://releases.invalid');

/**
 * Run the page's own decision block once and return its build result, or
 * 'REACHED' if every refusal let the candidate through to the screenshot step.
 */
$decide = static function (array $meta, ?array $published) use ($block): string {
    $slug = 'fixture-skin';
    $build_results = [];
    $existing_registry = ['skins' => $published === null ? [] : [$slug => $published]];
    $reached = false;
    // The loop goes inside the eval: the page's `continue` belongs to its own
    // per-skin loop, and eval'd code is compiled on its own.
    eval('foreach ([1] as $_) { ' . $block . ' $reached = true; }');
    if ($reached) return 'REACHED';
    return (string)($build_results[0]['msg'] ?? 'NO RESULT');
};

// 1. The exact 8 Dec case: 1.0.62 after a published 1.0.61 is a valid +1 step,
//    and the page must still refuse it, for the series.
$msg = $decide(['version' => '1.0.62'], ['version' => '1.0.61']);
$expect(str_contains($msg, '1.0 or above'), 'aurora 1.0.62 after 1.0.61 is refused for being at 1.0 or above: ' . $msg);
$expect(str_contains($msg, 'Refused:'), 'the refusal reads as a refusal: ' . $msg);

// 2. A first publish at 1.x is refused too.
$msg = $decide(['version' => '1.3.65'], null);
$expect(str_contains($msg, '1.0 or above'), 'a first publish at 1.3.65 is refused: ' . $msg);

// 3. Sean's scored re-baseline goes through: 1:0.9.0 after 1.0.62 (epoch 0).
$msg = $decide(['version' => '0.9.0', 'version_epoch' => 1, 'rebaselined_from' => '1.0.62'],
               ['version' => '1.0.62']);
$expect($msg === 'REACHED', 'aurora 1:0.9.0 after 1.0.62 reaches packaging: ' . $msg);

// 4. ...and 1:0.3.0 for a skin scored 0.3.
$msg = $decide(['version' => '0.3.0', 'version_epoch' => 1, 'rebaselined_from' => '1.0.29'],
               ['version' => '1.0.29']);
$expect($msg === 'REACHED', 'sudden-impact 1:0.3.0 after 1.0.29 reaches packaging: ' . $msg);

// 5. The same 0.9.0 WITHOUT the epoch is older than 1.0.62, and refused as such,
//    so a forgotten epoch cannot slip a downgrade past the fleet.
$msg = $decide(['version' => '0.9.0'], ['version' => '1.0.62']);
$expect(str_contains($msg, 'not newer'), 'a 0.9.0 reset with no epoch is refused as not newer: ' . $msg);

// 6. After the reset, the next publish is the ordinary +1, and a jump is not.
$msg = $decide(['version' => '0.9.1', 'version_epoch' => 1], ['version' => '0.9.0', 'version_epoch' => 1]);
$expect($msg === 'REACHED', '1:0.9.1 after 1:0.9.0 reaches packaging: ' . $msg);
$msg = $decide(['version' => '0.9.3', 'version_epoch' => 1], ['version' => '0.9.0', 'version_epoch' => 1]);
$expect(str_contains($msg, 'not the next version'), '1:0.9.3 after 1:0.9.0 is refused as a jump: ' . $msg);

// 7. The tree itself: after 1033D's resets, no skin manifest is at 1.0 or above,
//    except HIP TO BE SQUARE, which Sean ruled (5 Dec) becomes a GALLERIA remix
//    and is left alone.
$high = [];
foreach (glob($root . '/skins/*/manifest.json') ?: [] as $manifest) {
    $slug = basename(dirname($manifest));
    $data = json_decode((string)file_get_contents($manifest), true);
    $version = (string)($data['version'] ?? '');
    if ($slug !== 'hip-to-be-square' && snap_version_series_problem($version) !== '') {
        $high[] = $slug . ' ' . $version;
    }
}
$expect($high === [], 'no skin in the tree is at 1.0 or above: ' . implode(', ', $high));

if ($failures) {
    fwrite(STDERR, "FAIL: skin-packager-web-refuses-1x-regression\n");
    foreach ($failures as $f) fwrite(STDERR, '  - ' . $f . "\n");
    exit(1);
}
echo "PASS: skin-packager-web-refuses-1x-regression ({$checks} checks, the page's own build decision executed)\n";

// ===== SNAPSMACK EOF =====
