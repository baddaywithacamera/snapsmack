<?php
/**
 * SS-1069: share tags reach strict pages -- the CMS (value) side.
 *
 * The ticket's closure asks for a check that RENDERS a page and asserts the
 * tags have real values, not that the emitting code exists. This runs the
 * real value function on response shapes from both controllers, passes the
 * result through the REAL snapsmack_build_skin_view() (which drops any site
 * key not on its allowlist -- the trap that kept 50 SHADES's archive toggle
 * off the page), renders the REAL 'share-meta' component from the view, and
 * parses the tags back out.
 *
 * The skin side is one line per layout head; it is Codex's lane. The skins
 * that do not print the component yet are LISTED, not failed, until that work
 * lands; tighten to "all of them" then.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */

$root = dirname(__DIR__);
if (!defined('BASE_URL')) define('BASE_URL', 'https://example.test/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/share-meta.php';

$checks = 0; $fails = [];
$check = static function (string $what, bool $ok, string $saw = '') use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . ($ok || $saw === '' ? '' : "   saw: $saw") . "\n";
    if (!$ok) $fails[] = $what;
};

/** Render exactly as a skin head would, from the built view, and parse the tags. */
$tagsFrom = static function (array $settings, array $response): array {
    $share = snapsmack_share_values($settings, $response, 'https://example.test/', 'https://example.test/the/page');
    $view = snapsmack_build_skin_view($response, ['site_name' => $settings['site_name'] ?? '', 'share' => $share]);
    $html = (string)snap_render_html(snap_render_component('share-meta', ['share' => $view['site']['share'] ?? []]));
    $tags = [];
    preg_match_all('/<meta (property|name)="([^"]+)" content="([^"]*)">/', $html, $m, PREG_SET_ORDER);
    foreach ($m as $t) $tags[$t[2]] = html_entity_decode($t[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return [$tags, $html, $view];
};

$settings = [
    'site_name' => 'Found Textures',
    'site_tagline' => 'Free textures',
    'site_description' => 'A library of photographs.',
];

echo "\nPHOTO PAGE (public controller)\n";
[$t, $html, $view] = $tagsFrom($settings, ['kind' => 'photo', 'item' => [
    'img_file' => 'img_uploads/2026/12/rust.jpg', 'img_title' => 'Rust & <Iron>',
    'img_description' => '<p>Close-up of a rusted gate.</p>', 'img_alt' => 'A rusted gate',
]]);
$check('the built view still carries share (not dropped by the allowlist)', !empty($view['site']['share']['title']));
$check('og:title is "Photo | Site"', ($t['og:title'] ?? '') === 'Rust & <Iron> | Found Textures', $t['og:title'] ?? '');
$check('og:type is article', ($t['og:type'] ?? '') === 'article');
$check('og:image is the photograph, absolute', ($t['og:image'] ?? '') === 'https://example.test/img_uploads/2026/12/rust.jpg', $t['og:image'] ?? '');
$check('og:description is the photo description, as plain text', ($t['og:description'] ?? '') === 'Close-up of a rusted gate.', $t['og:description'] ?? '');
$check('og:image:alt is the photo ALT', ($t['og:image:alt'] ?? '') === 'A rusted gate');
$check('twitter:card is summary_large_image', ($t['twitter:card'] ?? '') === 'summary_large_image');
$check('og:url is the page address', ($t['og:url'] ?? '') === 'https://example.test/the/page');
$check('special characters are escaped in the markup', str_contains($html, 'Rust &amp; &lt;Iron&gt;') && !str_contains($html, '<Iron>'));

echo "\nPOST WITH AN EXCERPT AND A COVER (SMACKTALK single)\n";
[$t] = $tagsFrom($settings, ['kind' => 'single', 'post' => [
    'title' => 'Walking the Line', 'excerpt' => 'Notes from a long walk.',
    'cover_url' => 'https://example.test/img_uploads/cover.jpg',
]]);
$check('og:description is the post EXCERPT (the ticket)', ($t['og:description'] ?? '') === 'Notes from a long walk.', $t['og:description'] ?? '');
$check('og:image is the post cover', ($t['og:image'] ?? '') === 'https://example.test/img_uploads/cover.jpg');
$check('og:type is article', ($t['og:type'] ?? '') === 'article');

echo "\nPOST WITHOUT EXCERPT OR COVER (public controller)\n";
[$t] = $tagsFrom($settings, ['kind' => 'post', 'item' => ['title' => 'Untitled Day']]);
$check('description falls back to the site description', ($t['og:description'] ?? '') === 'A library of photographs.');
$check('no og:image at all (no logo, no latest photo -- Sean, 2026-06-15)', !isset($t['og:image']) && !isset($t['twitter:image']));
$check('twitter:card is summary without an image', ($t['twitter:card'] ?? '') === 'summary');

echo "\nSTATIC PAGE WITH ITS OWN IMAGE\n";
[$t] = $tagsFrom($settings, ['kind' => 'page', 'item' => ['title' => 'About', 'image_asset' => 'media_assets/me.jpg']]);
$check('og:image is the page image', ($t['og:image'] ?? '') === 'https://example.test/media_assets/me.jpg');
$check('og:title is "About | Site"', ($t['og:title'] ?? '') === 'About | Found Textures');

echo "\nHOME PAGE, WITH A SITE SHARE-IMAGE OVERRIDE AND A TITLE TEMPLATE\n";
$withOverride = $settings + ['og_image_override' => 'https://example.test/assets/img/share.jpg', 'seo_title_template' => '{page} — {site}'];
if (!function_exists('snapsmack_public_brand_image_url')) {
    function snapsmack_public_brand_image_url(string $v): string { return $v; }
}
[$t] = $tagsFrom($withOverride, ['kind' => 'landing']);
$check('home title is "Site | Tagline"', ($t['og:title'] ?? '') === 'Found Textures | Free textures', $t['og:title'] ?? '');
$check('the deliberately chosen site override is the image when the page has none', ($t['og:image'] ?? '') === 'https://example.test/assets/img/share.jpg');
[$t] = $tagsFrom($withOverride, ['kind' => 'page', 'item' => ['title' => 'Contact']]);
$check('the title template is applied to a page', ($t['og:title'] ?? '') === 'Contact — Found Textures', $t['og:title'] ?? '');
[$t] = $tagsFrom($withOverride, ['kind' => 'photo', 'item' => ['img_file' => 'a.jpg', 'img_title' => 'A']]);
$check("a photo's own image still wins over the override", ($t['og:image'] ?? '') === 'https://example.test/a.jpg');

echo "\nBOTH CONTROLLERS HAND THE VALUES TO THE VIEW\n";
$index = (string)file_get_contents($root . '/index.php');
$check('SMACKTALK controller: share from its response', str_contains($index, "'share' => snapsmack_share_values(\$settings, \$_smacktalk,"));
$check('public controller: share from its response', str_contains($index, "'share' => snapsmack_share_values(\$settings, \$_public,"));

echo "\nWHICH SKIN HEADS PRINT IT (skin lane; listed, not failed)\n";
$printing = $owed = [];
foreach (glob($root . '/skins/*/manifest.json') as $mf) {
    $slug = basename(dirname($mf));
    $layout = (string)@file_get_contents(dirname($mf) . '/layout.php');
    // A layout that hands its whole page to a core page component has its
    // head THERE; follow the layout's own call rather than guess from names
    // (50-shades-of-noah-grey renders through '50-shades-page').
    $component = '';
    if (preg_match_all("/snap_render_component\(\s*'([a-z0-9-]+-page)'/", $layout, $calls)) {
        foreach ($calls[1] as $name) {
            $pc = $root . '/core/' . $name . '-component.php';
            if (is_file($pc)) $component .= (string)file_get_contents($pc);
        }
    }
    (str_contains($layout . $component, "'share-meta'") ? $printing[] = $slug : $owed[] = $slug);
}
echo "        printing: " . count($printing) . "   still to add the one line: " . count($owed) . "\n";
echo "        " . implode(', ', $owed) . "\n";

echo "\n{$checks} checks, " . count($fails) . " failed\n";
exit($fails ? 1 : 0);
// ===== SNAPSMACK EOF =====
