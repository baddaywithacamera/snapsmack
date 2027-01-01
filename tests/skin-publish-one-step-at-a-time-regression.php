<?php
declare(strict_types=1);
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the PHP SNAPSMACK EOF marker.

/**
 * SS-1819: a skin is published one step at a time.
 *
 * On 5 December the Skin Packager published NEW HORIZON 1.3.48 over a registry
 * holding 1.3.46, so 1.3.47 was never published; it refused only a version
 * that was not newer. Runs the real snap_skin_publish_step_problem() on the
 * cases that matter, including the ones it must NOT refuse: the skins already
 * published at 1.x and 2.x (whether they may stay there is Sean's decision,
 * not this gate's) and an epoch re-baseline.
 *
 * The packager's own refusal paths, run end to end against the real
 * sc-skins.php, are in tests/skin-packager-reviewed-source.py. That file is not
 * run by the PHP suite, so the order of the three refusals in sc-skins.php is
 * also checked here.
 */

$root = dirname(__DIR__);
require_once $root . '/core/version-series.php';

$fails = [];
$checks = 0;
$check = static function (bool $ok, string $what, string $saw = '') use (&$fails, &$checks): void {
    $checks++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   [saw: {$saw}]") . "\n";
    if (!$ok) $fails[] = $what;
};
$step = static fn(string $v, ?string $published, int $ce = 0, int $pe = 0): string =>
    snap_skin_publish_step_problem(['version' => $v, 'version_epoch' => $ce],
        $published === null ? null : ['version' => $published, 'version_epoch' => $pe]);

echo "SS-1819: a skin is published one step at a time\n\n";

$p = $step('1.3.48', '1.3.46');
$check($p !== '' && str_contains($p, 'the next is 1.3.47'),
    'THE FAULT: NEW HORIZON 1.3.48 over a published 1.3.46 is refused, naming 1.3.47', $p);
$check($step('1.3.47', '1.3.46') === '', 'NEW HORIZON 1.3.47 over 1.3.46 is the next step and passes');
$p = $step('0.3.5', '0.3.3', 1, 1);
$check($p !== '' && str_contains($p, 'the next is 0.3.4'),
    'STANLEY 1:0.3.5 over a published 1:0.3.3 is refused, naming 0.3.4', $p);
$check($step('0.3.4', '0.3.3', 1, 1) === '', 'STANLEY 1:0.3.4 over 1:0.3.3 passes');
$check($step('0.3.4', '0.3.4', 1, 1) !== '', 'the same version again is refused');
$check($step('0.7.1008', '0.7.1007D') !== '', 'dropping the build letter is refused');

// What it must NOT refuse.
$check($step('2.0.35', '2.0.34') === '', 'PHOTOGRAM 2.0.35 over 2.0.34 passes: being at 2.x is not this rule\'s question');
$check($step('0.7.31', '1.0.30', 1, 0) === '', 'an epoch re-baseline (ALFRED 1.0.30 -> 1:0.7.31) is left to the epoch comparison');
$check($step('0.3.1', '0.2.9') === '', 'a change of series in the same epoch is left to the other checks');
$check($step('0.1.0', null) === '' && $step('0.1.0', '') === '', 'nothing published yet: any version is a valid first');
$check($step('beta', '0.3.3') === '', 'an unreadable version is left to the other checks, not refused here');

$check(snap_skin_next_track_version('0.9.2', 'dev') === '0.9.3D', 'first dev number follows the stable baseline');
$check(snap_skin_next_track_version('0.9.3D', 'dev') === '0.9.4D', 'dev advances by one');
$check(snap_skin_next_track_version('0.9.2', 'stable') === '0.9.3', 'stable advances by one after multiple dev builds');
$check(snap_skin_next_track_version('0.1.25', 'dev') === '0.1.26D', 'first dev-only build advances its manifest number');
$check(snap_skin_track_publish_problem(['version' => '0.9.3', 'status' => 'stable'], 'stable') === '',
    'a plain stable version can publish to the stable feed');
$check(snap_skin_track_publish_problem(['version' => '0.9.3D', 'status' => 'stable'], 'stable') !== '',
    'a D version cannot publish to the stable feed');
$check(snap_skin_track_publish_problem(['version' => '0.9.3', 'status' => 'beta'], 'stable') !== '',
    'a beta skin cannot publish to the stable feed');
$check(snap_skin_track_publish_problem(['version' => '0.1.16', 'status' => 'beta'], 'stable', 'telegram') === '',
    'stable retains the existing automatically maintained Telegram beta package');
$check(snap_skin_track_publish_problem(['version' => '0.1.16D', 'status' => 'beta'], 'stable', 'telegram') !== '',
    'the automatic phone exception never admits a D package on stable');
$check(snap_skin_track_publish_problem(['version' => '0.1.26D', 'status' => 'development'], 'dev') === '',
    'a development skin can publish a D version to the dev feed');
$check(snap_skin_track_publish_problem(['version' => '0.9.3', 'status' => 'stable'], 'dev') !== '',
    'a plain version cannot publish to the dev feed');
$check(snap_skin_track_publish_problem(['version' => '0.9.3d', 'status' => 'stable'], 'dev') !== '',
    'the published D suffix is uppercase');

// The packager applies the refusals in the order that keeps each message true.
$page = (string)file_get_contents($root . '/smack-central/sc-skins.php');
$notNewer = strpos($page, 'if ($not_newer) {');
$zip      = strpos($page, 'if (is_file($zip_path)) {');
$stepAt   = strpos($page, 'snap_skin_publish_step_problem($meta');
$sign     = strpos($page, 'sodium_crypto_sign_detached($zip_data');
$check($notNewer !== false && $zip !== false && $stepAt !== false && $sign !== false
       && $notNewer < $zip && $zip < $stepAt && $stepAt < $sign,
    'sc-skins.php checks not-newer, then an existing zip, then the step, all before anything is signed');
$check(!str_contains($page, 'already published or older'),
    'the one message that covered two different reasons is gone (SS-1798)');

echo "\n";
if ($fails) {
    fwrite(STDERR, 'SS-1819 FAILED -- ' . count($fails) . " check(s):\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "SS-1819: PASS ({$checks} checks).\n";
// ===== SNAPSMACK EOF =====
