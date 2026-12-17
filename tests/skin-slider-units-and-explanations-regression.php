<?php
declare(strict_types=1);
/**
 * SS-2019. The skin settings page wrote PX after every slider that named no
 * unit, so Feed Rollback's months read "2PX", and it printed a control's
 * explanation only for images and text boxes.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
require_once $root . '/core/skin-settings.php';
$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

foreach ([
    'months, with one month singular' => [['label' => 'Rollback Age Cutoff (Months)'], [' MONTHS', ' MONTH']],
    'milliseconds' => [['label' => 'Transition Speed (ms)'], ['MS', 'MS']],
    'per cent' => [['label' => 'Footer Opacity (%)', 'property' => '--footer-opacity'], ['%', '%']],
    'pixels named in the label' => [['label' => 'Rule 1 Thickness (px)'], ['PX', 'PX']],
    'an ordinary CSS property is pixels' => [['label' => 'Main Canvas Width', 'property' => 'max-width'], ['PX', 'PX']],
    'a count is a bare number' => [['label' => 'Grid Columns', 'property' => '--grid-cols'], ['', '']],
    'a plain setting is a bare number' => [['label' => 'Posts Per Page'], ['', '']],
    'a unit the skin names wins' => [['label' => 'Anything (px)', 'unit' => 'rem'], ['REM', 'REM']],
    'an empty unit stays empty' => [['label' => 'Scale', 'property' => 'width', 'unit' => ''], ['', '']],
] as $what => [$control, $want]) {
    $check($what, snapsmack_slider_unit($control) === $want);
}

// Every real slider that names no unit: PX only where it means pixels.
$sliders = [];
foreach (glob($root . '/skins/*/manifest.json') ?: [] as $file) {
    foreach ((json_decode((string)file_get_contents($file), true)['options'] ?? []) as $key => $control) {
        if (is_array($control)) $sliders[basename(dirname($file)) . ' ' . $key] = $control;
    }
}
$inventory = require $root . '/core/manifest-inventory.php';
foreach ($inventory['scripts'] ?? [] as $engine => $entry) {
    foreach ($entry['controls'] ?? [] as $key => $control) $sliders[$engine . ' ' . $key] = $control;
}
$sliders = array_filter($sliders, static fn($c) => in_array($c['type'] ?? '', ['range', 'range_numeric'], true) && !isset($c['unit']));
$wrong = array_filter($sliders, static function ($c): bool {
    $property = (string)($c['property'] ?? '');
    $pixels = preg_match('/\(px\)/i', $c['label']) === 1 || ($property !== '' && !str_starts_with($property, '--'));
    return (snapsmack_slider_unit($c)[0] === 'PX') !== $pixels;
});
$check(count($sliders) . ' real sliders name no unit', count($sliders) > 50);
$check('none of them is called pixels wrongly: ' . implode(', ', array_keys($wrong)), $wrong === []);
$check("AURORA's Wave Speed is a bare number", snapsmack_slider_unit($sliders['aurora au_wave_speed'] ?? ['label' => '(px)']) === ['', '']);
$check('the engine sliders are among them', isset($sliders['smack-slider slider_speed']));

$page = (string)file_get_contents($root . '/smack-skin.php');
$check('every slider kind on the page uses it', substr_count($page, 'snapsmack_slider_unit($o)') === 3);
$hint = strpos($page, "if (!empty(\$o['hint']))");
$last = strpos($page, "<input type=\"text\" name=\"skin_opt[<?php echo \$k; ?>]\"");
$check('the explanation is printed once, after every kind of control',
    $hint !== false && $last !== false && $hint > $last && substr_count($page, "\$o['hint']))") === 2);

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2019: sliders show their own unit and controls show their explanation\n";
// ===== SNAPSMACK EOF =====
