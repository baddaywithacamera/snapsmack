<?php
declare(strict_types=1);

/**
 * SS-2117: an untouched BEATBOX tile has no border between mat and photograph.
 *
 * BEATBOX 0.1.24 added IMAGE FRAME controls with Border Thickness defaulting
 * to "10" in black. 0.1.18 had no frame at all, so every site that never
 * opened those controls gained a 10px black border round every photograph.
 *
 * This runs the two functions a real BEATBOX page request runs, in order:
 * snapsmack_apply_skin_settings() fills the manifest defaults, then
 * snapsmack_grid_frame_items() prepares the tiles the layout prints.
 *
 *   1. untouched settings: border 0, tile not framed (no contain/letterbox).
 *   2. an owner who saved 10 keeps 10 and a framed tile.
 *   3. an owner who saved 0 keeps 0.
 *   4. the manifest default is "0" and "None" is still offered.
 *
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be: // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/public-controller.php';

$pass = 0;
$fail = 0;
function ss2117_check(bool $ok, string $message): void
{
    global $pass, $fail;
    if ($ok) { $pass++; return; }
    $fail++;
    echo "FAIL: {$message}\n";
}

/** The tile a BEATBOX page would print for these stored settings. */
function ss2117_tile(array $stored): array
{
    $settings = $stored + ['active_skin' => 'beatbox'];
    snapsmack_apply_skin_settings($settings, 'beatbox');
    $items = snapsmack_grid_frame_items([['id' => 1, 'img_slug' => 'sample']], $settings, 'beatbox');
    return $items[0] ?? [];
}

// 1. Untouched site.
$untouched = ss2117_tile([]);
ss2117_check(array_key_exists('frame_border', $untouched), 'BEATBOX tiles are no longer prepared with a frame_border.');
ss2117_check((string)($untouched['frame_border'] ?? 'missing') === '0', 'An untouched BEATBOX tile has border ' . var_export($untouched['frame_border'] ?? null, true) . ', not 0.');
ss2117_check(($untouched['is_framed'] ?? null) === false, 'An untouched BEATBOX tile is marked framed, so the photo is inset and letterboxed.');

// 2. Owner saved 10.
$ten = ss2117_tile(['beatbox__bb_frame_border_px' => '10']);
ss2117_check((string)($ten['frame_border'] ?? '') === '10', 'An owner who saved a 10px border lost it.');
ss2117_check(($ten['is_framed'] ?? null) === true, 'An owner who saved a 10px border no longer gets a framed tile.');

// 3. Owner saved 0.
$zero = ss2117_tile(['beatbox__bb_frame_border_px' => '0']);
ss2117_check((string)($zero['frame_border'] ?? '') === '0' && ($zero['is_framed'] ?? null) === false, 'An owner who saved None gets a border.');

// 4. Manifest.
$manifest = json_decode((string)file_get_contents($root . '/skins/beatbox/manifest.json'), true);
$option = $manifest['options']['bb_frame_border_px'] ?? [];
ss2117_check(($option['default'] ?? null) === '0', 'BEATBOX Border Thickness default is not "0".');
ss2117_check(($option['options']['0'] ?? null) === 'None', 'BEATBOX Border Thickness no longer offers None.');

echo ($fail === 0 ? 'PASS' : 'FAIL') . ": SS-2117 untouched BEATBOX tile has no border ($pass ok, $fail fail).\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
