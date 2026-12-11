<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/core/version-series.php';  // Epoch-aware since the 1033D re-baseline (PM room 15217): 1:0.9.0 is newer than 2.1.33.

require_once dirname(__DIR__) . '/core/skin-presentation.php';

foreach ([0, 50, 100] as $opacity) {
    $presentation = snapsmack_skin_presentation([
        'ic_scrim' => (string)max(10, min(90, $opacity)),
        'ic_nav_opacity' => (string)$opacity,
        'nav_dropdown_opacity' => (string)$opacity,
    ], 'instant-camera');
    $style = (string)$presentation['style'];
    $expectedScrim = number_format(max(10, min(90, $opacity)) / 100, 2, '.', '');
    if (!str_contains($style, '--ic-scrim:' . $expectedScrim)) {
        throw new RuntimeException("Scrim control failed at {$opacity}.");
    }
    $expectedNav = $opacity === 0 ? '--ic-nav-bg:transparent' : 'rgba(255,255,255,' . number_format($opacity / 100, 2, '.', '') . ')';
    if (!str_contains($style, $expectedNav)) {
        throw new RuntimeException("Navbar opacity control failed at {$opacity}.");
    }
    $expectedDropdown = 'rgba(0,0,0,' . number_format($opacity / 100, 2, '.', '') . ')';
    if (!str_contains($style, '--nav-dropdown-bg:' . $expectedDropdown)
        || !str_contains($style, 'background:var(--nav-dropdown-bg)')) {
        throw new RuntimeException("Dropdown opacity control failed at {$opacity}.");
    }
}

$layout = (string)file_get_contents(dirname(__DIR__) . '/skins/instant-camera/layout.php');
$css = (string)file_get_contents(dirname(__DIR__) . '/skins/instant-camera/style.css');
$manifest = json_decode((string)file_get_contents(dirname(__DIR__) . '/skins/instant-camera/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
if (!str_contains($layout, 'class="ic-scrim"')) throw new RuntimeException('Scrim layer is absent from the owned layout.');
// A FLOOR, not a pin. Pinning the exact version made every legitimate
// skin release fail this test, so the cheap way out was to change the
// files and leave the version alone — which is exactly how sites ended
// up frozen on an old package under a current-looking version number.
if (snap_compare_release_versions(snap_release_version_with_epoch($manifest), '1.0.45', '<')) throw new RuntimeException('INSTANT CAMERA release must stay at or above 1.0.45.');
if (($manifest['options']['ic_post_viewer_backdrop_color']['default'] ?? null) !== '#ffffff'
    || ($manifest['options']['ic_post_viewer_backdrop_opacity']['default'] ?? null) !== '80') {
    throw new RuntimeException('Post viewer must default to the original-strength high-key white veil.');
}
$originalDefaults = [
    'ic_nav_opacity' => '0',
    'ic_nav_opacity_inner' => '',
    'ic_panel_opacity' => '0',
    'ic_frame_border_px' => '0',
    'ic_gap' => '2',
    'ic_blog_title_weight' => '300',
    'ic_tagline_size' => '16',
];
foreach ($originalDefaults as $key => $expected) {
    if (($manifest['options'][$key]['default'] ?? null) !== $expected) {
        throw new RuntimeException("Original INSTANT CAMERA default changed: {$key}");
    }
}
if (isset($manifest['options']['ic_post_bg_color'])) {
    throw new RuntimeException('Legacy Image Page Background still overrides the bounded Solo Background control.');
}
foreach (['class="tg-post-ig-image"', 'class="tg-post-ig-info"', 'class="tg-post-ig-header"', 'class="tg-post-ig-body"', 'class="tg-post-ig-actions"'] as $legacyViewerHook) {
    if (!str_contains($layout, $legacyViewerHook)) throw new RuntimeException("Original post viewer hook is missing: {$legacyViewerHook}");
}
if (!str_contains($layout, 'data-autoopen="1"')) throw new RuntimeException('Direct photograph routes no longer reconnect to the original modal viewer.');
if (!str_contains($layout, 'class="tg-sticky-avatar"')) throw new RuntimeException('Original sticky navigation avatar was not restored.');
if (!preg_match('/\.tg-modal-frame\s*\{[^}]*height:\s*min\(92vh,\s*900px\)/s', $css)
    || !preg_match('/\.tg-post-ig\s*\{[^}]*display:\s*flex[^}]*height:\s*100dvh/s', $css)
    || !preg_match('/\.tg-post-ig-info\s*\{[^}]*flex:\s*0 0 335px/s', $css)) {
    throw new RuntimeException('Original centered print-and-sidebar viewer geometry changed.');
}
if (!preg_match('/\.ic-bg\s*\{[^}]*z-index:\s*0/s', $css)
    || !preg_match('/\.ic-scrim\s*\{[^}]*z-index:\s*1[^}]*opacity:\s*var\(--ic-scrim/s', $css)
    || !preg_match('/\.ic-panel\s*\{[^}]*z-index:\s*2/s', $css)
    || !preg_match('/\.tg-content-wrap\s*\{[^}]*z-index:\s*3/s', $css)) {
    throw new RuntimeException('Scrim is not visibly stacked between the background and content.');
}
if (!preg_match('/\.tg-sticky-nav,\s*\.tg-sticky-nav\.profile-hidden\s*\{\s*background:\s*var\(--ic-nav-bg,\s*transparent\)/s', $css)) {
    throw new RuntimeException('Navbar no longer honors its saved CMS-provided background.');
}
if (!preg_match('/\.tg-sticky-nav-inner\s*\{[^}]*overflow:\s*visible/s', $css)) {
    throw new RuntimeException('Navbar clips CMS-provided child menus.');
}

echo "Instant Camera opacity regression: PASS\n";

// ===== SNAPSMACK EOF =====
