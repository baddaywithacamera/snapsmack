<?php
declare(strict_types=1);

/**
 * TILEZ 0.2.81 option CSS and font emission regression test.
 *
 * Ensures skins/tilez/layout.php emits $view['site']['skin_presentation']['style']
 * and that non-default font/color/layout options produce matching CSS rules and
 * Google Font <link> tags.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/skin-presentation.php';

$pass = 0;
$fail = 0;
function ox(bool $cond, string $label): void {
    global $pass, $fail;
    if ($cond) {
        $pass++;
        echo "  ok    {$label}\n";
    } else {
        $fail++;
        echo "  FAIL  {$label}\n";
    }
}

echo "TILEZ option emission regression\n";

$layout = (string)file_get_contents($root . '/skins/tilez/layout.php');
ox(str_contains($layout, "\$view['site']['skin_presentation']['style']"),
    'tilez/layout.php emits skin_presentation style');

$pres = snapsmack_skin_presentation([
    'active_skin' => 'tilez',
    'tilez_theme_look' => 'dark_teal',
    'body_font_family' => 'Merriweather',
    'body_font_size' => '24',
    'header_font_family' => 'Playfair Display',
    'nav_font_family' => 'Oswald',
    'nav_font_size' => '17',
    'post_title_size' => '34',
    'post_content_width' => '920',
    'page_bg_color' => '#0b2228',
    'body_link_color' => '#ffffff',
], 'tilez');

$style = (string)($pres['style'] ?? '');
ox(str_contains($style, '<style id="snapsmack-declared-skin-style">'), 'emits declared skin style tag');
ox(str_contains($style, 'font-family:"Merriweather"'), 'emits chosen body font Merriweather');
ox(str_contains($style, '.post-content{font-size:24px;}'), 'emits chosen body font size');
ox(str_contains($style, 'family=Merriweather:'), 'attaches Google Fonts link for Merriweather');
ox(str_contains($style, 'family=Playfair+Display:'), 'attaches Google Fonts link for Playfair Display');
ox(str_contains($style, '--tilez-bg:#0b2228;'), 'emits chosen page background color');
ox(str_contains($style, '--tilez-body-link:#ffffff;'), 'emits chosen body link color');
ox(str_contains($style, '.main-menu > li > a, .main-menu a, .mobile-menu a{font-size:17px;}'), 'nav_font_size targets .main-menu > li > a');
// TILEZ 0.2.88 CONTRACT (SS-1761, PM 11798). Post Content Width is plain
// `width` again, so a 1013D core cannot emit the 0.2.86/0.2.87 variable that
// squeezed the post grid; the manifest declares "important" and
// "omit_if_default", so on a current core a DELIBERATE saved width beats the
// stylesheet's !important default and the untouched 800 emits nothing.
// REQUIRES the skin half (TILEZ 0.2.88 manifest flags + .post-inner max-width).
ox(str_contains($style, '.post-inner{width:920px !important;}'),
    'emits the chosen post_content_width so it beats the stylesheet default');
foreach ([[], ['post_content_width' => '800'], ['post_content_width' => '800.9']] as $settings) {
    $default = snapsmack_skin_presentation($settings, 'tilez');
    ox(!str_contains((string)$default['style'], '.post-inner{width:'),
        'a missing or legacy 800px width uses the TILEZ stylesheet default');
}
foreach ([480, 799, 801, 1100] as $width) {
    $custom = snapsmack_skin_presentation(['post_content_width' => (string)$width], 'tilez');
    ox(str_contains((string)$custom['style'], '.post-inner{width:' . $width . 'px !important;}'),
        "honours the saved non-default width {$width}");
}
// THE 1013D FAULT, held: nothing emits the 0.2.86/0.2.87 variable.
foreach ([[], ['post_content_width' => '800'], ['post_content_width' => '920']] as $settings) {
    $any = snapsmack_skin_presentation($settings, 'tilez');
    ox(!str_contains((string)$any['style'], '--tilez-saved-post-width'),
        'no --tilez-saved-post-width is emitted (the variable that squeezed 1013D sites)');
}
$tilezManifest = json_decode((string)file_get_contents($root . '/skins/tilez/manifest.json'), true);
$pcw = $tilezManifest['options']['post_content_width'] ?? [];
ox(($pcw['property'] ?? '') === 'width' && ($pcw['important'] ?? null) === true && !empty($pcw['omit_if_default']),
    'the TILEZ manifest declares plain width, "important": true and omit_if_default');

$css = (string)file_get_contents($root . '/skins/tilez/style.css');
ox(str_contains($css, 'body.tilez-v2 .post-content') && str_contains($css, 'color: var(--tilez-ink)'),
    'tilez style.css overrides hard-coded #282828/#222 with --tilez-ink');
// The 0.2.82 hotfix takes precedence over the legacy 800px value so essays
// and mosaics retain their default width. The compiler overrides it only for
// deliberate custom widths.
// The 0.2.85 default stays, the variable is gone, and the gutter clamp the
// old core min() gave now lives in the skin as max-width.
ox(str_contains($css, 'width: min(var(--tilez-page), calc(100% - 48px)) !important;')
    && !str_contains($css, '--tilez-saved-post-width')
    && (bool)preg_match('/\.post-inner\s*(?:,\s*\.comments-container:has\(> \.ss-community\)\s*)?\{[^}]*max-width:\s*calc\(100% - 48px\)/', $css),
    'tilez keeps the reviewed reading width, and caps a saved width at the page gutter');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);

// ===== SNAPSMACK EOF =====
