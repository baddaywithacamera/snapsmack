<?php
declare(strict_types=1);

/**
 * SS-2077: GRAMOFSMACK tile heart (reusing smack-tile-like / tile-like).
 *
 * Verifies:
 *  1. Every manifest with features.instagram_mode === true declares
 *     smack-tile-like in require_scripts and show_tile_likes (default "0" Off).
 *  2. Every non-photogram GRAMOFSMACK layout wires ss-tile-like-host +
 *     snap_render_component('tile-like', ['item' => $item]) on its grid tiles.
 *  3. photogram-grid-cell wraps the anchor and sibling button in
 *     .pg-grid-cell-host.ss-tile-like-host when tile_like is present.
 *  4. The core/public-runtime.php gate leaves tile_like and its assets OFF by
 *     default (and when show_tile_likes === '0'), enables them when '1',
 *     respects community_likes_enabled === '0', and leaves skins without the
 *     manifest option (e.g. glide) always on.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

$root = dirname(__DIR__);
require_once $root . '/core/skin-settings.php';
require_once $root . '/core/skin-manifest.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/tile-like-control.php';
if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
    @session_start();
}

$pass = 0;
$fail = 0;
$check = static function (string $label, bool $ok) use (&$pass, &$fail): void {
    if ($ok) {
        $pass++;
        echo "PASS: $label\n";
    } else {
        $fail++;
        echo "FAIL: $label\n";
    }
};

// 1. Manifest discovery: all instagram_mode skins must opt in with default OFF
$gramSkins = [];
foreach (glob($root . '/skins/*/manifest.json') ?: [] as $manifestPath) {
    $m = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($m) || empty($m['features']['instagram_mode'])) {
        continue;
    }
    $slug = basename(dirname($manifestPath));
    $gramSkins[$slug] = $m;
    $req = is_array($m['require_scripts'] ?? null) ? $m['require_scripts'] : [];
    $opt = $m['options']['show_tile_likes'] ?? null;
    $check("$slug declares smack-tile-like in require_scripts", in_array('smack-tile-like', $req, true));
    $check("$slug declares show_tile_likes option with default '0'",
        is_array($opt)
        && ($opt['default'] ?? null) === '0'
        && ($opt['type'] ?? null) === 'select'
        && ($opt['options']['0'] ?? null) === 'Off'
        && ($opt['options']['1'] ?? null) === 'On');

    if ($slug !== 'photogram') {
        $layout = (string)file_get_contents(dirname($manifestPath) . '/layout.php');
        // BEATBOX's second surface is its search: since 0.1.24 it prints search through core's
        // search-results component and asks it for BEATBOX's tiles with the heart, so the
        // layout itself names the heart once (the grid) and the search surface is checked below.
        $expectedSurfaces = ['game-on' => 3][$slug] ?? 1;
        $check("$slug layout wires ss-tile-like-host and tile-like on all $expectedSurfaces surface(s)",
            substr_count($layout, 'ss-tile-like-host') === $expectedSurfaces
            && substr_count($layout, "snap_render_component('tile-like', ['item' => \$item])") === $expectedSurfaces);
        if ($slug === 'beatbox') {
            require_once $root . '/core/trusted-html.php';
            require_once $root . '/core/skin-render-helpers.php';
            $check('beatbox search asks core for its tiles with the heart',
                (bool)preg_match("/snap_render_component\\('search-results', \\[[^\\n]*'tile_class' => 'bb-tile', 'tile_like' => true/", $layout));
            $heart = '<button class="ss-tile-like" data-image-id="7"></button>';
            $searched = (string)snap_render_component('search-results', ['prefix' => 'bb', 'query' => 'x', 'tile_class' => 'bb-tile', 'tile_like' => true,
                'results' => ['photographs' => [['id' => 7, 'img_slug' => 'p7', 'img_title' => 'Seven', 'img_file' => 'p7.jpg', 'tile_like' => $heart]], 'posts' => []]]);
            $check('beatbox search surface wires ss-tile-like-host and tile-like on its photographs',
                str_contains($searched, 'class="bb-search-result search-result search-result--photograph bb-tile ss-tile-like-host"')
                && substr_count($searched, $heart) === 1);
            $plain = (string)snap_render_component('search-results', ['prefix' => 'bb', 'query' => 'x',
                'results' => ['photographs' => [['id' => 7, 'img_slug' => 'p7', 'img_title' => 'Seven', 'img_file' => 'p7.jpg', 'tile_like' => $heart]], 'posts' => []]]);
            $check('a skin that does not ask gets no heart and no tile class in search', !str_contains($plain, $heart) && !str_contains($plain, 'ss-tile-like-host') && !str_contains($plain, 'bb-tile'));
        }
    } else {
        $pgLayout = (string)file_get_contents(dirname($manifestPath) . '/layout.php');
        $helpersSrc = (string)file_get_contents($root . '/core/skin-render-helpers.php');
        $check('photogram layout delegates grid tiles to photogram-grid-cell and helper wires pg-grid-cell-host ss-tile-like-host',
            str_contains($pgLayout, "snap_render_component('photogram-grid-cell'")
            && str_contains($helpersSrc, 'pg-grid-cell-host ss-tile-like-host'));
    }

    // Declared-assets gate over every instagram_mode skin (unset, explicit '0', explicit '1')
    $hasAsset = static function (array $bundle, string $needle): bool {
        foreach (array_merge($bundle['scripts'] ?? [], $bundle['styles'] ?? []) as $url) {
            if (str_contains((string)$url, $needle)) {
                return true;
            }
        }
        return false;
    };
    $dUnset = snapsmack_skin_declared_assets($m, []);
    $dZero  = snapsmack_skin_declared_assets($m, ['show_tile_likes' => '0']);
    $dOne   = snapsmack_skin_declared_assets($m, ['show_tile_likes' => '1']);
    $check("$slug declared assets (unset): returns neither ss-engine-tile-like.js nor ss-tile-like.css",
        !$hasAsset($dUnset, 'ss-engine-tile-like.js') && !$hasAsset($dUnset, 'ss-tile-like.css'));
    $check("$slug declared assets (0): returns neither ss-engine-tile-like.js nor ss-tile-like.css",
        !$hasAsset($dZero, 'ss-engine-tile-like.js') && !$hasAsset($dZero, 'ss-tile-like.css'));
    $check("$slug declared assets (1): returns both ss-engine-tile-like.js and ss-tile-like.css",
        $hasAsset($dOne, 'ss-engine-tile-like.js') && $hasAsset($dOne, 'ss-tile-like.css'));
}
$check('discovered all 11 instagram_mode skins', count($gramSkins) === 11);

// 2. photogram-grid-cell renders sibling button inside .ss-tile-like-host (never nested in <a>)
$pgOff = (string)snap_render_component('photogram-grid-cell', [
    'item' => ['img_slug' => 'demo', 'img_file' => '/img/demo.jpg', 'img_title' => 'Demo'],
]);
$check('photogram-grid-cell without tile_like emits bare .pg-grid-cell anchor',
    str_starts_with($pgOff, '<a ') && !str_contains($pgOff, 'ss-tile-like-host'));

$pgOn = (string)snap_render_component('photogram-grid-cell', [
    'item' => [
        'img_slug' => 'demo',
        'img_file' => '/img/demo.jpg',
        'img_title' => 'Demo',
        'tile_like' => snap_tile_like_html(77, false),
    ],
]);
$check('photogram-grid-cell with tile_like wraps anchor + sibling button in .pg-grid-cell-host.ss-tile-like-host',
    str_starts_with($pgOn, '<div class="pg-grid-cell-host ss-tile-like-host"><a ')
    && str_contains($pgOn, '</a><button ')
    && str_contains($pgOn, 'class="ss-tile-like"')
    && !preg_match('/<a\b[^>]*>(?:(?!<\/a>).)*<button\b/s', $pgOn));

// 3. Behavioural check of the real core/public-runtime.php manifest-option gate
$rtSrc = (string)file_get_contents($root . '/core/public-runtime.php');
$startMarker = '    $_tileManifestOpts = is_array($input[\'skin_manifest\'][\'options\'] ?? null)';
$endMarker   = '            unset($_tileHtml);';
$sPos = strpos($rtSrc, $startMarker);
$ePos = $sPos !== false ? strpos($rtSrc, $endMarker, $sPos) : false;
$check('extracts real tile-like gate slice from core/public-runtime.php', $sPos !== false && $ePos !== false);

if ($sPos !== false && $ePos !== false) {
    $gateBody = substr($rtSrc, $sPos, $ePos - $sPos + strlen($endMarker));
    // Strip the final asset merge block? Keep it intact by reading through the closing brace of the outer if
    $fullEnd = strpos($rtSrc, "    // Only photo archives", $sPos);
    $gateSlice = $fullEnd !== false ? substr($rtSrc, $sPos, $fullEnd - $sPos) : '';
    $check('extracts full tile-like runtime block including asset delivery', $gateSlice !== '');
    $gateSlice = str_replace('__DIR__', var_export($root . '/core', true), $gateSlice);

    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE snap_likes (post_id INTEGER, user_id INTEGER, guest_hash TEXT)');
    $pdo->exec("INSERT INTO snap_likes (post_id, user_id, guest_hash) VALUES (42, 0, 'test')");

    if (!defined('BASE_URL')) {
        define('BASE_URL', '/');
    }

    $runGate = static function (array $manifest, array $settings) use ($pdo, $gateSlice): array {
        $input = ['skin_manifest' => $manifest];
        $response = [
            'kind' => 'landing',
            'items' => [['id' => 42, 'img_title' => 'Sample']],
            'required_assets' => ['scripts' => [], 'styles' => []],
        ];
        $_tileRequires = is_array($manifest['require_scripts'] ?? null) ? $manifest['require_scripts'] : [];
        eval($gateSlice);
        return $response;
    };

    $beatboxManifest = $gramSkins['beatbox'] ?? [];
    // Default (unset in $settings -> falls back to manifest default '0')
    $resDefault = $runGate($beatboxManifest, ['community_enabled' => '1', 'community_likes_enabled' => '1']);
    $check('default OFF: unset show_tile_likes produces no tile_like HTML',
        empty($resDefault['items'][0]['tile_like']));
    $check('default OFF: unset show_tile_likes adds no ss-tile-like assets',
        !in_array('asset:public:tile-like-js', $resDefault['required_assets']['scripts'] ?? [], true));

    // Explicit '0'
    $resZero = $runGate($beatboxManifest, ['show_tile_likes' => '0', 'community_enabled' => '1', 'community_likes_enabled' => '1']);
    $check('explicit 0: show_tile_likes=0 produces no tile_like HTML',
        empty($resZero['items'][0]['tile_like']));

    // Explicit '1'
    $resOn = $runGate($beatboxManifest, ['show_tile_likes' => '1', 'community_enabled' => '1', 'community_likes_enabled' => '1']);
    $check('explicit 1: show_tile_likes=1 attaches .ss-tile-like button',
        str_contains((string)($resOn['items'][0]['tile_like'] ?? ''), 'data-tile-like="42"'));
    $check('explicit 1: show_tile_likes=1 attaches named tile-like script and style handles',
        in_array('asset:public:ss-engine-tile-like', $resOn['required_assets']['scripts'] ?? [], true)
        && in_array('asset:public:ss-tile-like', $resOn['required_assets']['styles'] ?? [], true));

    // Global likes off overrides show_tile_likes=1
    $resLikesOff = $runGate($beatboxManifest, ['show_tile_likes' => '1', 'community_enabled' => '1', 'community_likes_enabled' => '0']);
    $check('global likes off suppresses tile_like even when show_tile_likes=1',
        empty($resLikesOff['items'][0]['tile_like']));

    // Skin without show_tile_likes option (e.g. glide) remains enabled
    $glideManifest = json_decode((string)file_get_contents($root . '/skins/glide/manifest.json'), true) ?: [];
    $resGlide = $runGate($glideManifest, ['community_enabled' => '1', 'community_likes_enabled' => '1']);
    $check('glide without show_tile_likes option keeps tile_like enabled',
        str_contains((string)($resGlide['items'][0]['tile_like'] ?? ''), 'data-tile-like="42"'));

    // 4. Real declared-asset route: snapsmack_skin_declared_assets() (index.php / public-runtime path)
    $hasAsset = static function (array $bundle, string $needle): bool {
        foreach (array_merge($bundle['scripts'] ?? [], $bundle['styles'] ?? []) as $url) {
            if (str_contains((string)$url, $needle)) {
                return true;
            }
        }
        return false;
    };

    $declUnset = snapsmack_skin_declared_assets($beatboxManifest, []);
    $check('declared assets (unset): returns neither ss-engine-tile-like.js nor ss-tile-like.css',
        !$hasAsset($declUnset, 'ss-engine-tile-like.js') && !$hasAsset($declUnset, 'ss-tile-like.css'));

    $declZero = snapsmack_skin_declared_assets($beatboxManifest, ['show_tile_likes' => '0']);
    $check('declared assets (0): returns neither ss-engine-tile-like.js nor ss-tile-like.css',
        !$hasAsset($declZero, 'ss-engine-tile-like.js') && !$hasAsset($declZero, 'ss-tile-like.css'));

    $declOne = snapsmack_skin_declared_assets($beatboxManifest, ['show_tile_likes' => '1']);
    $check('declared assets (1): returns both ss-engine-tile-like.js and ss-tile-like.css',
        $hasAsset($declOne, 'ss-engine-tile-like.js') && $hasAsset($declOne, 'ss-tile-like.css'));

    $declGlide = snapsmack_skin_declared_assets($glideManifest, []);
    $check('declared assets (glide, no toggle): still returns both ss-engine-tile-like.js and ss-tile-like.css',
        $hasAsset($declGlide, 'ss-engine-tile-like.js') && $hasAsset($declGlide, 'ss-tile-like.css'));
}

echo ($fail === 0 ? 'PASS' : 'FAIL') . ": SS-2077 GRAMOFSMACK tile heart ($pass ok, $fail fail).\n";
exit($fail === 0 ? 0 : 1);
// ===== SNAPSMACK EOF =====
