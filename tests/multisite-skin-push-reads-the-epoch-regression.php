<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * The multisite skin pushes must read the version epoch, or a re-baselined
 * skin is skipped as "already current" and the push is reported as a success.
 *
 * WHAT HAPPENED (room 11695-11701, 2 Dec 2026). The owner ran the hub's bulk
 * skin update, was told it worked, and RATIONAL GEO on his site was still the
 * old code. A manual per-site update then applied it at once.
 *
 * WHY. 8faa5eab (27 Nov) re-baselined skin versions behind an epoch: RATIONAL
 * GEO went 2.1.46 -> 0.7.47 with version_epoch 1. It made the per-site Skin
 * Updates screen epoch-aware (skin_registry_compare) and left three hub paths
 * comparing bare numbers: the bulk push, the "only stale" push and the fleet
 * board. Bare, 0.7.47 < 2.1.46, so every spoke still on 2.1.46 was "already
 * current", nothing was sent, and the result line said OK. The heartbeat
 * reported bare numbers too, so the hub had no epoch to read.
 *
 * This test drives the real comparison, the real heartbeat inputs and the real
 * board closure out of smack-multisite.php. The final section is a source
 * check, stated as one: it is the only way to hold the three inline paths.
 */

$root = dirname(__DIR__);
$fail = 0;
function ep_test(bool $ok, string $message): void {
    global $fail;
    echo ($ok ? "PASS " : "FAIL ") . $message . "\n";
    if (!$ok) $fail++;
}

if (session_status() === PHP_SESSION_NONE) { @session_start(); }
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '0.7');
require_once $root . '/core/skin-registry.php';

if (!function_exists('skin_fleet_is_behind')) {
    ep_test(false, 'core/skin-registry.php defines skin_fleet_is_behind() for the hub pushes');
    echo "\nFAILED (1)\n";
    exit(1);
}

// ---------------------------------------------------------------------------
// 1. The comparison, with the shapes the hub actually holds.
// ---------------------------------------------------------------------------
$rg = ['name' => 'RATIONAL GEO', 'version' => '0.7.47', 'version_epoch' => 1,
       'download_url' => 'https://example.test/rational-geo-0.7.47.zip'];

ep_test(skin_fleet_is_behind($rg, '2.1.46') === true,
    'THE FAULT: a spoke on RATIONAL GEO 2.1.46 is BEHIND 0.7.47 epoch 1');
ep_test(skin_fleet_is_behind($rg, '1:0.7.47') === false,
    'a spoke that reports 1:0.7.47 is current and is not re-sent');
ep_test(skin_fleet_is_behind($rg, '1:0.7.46') === true,
    'a spoke on 1:0.7.46 is behind 1:0.7.47');
ep_test(skin_fleet_is_behind($rg, '0.7.47') === true,
    'an older core reporting a bare 0.7.47 is re-sent, never called current by guess');
ep_test(skin_fleet_is_behind($rg, '') === null,
    'a spoke that reported no version is "could not compare", not current');
ep_test(skin_fleet_is_behind(['version' => ''], '2.1.46') === null,
    'a registry entry with no version is "could not compare", not current');

$tilez = ['version' => '0.2.80'];
ep_test(skin_fleet_is_behind($tilez, '0.2.79') === true,  'an ordinary bump without an epoch is still behind');
ep_test(skin_fleet_is_behind($tilez, '0.2.80') === false, 'the same version without an epoch is current');
ep_test(skin_fleet_is_behind($tilez, '0.2.81') === false, 'a newer site is never pushed an older package');

ep_test(skin_fleet_version_label('1:0.7.47') === '0.7.47', 'the epoch is not shown to people: 1:0.7.47 reads 0.7.47');
ep_test(skin_fleet_version_label('2.1.46') === '2.1.46',   'a bare version is shown unchanged');

// ---------------------------------------------------------------------------
// 2. The heartbeat's input carries the epoch, and the value the heartbeat now
//    builds from it round-trips through the comparison.
// ---------------------------------------------------------------------------
// The manifest loader reads the real skins/ folder by slug, so this runs over
// the checkout's own skins. Expected values come from each manifest file read
// raw, never from the code under test; the re-baselined skins are the cases.
$local = skin_registry_local();
$epoch_skins = 0;
foreach (glob($root . '/skins/*/manifest.json') ?: [] as $mf) {
    $slug = basename(dirname($mf));
    $raw  = json_decode((string)file_get_contents($mf), true);
    if (!is_array($raw) || (int)($raw['version_epoch'] ?? 0) <= 0 || !isset($local[$slug])) continue;
    $epoch_skins++;
    $want = (int)$raw['version_epoch'] . ':' . (string)$raw['version'];
    $hb_value = snap_release_version_with_epoch($local[$slug]);
    ep_test($hb_value === $want, "$slug: the heartbeat value is $want (got $hb_value)");
    ep_test(skin_fleet_is_behind($raw, $hb_value) === false, "$slug: the hub reads that report as current");
}
ep_test($epoch_skins > 0, "at least one re-baselined skin was checked (checked $epoch_skins)");

$api = (string)file_get_contents($root . '/core/multisite-api.php');
ep_test((bool)preg_match('/\$installed_skins\[\$_slug\]\s*=\s*function_exists\(\'snap_release_version_with_epoch\'\)\s*\?\s*snap_release_version_with_epoch\(\$_meta\)/', $api),
    'the heartbeat builds installed_skins with snap_release_version_with_epoch()');

// ---------------------------------------------------------------------------
// 3. The fleet board's own closure, lifted out of smack-multisite.php and run.
// ---------------------------------------------------------------------------
$hub = (string)file_get_contents($root . '/smack-multisite.php');
$start = strpos($hub, '$skin_status_for_node = function');
$end   = $start === false ? false : strpos($hub, "\n};", $start);
ep_test($start !== false && $end !== false, 'the fleet board closure is found in smack-multisite.php');
if ($start !== false && $end !== false) {
    $registry_skins = ['rational-geo' => $rg, 'tilez' => $tilez + ['name' => 'TILEZ']];
    // Since 0.7.1052D the board reads each spoke's own track's feed; these
    // spokes have no track, so they read stable, given here as that feed.
    $settings = [];
    $status_feeds = ['stable' => $registry_skins];
    $skin_status_for_node = null;
    eval(substr($hub, $start, $end - $start + 3));
    $stale = $skin_status_for_node(['installed_skins' => json_encode(['rational-geo' => '2.1.46']), 'active_skin' => 'rational-geo']);
    ep_test(($stale['skins']['rational-geo']['state'] ?? '') === 'update',
        'THE BOARD: a spoke on 2.1.46 shows UPDATE, not current');
    $done = $skin_status_for_node(['installed_skins' => json_encode(['rational-geo' => '1:0.7.47']), 'active_skin' => '']);
    ep_test(($done['skins']['rational-geo']['state'] ?? '') === 'current',
        'a spoke reporting 1:0.7.47 shows current');
    ep_test(($done['skins']['rational-geo']['version'] ?? '') === '0.7.47',
        'and the board prints 0.7.47, not 1:0.7.47');
    ep_test(($stale['skins']['rational-geo']['latest_epoch'] ?? null) === 1,
        'the board row carries the registry epoch for the UPDATE ALL form');
}

// ---------------------------------------------------------------------------
// 4. SOURCE CHECK: no skin version in smack-multisite.php is compared bare.
//    Every remaining snap_version_compare() call must be the core version
//    check, whose first argument is SNAPSMACK_VERSION_SHORT.
// ---------------------------------------------------------------------------
// Comments stripped by PHP's own tokenizer: a regex reads the glob string
// 'skins/*/manifest.json' as the start of a block comment and eats the file.
$code = '';
foreach (token_get_all($hub) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $code .= is_array($tok) ? $tok[1] : $tok;
}
$needle = 'snap_version' . '_compare(';
$bare = [];
$offset = 0;
while (($pos = strpos((string)$code, $needle, $offset)) !== false) {
    $args = substr((string)$code, $pos + strlen($needle), 40);
    if (strpos($args, 'SNAPSMACK_VERSION_SHORT') !== 0) {
        $bare[] = trim(substr($args, 0, 40));
    }
    $offset = $pos + 1;
}
ep_test($bare === [], 'smack-multisite.php compares no skin version bare' . ($bare ? ' (found: ' . implode(' | ', $bare) . ')' : ''));

$calls = substr_count((string)$code, 'skin_fleet' . '_is_behind(');
ep_test($calls === 5, 'skin_fleet_is_behind() is called by the five hub comparisons: bulk hub, bulk spoke, stale spoke, stale hub, board (found ' . $calls . ')');
ep_test(str_contains((string)$code, 'name="skin_version_epoch"'), 'the UPDATE ALL form posts the epoch beside the version');

// ---------------------------------------------------------------------------
// 5. THE POST-INSTALL CHECK (SS-1023) READS THE EPOCH TOO (Codex, room 11705).
//    Equal bare numbers are ambiguous after a re-baseline, so a spoke that
//    echoes the right bare version but omits or misstates the epoch of an
//    epoch-bearing push must not be reported as verified.
// ---------------------------------------------------------------------------
$pkg1 = ['skin_slug' => 'rational-geo', 'version' => '0.7.47', 'version_epoch' => 1];
$pkg0 = ['skin_slug' => 'rational-geo', 'version' => '0.7.47', 'version_epoch' => 0];
$sr = ['skin' => 'rational-geo', 'ok' => true, 'version_requested' => '0.7.47', 'version_installed' => '0.7.47'];
ep_test(skin_fleet_verify_result($sr, $pkg1)['state'] === 'epoch_unconfirmed',
    'THE 11705 CASE: right bare version, no epoch reported, epoch-1 push -> NOT verified');
ep_test(skin_fleet_verify_result($sr + ['epoch_installed' => 0], $pkg1)['state'] === 'stale',
    'right bare version but epoch 0 reported for an epoch-1 push -> stale');
ep_test(skin_fleet_verify_result($sr + ['epoch_installed' => 1], $pkg1)['state'] === 'verified',
    'version and epoch both match -> verified');
ep_test(skin_fleet_verify_result($sr, $pkg0)['state'] === 'verified',
    'a push with no epoch is verified by the bare version, exactly as before');
ep_test(skin_fleet_verify_result(['skin' => 'x', 'version_installed' => '1.3.24'], ['skin_slug' => 'x', 'version' => '1.3.25'])['state'] === 'stale',
    'a different version is still stale');
ep_test(skin_fleet_verify_result(['skin' => 'x', 'version_requested' => '1.3.25'], ['skin_slug' => 'x', 'version' => '1.3.25'])['state'] === 'unverified',
    'no version reported is still unverified');
ep_test(str_contains(skin_fleet_verify_result($sr + ['epoch_installed' => 0], $pkg1)['label'], 'wanted 1:0.7.47, has 0:0.7.47'),
    'and the stale line names both epochs');

// ---------------------------------------------------------------------------
// 6. JUDGED AGAINST THE HUB'S PACKAGE, NOT THE SPOKE'S ECHO (Codex, room 11713).
// ---------------------------------------------------------------------------
$echo46 = ['skin' => 'rational-geo', 'ok' => true, 'version_requested' => '0.7.46',
           'version_installed' => '0.7.46', 'epoch_installed' => 1];
ep_test(skin_fleet_verify_result($echo46, $pkg1)['state'] === 'stale',
    'THE 11713 CASE: hub sent 0.7.47, reply echoes 0.7.46/0.7.46 epoch 1 -> stale, not verified');
$good = $sr + ['epoch_installed' => 1];
$v = skin_fleet_verify_push([$pkg1], [$good]);
ep_test(count($v['verified']) === 1 && !$v['stale'] && !$v['unverified'] && !$v['epoch_unconfirmed'],
    'one package, one matching row -> verified');
$v = skin_fleet_verify_push([$pkg1], [$echo46]);
ep_test(count($v['verified']) === 0 && count($v['stale']) === 1, 'the 11713 echo through the whole-reply check -> stale');
$alfred = ['skin_slug' => 'alfred', 'version' => '0.7.36', 'version_epoch' => 1];
$v = skin_fleet_verify_push([$pkg1, $alfred], [$good, $good]);
ep_test(count($v['verified']) === 0 && count($v['unverified']) === 2,
    'a duplicate row for one slug cannot stand in for another: both slugs left unverified (got '
    . count($v['verified']) . ' verified, ' . count($v['unverified']) . ' unverified)');
$v = skin_fleet_verify_push([$alfred], [$good]);
ep_test(count($v['verified']) === 0 && count($v['unverified']) === 2,
    'a row for a skin that was not sent counts for nothing, and the sent one is unverified');
$v = skin_fleet_verify_push([$pkg1], []);
ep_test(count($v['unverified']) === 1, 'a package with no row at all is unverified');
$v = skin_fleet_verify_push([$pkg1], [['skin' => 'rational-geo', 'ok' => false, 'message' => 'x']]);
ep_test(!$v['verified'] && !$v['unverified'] && !$v['stale'],
    'a failed row is left to the failed count, not double-reported');

// The spoke's own epoch reader, lifted from core/multisite-api.php and run
// against the checkout's skins, compared with the raw manifest.
$es = strpos($api, '$ms_skin_epoch_on_disk = static function');
$ee = $es === false ? false : strpos($api, "\n    };", $es);
ep_test($es !== false && $ee !== false, 'the spoke epoch reader is found in core/multisite-api.php');
if ($es !== false && $ee !== false) {
    $ms_skin_epoch_on_disk = null;
    eval(substr($api, $es, $ee - $es + 7));
    $raw_rg = json_decode((string)file_get_contents($root . '/skins/rational-geo/manifest.json'), true);
    ep_test($ms_skin_epoch_on_disk('rational-geo') === (int)($raw_rg['version_epoch'] ?? -1),
        'the spoke reports rational-geo epoch ' . (int)($raw_rg['version_epoch'] ?? -1) . ' from disk');
    ep_test($ms_skin_epoch_on_disk('no-such-skin') === 0, 'and 0 for a skin it does not have');
}
$api_code = '';
foreach (token_get_all($api) as $tok) {
    if (is_array($tok) && in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
    $api_code .= is_array($tok) ? $tok[1] : $tok;
}
ep_test(str_contains($api_code, "'epoch_installed'   => \$ms_skin_epoch_on_disk(\$slug)"),
    'each reinstall-all result carries epoch_installed');
ep_test(str_contains((string)$code, "'version_epoch' => (int)(\$rskin['version_epoch'] ?? 0)"),
    'each bulk package says which epoch it is for');
ep_test(str_contains((string)$code, '$verdict = skin_fleet_verify_push($packages,'),
    'the hub judges each reply through skin_fleet_verify_push against its own packages');
ep_test(str_contains((string)$code, "count(\$verdict['verified']) === count(\$packages)"),
    'a site is OK only when every package it was sent is verified');
ep_test(!str_contains((string)$code, 'version_requested'),
    'the hub no longer reads the spoke\'s echoed version_requested at all');
ep_test(str_contains((string)$code, '&& empty($epoch_unconfirmed)'),
    'an unconfirmed epoch makes the site result not OK');
ep_test(str_contains((string)$code, '$installed_epoch !== $reg_epoch'),
    'the hub\'s own install is checked for the epoch as well');

// ---------------------------------------------------------------------------
// 7. THE SINGLE-SKIN PUSH IS VERIFIED TOO (PM, room 11717). It used to report
//    whatever "ok" the site returned -- the same false success as SS-1023.
// ---------------------------------------------------------------------------
// Which release a package is, from the registry entry with that exact URL --
// right even when the session copy of the registry is stale.
$regfile = sys_get_temp_dir() . '/snapsmack-push-registry-' . getmypid() . '.json';
file_put_contents($regfile, json_encode(['skins' => ['rational-geo' => [
    'version' => '0.7.47', 'version_epoch' => 1, 'download_url' => 'https://example.test/rg-0.7.47.zip']]]));
$_SESSION[skin_registry_cache_key($regfile)] = ['fetched' => time(), 'data' => ['skins' => ['rational-geo' => [
    'version' => '0.7.46', 'version_epoch' => 1, 'download_url' => 'https://example.test/rg-0.7.46.zip']]]];
// Asked first: a URL the session copy names is answered from it, no fetch.
$p46 = skin_registry_package_for_push('rational-geo', 'https://example.test/rg-0.7.46.zip', $regfile);
ep_test(($p46['version'] ?? '') === '0.7.46', 'a URL the session copy describes is identified without a fresh fetch');
$p = skin_registry_package_for_push('rational-geo', 'https://example.test/rg-0.7.47.zip', $regfile);
ep_test($p === ['skin_slug' => 'rational-geo', 'version' => '0.7.47', 'version_epoch' => 1],
    'the package being pushed is identified from the fresh registry when the session copy is stale');
ep_test(skin_registry_package_for_push('rational-geo', 'https://example.test/unknown.zip', $regfile) === null,
    'a URL no registry entry names gives null, so the push cannot be called verified');
@unlink($regfile);
unset($_SESSION['skin_registry_cache']);

// The handler's own verifier closure, lifted out of smack-multisite.php and run.
$vs = strpos($hub, '$push_verify = static function');
$ve = $vs === false ? false : strpos($hub, "\n            };", $vs);
ep_test($vs !== false && $ve !== false, 'the single-push verifier is found in smack-multisite.php');
if ($vs !== false && $ve !== false) {
    $verify_src = substr($hub, $vs, $ve - $vs + 15);
    $make = static function (?array $push_pkg, string $skin_slug) use ($verify_src) {
        $push_verify = null;
        eval($verify_src);
        return $push_verify;
    };
    $pv = $make(['skin_slug' => 'rational-geo', 'version' => '0.7.47', 'version_epoch' => 1], 'rational-geo');
    [$ok, $note] = $pv(['skin' => 'rational-geo', 'version_installed' => '0.7.47', 'epoch_installed' => 1]);
    ep_test($ok === true && str_contains($note, 'Verified'), 'a site now on 0.7.47 epoch 1 is verified');
    [$ok, $note] = $pv(['skin' => 'rational-geo']);
    ep_test($ok === false && str_contains($note, 'NOT VERIFIED'),
        'THE OLD BEHAVIOUR: a site that only says "ok" (an older core) is NOT VERIFIED, not done');
    [$ok, $note] = $pv(['skin' => 'alfred', 'version_installed' => '0.7.47', 'epoch_installed' => 1]);
    ep_test($ok === false && str_contains($note, 'NOT VERIFIED'),
        'THE 11721 CASE: a reply naming ANOTHER skin at the same version and epoch is NOT VERIFIED');
    [$ok, $note] = $pv(['version_installed' => '0.7.47', 'epoch_installed' => 1]);
    ep_test($ok === false, 'a reply that names no skin at all is not verified');
    [$ok, $note] = $pv(['skin' => 'rational-geo', 'version_installed' => '2.1.46', 'epoch_installed' => 0]);
    ep_test($ok === false && str_contains($note, 'STILL ON THE OLD PACKAGE'), 'a site still on 2.1.46 is reported on the old package');
    [$ok, $note] = $pv(['skin' => 'rational-geo', 'version_installed' => '0.7.47', 'epoch_installed' => 0]);
    ep_test($ok === false, 'the right number with the wrong epoch is not verified');
    [$ok, $note] = $make(null, 'rational-geo')(['skin' => 'rational-geo', 'version_installed' => '0.7.47', 'epoch_installed' => 1]);
    ep_test($ok === false && str_contains($note, 'could not match'),
        'when the hub cannot identify the package, the result is NOT VERIFIED');
}
$reinstall_at  = strpos($api_code, "\$sub_action === 'reinstall' &&");
$reinstall_blk = $reinstall_at === false ? '' : substr($api_code, $reinstall_at, 4000);
ep_test(str_contains($reinstall_blk, "'version_installed' => trim((string)(\$on_disk['version'] ?? ''))")
     && str_contains($reinstall_blk, "'epoch_installed'   => (int)(\$on_disk['version_epoch'] ?? 0)"),
    'the single reinstall endpoint reports the version and epoch on disk');
ep_test(str_contains((string)$code, '[$result[\'ok\'], $note] = $push_verify($reply, $np[\'pkg\']);'),
    'a spoke\'s "ok" on the single push goes through the verifier before it counts');
ep_test(str_contains((string)$code, '[$hub_ok, $hub_note] = $push_verify(['),
    'the hub\'s own single-push install goes through the verifier too');
ep_test(str_contains((string)$code, "array_intersect_key(\$data, ['skin' => 1,"),
    'the spoke reply\'s own skin slug is passed to the verifier, not dropped');
ep_test(!str_contains((string)$code, "[['skin' => \$skin_slug, 'ok' => true] + \$reply]"),
    'the verifier no longer fills the reply\'s slug in from the request');
ep_test(str_contains((string)$code, "'skin'              => basename(dirname(\$hub_manifest)),"),
    'the hub\'s own result names the directory actually read');
ep_test(str_contains((string)$code, "'version' => \$np['pkg']['version'] ?? ''"),
    'the single push tells the site which release it is for');

echo "\n";
if ($fail) { echo "FAILED ($fail)\n"; exit(1); }
echo "ALL PASS\n";

// NOT CHECKED here: a real hub pushing to a real spoke over HTTP. The bulk and
// stale push branches are inline in a page behind admin auth; section 4 holds
// them by source. The local fixture walkthrough is the runtime check.

// ===== SNAPSMACK EOF =====
