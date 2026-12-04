<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1780: the admin screenshot gate is part of the release runner.
 *
 * Every stable release, and every D build that changes something drawing the
 * admin, must carry a record that the gate passed against the approved
 * baselines -- bound by one SHA-256 over the baseline files, recomputed at
 * check time. The tool runs the gate itself; nobody types a pass.
 *
 * Proved by CALLING the functions (baseline hash, scope, note check, the
 * capture with stand-in run/fail callables so no Apache is needed) and, for
 * the three places release-flow.php wires them in, from source.
 * NOT CHECKED here: a real run of the fixture (Codex's gate, which needs local
 * Apache/PHP/MariaDB), and a real tag.
 */

$root = dirname(__DIR__);
require_once $root . '/tools/_build/release-admin-pixels.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

// --- the baseline hash ------------------------------------------------------
$dir = sys_get_temp_dir() . '/snap-adminpx-' . bin2hex(random_bytes(4));
mkdir($dir, 0777, true);
$make = static function (int $n, bool $env) use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) unlink($f);
    for ($i = 1; $i <= $n; $i++) file_put_contents("{$dir}/shot-{$i}.png", "px {$i}");
    if ($env) file_put_contents("{$dir}/environment.json", '{"chrome":"x"}');
};
$make(14, true);
$check(rf_admin_pixel_baseline_sha256($dir) === '', '14 screenshots is not an approved set');
$make(15, false);
$check(rf_admin_pixel_baseline_sha256($dir) === '', 'no environment.json is not an approved set');
$make(15, true);
$sha = rf_admin_pixel_baseline_sha256($dir);
$check(preg_match('/^[0-9a-f]{64}$/', $sha) === 1, '15 screenshots plus environment.json hash to one SHA-256');
file_put_contents("{$dir}/shot-3.png", 'swapped');
$check(rf_admin_pixel_baseline_sha256($dir) !== $sha, 'changing one screenshot changes the hash');
file_put_contents("{$dir}/shot-3.png", 'px 3');
$check(rf_admin_pixel_baseline_sha256($dir) === $sha, 'and restoring it restores the hash');

// --- which changes draw the admin ------------------------------------------
$scope = rf_admin_pixel_scope([
    'assets/css/admin-theme-geometry-master.css', 'assets/adminthemes/red-john/admin-theme-colours-red-john.css',
    'smack-settings.php', 'core/admin-header.php', 'core/sidebar.php',
    'tools/browser-tests/baselines/admin/dashboard-1920.png',
    'core/gyss-api.php', 'skins/stanley/style.css', 'assets/css/public-base.css', 'index.php', '',
]);
$check($scope === ['assets/adminthemes/red-john/admin-theme-colours-red-john.css', 'assets/css/admin-theme-geometry-master.css',
    'core/admin-header.php', 'core/sidebar.php', 'smack-settings.php', 'tools/browser-tests/baselines/admin/dashboard-1920.png'],
    'admin CSS, admin themes, admin pages, admin chrome and the baselines count; core APIs, skins and public CSS do not');

// --- the note check ---------------------------------------------------------
$good = ['admin_pixels' => 'pass', 'admin_pixels_count' => 15, 'admin_pixels_baseline_sha256' => $sha];
$check(rf_admin_pixel_note_problem($good, $sha) === '', 'a complete record bound to the baselines passes');
$check(str_contains(rf_admin_pixel_note_problem($good, ''), 'no approved baselines'), 'with no baselines in the tree, nothing passes');
foreach ([
    'missing'         => ['admin_pixels', null],
    'failed'          => ['admin_pixels', 'fail'],
    'fewer shots'     => ['admin_pixels_count', 14],
    'other baselines' => ['admin_pixels_baseline_sha256', str_repeat('f', 64)],
] as $label => [$field, $value]) {
    $bad = $good;
    if ($value === null) unset($bad[$field]); else $bad[$field] = $value;
    $check(rf_admin_pixel_note_problem($bad, $sha) !== '', "a record with {$label} is refused");
}

// --- the capture: refuses rather than skips, and binds what it compared ----
$commit = str_repeat('a', 40);
$failer = static function (string $m): never { throw new RuntimeException($m); };
$ran = [];
$runner = static function (array $args) use (&$ran): string { $ran[] = $args; return ''; };
foreach (['SNAPSMACK_ADMIN_PIXEL_APACHE', 'SNAPSMACK_ADMIN_PIXEL_PHP', 'SNAPSMACK_ADMIN_PIXEL_MARIADB', 'SNAPSMACK_ADMIN_PIXEL_PYTHON'] as $v) putenv($v);
try { rf_admin_pixel_capture($commit, $runner, $failer, $dir); $refused = ''; }
catch (RuntimeException $e) { $refused = $e->getMessage(); }
$check(str_contains($refused, 'SNAPSMACK_ADMIN_PIXEL_APACHE') && $ran === [],
    'with no Apache folder configured it REFUSES, and runs nothing');
$make(14, true);
try { rf_admin_pixel_capture($commit, $runner, $failer, $dir); $refused = ''; }
catch (RuntimeException $e) { $refused = $e->getMessage(); }
$check(str_contains($refused, 'no approved baselines'), 'with an incomplete baseline set it refuses');
$make(15, true);
foreach (['SNAPSMACK_ADMIN_PIXEL_APACHE', 'SNAPSMACK_ADMIN_PIXEL_PHP', 'SNAPSMACK_ADMIN_PIXEL_MARIADB'] as $v) putenv("{$v}={$dir}");
// NO DEFAULT PYTHON: the py launcher fails when PHP starts it on Windows
// (Codex measured it on the release host), so the release host must name
// its python.exe. Unset, or a launcher command instead of a file, is refused.
try { rf_admin_pixel_capture($commit, $runner, $failer, $dir); $refused = ''; }
catch (RuntimeException $e) { $refused = $e->getMessage(); }
$check(str_contains($refused, 'SNAPSMACK_ADMIN_PIXEL_PYTHON') && $ran === [],
    'with no python.exe path it REFUSES (no "py -3.10" default), and runs nothing');
putenv('SNAPSMACK_ADMIN_PIXEL_PYTHON=py -3.10');
try { rf_admin_pixel_capture($commit, $runner, $failer, $dir); $refused = ''; }
catch (RuntimeException $e) { $refused = $e->getMessage(); }
$check(str_contains($refused, 'full path of python.exe') && $ran === [], 'a launcher command instead of a file path is refused');
$fakePython = (string)tempnam(sys_get_temp_dir(), 'snap-py');   // outside $dir, which $make empties
putenv("SNAPSMACK_ADMIN_PIXEL_PYTHON={$fakePython}");
$fields = rf_admin_pixel_capture($commit, $runner, $failer, $dir);
$args = $ran[0] ?? [];
$check(count($ran) === 1 && ($args[0] ?? '') === $fakePython
    && str_ends_with(str_replace('\\', '/', (string)($args[1] ?? '')), 'tools/browser-tests/admin-pixel-fixture.py')
    && in_array('--apache', $args, true) && in_array('--output', $args, true) && !in_array('--candidate', $args, true),
    'it runs the gate\'s fixture once, in comparison mode (never --candidate)');
$check(($fields['admin_pixels'] ?? '') === 'pass' && ($fields['admin_pixels_count'] ?? 0) === 15
    && ($fields['admin_pixels_baseline_sha256'] ?? '') === rf_admin_pixel_baseline_sha256($dir),
    'and records a pass bound to the baselines it compared against');
$swapRun = static function (array $a) use ($dir): string { file_put_contents("{$dir}/shot-1.png", 'changed mid-run'); return ''; };
try { rf_admin_pixel_capture($commit, $swapRun, $failer, $dir); $refused = ''; }
catch (RuntimeException $e) { $refused = $e->getMessage(); }
$check(str_contains($refused, 'changed while'), 'a baseline changed during the run is refused');
foreach (['SNAPSMACK_ADMIN_PIXEL_APACHE', 'SNAPSMACK_ADMIN_PIXEL_PHP', 'SNAPSMACK_ADMIN_PIXEL_MARIADB', 'SNAPSMACK_ADMIN_PIXEL_PYTHON'] as $v) putenv($v);
@unlink($fakePython);

// --- release-flow.php wires it in three places -----------------------------
// Raw source: a block-comment strip mangles this file, whose code contains
// glob patterns like skins/*/manifest.json. The needles below are code lines.
$flow = (string)file_get_contents($root . '/tools/release-flow.php');
$check(str_contains($flow, "require_once __DIR__ . '/_build/release-admin-pixels.php';"), 'SOURCE: release-flow loads it');
$stableFn = substr($flow, (int)strpos($flow, 'function rf_release_gate_problem('), 4000);
$check(str_contains($stableFn, '$adminPixelProblem = rf_admin_pixel_note_problem($gate);'),
    'SOURCE: every stable gate check requires the record');
$devFn = substr($flow, (int)strpos($flow, 'function rf_dev_gate_problem('), 4000);
$check(str_contains($devFn, 'if (rf_dev_admin_scope($head) !== []) {') && str_contains($devFn, 'rf_admin_pixel_note_problem($gate)'),
    'SOURCE: a D build that changes the admin requires it');
$check(substr_count($flow, "rf_admin_pixel_capture(\$head, 'rf_run', 'rf_fail')") === 2,
    'SOURCE: gate-note runs the gate itself for both tiers (dev only when the admin changed)');

foreach (glob($dir . '/*') ?: [] as $f) unlink($f);
rmdir($dir);

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
