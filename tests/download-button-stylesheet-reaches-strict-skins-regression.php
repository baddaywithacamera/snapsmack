<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * SS-1059: a photo page that offers a download also gets the button's
 * stylesheet, on a strict skin.
 *
 * assets/css/public-download-overlay.css was linked only by
 * core/footer-scripts.php, the legacy path. On a strict skin the button had
 * markup and no styling; TRUE GRIT shows one only because it copied the CSS
 * into its own sheet (Codex 13105). The runtime now requests the registered
 * handle whenever it prepares a download link.
 *
 * NOT covered here: the eight skins whose layouts lost the component call in
 * 592f1ae4. Their placement is skin layout work, tracked separately.
 */

$root = dirname(__DIR__);
require_once $root . '/core/asset-registry.php';
if (!defined('BASE_URL')) define('BASE_URL', '/');
require_once $root . '/core/public-runtime.php';

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$asset = snapsmack_asset_by_handle('asset:public:public-download-overlay');
$check(($asset['path'] ?? '') === 'assets/css/public-download-overlay.css' && ($asset['type'] ?? '') === 'style'
    && ($asset['scope'] ?? '') === 'public' && is_file($root . '/' . ($asset['path'] ?? '-')),
    'the handle resolves to the public download stylesheet, which exists');

$with = snapsmack_public_download_link_assets(['item' => ['id' => 4, 'download_link' => ['url' => 'https://drive.google.com/uc?export=download&id=X', 'external' => true]],
    'required_assets' => ['styles' => ['asset:public:page-static']]]);
$check(in_array('asset:public:public-download-overlay', $with['required_assets']['styles'] ?? [], true),
    'THE FAULT: a response with a download link requests the button stylesheet');
$check(in_array('asset:public:page-static', $with['required_assets']['styles'] ?? [], true),
    'and keeps the styles it already had');
$twice = snapsmack_public_download_link_assets($with);
$check(count(array_keys($twice['required_assets']['styles'], 'asset:public:public-download-overlay', true)) === 1,
    'asking twice requests it once');

$without = ['item' => ['id' => 4], 'required_assets' => ['styles' => ['asset:public:page-static']]];
$check(snapsmack_public_download_link_assets($without) === $without, 'a response with no download link is unchanged');
$blank = ['item' => ['id' => 4, 'download_link' => ['url' => '  ']]];
$check(snapsmack_public_download_link_assets($blank) === $blank, 'nor is one whose link is blank');

// The runtime asks for it right where it prepares the link.
$runtime = (string)file_get_contents($root . '/core/public-runtime.php');
$prep = strpos($runtime, "\$response['item']['download_link'] = [");
$call = strpos($runtime, '$response = snapsmack_public_download_link_assets($response);');
$check($prep !== false && $call !== false && $call > $prep && $call - $prep < 1200,
    'the runtime requests it immediately after preparing the link');
// And index.php prints whatever the runtime requested.
$check(str_contains((string)file_get_contents($root . '/index.php'), "snapsmack_merge_registered_assets(\n                \$_registered_skin_assets,\n                \$_public['required_assets']"),
    'index.php merges the runtime\'s requested assets into the page');

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
