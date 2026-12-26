<?php
/**
 * SS-2177. The rules of core/photo-technical.php, one stored record at a time.
 *
 * The real-install test (technical-info-every-skin-real-install-regression.php)
 * proves what every skin shows. This one pins the rules that decide it,
 * including the cases a rendered page cannot isolate: a zero typed into an
 * editor field (Muse, room 21380), the rounded shutter one importer stored,
 * and a lone flash "No".
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/photo-technical.php';

$fails = [];
$checks = 0;
$same = static function (string $what, array $stored, array $want) use (&$fails, &$checks): void {
    $checks++;
    $got = snapsmack_photo_technical_fields($stored);
    $ok = $got === $want;
    if (!$ok) $fails[] = $what;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . ($ok ? '' : '   [got ' . json_encode($got) . ', want ' . json_encode($want) . ']') . "\n";
};

// Today's upload: the file's own fraction for focal, flash from the file.
$same('today\'s upload is shown as stored, focal formatted',
    ['camera' => 'NIKON D850', 'lens' => '', 'focal' => '50/1', 'iso' => '200', 'aperture' => 'f/2.8', 'shutter' => '1/125', 'flash' => 'No'],
    ['camera' => 'NIKON D850', 'aperture' => 'f/2.8', 'shutter' => '1/125', 'iso' => '200', 'focal' => '50mm', 'flash' => 'No']);

// Older imports: the camera's own tags only.
$same('older camera tags are formatted the way the editor stores them',
    ['Model' => 'Canon EOS 5D', 'LensModel' => 'EF85mm f/1.8 USM', 'FNumber' => '28/10', 'ExposureTime' => '1/250',
     'ISOSpeedRatings' => 400, 'FocalLength' => '85/1', 'Flash' => 16],
    ['camera' => 'CANON EOS 5D', 'lens' => 'EF85mm f/1.8 USM', 'aperture' => 'f/2.8', 'shutter' => '1/250',
     'iso' => '400', 'focal' => '85mm', 'flash' => 'No']);

// The editor's value wins over the camera's tag.
$same('an editor value wins over the camera tag', ['camera' => 'Leica M6', 'Model' => 'Canon EOS 5D'], ['camera' => 'Leica M6']);

// Nothing invented.
$same('nothing at all gives nothing', [], []);
$same('placeholders give nothing',
    ['camera' => 'Unknown Camera', 'aperture' => 'f/0', 'focal' => '0mm', 'iso' => 'N/A', 'shutter' => 'N/A', 'lens' => '-'], []);
$same('a lone flash "No" (the upload\'s default) gives nothing', ['flash' => 'No'], []);
$same('a lone flash tag gives nothing', ['Flash' => 0], []);
$same('a lone flash "No info" gives nothing', ['flash' => 'No info'], []);
$same('flash "No info" beside a real value is shown as "No info"', ['camera' => 'NIKON D850', 'flash' => 'No info'], ['camera' => 'NIKON D850', 'flash' => 'No info']);
$same('flash beside a real value is kept', ['camera' => 'NIKON D850', 'flash' => 'Yes'], ['camera' => 'NIKON D850', 'flash' => 'Yes']);

// Muse 21380: a zero in an editor number field is empty, and lets the camera tag through.
$same('editor zeros print nothing',
    ['aperture' => '0', 'shutter' => '0', 'iso' => '0', 'focal' => '0'], []);
$same('editor zeros in other spellings print nothing',
    ['aperture' => 'f/0.0', 'shutter' => '0s', 'iso' => '0.0', 'focal' => '0 mm'], []);
$same('an editor zero does not hide the camera tag',
    ['aperture' => '0', 'FNumber' => '56/10', 'focal' => '0', 'FocalLength' => '35/1', 'iso' => '0', 'ISOSpeedRatings' => 800,
     'shutter' => '0', 'ExposureTime' => '1/60'],
    ['aperture' => 'f/5.6', 'shutter' => '1/60', 'iso' => '800', 'focal' => '35mm']);
$same('an impossible fraction (zero below the line) prints nothing and lets the camera tag through',
    ['shutter' => '1/0', 'focal' => '0/0', 'ExposureTime' => '1/500', 'FocalLength' => '24/1'],
    ['shutter' => '1/500', 'focal' => '24mm']);
$same('a zero aperture never becomes "f/0"', ['camera' => 'NIKON D850', 'aperture' => '0'], ['camera' => 'NIKON D850']);
$same('text that is not a number is the owner\'s and is kept', ['camera' => 'NIKON D850', 'shutter' => 'bulb'], ['camera' => 'NIKON D850', 'shutter' => 'bulb']);

// One importer rounded ExposureTime to two decimals: never turned back into a speed.
$same('a rounded decimal exposure is not shown', ['camera' => 'X100V', 'ExposureTime' => '0.01'], ['camera' => 'X100V']);
$same('a long exposure is shown in seconds', ['camera' => 'X100V', 'ExposureTime' => '2'], ['camera' => 'X100V', 'shutter' => '2s']);

// Things that are not technical details never come through.
$same('other stored keys never come through',
    ['camera' => 'NIKON D850', 'Software' => 'GIMP', 'copyright' => 'someone', 'note' => 'x'], ['camera' => 'NIKON D850']);

// The labelled list keeps the fixed order and the 0.7.772D labels.
$checks++;
$labelled = snapsmack_photo_technical_labelled(['flash' => 'No', 'camera' => 'NIKON D850', 'focal' => '50mm']);
$okLabels = $labelled === ['Camera' => 'NIKON D850', 'Focal Length' => '50mm', 'Flash' => 'No'];
if (!$okLabels) $fails[] = 'labels';
echo ($okLabels ? 'PASS ' : 'FAIL ') . 'the labelled list keeps the fixed order and labels' . ($okLabels ? '' : '   [' . json_encode($labelled) . ']') . "\n";

echo $fails ? "\nFAIL: " . count($fails) . " of {$checks} checks failed\n" : "\nPASS: all {$checks} checks\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
