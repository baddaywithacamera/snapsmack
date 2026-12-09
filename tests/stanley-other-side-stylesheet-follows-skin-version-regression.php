<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1879. STANLEY's other-side.css address must change when the SKIN does.
 *
 * It was versioned by the core version, while style.css carries the skin's.
 * A skin update therefore left the other-side.css address unchanged and a
 * cached copy outlived it: on 2026-12-09 Cloudflare served someshitifound
 * STANLEY 0.3.2's other-side.css under the 0.7.14 layout, which needs the new
 * file to hide its 2024 markup on the classic page.
 *
 * This CALLS snapsmack_public_skin_presentation('stanley', ...) -- the function
 * the view model uses -- and reads the address it builds.
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', '/site/');
if (!defined('SNAPSMACK_VERSION_SHORT')) define('SNAPSMACK_VERSION_SHORT', '9.9.9999D');
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-presentation.php';

$fail = 0;
$check = static function (string $what, bool $ok, string $saw = '') use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok || $saw === '' ? '' : "  [saw: {$saw}]") . "\n";
    if (!$ok) $fail++;
};

$manifest = json_decode((string)file_get_contents($root . '/skins/stanley/manifest.json'), true);
$skinVersion = (string)($manifest['version'] ?? '');
$check('premise: STANLEY declares a version', $skinVersion !== '', $skinVersion);

$p = snapsmack_public_skin_presentation('stanley', [], []);
$url = (string)($p['stanley']['other_side_stylesheet_url'] ?? '');
$check('the address is the STANLEY other-side stylesheet under the site base', str_starts_with($url, '/site/skins/stanley/other-side.css?v='), $url);
$check('it carries the skin version, ' . $skinVersion, str_ends_with($url, '?v=' . rawurlencode($skinVersion)), $url);
$check('it does not carry the core version', !str_contains($url, '9.9.9999D'), $url);
$check('the helper agrees with the address', str_ends_with($url, snapsmack_stanley_other_side_version_query()), $url);

echo $fail ? "FAILED ({$fail})\n" : "PASS: STANLEY's other-side.css follows the skin version\n";
exit($fail ? 1 : 0);

// ===== SNAPSMACK EOF =====
