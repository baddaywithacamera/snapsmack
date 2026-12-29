<?php
/**
 * SS-2163 step 1 — page components are named by what they draw, and an
 * updated install does not break on the rename.
 * SNAPSMACK_EOF_HEADER — preserve the canonical EOF marker below.
 *
 * The six core/*-page-component.php files moved to function names with their
 * contents unchanged. A skin installed on a site does not update with core,
 * so it still asks for its component by the old name. Three things have to be
 * true for that site to keep working after a core update:
 *
 *   1. every old name renders exactly what its new name renders;
 *   2. every component a skin layout asks for resolves to a file;
 *   3. the update removes each old file and leaves each new one, by running
 *      the real updater_remove_known_orphans() on a scratch install.
 */

$root = dirname(__DIR__);
$fail = 0;
function ss2163_check(bool $ok, string $what): void {
    global $fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
    if (!$ok) $fail++;
}

if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';

$renamed = [
    '50-shades'      => 'archive-attribute',
    'chaplin'        => 'intertitle',
    'galleria'       => 'framed-gallery',
    'impact-printer' => 'ascii-frame',
    'onyx'           => 'dual-pane',
    'rational-geo'   => 'hero-static',
];

// --- 1. an old name renders exactly what the new name renders --------------
$view = [
    'site' => [
        'language' => 'en', 'direction' => 'ltr', 'site_name' => 'Test Site',
        'base_url' => '/', 'tagline' => '',
        'base_style_url' => '/assets/css/public-base.css',
        'skin_style_url' => '/skins/x/style.css',
        'skin_variant_url' => '/skins/x/variant.css',
        'skin_custom_style' => '', 'skin_presentation' => ['style' => ''],
        'body_class' => '', 'footer' => [], 'navigation' => [],
        'registered_assets' => [], 'owner_custom_code' => '', 'search_dock' => [],
    ],
    'response' => [
        'kind' => 'not_found', 'page_title' => 'Not found',
        'navigation' => [], 'items' => [], 'item' => [],
    ],
];
foreach ($renamed as $old => $new) {
    ss2163_check(is_file($root . '/core/' . $new . '-page-component.php')
        && !file_exists($root . '/core/' . $old . '-page-component.php'),
        "core/{$new}-page-component.php exists and core/{$old}-page-component.php does not");
    ss2163_check(snap_page_component_file($old . '-page') === snap_page_component_file($new . '-page')
        && snap_page_component_file($new . '-page') !== null,
        "'{$old}-page' and '{$new}-page' resolve to the same file");
    $byOld = (string)snap_render_component($old . '-page', $view);
    $byNew = (string)snap_render_component($new . '-page', $view);
    ss2163_check($byNew !== '' && $byOld === $byNew,
        "'{$old}-page' renders byte-for-byte what '{$new}-page' renders ("
        . strlen($byNew) . ' bytes)');
}
ss2163_check(snap_page_component_file('no-such-page') === null,
    'an unknown name resolves to nothing, so it cannot require an arbitrary file');

// --- 2. every component a skin layout asks for exists ----------------------
$asked = 0;
foreach (glob($root . '/skins/*/layout.php') ?: [] as $layout) {
    $src = (string)file_get_contents($layout);
    if (!preg_match_all("/snap_render_component\(\s*'([a-z0-9-]+-page)'/", $src, $m)) continue;
    foreach (array_unique($m[1]) as $name) {
        // Only the page components; 'static-page' and the like are other
        // shared components with their own branch in snap_render_component().
        if (!isset(SKIN_PAGE_ALIASES[$name]) && !isset(PAGE_COMPONENT_FILES[$name])) continue;
        $asked++;
        $file = snap_page_component_file($name);
        ss2163_check($file !== null && is_file($file),
            basename(dirname($layout)) . " asks for '{$name}' and it resolves to a file");
    }
}
ss2163_check($asked >= 6, "at least six skin layouts ask for a page component (found {$asked})");

// --- 3. an update removes the old files and keeps the new ones -------------
$scratch = sys_get_temp_dir() . '/snapsmack-ss2163-' . bin2hex(random_bytes(6));
mkdir($scratch . '/core', 0777, true);
foreach (['updater.php', 'diaglog.php', 'release-pubkey.php', 'version-series.php'] as $file) {
    copy($root . '/core/' . $file, $scratch . '/core/' . $file);
}
try {
    // An install that had the old files and has just received the new core.
    foreach ($renamed as $old => $new) {
        file_put_contents($scratch . "/core/{$old}-page-component.php", 'old copy');
        copy($root . "/core/{$new}-page-component.php", $scratch . "/core/{$new}-page-component.php");
    }
    if (!defined('SNAPSMACK_DIAGLOG_OFF')) define('SNAPSMACK_DIAGLOG_OFF', true);
    require $scratch . '/core/updater.php';

    $before = updater_remove_known_orphans('0.7.1055D');
    foreach ($renamed as $old => $new) {
        ss2163_check(!in_array("core/{$old}-page-component.php", $before['removed'], true)
            && file_exists($scratch . "/core/{$old}-page-component.php"),
            "an update to 0.7.1055D leaves core/{$old}-page-component.php alone");
    }
    $result = updater_remove_known_orphans('0.7.1056D');
    foreach ($renamed as $old => $new) {
        ss2163_check(!file_exists($scratch . "/core/{$old}-page-component.php")
            && in_array("core/{$old}-page-component.php", $result['removed'], true),
            "an update to 0.7.1056D removes core/{$old}-page-component.php");
        ss2163_check(sha1_file($scratch . "/core/{$new}-page-component.php")
            === sha1_file($root . "/core/{$new}-page-component.php"),
            "and keeps core/{$new}-page-component.php unchanged");
    }
    ss2163_check($result['failed'] === [], 'nothing failed to remove');
} finally {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($scratch, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($scratch);
}

echo $fail === 0 ? "ALL PASS\n" : "{$fail} FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);

// ===== SNAPSMACK EOF =====
