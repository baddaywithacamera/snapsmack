<?php
declare(strict_types=1);

/**
 * SS-1435 — 50 SHADES shows a menu item's children.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * core/50-shades-page-component.php called the flat 'navigation' component,
 * which prints no children, so a Menu Manager child (Codex measured "Archive"
 * under "Portfolio", room 12876) never reached the page at any width. It now
 * prints the same wrapper filled by the tree renderer the other strict skins
 * use; the skin already styles .nav-has-children and .nav-submenu.
 *
 * EXECUTED: the real component, rendered through a real strict view.
 */

define('SNAPSMACK_SKIN_RENDER', true);
require_once dirname(__DIR__) . '/core/trusted-html.php';
require_once dirname(__DIR__) . '/core/skin-render-helpers.php';
require_once dirname(__DIR__) . '/core/skin-view-contract.php';

$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

// The current page is worked out by the view contract from the request, as in
// production (core/navigation-current.php), so the request is set, not a flag.
$_SERVER['REQUEST_URI'] = '/street';
$navigation = [
    ['label' => 'Home', 'url' => '/'],
    ['label' => 'Portfolio', 'url' => '/portfolio', 'children' => [
        ['label' => 'Archive', 'url' => '/archive'],
        ['label' => 'Street', 'url' => '/street'],
    ]],
    ['label' => 'About', 'url' => '/about'],
];

$view = snapsmack_build_skin_view(['status' => 200, 'kind' => 'archive', 'items' => [], 'navigation' => $navigation], [
    'site_name' => 'Example', 'language' => 'en', 'direction' => 'ltr',
    'skin_style_url' => '/skins/50-shades-of-noah-grey/style.css',
]);
ob_start();
include dirname(__DIR__) . '/core/50-shades-page-component.php';
$html = (string)ob_get_clean();

// Only the header's menu, so nothing else on the page can satisfy a check.
$menu = preg_match('~<nav class="navigation" aria-label="Primary"><ul class="nav-menu">(.*?)</ul></nav>~s', $html, $m) ? $m[1] : '';

echo "\n-- the header menu --\n";
$check('the header prints the same wrapper as before: nav.navigation > ul.nav-menu, exactly once',
    $menu !== '' && substr_count($html, '<ul class="nav-menu">') === 1);
$check('every top-level item is there, in order',
    (bool)preg_match('~>Home</a>.*>Portfolio</a>.*>About</a>~s', $menu));
$check('on /street the child is the current page (li.current-menu-item and aria-current) and Portfolio is its ancestor',
    (bool)preg_match('~<li class="current-menu-item"><a href="/street"[^>]*aria-current="page"~', $menu)
    && (bool)preg_match('~<li class="nav-has-children current-menu-ancestor"[^>]*>\s*<a href="/portfolio"~', $menu));

echo "\n-- the children (the defect) --\n";
$check('the parent with children is marked li.nav-has-children',
    (bool)preg_match('~<li class="nav-has-children[" ][^>]*>\s*<a href="/portfolio"~', $menu));
$check('both children are printed, inside ul.nav-submenu',
    (bool)preg_match('~<ul class="nav-submenu"[^>]*>.*href="/archive"[^>]*>Archive</a>.*href="/street"[^>]*>Street</a>.*</ul>~s', $menu));
$check('the children sit under Portfolio, not after About',
    (int)strpos($menu, '>Archive</a>') < (int)strpos($menu, '>About</a>'));

echo "\n-- source --\n";
$src = (string)file_get_contents(dirname(__DIR__) . '/core/50-shades-page-component.php');
$code = (string)preg_replace('~/\*.*?\*/~s', '', $src);
$check('the component no longer calls the flat navigation component, which prints no children',
    !str_contains($code, "snap_render_component('navigation',"));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1435: 50 SHADES shows menu children ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
