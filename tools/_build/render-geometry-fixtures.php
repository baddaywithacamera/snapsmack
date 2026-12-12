<?php
declare(strict_types=1);

// SNAPSMACK_EOF_HEADER
// Last non-empty line must be: // ===== SNAPSMACK EOF =====

/**
 * Render every skin's pages as self-contained HTML a browser can measure.
 *
 * WHY. Every check in this suite reads HTML: is the class there, is the
 * element there, does the markup match. Sean's faults are widths -- a hero
 * wider than the text under it, a title with no gap below the navigation,
 * uneven space either side of a nav separator. A width does not exist until a
 * browser lays the page out, so every one of those passed every gate and
 * landed on his screen, and he found them by opening sites one at a time.
 *
 * This writes the pages out with their REAL stylesheets inlined, so a browser
 * can be pointed at them with no server, no network and no site. Asset
 * resolution is the same path the runtime uses, via core/asset-registry.php,
 * because the whole point is to measure what a skin actually receives.
 *
 * DETERMINISM. Every photograph is a data-URI SVG of a stated intrinsic size,
 * so a measurement is reproducible and never depends on a download. A real
 * JPEG would make the numbers depend on the network.
 *
 * This file is deliberately runnable in an OLD checkout as well as this one:
 * it is copied into a detached worktree at the September reference commit so
 * the same generator produces both sides of the comparison. Keep it free of
 * anything added after that commit.
 *
 *   php tools/_build/render-geometry-fixtures.php <out-dir>
 *   php tools/_build/render-geometry-fixtures.php <out-dir> <settings.json>
 *
 * The settings file may instead list several states of the same skins,
 * {"variants": [{"id": "<file-prefix>", "skin": "<skin>", "settings": {...}}]},
 * each written as <id>--<page>.html, so a whole skin's controls are drawn in
 * one run.
 *
 * With a settings file ({"<skin>": {"<setting_key>": "<value>"}}) only the
 * skins it names are drawn, each as a site with exactly those settings saved:
 * the skin's option CSS is compiled by the CMS's own compiler
 * (snapsmack_recompile_public_skin_css, against a throwaway in-memory
 * database) and placed where core/meta.php prints it, and the same settings
 * reach the skin's presentation. That is what lets SS-1907 draw a control in
 * two states and see whether the page changes. Without the file, output is
 * exactly as before.
 */

$root = dirname(__DIR__, 2);
$out  = $argv[1] ?? ($root . '/.geometry-fixtures');

if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once __DIR__ . '/fixture-head.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/archive-controls.php';

if (!is_dir($out) && !@mkdir($out, 0777, true) && !is_dir($out)) {
    fwrite(STDERR, "Cannot create {$out}\n");
    exit(1);
}

// --engine-scripts (SS-1907, Codex 16675/16678): the masonry page carries the
// skin's declared scripts plus the archive's runtime scripts, as a live page
// does, so a wall a script packs is drawn packed. Only that page, and only in
// this mode; every other page and every existing caller is unchanged.
// --engine-scripts=a,b limits it to those skins (the visual gate's reviewed
// allowlist); a skin outside the list keeps the script-free behaviour, which
// for a script-packed wall means "not covered".
$gfEngineScripts = false;
$gfEngineSkins = null;
$gfSettingsFile = '';
foreach (array_slice($argv, 2) as $gfArg) {
    if ($gfArg === '--engine-scripts') $gfEngineScripts = true;
    elseif (str_starts_with($gfArg, '--engine-scripts=')) {
        $gfEngineScripts = true;
        $gfEngineSkins = array_values(array_filter(array_map('trim', explode(',', substr($gfArg, 17)))));
    }
    elseif ($gfSettingsFile === '') $gfSettingsFile = $gfArg;
}
$gfSettings = null;
if ($gfSettingsFile !== '') {
    $gfSettings = json_decode((string)@file_get_contents($gfSettingsFile), true);
    if (!is_array($gfSettings)) {
        fwrite(STDERR, "Settings file {$gfSettingsFile} is not a JSON object of skin => settings\n");
        exit(1);
    }
}

/**
 * The CSS a site with these saved settings would print in
 * <style id="snapsmack-dynamic-css">, from the CMS's own compiler. The
 * compiler also purges data/cache/pages/*.html in this checkout, which is the
 * same thing saving Smooth Your Skin does on a dev site.
 */
/** snapsmack_archive_runtime_scripts() without loading all of public-runtime. */
function snapsmack_gf_archive_runtime_scripts(): array {
    if (!function_exists('snapsmack_archive_runtime_scripts')) {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/core/public-runtime.php');
        if (!preg_match("#function snapsmack_archive_runtime_scripts\(\): array\s*\{\s*return (\[[^\]]*\]);#", $src, $m)) {
            fwrite(STDERR, "Cannot read snapsmack_archive_runtime_scripts() from core/public-runtime.php\n");
            exit(1);
        }
        return eval('return ' . $m[1] . ';');
    }
    return snapsmack_archive_runtime_scripts();
}

function gf_compiled_owner_css(string $skin, array $settings): string {
    $root = dirname(__DIR__, 2);
    require_once $root . '/core/skin-manifest.php';
    require_once $root . '/core/skin-settings.php';
    require_once $root . '/core/skin-css-recompile.php';
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE snap_settings (setting_key TEXT PRIMARY KEY, setting_val TEXT)');
    $put = $pdo->prepare('INSERT OR REPLACE INTO snap_settings (setting_key, setting_val) VALUES (?, ?)');
    $put->execute(['active_skin', $skin]);
    foreach ($settings as $k => $v) $put->execute([(string)$k, (string)$v]);
    snapsmack_recompile_public_skin_css($pdo, $skin);
    return (string)$pdo->query("SELECT setting_val FROM snap_settings WHERE setting_key = 'custom_css_public'")->fetchColumn();
}

/**
 * A photograph of a stated size, written beside the fixtures and referenced
 * by a RELATIVE path.
 *
 * Not a data: URI. The first attempt used one and every photograph rendered
 * with src="" -- snap_escape_url refuses a data: URL, which is correct and is
 * the CMS protecting itself. A fixture that trips a security control is a bad
 * fixture, not a reason to weaken the control.
 */
function gf_photo(string $out, int $w, int $h): string {
    $name = 'photo-' . $w . 'x' . $h . '.svg';
    if (!is_file($out . '/' . $name)) {
        file_put_contents($out . '/' . $name,
            '<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '">'
          . '<rect width="100%" height="100%" fill="#888"/></svg>');
    }
    return $name;
}

/** The stylesheets this skin's page really receives, as repo paths. */
function gf_stylesheets(string $root, string $skin, array $manifest, string $kind = ''): array {
    $paths = ['assets/css/public-base.css', 'skins/' . $skin . '/style.css'];
    // The archive control row's stylesheet. Every archive page now receives
    // it from the CMS, declared as a required asset by the runtime, because
    // the engine that used to carry it was hardcoded in a <script> tag at the
    // bottom of archive.php -- a file no strict skin runs, so twenty-five
    // skins got no archive CSS at all. The harness delivers it the same way,
    // or its pictures show an unstyled row the live site does not have.
    if ($kind === 'archive') $paths[] = 'assets/css/page-archive.css';
    // core/meta.php emits these two on EVERY page of EVERY skin, so a landing
    // cannot be laid out without them: ss-engine-mosaic.css owns the square
    // wall's grid-template-columns, which is the whole geometry of a square
    // landing.
    //
    // ONLY ADDED FOR THE LANDING, deliberately. The archive and page fixtures
    // have never carried them either, which means every measurement this
    // harness has ever taken was of a page missing two stylesheets the live
    // one receives -- ss-frame-tokens.css among them, which is frame geometry.
    // That is worth repairing, but repairing it shifts existing baselines, and
    // doing that quietly in the same change as a new page kind would make both
    // impossible to review. Filed separately.
    if ($kind === 'feed' || $kind === 'landing') {
        $paths[] = 'assets/css/ss-frame-tokens.css';
        $paths[] = 'assets/css/ss-engine-mosaic.css';
    }
    if (function_exists('snapsmack_skin_declared_assets')) {
        $declared = snapsmack_skin_declared_assets($manifest);
        foreach (($declared['styles'] ?? []) as $url) {
            $path = parse_url((string)$url, PHP_URL_PATH) ?: (string)$url;
            $path = ltrim(preg_replace('#^.*?(assets/|skins/)#', '$1', $path) ?? '', '/');
            if ($path !== '') $paths[] = $path;
        }
    }
    return array_values(array_unique(array_filter($paths, static fn($p) => is_file($root . '/' . $p))));
}

$hero = gf_photo($out, 1600, 1067);
$tile = gf_photo($out, 1200, 800);
$port = gf_photo($out, 800, 1200);

$items = [];
foreach (range(1, 8) as $n) {
    $src = $n % 3 === 0 ? $port : $tile;
    $items[] = [
        'id' => $n, 'img_slug' => 'photograph-' . $n,
        'img_title' => 'Photograph ' . $n, 'title' => 'Photograph ' . $n,
        'presentation_title' => 'Photograph ' . $n,
        'img_alt' => 'Photograph ' . $n, 'excerpt' => 'Some words.',
        'img_file' => $src, 'img_thumb_aspect' => $src, 'img_thumb_square' => $src,
        'featured_image_path' => $src, 'presentation_image' => $src,
        'img_width' => $n % 3 === 0 ? 800 : 1200,
        'img_height' => $n % 3 === 0 ? 1200 : 800,
        'url' => '/photograph-' . $n,
    ];
}

// The smacktalk archive tile shape, from
// snapsmack_smacktalk_archive_tiles() in core/smacktalk-public-controller.php.
// Built from the SAME photographs as $items so the two response shapes
// describe one archive and a measurement of either is comparable.
$tiles = [];
foreach ($items as $item) {
    $tiles[] = [
        'full'   => $item['img_file'],
        'thumb'  => $item['img_thumb_aspect'],
        'title'  => $item['img_title'],
        'width'  => $item['img_width'],
        'height' => $item['img_height'],
    ];
}

// THE LANDING PAGE, which this harness has never been able to measure.
//
// It rendered two kinds per skin -- archive and page -- so the MOST VISITED
// page on every site in the fleet was the one page no geometry gate could see.
// That is not an abstract gap: Sean's landing grid came up at about 72px in a
// sparse grid and every check in this suite passed, because none of them could
// lay the landing out. Pieces 1 to 3 of the ALFRED parity work are all landing
// geometry.
//
// Built from the SAME photographs as $items and $tiles, so a measurement of a
// landing is comparable with the archive beside it.
$posts = [];
foreach ($items as $item) {
    $posts[] = [
        'url'       => $item['url'],
        'image_url' => $item['img_thumb_square'],
        'title'     => $item['img_title'],
        'excerpt'   => $item['excerpt'],
        'width'     => $item['img_width'],
        'height'    => $item['img_height'],
    ];
}

$kinds = [
    'page' => [
        'kind' => 'page', 'page_title' => 'About Sean',
        'item' => [
            'id' => 1, 'title' => 'About Sean', 'slug' => 'about',
            'content' => snapsmack_trusted_html(
                '<p>First paragraph of the page body, long enough to show the column it sits in '
              . 'and where its left edge falls against everything above it.</p>'
              . '<p>Second paragraph, so the block has height.</p>'),
            'image_asset' => $hero, 'image_size' => 'full', 'image_align' => 'center',
        ],
        'rendered_content' => snapsmack_trusted_html('<p>First paragraph of the page body.</p>'),
        'items' => [],
    ],
    // THERE ARE TWO LANDING KINDS IN THIS PRODUCT AND I NEARLY SHIPPED ONLY ONE.
    //
    // core/smacktalk-public-controller.php returns kind 'feed'; the five
    // smacktalk skins (ALFRED, STANLEY, TELEGRAM, TILEZ, WRITING WITH IMPACT)
    // are the only ones that branch on it. core/public-controller.php returns
    // kind 'landing' for every other skin, and SCROLL and the rest branch on
    // THAT.
    //
    // My first version rendered 'feed' for all 30 and I reported "a landing for
    // all 30 skins". It was not: 25 of them fell through to a fallback and
    // SCROLL printed its empty state, which I then had to correct in the room.
    // A fixture that renders the wrong page for 25 skins is worse than one that
    // renders none, because the numbers look like coverage.
    'feed' => [
        'kind' => 'feed', 'page_title' => '',
        'posts' => $posts, 'items' => $items, 'item' => [], 'tiles' => $tiles,
    ],
    'landing' => [
        // Shape from core/public-controller.php's landing return, not guessed.
        'kind' => 'landing', 'page_title' => '', 'mode' => 'photoblog',
        'items' => $items, 'item' => [], 'tiles' => $tiles,
        'first' => $items[0] ?? [], 'previous' => '', 'next' => '', 'last' => '',
        'comments' => [], 'comments_enabled' => false, 'puzzle_items' => [],
        'rows' => [], 'total_pages' => 1, 'next_page' => 0,
        'slider_items' => $items, 'page' => 1, 'photo_count' => count($items),
    ],
    'archive' => [
        'kind' => 'archive', 'page_title' => 'Archive',
        'items' => $items, 'item' => [],
        // THE FIVE SMACKTALK SKINS READ 'tiles', NOT 'items'.
        //
        // ALFRED, STANLEY, TELEGRAM, TILEZ and WRITING WITH IMPACT are
        // smacktalk-only (manifest modes: ['smacktalk']) and their archive
        // grids iterate $view['response']['tiles'], which
        // snapsmack_smacktalk_archive_tiles() supplies on a real site. This
        // fixture only ever supplied 'items', so all five rendered an EMPTY
        // archive grid -- ALFRED even printing "No photographs found." Every
        // geometry measurement and every browser gate built on this fixture
        // has therefore been measuring 25 skins and reporting 30. Codex found
        // it looking for why STANLEY and WRITING WITH IMPACT were unmeasured
        // in the SS-1386 bytes gate, and those two are exactly the skins whose
        // tiles paint largest.
        //
        // The shape is the real one, read from that function rather than
        // guessed: full, thumb, title, width, height, with the paths
        // base-prefixed the way it prefixes them.
        'tiles' => $tiles,
        'next_page' => 2, 'has_more' => true, 'total_count' => 60, 'total_pages' => 3,
        'rendered_content' => snapsmack_trusted_html('<p>Some words.</p>'),
    ],
];

// SS-1907: the pages a control can only show on. Without them the two-state
// check had to call CHAPLIN's single-photo and masonry controls "unexplained".
//
// A single photograph, in the shape snapsmack_photo_response() returns
// (core/public-controller.php): the item plus technical/albums/tags, its
// comments, and first/previous/next/last destinations with their urls.
$gfDest = static fn(array $i): array => $i + ['url' => '/' . $i['img_slug']];
$kinds['photo'] = [
    'kind' => 'photo', 'page_title' => $items[1]['title'],
    'item' => $items[1] + [
        'img_description' => 'A few words about this photograph, long enough to wrap once.',
        'img_date' => '2026-11-01 12:00:00', 'allow_comments' => 0,
        'technical' => [], 'albums' => [], 'tags' => [],
    ],
    'comments' => [], 'comments_enabled' => false,
    'previous' => $gfDest($items[0]), 'next' => $gfDest($items[2]),
    'first' => $gfDest($items[0]), 'last' => $gfDest($items[7]),
];
// The archive again with the visitor's other choices: the masonry wall, and
// square tiles. Each is written only when the skin offers it (see below), so
// a skin without a wall gets no page rather than a thumbnail grid named masonry.
$kinds['archive-masonry'] = $kinds['archive'];
$kinds['archive-square'] = $kinds['archive'];


$nav = [
    ['label' => 'Home', 'url' => '/'],
    ['label' => 'Blogroll', 'url' => '/blogroll'],
    ['label' => 'About Sean', 'url' => '/about'],
    ['label' => 'Image Use', 'url' => '/image-use'],
];

$written = 0;
$index = [];
$gfNotCovered = [];
foreach (glob($root . '/skins/*/layout.php') ?: [] as $file) {
    $skin = basename(dirname($file));
    $manifestFile = $root . '/skins/' . $skin . '/manifest.json';
    if (!is_file($manifestFile)) continue;
    $manifest = json_decode((string)file_get_contents($manifestFile), true) ?: [];
    // [file prefix, saved settings or null for "no settings file"]
    $gfJobs = [];
    if ($gfSettings === null) {
        $gfJobs[] = [$skin, null];
    } elseif (isset($gfSettings['variants']) && is_array($gfSettings['variants'])) {
        foreach ($gfSettings['variants'] as $v) {
            if (!is_array($v) || ($v['skin'] ?? '') !== $skin) continue;
            $id = (string)($v['id'] ?? '');
            if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,150}$/i', $id)) {
                fwrite(STDERR, "Variant id {$id} is not a safe file prefix\n");
                exit(1);
            }
            $gfJobs[] = [$id, is_array($v['settings'] ?? null) ? $v['settings'] : []];
        }
    } elseif (array_key_exists($skin, $gfSettings)) {
        $gfJobs[] = [$skin, is_array($gfSettings[$skin]) ? $gfSettings[$skin] : []];
    }
    foreach ($gfJobs as [$gfLabel, $gfSkinSettings]) {
    $gfOwnerCss = '';
    if ($gfSkinSettings === null) {
        $gfSkinSettings = [];
    } else {
        $gfOwnerCss = gf_compiled_owner_css($skin, $gfSkinSettings);
        require_once $root . '/core/skin-settings.php';
        snapsmack_apply_skin_settings($gfSkinSettings, $skin);
    }

    foreach ($kinds as $name => $response) {
        // Every archive variant is an archive page and gets the archive sheet
        // (Codex 16675: the masonry and square pages were skipping it).
        $sheets = gf_stylesheets($root, $skin, $manifest, str_starts_with($name, 'archive') ? 'archive' : $name);
        $css = '';
        foreach ($sheets as $p) {
            $css .= "\n/* ===== " . $p . " ===== */\n" . (string)file_get_contents($root . '/' . $p);
        }
        // The resolved T/M toggle and the calendar button, exactly as
        // snapsmack_public_runtime() puts them on an archive response.
        // Without them the harness drew the row with [ SHOW ALL ] and a
        // search field and no controls at all -- which is what the live
        // archives looked like, so a picture of it proved nothing.
        $gfArchiveSettings = ['archive_layout' => 'thumbs', 'archive_calendar_enabled' => '1'];
        if ($name === 'archive-masonry') $gfArchiveSettings['archive_layout'] = 'masonry';
        if ($name === 'archive-square') $gfArchiveSettings['archive_thumb_style'] = 'square';
        if (str_starts_with($name, 'archive')) {
            $gfControls = snapsmack_archive_controls($gfArchiveSettings, $manifest);
            if ($name === 'archive-masonry' && $gfControls['active'] !== 'masonry') continue;
            $response['archive_layouts'] = snapsmack_archive_layout_links(
                $gfControls['layouts'], 'https://example.test/', ['archive' => 'archive'], '');
            $response['archive_calendar'] = $gfControls['calendar'];
            $response['archive_layout_active'] = $gfControls['active'];
        }
        $response['navigation'] = $nav;
        // The archive control row renders from crop_circles. With empty
        // filters it draws [ SHOW ALL ] and nothing else, which LOOKS like a
        // broken row in a screenshot. Give it real groups so a picture shows
        // the row a site actually gets, and so the row I wired into TRUE GRIT
        // is tested rather than assumed.
        // The two new archive pages carry the visitor's layout and the tile
        // shape as a site would; the original pages are left exactly as they were.
        $gfViewExtra = in_array($name, ['archive-masonry', 'archive-square'], true)
            ? ['archive_layout' => $gfArchiveSettings['archive_layout'],
               'archive_thumb_style' => $gfArchiveSettings['archive_thumb_style'] ?? 'cropped']
            : [];
        // Drawn without scripts first. A masonry page in --engine-scripts mode
        // is drawn again WITH them only if the server did not lay the wall
        // out: CHAPLIN's and GALLERIA's walls are server-packed and stay
        // script-free (with scripts CHAPLIN's film canvas made two renders
        // differ).
        for ($gfPass = 0; $gfPass < 2; $gfPass++) {
        $gfWithScripts = $gfPass === 1;
        $view = snapsmack_build_skin_view($response, $gfViewExtra + [
            'crop_circles' => [
                // Shape taken from the component, not guessed: each group
                // needs a `type` and `items`, and each item an `id`. My first
                // attempt used `options` and no type, every group was skipped,
                // and the row rendered as a lonely [ SHOW ALL ] -- which in a
                // screenshot looks exactly like the fault I had just repaired.
                'filters' => [
                    ['label' => 'Registry', 'type' => 'cat', 'items' => [
                        ['id' => 'walls', 'label' => 'Walls'],
                        ['id' => 'rust', 'label' => 'Rust'],
                    ]],
                    ['label' => 'Albums', 'type' => 'alb', 'items' => [
                        ['id' => 'strathmore', 'label' => 'Strathmore'],
                    ]],
                ],
                'search' => ['action' => 'https://example.test/', 'placeholder' => 'SEARCH OR #TAG', 'name' => 'q'],
            ],
            'site_name' => 'found textures', 'language' => 'en', 'direction' => 'ltr',
            'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
            'registered_assets' => $gfWithScripts
                ? snapsmack_merge_registered_assets(snapsmack_skin_declared_assets($manifest),
                    ['scripts' => snapsmack_gf_archive_runtime_scripts()])
                : [],
            'owner_custom_code' => '', 'search_dock' => [],
            // The CMS needs to know which skin it is resolving for: the
            // archive row's width cap is nominated per skin, and without
            // the slug every fixture fell back to main_canvas_width.
            'skin_slug' => $skin,
            'archive_filter_variant' => (($manifest['features']['archive_filter_variant'] ?? '') === 'legacy-selects')
                ? 'legacy-selects' : 'panel',
            // The skin nominates which of its own options is the content
            // width; the archive row caps itself with it.
            'skin_canvas_width_option' => (string)($manifest['features']['canvas_width_option'] ?? ''),
            'skin_presentation' => snapsmack_skin_presentation($gfSkinSettings + $gfViewExtra, $skin),
            'footer' => [
                'site_name' => 'found textures', 'site_url' => 'https://example.test/',
                'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 'found textures']],
            ],
        ]);
        ob_start();
        @snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
        $html = (string)ob_get_clean();
        if ($gfPass === 0 && $gfEngineScripts && ($gfEngineSkins === null || in_array($skin, $gfEngineSkins, true))
            && $name === 'archive-masonry' && trim($html) !== '' && !str_contains($html, 'justified-row')) continue;
        break;
        }
        if (trim($html) === '') continue;
        // A MASONRY PAGE ONLY WHERE THE SERVER LAYS THE WALL OUT. Fixtures
        // carry no engine scripts, so a wall a script packs on a live site is
        // unpacked markup here, not what a visitor sees (Code 16673, Muse
        // 16677). Those skins get no masonry page and are listed instead.
        if ($name === 'archive-masonry' && !$gfWithScripts && !str_contains($html, 'justified-row')) {
            $gfNotCovered[] = ['skin' => $skin, 'variant' => $gfLabel, 'kind' => $name,
                'reason' => 'the wall is packed by a script on a live page; fixtures run no engine scripts'];
            continue;
        }

        // The skin's own <link> tags point at a server that is not here. Drop
        // them and inline the resolved set instead, so the page is complete on
        // disk and a missing file can never masquerade as a passing layout.
        // See tools/_build/fixture-head.php: the inlined css goes WHERE THE
        // LINKS WERE, not at the end of the head, or the cascade comes out
        // backwards and a fixture shows the skin winning where a live page
        // shows the owner winning.

        // The CMS builds a hero's src as BASE_URL . path, and BASE_URL is '/'
        // here, so every hero came out as "/photo-1600x1067.svg". Under a
        // file:// URL that resolves to the DRIVE ROOT, the image never loads,
        // and an image that never loads leaves a 21px box. I read that as a
        // collapsed hero on THE GRID and was one commit from repairing a fault
        // that existed only in this fixture. Make it relative so the
        // photograph beside the page is the photograph that loads.
        $html = str_replace('src="/photo-', 'src="photo-', $html);

        // A SKIN'S OWN ASSETS ARE ABSOLUTE AND RESOLVE TO NOTHING HERE, the
        // same fault as the hero above and for the same reason: BASE_URL is
        // '/'. CHAPLIN's corner ornaments come through as
        // src="/skins/chaplin/assets/svg/A-corner.svg", which under a fixture
        // server is the server root and under file:// is the drive root. The
        // ornaments then measure 0 and CHAPLIN's landing looks like a skin
        // that forgot to draw its own frame.
        // Made RELATIVE and the files COPIED beside the fixture, rather than
        // pointed up at the repository with ../. My first attempt used ../../
        // and that only resolves when the output happens to sit two levels
        // below the repo -- a fixture that works in one output directory and
        // silently shows a skin with no ornaments in another is exactly the
        // kind of half-fix this file is full of warnings about.
        if ($gfEngineScripts) {
            // Registered assets arrive as /assets/...?v=<version>. Copy the file
            // beside the fixture and point at it relatively, without the query,
            // for scripts (src) and stylesheets (href) alike.
            $html = preg_replace_callback('#(src|href)="/((?:skins|assets)/[^"?]+)(?:\?[^"]*)?"#', static function (array $m) use ($root, $out): string {
                $src = $root . '/' . $m[2];
                if (is_file($src)) {
                    $dst = $out . '/' . $m[2];
                    if (!is_dir(dirname($dst))) { @mkdir(dirname($dst), 0777, true); }
                    if (!is_file($dst)) { @copy($src, $dst); }
                }
                return $m[1] . '="' . $m[2] . '"';
            }, $html);
        }
        if (preg_match_all('#src="(/(?:skins|assets)/[^"]+)"#', $html, $m)) {
            foreach (array_unique($m[1]) as $abs) {
                $rel = ltrim($abs, '/');
                $src = $root . '/' . $rel;
                if (!is_file($src)) { continue; }
                $dst = $out . '/' . $rel;
                if (!is_dir(dirname($dst))) { @mkdir(dirname($dst), 0777, true); }
                if (!is_file($dst)) { @copy($src, $dst); }
            }
            $html = preg_replace('#src="/((?:skins|assets)/)#', 'src="$1', $html);
        }

        // LAZY IMAGES CANNOT BE MEASURED, which is the whole purpose of this
        // file. loading="lazy" is right on a live page and wrong in a fixture:
        // a browser never fetches an image it believes is out of view, the
        // image stays 0x0 intrinsically, and any element whose size CSS does
        // not dictate collapses to nothing.
        //
        // It cost me a wrong reading before I caught it. GALLERIA's landing
        // measured a first photograph of 0px and I nearly wrote that up as a
        // collapsed grid; it was an image the browser had declined to fetch.
        // ALFRED's measured 72px only because its aspect-ratio rule sized the
        // box without the image.
        //
        // So a measurement fixture asks for them eagerly. The live page keeps
        // its lazy loading; this changes the fixture, not the product.
        $html = str_replace('loading="lazy"', 'loading="eager"', $html);
        $html = snapsmack_fixture_inline_styles($html, $css);
        if ($gfOwnerCss !== '') {
            // Where core/meta.php prints it: in the head, after the skin's sheets.
            $html = preg_replace_callback('#</head>#i', static fn() => "<style id=\"snapsmack-dynamic-css\">\n" . $gfOwnerCss . "\n</style>\n</head>", $html, 1);
        }

        $target = $out . '/' . $gfLabel . '--' . $name . '.html';
        file_put_contents($target, $html);
        $index[] = [
            'skin' => $skin, 'variant' => $gfLabel, 'kind' => $name, 'file' => basename($target),
            'stylesheets' => $sheets,
            'skin_version' => (string)($manifest['version'] ?? ''),
        ];
        $written++;
    }
    } // each settings variant
}

file_put_contents($out . '/index.json', json_encode([
    'pages' => $index,
    'not_covered' => $gfNotCovered,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

printf("%d pages written to %s\n", $written, $out);

// ===== SNAPSMACK EOF =====
