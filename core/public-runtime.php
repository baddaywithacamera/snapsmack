<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/public-controller.php';
require_once __DIR__ . '/parser.php';
require_once __DIR__ . '/archive-controls.php';
require_once __DIR__ . '/consent-runtime.php';
require_once __DIR__ . '/thomas-uid.php';
require_once __DIR__ . '/trusted-html.php';

/**
 * The handles every archive page loads whatever its skin declares (see the
 * archive branch below for why each is there). One list, so
 * tests/archive-presentation-contract-regression.php resolves the stylesheets
 * an archive really receives from the same place the runtime does: before,
 * it read only the manifest and reported page-archive.css missing on skins
 * that receive it here (Codex, room 13808, measured on GALLERIA).
 */
function snapsmack_archive_runtime_scripts(): array
{
    return ['smack-archive-toggle', 'smack-archive-cascade'];
}

/** Expand CMS-owned shortcodes before the presentation-only skin sees them. */
function snapsmack_public_parse_page_content(PDO $pdo, array $response): array
{
    $kind = $response['kind'] ?? '';
    if (!is_array($response['item'] ?? null)) return $response;
    $isLongform = $kind === 'post' && ($response['item']['post_type'] ?? '') === 'longform';
    if ($kind !== 'page' && !$isLongform) return $response;

    $source = (string)($response['item']['content'] ?? '');
    // Strict public skins do not include core/meta.php. These routes still use
    // the CMS-owned shortcode parser below, so carry the parser's existing
    // presentation assets through the registered-asset path. Without these,
    // [columns] emits the correct grid markup but browsers render it as plain
    // stacked divs (the failure seen on PIXHELLATED's Cameras page).
    $response['required_assets']['styles'] = array_values(array_unique(array_merge(
        (array)($response['required_assets']['styles'] ?? []),
        $kind === 'page' ? ['asset:public:page-static'] : [],
        ['asset:public:shortcodes', 'asset:public:columns']
    )));
    $response['required_assets']['scripts'] = array_values(array_unique(array_merge(
        (array)($response['required_assets']['scripts'] ?? []),
        ['smack-lightbox']
    )));
    if (stripos($source, '[board]') !== false || stripos($source, '[prompts]') !== false) {
        // A shortcode may require audited CMS assets, but its generated HTML
        // still passes through the normal sanitizer. Never allow page content
        // to smuggle arbitrary <link> elements into the document.
        $response['required_assets']['styles'] = array_values(array_unique(array_merge(
            $response['required_assets']['styles'], [
                'asset:public:photochallenge-board-layouts',
                'asset:public:photochallenge-board-embed',
            ]
        )));
    }
    $parser = new SnapSmack($pdo);
    $rendered = $parser->parseContent($source);
    $response['item']['content'] = $isLongform ? snap_wrap_bare_paragraphs($rendered) : $rendered;
    return $response;
}

/** Map an entry-point request into the central public controller's bounded vocabulary. */
function snapsmack_public_runtime_request(array $input): array
{
    if (trim((string)($input['query'] ?? '')) !== '') {
        // SS-1409. "#tag" GOES TO THE TAG ARCHIVE. index.php:891 carried this
        // shortcut, but only inside the old dispatch that includes
        // skins/<skin>/search.php -- and no skin has had a search.php since
        // the strict conversion, so that block cannot run on any site and the
        // shortcut has been gone fleet-wide. Restored here, where the strict
        // path actually passes, with the same pattern guard it had: anything
        // that is not a plain tag name stays an ordinary search.
        $_q = trim((string)$input['query']);
        if ($_q[0] === '#' && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,49}$/', substr($_q, 1))) {
            return ['route' => 'hashtag', 'slug' => strtolower(substr($_q, 1)),
                'page' => $input['page'] ?? 1];
        }
        return ['route' => 'search', 'query' => $input['query'], 'page' => $input['page'] ?? 1];
    }
    if (trim((string)($input['tag'] ?? '')) !== '') return ['route' => 'hashtag', 'slug' => $input['tag'], 'page' => $input['page'] ?? 1];
    $view = strtolower(trim((string)($input['view'] ?? '')));
    // 'blog' is here so that the image feed has an address of its own on a
    // site whose homepage is a static page. Without it, /blog fell through to
    // 'resolve', found no page or photograph with that slug, and returned 404,
    // while /blog.php rendered the static homepage -- the strict controller
    // never saw blog.php's $_SERVER['SNAPSMACK_FORCE_BLOG'] flag, which only
    // the legacy render path in index.php reads. Measured on foundtextures.ca:
    // / and /blog.php returned the same <h1> and the same body classes
    // (homepage-static page-slug-home), and /blog returned 404. Sean: "blog
    // link goes to landing page."
    $routes = ['archive', 'albums', 'collections', 'collection', 'photo', 'post', 'page', 'blogroll', 'blog'];
    // 'sort' belongs here with the rest. index.php has been passing it since
    // 0.7.903D and this function dropped it on the floor, so the collections
    // sort a visitor picked never reached the controller that honours it.
    if (in_array($view, $routes, true)) return ['route' => $view, 'slug' => $input['slug'] ?? '', 'id' => $input['id'] ?? 0,
        'page' => $input['page'] ?? 1, 'category_id' => $input['category_id'] ?? 0,
        'album_id' => $input['album_id'] ?? 0, 'filters' => $input['filters'] ?? [], 'sort' => $input['sort'] ?? '',
        'fragment' => $input['fragment'] ?? false];
    $slug = trim((string)($input['slug'] ?? ''));
    $aliases = is_array($input['route_aliases'] ?? null) ? $input['route_aliases'] : [];
    // A bare path that IS the name of a route is that route, alias or no alias.
    // The alias table is built from the site's menu, so a site with no archive
    // item had nothing mapping /archive to the archive -- which is why the
    // address fell back to a query string. The route names are a fixed, closed
    // list above; honouring them costs nothing and gives every site the plain
    // address.
    //
    // THE SENTENCE THAT USED TO END THIS COMMENT WAS FALSE. It claimed "a real
    // page whose slug collides keeps winning, because 'resolve' below still
    // runs for anything not in that list". It does not: this branch RETURNS
    // before the 'resolve' branch, so a page or photograph slugged with a
    // route name was already unreachable on every site -- silently, since
    // nothing 404s and the route simply answers instead. Corrected rather
    // than left, because the next reader would have trusted it.
    //
    // OWNER CONTENT WINS, which is Sean's standing instruction and the reason
    // this is a guard and not a new feature. $input['owner_slug_taken'] is
    // answered by snapsmack_public_runtime() below, which has the database.
    // Scoped to the archive deliberately: that is the view the ruling was
    // about, and widening it to albums, photo, post, page, blog, blogroll,
    // collection and collections would change eight more routes at a release
    // tip. The rest are logged, not quietly altered.
    if ($slug !== '' && in_array(strtolower($slug), $routes, true)
        && !(strtolower($slug) === 'archive' && !empty($input['owner_slug_taken']))) {
        return ['route' => strtolower($slug), 'page' => $input['page'] ?? 1,
            'category_id' => $input['category_id'] ?? 0, 'album_id' => $input['album_id'] ?? 0, 'filters' => $input['filters'] ?? [],
            'sort' => $input['sort'] ?? '', 'fragment' => $input['fragment'] ?? false];
    }
    if ($slug !== '' && isset($aliases[$slug]) && in_array($aliases[$slug], $routes, true)) {
        return ['route' => $aliases[$slug], 'page' => $input['page'] ?? 1,
            'category_id' => $input['category_id'] ?? 0, 'album_id' => $input['album_id'] ?? 0, 'filters' => $input['filters'] ?? [],
            'fragment' => $input['fragment'] ?? false];
    }
    if ($slug !== '') return ['route' => 'resolve', 'slug' => $slug, 'fragment' => $input['fragment'] ?? false];
    if ((int)($input['id'] ?? 0) > 0) return ['route' => 'photo', 'id' => $input['id'], 'fragment' => $input['fragment'] ?? false];
    return ['route' => 'landing', 'page' => $input['page'] ?? 1];
}

/**
 * The comment system, rendered on the CMS side of the strict boundary.
 *
 * core/community-component.php is the real thing: thread, form, guest fields,
 * avatars, likes, reactions, moderation state, fediverse replies. 24 skins
 * included it at v0.7.603D and none does today -- a strict template runs in a
 * closure holding only $view, so the include hits the component's own
 * `empty($img['id'])` guard and returns in silence. The include is still on
 * core/skin-security-policy.php's approved list, which is how we know it was
 * meant to stay.
 *
 * Measured 19 October 2026 across nine live sites, strict skins and legacy
 * alike: zero comment forms, and assets/css/ss-community.css loading on every
 * one of them. Complete code that nothing called.
 *
 * Rendered here because this is where the database handle and the settings
 * are, and handed to the comments component through snap_community_block().
 * The component file itself is untouched.
 */
function snapsmack_public_community_block(PDO $pdo, array $settings, array $item, array $skin_manifest, bool $longform_target = false): ?SnapTrustedHtml
{
    if (empty($item['id'])) return null;
    $html = (static function (PDO $pdo, array $settings, array $img, array $skin_manifest, bool $longform_target): string {
        ob_start();
        include __DIR__ . '/community-component.php';
        return (string)ob_get_clean();
    })($pdo, $settings, $item, $skin_manifest, $longform_target);
    return trim($html) === '' ? null : SnapTrustedHtml::__snapsmackCmsOnly($html);
}

/**
 * SLICE 3: THE PREVIOUS AND NEXT PAGE AS LINKS, WITH THE FILTER IN THEM.
 *
 * previous_page and next_page are numbers. Turning a number into a link means
 * knowing which route you are on and which filters are active, and a strict
 * skin that assembled its own query string would drop the filter the moment
 * anybody paged a filtered archive -- page 2 of "album: Doors" quietly becoming
 * page 2 of everything. Codex asked not to assemble query strings in a layout
 * and he is right: snap_route_url is allowlisted for skins, but the STATE to
 * put in it is the CMS's to know.
 *
 * THREE PAGED ROUTES, THREE DIFFERENT STATES, which is why this is one place
 * and not three skins:
 *   archive  -- category and album
 *   search   -- the query
 *   hashtag  -- the tag slug
 *
 * SEARCH HAS NO previous_page AND SAYS next_page = 0 rather than null when
 * there is no next. Both are left exactly as they are: a consumer testing
 * !empty() cannot tell 0 from null, but one testing === 0 would break, and
 * changing a shipped shape to tidy it is not worth that. The previous page for
 * search is derived from the page number instead, which is the same arithmetic
 * archive and hashtag already do for themselves.
 *
 * A FUNCTION RATHER THAN A BLOCK INSIDE THE RUNTIME, deliberately: inline, the
 * only way to test it would have been to read the source and believe it, and I
 * have spent today finding out what that is worth.
 */
function snapsmack_public_paging_urls(array $response, string $archiveLayout = ''): array
{
    // snap_route_url lives in skin-render-helpers.php. This file does not
    // require it and I will not depend on index.php having loaded it first: an
    // undefined function here is a fatal on every archive page on every site.
    if (!function_exists('snap_route_url')) {
        require_once __DIR__ . '/skin-render-helpers.php';
    }
    $kind = (string)($response['kind'] ?? '');
    if (!in_array($kind, ['archive', 'search', 'hashtag', 'landing'], true)) return $response;

    $pageNow = max(1, (int)($response['page'] ?? 1));
    $state = [];
    if ($kind === 'archive') {
        $cat   = (int)($response['taxonomy']['category_id'] ?? 0);
        $album = (int)($response['taxonomy']['album_id'] ?? 0);
        if ($cat > 0)   $state['category'] = $cat;
        if ($album > 0) $state['album'] = $album;
        $filters = $response['taxonomy']['filters'] ?? [];
        foreach (['cat', 'alb', 'col', 'usr'] as $type) {
            foreach ($filters[$type] ?? [] as $id) {
                $state['f'][] = $type . ':' . $id;
            }
        }
        if (in_array($archiveLayout, ['thumbs', 'masonry'], true)) {
            $state['layout'] = $archiveLayout;
        }
    } elseif ($kind === 'search') {
        // 'q' is what the router reads -- index.php:431 is
        // $_GET['q'] -> runtime 'query'. Emitting the internal name produced a
        // parameter nothing read, so page two lost the search term.
        $q = (string)($response['query'] ?? '');
        if ($q !== '') $state['q'] = $q;
    } elseif ($kind === 'hashtag') {
        $tag = (string)($response['slug'] ?? '');
        if ($tag !== '') $state['slug'] = $tag;
    }
    // LANDING carries no filter, so its state stays empty -- page N of the feed
    // and nothing else. It is here (SS-986D) so the smacktalk-feed and landing
    // skins that page their front feed get a prepared, filter-safe next_url the
    // same way the archive does, instead of a skin assembling ?p=N by hand (the
    // engine's p=N fallback uses a parameter name the landing router never read).
    // snap_route_url_raw has no 'landing' key; the landing route IS 'home' (the
    // empty path), so the page number rides on the home route.
    $routeName = $kind === 'landing' ? 'home' : $kind;

    // next_page is a page number on archive and hashtag and 0-or-a-number on
    // search, so read it as "a page after this one" and both shapes answer.
    $next = (int)($response['next_page'] ?? 0);
    $prev = (int)($response['previous_page'] ?? ($pageNow > 1 ? $pageNow - 1 : 0));

    // RAW, NOT ESCAPED, and that is the contract: a strict skin MUST wrap
    // every echo in an output helper -- core/skin-security-policy.php refuses
    // a layout that does not -- so a pre-escaped url arrives at the browser
    // double-escaped and the FILTER IS LOST on page two:
    //
    //   pre-escaped  /archive?category=street&amp;page=2
    //   skin escapes /archive?category=street&amp;amp;page=2
    //
    // These two values exist to be printed by a template, so they are built
    // with the raw helper and the template's own snap_escape_url() does the
    // single escape. snap_route_url_raw() still applies the same scheme
    // validation, so raw means un-escaped and never means unchecked.
    // RELATIVE as well as raw, per the coordinator's ruling: same-origin path
    // and query, no scheme, no host, no control characters. BASE_URL is
    // absolute on every install, so the raw builder alone would hand a skin
    // https://site.test/archive?... -- measured, not assumed.
    $response['next_url'] = $next > $pageNow
        ? snap_same_origin_path(snap_route_url_raw($routeName, $state + ['page' => $next])) : null;
    // Page 2's previous is page 1, and page 1 is the route with NO page
    // parameter: a ?page=1 in a link works and still looks like a mistake.
    $response['previous_url'] = $prev >= 1
        ? snap_same_origin_path(snap_route_url_raw($routeName, $prev > 1 ? $state + ['page' => $prev] : $state))
        : null;
    return $response;
}

/** Restore the existing floating like control on the CMS side of strict skins. */
function snapsmack_public_community_dock(PDO $pdo, array $settings, array $item): ?SnapTrustedHtml
{
    if (empty($item['id'])) return null;
    $html = (static function (PDO $pdo, array $settings, array $img): string {
        ob_start();
        include __DIR__ . '/community-dock.php';
        return (string)ob_get_clean();
    })($pdo, $settings, $item);
    return trim($html) === '' ? null : SnapTrustedHtml::__snapsmackCmsOnly($html);
}

/**
 * Does this request get the floating like dock?
 *
 * THE SKIN DECLARES IT; THE CONTROLLER KNOWS NO SKIN NAMES. Eleven slugs were
 * listed inline for this, four lines below the comment in index.php saying the
 * controller must not guess from a hand-maintained skin-name list -- and one of
 * the eleven named a skin that does not exist in this repository. The list also
 * derived a slug from the manifest DISPLAY NAME, so renaming a skin would have
 * removed its dock silently; 52-card-pickup is already named "52 PICKUP", which
 * derives 52-pickup.
 *
 * A skin now asks for the dock in its own manifest features, exactly as
 * has_landing is asked for. Declaring nothing means no dock, which is how
 * PHOTOGRAM keeps its inline like control instead.
 *
 * The dock belongs to ONE photograph, so it is offered only on the single-item
 * kinds. An archive or a landing feed has no single subject to like.
 */
function snapsmack_public_wants_community_dock(array $input, string $kind): bool
{
    if (!in_array($kind, ['photo', 'post', 'collection'], true)) return false;
    $manifest = is_array($input['skin_manifest'] ?? null) ? $input['skin_manifest'] : [];
    $features = is_array($manifest['features'] ?? null) ? $manifest['features'] : [];
    return !empty($features['has_community_dock']);
}

/**
 * SS-1059: a response that carries a prepared download link also requests the
 * button's stylesheet (asset:public:public-download-overlay), which until now
 * only the legacy footer linked. A response without a link is returned as is.
 */
function snapsmack_public_download_link_assets(array $response): array
{
    if (trim((string)($response['item']['download_link']['url'] ?? '')) === '') return $response;
    $response['required_assets']['styles'] = array_values(array_unique(array_merge(
        (array)($response['required_assets']['styles'] ?? []),
        ['asset:public:public-download-overlay']
    )));
    return $response;
}

function snapsmack_public_runtime(PDO $pdo, array $input, array $settings): array
{
    // OWNER CONTENT WINS over the reserved word 'archive'. Asked ONCE here,
    // with a real database handle, before anything is resolved or emitted --
    // and remembered for the rest of the request, so the router and the links
    // it prints cannot disagree about which address the archive owns. A
    // sitemap advertising /archive while /archive served the owner's page
    // would be worse than either behaviour alone.
    require_once __DIR__ . '/public-route-aliases.php';
    $input['owner_slug_taken'] = snapsmack_public_archive_slug_taken($pdo);
    $request = snapsmack_public_parse_request(snapsmack_public_runtime_request($input));
    $repository = new SnapPublicRepository($pdo);
    $request['search_json'] = !empty($input['search_json']) && $request['route'] === 'search';
    $photoPostCarousel = ($input['skin_manifest']['features']['photo_post_carousel'] ?? false) === true;
    $response = snapsmack_public_controller($repository, $request, $settings, $photoPostCarousel);
    if (is_array($input['page_item'] ?? null)) {
        // SS-2144: a page whose words the CMS keeps outside snap_pages -- the
        // privacy policy (settings) and the Photo Challenge board (the [board]
        // shortcode). Until 0.7.772D each was printed between the skin's own
        // skin-header.php and skin-footer.php; the strict conversion deleted
        // those files and the pages lost every stylesheet. A strict skin draws
        // a static page from its layout, so the page is handed over as exactly
        // that -- same title, same content -- and from here on takes every
        // step an owner's own page takes: shortcodes, registered assets,
        // trusted content. Only a CMS entry file supplies page_item; index.php
        // builds its input from named request fields and never carries it.
        $item = $input['page_item'] + ['id' => 0, 'slug' => '', 'title' => '', 'content' => '',
            'image_asset' => '', 'image_size' => '', 'image_align' => '', 'image_shadow' => 0,
            'menu_order' => 0, 'created_at' => ''];
        $response = ['status' => 200, 'kind' => 'page', 'page_title' => (string)$item['title'],
            'item' => $item, 'navigation' => $response['navigation'] ?? []];
    }
    if (isset($response['search_json'])) return $response;
    if (!empty($response['redirect'])) return $response; // e.g. a disabled archive goes home
    if (($response['kind'] ?? '') === 'post') {
        $response['author'] = $repository->postAuthorDisplayName((int)($response['item']['id'] ?? 0));
        if ($response['author'] === '') {
            $response['author'] = trim((string)($settings['site_author'] ?? ''));
        }
    } elseif (($response['kind'] ?? '') === 'photo') {
        $response['author'] = $repository->photographAuthorDisplayName((int)($response['item']['id'] ?? 0));
    }
    $response = snapsmack_public_parse_page_content($pdo, $response);
    // Restores the dock include removed by 510b001b. The database stays in
    // core; registered-assets prints the trusted block outside comment panes.
    // The decision lives in snapsmack_public_wants_community_dock() so a test
    // can CALL it. Inline, it was unreachable from any test: emptying the whole
    // skin list left every check passing.
    if (snapsmack_public_wants_community_dock($input, (string)($response['kind'] ?? ''))) {
        $response['community_dock'] = snapsmack_public_community_dock(
            $pdo, $settings, is_array($response['item'] ?? null) ? $response['item'] : []
        );
    }

    // Comments are one feature with TWO switches: global_comments_enabled in
    // Settings, and community_comments_enabled on the community engine. Only
    // the first was consulted here, so turning the other one off hid the
    // comments while leaving the COMMENTS link in the photo navigation and
    // its "2" hotkey live -- a link that opens a pane the site will not fill.
    // If either switch says no, comments are off.
    //
    // It also only answered for a photograph. A post and a collection carry
    // the same navigation bar and were never gated at all.
    if (in_array(($response['kind'] ?? ''), ['photo', 'post', 'collection'], true)) {
        $response['comments_enabled'] = ((string)($settings['global_comments_enabled'] ?? '1') !== '0')
            && ((string)($settings['community_comments_enabled'] ?? '1') !== '0')
            && (($response['item']['allow_comments'] ?? '1') == '1');
    }
    // SLICE 3: PAGING URLS WITH THE FILTER ALREADY IN THEM.
    //
    // previous_page and next_page are numbers. Turning a number into a link
    // means knowing which route you are on and which filters are active, and a
    // strict skin that assembled its own query string would drop the filter the
    // moment anybody paged a filtered archive -- page 2 of "album: Doors"
    // quietly becoming page 2 of everything. Codex asked not to assemble query
    // strings in a layout and he is right: snap_route_url is allowlisted for
    // skins, but the STATE to put in it is the CMS's to know.
    //
    // THREE PAGED ROUTES, THREE DIFFERENT STATES, and that is why this is one
    // place rather than three skins:
    //   archive  -- category and album
    //   search   -- the query
    //   hashtag  -- the tag slug
    //
    // SEARCH HAD NO previous_page AT ALL and says next_page = 0 rather than
    // null when there is no next. Both are left exactly as they are: a consumer
    // testing !empty() cannot tell 0 from null, but one testing === 0 would
    // break, and changing a shipped shape to tidy it is not worth that. The
    // previous page for search is derived here instead, from the page number,
    // which is the same arithmetic archive and hashtag already do for
    // themselves.
    $response = snapsmack_public_paging_urls($response, (string)($input['archive_layout_choice'] ?? ''));

    // AND THE SAME QUESTION, PER TILE, FOR AN ARCHIVE.
    //
    // GLIDE's archive overlay opens an Info/Comments pane over a tile, so it
    // needs the two answers the single-photograph view has always had --
    // whether comments are open on THIS photograph, and how many there are --
    // for every item in the list. An archive item reached the skin with
    // neither, so an overlay could only always offer the pane or never.
    //
    // THE RULE IS NOT RE-DERIVED, IT IS THE SAME THREE CONDITIONS as the block
    // above: the global switch, the community-engine switch, and the
    // photograph's own allow_comments. Writing a second, subtly different
    // version of a permission test is how one page ends up disagreeing with
    // another about whether comments are on.
    //
    // ONE QUERY FOR THE WHOLE PAGE. approvedCommentCountsFor() takes every id
    // at once; fifty tiles do not mean fifty queries. The counts are only
    // fetched when both site-wide switches are on, because when they are off
    // the answer is zero for everything and the query would be waste.
    //
    // SEARCH IS IN THIS LIST NOW, and it is shaped differently: it returns
    // 'results' (a map, with the photographs under 'photographs') rather than
    // a flat 'items'. Codex found the gap wiring GLIDE's search -- "search
    // results lack prepared comment metadata, unlike archive items" -- and
    // said he would show only a post link when the state was unavailable. He
    // should not have to: the same tile in a search deserves the same two
    // answers as the same tile in an archive.
    //
    // Both shapes are enriched from ONE query. The ids are collected across
    // every list first, so a search page is still a single
    // approvedCommentCountsFor() call, and the permission test exists once --
    // writing a second, subtly different copy is how one page ends up
    // disagreeing with another about whether comments are on.
    $_lists = [];
    if (in_array(($response['kind'] ?? ''), ['archive', 'hashtag', 'albums', 'collections', 'landing'], true)
        && is_array($response['items'] ?? null) && $response['items'] !== []) {
        $_lists[] = ['items'];
    }
    if (($response['kind'] ?? '') === 'search' && is_array($response['results'] ?? null)) {
        foreach ($response['results'] as $_group => $_rows) {
            if (is_array($_rows) && $_rows !== []) $_lists[] = ['results', $_group];
        }
    }
    if (($response['kind'] ?? '') === 'landing') {
        foreach ($response['rows'] ?? [] as $_group => $_rows) {
            if ($_rows !== []) $_lists[] = ['rows', $_group];
        }
    }
    if ($_lists !== []) {
        $_siteComments = ((string)($settings['global_comments_enabled'] ?? '1') !== '0')
                      && ((string)($settings['community_comments_enabled'] ?? '1') !== '0');
        $_counts = [];
        if ($_siteComments) {
            $_ids = [];
            foreach ($_lists as $_path) {
                $_rows = count($_path) === 1 ? $response[$_path[0]] : $response[$_path[0]][$_path[1]];
                foreach ($_rows as $_it) {
                    if (is_array($_it) && (int)($_it['id'] ?? 0) > 0) $_ids[] = (int)$_it['id'];
                }
            }
            $_ids = array_values(array_unique($_ids));
            if ($_ids !== []) $_counts = $repository->approvedCommentCountsFor($_ids);
        }
        foreach ($_lists as $_path) {
            $_rows = count($_path) === 1 ? $response[$_path[0]] : $response[$_path[0]][$_path[1]];
            foreach ($_rows as $_i => $_it) {
                if (!is_array($_it)) continue;
                $_open = $_siteComments && (($_it['allow_comments'] ?? '1') == '1');
                $_rows[$_i]['comments_enabled'] = $_open;
                $_rows[$_i]['comment_count'] = (int)($_counts[(int)($_it['id'] ?? 0)] ?? 0);
            }
            if (count($_path) === 1) $response[$_path[0]] = $_rows;
            else $response[$_path[0]][$_path[1]] = $_rows;
        }
        unset($_siteComments, $_counts, $_ids, $_i, $_it, $_open, $_rows, $_path, $_group);
    }
    // SS-1386: the m_ candidate for every photograph on this page, prepared
    // once and read by the image component. Keyed by the a_ path, because that
    // is the url every skin passes the component; see core/image-srcset.php
    // for why it is read rather than passed.
    //
    // THE SAME LISTS, which is the whole reason this sits here rather than in
    // its own pass: $_lists already names every photograph list a grid prints
    // -- items on archive, hashtag, albums, collections and landing, each
    // search result group, and landing's rows, which are value copies made by
    // the controller before this runs. A photograph with no m_ path is absent
    // from the map and serves a_ alone, which is today's behaviour.
    if ($_lists !== []) {
        require_once __DIR__ . '/image-srcset.php';
        $_srcsetLists = [];
        foreach ($_lists as $_path) {
            $_srcsetLists[] = count($_path) === 1
                ? ($response[$_path[0]] ?? [])
                : ($response[$_path[0]][$_path[1]] ?? []);
        }
        snap_image_srcset_prepare(snap_image_srcset_map($_srcsetLists));
        unset($_srcsetLists, $_path);
    }

    unset($_lists);
    // The community block rides along with that gate: same three kinds, same
    // response. A skin renders it wherever its own stylesheet already puts
    // comments, so this reaches all 26 of them without a skin edit -- and so
    // without a manifest bump, a repackage, or a per-site skin update. A CMS
    // deploy is the whole delivery. That is deliberate (OPAUDIT 025): a fix
    // needing 26 skin packages installed would have reached almost nobody.
    if (in_array(($response['kind'] ?? ''), ['photo', 'post', 'collection'], true)
        && !empty($response['comments_enabled'])) {
        $_community = snapsmack_public_community_block(
            $pdo, $settings,
            is_array($response['item'] ?? null) ? $response['item'] : [],
            is_array($input['skin_manifest'] ?? null) ? $input['skin_manifest'] : []
        );
        if ($_community !== null) $response['community'] = $_community;
    }
    // THE ARCHIVE'S CONTROLS. Resolved by the one shared resolver, so the
    // strict path and archive.php cannot disagree about which layout is
    // showing. The component already read response.archive_layouts; this is
    // the line that assigns it, which is why the T/M toggle has never rendered
    // on any skin.
    //
    // The engines that make the row work were HARDCODED AT THE BOTTOM OF
    // archive.php -- the filter engine, the toggle engine, and the calendar
    // engine when the owner enabled it. A strict skin runs none of that file,
    // so the row's stylesheet and its behaviour arrived only for the five
    // skins whose manifests happen to require those engines by name. Declaring
    // them here delivers both with the row that needs them: no manifest bump,
    // SS-1323. THE HEART ON EACH TILE IS PREPARED HERE, NOT IN THE SKIN.
    //
    // A strict skin may print prepared view data and call components; it may
    // NOT call a helper or run a query (AGENTS, and the security ratchet
    // enforces it). So a layout cannot ask "has this visitor liked this
    // photograph" forty times down a conveyor -- which is just as well,
    // because forty questions is how a landing page becomes slow.
    //
    // One question for the whole page, asked once, here. Each item carries
    // its own finished fragment, and the skin prints it through the
    // 'tile-like' component. Codex found this boundary before placing the
    // control on GLIDE and stopped, which is the reason this exists.
    //
    // OPT-IN BY MANIFEST. Nothing is prepared unless the active skin lists
    // smack-tile-like in require_scripts, so a skin that has not asked for
    // hearts neither renders them nor pays for the query. Declaring the
    // handle is also what delivers the engine and its stylesheet, through
    // core/asset-registry.php, so there is one switch rather than two.
    $_tileRequires = is_array($input['skin_manifest']['require_scripts'] ?? null)
        ? $input['skin_manifest']['require_scripts'] : [];

    // SS-1635 (PM 13354/13355). The guest comment and the like that the
    // smack-photogram engine posts (process-comment.php, process-like.php)
    // must carry the session token, the same one the tile heart carries
    // (SS-1385). So the session starts here, by the same opt-in rule: only
    // when the active skin's manifest loads that engine, and only when
    // comments or likes are actually on. The cost Sean accepted for likes,
    // keyed by function; a skin that does not load the engine pays nothing.
    // The token reaches the engine on the config bootstrap tag every strict
    // page prints (core/public-config.php).
    if (in_array('smack-photogram', $_tileRequires, true)) {
        require_once __DIR__ . '/tile-like-control.php';
        if ((string)($settings['global_comments_enabled'] ?? '1') !== '0' || snap_tile_like_enabled($settings)) {
            snap_tile_like_session();
        }
        // PM 13369: the photo page's like and comment values the PHOTOGRAM
        // 2.0.18 layout computed inline, prepared here because a strict
        // layout may not compute (core/photo-social.php).
        if (($response['kind'] ?? '') === 'photo' && is_array($response['item'] ?? null)) {
            require_once __DIR__ . '/photo-social.php';
            $response['photo_social'] = snapsmack_photo_page_social($pdo, $settings, $response);
        }
    }
    $_tileManifestOpts = is_array($input['skin_manifest']['options'] ?? null)
        ? $input['skin_manifest']['options'] : [];
    $_tileOptEnabled = true;
    if (isset($_tileManifestOpts['show_tile_likes']) && is_array($_tileManifestOpts['show_tile_likes'])) {
        $_tileOptDefault = (string)($_tileManifestOpts['show_tile_likes']['default'] ?? '0');
        $_tileOptEnabled = (string)($settings['show_tile_likes'] ?? $_tileOptDefault) === '1';
    }
    if (in_array('smack-tile-like', $_tileRequires, true)
            && $_tileOptEnabled
            && (!empty($response['items']) || !empty($response['rows']))) {
        require_once __DIR__ . '/tile-like-control.php';
        if (snap_tile_like_enabled($settings)) {
            // SS-1385. The session is started HERE, before any heart is built,
            // so each button can carry the token process-like.php now demands.
            // Only inside this branch: a site with likes switched off gets no
            // session, no cookie and no session file. The cost lands exactly
            // where the token is needed and nowhere else.
            snap_tile_like_session();
            require_once __DIR__ . '/like-identity.php';
            [$_tileUser, $_tileGuest] = snap_like_identity($pdo);

            // EVERY LIST A SKIN MAY ITERATE, NOT JUST items.
            //
            // This annotated $response['items'] only. The controller builds
            // $rows for GLIDE by VALUE COPY -- $rows[$index % 9][] = $item --
            // before this runs, so a row's copy of a photograph never saw the
            // heart, and GLIDE's layout iterates rows whenever the wall has
            // photographs in it. The control would have appeared only on the
            // empty-rows fallback: hearts exactly when there is nothing to
            // like. Muse found it in final review, in the one seam the browser
            // test could not see, because that test builds its own markup.
            //
            // Keyed by id and written back to both, so the two copies of the
            // same photograph cannot disagree, and still ONE query for the
            // page. Rows come in two shapes in this codebase -- a bare list of
            // items, and ['items' => ..., 'full' => ...] -- and both are
            // handled rather than assumed.
            $_tileIds = snap_tile_like_ids($response);
            $_tileLiked = snap_tile_like_state($pdo, $_tileIds, $_tileUser, $_tileGuest);
            $_tileHtml = [];
            foreach ($_tileIds as $_id) {
                $_tileHtml[$_id] = snap_tile_like_html($_id, in_array($_id, $_tileLiked, true));
            }
            $response = snap_tile_like_annotate($response, $_tileHtml);
            unset($_tileHtml);
            $_tileAssets = snap_tile_like_assets();
            foreach (['scripts', 'styles'] as $_kind) {
                $response['required_assets'][$_kind] = array_values(array_unique(array_merge(
                    (array)($response['required_assets'][$_kind] ?? []),
                    (array)($_tileAssets[$_kind] ?? [])
                )));
            }
        }
    }

    // Only photo archives have the owner's wall image-size setting. The
    // thumbnail pane reads its own URL from the same row.
    $masonry_size = (string)($settings['masonry_use_thumbs'] ?? '');
    if (($response['kind'] ?? '') === 'archive' && in_array($masonry_size, ['0', '1'], true)
        && is_array($response['items'] ?? null)) {
        foreach ($response['items'] as &$archive_photo) {
            $original = (string)($archive_photo['img_file'] ?? '');
            $medium = (string)($archive_photo['img_thumb_aspect'] ?? '');
            $url = $masonry_size === '0' ? ($original ?: $medium) : ($medium ?: $original);
            if ($url !== '') {
                $archive_photo['archive_masonry_url'] = $url;
                $archive_photo['archive_masonry_original'] = $masonry_size === '0' && $original !== '';
            }
        }
        unset($archive_photo);
    }
    // no repackage, no per-site skin update, exactly as the community block
    // and the shortcode stylesheets are delivered.
    if (in_array(($response['kind'] ?? ''), ['archive', 'hashtag'], true)) {
        $_archiveControls = snapsmack_archive_controls(
            $settings,
            is_array($input['skin_manifest'] ?? null) ? $input['skin_manifest'] : [],
            ['layout' => (string)($input['archive_layout_choice'] ?? '')],
            // A cookie the visitor does not have is not passed at all: index.php
            // supplies '' for an absent one, and '' is not a preference.
            array_filter([
                'smack_archive_layout'   => (string)($input['archive_layout_cookie'] ?? ''),
                'smack_archive_calendar' => (string)($input['archive_calendar_cookie'] ?? ''),
            ], static fn(string $v): bool => $v !== '')
        );
        $response['archive_layouts'] = snapsmack_archive_layout_links(
            $_archiveControls['layouts'],
            defined('BASE_URL') ? (string)BASE_URL : '/',
            is_array($input['route_aliases'] ?? null) ? $input['route_aliases'] : [],
            (string)($settings['site_mode'] ?? '')
        );
        $response['archive_calendar'] = $_archiveControls['calendar'];
        $response['archive_layout_active'] = $_archiveControls['active'];
        $response['required_assets']['scripts'] = array_values(array_unique(array_merge(
            (array)($response['required_assets']['scripts'] ?? []),
            // smack-archive-toggle carries page-archive.css and the filter
            // engine as companions, which is the whole row: the panel that
            // opens, the search field, and the docked T/M group measuring
            // from the content column instead of the window.
            // smack-archive-cascade fades the grid in as a quick wave on load;
            // it self-gates to the phase-one skin (NEW HORIZON) by body class
            // and is fail-safe off, so loading it fleet-wide changes nothing on
            // any other skin until its gate is widened.
            snapsmack_archive_runtime_scripts()
        )));
        if (!empty($_archiveControls['calendar']['enabled'])) {
            $response['required_assets']['scripts'] = array_values(array_unique(array_merge(
                $response['required_assets']['scripts'],
                ['smack-calendar']
            )));
        }
        unset($_archiveControls);
    }
    // Profile chrome is shared across every strict public page, not just the
    // landing response. GAME ON also needs its puzzle field on About,
    // Blogroll and other secondary pages so those pages retain the skin.
    if (!isset($response['photo_count']) && (($settings['site_mode'] ?? '') !== 'smacktalk')) {
        $response['photo_count'] = $repository->publishedPhotographCount();
    }
    // The other two numbers in the profile stats row. They have been blank on
    // every photoblog's mobile view since the conversion, because the skin
    // asked for fields the bounded response did not carry. Supplied
    // pre-formatted as well as raw: a template may not compute, so
    // number_format has to happen on this side or the thousands separator in
    // Sean's reference ("9,975") can never come back.
    if (!isset($response['comment_count']) && (($settings['site_mode'] ?? '') !== 'smacktalk')) {
        $response['comment_count'] = $repository->approvedCommentCount();
        $response['like_count']    = $repository->likeCount();
    }
    foreach (['photo_count', 'comment_count', 'like_count'] as $_countKey) {
        if (isset($response[$_countKey])) {
            $response[$_countKey . '_display'] = number_format((int)$response[$_countKey]);
        }
    }
    if (($settings['active_skin'] ?? '') === 'game-on' && !isset($response['puzzle_items'])) {
        $response['puzzle_items'] = array_map(
            'snapsmack_game_on_focus_item',
            $repository->gameOnPuzzlePhotographs()
        );
    }
    require_once __DIR__ . '/trusted-html.php';
    $trustItem = static function (array $item) use ($settings): array {
        foreach (['content', 'description', 'img_description'] as $field) {
            if (isset($item[$field]) && is_string($item[$field])) $item[$field] = snapsmack_photo_description_html($item[$field]);
        }
        // EXIF / Technical Specs is switched off in Solo Image Appearance.
        // Until 0.7.877D only core/meta.php honoured it, a file no strict
        // skin runs. The first repair emptied item['exif'] earlier in this
        // function -- and THIS line rebuilt it from the raw column a moment
        // later, so the table kept rendering. The switch has to be read where
        // the field is made, not before it.
        $exifOff = (($settings['exif_display_enabled'] ?? '1') !== '1');
        $exif = $exifOff ? [] : json_decode((string)($item['img_exif'] ?? ''), true);
        $exif = is_array($exif) ? $exif : [];
        // SS-2177. Skins get the photograph's real technical details, keyed
        // by plain field name, and nothing else: no raw camera tags, no raw
        // numbers, no other stored keys (six skins print this list
        // key => value). The map link below reads the stored record itself.
        $item['exif'] = snapsmack_photo_technical_fields($exif);
        if ($exifOff) { $item['technical'] = []; $item['img_exif'] = ''; }

        // A readable date. Twelve templates printed the raw database column,
        // so a photograph was stamped "2026-09-11 03:05:00" -- a timestamp
        // with seconds, on a photoblog -- and the site's own Date Format
        // setting was read by nothing on the public side at all. Formatted
        // once here; img_date stays untouched for the datetime attribute,
        // which must remain machine-readable.
        $stamp = (string)($item['img_date'] ?? $item['created_at'] ?? '');
        $when = $stamp !== '' ? strtotime($stamp) : false;
        $item['date_display'] = $when === false ? ''
            : date((string)($settings['date_format'] ?? 'F j, Y'), $when);
        $lat = filter_var($exif['latitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $lon = filter_var($exif['longitude'] ?? null, FILTER_VALIDATE_FLOAT);
        $item['geo_url'] = ($lat !== false && $lon !== false && $lat >= -90 && $lat <= 90 && $lon >= -180 && $lon <= 180)
            ? 'https://www.openstreetmap.org/?mlat=' . rawurlencode((string)$lat) . '&mlon=' . rawurlencode((string)$lon)
            : '';
        if (array_key_exists('image_asset', $item)) {
            $item['image_size'] = in_array(($item['image_size'] ?? ''), ['full', 'medium', 'small'], true)
                ? (string)$item['image_size'] : 'full';
            $item['image_align'] = in_array(($item['image_align'] ?? ''), ['left', 'center', 'right'], true)
                ? (string)$item['image_align'] : 'center';
            $item['image_shadow'] = !empty($item['image_shadow']);
        }
        unset($item['img_exif']);
        return $item;
    };
    // THE DOWNLOAD LINK, PREPARED HERE BECAUSE THIS IS WHERE THE DATABASE IS.
    //
    // core/download-overlay.php has not been run by anything since 592f1ae4,
    // "Complete photoblog strict runtime conversion" on 28 September, which
    // removed the include from every skin layout. The only occurrence left in
    // the repository is the usage example in that file's own header comment.
    // Measured on two live sites, two different skins: the word "download"
    // appears zero times on a photo page. foundtextures.ca is a free texture
    // library whose front page tells visitors to use a download link.
    //
    // It is prepared HERE rather than in a render helper because
    // tests/skin-render-helpers-regression.php refuses a helper that reaches
    // $pdo -- "Render helper owns forbidden authority" -- and the URL needs the
    // database for its HMAC salt (SECAUDIT 047). That guard is right, so the
    // runtime, which already holds $pdo, does the work and the renderer is
    // handed a finished link.
    //
    // The audited file is INCLUDED, not reimplemented: it rewrites Google
    // Drive, OneDrive and SharePoint share links and signs the local route.
    // Rewriting that from memory is how the token stops matching.
    if (is_array($response['item'] ?? null) && !empty($response['item']['id'])) {
        $img = $response['item'];
        $download_button = '';
        $download_url = '';
        $target = '';
        include __DIR__ . '/download-overlay.php';
        if ($download_button !== '' && $download_url !== '') {
            $response['item']['download_link'] = [
                'url' => (string)$download_url,
                'external' => $target !== '',
            ];
            // SS-1059: the button's stylesheet was linked only by
            // core/footer-scripts.php, the legacy path, so on a strict skin the
            // button had markup and no styling -- TRUE GRIT shows one only
            // because it copied the CSS into its own sheet (Codex 13105). The
            // page that gets a link now also gets its stylesheet, through the
            // registered handle, whichever skin prints the component.
            $response = snapsmack_public_download_link_assets($response);
        }
    }

    // THOMAS, ON EVERY SKIN, FROM ONE PLACE.
    //
    // He was emitted by core/meta.php and core/footer-scripts.php. Both are
    // the legacy render path, and a strict skin reaches neither -- so he has
    // been absent from 28 of the 31 skins since the September conversion.
    // The three that still had him are the three that happen to declare him
    // in their own manifest, which was luck rather than design.
    //
    // Worse, the check meant to catch this read core/meta.php, a file strict
    // pages never load, so it passed the whole time he was gone. The test is
    // replaced with one that renders every skin.
    //
    // Declared HERE, at the one exit every kind passes through, so no skin
    // has to ask for him and no skin can forget. The inventory handle carries
    // his stylesheet with it, and the three manifests that already name him
    // collapse on array_unique.
    // THE F1 HELP MODAL AND THE CONSENT BANNER, same place and same reason.
    //
    // The owner, 29 October, first-hand on a live site: the F1 help modal is
    // gone and the accept-cookies notice is gone. Both were emitted only from
    // the legacy path -- core/footer.php:194 for the help engine,
    // core/footer-scripts.php:28-30 for the consent engine, stylesheet and
    // banner -- so no strict page has had either since September.
    //
    // THE F1 CHAIN NEEDS BOTH HALVES. ss-engine-comms.js:77 binds F1 and
    // delegates to window.snapPublicHelp when it exists, falling back to its
    // own smaller modal when it does not; ss-engine-public-help.js:186 states
    // plainly that it must NOT bind F1 itself, because binding it twice made
    // one press open and immediately close the modal. So the engine is
    // declared here and the key binding stays where it already is.
    //
    // ss-engine-consent.js publishes window.snapConsent, and every consumer
    // tests `window.snapConsent && window.snapConsent.ok()` before touching
    // storage. That fails CLOSED, so the missing engine did not leak anything
    // -- it switched the preferences off permanently with no way to turn them
    // on. See core/consent-runtime.php for the whole trace.
    $engines = snapsmack_public_engine_assets();
    $response['required_assets']['scripts'] = array_values(array_unique(array_merge(
        (array)($response['required_assets']['scripts'] ?? []),
        $engines['scripts']
    )));
    $response['required_assets']['styles'] = array_values(array_unique(array_merge(
        (array)($response['required_assets']['styles'] ?? []),
        $engines['styles']
    )));

    // SS-1315. THE ENGINES THE PREPARED CONTENT ACTUALLY NEEDS.
    //
    // On 0.7.993D a strict single longform page carried a valid 23-image
    // mosaic payload and loaded neither the mosaic engine nor its stylesheet,
    // so the mosaic rendered blank. Replacing it with 23 ordinary image
    // shortcodes made the photographs appear but clicking them did nothing,
    // because the same route omitted the lightbox too.
    //
    // WHY IT WAS MISSED: snapsmack_public_parse_page_content() registers the
    // lightbox, but only for kind 'page' -- a STATIC page. A longform POST is
    // a different kind and went down a branch that registered neither. Two
    // routes, one of them taught and the other not, which is the same shape
    // as the SMACKTALK engine gap recorded above this function.
    //
    // So this does not add another per-route list. It asks what the PREPARED
    // CONTENT contains, at the one point every strict response passes
    // through, which is what the ticket asked for: "whenever the prepared
    // content requires them, and every strict desktop skin that renders
    // longform content needs coverage."
    //
    // The handles are copied from core/admin-content-preview.php:27-30, which
    // has had them right all along -- the admin preview rendered these
    // mosaics correctly while the public page did not. Borrowing the working
    // one rather than writing a second list.
    $content_assets = snapsmack_assets_required_by_content($response);
    if ($content_assets['scripts'] || $content_assets['styles']) {
        $response['required_assets']['scripts'] = array_values(array_unique(array_merge(
            (array)($response['required_assets']['scripts'] ?? []),
            $content_assets['scripts']
        )));
        $response['required_assets']['styles'] = array_values(array_unique(array_merge(
            (array)($response['required_assets']['styles'] ?? []),
            $content_assets['styles']
        )));
    }

    // Worked out here because this is the last point that still has the
    // database. The component that prints it has neither.
    $GLOBALS['snapsmack_consent'] = snapsmack_consent_prepare($pdo, $settings);

    if (is_array($response['item'] ?? null)) $response['item'] = $trustItem($response['item']);
    foreach (['items', 'photographs'] as $group) {
        if (!is_array($response[$group] ?? null)) continue;
        $response[$group] = array_map(static fn($item) => is_array($item) ? $trustItem($item) : $item, $response[$group]);
    }
    // SS-2144: the SMACKTALK layouts read a static page's body from
    // rendered_content, which their own controller fills (TILEZ reads nothing
    // else). A supplied page carries the same trusted body in both places.
    if (is_array($input['page_item'] ?? null) && isset($response['item']['content'])) {
        $response['rendered_content'] = $response['item']['content'];
    }
    return $response;
}

/**
 * The engines a PREPARED response needs because of what is in it.
 *
 * SS-1315. Driven by the rendered markup, not by the route, because the route
 * is what got this wrong: the static-page branch registered the lightbox and
 * the longform branch did not, and every strict skin inherited the gap.
 *
 * The markers are what the parser actually emits, not guesses:
 *   - core/parser.php wraps a WALL mosaic in  class="... snap-mosaic-wall"
 *   - and renders an asymmetric or template mosaic as  class="snap-mosaic" data-mosaic="..."
 *   - core/parser.php puts data-lightbox-src on every [img:] it renders
 * Looking for the shortcode SOURCE instead would miss content that arrived
 * already-rendered, and would fire on a shortcode inside a code sample.
 *
 * Every string a response might carry is searched -- the item's content and
 * description, and the same fields on a list of items -- because a mosaic in
 * an archive card needs the engine exactly as much as one in a post body.
 */
function snapsmack_assets_required_by_content(array $response): array
{
    $haystack = '';
    $collect = static function ($node) use (&$haystack, &$collect): void {
        if (is_string($node)) { $haystack .= $node; return; }
        if (!is_array($node)) return;
        foreach (['content', 'description', 'body', 'excerpt'] as $field) {
            if (isset($node[$field]) && is_string($node[$field])) $haystack .= $node[$field];
        }
    };
    $collect($response['item'] ?? null);
    $rendered = $response['rendered_content'] ?? '';
    if (is_string($rendered) || $rendered instanceof SnapTrustedHtml) $haystack .= (string)$rendered;
    foreach (['items', 'photographs', 'slider_items', 'filmstrip'] as $group) {
        if (!is_array($response[$group] ?? null)) continue;
        foreach ($response[$group] as $entry) $collect($entry);
    }
    if ($haystack === '') return ['scripts' => [], 'styles' => []];

    $scripts = $styles = [];
    $hasRows = preg_match('/<div\s+class="ss-scroll-wall snap-mosaic-wall\b/i', $haystack) === 1;
    $hasColumns = preg_match('/<div\s+class="ss-masonry snap-mosaic-wall\b/i', $haystack) === 1;
    if ($hasColumns || strpos($haystack, 'snap-portfolio-gallery') !== false) {
        $scripts[] = 'asset:public:ss-engine-columns';
    }
    if ($hasRows) {
        $scripts[] = 'asset:public:ss-engine-rows';
    }
    if ($hasRows || $hasColumns) {
        $styles[] = 'asset:public:ss-engine-scroll-wall';
    }
    // A mosaic comes in two rendered shapes (core/parser.php):
    //   - the wall layouts:  <div class="... snap-mosaic-wall">
    //   - asymmetric and the four templates:  <div class="snap-mosaic" data-mosaic="...">
    // Looking for the first alone missed every asymmetric mosaic, the DEFAULT
    // layout: the page shipped no engine and the container stayed at zero height
    // (someshitifound, Codex 11898/11900). The second is matched as an attribute
    // inside a real tag, so prose or an escaped code sample naming it does not count.
    $hasMosaic = strpos($haystack, 'snap-mosaic-wall') !== false
        || preg_match('/<[a-z][^>]*\sdata-mosaic=/i', $haystack) === 1;
    if ($hasMosaic) {
        // Handles copied from core/admin-content-preview.php:27-30.
        $scripts[] = 'asset:public:ss-engine-mosaic';
        $styles[]  = 'asset:public:ss-engine-mosaic:css';
    }
    // A mosaic is made of photographs somebody will click, so it needs the
    // lightbox too -- that was the SECOND half of the fault, found only after
    // the mosaic was replaced with plain images and they still did nothing.
    if (strpos($haystack, 'data-lightbox-src') !== false || $hasMosaic) {
        $scripts[] = 'asset:public:ss-engine-lightbox';
    }
    // SS-1793. A [columns] block renders as <div class="snapsmack-columns
    // cols-N"> and is laid out ONLY by assets/css/columns.css. Static pages
    // already carry it (snapsmack_public_parse_page_content, the PIXHELLATED
    // Cameras page); long-form posts on strict skins did not, so the columns
    // stacked and each [img:…|100] filled the whole post width -- measured on
    // Sean's "It started with a rant" (ALFRED, 1015D, Codex 12955-12957).
    // Matched in the rendered markup or in the raw shortcode.
    if (preg_match('/class="snapsmack-columns\b/', $haystack) === 1 || stripos($haystack, '[columns') !== false) {
        $styles[] = 'asset:public:columns';
    }
    return ['scripts' => $scripts, 'styles' => $styles];
}

/**
 * The engines EVERY public page gets, whichever controller rendered it.
 *
 * THIS IS A FUNCTION BECAUSE THE LIST USED TO LIVE INLINE ABOVE, AND ONE
 * CONTROLLER NEVER SAW IT. index.php has two render branches: a SMACKTALK
 * site goes through snapsmack_smacktalk_request() and everything else through
 * snapsmack_public_runtime(). Only the second one declared these, so on the
 * five skins whose manifest sets cms_controller=smacktalk -- ALFRED, STANLEY,
 * TELEGRAM, TILEZ, WRITING-WITH-IMPACT -- Thomas, the F1 help modal, the
 * cookie notice AND the keyboard engine were all absent.
 *
 * Measured on the owner's own live sites on 30 October 2026, both already on
 * 0.7.972D: baddaywithacamera.ca (TILEZ) served ss-engine-thomas.js ZERO
 * times, acolourlesslife.ca (CHAPLIN) served it once.
 *
 * The 972D claim that these reached "all 30 skins" was measured through this
 * function's path for all 30, which is not the same thing as measuring the
 * path each skin actually uses. That is the same mistake as a test that reads
 * markup the page never renders, and it is why this is now ONE list with TWO
 * callers instead of one list and one forgotten branch.
 *
 * Add an engine here and both controllers get it. Add one to a controller and
 * only that controller gets it -- which is how this happened.
 */
function snapsmack_public_engine_assets(): array
{
    return [
        'scripts' => ['smack-thomas',
         'asset:public:ss-engine-public-help',
         'asset:public:ss-engine-consent',
         'asset:public:ss-engine-nav-folder-keyboard',
         // THE KEYBOARD ENGINE, which core/meta.php shipped to every skin
         // before the conversion. Afterwards only the 24 skins that happened
         // to declare smack-keyboard in their own manifest had it, so six lost
         // it outright: alfred, photogram, stanley, telegram, tilez,
         // writing-with-impact. Same fault as Thomas and the same cure.
         //
         // It is also the other half of the F1 chain -- ss-engine-comms.js:77
         // is what BINDS the key and hands off to window.snapPublicHelp -- so
         // on those six skins F1 did nothing at all, not even the fallback
         // modal. Restoring what was already shipped; no new behaviour.
         //
         // The 24 manifests that declare it stay as they are and collapse on
         // array_unique, exactly as the three Thomas manifests do.
         'smack-keyboard'],
        // The consent script and stylesheet share one registry handle, and the
        // style resolver falls through to the ':css' variant on its own.
        'styles' => ['asset:public:ss-engine-consent'],
    ];
}
/**
 * Draw one public route with the active skin, for an entry file of its own.
 * Moved from collections.php, where it was written for the Collections list
 * (b79b02795); collection.php needs the same. Returns false, having printed
 * nothing, when the skin cannot draw it, so the caller's own page still shows.
 */
function snapsmack_render_standalone_route(PDO $pdo, array $settings, string $activeSkin, array $skinView, array $request): bool
{
    require_once __DIR__ . '/skin-manifest.php';
    $manifest = load_skin_manifest($activeSkin);
    if (!in_array((string)($manifest['cms_controller'] ?? ''), ['smacktalk', 'public'], true)) return false;
    $level = ob_get_level();
    try {
        foreach (['public-repository', 'public-controller', 'skin-view-contract', 'skin-render-helpers',
                  'trusted-html', 'asset-registry', 'skin-presentation', 'custom-code-policy',
                  'alternates', 'skin-css-recompile'] as $file) {
            require_once __DIR__ . '/' . $file . '.php';
        }
        $response = snapsmack_public_runtime($pdo, $request + ['route_aliases' => $skinView['route_aliases'] ?? []], $settings);

        // SS-2018: the blog-mode skins draw an archive from 'tiles', not 'items'.
        // Without them a collection page had its name and no photographs.
        if (($manifest['cms_controller'] ?? '') === 'smacktalk' && is_array($response['collection_heading'] ?? null)) {
            require_once __DIR__ . '/smacktalk-public-controller.php';
            $base = defined('BASE_URL') ? (string)BASE_URL : '/';
            $response['tile_layout'] = snapsmack_smacktalk_archive_tile_layout($settings);
            $response['tiles'] = array_map(static function (array $tile) use ($response): array {
                // The same shape limits as the archive's own post tiles: 1 for square, else 2:3 to 3:2.
                $ratio = $response['tile_layout'] === 'square' ? 1.0
                    : max(2 / 3, min(3 / 2, $tile['width'] / $tile['height']));
                return $tile + ['ratio' => number_format($ratio, 4, '.', '')];
            }, snapsmack_smacktalk_photo_tiles((array)($response['items'] ?? []), $base));
        }

        // SS-2021: the same steps, in the same order, as index.php's own
        // strict page. Skipping them cost these two pages the owner's menu,
        // the F1 help, and the cookie notice's stylesheet.
        if (!empty($skinView['navigation']) && is_array($skinView['navigation'])) {
            $response['navigation'] = $skinView['navigation'];
        }
        if (!empty($skinView['about_url'])) $response['about_url'] = (string)$skinView['about_url'];
        // SS-2152: the same list index.php registers, CMS-owned assets
        // included -- the grid-family frame tokens were missing here.
        $assets = snapsmack_strict_page_assets($activeSkin, $manifest, $settings);
        if (is_array($response['required_assets'] ?? null)) {
            $assets = snapsmack_merge_registered_assets($assets, $response['required_assets']);
        }
        $response = snapsmack_crossover_annotate_response($manifest, $response);
        snapsmack_public_css_refresh_if_stale($pdo, $activeSkin, $settings);
        // SS-2152: the template the manifest names for this kind, chosen as
        // index.php chooses it (every public skin maps these kinds to layout.php).
        $templates = is_array($manifest['templates'] ?? null) ? $manifest['templates'] : [];
        $template = (string)($templates[$response['kind'] ?? ''] ?? $templates['default'] ?? 'layout.php');
        $skinDir = dirname(__DIR__) . '/skins/' . $activeSkin;
        if ((int)($response['status'] ?? 0) !== 200 || !is_file($skinDir . '/' . $template)) return false;
        require_once __DIR__ . '/share-card.php';
        $view = snapsmack_build_skin_view($response, snapsmack_public_presentation(
            $pdo, $settings, $activeSkin, $manifest, $response['navigation'] ?? [],
            $assets + ['config' => true]
        ) + [
            'skin_canvas_width_option' => (string)($manifest['features']['canvas_width_option'] ?? ''),
            'xref' => snapsmack_crossover_site_refs($manifest),
            // SS-2152: the share card index.php hands its strict pages
            // (SS-1069), built from the response this page is drawn from.
            'share_card' => snapsmack_share_card_for_response($settings, $response),
        ]);
        // Checked before the visit is counted, so a view the renderer would
        // refuse falls back to the caller's own page uncounted, as before.
        if (!snapsmack_validate_skin_view($view)) return false;
        // SS-2029: count the visit, with the page types index.php uses: the Collections
        // list is an archive, one collection is a page.
        //
        // SS-2152: BEFORE the page is drawn, as index.php does. The scroll-time
        // beacon is printed by the page (the registered-assets component calls
        // snapsmack_scrolltime_tag()) and needs this hit's id; counted after
        // the page, there was no hit yet and the beacon never appeared. Still
        // one count per visit: only the place moved.
        try {
            require_once __DIR__ . '/stats-logger.php';
            // SS-2144: a caller that counted its page under its own type
            // (privacy-policy.php counts 'privacy-policy') keeps that type.
            snapsmack_log_hit($pdo, $settings, [
                'page_type' => (string)($request['hit_page_type']
                    ?? (($request['view'] ?? '') === 'collections' ? 'archive' : 'page')),
                'page_slug' => ($request['slug'] ?? '') !== '' ? (string)$request['slug'] : null,
            ]);
            snapsmack_maybe_rollup($pdo);
        } catch (Throwable $error) {
            // A visit that cannot be counted must not stop the page being drawn.
            error_log('SnapSmack visit not counted: ' . $error->getMessage());
        }
        // SS-2152: drawn by index.php's own render step, which also adds the
        // share card and favicon to the head. It was a bare include of
        // layout.php, which is why these pages had no og:/twitter: tags.
        ob_start();
        $drawn = snapsmack_render_strict_skin_template($skinDir, $template, $view);
        ob_end_flush();
        return $drawn;
    } catch (Throwable $error) {
        // Logged, not shown: the caller falls back to its own page.
        while (ob_get_level() > $level) ob_end_clean();
        error_log('SnapSmack ' . (string)($request['view'] ?? '') . ' skin render failed: ' . $error->getMessage());
        return false;
    }
}
// ===== SNAPSMACK EOF =====
