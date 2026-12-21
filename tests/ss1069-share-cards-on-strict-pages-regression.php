<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

// SS-1069. A link shared from a strict skin carried no preview: no title, no
// description, no picture. core/meta.php has always printed the Open Graph and
// Twitter tags, but no strict page runs it. Its selection moved unchanged into
// core/share-card.php; index.php hands the answer to the strict view and the
// CMS's head step prints it into every strict skin's own <head>.
//
// What this checks: the selection rules (Sean's 15 June 2026 rule: a chosen
// picture only, never a logo or the latest photograph), and then EVERY skin
// with a layout, on a photo page, a static page and its landing, rendered
// through snapsmack_render_strict_skin_template, the function index.php uses.
// Each card tag must appear exactly once, carrying the page's own values.

$root = dirname(__DIR__);
define('BASE_URL', '/');
$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['REQUEST_URI'] = '/photo/rusted-gate';
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/constants.php';
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/share-card.php';

$failures = [];
$check = static function (string $what, bool $ok) use (&$failures): void {
    if (!$ok) { printf("  [FAIL] %s\n", $what); $failures[] = $what; }
};
$checked = 0;

echo "SS-1069: share cards on strict pages\n\n";

$settings = [
    'site_name' => 'Example Blog', 'site_tagline' => 'Pictures of walls',
    'site_description' => 'A blog of textures.',
    'site_logo' => 'assets/img/logo.png', 'header_logo_url' => 'assets/img/logo2.png',
];
$photo = [
    'id' => 7, 'img_title' => 'Rusted Gate', 'img_slug' => 'rusted-gate',
    'img_file' => 'img_uploads/2026/12/gate.jpg',
    'img_description' => '<p>An old <b>gate</b> in the snow.</p>', 'img_alt' => 'A rusted iron gate',
    'img_width' => 1600, 'img_height' => 1067, 'img_thumb_square' => 'img_uploads/2026/12/thumbs/t_gate.jpg',
    'img_thumb_aspect' => 'img_uploads/2026/12/thumbs/a_gate.jpg', 'url' => '/photo/rusted-gate',
];

// ---- 1. The selection --------------------------------------------------------
$card = snapsmack_share_card_for_response($settings, ['kind' => 'photo', 'item' => $photo]);
$check('photo: picture is the photograph', $card['image'] === '/img_uploads/2026/12/gate.jpg');
$check('photo: type is article', $card['type'] === 'article');
$check('photo: description is the photo description, tags stripped', $card['description'] === 'An old gate in the snow.');
$check('photo: alt text is the photo ALT', $card['image_alt'] === 'A rusted iron gate');
$check('photo: title is "Page | Site"', $card['title'] === 'Rusted Gate | Example Blog');
$check('photo: url is this page', $card['url'] === 'http://example.test/photo/rusted-gate');

$noAlt = $photo; $noAlt['img_alt'] = '';
$check('photo without ALT: alt text falls back to the title',
    snapsmack_share_card_for_response($settings, ['kind' => 'photo', 'item' => $noAlt])['image_alt'] === 'Rusted Gate');

$card = snapsmack_share_card_for_response($settings, ['kind' => 'landing', 'items' => [$photo]]);
$check('landing, no override: NO picture (never the latest photo, never the logo)', $card['image'] === '');
$check('landing: title is "Site | Tagline"', $card['title'] === 'Example Blog | Pictures of walls');
$check('landing: description is the site description', $card['description'] === 'A blog of textures.');
$check('landing: type is website', $card['type'] === 'website');

$withOverride = $settings + ['og_image_override' => 'media_assets/share.jpg'];
$card = snapsmack_share_card_for_response($withOverride, ['kind' => 'landing', 'items' => [$photo]]);
$check('landing with the owner override: picture is the override',
    $card['image'] === snapsmack_public_brand_image_url('media_assets/share.jpg') && $card['image'] !== '');
$card = snapsmack_share_card_for_response($withOverride, ['kind' => 'photo', 'item' => $photo]);
$check('photo still wins over the override', $card['image'] === '/img_uploads/2026/12/gate.jpg');

$card = snapsmack_share_card_for_response($settings, ['kind' => 'page', 'page_title' => 'About',
    'item' => ['title' => 'About', 'image_asset' => 'media_assets/hero.jpg']]);
$check('page: picture is its hero image', $card['image'] === '/media_assets/hero.jpg');
$check('page: title', $card['title'] === 'About | Example Blog');

$cover = $photo; $cover['img_file'] = 'img_uploads/2026/12/cover.jpg'; $cover['is_cover'] = 1;
$card = snapsmack_share_card_for_response($settings, ['kind' => 'post', 'item' => ['title' => 'A walk'],
    'photographs' => [$photo, $cover]]);
$check('photo post: picture is its cover photograph', $card['image'] === '/img_uploads/2026/12/cover.jpg');

$card = snapsmack_share_card_for_response($settings, ['kind' => 'single', 'page_title' => 'An essay',
    'post' => ['title' => 'An essay', 'excerpt' => 'Written for sharing.', 'cover_url' => 'https://example.test/c.jpg']]);
$check('SMACKTALK essay: description is its excerpt', $card['description'] === 'Written for sharing.');
$check('SMACKTALK essay: picture is its cover', $card['image'] === 'https://example.test/c.jpg');

$tags = snapsmack_share_card_tags(snapsmack_share_card_for_response($settings, ['kind' => 'photo', 'item' => $photo]), ['og:title']);
$check('a tag the page already has is not printed again', !str_contains($tags, 'og:title') && str_contains($tags, 'twitter:title'));
$checked++;

// ---- 2. Every skin, through the strict render ------------------------------
$expect = static function (string $kind) use ($settings, $photo): array {
    $response = [
        'photo' => ['kind' => 'photo', 'item' => $photo, 'comments' => [], 'comments_enabled' => false],
        'page' => ['kind' => 'page', 'page_title' => 'About', 'item' => ['id' => 1, 'title' => 'About', 'slug' => 'about',
            'content' => snapsmack_trusted_html('<p>Words.</p>'), 'image_asset' => 'media_assets/hero.jpg']],
        'landing' => ['kind' => 'landing', 'mode' => 'photoblog', 'items' => [$photo], 'item' => [], 'page' => 1],
        'feed' => ['kind' => 'feed', 'posts' => [], 'items' => [$photo], 'item' => []],
    ][$kind];
    $response['navigation'] = [];
    return [$response, snapsmack_share_card_for_response($settings, $response)];
};

$skins = 0;
foreach (glob($root . '/skins/*/layout.php') ?: [] as $file) {
    $skin = basename(dirname($file));
    $manifest = json_decode((string)@file_get_contents($root . '/skins/' . $skin . '/manifest.json'), true) ?: [];
    $modes = (array)($manifest['modes'] ?? []);
    $landing = ($modes === ['smacktalk']) ? 'feed' : 'landing';
    $rendered = 0;
    foreach (['photo', 'page', $landing] as $kind) {
        [$response, $card] = $expect($kind);
        $view = snapsmack_build_skin_view($response, [
            'site_name' => 'Example Blog', 'tagline' => 'Pictures of walls', 'language' => 'en', 'direction' => 'ltr',
            'skin_slug' => $skin, 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
            'registered_assets' => [], 'owner_custom_code' => '', 'search_dock' => [],
            'skin_presentation' => snapsmack_skin_presentation([], $skin),
            'footer' => ['site_name' => 'Example Blog', 'site_url' => 'https://example.test/', 'slots' => []],
            'share_card' => $card,
        ]);
        ob_start();
        @snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
        $html = (string)ob_get_clean();
        $headEnd = stripos($html, '</head>');
        if ($headEnd === false) continue;   // a skin that draws nothing for this kind
        $rendered++;
        $head = substr($html, 0, $headEnd);
        $one = static function (string $attr, string $name) use ($head): array {
            preg_match_all('~<meta\b[^>]*\b' . $attr . '="' . preg_quote($name, '~') . '"[^>]*\bcontent="([^"]*)"~i', $head, $m);
            return $m[1];
        };
        $want = [
            ['property', 'og:site_name', 'Example Blog'],
            ['property', 'og:title', html_entity_decode($card['title'])],
            ['property', 'og:type', $card['type']],
            ['property', 'og:url', $card['url']],
            ['property', 'og:description', $card['description']],
            ['name', 'twitter:card', $card['image'] !== '' ? 'summary_large_image' : 'summary'],
            ['name', 'twitter:title', html_entity_decode($card['title'])],
        ];
        if ($card['image'] !== '') {
            $want[] = ['property', 'og:image', $card['image']];
            $want[] = ['name', 'twitter:image', $card['image']];
        }
        foreach ($want as [$attr, $name, $value]) {
            $found = $one($attr, $name);
            $check("{$skin} {$kind}: {$name} printed once", count($found) === 1);
            if (count($found) === 1) {
                $check("{$skin} {$kind}: {$name} is the page's own value",
                    html_entity_decode($found[0], ENT_QUOTES) === $value);
            }
        }
        if ($card['image'] === '') {
            $check("{$skin} {$kind}: no picture when none was chosen", $one('property', 'og:image') === []);
        }
        $checked++;
    }
    if ($rendered > 0) $skins++;
    else $check("{$skin}: rendered no page with a <head>", false);
}
$check('every skin was rendered (found ' . $skins . ')', $skins >= 25);

echo "\n  skins rendered: {$skins}, pages checked: {$checked}\n";
if ($failures) {
    echo "\nFAIL: " . count($failures) . " check(s)\n";
    exit(1);
}
echo "\nPASS\n";
// ===== SNAPSMACK EOF =====
