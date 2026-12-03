<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Publishing a skin must not erase its curated screenshot list.
 *
 * TILEZ's registry entry carried three snapsmack.ca screenshots at 0.2.85 and
 * had none by 0.2.88, so the gallery modal on baddaywithacamera.ca showed one
 * screen instead of three (rooms 12124, 12127). ALFRED and STANLEY lost theirs
 * the same way. smack-central/sc-skins.php wrote 'screenshots' only from files
 * found in the skin folder, and skin screenshots are served from snapsmack.ca,
 * not shipped in the package (room 12126), so a skin with none got [] on every
 * publish -- while the single 'screenshot' field already fell back to the
 * existing entry.
 *
 * This runs the real helper the packager now calls and checks the packager
 * passes it the existing registry entry.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-screenshots.php';

$fail = 0;
$check = static function (string $what, bool $ok) use (&$fail): void {
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
};

$tilez = ['version' => '0.2.85', 'screenshot' => 'https://snapsmack.ca/img/tilez-primary.png', 'screenshots' => [
    ['src' => 'https://snapsmack.ca/img/tilez-primary.png', 'label' => 'Primary'],
    ['src' => 'https://snapsmack.ca/img/tilez-secondary.png', 'label' => 'Secondary'],
    ['src' => 'https://snapsmack.ca/img/tilez-tertiary.png', 'label' => 'Tertiary'],
]];

$kept = snapsmack_registry_screenshots([], $tilez);
$check('THE FAULT: a skin with no local screenshot files keeps its three curated screenshots',
    count($kept) === 3 && $kept[2]['src'] === 'https://snapsmack.ca/img/tilez-tertiary.png'
    && $kept[1]['label'] === 'Secondary');

$detected = [['src' => 'https://snapsmack.ca/releases/skins/screenshots/x/screenshot-primary.png', 'label' => 'Primary']];
$check('files found in the skin folder still win over the existing list',
    snapsmack_registry_screenshots($detected, $tilez) === $detected);

$check('a skin that never had a list publishes an empty one, not an error',
    snapsmack_registry_screenshots([], []) === []
    && snapsmack_registry_screenshots([], ['screenshots' => 'not a list']) === []);

$dirty = ['screenshots' => [
    ['src' => 'https://snapsmack.ca/img/ok.png', 'label' => 'Primary'],
    ['src' => 'javascript:alert(1)', 'label' => 'Bad'],
    ['src' => '', 'label' => 'Empty'],
    'not a row',
    ['label' => 'No src'],
]];
$clean = snapsmack_registry_screenshots([], $dirty);
$check('only well-formed http(s) rows survive from an existing list',
    count($clean) === 1 && $clean[0]['src'] === 'https://snapsmack.ca/img/ok.png');

$sc = (string)file_get_contents($root . '/smack-central/sc-skins.php');
$code = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $sc);
$check('the packager writes the registry list through the helper, with the existing entry',
    preg_match("~'screenshots'\s*=>\s*snapsmack_registry_screenshots\(\s*\\\$detected_screenshots\s*,\s*\(array\)\(\\\$existing_registry\['skins'\]\[\\\$slug\]~", $code) === 1);
$check('and no longer writes the bare detected list',
    preg_match("~'screenshots'\s*=>\s*\\\$detected_screenshots\s*,~", $code) === 0);

echo "\n";
if ($fail) { echo "FAILED ({$fail})\n"; exit(1); }
echo "ALL PASS\n";

// ===== SNAPSMACK EOF =====
