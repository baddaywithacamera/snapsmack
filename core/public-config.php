<?php
/**
 * SNAPSMACK - Public page configuration tags (SS-1042)
 *
 * Two script tags carry the owner's saved settings to the browser engines.
 * Both deliver their values as escaped data-* attributes on their own tag
 * and run no inline code, so the public Content-Security-Policy needs no
 * exception:
 *
 *   ss-config-bootstrap.js  window.SNAP_BASE_URL, window.SNAP_SITE_MODE
 *                           (read by smack-pwa.js and ss-engine-comms.js),
 *                           followed by smack-pwa.js, which registers the
 *                           service worker
 *   ss-engine-config.js     window.SMACK_CONFIG: lightbox, lazy load, calendar
 *
 * MOVED, NOT REWRITTEN. Until SS-1042 this code lived inline in core/meta.php,
 * which only classic (legacy) pages include. A strict skin never includes
 * meta.php, so on every strict page SMACK_CONFIG, SNAP_BASE_URL and
 * SNAP_SITE_MODE were undefined (measured 4 Dec 2026) and every owner setting
 * carried this way did nothing: fade speed, preload distance, the three
 * Archive Appearance calendar settings, the PWA registration and the site
 * mode. meta.php now calls these functions at the same two places and prints
 * the same tags; strict pages print them through the registered-assets
 * component (core/skin-render-helpers.php).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** The SMACK_CONFIG object. Add keys here as new engine options appear. */
function snapsmack_public_engine_config(array $settings, string $base_url): array
{
    $config = [];

    // Lightbox backdrop opacity (set via skin manifest 'lightbox_bg_opacity' option)
    if (!empty($settings['lightbox_bg_opacity'])) {
        $config['lightbox'] = [
            'opacity' => (string) round(intval($settings['lightbox_bg_opacity']) / 100, 2)
        ];
    }

    // Lazy Load engine (smack-lazyload) — SS-1290. Its two controls, Preload
    // Distance and Fade-In Speed (core/manifest-inventory.php), saved to
    // snap_settings and were never emitted, so ss-engine-lazyload.js always
    // fell back to 200px / 300ms whatever the owner chose. Emitted only when
    // the owner has set them, so a site that never touched them renders
    // exactly as before; each value is held to its control's own declared
    // options / range.
    $lazy = [];
    if (in_array((string)($settings['lazy_root_margin'] ?? ''), ['100px', '200px', '400px', '800px'], true)) {
        $lazy['rootMargin'] = (string)$settings['lazy_root_margin'];
    }
    if (isset($settings['lazy_fade_duration']) && is_numeric($settings['lazy_fade_duration'])) {
        $lazy['fadeDuration'] = max(0, min(800, (int)$settings['lazy_fade_duration']));
    }
    if ($lazy) $config['lazy'] = $lazy;

    // Calendar sidebar settings — always output so the JS engine respects
    // Archive Appearance settings regardless of whether the skin lists
    // smack-calendar in require_scripts. The JS only reads this if it's
    // loaded; no harm if it's not.
    $config['calendar'] = [
        'side'      => $settings['calendar_side']       ?? 'right',
        'months'    => (int)($settings['calendar_months']     ?? 1),
        'postCount' => (int)($settings['calendar_post_count'] ?? 10),
        'endpoint'  => $base_url . 'api-calendar.php',
    ];

    if (($settings['rollback_enabled'] ?? '0') === '1') {
        $cutoff = (int)($settings['rollback_cutoff_months'] ?? 2);
        $offscreen = (string)($settings['rollback_offscreen_mode'] ?? 'animate');
        if (!in_array($offscreen, ['animate', 'silent'], true)) {
            $offscreen = 'animate';
        }
        $config['rollback'] = [
            'enabled'       => true,
            'cutoffMonths'  => max(1, min(120, $cutoff)),
            'offscreenMode' => $offscreen,
            'endpoint'      => $base_url . '?format=json&pg=rollback',
        ];
    }

    return $config;
}

/**
 * The bootstrap tag (SNAP_BASE_URL, SNAP_SITE_MODE) and the PWA registration
 * tag. The bootstrap tag has no defer, so it runs before the deferred PWA
 * script in document order.
 */
function snapsmack_public_bootstrap_tags(array $settings, string $base_url, string $version): string
{
    // SS-1635: the session token for public forms that are not CMS-built
    // markup (PHOTOGRAM's comment and like). Only when a session is already
    // open -- this never starts one -- so a page that opened none carries none.
    $csrf = '';
    if (session_status() === PHP_SESSION_ACTIVE) {
        require_once __DIR__ . '/csrf.php';
        $csrf = (string)csrf_token();
    }
    return '<script src="' . $base_url . 'assets/js/ss-config-bootstrap.js?v=' . $version . '"'
        . ' data-base-url="' . htmlspecialchars($base_url, ENT_QUOTES) . '"'
        . ' data-site-mode="' . htmlspecialchars((string)($settings['site_mode'] ?? 'photoblog'), ENT_QUOTES) . '"'
        . ($csrf !== '' ? ' data-csrf="' . htmlspecialchars($csrf, ENT_QUOTES) . '"' : '') . '></script>' . "\n"
        . '<script src="' . $base_url . 'assets/js/smack-pwa.js?v=' . $version . '" defer></script>' . "\n";
}

/**
 * The SMACK_CONFIG tag. No defer: printed before the deferred engines, it runs
 * first, so the engines find SMACK_CONFIG when they initialise.
 */
function snapsmack_public_engine_config_tag(array $settings, string $base_url, string $version): string
{
    $config = snapsmack_public_engine_config($settings, $base_url);
    if (empty($config)) return '';
    return '<script src="' . htmlspecialchars($base_url, ENT_QUOTES, 'UTF-8') . 'assets/js/ss-engine-config.js?v=' . $version . '"'
        . ' data-smack-config="' . htmlspecialchars(
            (string)json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE),
            ENT_QUOTES, 'UTF-8') . '"></script>' . "\n";
}

/**
 * Everything a strict page needs, as one value the view carries in
 * site.registered_assets.config and the registered-assets component prints
 * ahead of the engine scripts.
 */
function snapsmack_public_config_markup(array $settings, string $base_url, string $version): string
{
    return snapsmack_public_bootstrap_tags($settings, $base_url, $version)
        . snapsmack_public_engine_config_tag($settings, $base_url, $version);
}
// ===== SNAPSMACK EOF =====
