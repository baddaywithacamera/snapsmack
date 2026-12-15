<?php
declare(strict_types=1);

/**
 * SS-1042 — the owner's saved settings reach strict public pages.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 *
 * Until SS-1042 only core/meta.php printed SNAP_BASE_URL, SNAP_SITE_MODE, the
 * PWA registration and SMACK_CONFIG, and no strict skin includes meta.php.
 * Measured on 4 Dec 2026: all three globals undefined on strict pages, so fade
 * speed, preload distance, the three calendar settings, the PWA registration
 * and the site mode did nothing there.
 *
 * EXECUTED: the real registered-assets component, rendered through a real
 * strict view built by snapsmack_build_skin_view(), and the real
 * core/public-config.php functions. SOURCE: index.php flags both strict views,
 * the skin-page hook does not, and meta.php prints through the same functions.
 */

$root   = dirname(__DIR__);
$checks = 0;
$fails  = [];
$check  = static function (string $what, bool $ok) use (&$checks, &$fails): void {
    $checks++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $what . "\n";
    if (!$ok) { $fails[] = $what; }
};

define('SNAPSMACK_SKIN_RENDER', true);
define('BASE_URL', 'https://example.test/blog/');
define('SNAPSMACK_VERSION_SHORT', '0.7.1015D');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/public-config.php';

$render = static function (array $settings, array $assets): string {
    $GLOBALS['settings'] = $settings;
    $view = snapsmack_build_skin_view(['status' => 200, 'kind' => 'landing', 'page_title' => 'T'],
        ['site_name' => 'S', 'base_url' => BASE_URL, 'skin_slug' => 'x', 'registered_assets' => $assets]);
    return (string)snap_render_component('registered-assets', ['assets' => $view['site']['registered_assets'] ?? []]);
};
$configOf = static function (string $html): ?array {
    if (!preg_match('~ss-engine-config\.js[^"]*" data-smack-config="([^"]*)"~', $html, $m)) return null;
    $json = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
    return is_array($json) ? $json : null;
};

$saved = ['site_mode' => 'smacktalk', 'lazy_root_margin' => '800px', 'lazy_fade_duration' => '0',
    'calendar_side' => 'left', 'calendar_months' => '3', 'calendar_post_count' => '25', 'lightbox_bg_opacity' => '85'];
$engine = ['scripts' => ['https://example.test/blog/assets/js/ss-engine-lazyload.js?v=1'], 'styles' => []];

echo "\n-- a strict page that asks for the settings gets them --\n";
$html = $render($saved, $engine + ['config' => true]);
$cfg = $configOf($html);
$check('the bootstrap tag carries the base URL and the saved site mode',
    (bool)preg_match('~ss-config-bootstrap\.js\?v=0\.7\.1015D" data-base-url="https://example\.test/blog/" data-site-mode="smacktalk"~', $html));
$check('the PWA registration script is on the page', str_contains($html, 'assets/js/smack-pwa.js?v=0.7.1015D" defer'));
$check('SMACK_CONFIG carries preload distance and a fade of 0 exactly as saved',
    ($cfg['lazy'] ?? null) === ['rootMargin' => '800px', 'fadeDuration' => 0]);
$check('SMACK_CONFIG carries the three calendar settings and the site\'s own calendar endpoint',
    ($cfg['calendar'] ?? null) === ['side' => 'left', 'months' => 3, 'postCount' => 25, 'endpoint' => 'https://example.test/blog/api-calendar.php']);
$check('SMACK_CONFIG carries the lightbox opacity', ($cfg['lightbox'] ?? null) === ['opacity' => '0.85']);
$bootAt = strpos($html, 'ss-config-bootstrap.js'); $cfgAt = strpos($html, 'ss-engine-config.js'); $engAt = strpos($html, 'ss-engine-lazyload.js');
$check('both settings tags come before the engines, so the engines find them at start-up',
    $bootAt !== false && $cfgAt !== false && $engAt !== false && $bootAt < $engAt && $cfgAt < $engAt);
$check('neither settings tag is deferred, and no inline script is printed',
    !preg_match('~ss-config-bootstrap\.js[^>]*defer~', $html) && !preg_match('~ss-engine-config\.js[^>]*defer~', $html)
    && !preg_match('~<script(?![^>]*\bsrc=)~i', $html));

echo "\n-- nothing extra when it is not asked for or not set --\n";
$plain = $render($saved, $engine);
$check('a view without the flag (a skin page) gets no settings tags', !str_contains($plain, 'ss-config-bootstrap') && !str_contains($plain, 'ss-engine-config') && !str_contains($plain, 'smack-pwa'));
$fresh = $configOf($render([], $engine + ['config' => true]));
$check('a site that never set the lazy controls gets no lazy key, so the engine keeps its own 200px / 300ms', is_array($fresh) && !array_key_exists('lazy', $fresh) && !array_key_exists('lightbox', $fresh));
$check('the calendar falls back to the same defaults classic pages always printed', ($fresh['calendar'] ?? null) === ['side' => 'right', 'months' => 1, 'postCount' => 10, 'endpoint' => 'https://example.test/blog/api-calendar.php']);

echo "\n-- held to the controls and escaped --\n";
$odd = $configOf($render(['lazy_root_margin' => '9999px', 'lazy_fade_duration' => '5000'], ['config' => true]));
$check('a preload distance outside the control\'s four options is not passed on, and a fade over 800 is held at 800', ($odd['lazy'] ?? null) === ['fadeDuration' => 800]);
$neg = $configOf($render(['lazy_fade_duration' => '-40'], ['config' => true]));
$check('a negative fade is held at 0', ($neg['lazy'] ?? null) === ['fadeDuration' => 0]);
$hostile = $render(['site_mode' => '"><script>x</script>', 'calendar_side' => '"><img src=x onerror=1>'], ['config' => true]);
$hcfg = $configOf($hostile);
$check('a hostile site mode and calendar side arrive escaped, never as markup',
    !str_contains($hostile, '<script>x') && !str_contains($hostile, '<img') && substr_count($hostile, '<script') === 3
    && ($hcfg['calendar']['side'] ?? null) === '"><img src=x onerror=1>');

echo "\n-- the sticky header (SS-1028), only for a skin that declares it --\n";
// Restored from 33c19c868, removed with the delivery by cfc20baed. The delivery
// now needs the skin's opt-in (features.sticky_header_engine), which index.php
// passes as registered_assets.sticky_header.
$optIn = ['config' => true, 'sticky_header' => true];
$offSticky = $render(['sticky_header_enabled' => '0', 'sticky_header_opacity' => '50'], $optIn);
$check('with the sticky header switched off, a strict page gets none of it',
    !str_contains($offSticky, 'sticky-header') && !str_contains($offSticky, '--sticky-'));
$onSticky = $render(['sticky_header_enabled' => '1', 'sticky_header_opacity' => '33', 'sticky_header_blur' => '7'], $engine + $optIn);
$check('switched on, a declaring skin\'s strict page gets the saved opacity and blur as variables, and the engine\'s stylesheet and script',
    str_contains($onSticky, '--sticky-opacity: 0.33;') && str_contains($onSticky, '--sticky-blur: 7px;')
    && str_contains($onSticky, 'assets/css/ss-engine-sticky-header.css"')
    && str_contains($onSticky, 'assets/js/ss-engine-sticky-header.js?v=0.7.1015D"'));
$wild = $render(['sticky_header_enabled' => '1', 'sticky_header_opacity' => '999', 'sticky_header_blur' => '-5'], $optIn);
$check('saved values outside the control\'s range are held to it', str_contains($wild, '--sticky-opacity: 1;') && str_contains($wild, '--sticky-blur: 0px;'));
$undeclared = $render(['sticky_header_enabled' => '1', 'sticky_header_opacity' => '33'], $engine + ['config' => true]);
$check('a skin that does not declare it (PARADE, INSTANT CAMERA and every other strict skin) gets none of it, even switched on: the cfc20baed behaviour',
    !str_contains($undeclared, 'sticky-header') && !str_contains($undeclared, '--sticky-'));
$check('a skin page (no config flag) gets no sticky header even when it is switched on',
    !str_contains($render(['sticky_header_enabled' => '1'], $engine + ['sticky_header' => true]), 'sticky-header'));
$check('classic pages print it through the same two functions',
    str_contains((string)file_get_contents($root . '/core/sticky-header.php'), 'snapsmack_sticky_header_vars_style($settings')
    && str_contains((string)file_get_contents($root . '/core/footer-scripts.php'), 'snapsmack_sticky_header_engine_tags($settings'));
$declaring = [];
foreach (glob($root . '/skins/*/manifest.json') ?: [] as $mf) {
    $m = json_decode((string)file_get_contents($mf), true);
    if (!empty($m['features']['sticky_header_engine'])) $declaring[] = basename(dirname($mf));
}
$check('no skin but CHAPLIN declares the strict-page sticky engine (found: ' . (implode(', ', $declaring) ?: 'none') . ')', array_diff($declaring, ['chaplin']) === []);

echo "\n-- wiring --\n";
$index = (string)file_get_contents($root . '/index.php');
$check('index.php flags both strict views (public and SMACKTALK)', substr_count($index, "'registered_assets' => \$_registered_skin_assets + ['config' => true, 'sticky_header' => !empty(\$_active_manifest['features']['sticky_header_engine'])]") === 2);
$check('the skin-page hook does not', str_contains($index, "'registered_assets' => snapsmack_skin_page_assets(\$_sp_manifest, \$_sp_slug),"));
$meta = (string)file_get_contents($root . '/core/meta.php');
$check('classic pages print through the same two functions, and no second copy of the old inline code remains',
    str_contains($meta, 'snapsmack_public_bootstrap_tags($settings') && str_contains($meta, 'snapsmack_public_engine_config_tag($settings')
    && !str_contains($meta, '$_smack_js_config') && !str_contains($meta, 'data-site-mode='));
$lazy = (string)file_get_contents($root . '/assets/js/ss-engine-lazyload.js');
$check('the lazy engine tests the fade for presence, so an owner\'s 0 is not turned back into 300',
    str_contains($lazy, 'Number.isFinite(_lazyFade) && _lazyFade >= 0 ? _lazyFade : 300'));

echo "\n";
if ($fails) {
    echo 'FAILED (' . count($fails) . " of {$checks}):\n";
    foreach ($fails as $f) { echo "  - $f\n"; }
    exit(1);
}
echo "SS-1042: strict pages get the owner's settings ({$checks} checks)\n";

// ===== SNAPSMACK EOF =====
