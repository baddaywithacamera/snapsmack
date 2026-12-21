<?php
/**
 * SNAPSMACK - Main public controller that handles image display and navigation
 *
 * Routes requests to images by slug, loads the active skin template, and
 * manages navigation between published images with proper timestamp filtering.
 *
 * Supports homepage_mode setting:
 *   - 'latest_post'  (default) — shows latest published image via skin landing/layout
 *   - 'static_page'           — renders a chosen static page as homepage; blog moves to blog.php
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// Public front controller: never render PHP errors to visitors — they leak file
// paths, SQL and stack detail. Log them server-side instead. (SECAUDIT 049)
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/core/db.php';
require_once __DIR__ . '/core/parser.php';
require_once __DIR__ . '/core/skin-settings.php';
require_once __DIR__ . '/core/skin-view-model.php';
// 1015D THE OTHER SIDE reference helpers (data-ref keys only; this page never
// reads alternate text -- that leaves the server only through crossover.php).
require_once __DIR__ . '/core/alternates.php';

// SMACKBACK: silent stat check on public page loads (admin notified, visitor uninterrupted)
// Load only the two settings we need; $settings isn't fully populated yet at this point.
try {
    $_smack_cfg = $pdo->query(
        "SELECT setting_key, setting_val FROM snap_settings
         WHERE setting_key IN ('smackback_enabled', 'smackback_pageload_check')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if (($_smack_cfg['smackback_enabled'] ?? '0') === '1'
        && ($_smack_cfg['smackback_pageload_check'] ?? '0') === '1') {
        require_once __DIR__ . '/core/smackback.php';
        smackback_verify_quick();
    }
    unset($_smack_cfg);
} catch (PDOException $e) { /* non-fatal — site continues */ }

require_once __DIR__ . '/core/stats-logger.php';

// --- INITIALIZATION ---
$settings = [];
$site_name = 'ISWA.CA';
$active_skin = '50-shades-of-noah-grey';
$prev_slug = $next_slug = $first_slug = $last_slug = "";
$comment_count = 0;

try {
    $snapsmack = new SnapSmack($pdo);

    // --- SETTINGS LOADING ---
    $settings_stmt = $pdo->query("SELECT setting_key, setting_val FROM snap_settings");
    $settings = $settings_stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    // SS-1677. THIS SITE'S OWN LOGIN ADDRESS. It is per-install, and the
    // shared .htaccess is rewritten from one template on every update, so it
    // is routed here instead: right after the settings this page loads
    // anyway (no extra query on a public page, Muse 12226), and before the
    // public CSP, the maintenance gate and the page cache, so none of them
    // can stand in front of the owner's login. Included at the top level of
    // this file (a try block is not a new scope): snap-in.php uses the global
    // $pdo.
    require_once __DIR__ . '/core/login-address.php';
    if (snapsmack_login_request_is_chosen_address($_SERVER, $settings)) {
        snapsmack_login_admin_headers();
        require __DIR__ . '/snap-in.php';
        exit;
    }

    require_once __DIR__ . '/core/custom-code-policy.php';
    snapsmack_emit_public_csp(snapsmack_owner_custom_code_enabled($settings));

    require_once __DIR__ . '/core/maintenance-gate.php';

    // ── Organized Mayhem JSON endpoint (early intercept) ──────────────────
    // The tabletop background (ss-engine-organized-mayhem.js) fetches its photo
    // pool from BASE_URL?ajax=mayhem. core/mayhem-data.php self-emits that JSON
    // and exits — but ONLY before any HTML is sent. The skins include it from
    // inside their landing template, AFTER meta.php has already streamed the
    // <head>, so an ?ajax=mayhem hit returned the whole HTML page (and the
    // Content-Type: application/json header silently failed) — r.json() then
    // threw, the pool came back empty, and the background stayed blank. Handle
    // it here, before page-cache and all rendering, so the engine gets clean
    // JSON. BASE_URL is needed for the absolute image src/url it builds.
    if (isset($_GET['ajax']) && $_GET['ajax'] === 'mayhem') {
        if (!defined('BASE_URL')) {
            define('BASE_URL', rtrim($settings['site_url'] ?? 'https://example.com/', '/') . '/');
        }
        require_once __DIR__ . '/core/mayhem-data.php';  // self-emits JSON + exits
    }

    require_once __DIR__ . '/core/page-cache.php';
    // Profile content negotiation below must run before any cached HTML is served.

    // Define BASE_URL from settings or fallback. Ensures trailing slash for consistent routing.
    if (!defined('BASE_URL')) {
        $db_url = $settings['site_url'] ?? 'https://example.com/';
        define('BASE_URL', rtrim($db_url, '/') . '/');
    }

    // Override defaults with database values if they exist
    $active_skin = ($settings['active_skin'] ?? '') ?: $active_skin;
    // Decode any HTML entities stored in the name (some import/legacy paths
    // saved it pre-encoded, e.g. "it&#039;s"); skins re-escape on output, so
    // decoding here prevents the double-encode that showed the raw &#039;.
    $site_name = html_entity_decode((string)($settings['site_name'] ?? $site_name), ENT_QUOTES | ENT_HTML5);

    // Installed PWAs start with ?source=pwa. Remember the shell selection so
    // tablets retain PHOTOGRAM while navigating inside the installed app.
    $_snapsmack_explicit_pwa = (($_GET['source'] ?? '') === 'pwa');
    if ($_snapsmack_explicit_pwa) {
        setcookie('snapsmack_pwa', '1', [
            'expires' => time() + 31536000, 'path' => '/',
            'secure' => snap_is_https(), 'httponly' => true, 'samesite' => 'Lax',
        ]);
        $_COOKIE['snapsmack_pwa'] = '1';
    }
    // A remembered PWA cookie must not defeat Chrome's "Desktop site"
    // control. Installed phone PWAs advertise ?1; an explicit PWA launch is
    // also honoured on its first request. Android tablets and desktop mode
    // advertise ?0 and should receive the selected desktop skin.
    $_snapsmack_desktop_hint = trim((string)($_SERVER['HTTP_SEC_CH_UA_MOBILE'] ?? '')) === '?0';
    $_snapsmack_pwa_shell = $_snapsmack_explicit_pwa
        || ((($_COOKIE['snapsmack_pwa'] ?? '') === '1') && !$_snapsmack_desktop_hint);

    // Choose the phone presentation by content model. PHOTOGRAM serves photo
    // and carousel sites; TELEGRAM gives SMACKTALK essays a proper reading view.
    // The PHOTOGRAM fallback keeps older installs usable until TELEGRAM arrives.
    $_snapsmack_mobile_skin = SNAPSMACK_MOBILE_SKIN;
    if (($settings['site_mode'] ?? 'photoblog') === 'smacktalk'
        && is_dir(__DIR__ . '/skins/telegram')) {
        $_snapsmack_mobile_skin = 'telegram';
    }
    if ((snapsmack_is_mobile() || $_snapsmack_pwa_shell)
        && $_snapsmack_mobile_skin !== ''
        && is_dir(__DIR__ . '/skins/' . $_snapsmack_mobile_skin)) {
        $active_skin = $_snapsmack_mobile_skin;
    }

    // Overlay skin-scoped settings so each skin retains its own customizations
    snapsmack_apply_skin_settings($settings, $active_skin);
    $skin_view = snapsmack_prepare_skin_view($pdo, $settings, $active_skin);

    // --- HOMEPAGE MODE: STATIC PAGE ---
    // If no specific slug is requested and homepage_mode is static_page, render the
    // chosen page using the same pattern as page.php instead of the image feed.
    $path_info = $_SERVER['PATH_INFO'] ?? '';
    $requested_slug = trim($path_info, '/');

    if (empty($requested_slug)) $requested_slug = $_GET['s'] ?? $_GET['name'] ?? null;

    // --- SKIN PAGES (SS-1788) ---
    // A standalone page the ACTIVE skin serves at an address of its own
    // (manifest "pages"). Every rule about which addresses qualify lives in
    // core/skin-pages.php; with any other skin this falls through to the
    // normal router. Before the page cache, so it is never stored.
    if (is_string($requested_slug) && $requested_slug !== '' && !str_contains(trim($requested_slug, '/'), '/')) {
        require_once __DIR__ . '/core/skin-pages.php';
        $_sp_slug = trim($requested_slug, '/');
        $_sp_manifest = load_skin_manifest($active_skin);
        $_sp_template = snapsmack_skin_page_template(is_array($_sp_manifest) ? $_sp_manifest : [], $_sp_slug, __DIR__);
        if ($_sp_template !== null) {
            require_once __DIR__ . '/core/skin-view-contract.php';
            $_sp_view = snapsmack_build_skin_view([
                'status' => 200,
                'kind' => 'skin_page',
                'slug' => $_sp_slug,
                'skin_page' => [
                    'slug' => $_sp_slug,
                    'asset_base' => BASE_URL . 'skins/' . rawurlencode((string)$active_skin) . '/',
                    'lines' => snapsmack_skin_page_lines($_sp_manifest, $settings),
                ],
            ], [
                'site_name' => (string)($settings['site_name'] ?? ''),
                'site_url' => BASE_URL,
                'base_url' => BASE_URL,
                'skin_slug' => (string)$active_skin,
                'registered_assets' => snapsmack_skin_page_assets($_sp_manifest, $_sp_slug),
            ]);
            header('X-Robots-Tag: noindex, nofollow');
            header('Cache-Control: no-cache');
            if (snapsmack_render_strict_skin_template(__DIR__ . '/skins/' . $active_skin, $_sp_template, $_sp_view)) exit;
        }
        unset($_sp_slug, $_sp_manifest, $_sp_template, $_sp_view);
    }

    require_once __DIR__ . '/core/public-route-aliases.php';
    $slash_location = snapsmack_public_slash_location(
        (string)($_SERVER['REQUEST_URI'] ?? ''),
        BASE_URL,
        is_string($requested_slug) ? $requested_slug : '',
        (string)($_SERVER['REQUEST_METHOD'] ?? '')
    );

    // --- PORTFOLIO PATHS: /<album>/<category>/<slug> (SS-1185) ---
    // THE ONLY PLACE IN THE PRODUCT WHERE A URL PATH BECOMES A SLUG, which is
    // why the resolver is called here and nowhere else. The three public
    // controllers below (SMACKTALK, strict, legacy) all read $requested_slug
    // and all understand a flat post slug already, so turning the three
    // segments into that slug here reaches all three without touching any of
    // them -- and without three copies of the decision, which is the shape that
    // let the SMACKTALK search fix land on one path while another served the
    // site.
    //
    // IT MUST RUN AFTER THE ?name / ?s FALLBACK ABOVE, AND IT DID NOT. I first
    // put this block between the PATH_INFO read and that fallback, which made
    // the whole feature dead on every live site: the rewrite in
    // core/htaccess-template hands the path over in ?name, NOT in PATH_INFO, so
    // PATH_INFO is empty here and the resolver was being asked about an empty
    // string every time. Found by serving the thing over real HTTP, where
    // php -S showed PATH_INFO unset; reading the code, the order looked right.
    //
    // A one- or two-segment path gets a verdict of 'none' without a single
    // query, so every existing URL on every site costs exactly what it cost
    // before. core/portfolio-route.php holds the WHOLE decision; this block
    // only applies it. There is deliberately no "has a slash in it" shortcut
    // here -- a cheap test at the call site is still a copy of the decision,
    // and a copy is the thing being avoided.
    if ($requested_slug !== null && $requested_slug !== '') {
        require_once __DIR__ . '/core/portfolio-route.php';
        $_pf_route = snap_portfolio_route_for_request($pdo, $requested_slug);
        if (($_pf_route['action'] ?? 'none') === 'redirect') {
            header('Location: ' . rtrim(BASE_URL, '/') . $_pf_route['path'], true, 301);
            exit;
        }
        if (($_pf_route['action'] ?? 'none') === 'serve') {
            $requested_slug = $_pf_route['slug'];
        }
        unset($_pf_route);
    }

    // --- FEDIVERSE public profile (fediverse actor page at instance/username) ---
    // The address a Pixelfed user expects. Content-negotiate: a fediverse server
    // (activity+json) gets the actor doc; a browser gets the Pixelfed-faithful
    // profile. Only fires for the exact handle with federation ON, so ordinary
    // slugs are never intercepted. Cheap gate first — no library load otherwise.
    if ($requested_slug !== null && $requested_slug !== ''
        && ($settings['fediverse_enabled'] ?? '0') === '1') {
        require_once __DIR__ . '/core/fediverse.php';
        if (sv_enabled($settings) && strcasecmp((string)$requested_slug, sv_handle($settings)) === 0) {
            $pp_accept = $_SERVER['HTTP_ACCEPT'] ?? '';
            if (stripos($pp_accept, 'activity+json') !== false || stripos($pp_accept, 'ld+json') !== false) {
                header('Content-Type: application/activity+json; charset=utf-8');
                echo json_encode(sv_actor_doc($pdo, $settings), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                exit;
            }
            include __DIR__ . '/core/public-profile.php';
            exit;
        }
    }

    page_cache_serve_or_start($settings);

    // --- CMS-OWNED PUBLIC CONTROLLER ---
    // The avatar, resolved exactly as PHOTOGRAM resolved it before the strict
    // conversion. Skin settings are stored SCOPED as "<skin>__<key>", and the
    // conversion kept only the unscoped lookup -- so a site whose avatar was
    // saved under photogram__skin_avatar rendered the grey placeholder
    // instead, on every photoblog's mobile view. The fallback chain to the
    // header logo, site logo and favicon is the reference's, unchanged.
    if (!function_exists('snapsmack_public_avatar_url')) {
        function snapsmack_public_avatar_url(array $settings): string {
            $skin = (string)($settings['active_skin'] ?? '');
            $file = '';
            foreach ([$settings['skin_avatar'] ?? '',
                      $skin !== '' ? ($settings[$skin . '__skin_avatar'] ?? '') : '',
                      $settings['header_logo_url'] ?? '',
                      $settings['site_logo'] ?? '',
                      $settings['favicon_url'] ?? ''] as $candidate) {
                $candidate = trim((string)$candidate);
                if ($candidate !== '') { $file = $candidate; break; }
            }
            if ($file === '') return '';
            if (preg_match('#^https?://#i', $file)) return $file;
            return (defined('BASE_URL') ? BASE_URL : '/') . ltrim($file, '/');
        }
    }

    // Presentation-only skins may opt into a reusable controller. Core owns
    // request parsing, data access, redirects and status; the skin receives a
    // bounded view model and renders markup only.
    $_active_manifest = load_skin_manifest($active_skin);
    if (($settings['crossover_disabled'] ?? '0') === '1') {
        require_once __DIR__ . '/core/alternates.php';
        $_active_manifest = snapsmack_crossover_public_manifest($_active_manifest, $settings);
    }
    $_active_skin_version = preg_replace('/[^A-Za-z0-9._-]/', '', (string)($_active_manifest['version'] ?? ''));
    if ($_active_skin_version === '') $_active_skin_version = defined('SNAPSMACK_VERSION_SHORT') ? SNAPSMACK_VERSION_SHORT : '1';
    // assets/css/public-base.css reaches the skins as bounded data, the same
    // way their own stylesheet does. It cannot be a function call inside a
    // template: the skin security gate blocks unescaped output there, and it
    // blocked all twenty-six skins when I first tried it that way.
    $_base_style_url = (defined('BASE_URL') ? BASE_URL : '/') . 'assets/css/public-base.css'
        . (defined('SNAPSMACK_VERSION_SHORT') ? '?v=' . rawurlencode(SNAPSMACK_VERSION_SHORT) : '');
    $_active_skin_style_url = (defined('BASE_URL') ? BASE_URL : '/') . 'skins/' . rawurlencode($active_skin)
        . '/style.css?v=' . rawurlencode($_active_skin_version);
    $_active_variant = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($settings['active_skin_variant'] ?? '')));
    $_active_skin_variant_url = '';
    if ($_active_variant !== '' && array_key_exists($_active_variant, $_active_manifest['variants'] ?? [])
        && is_file(__DIR__ . '/skins/' . $active_skin . '/variant-' . $_active_variant . '.css')) {
        $_active_skin_variant_url = (defined('BASE_URL') ? BASE_URL : '/') . 'skins/' . rawurlencode($active_skin)
            . '/variant-' . rawurlencode($_active_variant) . '.css?v=' . rawurlencode($_active_skin_version);
    }
    require_once __DIR__ . '/core/asset-registry.php';
    $_registered_skin_assets = snapsmack_skin_declared_assets($_active_manifest, $settings);
    // These strict grid-family skins render CMS frame tokens. The stylesheet is
    // CMS-owned (skins must not declare it), so strict pages have to register it
    // here just as legacy pages receive it through core/meta.php.
    $_frame_token_skins = ['aurora', 'game-on', 'heuristic', 'instant-camera', 'jive-turkey', 'parade', 'sliders', 'sudden-impact', 'the-grid'];
    if (in_array($active_skin, $_frame_token_skins, true)) {
        $_registered_skin_assets = snapsmack_merge_registered_assets(
            $_registered_skin_assets,
            ['styles' => ['asset:public:ss-frame-tokens']]
        );
    }
    if (($_active_manifest['cms_controller'] ?? '') === 'smacktalk') {
        require_once __DIR__ . '/core/smacktalk-public-controller.php';

        // THE ENGINES EVERY PUBLIC PAGE GETS, which this branch never had.
        //
        // snapsmack_public_runtime() declares Thomas, the F1 help modal, the
        // cookie notice and the keyboard engine at its common exit. A
        // SMACKTALK site does not go through that function -- it goes through
        // snapsmack_smacktalk_request() below -- so on the five skins that set
        // cms_controller=smacktalk (ALFRED, STANLEY, TELEGRAM, TILEZ,
        // WRITING-WITH-IMPACT) all four were simply absent.
        //
        // Measured on the owner's own live sites, both already running
        // 0.7.972D: baddaywithacamera.ca (TILEZ) served ss-engine-thomas.js
        // ZERO times; acolourlesslife.ca (CHAPLIN) served it once. The 972D
        // note said these reached "all 30 skins" -- that was measured through
        // the public-runtime path for all 30, which is not the same as
        // measuring the path each skin actually uses.
        //
        // The list is snapsmack_public_engine_assets() so there is ONE
        // declaration and two callers. Do not inline it here again.
        require_once __DIR__ . '/core/public-runtime.php';
        $_registered_skin_assets = snapsmack_merge_registered_assets(
            $_registered_skin_assets,
            snapsmack_public_engine_assets()
        );

        // The consent banner needs its decision worked out while the database
        // is still in hand; the component that prints it has none. Same call
        // public-runtime makes, for the same reason.
        require_once __DIR__ . '/core/consent-runtime.php';
        require_once __DIR__ . '/core/thomas-uid.php';
        $GLOBALS['snapsmack_consent'] = snapsmack_consent_prepare($pdo, $settings);

        // THE MANIFEST TRAVELS WITH THE REQUEST. The controller needs the
        // skin's declared signature_surface, and $_active_manifest is already
        // loaded earlier in this file by load_skin_manifest($active_skin) --
        // loading it a second time inside the controller would be a second
        // source of truth for which skin is active. Optional parameter, so the
        // admin preview caller is unaffected and defaults to light.
        //
        // NO LINE NUMBER HERE ON PURPOSE. The first version said "line 232",
        // which is correct on this branch and on dev -- I checked both, and
        // Muse's review put it at 437, which is the one nit of hers today I am
        // not taking. But a line number in a comment goes stale the moment
        // anybody inserts a line above it, so naming the call is the durable
        // answer and the disagreement stops mattering.
        $_smacktalk = snapsmack_smacktalk_request($pdo, $settings, [
            'view' => $_GET['view'] ?? '',
            'post_slug' => $_GET['post'] ?? '',
            'post_id' => $_GET['id'] ?? 0,
            'page_slug' => $_GET['slug'] ?? '',
            'page' => $_GET['page'] ?? 1,
            'category' => $_GET['category'] ?? 0,
            'album' => $_GET['album'] ?? 0,
            // SS-1774 family: a featured-posts archive filtered to one month
            // (STANLEY's Kubrick "Archives" links). Validated as YYYY-MM by
            // SnapPublicRepository::monthRange(); anything else is ignored.
            'month' => is_string($_GET['month'] ?? null) ? $_GET['month'] : '',
            // Both spellings, the same way archive.php accepts them: skin
            // search boxes post ?q=, the stats logger uses ?search=.
            'search' => $_GET['q'] ?? $_GET['search'] ?? '',
            'requested_slug' => $requested_slug ?? '',
            'route_aliases' => $skin_view['route_aliases'] ?? [],
        ], is_array($_active_manifest) ? $_active_manifest : []);
        // A SMACKTALK skin without a photo template can only serve essays and pages
        // here. Render its 404 before the legacy photo shell opens a second document.
        if (empty($_active_manifest['templates']['photo']) && $requested_slug !== null && $requested_slug !== ''
            && empty($_smacktalk['handled'])) {
            $_smacktalk = ['handled' => true, 'kind' => 'not_found', 'page_title' => '404 — Not Found'];
        }
        if (!empty($_smacktalk['handled'])) {
            if (!empty($_smacktalk['redirect'])) {
                header('Location: ' . $_smacktalk['redirect'], true, (int)($_smacktalk['redirect_status'] ?? 302));
                exit;
            }
            if (($_smacktalk['kind'] ?? '') === 'not_found') {
                http_response_code(404);
            } else {
                snapsmack_public_redirect_resolved_slash($slash_location);
            }
                require_once __DIR__ . '/core/trusted-html.php';
                require_once __DIR__ . '/core/skin-render-helpers.php';
                require_once __DIR__ . '/core/skin-view-contract.php';
                require_once __DIR__ . '/core/skin-presentation.php';
                if (isset($_smacktalk['rendered_content'])) {
                    $_smacktalk['rendered_content'] = snapsmack_trusted_html((string)$_smacktalk['rendered_content']);
                }
                $_registered_skin_assets = snapsmack_merge_registered_assets(
                    $_registered_skin_assets,
                    snapsmack_assets_required_by_content($_smacktalk)
                );
                $_smacktalk['navigation'] = $skin_view['navigation'] ?? [];
                if (($_smacktalk['kind'] ?? '') === 'single' && empty($_smacktalk['preview'])) {
                    require_once __DIR__ . '/core/tile-like-control.php';
                    if (snap_tile_like_enabled($settings)) {
                        snap_tile_like_session();
                    }
                    header('Cache-Control: private, no-store', true);
                    $_smacktalk['community'] = snapsmack_public_community_block(
                        $pdo, $settings, $_smacktalk['post'], $_active_manifest, true
                    );
                } elseif (in_array('smack-tile-like', (array)($_active_manifest['require_scripts'] ?? []), true)) {
                    require_once __DIR__ . '/core/tile-like-control.php';
                    $_smacktalk = snap_smacktalk_tile_likes($pdo, $settings, $_smacktalk);
                }
                // SS-986D: THE SMACKTALK FRONT FEED PAGES LIKE THE STRICT LANDING.
                //
                // Both SMACKTALK feeds use the shared pager and read ?page.
                // Diary continuation must keep the owner's Diary route instead of switching to Home.
                if (($_smacktalk['kind'] ?? '') === 'feed') {
                    $_feedBase = snap_route_url_raw('home');
                    if (!empty($_smacktalk['is_diary'])) {
                        $_feedAliases = $skin_view['route_aliases'] ?? [];
                        $_feedBase = in_array('diary', $_feedAliases, true)
                            ? snapsmack_public_route_url(BASE_URL, $_feedAliases, 'diary', 'diary')
                            : $_feedBase . '?view=diary';
                    }
                    $_feedQuery = str_contains($_feedBase, '?') ? '&page=' : '?page=';
                    $_feedPage = max(1, (int)($_smacktalk['page'] ?? 1));
                    $_feedNext = (int)($_smacktalk['next_page'] ?? 0);
                    $_smacktalk['next_url'] = $_feedNext > $_feedPage
                        ? snap_same_origin_path($_feedBase . $_feedQuery . $_feedNext)
                        : null;
                    $_smacktalk['previous_url'] = $_feedPage > 1
                        ? snap_same_origin_path($_feedBase . ($_feedPage > 2 ? $_feedQuery . ($_feedPage - 1) : ''))
                        : null;
                }
                // A STRICT SKIN NEVER LOADS core/meta.php, so the stale-option-CSS repair
                // that lived in that head could never run here -- and four skins print only
                // that compiled blob, so their declared controls silently did nothing until
                // somebody pressed Save. Repair it before the view is built, because the view
                // prints from $settings on this same request.
                require_once __DIR__ . '/core/skin-css-recompile.php';
                require_once __DIR__ . '/core/share-card.php'; // SS-1069
                snapsmack_public_css_refresh_if_stale($pdo, (string)$active_skin, $settings);
                // 1015D THE OTHER SIDE: the references a crossover skin prints
                // as data-ref (post and page titles and bodies, menu labels).
                // A skin that does not declare crossover gets nothing added.
                $_smacktalk = snapsmack_crossover_annotate_response(is_array($_active_manifest) ? $_active_manifest : [], $_smacktalk);
                $_smacktalk_crop_circles = snapsmack_prepare_crop_circles(
                    $pdo,
                    $settings,
                    $_active_manifest,
                    $_smacktalk['navigation'] ?? []
                );
                $_strict_view = snapsmack_build_skin_view($_smacktalk, [
                    'site_name' => (string)($settings['site_name'] ?? ''),
                    'tagline' => (string)($settings['site_tagline'] ?? ''),
                    'base_url' => defined('BASE_URL') ? BASE_URL : '/',
                    'language' => 'en',
                    'direction' => 'ltr',
                    'owner_name' => (string)($settings['site_author'] ?? ''),
                    'site_description' => (string)($settings['site_description'] ?? ''),
                    'avatar_url' => snapsmack_public_avatar_url($settings),
            // THE HEADER LOGO, WHICH A STRICT SKIN COULD NOT GET.
            //
            // site.brand_logo has been in the view-model allowlist all along
            // and NOTHING EVER POPULATED IT: a skin asking for it received
            // nothing on every site, and there is no other logo key here --
            // avatar_url above is the owner's portrait, not the masthead. A
            // strict skin that wanted the logo had to do without, and GLIDE's
            // header is the first to ask for it out loud.
            //
            // THE PRECEDENCE IS core/header.php's, NOT A NEW ONE. That file
            // unifies two uploaders -- the Image Engine's HEADER LOGO ASSET
            // (header_logo_url) and the masthead's Custom Logo Image
            // (site_logo) -- and header_logo_url wins when both are set. A
            // second, subtly different answer here is how one page ends up
            // showing a different logo from another.
            //
            // Deliberately NOT applying header.php's header_type rule: that
            // decides whether the LEGACY masthead draws text or an image,
            // which is presentation. A strict skin is handed the logo it has
            // and decides for itself whether to draw it.
            'brand_logo' => (string)($settings['header_logo_url'] ?? '') !== ''
                ? (string)$settings['header_logo_url']
                : (string)($settings['site_logo'] ?? ''),
                    'favicon_url' => snapsmack_public_favicon_url($settings, (string)$active_skin),
                    'og_image_url' => (string)($_smacktalk['post']['cover_url'] ?? ''),
                    'share_card' => snapsmack_share_card_for_response($settings, $_smacktalk), // SS-1069
                    'skin_slug' => (string)$active_skin,
                    'skin_style_url' => $_active_skin_style_url,
            'base_style_url' => $_base_style_url,
                    'skin_variant_url' => $_active_skin_variant_url,
                    'skin_custom_style' => snapsmack_skin_custom_style($settings),
                    'skin_presentation' => snapsmack_skin_presentation($settings, (string)$active_skin),
                    'info_page_url' => snapsmack_prepare_info_page_url($pdo, $settings, (string)$active_skin),
                    'archive_layout' => (string)($settings['archive_layout'] ?? 'square'),
                    'owner_custom_code' => snapsmack_owner_custom_code($settings),
                    'registered_assets' => $_registered_skin_assets + ['config' => true], // SS-1042: settings reach strict pages
                    'footer' => snapsmack_prepare_public_footer($settings, $_active_manifest),
                    'crop_circles' => $_smacktalk_crop_circles,
                    'social_dock' => snapsmack_social_dock_model($_smacktalk_crop_circles, $_active_manifest),
                    // SS-1774/1775. The sidebar lists a skin asks for with
                    // "sidebar_widgets". BOTH strict paths supply it: the first
                    // build added it only to snapsmack_public_presentation(),
                    // which these arrays do not call, and STANLEY rendered
                    // without it (Codex, room 12194).
                    'sidebar' => snapsmack_prepare_public_sidebar($pdo, $settings, is_array($_active_manifest) ? $_active_manifest : [], (string)$active_skin),
                    // 1015D: the site title/tagline/description references.
                    'xref' => snapsmack_crossover_site_refs(is_array($_active_manifest) ? $_active_manifest : []),
                ]);
                // The SMACKTALK controller exits here too, so it had the same
                // silent hole: a converted SMACKTALK site recorded nothing.
                $_hit_kind = (string)($_smacktalk['kind'] ?? '');
                // AND 'single' IS A SMACKTALK KIND, which this table did not know.
                // SS-1129 made snapsmack_scrolltime_tag() eligible for a written
                // post on the reasoning that "a long written post is page_type
                // 'page'". On this path it was not: the SMACKTALK controller calls
                // one post 'single', 'single' was not a key here, so no hit was
                // logged at all and the gate SS-1129 added could never be reached.
                // The fix was necessary and, by itself, did nothing.
                //
                // COLLECTION ONLY, on the same terms SS-1129 set out: every reader
                // of dwell_ms filters page_type IN ('landing','archive'), so mapping
                // a post to 'page' starts recording it and moves no reported figure.
                //
                // AND 'feed' IS THE SMACKTALK FRONT PAGE, which was logging nothing
                // at all: no view, no dwell. The controller calls the landing diary
                // 'feed' and this table had no such key, so the one page a text site
                // is read from recorded less than its archive did.
                //
                // THIS ONE DOES MOVE A REPORTED NUMBER, which is why I raised it as
                // SS-1204 instead of mapping it with the rest. Every reader filters
                // page_type IN ('landing','archive'), so a front-page row reaches
                // the SCROLL TIME tile and changes what that figure means from this
                // build on. The coordinator ruled on 5 Nov 2026: Sean's rule already
                // says a SMACKTALK landing page gets a beacon, and a front page
                // logging no hits at all is a bug. Ruled, not assumed, and the owner
                // is being told the tile will start counting front pages.
                //
                // 'taxonomy' IS STILL ABSENT, by the same ruling: nobody has asked
                // for a beacon there. The test keeps reporting it so that held does
                // not quietly become forgotten.
                $_hit_types = [
                    'landing' => 'landing', 'photo' => 'image', 'post' => 'image',
                    'page' => 'page', 'collection' => 'page', 'blogroll' => 'page',
                    'single' => 'page', 'feed' => 'landing',
                    'hashtag' => 'hashtag', 'search' => 'search',
                    'archive' => 'archive', 'albums' => 'archive', 'collections' => 'archive',
                ];
                if (isset($_hit_types[$_hit_kind]) && (int)($_smacktalk['status'] ?? 200) === 200) {
                    $_hit_item = is_array($_smacktalk['item'] ?? null) ? $_smacktalk['item'] : [];
                    snapsmack_log_hit($pdo, $settings, [
                        'page_type' => $_hit_types[$_hit_kind],
                        'page_slug' => $_hit_item['img_slug'] ?? $_hit_item['slug'] ?? null,
                        'image_id'  => $_hit_item['id'] ?? null,
                    ]);
                    snapsmack_maybe_rollup($pdo);
                }
                unset($_hit_types, $_hit_kind, $_hit_item);

                $_template_map = is_array($_active_manifest['templates'] ?? null) ? $_active_manifest['templates'] : [];
                $_strict_template = (string)($_template_map[$_smacktalk['kind'] ?? ''] ?? $_template_map['default'] ?? '');
                if ($_strict_template !== '' && snapsmack_render_strict_skin_template(
                    __DIR__ . '/skins/' . $active_skin,
                    $_strict_template,
                    $_strict_view
                )) exit;
                http_response_code(500);
                echo '<!doctype html><meta charset="utf-8"><title>SNAPSMACK</title><p>Presentation unavailable.</p>';
                exit;
        }
    }

    if (($_active_manifest['cms_controller'] ?? '') === 'public') {
        require_once __DIR__ . '/core/public-runtime.php';
        require_once __DIR__ . '/core/skin-render-helpers.php';
        require_once __DIR__ . '/core/skin-view-contract.php';
        require_once __DIR__ . '/core/skin-presentation.php';
        $_public_aliases = $skin_view['route_aliases'] ?? [];
        // Ask the owner-content question BEFORE the canonicalizer below, not
        // after. snapsmack_public_runtime() further down also asks it, but it
        // runs AFTER this block, so the redirect was being decided on the
        // default answer. Muse caught the same shape on the SMACKTALK path.
        snapsmack_public_archive_slug_taken($pdo);
        $_legacy_public_view = strtolower(trim((string)($_GET['view'] ?? '')));
        if ($_legacy_public_view !== '' && !defined('SNAPSMACK_INTERNAL_ARCHIVE_DISPATCH')) {
            if (($settings['site_mode'] ?? '') === 'carousel' && $_legacy_public_view === 'archive') {
                header('Location: ' . BASE_URL, true, 301);
                exit;
            }
            // Ask the canonical function rather than the alias table directly,
            // so ?view=archive lands on /archive like every other emitter.
            // Fallback '' keeps the old guard: a view with no alias at all is
            // still not redirected anywhere.
            $_public_alias_slug = snapsmack_public_canonical_slug($_legacy_public_view, $_public_aliases, '');
            if (is_string($_public_alias_slug) && $_public_alias_slug !== '') {
                header('Location: ' . rtrim(BASE_URL, '/') . '/' . rawurlencode($_public_alias_slug), true, 301);
                exit;
            }
        }
        $_public_settings = $settings;
        // Preserve the pre-strict homepage contract at the CMS boundary. A
        // skin that owns a landing template receives the landing feed; a skin
        // without one opens on its newest photograph. The controller must not
        // guess this from a hand-maintained skin-name list.
        $_public_settings['skin_has_landing'] = !empty($_active_manifest['features']['has_landing']);
        $_public = snapsmack_public_runtime($pdo, [
            'view' => $_GET['view'] ?? '', 'query' => $_GET['q'] ?? '',
            'tag' => $_GET['tag'] ?? '',
            'search_json' => ($_GET['format'] ?? '') === 'json' && empty($_GET['pg']),
            // Preserve the original GramOfSmack image links. Older installs and
            // shared links use ?s=<image-slug>; it is a route alias, not a
            // separate rendering path, so it must enter the strict controller.
            'slug' => $requested_slug ?? ($_GET['slug'] ?? ($_GET['s'] ?? '')),
            // Historical feed engines use ?p=N; public routes also accept the
            // descriptive ?page=N form. Normalize both at the CMS boundary.
            'id' => $_GET['id'] ?? 0,
            // ?c=N is the cursor the wall engines send when fetching the
            // next batch of tiles. It is checked first because only those
            // engines send it; the historical ?p=N normalisation below is
            // untouched and still required by the justified-feed contract.
            'page' => $_GET['c'] ?? ($_GET['page'] ?? ($_GET['p'] ?? 1)),
            'category_id' => $_GET['category'] ?? ($_GET['cat'] ?? 0),
            'album_id' => $_GET['album'] ?? 0,
            // SS-1290: the archive filter bar's ?f[]=cat:N / alb:N / col:N /
            // usr:N selections, parsed exactly as archive.php parsed them.
            'filters' => (require_once __DIR__ . '/core/archive-filter.php') ? snapsmack_archive_filter_tokens($_GET) : [],
            'sort' => $_GET['sort'] ?? '',
            'fragment' => !empty($_GET['modal']),
            'route_aliases' => $skin_view['route_aliases'] ?? [],
            // The community component reads community_comments / _likes /
            // _reactions from the skin manifest before falling back to the
            // global settings, so the manifest has to reach it.
            'skin_manifest' => is_array($_active_manifest) ? $_active_manifest : [],
            // The archive's layout choice and the two states the visitor's
            // last visit left behind. Named one at a time rather than handing
            // the runtime all of $_COOKIE: these three are the whole surface
            // the archive controls read.
            'archive_layout_choice'   => $_GET['layout'] ?? '',
            'archive_layout_cookie'   => $_COOKIE['smack_archive_layout'] ?? '',
            'archive_calendar_cookie' => $_COOKIE['smack_archive_calendar'] ?? '',
        ], $_public_settings);
        // The strict photoblog controller can answer with a redirect (a
        // disabled archive goes home), the same way the SMACKTALK path does above.
        if (!empty($_public['redirect'])) {
            header('Location: ' . $_public['redirect'], true, (int)($_public['status'] ?? 302));
            exit;
        }
        if (($_public['status'] ?? 500) === 200) {
            snapsmack_public_redirect_resolved_slash($slash_location);
        }
        if (isset($_public['search_json'])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($_public['search_json'], JSON_INVALID_UTF8_SUBSTITUTE);
            exit;
        }
        if (!empty($_GET['viewer_comments'])
            && in_array($_public['kind'] ?? '', ['photo', 'post'], true)) {
            header('Cache-Control: private, no-store');
            echo '<div class="wall-comment-content">'
                . snap_render_html($_public['community'] ?? '') . '</div>';
            exit;
        }
        if (!empty($skin_view['navigation']) && is_array($skin_view['navigation'])) {
            $_public['navigation'] = $skin_view['navigation'];
        }
        if (!empty($skin_view['about_url'])) {
            $_public['about_url'] = (string)$skin_view['about_url'];
        }
        if (is_array($_public['required_assets'] ?? null)) {
            $_registered_skin_assets = snapsmack_merge_registered_assets(
                $_registered_skin_assets,
                $_public['required_assets']
            );
        }
        $_public = snapsmack_crossover_annotate_response($_active_manifest, $_public);
        http_response_code((int)($_public['status'] ?? 500));
        // A STRICT SKIN NEVER LOADS core/meta.php, so the stale-option-CSS repair
        // that lived in that head could never run here -- and four skins print only
        // that compiled blob, so their declared controls silently did nothing until
        // somebody pressed Save. Repair it before the view is built, because the view
        // prints from $settings on this same request.
        require_once __DIR__ . '/core/skin-css-recompile.php';
        require_once __DIR__ . '/core/share-card.php'; // SS-1069
        snapsmack_public_css_refresh_if_stale($pdo, (string)$active_skin, $settings);
        $_crop_circles = snapsmack_prepare_crop_circles($pdo, $settings, $_active_manifest, $_public['navigation'] ?? []);
        $_strict_view = snapsmack_build_skin_view($_public, [
            'site_name' => (string)($settings['site_name'] ?? ''),
            'tagline' => (string)($settings['site_tagline'] ?? ''),
            'base_url' => defined('BASE_URL') ? BASE_URL : '/',
            'language' => 'en', 'direction' => 'ltr',
            'owner_name' => (string)($settings['site_author'] ?? ''),
            'site_description' => strip_tags((string)($settings['site_description'] ?? '')),
            'avatar_url' => snapsmack_public_avatar_url($settings),
            // THE HEADER LOGO, WHICH A STRICT SKIN COULD NOT GET.
            //
            // site.brand_logo has been in the view-model allowlist all along
            // and NOTHING EVER POPULATED IT: a skin asking for it received
            // nothing on every site, and there is no other logo key here --
            // avatar_url above is the owner's portrait, not the masthead. A
            // strict skin that wanted the logo had to do without, and GLIDE's
            // header is the first to ask for it out loud.
            //
            // THE PRECEDENCE IS core/header.php's, NOT A NEW ONE. That file
            // unifies two uploaders -- the Image Engine's HEADER LOGO ASSET
            // (header_logo_url) and the masthead's Custom Logo Image
            // (site_logo) -- and header_logo_url wins when both are set. A
            // second, subtly different answer here is how one page ends up
            // showing a different logo from another.
            //
            // Deliberately NOT applying header.php's header_type rule: that
            // decides whether the LEGACY masthead draws text or an image,
            // which is presentation. A strict skin is handed the logo it has
            // and decides for itself whether to draw it.
            'brand_logo' => (string)($settings['header_logo_url'] ?? '') !== ''
                ? (string)$settings['header_logo_url']
                : (string)($settings['site_logo'] ?? ''),
            'favicon_url' => snapsmack_public_favicon_url($settings, (string)$active_skin),
            'og_image_url' => ($_public['kind'] ?? '') === 'landing'
                ? snapsmack_public_brand_image_url((string)($settings['og_image_override'] ?? '')) : '',
            'share_card' => snapsmack_share_card_for_response($settings, $_public), // SS-1069
            'skin_slug' => (string)$active_skin,
            'skin_style_url' => $_active_skin_style_url,
            'base_style_url' => $_base_style_url,
            'skin_variant_url' => $_active_skin_variant_url,
            'skin_custom_style' => snapsmack_skin_custom_style($settings),
            'skin_presentation' => snapsmack_skin_presentation($settings, (string)$active_skin),
            // Which of this skin's own options is its main content width.
            // The archive control row caps itself with it; without it the
            // docked T/M group measures from the window and hangs past the
            // photographs. Seven skins call it main_canvas_width, which
            // stays the default, and the rest each named their own.
            'skin_canvas_width_option' => (string)($_active_manifest['features']['canvas_width_option'] ?? ''),
            'archive_layout' => (string)($settings['archive_layout'] ?? 'square'),
            'archive_thumb_style' => (string)($settings['archive_thumb_style'] ?? 'cropped'),
            'archive_filter_variant' => (($_active_manifest['features']['archive_filter_variant'] ?? '') === 'legacy-selects')
                ? 'legacy-selects' : 'panel',
            'archive_grid' => snapsmack_archive_grid_metrics(
                $settings, (string)($settings['archive_thumb_style'] ?? 'cropped')),
            'search_dock' => snapsmack_gram_search_dock_presentation($settings),
            'owner_custom_code' => snapsmack_owner_custom_code($settings),
            'registered_assets' => $_registered_skin_assets + ['config' => true], // SS-1042: settings reach strict pages
            'footer' => snapsmack_prepare_public_footer($settings, $_active_manifest),
            'slickr_profile' => $active_skin === 'slickr' ? snapsmack_prepare_slickr_profile($pdo, $settings, $_public['navigation'] ?? []) : [],
            'crop_circles' => $_crop_circles,
            'social_dock' => snapsmack_social_dock_model($_crop_circles, $_active_manifest),
            'sidebar' => snapsmack_prepare_public_sidebar($pdo, $settings, is_array($_active_manifest) ? $_active_manifest : [], (string)$active_skin),
            'xref' => snapsmack_crossover_site_refs(is_array($_active_manifest) ? $_active_manifest : []),
        ]);

        // PHOTOGRAM's phone feed uses its historical ?format=json&p=N wire
        // contract. Return bounded tile markup instead of a full HTML page.
        if ($active_skin === 'photogram'
            && ($_GET['format'] ?? '') === 'json'
            && in_array((string)($_public['kind'] ?? ''), ['landing', 'archive'], true)) {
            $_photogram_tiles = '';
            foreach (($_strict_view['response']['items'] ?? []) as $_photogram_item) {
                if (!is_array($_photogram_item)) continue;
                $_photogram_tiles .= (string)snap_render_component('photogram-grid-cell', ['item' => $_photogram_item]);
            }
            $_photogram_next = (int)($_strict_view['response']['next_page'] ?? 0);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode([
                'html' => $_photogram_tiles,
                'has_more' => $_photogram_next > 0 && $_photogram_tiles !== '',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        // ── Endless-scroll tiles for a photo wall ────────────────────────
        // ss-engine-rows/columns fetch "?pg=wall&format=json&c=N" as the
        // sentinel nears the viewport and append data.html into the grid.
        // That request used to be answered only by a skin's landing.php, and
        // the strict conversion deleted every one of those files, so the
        // fetch received a whole HTML document, could not parse it, and the
        // wall stopped at its first batch for good. The URL the engine builds
        // is relative, so it already carries the route -- an archive page
        // asks for more archive. Tiles come from the same wall-tile component
        // the page itself renders, so a scrolled-in photograph is identical
        // to one that arrived with the page.
        if (($_GET['format'] ?? '') === 'json' && ($_GET['pg'] ?? '') === 'wall') {
            $_wall_tiles = '';
            // Search keeps photographs under results.photographs while the
            // landing/archive/hashtag routes use items.  The page renderer
            // already understands both shapes; the JSON continuation must do
            // the same or page two of a search is silently returned empty.
            $_wall_items = (($_strict_view['response']['kind'] ?? '') === 'search')
                ? ($_strict_view['response']['results']['photographs'] ?? [])
                : ($_strict_view['response']['items'] ?? []);
            foreach ($_wall_items as $_wall_item) {
                if (!is_array($_wall_item)) continue;
                $_wall_tiles .= (string)snap_render_component('wall-tile', ['item' => $_wall_item]);
            }
            // has_more is derived from the cursor, not read, because the two
            // routes that own a wall disagree: the archive response carries
            // has_more AND next_page, while the LANDING response -- which is
            // where SCROLL's wall lives -- carries only next_page and sets it
            // to 0 when the feed is exhausted. Reading has_more would have
            // told SCROLL there was nothing more after a single extra batch.
            $_wall_next = (int)($_strict_view['response']['next_page'] ?? 0);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode([
                'html' => $_wall_tiles,
                'next' => $_wall_next,
                'has_more' => $_wall_next > 0 && $_wall_tiles !== '',
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        // ── Feed Rollback random older-photo candidates (SS-1846) ─────────
        if (($_GET['format'] ?? '') === 'json' && ($_GET['pg'] ?? '') === 'rollback') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            if (($settings['rollback_enabled'] ?? '0') !== '1') {
                echo json_encode(['enabled' => false, 'items' => []]);
                exit;
            }
            $_rb_cutoff = isset($_GET['cutoff']) && is_numeric($_GET['cutoff'])
                ? max(1, min(120, (int)$_GET['cutoff']))
                : max(1, min(120, (int)($settings['rollback_cutoff_months'] ?? 2)));
            $_rb_excl = array_filter(explode(',', (string)($_GET['exclude'] ?? '')));
            $_rb_repo = new SnapPublicRepository($pdo);
            $_rb_rows = $_rb_repo->rollbackCandidates($_rb_cutoff, $_rb_excl, 12);
            $_rb_items = [];
            foreach ($_rb_rows as $_rb_r) {
                $_rb_thumb_rel = (string)($_rb_r['img_thumb_aspect'] ?: $_rb_r['img_thumb_square'] ?: $_rb_r['img_file']);
                if ($_rb_thumb_rel === '') continue;
                $_rb_slug = (string)($_rb_r['img_slug'] ?: $_rb_r['post_slug']);
                $_rb_title = (string)($_rb_r['img_title'] ?: $_rb_r['title']);
                $_rb_items[] = [
                    'slug'        => $_rb_slug,
                    'url'         => snap_route_url('photo', ['slug' => $_rb_slug]),
                    'thumb'       => BASE_URL . ltrim($_rb_thumb_rel, '/'),
                    'title'       => $_rb_title,
                    'alt'         => (string)($_rb_r['img_alt'] ?: $_rb_title),
                    'is_carousel' => ((int)($_rb_r['image_count'] ?? 1)) > 1,
                    'image_count' => (int)($_rb_r['image_count'] ?? 1),
                ];
            }
            echo json_encode([
                'enabled' => true,
                'items'   => $_rb_items,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        // COUNT THE VISIT. Every snapsmack_log_hit() call in this file sits
        // BELOW the strict branch, and the strict branch exits -- so from the
        // day a site was converted it recorded no views at all. Its traffic
        // did not fall off; it was never written down. The strict kinds are
        // mapped onto the six page types the rest of the CMS already uses, so
        // old and new rows are comparable.
        $_hit_types = [
            'landing' => 'landing', 'photo' => 'image', 'post' => 'image',
            'page' => 'page', 'collection' => 'page', 'blogroll' => 'page',
            'hashtag' => 'hashtag', 'search' => 'search',
            'archive' => 'archive', 'albums' => 'archive', 'collections' => 'archive',
        ];
        $_hit_kind = (string)($_public['kind'] ?? '');
        if (isset($_hit_types[$_hit_kind]) && (int)($_public['status'] ?? 200) === 200) {
            $_hit_item = is_array($_public['item'] ?? null) ? $_public['item'] : [];
            snapsmack_log_hit($pdo, $settings, [
                'page_type'   => $_hit_types[$_hit_kind],
                'page_slug'   => $_hit_item['img_slug'] ?? $_hit_item['slug'] ?? ($requested_slug ?? null),
                'image_id'    => $_hit_item['id'] ?? null,
                'search_term' => $_hit_kind === 'search' ? (($_GET['q'] ?? '') ?: null) : null,
            ]);
            snapsmack_maybe_rollup($pdo);
        }
        unset($_hit_types, $_hit_kind, $_hit_item);

        $_template_map = is_array($_active_manifest['templates'] ?? null) ? $_active_manifest['templates'] : [];
        $_strict_template = (string)($_template_map[$_public['kind'] ?? ''] ?? $_template_map['default'] ?? '');
        if ($_strict_template !== '' && snapsmack_render_strict_skin_template(__DIR__ . '/skins/' . $active_skin, $_strict_template, $_strict_view)) exit;
        http_response_code(500);
        echo '<!doctype html><meta charset="utf-8"><title>SNAPSMACK</title><p>Presentation unavailable.</p>';
        exit;
    }

    $homepage_mode    = $settings['homepage_mode'] ?? 'latest_post';
    $homepage_page_id = (int)($settings['homepage_page_id'] ?? 0);

    // Mobile (Photogram) always opens to the post scroll. The landing-page
    // homepage modes — static_page / archive / skin_landing — are desktop-only;
    // an Instagram-style mobile feed never shows a static front page. Force
    // latest_post whenever the mobile skin is active so the scroll is never
    // intercepted by a configured landing page.
    if ($active_skin === $_snapsmack_mobile_skin && (snapsmack_is_mobile() || !empty($_snapsmack_pwa_shell))) {
        $homepage_mode = 'latest_post';
    }
    $blog_slug        = trim($settings['blog_slug'] ?? 'blog', '/');

    $force_blog = !empty($_SERVER['SNAPSMACK_FORCE_BLOG']);

    // Landing-only mode: bare homepage with no skin chrome.
    // Works for both skin_landing (hides nav via CSS) and static_page (full bare render).
    $landing_only_active = ($settings['landing_only'] ?? '0') === '1'
        && in_array($homepage_mode, ['skin_landing', 'static_page'])
        && empty($requested_slug)
        && !$force_blog;

    // If the requested slug matches the blog slug and homepage isn't latest_post,
    // force-show the image feed (the blog) instead of looking for an image with that slug.
    if ($requested_slug === $blog_slug && $homepage_mode !== 'latest_post') {
        $requested_slug = null;
        $force_blog = true;
    }

    // Archive as landing page — redirect root to /archive.
    // The archive_layout setting controls opening view; archive.php reads it directly.
    if (!$force_blog && !$requested_slug && $homepage_mode === 'archive') {
        $site_url_raw = $settings['site_url'] ?? '';
        if (!empty($site_url_raw) && preg_match('#^https?://#i', $site_url_raw)) {
            // Trusted base URL from settings.
            $archive_url = rtrim($site_url_raw, '/') . '/archive';
        } else {
            // site_url not configured — use a path-relative redirect so we can't be
            // redirected to an attacker-controlled host via a spoofed Host header.
            $archive_url = '/archive';
        }
        header('Location: ' . $archive_url, true, 302);
        exit;
    }

    if (!$force_blog && !$requested_slug && $homepage_mode === 'static_page' && $homepage_page_id > 0) {
        // Load the static page from snap_pages
        $hp_stmt = $pdo->prepare("SELECT * FROM snap_pages WHERE id = ? AND is_active = 1 LIMIT 1");
        $hp_stmt->execute([$homepage_page_id]);
        $page_data = $hp_stmt->fetch(PDO::FETCH_ASSOC);

        if ($page_data) {
            $page_title = htmlspecialchars($page_data['title']);
            $skin_path  = 'skins/' . $active_skin;

            // --- LANDING-ONLY / COMING SOON MODE ---
            // Skin CSS fully loaded (ledger paper, fonts, colours), but no header or footer.
            // Page title is centred. Nothing else changes.
            if ($landing_only_active) {
                snapsmack_log_hit($pdo, $settings, ['page_type' => 'landing', 'page_slug' => $page_data['slug'] ?? null]);
                if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
                    include __DIR__ . '/' . $skin_path . '/skin-meta.php';
                }
                ?>
                <body class="static-transmission homepage-static landing-only">
                    <div id="page-wrapper">
                        <div id="scroll-stage">
                            <div class="static-content">
                                <h1 class="static-page-title"><?php echo $page_title; ?></h1>
                                <?php if (!empty($page_data['image_asset'])):
                                    $hero_size   = in_array($page_data['image_size']  ?? '', ['medium','small']) ? $page_data['image_size']  : 'full';
                                    $hero_align  = in_array($page_data['image_align'] ?? '', ['left','right'])   ? $page_data['image_align'] : 'center';
                                    $hero_shadow = !empty($page_data['image_shadow']) ? ' page-hero--shadow' : '';
                                ?>
                                    <div id="photobox" class="page-hero page-hero--<?php echo $hero_size; ?> page-hero--<?php echo $hero_align; ?><?php echo $hero_shadow; ?>">
                                        <div class="main-photo">
                                            <img src="<?php echo BASE_URL . ltrim($page_data['image_asset'], '/'); ?>"
                                                 class="post-image"
                                                 alt="<?php echo $page_title; ?>">
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <div class="description">
                                    <?php
                                    if (!empty($page_data['content'])) {
                                        echo $snapsmack->parseContent($page_data['content']);
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                        <?php include __DIR__ . '/core/footer.php'; ?>
                    </div>
                </body>
                </html>
                <?php
                exit;
            }

            // --- NORMAL STATIC PAGE RENDER (with skin chrome) ---
            snapsmack_log_hit($pdo, $settings, ['page_type' => 'page', 'page_slug' => $page_data['slug'] ?? null]);
            if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
                include __DIR__ . '/' . $skin_path . '/skin-meta.php';
            }
            ?>
            <body class="static-transmission homepage-static">
                <div id="page-wrapper">
                    <div id="scroll-stage">
                        <?php
                        $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
                        if (file_exists($header_file)) {
                            include $header_file;
                        } else {
                            include __DIR__ . '/core/header.php';
                        }
                        ?>

                        <div class="static-content">
                            <h1 class="static-page-title"><?php echo $page_title; ?></h1>
                            <?php if (!empty($page_data['image_asset'])):
                                $hero_size   = in_array($page_data['image_size']  ?? '', ['medium','small']) ? $page_data['image_size']  : 'full';
                                $hero_align  = in_array($page_data['image_align'] ?? '', ['left','right'])   ? $page_data['image_align'] : 'center';
                                $hero_shadow = !empty($page_data['image_shadow']) ? ' page-hero--shadow' : '';
                            ?>
                                <div id="photobox" class="page-hero page-hero--<?php echo $hero_size; ?> page-hero--<?php echo $hero_align; ?><?php echo $hero_shadow; ?>">
                                    <div class="main-photo">
                                        <img src="<?php echo BASE_URL . ltrim($page_data['image_asset'], '/'); ?>"
                                             class="post-image"
                                             alt="<?php echo $page_title; ?>">
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div class="description">
                                <?php
                                if (!empty($page_data['content'])) {
                                    echo $snapsmack->parseContent($page_data['content']);
                                } else {
                                    echo "<p class='dim'>No content signal found for this sector.</p>";
                                }
                                ?>
                            </div>
                        </div>

                        <?php
                        $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
                        if (file_exists($footer_file)) {
                            include $footer_file;
                        }
                        ?>
                    </div>
                </div>
                <?php
                // Load global JS engines (social dock, sticky header, etc.) unless using Photogram
                if (!in_array($active_skin, ['photogram', 'telegram'], true)) {
                    include __DIR__ . '/core/footer-scripts.php';
                }
                ?>
            </body>
            </html>
            <?php
            exit; // Static homepage rendered — stop here
        }
        // If page not found, fall through to normal latest-post behaviour
    }

    // --- HASHTAG ARCHIVE ---
    // ?tag=slug routes to the skin's hashtag.php if it exists
    $requested_tag = trim($_GET['tag'] ?? '');
    if ($requested_tag !== '' && preg_match('/^(?:[a-zA-Z][a-zA-Z0-9_]{0,49}|[0-9][0-9a-fA-F]{5})$/', $requested_tag)) {
        $hashtag_template = __DIR__ . '/skins/' . $active_skin . '/hashtag.php';
        if (file_exists($hashtag_template)) {
            $requested_tag = strtolower($requested_tag); // normalise
            snapsmack_log_hit($pdo, $settings, ['page_type' => 'hashtag', 'page_slug' => $requested_tag]);
            include __DIR__ . '/skins/' . $active_skin . '/skin-meta.php';
            ?><body class="is-hashtag-page"><div id="page-wrapper"><?php
            include $hashtag_template;
            ?></div><?php
            // Load global JS engines (social dock, sticky header, etc.) unless using Photogram
            if (!in_array($active_skin, ['photogram', 'telegram'], true)) {
                include __DIR__ . '/core/footer-scripts.php';
            }
            ?></body></html><?php
            exit;
        }
    }

    // --- SEARCH ---
    // THE DISPATCH THAT USED TO BE HERE IS GONE. SS-1409. It included
    // skins/<skin>/search.php when ?q= arrived, and NO SKIN HAS HAD A
    // search.php SINCE THE STRICT CONVERSION -- all 30 were checked -- so the
    // whole block was unreachable on every site in the fleet. It still read
    // as the search implementation, which is part of why the real fault (a
    // skin with no branch for kind='search') went unlooked-for.
    //
    // Search now runs entirely through the strict path: core/public-runtime.php
    // turns ?q= into route 'search', core/public-controller.php answers it,
    // and the skin prints the shared search-results component.
    //
    // THE ONE LIVE THING IN IT WAS THE "#tag JUMPS TO THE TAG ARCHIVE"
    // SHORTCUT, which had therefore not worked on any site either. It was
    // moved into core/public-runtime.php, on the path that does run, with the
    // same pattern guard. It is not lost with this block.
    // --- REQUEST ROUTING (LATEST POST MODE) ---
    // --- IMAGE LOOKUP ---
    // img_date <= NOW() = the scheduling gate: a photo scheduled for the future is
    // 'published' but must not be publicly served (by slug OR as "latest") until its
    // time. Matches the outbox / nav / pixelfed guards. (SECAUDIT 049 sibling)
    if ($requested_slug) {
        $stmt = $pdo->prepare("SELECT * FROM snap_images WHERE img_slug = ? AND img_status = 'published' AND img_date <= NOW() LIMIT 1");
        $stmt->execute([$requested_slug]);
    } else {
        $stmt = $pdo->query("SELECT * FROM snap_images WHERE img_status = 'published' AND img_date <= NOW() ORDER BY sort_order ASC, id DESC LIMIT 1");
    }
    $img = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($img || $force_blog) {
        snapsmack_public_redirect_resolved_slash($slash_location);
    }

    // --- STATIC PAGE FALLBACK ---
    // A bare slug arrives here via .htaccess (index.php?name=slug). If it is not
    // a published image it may be a static page (snap_pages) reached by its
    // pretty URL, e.g. /flkr-fckr. Resolve and render it the SAME way page.php
    // does so clean-URL pages work. (Keep this in sync with page.php lines ~93-160.)
    if ($requested_slug && !$img) {
        $pg_stmt = $pdo->prepare("SELECT * FROM snap_pages WHERE slug = ? AND is_active = 1 LIMIT 1");
        $pg_stmt->execute([$requested_slug]);
        $page_data = $pg_stmt->fetch(PDO::FETCH_ASSOC);

        if ($page_data) {
            snapsmack_public_redirect_resolved_slash($slash_location);
            $page_title = htmlspecialchars($page_data['title']);
            $skin_path  = 'skins/' . $active_skin;

            snapsmack_log_hit($pdo, $settings, ['page_type' => 'page', 'page_slug' => $requested_slug]);

            // Skin may fully override the static-page layout (e.g. Photogram).
            $skin_page_tpl = __DIR__ . '/' . $skin_path . '/skin-page.php';
            if (file_exists($skin_page_tpl)) {
                include $skin_page_tpl;
                exit;
            }

            if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
                include __DIR__ . '/' . $skin_path . '/skin-meta.php';
            }
            ?>
<body class="static-transmission">
    <div id="page-wrapper">
        <div id="scroll-stage">
            <?php
            $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
            if (file_exists($header_file)) {
                include $header_file;
            } else {
                include __DIR__ . '/core/header.php';
            }
            ?>
            <div class="static-content">
                <h1 class="static-page-title"><?php echo $page_title; ?></h1>
                <?php if (!empty($page_data['image_asset'])):
                    $hero_size   = in_array($page_data['image_size']  ?? '', ['medium','small']) ? $page_data['image_size']  : 'full';
                    $hero_align  = in_array($page_data['image_align'] ?? '', ['left','right'])   ? $page_data['image_align'] : 'center';
                    $hero_shadow = !empty($page_data['image_shadow']) ? ' page-hero--shadow' : '';
                ?>
                    <div id="photobox" class="page-hero page-hero--<?php echo $hero_size; ?> page-hero--<?php echo $hero_align; ?><?php echo $hero_shadow; ?>">
                        <div class="main-photo">
                            <img src="<?php echo BASE_URL . ltrim($page_data['image_asset'], '/'); ?>"
                                 class="post-image"
                                 alt="<?php echo $page_title; ?>">
                        </div>
                    </div>
                <?php endif; ?>
                <div class="description">
                    <?php
                    if (!empty($page_data['content'])) {
                        echo $snapsmack->parseContent($page_data['content']);
                    } else {
                        echo "<p class='dim'>No content signal found for this sector.</p>";
                    }
                    ?>
                </div>
            </div>
            <?php
            $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
            if (file_exists($footer_file)) {
                include $footer_file;
            }
            ?>
        </div>
    </div>
    <?php include __DIR__ . '/core/footer-scripts.php'; ?>
</body>
</html>
            <?php
            exit;
        }

        // SOFT-404. The visitor asked for a SPECIFIC path ($requested_slug) and
        // it matched neither a published photograph (above) nor an active page
        // (just now). On a cms_controller=smacktalk skin the post and page
        // lookups already failed in snapsmack_smacktalk_request(), which returns
        // handled=false so this legacy path can also try the photograph and page
        // tables; with those exhausted the honest answer is 404, not the 200
        // homepage/feed that renders below. Measured: unknown URLs returned 200
        // on TILEZ and ALFRED (both cms_controller=smacktalk) while GLIDE (public
        // controller) already 404'd -- this closes that gap for every skin that
        // reaches the legacy fall-through. The homepage itself ($requested_slug
        // empty) never enters this block, and any photograph or page that
        // resolved has already exited above, so no URL that resolves on a live
        // site changes. A 404 is not a page view, so it is not logged as a hit.
        http_response_code(404);
        $skin_path = 'skins/' . $active_skin;
        if (file_exists(__DIR__ . '/' . $skin_path . '/skin-meta.php')) {
            include __DIR__ . '/' . $skin_path . '/skin-meta.php';
        }
        ?>
<body class="static-transmission not-found">
    <div id="page-wrapper">
        <div id="scroll-stage">
            <?php
            $header_file = __DIR__ . '/' . $skin_path . '/skin-header.php';
            if (file_exists($header_file)) {
                include $header_file;
            } else {
                include __DIR__ . '/core/header.php';
            }
            ?>
            <div class="static-content">
                <h1 class="static-page-title">404 — Not Found</h1>
                <div class="description">
                    <p class="dim">No signal at this address.</p>
                </div>
            </div>
            <?php
            $footer_file = __DIR__ . '/' . $skin_path . '/skin-footer.php';
            if (file_exists($footer_file)) {
                include $footer_file;
            }
            ?>
        </div>
    </div>
    <?php include __DIR__ . '/core/footer-scripts.php'; ?>
</body>
</html>
        <?php
        exit;
    }

    // --- NAVIGATION LINKS ---
    // Walks the canonical site order (sort_order grouping, then posted order
    // = id DESC). img_date is display-only and never drives navigation; the
    // img_date <= now check is the scheduling gate, not a sort.
    // Timezone is configured globally in core/db.php.
    $now_local = date('Y-m-d H:i:s');
    $where_live = "WHERE img_status = 'published' AND img_date <= '$now_local'";

    // One ordered id => slug map, newest-position first (canonical order).
    $nav_map = $pdo->query("SELECT id, img_slug FROM snap_images $where_live ORDER BY sort_order ASC, id DESC")
                   ->fetchAll(PDO::FETCH_KEY_PAIR);
    $nav_ids = array_keys($nav_map);
    $nav_n   = count($nav_ids);

    if ($nav_n) {
        $last_slug  = BASE_URL . $nav_map[$nav_ids[0]];            // top of the feed
        $first_slug = BASE_URL . $nav_map[$nav_ids[$nav_n - 1]];   // bottom of the feed
    }

    if ($img) {
        $pos = array_search((int)$img['id'], $nav_ids, true);
        if ($pos !== false) {
            // Previous = one step down the feed (older position).
            if ($pos + 1 < $nav_n) $prev_slug = BASE_URL . $nav_map[$nav_ids[$pos + 1]];
            // Next = one step up the feed (newer position).
            if ($pos > 0)          $next_slug = BASE_URL . $nav_map[$nav_ids[$pos - 1]];
        }

        // Count the comments actually shown on the page: community comments
        // (snap_community_comments, status 'visible') — the exact set
        // core/community-component.php renders. The old query counted snap_comments
        // (img_id/is_approved), a separate legacy table that is empty on post-model
        // sites, so the nav read 0 while the comments were visible below. Keyed to
        // match the site's comments_post_keyed switch (post id vs image id), exactly
        // like the display, so the count can't disagree with the list.
        $_cc_key = (($settings['comments_post_keyed'] ?? '0') === '1') && !empty($img['post_id'])
                 ? (int)$img['post_id'] : (int)$img['id'];
        $c_stmt = $pdo->prepare("SELECT COUNT(*) FROM snap_community_comments WHERE post_id = ? AND status = 'visible'");
        $c_stmt->execute([$_cc_key]);
        $comment_count = $c_stmt->fetchColumn();
    }
} catch (Exception $e) {
    // Log the real detail server-side; never show it to the visitor. (SECAUDIT 049)
    error_log('GATEWAY_HALT: ' . $e->getMessage());
    http_response_code(500);
    die('Sorry — something went wrong loading this page. Please try again shortly.');
}

$skin_path = 'skins/' . $active_skin;
$page_title = $img['img_title'] ?? 'Home';

$landing_basename = 'landing.php';

// ── Early exit for JSON AJAX requests ────────────────────────────────────────
// Must happen BEFORE skin-meta.php outputs any HTML, otherwise
// feed.php cannot set Content-Type: application/json headers.
if (($_GET['format'] ?? '') === 'json' && ($_GET['pg'] ?? '') !== '') {
    $skin_path = 'skins/' . $active_skin;
    $landing_file = __DIR__ . '/' . $skin_path . '/landing.php';
    if (file_exists($landing_file)) {
        include $landing_file;
        exit;
    }
}

// --- STATS LOGGING ---
if ($img) {
    if (!$requested_slug && !$force_blog && file_exists(__DIR__ . '/' . $skin_path . '/landing.php')) {
        snapsmack_log_hit($pdo, $settings, ['page_type' => 'landing', 'page_slug' => $img['img_slug'] ?? null, 'image_id' => $img['id'] ?? null]);
    } else {
        snapsmack_log_hit($pdo, $settings, ['page_type' => 'image', 'page_slug' => $img['img_slug'] ?? null, 'image_id' => $img['id'] ?? null]);
    }
}
snapsmack_maybe_rollup($pdo);

// ── Modal fragment request — skip page shell, return only layout fragment ──
// tg-modal.js fetches ?modal=1 to get a bare .tg-post-ig fragment for the
// overlay. Skip skin-meta.php, <body>, and page-wrapper entirely.
if (!empty($_GET['modal']) && $requested_slug && $img
    && file_exists(__DIR__ . '/' . $skin_path . '/layout.php')) {
    include __DIR__ . '/' . $skin_path . '/layout.php';
    exit;
}

include __DIR__ . '/' . $skin_path . '/skin-meta.php';
?>
<body class="is-photo-page<?php echo ($requested_slug && $img) ? ' h-entry' : ''; ?><?php echo $landing_only_active ? ' landing-only' : ''; ?>">
<?php
if ($requested_slug && $img) {
    require_once __DIR__ . '/core/indieweb.php';
    snapsmack_indieweb_photo_properties($img, $settings);
}
?>
<div id="page-wrapper">
    <?php
    if ($img && file_exists(__DIR__ . '/' . $skin_path . '/layout.php')) {
        // Skin landing page: if no explicit slug was requested, the blog isn't being
        // forced, and the skin provides a landing.php, show that instead of the single image.
        if (!$requested_slug && !$force_blog && file_exists(__DIR__ . '/' . $skin_path . '/landing.php')) {
            include __DIR__ . '/' . $skin_path . '/' . $landing_basename;
        } else {
            include __DIR__ . '/' . $skin_path . '/layout.php';
        }
    } elseif (!$requested_slug && !$force_blog && file_exists(__DIR__ . '/' . $skin_path . '/landing.php')) {
        // No current image — e.g. a freshly set-up site with no posts yet — but the
        // active skin has a landing page (which renders its own, possibly empty, grid).
        // Render it so an empty site shows its skin instead of a misleading 404.
        include __DIR__ . '/' . $skin_path . '/' . $landing_basename;
    } elseif (is_dir(__DIR__ . '/' . $skin_path)) {
        // Skin is installed and present, but there's nothing to render and it has no
        // landing page. A real empty state — not a missing-skin error.
        echo "<div class='not-found-msg'><h1>Nothing here yet</h1>This site doesn't have any posts to show.</div>";
    } else {
        // The active skin's directory is genuinely absent — the real error.
        echo "<div class='not-found-msg'><h1>404</h1>Transmission Lost.<br><small>Looking for: $skin_path</small></div>";
    }
    ?>
</div>

<div id="snap-nav-data"
     data-prev="<?php echo htmlspecialchars((string)$prev_slug); ?>"
     data-next="<?php echo htmlspecialchars((string)$next_slug); ?>"
     data-first="<?php echo htmlspecialchars((string)$first_slug); ?>"
     data-last="<?php echo htmlspecialchars((string)$last_slug); ?>"
     hidden></div>
<?php
// Load global JS engines (social dock, sticky header, etc.) unless using Photogram,
// which has its own mobile-optimized UI and doesn't need these overlays.
if (!in_array($active_skin, ['photogram', 'telegram'], true)) {
    include __DIR__ . '/core/footer-scripts.php';
}
?>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
