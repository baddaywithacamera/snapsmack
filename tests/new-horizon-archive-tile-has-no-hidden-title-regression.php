<?php
declare(strict_types=1);
/**
 * SS-2013. A NEW HORIZON photo tile is the photograph, as it was in 0.7.188D:
 * the title is the link's tooltip and no text sits inside the tile. The move to
 * strict layouts (5fed93a5b) added an <h2> the tile's frame cut off, in the
 * browser's default blue. Sean's own capture of the archive shows photos only.
 *
 * EXECUTED: the skin's real layout, drawn for an archive, a hashtag and albums.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';

$fails = 0;
$check = static function (string $what, bool $ok) use (&$fails): void {
    if (!$ok) $fails++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};
$tiles = static function (string $kind, array $item) use ($root): array {
    $view = snapsmack_build_skin_view(['status' => 200, 'kind' => $kind, 'items' => [$item], 'navigation' => []], [
        'site_name' => 'Example', 'language' => 'en', 'direction' => 'ltr',
        'skin_style_url' => '/skins/new-horizon/style.css', 'archive_layout' => 'cropped',
    ]);
    ob_start();
    include $root . '/skins/new-horizon/layout.php';
    preg_match_all('#<article class="thumb-container nh-tile">.*?</article>#s', (string)ob_get_clean(), $m);
    return $m[0];
};
$photo = ['img_title' => 'Salt & "Pepper"', 'img_slug' => 'salt', 'img_alt' => 'Two shakers',
          'img_thumb_square' => '/m/t_salt.jpg', 'img_thumb_aspect' => '/m/a_salt.jpg', 'img_file' => '/m/salt.jpg'];
foreach (['archive', 'hashtag'] as $kind) {
    $found = $tiles($kind, $photo);
    $check("{$kind}: one tile is drawn", count($found) === 1);
    $tile = $found[0] ?? '';
    $check("{$kind}: the tile holds no text", $tile !== '' && trim(strip_tags($tile)) === '');
    $check("{$kind}: the title is the link's tooltip, escaped", str_contains($tile, ' title="Salt &amp; &quot;Pepper&quot;"'));
    $check("{$kind}: the photograph keeps its own description", str_contains($tile, 'alt="Two shakers"'));
}
$album = $tiles('albums', ['name' => 'Kitchens', 'url' => '/archive?album=3'])[0] ?? '';
$check('albums: an album still shows its name', str_contains($album, '<h2>Kitchens</h2>'));
$css = (string)file_get_contents($root . '/skins/new-horizon/style.css');
$check('the "More photographs" link has a colour of its own', preg_match('/#nh-sentinel a \{[^}]*\bcolor:/', $css) === 1);

if ($fails) { echo "FAILED ({$fails})\n"; exit(1); }
echo "SS-2013: NEW HORIZON tiles are photographs only\n";
// ===== SNAPSMACK EOF =====
