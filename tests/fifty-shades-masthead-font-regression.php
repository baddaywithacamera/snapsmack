<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/version-series.php';  // Epoch-aware since the 1033D re-baseline (PM room 15217): 1:0.9.0 is newer than 2.1.33.

require_once dirname(__DIR__) . '/core/skin-presentation.php';
require_once dirname(__DIR__) . '/core/trusted-html.php';
require_once dirname(__DIR__) . '/core/skin-render-helpers.php';
require_once dirname(__DIR__) . '/core/skin-view-contract.php';
define('SNAPSMACK_SKIN_RENDER', true);

$root = dirname(__DIR__);
$presentation = snapsmack_skin_presentation([
    'header_font_family' => 'Merriweather',
], '50-shades-of-noah-grey');
$style = (string)($presentation['style'] ?? '');
$manifest = json_decode((string)file_get_contents($root . '/skins/50-shades-of-noah-grey/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
$inventory = include $root . '/core/manifest-inventory.php';

// A FLOOR, not a pin. Pinning the exact version made every legitimate
// skin release fail this test, so the cheap way out was to change the
// files and leave the version alone — which is exactly how sites ended
// up frozen on an old package under a current-looking version number.
if (snap_compare_release_versions(snap_release_version_with_epoch($manifest), '1.5.4', '<')) {
    throw new RuntimeException('50 SHADES OF NOAH GREY release must stay at or above 1.5.4.');
}
if (!isset($inventory['local_fonts']['Merriweather'])
    || ($inventory['local_fonts']['Merriweather']['file'] ?? '') !== 'assets/fonts/Merriweather/Merriweather-Regular.ttf') {
    throw new RuntimeException('Merriweather is absent from the bounded local font inventory.');
}
// DELIVERY, NOT A PARTICULAR HOST.
// This asserted /font.php, the same-origin provider. That encoded the
// 29 September decision the owner has since reversed: "the asset repository
// was only intended for the handful not available from Google." Merriweather,
// Marcellus and Special Elite are in BOTH lists, so they now come from Google
// and the same-origin route no longer carries them. The contract that matters
// is that the chosen face is DELIVERED, by whichever route owns it -- this
// still fails if neither does.
// SS-1519: this asserted `"Merriweather", sans-serif`. Merriweather is a
// serif, and that expectation was the fault being repaired — the compiler
// answered sans-serif for every face that was not monospace, so the masthead
// fell back to a sans whenever the webfont had not arrived. The face and its
// delivery are what this check is for; the generic now has to match the face.
$__fontStyle = $style;
if (!str_contains($style, 'font-family:"Merriweather", serif')
    || !(str_contains($__fontStyle, '/font.php?family=Merriweather') || (str_contains($__fontStyle, 'fonts.googleapis.com') && str_contains($__fontStyle, 'family=Merriweather')))) {
    throw new RuntimeException('The selected 50 SHADES masthead face is not delivered at all.');
}
if (!is_file($root . '/assets/fonts/Merriweather/Merriweather-Regular.ttf')
    || !is_file($root . '/assets/fonts/Merriweather/OFL.txt')) {
    throw new RuntimeException('The Merriweather face or its licence is missing from the shared asset library.');
}

$view = snapsmack_build_skin_view(
    ['status'=>200,'kind'=>'landing','items'=>[],'navigation'=>[]],
    ['site_name'=>'Photowalk.ing','language'=>'en','direction'=>'ltr','skin_style_url'=>'/skins/50-shades-of-noah-grey/style.css','skin_variant_url'=>'/skins/50-shades-of-noah-grey/variant-light.css','skin_presentation'=>$presentation]
);
ob_start();
$rendered = snapsmack_render_strict_skin_template($root . '/skins/50-shades-of-noah-grey', 'layout.php', $view);
$html = (string)ob_get_clean();
if (!$rendered || !str_contains($html, 'font-family:"Merriweather", serif')
    || !(str_contains($html, '/font.php?family=Merriweather')
         || (str_contains($html, 'fonts.googleapis.com') && str_contains($html, 'family=Merriweather')))
    || !str_contains($html, 'variant-light.css')
    || !str_contains($html, 'archive-page')) {
    throw new RuntimeException('The 50 SHADES layout does not emit its generated masthead font presentation.');
}

$photoView = snapsmack_build_skin_view(
    ['status'=>200,'kind'=>'photo','item'=>['id'=>1,'img_title'=>'Photo','img_file'=>'/photo.jpg'],'comments'=>[],'navigation'=>[]],
    ['site_name'=>'Photowalk.ing','language'=>'en','direction'=>'ltr','skin_style_url'=>'/skins/50-shades-of-noah-grey/style.css','skin_variant_url'=>'/skins/50-shades-of-noah-grey/variant-light.css','skin_presentation'=>$presentation]
);
ob_start();
$photoRendered = snapsmack_render_strict_skin_template($root . '/skins/50-shades-of-noah-grey', 'layout.php', $photoView);
$photoHtml = (string)ob_get_clean();
if (!$photoRendered || !preg_match('/<\/article>\s*<div id="infobox">/', $photoHtml)) {
    throw new RuntimeException('The 50 SHADES information panels are inside the flexing photo stage and collapse the photograph.');
}
foreach (['id="page-wrapper"', 'id="scroll-stage"', 'id="fsog-header"', 'id="main-image"',
    'class="nav-links"', 'id="show-details"', 'id="show-comments"', 'id="footer"', 'id="system-footer"'] as $hook) {
    if (!str_contains($photoHtml, $hook)) throw new RuntimeException("The restored 50 SHADES desktop structure lost {$hook}.");
}
$order = array_map(static fn(string $hook): int|false => strpos($photoHtml, $hook), [
    'id="scroll-stage"', 'id="fsog-header"', 'id="fsog-photobox"', 'id="infobox"', 'id="footer"', 'id="system-footer"',
]);
$sortedOrder = $order;
sort($sortedOrder);
if (in_array(false, $order, true) || $order !== $sortedOrder) {
    throw new RuntimeException('The restored 50 SHADES presentation is no longer in its original sibling order.');
}
if (!in_array('smack-footer', $manifest['require_scripts'] ?? [], true)
    || ($inventory['scripts']['smack-footer']['path'] ?? '') !== 'assets/js/ss-engine-footer.js') {
    throw new RuntimeException('The 50 SHADES drawer is not connected to the CMS-owned footer controller.');
}

$skinCss = (string)file_get_contents($root . '/skins/50-shades-of-noah-grey/style.css');
if (!str_contains($skinCss, '.nav-menu > li + li::before')
    || !str_contains($skinCss, 'content: "|"')) {
    throw new RuntimeException('The 50 SHADES header lost its original pipe-separated navigation presentation.');
}

echo "50 SHADES masthead font regression: PASS\n";
// ===== SNAPSMACK EOF =====
