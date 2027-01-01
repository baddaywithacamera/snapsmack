<?php
declare(strict_types=1);
/**
 * PROTECT THE PACKAGE -- skin packaging, run by the AUTHORITY release's own PHP.
 * SS-1523 item (c). Called by ptp_skins.py; never opens a network connection.
 *
 * WHY THIS IS PHP AND NOT A PYTHON PORT. SMACK CENTRAL's Skin Packager
 * (smack-central/sc-skins.php) holds the rules a skin must pass and the exact
 * way its ZIP is laid out: the authority gate, the package baseline, the
 * not-newer / existing-zip / +1-step order, the screenshot aliases, the
 * SMACKBACK manifest shape. A second copy in Python would drift from it. So
 * this cuts sc-skins.php's per-skin build block out of the AUTHORITY tree by
 * its source markers and runs THAT, with the authority tree's own core files
 * loaded. The output ZIP is what SMACK CENTRAL itself would have built.
 *
 * THE CANDIDATE NEVER JUDGES ITSELF. sc-skins.php:631-638: "The candidate ref
 * must never supply the rules used to judge itself." The authority tree is a
 * published core release (git archive of its tag); the candidate tree is the
 * commit whose skins are packaged. Every rule comes from the authority.
 *
 * NOTHING HERE SIGNS. The block's one signing call is replaced by a marker
 * before it runs, and PTP's Python signs the finished ZIP from the operator's
 * keyring. No key is ever passed to PHP.
 *
 * Input: one argument, the path of a JSON file:
 *   {"authority": dir, "candidate": dir, "candidate_commit": 40-hex,
 *    "registry": path-to-registry.json, "out_dir": dir,
 *    "releases_url": "https://...", "slugs": ["aurora", ...]}
 * Output: JSON on stdout: {"ok": bool, "authority_release": "...",
 *   "results": [ {slug, ok, msg?, zip_path?, registry_entry?} ... ]}
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

const PTP_UNSIGNED = '__PTP_UNSIGNED__';

function ptp_fail(string $why): never
{
    echo json_encode(['ok' => false, 'error' => $why], JSON_UNESCAPED_SLASHES), "\n";
    exit(2);
}

/** The text between two source markers, both required, in order. */
function ptp_cut(string $source, string $from, string $to, bool $include_to = false): string
{
    $a = strpos($source, $from);
    if ($a === false) ptp_fail('marker not found in the authority sc-skins.php: ' . $from);
    $b = strpos($source, $to, $a + strlen($from));
    if ($b === false) ptp_fail('end marker not found in the authority sc-skins.php: ' . $to);
    return substr($source, $a, ($include_to ? $b + strlen($to) : $b) - $a);
}

/** Replace exactly one occurrence, or refuse: a drifted source must not run half-patched. */
function ptp_replace_once(string $haystack, string $needle, string $with): string
{
    $count = substr_count($haystack, $needle);
    if ($count !== 1) ptp_fail("expected one '{$needle}' in the authority build block, found {$count}");
    return str_replace($needle, $with, $haystack);
}

$config_path = $argv[1] ?? '';
$config = is_file($config_path) ? json_decode((string)file_get_contents($config_path), true) : null;
if (!is_array($config)) ptp_fail('usage: php ptp_skin_gate.php <config.json>');
foreach (['authority', 'candidate', 'candidate_commit', 'registry', 'out_dir', 'releases_url', 'slugs'] as $k) {
    if (!array_key_exists($k, $config)) ptp_fail('config is missing ' . $k);
}
$authority = rtrim(str_replace('\\', '/', (string)$config['authority']), '/');
$candidate = rtrim(str_replace('\\', '/', (string)$config['candidate']), '/');
$commit = (string)$config['candidate_commit'];
if (preg_match('/^[a-f0-9]{40}$/D', $commit) !== 1) ptp_fail('candidate_commit must be a full 40-hex commit');

// ── THE AUTHORITY'S OWN CORE ────────────────────────────────────────────────
foreach (['version-series.php', 'skin-version-digest.php', 'skin-security-policy.php', 'skin-screenshots.php'] as $file) {
    if (!is_file("{$authority}/core/{$file}")) ptp_fail("the authority release has no core/{$file}");
    require_once "{$authority}/core/{$file}";
}
$authority_release = '';
$constants = @file_get_contents("{$authority}/core/constants.php");
if (is_string($constants)
    && preg_match("/define\(\s*'SNAPSMACK_VERSION_SHORT'\s*,\s*'([0-9][0-9A-Za-z.]*)'/", $constants, $m) === 1) {
    $authority_release = $m[1];
}

$page = str_replace("\r\n", "\n", (string)@file_get_contents("{$authority}/smack-central/sc-skins.php"));
if ($page === '') ptp_fail('the authority release has no smack-central/sc-skins.php');

// RELEASES_DIR and RELEASES_URL, as sc-config.php defines them before
// sc-skins.php runs. They must exist before the eval below: since a6b3d32f3
// (24 December 2026) the text it runs ends with the stable/dev feed
// variables, which read RELEASES_DIR at the top level of the page.
$out_dir = rtrim(str_replace('\\', '/', (string)$config['out_dir']), '/');
if (!is_dir("{$out_dir}/skins") && !@mkdir("{$out_dir}/skins", 0755, true)) ptp_fail('could not create the output folder');
define('RELEASES_DIR', $out_dir);
define('RELEASES_URL', rtrim((string)$config['releases_url'], '/'));

// sc_read_manifests(), exactly as the authority defines it.
eval(ptp_cut($page, 'function sc_read_manifests(string $skins_dir): array {', "\n// ── Load existing registry"));

// Use the authority's package directory. Authorities before separate skin
// feeds wrote directly to skins/. A package without screenshots still needs
// its output directory created before the build block opens the ZIP.
$package_dir = $feed_dir ?? (rtrim(RELEASES_DIR, '/') . '/skins');
if (!is_dir($package_dir) && !@mkdir($package_dir, 0755, true) && !is_dir($package_dir)) {
    ptp_fail('could not create the skin package output folder');
}

// The per-skin build block: from the manifest lookup to the end of the
// success result. Two textual changes, each asserted to happen exactly once,
// make it runnable here without changing a rule:
//   - the authority root and the screenshot helper point at the AUTHORITY tree
//     (in SMACK CENTRAL they are dirname(__DIR__), its own install);
//   - the signature is left to PTP: the signing call becomes a marker.
$block = ptp_cut($page, '$meta         = $repo_skins[$slug];',
    "'files'     => \$file_count,\n                ];", true);
$block = ptp_replace_once($block, '$sc_authority_root = dirname(__DIR__);', '$sc_authority_root = $PTP_AUTHORITY;');
$block = str_replace("require_once __DIR__ . '/../core/skin-screenshots.php';", '', $block);
$block = ptp_replace_once($block, 'sodium_bin2hex(sodium_crypto_sign_detached($zip_data, $privkey))', "'" . PTP_UNSIGNED . "'");

// ── THE CANDIDATE ────────────────────────────────────────────────────────────
$baseline_raw = @file_get_contents("{$candidate}/tests/fixtures/skin-version-content-baseline.json");
$baseline = is_string($baseline_raw) ? json_decode($baseline_raw, true) : null;
if (!is_array($baseline) || ($baseline['schema_version'] ?? null) !== 2 || !is_array($baseline['skins'] ?? null)) {
    ptp_fail('the candidate commit has no readable skin version baseline');
}
$candidate_constants = @file_get_contents("{$candidate}/core/constants.php");
$candidate_release = (is_string($candidate_constants)
    && preg_match("/define\(\s*'SNAPSMACK_VERSION_SHORT'\s*,\s*'([0-9][0-9A-Za-z.]*)'/", $candidate_constants, $m) === 1)
    ? $m[1] : '';

$registry = json_decode((string)@file_get_contents((string)$config['registry']), true);
if (!is_array($registry) || !is_array($registry['skins'] ?? null)) ptp_fail('the registry copy could not be read');

// The variables the block reads, named as sc-skins.php names them.
$PTP_AUTHORITY = $authority;
$tmp_dir = $candidate . '/';
$source = ['commit' => $commit, 'release' => $candidate_release, 'skins' => $baseline['skins']];
$ref = $commit;
$repo_skins = sc_read_manifests($candidate . '/skins/');
$existing_registry = $registry;
$privkey = '';
$_POST = [];
$published_zips = [];
$previous_zips = [];
$promotion = null; // This workflow packages reviewed source directly.

$results = [];
foreach ((array)$config['slugs'] as $slug) {
    $slug = preg_replace('/[^a-z0-9-]/', '', (string)$slug);
    $build_results = [];
    if (!isset($repo_skins[$slug])) {
        $results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Skin not found.'];
        continue;
    }
    // Belt and braces: an authority older than 1033D has no series gate in its
    // build block, but its version-series.php has the function. PTP applies it
    // regardless, so no PTP package is ever at 1.0 or above.
    $series = snap_version_series_problem((string)$repo_skins[$slug]['version']);
    if ($series !== '') {
        $results[] = ['slug' => $slug, 'ok' => false, 'msg' => 'Refused: ' . $series];
        continue;
    }
    // The block's `continue` belongs to a per-skin loop, so it runs inside one.
    eval('foreach ([1] as $__ptp) { ' . $block . ' }');
    $result = $build_results[0] ?? ['slug' => $slug, 'ok' => false, 'msg' => 'The build block produced no result.'];
    if (!empty($result['ok'])) {
        $result['zip_path'] = rtrim($package_dir, '/') . '/' . $result['zip_name'];
        $result['registry_entry'] = $existing_registry['skins'][$slug];
    }
    $results[] = $result;
}

echo json_encode([
    'ok' => true,
    'authority_release' => $authority_release,
    'candidate_release' => $candidate_release,
    'candidate_commit' => $commit,
    'results' => $results,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

// ===== SNAPSMACK EOF =====
