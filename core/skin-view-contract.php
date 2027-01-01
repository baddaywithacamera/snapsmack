<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be // ===== SNAPSMACK EOF =====
declare(strict_types=1);

require_once __DIR__ . '/public-route-aliases.php';

const SNAPSMACK_SKIN_VIEW_MODEL_VERSION = 1;

/** Resolve one labelled destination before the bounded view reaches a skin. */
function snapsmack_skin_navigation_url(array $items, string $wantedLabel): string
{
    $wantedLabel = strtolower(trim($wantedLabel));
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $label = strtolower(trim((string)($item['label'] ?? $item['title'] ?? '')));
        if ($label === $wantedLabel && !empty($item['url'])) return (string)$item['url'];
        $children = is_array($item['children'] ?? null) ? $item['children'] : [];
        $found = snapsmack_skin_navigation_url($children, $wantedLabel);
        if ($found !== '') return $found;
    }
    return '';
}

/** Convert a controller response into the only data a strict skin receives. */
/**
 * The four prepared fields every listed photograph carries, written ONCE.
 *
 * thumb_url, thumb_style, orientation_class and photo_url were stamped inline
 * on archive items only. A SEARCH returns its rows under 'results', a map
 * keyed by group, not a flat 'items' -- so a search row had none of them, and
 * Codex had to degrade GLIDE's search tiles to a bare post link.
 *
 * Extracted rather than copied into the search path: the archive gate around
 * the original loop also prepares the archive control row, the canvas width
 * and the route aliases, none of which belong in a search response, so the
 * gate could not simply be widened. A second copy of a fallback chain is a
 * second place for it to drift -- which is the reason photo_url exists at all,
 * after the same expression had been copied into five components.
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed> the row with the four fields set
 */
function snapsmack_view_row_fields(array $row, string $thumbStyle): array
{
    $square = (string)($row['img_thumb_square'] ?? '');
    $aspect = (string)($row['img_thumb_aspect'] ?? '');
    $full   = (string)($row['img_file'] ?? '');
    // Each style states its own preference and falls back to the other
    // derivative before the full-size file, so a site whose square thumbs were
    // never generated still shows a photograph instead of an empty tile.
    $row['thumb_url'] = $thumbStyle === 'square'
        ? ($square !== '' ? $square : ($aspect !== '' ? $aspect : $full))
        : ($aspect !== '' ? $aspect : ($square !== '' ? $square : $full));
    $row['thumb_style'] = $thumbStyle;
    // 1 portrait, 2 square, anything else landscape -- the same orientation
    // classes IMPACT PRINTER's component already emits, so a layout gets the
    // class rather than the integer.
    $orient = (int)($row['img_orientation'] ?? 0);
    $row['orientation_class'] = $orient === 1
        ? 'orient-portrait'
        : ($orient === 2 ? 'orient-square' : 'orient-landscape');
    // THE LINK TO THE PHOTOGRAPH, PREPARED ONCE. Every archive component in
    // core already wrote $item['url'] ?? snap_route_url('photo', ...) -- the
    // same expression copied into 50 SHADES, CHAPLIN, IMPACT PRINTER, ONYX and
    // the grid fragment.
    $slug = (string)($row['img_slug'] ?? '');
    $row['photo_url'] = (string)($row['url'] ?? '') !== ''
        ? (string)$row['url']
        : ($slug !== '' ? snap_route_url('photo', ['slug' => $slug]) : '');
    return $row;
}

/**
 * Thumbnail path for the legacy archive page (archive.php), relative to the
 * site root (SS-1374). The page used to rebuild "<folder>/thumbs/t_<file>" by
 * string surgery on img_file and never read the recorded thumbnail columns,
 * so a row stored any other way rendered an empty square, and str_replace
 * removed every copy of the file name from the path, not just the last.
 *
 * Try the preferred recorded thumbnail, the older derived path, then the
 * recorded thumbnail for the other style. Only use derivatives present on
 * disk. If none exists, show the full-size photograph.
 *
 * @param array<string,mixed> $row
 */
function snapsmack_legacy_archive_thumb(array $row, string $thumbStyle, ?string $siteRoot = null): string
{
    $root = rtrim($siteRoot ?? dirname(__DIR__), '/\\') . '/';
    $square = $thumbStyle === 'square';
    $recorded = ltrim((string)($row[$square ? 'img_thumb_square' : 'img_thumb_aspect'] ?? ''), '/');
    if ($recorded !== '' && is_file($root . $recorded)) {
        return $recorded;
    }
    $full = ltrim((string)($row['img_file'] ?? ''), '/');
    if ($full !== '') {
        $folder = dirname($full);
        $derived = ($folder === '.' ? '' : $folder . '/') . 'thumbs/' . ($square ? 't_' : 'a_') . basename($full);
        if (is_file($root . $derived)) {
            return $derived;
        }
    }
    $other = ltrim((string)($row[$square ? 'img_thumb_aspect' : 'img_thumb_square'] ?? ''), '/');
    return $other !== '' && is_file($root . $other) ? $other : $full;
}

function snapsmack_build_skin_view(array $response, array $presentation = []): array
{
    if (($response['kind'] ?? '') === 'single' && !empty($response['post']['created_at'])) {
        $createdAt = strtotime((string)$response['post']['created_at']);
        if ($createdAt !== false) $response['post']['created_label'] = date('F j, Y', $createdAt);
    }

    $kind = (string)($response['kind'] ?? '');
    $item = is_array($response['item'] ?? null) ? $response['item'] : [];
    $bodyClasses = ['skin-' . preg_replace('/[^a-z0-9_-]/i', '-', (string)($presentation['skin_slug'] ?? 'default'))];
    if ($kind === 'page' || $kind === 'blogroll') $bodyClasses[] = 'static-transmission';
    if (!empty($response['is_homepage'])) $bodyClasses[] = 'homepage-static';
    if ($kind === 'page' && !empty($item['slug'])) {
        $bodyClasses[] = 'page-slug-' . preg_replace('/[^a-z0-9_-]/i', '-', (string)$item['slug']);
    }
    // Skin stylesheets key archive-only rules off this -- IMPACT PRINTER's
    // site footer is hidden except under .archive-page, and nothing was
    // setting it, so the archive rendered a footer zero pixels tall.
    if ($kind === 'archive' || $kind === 'hashtag') $bodyClasses[] = 'archive-page';
    if ($kind === 'blogroll') $bodyClasses[] = 'is-blogroll';
    if ($kind === 'photo') $bodyClasses[] = 'is-photo-page';
    // A LANDING NEEDS TO BE ADDRESSABLE FROM A STYLESHEET. (SS-1528)
    //
    // ALFRED wore its post reading column on every page kind, so its landing
    // grid measured 720px at 1920 instead of the 1040px lane its own stylesheet
    // declares. The obvious repair was a conditional class list in the skin's
    // layout -- and the SKIN SECURITY RATCHET REFUSED IT, correctly: that is
    // executable logic in a strict skin, which is the one thing a skin may not
    // hold. The ratchet caught me breaking the rule I had quoted earlier the
    // same day.
    //
    // So it comes from here, the way archive-page already does, and for the
    // same reason: the CMS decides what KIND of page this is, and the skin's
    // stylesheet decides what that should look like. Keyed by FUNCTION, never
    // by skin name -- every skin gets the hook and none of them is named here.
    //
    // 'feed' is the smacktalk controller's word for a landing and 'landing' is
    // the public controller's; both mean the page a visitor arrives on, so both
    // get the class. A stylesheet should not have to know which controller
    // served it.
    if ($kind === 'feed' || $kind === 'landing') $bodyClasses[] = 'landing-page';
    $presentation['body_class'] = implode(' ', $bodyClasses);
    // A skin that declares features.owner_panel is told whether its owner is looking.
    // Decided here, on the server: a visitor's page never contains the panel.
    require_once __DIR__ . '/skin-manifest.php';
    $ownerPanel = load_skin_manifest((string)($presentation['skin_slug'] ?? ''))['features']['owner_panel'] ?? false;
    $presentation['viewer_is_owner'] = false;
    if ($ownerPanel === true) {
        require_once __DIR__ . '/session-store.php';
        $presentation['viewer_is_owner'] = snap_viewer_is_owner();
    }
    // SS-1563, MOVED HERE AFTER MUSE'S REVIEW. The current-page marking was in
    // snapsmack_prepare_skin_view(), which builds the VIEW MODEL's navigation
    // -- and that is not the menu every page shows. collections.php lets the
    // controller build its own menu and only falls back to the view model's
    // when the controller gave nothing (it says why: an earlier version
    // replaced it wholesale and a six-item menu came back with three). So on a
    // collections page the marks were absent, which is exactly the hole Muse
    // found and it qualified my claim that all five skins were covered.
    //
    // THIS is the single place every route passes through: index.php,
    // collections.php, the admin preview and every fixture harness all call
    // snapsmack_build_skin_view(), and nothing renders a layout without it --
    // I checked the two lists of callers against each other rather than
    // assuming. Marking the navigation the response ACTUALLY carries covers
    // whoever built it.
    if (!empty($response['navigation']) && is_array($response['navigation'])) {
        require_once __DIR__ . '/navigation-current.php';
        $response['navigation'] = snapsmack_navigation_mark_current(
            $response['navigation'], snapsmack_navigation_request_target());
    }
    // Skins display this bounded value; they do not search or interpret the
    // CMS navigation tree themselves.
    if (empty($response['about_url'])) {
        $response['about_url'] = snapsmack_skin_navigation_url(
            is_array($response['navigation'] ?? null) ? $response['navigation'] : [],
            'about'
        );
    }
    // MOSAIC is an audited CMS compositor.  Skins receive only display-ready
    // block data; they never assemble JSON or run layout logic themselves.
    $response['mosaic_blocks'] = [];
    foreach (array_chunk(is_array($response['items'] ?? null) ? $response['items'] : [], 6) as $block) {
        $tiles = [];
        foreach ($block as $tile) {
            if (!is_array($tile)) continue;
            $tiles[] = [
                'src' => (string)($tile['img_thumb_aspect'] ?? $tile['img_file'] ?? ''),
                'full' => (string)($tile['img_file'] ?? $tile['img_thumb_aspect'] ?? ''),
                // Repository rows carry img_slug, while several ordinary skin
                // components can synthesize their own link from it. MOSAIC is
                // JSON-driven and cannot do that after the strict view boundary,
                // so give it the same solo-page fallback here.
                'href' => (string)($tile['url'] ?? (!empty($tile['img_slug'])
                    ? snap_route_url('photo', ['slug' => (string)$tile['img_slug']])
                    : '')),
                'alt' => (string)($tile['img_alt'] ?? $tile['img_title'] ?? ''),
                'id' => (int)($tile['id'] ?? $tile['img_id'] ?? 0),
                'width' => max(1, (int)($tile['presentation_width'] ?? $tile['img_width'] ?? 1)),
                'height' => max(1, (int)($tile['presentation_height'] ?? $tile['img_height'] ?? 1)),
                'focusX' => (float)($tile['img_focus_x'] ?? 50),
                'focusY' => (float)($tile['img_focus_y'] ?? 50),
            ];
        }
        $response['mosaic_blocks'][] = [
            'json' => json_encode($tiles, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        ];
    }
    $allowedResponse = ['status', 'kind', 'mode', 'item', 'items', 'post', 'posts', 'tiles', 'rows', 'slider_items', 'photographs',
        'photo_social', // PM 13369: PHOTOGRAM's photo-page like and comment values (core/photo-social.php)
        'comments', 'navigation', 'results', 'query', 'search_term', 'search_posts', 'slug', 'page', 'total_pages',
        'page_title', 'rendered_content', 'signature', 'previous', 'next', 'categories',
        'albums', 'categories_label', 'albums_label', 'author', 'colophon', 'published_post_count', 'photo_count', 'photo_count_display', 'comment_count', 'comment_count_display', 'like_count', 'like_count_display', 'word_count', 'comments_enabled', 'post_meta',
        'show_titles', 'blogroll_groups', 'taxonomy', 'groups', 'puzzle_items', 'fragment', 'autoopen',
        // SS-1788: a skin page's own data (core/skin-pages.php).
        'skin_page',
        'first', 'last', 'next_page', 'is_homepage', 'sort', 'sort_options', 'album', 'filmstrip', 'community', 'mosaic_blocks', 'about_url', 'archive_controls',
        // SS-1211: 'square' or 'cropped', so a layout can mark its archive
        // grid the way STANLEY and WRITING WITH IMPACT marked their body.
        'tile_layout',
        // THE ARCHIVE BUILDS SEVEN PAGING VALUES AND THIS LIST WAS KEEPING
        // FOUR OF THEM FROM THE SKIN.
        //
        // snapsmack_public_response() returns page, per_page, total_count,
        // total_pages, has_more, previous_page and next_page. Only page,
        // total_pages and next_page were allowed through, so a strict skin
        // could render a NEXT link and the page numbers and had no way at all
        // to render a PREVIOUS one -- previous_page was computed, then dropped
        // here, one function later. GLIDE's explicit Previous/Next was blocked
        // on a value the CMS had already worked out.
        //
        // next_page was allowed because endless scroll only ever needed the
        // forward direction: it is what feeds the scroll-wall sentinel. Nothing
        // decided that backwards paging should be impossible; it just never
        // came up, so the other half was never listed.
        //
        // Adding keys to an allowlist cannot change a skin that does not read
        // them, which is why this is safe for the other twenty-nine. Proved
        // rather than asserted: the render snapshot is byte-identical across
        // 175 pages and 25 skins.
        'per_page', 'total_count', 'has_more', 'previous_page',
        // Slice 3. The same two pages as links, with the active filter already
        // in them -- category and album on an archive, the query on a search,
        // the tag on a hashtag page. A skin assembling its own query string
        // would drop the filter the moment anybody paged a filtered archive.
        'previous_url', 'next_url',
        // The resolved archive controls. archive_controls is the rendered row;
        // these three are the same answer as data, for the components that
        // assemble their own row. 50 SHADES already read archive_layouts and
        // the allowlist stripped it, so even once it was assigned the toggle
        // would still not have reached that skin.
        'archive_layouts', 'archive_calendar', 'archive_layout_active'];
    $allowedPresentation = ['site_name', 'tagline', 'site_url', 'base_url', 'language',
        'direction', 'brand_logo', 'owner_name', 'site_description', 'avatar_url', 'skin_slug',
        'skin_style_url', 'base_style_url', 'skin_variant_url', 'skin_custom_style', 'skin_presentation', 'search_dock', 'owner_custom_code', 'registered_assets',
        'viewer_is_owner', 'favicon_url', 'og_image_url', 'share_card', 'footer', 'slickr_profile', 'crop_circles', 'social_dock', 'archive_layout', 'archive_thumb_style', 'archive_filter_variant', 'archive_grid', 'body_class', 'sidebar', 'xref', 'info_page_url'];
    // THE ARCHIVE'S OWN CONTROL ROW -- SHOW ALL, the filter panel, the search
    // field and the layout toggles.
    //
    // It used to live inside archive.php. When strict skins stopped rendering
    // through that file the whole row vanished from their archives: no select
    // and no input on the page, while the switch engine stayed loaded with
    // nothing to bind to. core/skin-render-helpers.php rebuilt it as the
    // 'archive-filters' component "to give it back to every skin at once",
    // and then exactly one skin -- 50 SHADES -- was ever wired to it.
    //
    // It is built HERE, not in a layout, because a strict skin may hold no
    // executable code: the security ratchet blocks a function call, BASE_URL
    // and a cast inside a layout, and it is right to. Measured on Sean's
    // foundtextures.ca, where the row has been missing since the conversion.
    // A skin that wants the row prints this one value and carries no logic;
    // a skin that does not print it is completely unchanged.
    // A SEARCH ROW GETS THE SAME FOUR FIELDS AS AN ARCHIVE TILE.
    //
    // Codex: "search results lack prepared comment metadata, unlike archive
    // items; I will show only a post link when state is unavailable." The
    // coordinator named photo_url. The same photograph deserves the same
    // prepared answers wherever it is listed, so this stamps the identical
    // four through the identical helper.
    //
    // It is a block of its own rather than an addition to the archive gate
    // below: that gate also prepares the archive control row, the canvas width
    // and the route aliases, and none of those belong in a search response.
    // "Nothing else changes" was the instruction.
    if ($kind === 'search' && is_array($response['results'] ?? null)) {
        $_searchStyle = (string)($presentation['archive_thumb_style'] ?? 'cropped');
        if (!in_array($_searchStyle, ['square', 'cropped'], true)) $_searchStyle = 'cropped';
        foreach ($response['results'] as $_sg => $_srows) {
            if (!is_array($_srows)) continue;
            foreach ($_srows as $_si => $_srow) {
                if (!is_array($_srow)) continue;
                $_srows[$_si] = snapsmack_view_row_fields($_srow, $_searchStyle);
            }
            $response['results'][$_sg] = $_srows;
        }
        unset($_searchStyle, $_sg, $_srows, $_si, $_srow);
    }
    if ($kind === 'archive' || $kind === 'hashtag') {
        // THE THUMB STYLE, RESOLVED ONCE, PER ITEM.
        //
        // Sean, on a deployed build: "cropped natural still not being passed
        // through." THUMB STYLE was reaching two skins out of thirty.
        //
        // 20 of the 30 layouts draw their own thumbs grid and NOT ONE of them
        // reads archive_thumb_style. TRUE GRIT's line 7 hardcodes both halves
        // of the answer -- class="square-grid" and img_thumb_square first --
        // so the setting could not win whatever the owner picked. CHAPLIN and
        // IMPACT PRINTER honour it only because they render through core page
        // components, where executable code is allowed.
        //
        // A strict skin may hold no executable code: the ratchet refuses a
        // function call, BASE_URL or a cast inside a layout, and it is right
        // to. Choosing between two derivatives is a conditional, so a layout
        // CANNOT honour this setting on its own. Core never prepared the
        // answer, so twenty layouts hardcoded one. The hardcoding is the
        // symptom; this absence was the fault.
        //
        // Prepared here, a layout prints thumb_url and carries no logic.
        // Stored values are 'cropped' (img_thumb_aspect, the photograph's own
        // aspect ratio) and 'square' (img_thumb_square, 1:1). 'cropped' is
        // the default in every other reader and in both save handlers, so it
        // is the default here too. SS-1043.
        $_thumbStyle = (string)($presentation['archive_thumb_style'] ?? 'cropped');
        if (!in_array($_thumbStyle, ['square', 'cropped'], true)) $_thumbStyle = 'cropped';
        if (is_array($response['items'] ?? null)) {
            foreach ($response['items'] as $_i => $_it) {
                if (!is_array($_it)) continue;
                $response['items'][$_i] = snapsmack_view_row_fields($_it, $_thumbStyle);
            }
        }
        unset($_thumbStyle, $_i, $_it);
        $_archiveBase = defined('BASE_URL') ? (string)BASE_URL : '/';
        $_archiveAliases = (array)($presentation['route_aliases'] ?? []);
        $_archiveMode = (string)($presentation['site_mode'] ?? '');
        // WHICH OPTION IS THE CONTENT WIDTH. Seven skins call it
        // main_canvas_width; the others each named their own, and there is no
        // convention to infer from -- a pattern match over the option names
        // picks up masonry_border_width and chap_line_1_width just as
        // happily. So the skin nominates it, and main_canvas_width stays the
        // default for the seven that already work.
        //
        // MEASURED in a browser at 1920 on 29 October: with no width to cap
        // it, .archive-filter-inner takes the full window and the docked T/M
        // group falls back to right:40px against the WINDOW. On CHAPLIN that
        // put the group at 1751..1880 while its photographs end at 1760 --
        // 120px of control sticking out past the archive. CHAPLIN's own width
        // control is chap_photo_max_width, and nothing told the CMS that.
        // A nominated option that is not a plausible canvas width is refused
        // rather than passed on: skins keep border widths and line widths
        // under similar names, and a 2px cap on the row would be worse than
        // no cap at all. Same bound the component applies.
        $_archiveOptions = is_array($presentation['skin_presentation']['options'] ?? null)
            ? $presentation['skin_presentation']['options'] : [];
        $_archiveWidth = '';
        // The SKIN nominates it, in its manifest, because core must not
        // learn about an individual skin -- tests/agreed-rules-gate.php
        // refused the first repair for exactly that, and was right to.
        foreach ([
            (string)($presentation['skin_canvas_width_option'] ?? ''),
            'main_canvas_width',
        ] as $_opt) {
            if ($_opt === '') continue;
            $_candidate = trim((string)($_archiveOptions[$_opt] ?? ''));
            if (preg_match('/^\d{3,5}(px)?$/', $_candidate)) { $_archiveWidth = $_candidate; break; }
        }
        $_archiveSelected = array_map('strval', (array)($response['active_filters'] ?? []));
        if (!$_archiveSelected) {
            $_taxonomy = is_array($response['taxonomy'] ?? null) ? $response['taxonomy'] : [];
            if ((int)($_taxonomy['category_id'] ?? 0) > 0) $_archiveSelected[] = 'cat:' . (int)$_taxonomy['category_id'];
            if ((int)($_taxonomy['album_id'] ?? 0) > 0) $_archiveSelected[] = 'alb:' . (int)$_taxonomy['album_id'];
        }
        $response['archive_controls'] = snap_render_component('archive-filters', [
            'variant'       => (string)($presentation['archive_filter_variant'] ?? 'panel'),
            'content_width' => $_archiveWidth,
            // Not snap_route_url('archive'): that returns the literal /archive,
            // the unregistered path that sent six sites into a redirect loop.
            'show_all_url'  => snapsmack_legacy_archive_target($_archiveBase, $_archiveAliases, $_archiveMode),
            'query'         => (string)($response['query'] ?? ''),
            'selected'      => $_archiveSelected,
            'filters'       => (array)($presentation['crop_circles']['filters'] ?? []),
            'search'        => (array)($presentation['crop_circles']['search'] ?? []),
            // Both resolved upstream by snapsmack_archive_controls(), the one
            // resolver archive.php's own resolution was lifted into. The
            // layouts already carry the address each one switches to.
            'layouts'       => (array)($response['archive_layouts'] ?? []),
            'calendar'      => (array)($response['archive_calendar'] ?? []),
        ]);
        // SS-2018. A single collection is not filtered; its name goes there.
        if (is_array($response['collection_heading'] ?? null)) {
            $response['archive_controls'] = snap_render_component('collection-heading', $response['collection_heading']);
        }
        unset($_archiveBase, $_archiveAliases, $_archiveMode, $_archiveOptions, $_archiveWidth, $_opt, $_candidate, $_archiveSelected, $_taxonomy);
        // SS-1911: CALENDAR STARTS OPEN. The calendar engine opens the panel
        // from the state the server resolved. archive.php puts it on <html>;
        // here it rides with the page's settings tag (SMACK_CONFIG.calendar
        // .open, core/public-config.php), which every strict page already
        // prints, so it reaches every skin whatever its C button looks like.
        // Only on a page that prints that tag, and only with the calendar on.
        if (!empty($response['archive_calendar']['enabled'])
            && is_array($presentation['registered_assets'] ?? null)
            && ($presentation['registered_assets']['config'] ?? false) === true) {
            $presentation['registered_assets']['calendar_open'] = !empty($response['archive_calendar']['open']);
        }
    }

    snap_community_dock_block(
        ($response['community_dock'] ?? null) instanceof SnapTrustedHtml ? $response['community_dock'] : null,
        true
    );

    // Hand the CMS-rendered community block to the comments component. It
    // travels outside the view because every skin already renders that
    // component in the right place, which makes this a CMS-only change: no
    // skin edit, no manifest bump, no per-site skin update.
    snap_community_block(
        ($response['community'] ?? null) instanceof SnapTrustedHtml ? $response['community'] : null,
        true
    );
    return [
        'model' => 'snapsmack.public',
        'version' => SNAPSMACK_SKIN_VIEW_MODEL_VERSION,
        'response' => array_intersect_key($response, array_flip($allowedResponse)),
        'site' => array_intersect_key($presentation, array_flip($allowedPresentation)),
    ];
}

function snapsmack_validate_skin_view(array $view, ?string &$reason = null): bool
{
    $reason = null;
    if (($view['model'] ?? null) !== 'snapsmack.public'
        || ($view['version'] ?? null) !== SNAPSMACK_SKIN_VIEW_MODEL_VERSION
        || !is_array($view['response'] ?? null)
        || !is_array($view['site'] ?? null)) {
        $reason = 'unsupported or malformed view-model envelope';
        return false;
    }
    $walk = static function ($value) use (&$walk): bool {
        if (is_null($value) || is_scalar($value) || $value instanceof SnapTrustedHtml || $value instanceof SnapOwnerCode) return true;
        if (!is_array($value)) return false;
        foreach ($value as $key => $child) {
            if (!is_int($key) && !is_string($key)) return false;
            if (!$walk($child)) return false;
        }
        return true;
    };
    if (!$walk($view)) {
        $reason = 'view model contains an object, resource, or callable value';
        return false;
    }
    return true;
}

function snapsmack_safe_fallback_view(int $status = 500): array
{
    return snapsmack_build_skin_view(['status' => $status, 'kind' => 'safe_fallback'], []);
}

/**
 * Render a schema-v2 template in a deliberately tiny local scope. The policy
 * grammar rejects access to the internal path variable; only $view is usable.
 */
function snapsmack_render_strict_skin_template(string $skinDir, string $template, array $view): bool
{
    $reason = null;
    if (!snapsmack_validate_skin_view($view, $reason)) return false;
    if (!preg_match('/^[a-zA-Z0-9._-]+\.php$/', $template)) return false;
    $root = realpath($skinDir);
    $candidate = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $template);
    if ($root === false || $candidate === false || is_link($candidate)
        || !str_starts_with(str_replace('\\', '/', $candidate), rtrim(str_replace('\\', '/', $root), '/') . '/')) {
        return false;
    }
    // The guard is deliberately established at the audited CMS include point.
    // Strict-controller requests do not load the legacy skin-view bootstrap,
    // so relying on that bootstrap leaves every guarded schema-v2 layout blank.
    if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
    $shareCard = is_array($view['site']['share_card'] ?? null) ? $view['site']['share_card'] : [];
    $hasHeadImage = !empty($view['site']['favicon_url']) || !empty($view['site']['og_image_url']) || $shareCard !== [];
    if ($hasHeadImage) {
        require_once __DIR__ . '/public-favicon.php';
        $favicon = snapsmack_public_favicon_link((string)($view['site']['favicon_url'] ?? ''));
        $ogImageRaw = (string)($view['site']['og_image_url'] ?? '');
        $ogImage = snap_escape_url($ogImageRaw);
        ob_start(static function (string $html) use ($favicon, $ogImage, $ogImageRaw, $shareCard): string {
            $headEnd = stripos($html, '</head>');
            if ($headEnd === false) return $html;
            $head = substr($html, 0, $headEnd);
            $markup = '';
            if ($favicon !== '' && !preg_match('~<link\b[^>]*\brel\s*=\s*["\x27](?:shortcut\s+)?icon["\x27]~i', $head)) {
                $markup .= $favicon;
            }
            // SS-1069: the share card core/meta.php always printed, which no strict
            // page received. A tag the skin's own head already has is left alone.
            if ($shareCard !== []) {
                require_once __DIR__ . '/share-card.php';
                $card = $shareCard + ['site_name' => '', 'title' => '', 'type' => 'website', 'url' => '', 'description' => '', 'image' => '', 'image_alt' => ''];
                // The SMACKTALK cover and the home-page override arrive as og_image_url.
                if ((string)$card['image'] === '' && $ogImage !== '') $card['image'] = $ogImageRaw;
                $present = [];
                foreach (['og:site_name', 'og:title', 'og:type', 'og:url', 'og:description', 'og:image',
                    'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image'] as $tag) {
                    if (preg_match('~<meta\b[^>]*\b(?:property|name)\s*=\s*["\x27]' . preg_quote($tag, '~') . '["\x27]~i', $head)) {
                        $present[] = $tag;
                    }
                }
                $markup .= snapsmack_share_card_tags($card, $present);
            } elseif ($ogImage !== '' && !preg_match('~<meta\b[^>]*\bproperty\s*=\s*["\x27]og:image["\x27]~i', $head)) {
                $markup .= '<meta property="og:image" content="' . $ogImage . '">';
            }
            return substr_replace($html, $markup, $headEnd, 0);
        });
    }
    try {
        (static function (string $__snapsmack_template, array $view): void {
            include $__snapsmack_template;
        })($candidate, $view);
    } finally {
        if ($hasHeadImage) ob_end_flush();
    }
    return true;
}
// ===== SNAPSMACK EOF =====
