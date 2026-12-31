<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/trusted-html.php';

function snap_escape_html(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function snap_escape_attr(mixed $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * The scheme check, on its own, so the raw and escaped paths share ONE rule.
 *
 * Returns the url unchanged when it is safe to emit, or '' when it is not:
 * anything protocol-relative, and any scheme that is not http or https. This
 * was inline in snap_escape_url(); it is factored out so snap_route_url_raw()
 * validates identically rather than carrying a second copy of the rule.
 */
function snap_validate_url(mixed $value): string {
    $url = trim((string)$value);
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    if (str_starts_with($url, '//') || ($scheme !== '' && !in_array($scheme, ['http', 'https'], true))) return '';
    return $url;
}

/**
 * A route url reduced to SAME-ORIGIN PATH AND QUERY, or '' if it cannot be.
 *
 * The coordinator's ruling on the paging contract: the urls handed to a skin
 * must be "raw, validated, relative (same-origin route output, no scheme/host,
 * no control characters)". Raw and validated they already were; relative they
 * were NOT. BASE_URL is absolute on every install -- index.php builds it from
 * site_url -- so snap_route_url_raw() returns
 * https://photowalk.ing/archive?category=7&page=4 on a live site, scheme and
 * host included. I measured that rather than assuming the fixture's '/' was
 * what a site sees.
 *
 * WHY THE HOST IS WORTH REMOVING from a value a template will print: it cannot
 * be cross-origin by construction today, but it only stays same-origin while
 * BASE_URL stays trustworthy, and a host in a paging link is a host that
 * follows a site to a new domain and sends its own visitors somewhere else.
 * Path and query is all a paging link needs.
 *
 * A SUBDIRECTORY INSTALL KEEPS ITS DIRECTORY: parse_url's path on
 * https://site.test/blog/archive is /blog/archive, so the base path survives.
 *
 * CONTROL CHARACTERS ARE REFUSED, NOT STRIPPED. Stripping edits a url into a
 * different url and emits it as though it were the one asked for; refusing
 * emits nothing and the link is simply absent. htmlspecialchars does not
 * touch control characters, so a raw value carrying one would reach the
 * attribute intact -- which is the whole reason this is checked here and not
 * left to the escaper.
 */
function snap_same_origin_path(mixed $value): string {
    $url = snap_validate_url($value);
    if ($url === '') return '';
    // Every C0 control byte, plus DEL. Also refuses a literal newline or
    // tab, which can
    // break an attribute apart.
    if (preg_match('/[\x00-\x1F\x7F]/', $url)) return '';
    if (str_starts_with($url, '//')) return '';
    $parts = parse_url($url);
    if ($parts === false) return '';
    $path = (string)($parts['path'] ?? '');
    if ($path === '') $path = '/';
    if (!str_starts_with($path, '/')) $path = '/' . $path;
    $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
    $out = $path . $query;
    // Belt and braces: whatever came in, what goes out is one leading slash.
    return str_starts_with($out, '//') ? '' : $out;
}

function snap_escape_url(mixed $value): string {
    $url = snap_validate_url($value);
    if ($url === '') return '';
    return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escape a prevalidated Social Dock link, including its email-only route. */
function snap_escape_social_url(mixed $value): string {
    $url = trim((string)$value);
    if (str_starts_with(strtolower($url), 'mailto:')) {
        $email = substr($url, 7);
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? htmlspecialchars('mailto:' . $email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            : '';
    }
    return snap_escape_url($url);
}

function snap_render_html(mixed $value): string {
    return $value instanceof SnapTrustedHtml || $value instanceof SnapOwnerCode ? (string)$value : snap_escape_html($value);
}

function snap_asset_url(string $handle): string {
    static $paths = null;
    if ($paths === null) {
        $paths = [];
        require_once __DIR__ . '/asset-registry.php';
        foreach (snapsmack_asset_registry() as $name => $entry) if (($entry['scope'] ?? '') === 'public') $paths[$name] = $entry['path'];
        $inventory = require __DIR__ . '/manifest-inventory.php';
        foreach (($inventory['scripts'] ?? []) as $name => $entry) {
            if (is_string($name) && is_array($entry) && is_string($entry['path'] ?? null)) $paths[$name] = $entry['path'];
            if (is_string($name) && is_array($entry) && is_string($entry['css'] ?? null)) $paths[$name . ':css'] = $entry['css'];
        }
    }
    $path = $paths[$handle] ?? '';
    if ($path === '' || str_contains($path, '..') || preg_match('#^(?:[a-z]+:|/)#i', $path)) return '';
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/';
    return snap_escape_url($base . ltrim($path, '/'));
}

/**
 * A route URL with NO HTML ESCAPING -- validated, but raw.
 *
 * WHY THIS EXISTS. snap_route_url() escapes its own output, so everything it
 * returns is already HTML-escaped and cannot survive being escaped again. A
 * strict skin has no choice about escaping: core/skin-security-policy.php
 * refuses any echo in a layout that does not begin with one of seven output
 * helpers, so a template MUST write snap_escape_url(...) around a URL it
 * prints. For a one-parameter route that is harmless, because there is nothing
 * to escape. For a FILTERED, PAGED archive it breaks the link:
 *
 *   core emits    /archive?category=street&amp;page=2
 *   skin escapes  /archive?category=street&amp;amp;page=2
 *
 * and the filter is lost on the second page. Codex hit this wiring GLIDE's
 * paging to the slices I shipped in ca230aab, and he was right.
 *
 * So values that a TEMPLATE will escape are built with this, and values a
 * template prints directly keep snap_route_url(). Escape once, at output.
 *
 * RAW DOES NOT MEAN UNVALIDATED. The scheme check that snap_escape_url()
 * performs is repeated here, so a route can still never produce a javascript:
 * or protocol-relative URL. The only thing left out is htmlspecialchars.
 */
function snap_route_url_raw(string $route, array $parameters = []): string {
    $routes = [
        'home' => '', 'archive' => 'archive', 'search' => 'search', 'hashtag' => 'tag',
        'post' => 'post', 'photo' => 'photo', 'page' => 'page', 'albums' => 'albums',
        'collections' => 'collections', 'collection' => 'collection', 'blogroll' => 'blogroll',
        'app' => 'app',
        'game-scores' => 'game-on-scores.php',
        // TURDPRESS, the parody login page. Served only when the active skin
        // declares it as a skin page (core/skin-pages.php, SS-1788).
        // Never the real admin: that address stays out of public HTML.
        'tp-admin' => 'tp-admin/',
    ];
    if (!array_key_exists($route, $routes)) return '';
    // 'q' is the PUBLIC name of the search term: index.php:431 reads the
    // request parameter named q and hands it to the runtime as 'query', so
    // 'query' is an INTERNAL key and emitting it in a url produces a
    // parameter nothing reads. Both are allowed here: callers pass 'q', and
    // 'query' stays permitted so an older caller is not silently stripped.
    //
    // The request superglobal is deliberately NOT named in this file. The
    // security ratchet in tests/skin-render-helpers-regression.php refuses it
    // anywhere in these helpers, because a render helper must never read
    // request state -- and it reads the source text, so even a comment
    // quoting it trips the guard. It was right to refuse mine; the guard
    // stays as it is and the comment says the name in words.
    $allowed = array_intersect_key($parameters, array_flip(['slug', 'id', 'page', 'q', 'query', 'album', 'category', 'month']));
    foreach ($allowed as $key => $value) {
        if (!is_scalar($value)) unset($allowed[$key]);
        else $allowed[$key] = (string)$value;
    }
    if ($route === 'archive') {
        $filters = array_filter((array)($parameters['f'] ?? []), static fn($token): bool =>
            is_string($token) && preg_match('/^(cat|alb|col|usr):[1-9][0-9]*$/D', $token) === 1);
        if ($filters) $allowed['f'] = array_values($filters);
        $layout = $parameters['layout'] ?? '';
        if (in_array($layout, ['thumbs', 'masonry'], true)) $allowed['layout'] = $layout;
    }
    $base = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/';
    if (($route === 'page' || $route === 'post' || $route === 'photo') && !empty($allowed['slug'])) {
        return snap_validate_url($base . rawurlencode($allowed['slug']));
    }
    // SS-2018. One collection is served by collection.php, and this is the address
    // collections.php has always written. /collection?slug=NAME reaches the front
    // controller instead, which answers Not found.
    if ($route === 'collection' && !empty($allowed['slug'])) {
        return snap_validate_url($base . 'collection.php?slug=' . rawurlencode($allowed['slug']));
    }
    if ($route === 'hashtag' && !empty($allowed['slug'])) {
        $allowed['tag'] = $allowed['slug'];
        unset($allowed['slug']);
        return snap_validate_url($base . '?' . http_build_query($allowed, '', '&', PHP_QUERY_RFC3986));
    }
    // SEARCH IS A QUERY ROUTE, NOT A PATH ROUTE, and this emitted a path.
    //
    // core/public-runtime.php:67 resolves a path by name from a closed list --
    // archive, albums, collections, collection, photo, post, page, blogroll,
    // blog -- and 'search' IS NOT IN IT. A search is reached only as ?q=, the
    // way a tag is reached as ?tag=. So /search?query=blue was wrong twice:
    // wrong path, and a parameter the router does not read.
    //
    // Codex found it wiring GLIDE's search: the strict request in index.php
    // reads the q parameter, while prepared search paging urls used query. Page
    // two of a search dropped the search term, which is the same silent wrong
    // answer the filtered-archive paging had.
    if ($route === 'search') {
        if (isset($allowed['query']) && !isset($allowed['q'])) {
            $allowed['q'] = $allowed['query'];
        }
        unset($allowed['query']);
        if (($allowed['q'] ?? '') === '') return '';
        return snap_validate_url($base . '?' . http_build_query($allowed, '', '&', PHP_QUERY_RFC3986));
    }
    $path = $routes[$route];
    return snap_validate_url($base . $path . ($allowed ? '?' . http_build_query($allowed, '', '&', PHP_QUERY_RFC3986) : ''));
}

/**
 * The escaping route helper every skin already calls. One source of truth for
 * how a route is built: this is the raw builder plus the escape, so the two
 * can never drift apart the way four copies of the skin-to-prefix map did.
 */
function snap_route_url(string $route, array $parameters = []): string {
    return snap_escape_url(snap_route_url_raw($route, $parameters));
}

/**
 * 1015D THE OTHER SIDE: a menu label's reference as data-ref, for both menu
 * renderers. Present only when core added a 'ref' (crossover skins, see
 * core/alternates.php), and only in the strict reference format.
 */
function snapsmack_nav_ref_attribute(array $item): string {
    $ref = $item['ref'] ?? null;
    return (is_string($ref) && preg_match('/^[spicalgm][a-z0-9_-]{1,64}\.[a-z]$/', $ref) === 1)
        ? ' data-ref="' . snap_escape_attr($ref) . '"' : '';
}

function snapsmack_nav_target_attributes(array $item): string {
    return ($item['target'] ?? '') === '_blank' ? ' target="_blank" rel="noopener noreferrer"' : '';
}

/**
 * Render a menu tree: list items and links, and nothing else.
 *
 * This deliberately emits NO separator. 0.7.848D added a hard-coded
 * '<span class="sep">|</span>' here to restore the pipe the legacy
 * core/header.php had always drawn, and in doing so put a separator into all
 * twelve skins that call this -- including ALFRED, TELEGRAM and TILEZ, which
 * already draw their own with `.main-menu > li + li:before { content: "/" }`.
 * Their menus then read "HOME | / THE IDEA".
 *
 * A separator between menu items is decoration, and decoration is the skin's.
 * Each skin that wants one now draws it in its own stylesheet, where it also
 * controls the character, colour, size and position -- none of which a
 * hard-coded span in here can offer. A CMS change must not alter presentation
 * in individual skins; that is what happened on 8 October and it reached
 * every site at once.
 */
function snap_render_navigation_tree(array $items, int $depth = 0): string {
    $html = '';
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $children = is_array($item['children'] ?? null) && $depth < 2 ? $item['children'] : [];
        $hasChildren = $children !== [];
        // SS-1563, SECOND ATTEMPT, AND THE FIRST ONE WAS WASTED.
        //
        // I put the current-page markers in snapsmack_render_navigation_items()
        // and proved them with a test that called it directly. NOTHING CALLS
        // THAT FUNCTION. Twelve skins call this one through the
        // navigation-tree component. So the marks were computed correctly in
        // the view model, reached the component, and were dropped on the
        // floor, while a green test said otherwise. The PM caught it, not me.
        // That is the "execute the contract, don't assert its shape" rule, and
        // a test that drives a renderer no skin reaches asserts a shape.
        //
        // Both conventions, because both are in use and neither group of skins
        // is wrong: ALFRED, TELEGRAM and TILEZ style li.current-menu-item,
        // ONYX and HEURISTIC style a[aria-current="page"].
        $classes = [];
        if ($hasChildren) $classes[] = 'nav-has-children';
        if (!empty($item['current'])) $classes[] = 'current-menu-item';
        if (!empty($item['current_ancestor'])) $classes[] = 'current-menu-ancestor';
        $label = snap_escape_html($item['label'] ?? $item['title'] ?? '');
        $url = (string)($item['url'] ?? '');

        // SS-1578: A SEARCH ITEM IS A FORM, NOT A LINK.
        //
        // The shape is taken from what Sean's old site actually emits, read
        // off old.mccormickphotography.com rather than invented: a menu <li>
        // carrying a GET form, a type=search input, and a submit button whose
        // only visible content is a magnifier with screen-reader text beside
        // it. That is the acceptance reference for this ticket.
        //
        //   <li class="header-search">
        //     <form method="get" class="search-form" action="...">
        //       <input type="search" class="search-field" name="s" ...>
        //       <button type="submit" class="search-button">
        //         <span class="screen-reader-text">Search</span> ...
        //
        // TWO DELIBERATE DIFFERENCES. The parameter is `q`, not WordPress's
        // `s`, because that is the name this CMS answers on -- the archive
        // reads ?q= and TILEZ's own hand-rolled search box already posts q.
        // Using `s` would render a box that searched nothing. And the icon is
        // an inline SVG rather than a Font Awesome <div class="fa">, because
        // this product does not load Font Awesome and an empty div would be an
        // invisible button.
        //
        // The class names match the old site so a skin that wants to style it
        // has the selectors it expects; .header-search and .search-form are
        // what its stylesheet reaches for.
        if ((string)($item['kind'] ?? '') === 'search') {
            $action = snap_escape_url($url);
            $classes[] = 'header-search';
            // THE LABEL WRAPS THE INPUT, so there is no id to collide.
            //
            // Codex's finding, and he was right: my first version used
            // for="snap-menu-search" with a matching id, and THREE skins
            // render this component twice -- alfred, telegram and tilez all
            // emit a desktop menu and a collapsed one from the same items. So
            // the page carried two inputs with one id, which is invalid, and
            // the label bound to whichever came first: the second search box
            // had no working label at all. He reported it on ALFRED; it was
            // never only ALFRED.
            //
            // A WRAPPING LABEL NEEDS NO ID. That removes the uniqueness
            // requirement rather than working around it with a counter, which
            // would have had to stay unique across two render passes and
            // every future skin that renders the tree a third time. The
            // visible text stays in a screen-reader span inside the label, so
            // what a screen reader announces is unchanged.
            $html .= '<li class="' . implode(' ', $classes) . '">'
                . '<form method="get" class="search-form" action="' . $action . '" role="search">'
                . '<label class="search-label">'
                . '<span class="screen-reader-text">' . $label . '</span>'
                . '<input type="search" class="search-field" name="q"'
                . ' placeholder="' . snap_escape_attr($item['label'] ?? 'Search') . '">'
                . '</label>'
                . '<button type="submit" class="search-button">'
                . '<span class="screen-reader-text">' . $label . '</span>'
                . '<svg class="search-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
                . '<circle cx="10.5" cy="10.5" r="6.5"/><path d="M15.5 15.5 21 21"/></svg>'
                . '</button></form></li>';
            continue;
        }

        $html .= '<li' . ($classes !== [] ? ' class="' . implode(' ', $classes) . '"' : '') . '>';
        // "page", and only on the current item: an ancestor is a branch you are
        // inside, not the location, and two aria-current values in one menu
        // announce two current pages.
        $current = !empty($item['current']) ? ' aria-current="page"' : '';
        $xref = snapsmack_nav_ref_attribute($item);
        if ($url === '') {
            $folder = $hasChildren ? ' role="button" tabindex="0" aria-expanded="false"' : '';
            $html .= '<span' . $folder . $xref . '>' . $label . '</span>';
        }
        else $html .= '<a href="' . snap_escape_url($url) . '"' . snapsmack_nav_target_attributes($item) . $current . $xref . '>' . $label . '</a>';
        if ($hasChildren) $html .= '<ul class="nav-submenu">' . snap_render_navigation_tree($children, $depth + 1) . '</ul>';
        $html .= '</li>';
    }
    return $html;
}

/** Render fixed shared chrome from bounded data; components cannot execute code. */
/**
 * The photograph at the top of a static page, as an About page carries.
 *
 * Measured on 25 October 2026: five live sites had a photograph stored on
 * their About page that their skin never drew, because this markup existed
 * only inside the 'static-page' component and twelve skins render their own
 * page markup instead. The photograph was never lost -- nothing put it on the
 * page.
 *
 * It lives here so there is one copy. snap_pages stores image_asset with
 * image_size, image_align and image_shadow beside it; a page row has never
 * had img_file or featured_image_path, and a skin that reaches for those
 * finds nothing however carefully it is written.
 *
 * Returns '' when the page has no photograph, so a caller can print it
 * unconditionally.
 */
function snap_post_cover_html(array $post, string $extra_class = ''): string {
    // The v0.7.772D preload figure, byte-for-byte in shape (SS-1760):
    //   <figure class="featured-media[ extra]" style="aspect-ratio:A;overflow:hidden;">
    //     <img class="u-photo" src alt style="width:100%;height:100%;object-fit:cover;
    //       object-position:X% Y%;transform-origin:X% Y%;transform:scale(Z);display:block;">
    // The style is generated from the post's saved framing, not static.
    if (empty($post['show_featured_image']) || trim((string)($post['cover_url'] ?? '')) === '') {
        return '';
    }
    $x = max(0, min(100, (int)($post['cover_pos_x'] ?? 50)));
    $y = max(0, min(100, (int)($post['cover_pos_y'] ?? 50)));
    $z = max(100, min(300, (int)($post['cover_zoom'] ?? 100)));
    $aspect = strtolower(trim((string)($post['cover_aspect'] ?? '1/1')));
    if (!preg_match('~^(native|[1-9][0-9]?/[1-9][0-9]?)$~', $aspect)) $aspect = '1/1';
    $class = trim('featured-media ' . preg_replace('/[^a-z0-9 _-]/', '', strtolower($extra_class)));
    $scale = number_format($z / 100, 3, '.', '');
    if ($aspect === 'native') {
        // A native-shape skin (TILEZ) frames to the photograph's own shape, so
        // nothing is cropped; only the zoom applies.
        $figure_style = 'overflow:hidden;';
        $img_style = 'width:100%;height:auto;transform-origin:' . $x . '% ' . $y . '%;transform:scale(' . $scale . ');display:block;';
    } else {
        $figure_style = 'aspect-ratio:' . $aspect . ';overflow:hidden;';
        $img_style = 'width:100%;height:100%;object-fit:cover;object-position:' . $x . '% ' . $y . '%;'
            . 'transform-origin:' . $x . '% ' . $y . '%;transform:scale(' . $scale . ');display:block;';
    }
    $display = $post['cover_display'] ?? [];
    $responsive = !empty($display['srcset']) ? ' srcset="' . snap_escape_attr($display['srcset'])
        . '" sizes="' . snap_escape_attr($display['sizes']) . '"' : '';
    return '<figure class="' . snap_escape_attr($class) . '" style="' . snap_escape_attr($figure_style) . '">'
        . '<img class="u-photo" src="' . snap_escape_url((string)$post['cover_url']) . '"'
        . $responsive
        . ' alt="' . snap_escape_attr((string)($post['title'] ?? '')) . '"'
        . ' style="' . snap_escape_attr($img_style) . '">'
        . '</figure>';
}

function snap_page_hero_html(array $item, string $title = ''): string {
    $hero = trim((string)($item['image_asset'] ?? ''));
    if ($hero === '') return '';
    $base = defined('BASE_URL') ? (string)BASE_URL : '/';
    $size = in_array(($item['image_size'] ?? ''), ['medium', 'small'], true)
        ? (string)$item['image_size'] : 'full';
    $align = in_array(($item['image_align'] ?? ''), ['left', 'right'], true)
        ? (string)$item['image_align'] : 'center';
    $shadow = !empty($item['image_shadow']) ? ' page-hero--shadow' : '';
    if ($title === '') $title = (string)($item['title'] ?? '');
    return '<div id="photobox" class="page-hero page-hero--' . $size
        . ' page-hero--' . $align . $shadow . '">'
        . '<div class="main-photo">'
        . '<img src="' . snap_escape_url(rtrim($base, '/') . '/' . ltrim($hero, '/'))
        . '" class="post-image" alt="' . snap_escape_attr($title) . '">'
        . '</div></div>';
}

/**
 * THE 'before_assets' SLOT ON A COMPLETE-PAGE WRAPPER.
 *
 * Five of these components render a WHOLE document, doctype through </html>:
 * 50-shades-page, chaplin-page, galleria-page, impact-printer-page, onyx-page.
 * A skin that uses one has a layout.php containing nothing but the call, so it
 * has no seam of its own to print anything into. Emitting before the call puts
 * markup ahead of the doctype; emitting after puts it outside </html>. Codex
 * raised this in Brain Trust for the three wrappers he had reached; galleria
 * and onyx are the same shape, so all five carry the slot rather than leaving
 * two to be found later.
 *
 * Each of the five echoes $view['before_assets'] immediately BEFORE it renders
 * the 'registered-assets' component. A skin fills it by passing the key in the
 * same array it already passes:
 *
 *     $view['before_assets'] = snap_render_component('scroll-time', $view);
 *     echo snap_render_html(snap_render_component('impact-printer-page', $view));
 *
 * IT IS GENERIC ON PURPOSE AND IT IS NOT A GRANT. The slot knows nothing about
 * scroll time; it is a placement seam for any trusted fragment a wrapper skin
 * needs inside the document before the asset tags. Nothing is auto-requested
 * by skin name -- the contract stays what it was, a manifest that declares the
 * capability and a skin that asks for it. An unfilled slot prints the empty
 * string and adds no whitespace, so a wrapper that never uses it renders
 * byte-identically to before.
 *
 * rational-geo-page is deliberately NOT in that list: despite the name it is a
 * fragment, with no doctype and no </html>, so it has no such seam to offer.
 */
/**
 * The social dock's markup, in one place, for every skin that shows one.
 *
 * Crop Circles welds the dock into its sticky nav; a strict SMACKTALK skin
 * places it on its own, where its links belong. Those are two positions for
 * one component, so the markup lives here and both callers ask for it. A
 * second copy is how ALFRED ended up with hand-rolled icons and its own CSS
 * in the first place.
 *
 * READS THE VIEW MODEL AND NOTHING ELSE. $model is $view['site']['crop_circles']
 * as core built it: social already filtered to configured platforms, with the
 * sprite URL and the owner's appearance settings. No settings lookup, no
 * platform list, no database.
 *
 * AN EMPTY LIST RENDERS NOTHING AT ALL -- not an empty container. The dock is
 * off, or no platform is configured, and a skin should not be left with a
 * stray element to style around. core/skin-view-model.php only fills social
 * when social_dock_enabled is '1', so "off" and "none configured" arrive here
 * the same way and are answered the same way.
 */
function snapsmack_social_dock_markup(array $model, string $position = 'inline',
                                      string $label = 'Social links'): string {
    $social = is_array($model['social'] ?? null) ? $model['social'] : [];
    if (!$social) { return ''; }

    $sprite = (string)($model['icon_sprite_url'] ?? '');
    $appearance = is_array($model['appearance'] ?? null) ? $model['appearance'] : [];
    $style = '--dock-bg:' . snap_escape_attr($appearance['background'] ?? 'transparent')
        . ';--dock-bg-hover:' . snap_escape_attr($appearance['background_hover'] ?? 'rgba(255,255,255,.95)')
        . ';--dock-border:' . snap_escape_attr($appearance['border'] ?? 'rgba(26,26,26,.3)')
        . ';--dock-border-hover:' . snap_escape_attr($appearance['border_hover'] ?? 'rgba(26,26,26,.7)')
        . ';--dock-icon:' . snap_escape_attr($appearance['icon'] ?? '#1a1a1a')
        . ';--dock-idle-opacity:' . snap_escape_attr($appearance['opacity'] ?? 1);

    // 'inline' sits in the page flow; any other value is treated as one of the
    // dock's own corner positions and passed through as a class, which is how
    // the floating dock is already addressed in ss-engine-social-dock.css.
    $position = preg_replace('/[^a-z-]/', '', strtolower($position)) ?: 'inline';
    $classes = 'social-dock' . ($position === 'inline'
        ? ' social-dock-inline' : ' dock-' . $position);

    $html = '<div class="' . $classes . '"'
        . ($position === 'inline' ? ' data-inline="true"' : ' data-dock-position="' . snap_escape_attr($position) . '"')
        . ' style="' . $style . '" aria-label="' . snap_escape_attr($label) . '">';
    foreach ($social as $item) {
        if (!is_array($item)) { continue; }
        $glyph = preg_replace('/[^a-z0-9]/', '', strtolower((string)($item['icon'] ?? 'link')));
        $html .= '<a href="' . snap_escape_social_url($item['url'] ?? '')
            . '" target="_blank" rel="me noopener" title="' . snap_escape_attr($item['label'] ?? '')
            . '" class="dock-link u-url"><svg viewBox="0 0 24 24" aria-hidden="true"><use href="'
            . snap_escape_url($sprite) . '#' . snap_escape_attr($glyph) . '"></use></svg>'
            . '<span class="screen-reader-text">' . snap_escape_html($item['label'] ?? '') . '</span></a>';
    }
    return $html . '</div>';
}

/**
 * SS-2163 (SECAUDIT 063 D): page components are named by what they draw,
 * never by a skin. The files moved unchanged on 29 December 2026.
 */
const PAGE_COMPONENT_FILES = [
    'archive-attribute-page' => 'archive-attribute-page-component.php',
    'intertitle-page'        => 'intertitle-page-component.php',
    'framed-gallery-page'    => 'framed-gallery-page-component.php',
    'ascii-frame-page'       => 'ascii-frame-page-component.php',
    'dual-pane-page'         => 'dual-pane-page-component.php',
    'hero-static-page'       => 'hero-static-page-component.php',
];

/**
 * Old page-component names. A skin already installed on a site still asks for
 * its component by the old name, and installed skins do not update with core,
 * so these keep working. Remove one only once no published skin package asks
 * for it.
 */
const SKIN_PAGE_ALIASES = [
    '50-shades-page'      => 'archive-attribute-page',
    'chaplin-page'        => 'intertitle-page',
    'galleria-page'       => 'framed-gallery-page',
    'impact-printer-page' => 'ascii-frame-page',
    'onyx-page'           => 'dual-pane-page',
    'rational-geo-page'   => 'hero-static-page',
];

/** The file of a page component, by its name or an old alias; null if none. */
function snap_page_component_file(string $name): ?string {
    $name = SKIN_PAGE_ALIASES[$name] ?? $name;
    return isset(PAGE_COMPONENT_FILES[$name]) ? __DIR__ . '/' . PAGE_COMPONENT_FILES[$name] : null;
}

function snap_render_component(string $name, array $data): SnapTrustedHtml {
    $html = '';
    if (($pageFile = snap_page_component_file($name)) !== null) {
        $view = $data;
        ob_start();
        require $pageFile;
        $html = (string)ob_get_clean();
    } elseif ($name === 'grid-photo-fragment') {
        $prefix = preg_replace('/[^a-z]/', '', strtolower((string)($data['prefix'] ?? 'tg')));
        if (!preg_match('/^[a-z]{2,3}$/D', $prefix)) $prefix = 'tg';
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $site = is_array($data['site'] ?? null) ? $data['site'] : [];
        $comments = is_array($data['comments'] ?? null) ? $data['comments'] : [];
        $photographs = is_array($data['photographs'] ?? null) ? $data['photographs'] : [];
        $siteName = snap_escape_html($site['site_name'] ?? '');
        $image = (string)($item['img_file'] ?? '');
        $html = '<article class="' . $prefix . '-post-ig"><div class="' . $prefix . '-post-ig-image">';
        if (count($photographs) > 1) {
            $html .= '<div class="' . $prefix . '-carousel-wrap"><div id="' . $prefix . '-carousel" class="ss-slider" data-slider-mode="carousel"><div class="slider-track">';
            foreach ($photographs as $photograph) {
                if (!is_array($photograph) || empty($photograph['img_file'])) continue;
                $classes = 'slider-slide' . (!empty($photograph['is_framed']) ? ' ' . $prefix . '-slide--framed' : '');
                $html .= '<div class="' . $classes . '" data-image-id="' . snap_escape_attr($photograph['id'] ?? '') . '" style="' . snap_escape_attr($photograph['frame_style'] ?? '') . '">'
                    . (string)snap_render_component('image', [
                        'url' => $photograph['img_file'],
                        'alt' => $photograph['img_alt'] ?? $photograph['img_title'] ?? '',
                        'attributes' => ['data-lightbox-src' => $photograph['img_file']],
                    ]) . '</div>';
            }
            $html .= '</div></div><div class="ss-slider-dots" data-slider-indicators>';
            foreach ($photographs as $index => $photograph) {
                $html .= '<button type="button" class="ss-slider-dot' . ($index === 0 ? ' is-active' : '')
                    . '" data-slide-index="' . snap_escape_attr($index) . '" aria-label="'
                    . snap_escape_attr($photograph['img_title'] ?? 'Photograph') . '"></button>';
            }
            $html .= '</div></div>';
        } elseif ($image !== '') {
            $html .= (string)snap_render_component('image', [
                'url' => $image,
                'alt' => $item['img_alt'] ?? $item['img_title'] ?? '',
                'class' => $prefix . '-single-img',
                'attributes' => ['data-lightbox-src' => $image],
                'post_display' => $item['post_display'] ?? [],
            ]);
        }
        $html .= '</div><div class="' . $prefix . '-post-ig-info">'
            . '<div class="' . $prefix . '-post-ig-header"><button class="' . $prefix . '-back-btn" type="button" aria-label="Back to grid">&#8592;</button>';
        if (!empty($site['avatar_url'])) {
            $html .= '<img class="' . $prefix . '-post-ig-avatar" src="' . snap_escape_url($site['avatar_url']) . '" alt="">';
        } else {
            $html .= '<span class="' . $prefix . '-post-ig-avatar ' . $prefix . '-post-ig-avatar--initials">' . $siteName . '</span>';
        }
        $html .= '<span class="' . $prefix . '-post-ig-sitename">' . $siteName . '</span></div>'
            . '<div class="' . $prefix . '-post-ig-body"><div class="' . $prefix . '-post-caption-block"><p class="' . $prefix . '-post-ig-caption">'
            . '<span class="' . $prefix . '-post-ig-caption-user">' . $siteName . '</span>';
        if (!empty($item['img_title'])) $html .= ' ' . snap_escape_html($item['img_title']);
        $description = $item['content'] ?? $item['description'] ?? $item['img_description'] ?? '';
        if ((string)$description !== '') $html .= '<br>' . snap_render_html($description);
        $html .= '</p></div>';
        $exif = is_array($item['exif'] ?? null) ? $item['exif'] : [];
        $fields = ['camera'=>'Camera','lens'=>'Lens','focal'=>'Focal','film'=>'Film','iso'=>'ISO','aperture'=>'Aperture','shutter'=>'Shutter','flash'=>'Flash'];
        $rows = '';
        foreach ($fields as $key => $label) {
            if (empty($exif[$key])) continue;
            $rows .= '<div class="' . $prefix . '-exif-item" data-exif-key="' . snap_escape_attr($key) . '"><span class="' . $prefix . '-exif-label">' . snap_escape_html($label) . '</span><span class="' . $prefix . '-exif-value">' . snap_escape_html($exif[$key]) . '</span></div>';
        }
        if ($rows !== '') $html .= '<div id="' . $prefix . '-exif-panel" class="' . $prefix . '-exif-panel">' . $rows . '</div>';
        $html .= '<div class="' . $prefix . '-community-wrap">';
        // The community block is the whole feature, so an empty comment list
        // is no longer a reason to render nothing -- the form lives in it.
        if (snap_community_block() !== null || $comments !== []) {
            $html .= (string)snap_render_component('comments', ['items' => $comments]);
        }
        $html .= '</div></div><div class="' . $prefix . '-post-ig-actions"><div class="' . $prefix . '-post-ig-action-icons">'
            . '<button type="button" class="' . $prefix . '-action-btn" aria-label="Comment" data-ss-action="scroll-to" data-ss-target=".' . $prefix . '-community-wrap"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg></button>'
            . '<button type="button" class="' . $prefix . '-action-btn ' . $prefix . '-action-bookmark" aria-label="Save"><svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg></button></div>';
        if (!empty($item['img_date'])) $html .= '<p class="' . $prefix . '-post-ig-date">' . snap_escape_html($item['img_date']) . '</p>';
        $html .= '</div></div></article>';
    } elseif ($name === 'navigation-tree') {
        $html = snap_render_navigation_tree(is_array($data['items'] ?? null) ? $data['items'] : []);
    } elseif ($name === 'gram-search-dock') {
        $dock = is_array($data['dock'] ?? null) ? $data['dock'] : [];
        if (!empty($dock['enabled'])) {
            $disc = preg_match('/^#[0-9a-f]{6}$/i', (string)($dock['disc_color'] ?? '')) ? strtolower((string)$dock['disc_color']) : '#ffffff';
            $glass = preg_match('/^#[0-9a-f]{6}$/i', (string)($dock['glass_color'] ?? '')) ? strtolower((string)$dock['glass_color']) : '#262626';
            $opacity = max(0, min(100, (int)($dock['disc_opacity'] ?? 100)));
            $hex = ltrim($disc, '#');
            $rgba = sprintf('rgba(%d,%d,%d,%.2F)', hexdec(substr($hex,0,2)), hexdec(substr($hex,2,2)), hexdec(substr($hex,4,2)), $opacity / 100);
            $html = '<div class="gram-search-dock" data-gram-search-dock style="--gsd-disc-bg:' . snap_escape_attr($rgba) . ';--gsd-glass-color:' . snap_escape_attr($glass) . '">'
                . '<form class="gsd-form" method="GET" action="' . snap_route_url('home') . '" role="search">'
                . '<button type="button" class="gsd-toggle" aria-label="Search" aria-expanded="false"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>'
                . '<input type="search" name="q" class="gsd-input" placeholder="' . snap_escape_attr($dock['placeholder'] ?? 'Search or #tag…') . '" autocomplete="off" aria-label="Search photos or tags" tabindex="-1">'
                . '</form></div>';
        }
    } elseif ($name === 'photogram-carousel') {
        $html = '<div class="pg-carousel-wrap">'
            . '<div id="pg-carousel" class="ss-slider" data-slider-mode="carousel" data-auto-init data-loop="false"'
            . ' data-community-id="' . snap_escape_attr($data['community_id']) . '"><div class="slider-track">';
        foreach ($data['photographs'] as $photograph) {
            $url = BASE_URL . ltrim($photograph['img_file'], '/');
            $orientation = (int)($photograph['img_orientation'] ?? 0);
            $class = $orientation === 1 ? 'pg-orient-portrait' : 'pg-orient-landscape';
            $html .= '<div class="slider-slide ' . $class . '" data-image-id="' . (int)$photograph['id'] . '">'
                . '<img src="' . snap_escape_url($url) . '" alt="' . snap_escape_attr($photograph['img_title']) . '"'
                . ' class="pg-post-image" data-pg-lightbox draggable="false" loading="lazy"></div>';
        }
        $html .= '</div></div></div>';
    } elseif ($name === 'photogram-grid-cell') {
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $url = (string)($item['url'] ?? '');
        if ($url === '' && !empty($item['img_slug'])) $url = snap_route_url('photo', ['slug' => $item['img_slug']]);
        $image = (string)($item['presentation_image'] ?? $item['img_thumb_aspect'] ?? $item['img_thumb_square'] ?? $item['img_file'] ?? '');
        $title = (string)($item['presentation_title'] ?? $item['img_title'] ?? $item['title'] ?? '');
        $classes = 'pg-grid-cell';
        if (!empty($item['is_phantom'])) $classes .= ' pg-grid-cell--phantom';
        if ((int)($item['trigram_id'] ?? 0) > 0) $classes .= ' pg-grid-cell--trigram';
        $tileLike = (string)($item['tile_like'] ?? '');
        if (!empty($item['is_phantom'])) {
            $html = '<span class="' . $classes . '" aria-hidden="true"></span>';
        } else {
            $cell = '<a href="' . snap_escape_url($url) . '" class="' . $classes . '" title="' . snap_escape_attr($title) . '" aria-label="' . snap_escape_attr($title) . '">';
            if ($image !== '') $cell .= (string)snap_render_component('image', ['url' => $image, 'alt' => $item['img_alt'] ?? $title]);
            $count = (int)($item['image_count'] ?? 0);
            if ($count > 1) $cell .= '<span class="pg-carousel-badge" aria-label="' . $count . ' photos">&#x29C9;</span>';
            $cell .= '</a>';
            $html = $tileLike !== ''
                ? '<div class="pg-grid-cell-host ss-tile-like-host">' . $cell . $tileLike . '</div>'
                : $cell;
        }
    } elseif ($name === 'feed-pager') {
        // THE ENDLESS-SCROLL SENTINEL AND ITS NO-JS FALLBACK, IN ONE PLACE.
        // (SS-986D, named by function per AGENTS.md -- a pager serves the feed,
        // landing and hashtag across skins, so it is NOT named for the smacktalk
        // family. Markup lives on the CMS rail; the skin owns only the CSS and
        // the two selector values it passes in.)
        //
        // ss-engine-tag-infinite.js finds "#<prefix>-sentinel" and reads the
        // data-* below. A skin whose grid/tile classes do not follow the
        // .<prefix>-grid / .<prefix>-tile convention (the smacktalk feed, GLIDE
        // hashtag, TRUE-GRIT landing) passes grid_selector / item_selector and
        // the engine honours them; omit them and the convention applies.
        //
        // THE FALLBACK IS A REAL LINK, in <noscript>, so paging still works with
        // JavaScript off or failed -- the one case infinite scroll cannot cover.
        // Its >=44px touch target is skin CSS on .ss-feed-pager-link (the stylesheet
        // rail); core emits the semantic, navigable anchor and nothing visual.
        $prefix = preg_replace('/[^a-z0-9]/', '', strtolower((string)($data['prefix'] ?? '')));
        if ($prefix === '') $prefix = 'feed';
        $nextUrl  = (string)($data['next_url'] ?? '');
        $nextPage = (int)($data['next_page'] ?? 0);
        // Nothing to render once there is no next page. next_url is the prepared,
        // filter-safe url (core/public-runtime.php for strict skins, index.php for
        // the smacktalk feed); next_page alone still drives the historic p=N path.
        if ($nextUrl !== '' || $nextPage > 0) {
            $isFeed = !empty($data['feed']);
            $tag    = (string)($data['tag'] ?? '');
            $base   = (string)($data['base'] ?? '');
            $gridSel = (string)($data['grid_selector'] ?? '');
            $itemSel = (string)($data['item_selector'] ?? '');
            $label   = (string)($data['label'] ?? 'Load more');
            $attrs  = 'id="' . snap_escape_attr($prefix) . '-sentinel" class="ss-feed-sentinel"';
            // One of data-feed / data-tag is required, plus data-base, or the
            // engine ignores the sentinel. Hashtag carries the tag; everything
            // else is a feed/landing.
            if ($isFeed || $tag === '') $attrs .= ' data-feed';
            else $attrs .= ' data-tag="' . snap_escape_attr($tag) . '"';
            if ($base !== '')    $attrs .= ' data-base="' . snap_escape_url($base) . '"';
            if ($nextPage > 0)   $attrs .= ' data-next="' . snap_escape_attr((string)$nextPage) . '"';
            if ($nextUrl !== '') $attrs .= ' data-next-url="' . snap_escape_url($nextUrl) . '"';
            if ($gridSel !== '') $attrs .= ' data-grid-selector="' . snap_escape_attr($gridSel) . '"';
            if ($itemSel !== '') $attrs .= ' data-item-selector="' . snap_escape_attr($itemSel) . '"';
            $html = '<nav class="ss-feed-pager ' . snap_escape_attr($prefix) . '-feed-pager" aria-label="Pagination">'
                . '<div ' . $attrs . ' data-has-more="1" aria-hidden="true"></div>';
            // The no-JS fallback only makes sense when there is a real url to go
            // to; a p=N-only skin without a prepared url has no link to print.
            if ($nextUrl !== '') {
                $html .= '<noscript><a class="ss-feed-pager-link ' . snap_escape_attr($prefix) . '-feed-pager-link" '
                    . 'href="' . snap_escape_url($nextUrl) . '" rel="next">' . snap_escape_html($label) . '</a></noscript>';
            }
            $html .= '</nav>';
        }
    } elseif ($name === 'tile-like') {
        // SS-1323. The heart for one photograph, already decided.
        //
        // This component COMPUTES NOTHING. The fragment, including whether
        // this visitor has already liked the photograph, was prepared once
        // for the whole page in core/public-runtime.php, because a strict
        // skin may not call a helper or run a query and because asking per
        // tile would be one query per photograph on a conveyor of forty.
        //
        // So a strict layout prints snap_render_component('tile-like',
        // ['item' => $item]) inside its tile and that is the entire contract.
        // An item with no prepared fragment -- a skin that never asked for
        // hearts, or likes switched off -- renders nothing at all, which is
        // the correct answer rather than an empty button.
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $html = (string)($item['tile_like'] ?? '');
    } elseif ($name === 'justified-grid') {
        // Justified (masonry) rows: photographs of mixed shape packed into
        // rows of one height, each row filling the width, no frames.
        //
        // MOVED, not rewritten, from v0.7.600D skins/galleria/archive-layout.php
        // (its masonry branch: "Frames can't coexist with variable-width
        // justified rows so this branch bypasses the frame markup entirely and
        // uses the standard justified engine"). The row packer, the last-row
        // aspect sum, the class names and the generated custom properties are
        // that file's, unchanged in arithmetic. It is a component so a strict
        // page template stays free of style attributes: the values here are
        // generated from each photograph's own shape, as wall-tile's are.
        // Differences from 600D, and only these: reads come from $data, not
        // $settings / $images / BASE_URL; it packs the page the CMS prepared
        // (so endless scroll keeps working); output goes through the strict
        // escaping helpers.
        //
        // The shared rule #justified-grid .justified-item in
        // assets/css/page-archive.css draws the Masonry Border controls.
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $rowH = (int)($data['row_height'] ?? 180); if ($rowH <= 0) $rowH = 180;
        $gap  = (int)($data['gap'] ?? 4);          if ($gap < 0) $gap = 4;
        $refW = (int)($data['ref_width'] ?? 1280); if ($refW <= 0) $refW = 1280;
        $rows = []; $row = []; $rowW = 0;
        foreach ($items as $img) {
            if (!is_array($img)) continue;
            $iw = (int)($img['img_width'] ?? 400);
            $ih = (int)($img['img_height'] ?? 400);
            if ($ih <= 0) $ih = 400;
            if ($iw <= 0) $iw = 400;
            $img['_aspect'] = $iw / $ih;
            $scaledW = round($img['_aspect'] * $rowH);
            $row[] = $img;
            $rowW += $scaledW + $gap;
            if ($rowW - $gap >= $refW) {
                $rows[] = ['images' => $row, 'full' => true];
                $row = []; $rowW = 0;
            }
        }
        if ($row !== []) $rows[] = ['images' => $row, 'full' => false];
        $lastFullArSum = 0;
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            if ($rows[$i]['full']) {
                foreach ($rows[$i]['images'] as $rowImg) $lastFullArSum += $rowImg['_aspect'];
                break;
            }
        }
        if ($lastFullArSum <= 0) $lastFullArSum = $refW / $rowH;
        $html = '<div id="justified-grid" class="h-feed archive-grid" style="--justified-gap: ' . $gap
            . 'px; --justified-row-height: ' . $rowH . 'px; --last-row-ar-sum: ' . round($lastFullArSum, 4) . ';">';
        if ($items !== []) {
            foreach ($rows as $rowData) {
                $html .= '<div class="justified-row' . (!$rowData['full'] ? ' justified-row-last' : '') . '">';
                foreach ($rowData['images'] as $img) {
                    $href = (string)($img['url'] ?? '');
                    if ($href === '') $href = snap_route_url('photo', ['slug' => $img['img_slug'] ?? '']);
                    $html .= '<a href="' . snap_escape_url($href) . '" class="justified-item" title="'
                        . snap_escape_attr($img['img_title'] ?? '') . '" style="flex-grow: '
                        . (int)round($img['_aspect'] * 100) . '; flex-basis: 0; aspect-ratio: '
                        . round($img['_aspect'], 4) . ';">';
                    $html .= (string)snap_render_component('image', [
                        'url' => (string)($img['archive_masonry_url'] ?? $img['img_file'] ?? ''),
                        'original_only' => !empty($img['archive_masonry_original']),
                        'alt' => $img['img_alt'] ?? $img['img_title'] ?? '',
                    ]);
                    $html .= '</a>';
                }
                $html .= '</div>';
            }
        } else {
            $html .= '<div class="empty-sector-msg">' . snap_escape_html((string)($data['empty_message'] ?? '')) . '</div>';
        }
        $html .= '</div>';
    } elseif ($name === 'wall-tile') {
        // One photograph in a wall. The page renderer and the endless-scroll
        // JSON endpoint both build their tiles here, so a tile fetched on
        // scroll is identical to one rendered in the page -- the two cannot
        // drift apart, and a fix to either reaches both.
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $thumb = (string)($item['archive_masonry_url'] ?? '');
        if ($thumb === '') {
            $thumb = (string)($item['img_thumb_aspect'] ?? '') ?: (string)($item['img_file'] ?? '');
        }
        $href = (string)($item['url'] ?? '');
        if ($href === '') $href = snap_route_url('photo', ['slug' => $item['img_slug'] ?? '']);
        // RESERVE THE BOX BEFORE ANY SCRIPT RUNS. The dimensions are already
        // known here and already travel as data-w and data-h, but a browser
        // cannot read those: only JavaScript can. Until ss-engine-rows.js ran,
        // every tile computed to 0x0, the wall had no height, and the whole
        // page below it sat at the top and then snapped down when the engine
        // laid out. Measured on photowalk.ing at 24 tiles, all 0x0 (SS-1046).
        //
        // aspect-ratio is generated from the photograph's own shape, never a
        // typed default: the same reasoning as data-w and data-h below, where
        // falling back to 3:2 was found to be a lie about portraits.
        $tileW = (int)($item['img_width'] ?? 0);
        $tileH = (int)($item['img_height'] ?? 0);
        $html = '<a class="ss-masonry-item" href="' . snap_escape_url($href) . '" title="'
            . snap_escape_attr($item['img_title'] ?? '') . '"'
            . ($tileW > 0 && $tileH > 0
                ? ' style="aspect-ratio:' . $tileW . '/' . $tileH . '"'
                : '')
            . '>';
        if ($thumb !== '') {
            $html .= (string)snap_render_component('image', [
                'url' => $thumb,
                'original_only' => !empty($item['archive_masonry_original']),
                'alt' => $item['img_alt'] ?? $item['img_title'] ?? '',
                // SAY NOTHING RATHER THAN SAY 3:2. These two attributes used
                // to fall back to 3 and 2, which is not a safe default: it is
                // an assertion that every photograph is landscape. A query
                // that forgot to select img_width and img_height therefore
                // produced tiles that all claimed the same shape, portraits
                // were cropped on their side, and the masonry engine could
                // not vary tile widths, so the last row came out a different
                // size from the rows above it. That is exactly what happened
                // to search results (SS-1029, SS-1030).
                //
                // Omitting them instead lets ss-engine-masonry fall back to
                // the image's own naturalWidth and naturalHeight, which it
                // already does and which is always true. A missing dimension
                // now degrades to "measure it yourself" rather than to a lie.
                'attributes' => array_filter([
                    'data-w' => (int)($item['img_width'] ?? 0) > 0 ? (int)$item['img_width'] : null,
                    'data-h' => (int)($item['img_height'] ?? 0) > 0 ? (int)$item['img_height'] : null,
                ], static fn($v) => $v !== null),
            ]);
        }
        $html .= '</a>';
    } elseif ($name === 'collection-heading') {
        // SS-2018. A collection's name, in the archive filter bar's frame and
        // text style, so each skin places and colours it as it does that bar.
        // The static-page title is taller than the bar on some skins.
        $about = trim((string)($data['description'] ?? ''));
        $html = '<div id="infobox" class="archive-filter-row"><div class="archive-filter-inner"><div class="nav-links"><div class="center">'
            . '<span role="heading" aria-level="1"><strong>' . snap_escape_html((string)($data['title'] ?? '')) . '</strong></span>'
            . ($about === '' ? '' : '<span class="sep">/</span><span class="collection-description">' . snap_escape_html($about) . '</span>')
            . '</div></div></div></div>';
    } elseif ($name === 'archive-filters') {
        // The archive's own control row: SHOW ALL, the FILTER panel, the
        // search field and the layout toggles. It lived inside archive.php,
        // so when strict skins stopped rendering through that file the whole
        // row disappeared from their archives -- no select and no input on
        // the page at all, while the switch engine stayed loaded with nothing
        // to bind to. Rendering it here, from the bounded filter data the
        // view model already prepares, gives it back to every skin at once
        // rather than to one. It carries no navigation: a skin's header and
        // menus are its own.
        $groups = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $search = is_array($data['search'] ?? null) ? $data['search'] : [];
        $layouts = is_array($data['layouts'] ?? null) ? $data['layouts'] : [];
        $selected = array_map('strval', (array)($data['selected'] ?? []));
        $count = count($selected);
        $showAll = (string)($data['show_all_url'] ?? '');
        $query = (string)($data['query'] ?? '');
        $variant = (string)($data['variant'] ?? 'panel');
        if ($variant !== 'legacy-selects') $variant = 'panel';
        // The content cap is the site's own, so it arrives as bounded data and
        // becomes a custom property on the row. Without it the docked controls
        // measure from the window and escape the content column.
        // Skin width controls store a bare number of pixels; accept either.
        $width = trim((string)($data['content_width'] ?? ''));
        if (preg_match('/^\d{3,5}$/', $width)) $width .= 'px';
        $width = preg_match('/^\d{3,5}px$/', $width) ? $width : '';
        $html = '<div id="infobox" class="archive-filter-row"'
            . ($width !== '' ? ' style="--archive-content-width:' . snap_escape_attr($width) . '"' : '')
            . '><div class="archive-filter-inner"><div class="nav-links"><div class="center">';
        $html .= '<a href="' . snap_escape_url($showAll) . '" class="'
            . ($count === 0 && $query === '' ? 'active' : 'inactive') . '">[ SHOW ALL ]</a>';
        if ($groups && $variant === 'legacy-selects') {
            // The known-good legacy archive row. Core owns the bounded
            // taxonomy data and the navigation; a strict skin only prints
            // this finished component. Limit the old row to the two groups it
            // actually carried rather than silently expanding its design.
            $legacyGroups = [];
            foreach ($groups as $group) {
                if (!is_array($group) || empty($group['items']) || !is_array($group['items'])) continue;
                $type = (string)($group['type'] ?? '');
                if (!in_array($type, ['cat', 'alb'], true)) continue;
                $legacyGroups[] = $group;
            }
            if ($legacyGroups) $html .= '<span class="sep">/</span>';
            foreach ($legacyGroups as $legacyIndex => $group) {
                $type = (string)$group['type'];
                if ($legacyIndex > 0) $html .= '<span class="sep">|</span>';
                $field = $type === 'cat' ? 'cat' : 'album';
                $label = $type === 'cat' ? 'REGISTRY:' : 'ALBUMS:';
                $empty = $type === 'cat' ? '-- ALL CATEGORIES --' : '-- ALL ALBUMS --';
                $id = 'smack-archive-' . $field;
                $html .= '<div class="filter-group archive-legacy-filter">'
                    . '<label class="dim" for="' . $id . '">' . $label . '</label>'
                    . '<form method="GET" action="' . snap_escape_url($showAll) . '" class="archive-select-form">'
                    . '<select id="' . $id . '" name="' . $field . '" data-archive-select="1">'
                    . '<option value="">' . $empty . '</option>';
                foreach ($group['items'] as $item) {
                    if (!is_array($item)) continue;
                    $value = (string)($item['id'] ?? '');
                    if ($value === '') continue;
                    $html .= '<option value="' . snap_escape_attr($value) . '"'
                        . (in_array($type . ':' . $value, $selected, true) ? ' selected' : '') . '>'
                        . snap_escape_html((string)($item['label'] ?? '')) . '</option>';
                }
                $html .= '</select><noscript><button type="submit">APPLY</button></noscript></form></div>';
            }
        } elseif ($groups) {
            $html .= '<span class="sep">/</span>'
                . '<div class="filter-group saf-wrap">'
                . '<button id="smack-archive-filter-btn" class="saf-btn'
                . ($count > 0 ? ' saf-btn--active' : '')
                . '" aria-expanded="false" aria-controls="smack-archive-filter-panel" type="button">'
                . '<span class="saf-btn-label">'
                . ($count > 0 ? snap_escape_html($count . ' SELECTED') : 'FILTER')
                . '</span><span class="saf-btn-arrow">▾</span></button>'
                . '<div id="smack-archive-filter-panel" class="saf-panel" role="dialog" aria-label="Filter photos">'
                . '<input type="text" id="smack-archive-filter-search" class="saf-search"'
                . ' placeholder="SEARCH FILTERS…" autocomplete="off" spellcheck="false">';
            foreach ($groups as $group) {
                if (!is_array($group) || empty($group['items']) || !is_array($group['items'])) continue;
                $type = preg_replace('/[^a-z]/', '', strtolower((string)($group['type'] ?? '')));
                if ($type === '') continue;
                $html .= '<div class="saf-group"><div class="saf-group-header">'
                    . snap_escape_html(strtoupper((string)($group['label'] ?? ''))) . '</div>';
                foreach ($group['items'] as $item) {
                    if (!is_array($item)) continue;
                    $value = (string)($item['id'] ?? '');
                    if ($value === '') continue;
                    // data-type is how ss-engine-archive-filter.js knows whether a
                    // ticked box is a category, an album, a collection or an author.
                    // Without it every selection was dropped and applying a filter
                    // navigated to a bare archive, clearing what you had just ticked.
                    $html .= '<label class="saf-item"><input type="checkbox" class="saf-checkbox" data-type="'
                        . snap_escape_attr($type) . '" name="'
                        . snap_escape_attr($type) . '[]" value="' . snap_escape_attr($value) . '"'
                        . (in_array($type . ':' . $value, $selected, true) ? ' checked' : '')
                        . '><span class="saf-label">'
                        . snap_escape_html(strtoupper((string)($item['label'] ?? ''))) . '</span></label>';
                }
                $html .= '</div>';
            }
            $html .= '</div></div>';
        }
        if (!empty($search['action'])) {
            $html .= '<span class="sep">|</span><div class="filter-group">'
                . '<form method="GET" action="' . snap_escape_url($search['action']) . '" class="archive-search-form" role="search">'
                . '<input type="search" name="q" class="archive-search-input" autocomplete="off"'
                . ' aria-label="Search photographs"'
                . ' placeholder="' . snap_escape_attr($search['placeholder'] ?? 'Search or #tag…') . '"'
                . ' value="' . snap_escape_attr($query) . '"></form></div>';
        }
        $html .= '</div></div>';
        // The calendar is independent of the layout: its own owner switch, its
        // own open state, and it overlays either grid. Its button is only worth
        // drawing where the engine that builds the panel is actually loaded --
        // the flags carry that, so this does not guess.
        $calendar = is_array($data['calendar'] ?? null) ? $data['calendar'] : [];
        $calendarOn = !empty($calendar['enabled']);
        if ($layouts || $calendarOn) {
            // Docked inside this row, which is why the row is the positioning
            // context: the shipped fallback is right:40px against whatever is
            // positioned above it, and it relied on a runtime JS correction
            // that a skin not loading the toggle engine never receives.
            $html .= '<div class="archive-controls archive-controls--docked" role="group" aria-label="Archive controls">';
            if ($layouts) {
                $html .= '<div class="archive-layout-toggle" role="group" aria-label="Layout">';
                foreach ($layouts as $layout) {
                    if (!is_array($layout) || empty($layout['url'])) continue;
                    // data-layout is not decoration. ss-engine-archive-toggle.js
                    // selects '.archive-layout-toggle [data-layout]' and returns
                    // early when it finds none, so without this attribute the
                    // engine binds nothing: no in-place switch, no T/M hotkeys,
                    // no active-state update, and the mode it reads back on
                    // popstate is never this link's. The legacy row in
                    // archive.php has always carried it; the rebuilt component
                    // did not, which is the whole of why the toggle was inert.
                    $mode = (string)($layout['mode'] ?? '');
                    $html .= '<a href="' . snap_escape_url($layout['url']) . '" class="alt-btn'
                        . (!empty($layout['active']) ? ' alt-btn--active' : '') . '"'
                        . ($mode !== '' ? ' data-layout="' . snap_escape_attr($mode) . '"' : '')
                        . (!empty($layout['active']) ? ' aria-current="true"' : '')
                        . ' title="' . snap_escape_attr($layout['title'] ?? $layout['label'] ?? '') . '"'
                        . ' aria-label="' . snap_escape_attr($layout['title'] ?? $layout['label'] ?? '') . '">'
                        . snap_escape_html($layout['label'] ?? '') . '</a>';
                }
                $html .= '</div>';
            }
            if ($calendarOn) {
                // ss-engine-calendar.js builds the whole sliding panel itself
                // and binds '[data-calendar-toggle]'. This button is the only
                // markup it needs, and the strict path emitted none of it.
                $html .= '<button type="button" class="alt-btn archive-calendar-toggle'
                    . (!empty($calendar['open']) ? ' alt-btn--active' : '') . '"'
                    . ' aria-pressed="' . (!empty($calendar['open']) ? 'true' : 'false') . '"'
                    . ' aria-label="Toggle calendar panel" title="Toggle Calendar Panel"'
                    . ' data-calendar-toggle="1">C</button>';
            }
            $html .= '</div>';
        }
        $html .= '</div></div>';
    } elseif ($name === 'document-head') {
        // The one <head>. Twenty skins carried a byte-identical copy of this
        // block and six variants existed across the thirty, so a bug in it --
        // a wrong escape, a missing meta, a stylesheet needing a cache-buster
        // -- was six fixes and thirty skin releases. Skins that need more in
        // their head pass it as 'extra'; nothing else varied between the
        // copies.
        $site = is_array($data['site'] ?? null) ? $data['site'] : [];
        $title = (string)($data['title'] ?? '');
        if ($title === '') $title = (string)($site['site_name'] ?? '');
        $html = '<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . snap_escape_html($title) . '</title>'
            . '<link rel="stylesheet" href="' . snap_escape_url((string)($site['base_style_url'] ?? '')) . '">'
            . '<link rel="stylesheet" href="' . snap_escape_url((string)($site['skin_style_url'] ?? '')) . '">';
        // Owner and skin styles are already trusted, constructed CMS values.
        $html .= snap_render_html($site['skin_custom_style'] ?? '');
        $html .= snap_render_html($site['skin_presentation']['style'] ?? '');
        // A skin that needs more in its head declares it as BOUNDED DATA --
        // urls and name/content pairs the CMS turns into markup here. Raw
        // markup is not an option: snapsmack_trusted_html() is a content
        // sanitiser and strips <link> entirely, so a skin passing a font
        // preconnect as html would have silently got nothing.
        foreach ((array)($data['preconnect'] ?? []) as $url) {
            $safe = snap_escape_url($url);
            if ($safe !== '') $html .= '<link rel="preconnect" href="' . $safe . '" crossorigin>';
        }
        foreach ((array)($data['stylesheets'] ?? []) as $url) {
            $safe = snap_escape_url($url);
            if ($safe !== '') $html .= '<link rel="stylesheet" href="' . $safe . '">';
        }
        foreach ((array)($data['meta'] ?? []) as $name => $content) {
            if (!is_string($name) || $name === '') continue;
            $html .= '<meta name="' . snap_escape_attr($name) . '" content="'
                . snap_escape_attr($content) . '">';
        }
        $html .= '</head>';
    } elseif ($name === 'photo-download') {
        // Renders a link the RUNTIME prepared. No database, no token building,
        // no share-link rewriting here: skin-render-helpers-regression forbids
        // a helper that reaches the database handle -- it greps this file for
        // the variable name, so even naming it in a comment trips the guard,
        // which is a blunt check and the right kind. All this knows is a
        // finished URL and whether it leaves the site.
        $link = is_array($data['link'] ?? null) ? $data['link'] : [];
        $url = trim((string)($link['url'] ?? ''));
        if ($url !== '') {
            $rel = !empty($link['external']) ? ' target="_blank" rel="noopener"' : '';
            $html = '<a href="' . snap_escape_url($url) . '" class="snap-download-btn"'
                . ' title="Download full resolution"' . $rel . '>'
                . '<span class="snap-download-icon"><span></span></span></a>';
        }
    } elseif ($name === 'frame-ornaments') {
        // DECORATIVE FRAME ORNAMENTS, named by what they ARE, not by the skin
        // that asks for them.
        //
        // EACH ORNAMENT IS A DIV WITH THE IMAGE INSIDE IT. The div carries the
        // size; the image fills the div and nothing else can resize it.
        //
        // Why the wrapper matters. Rebuilt as a bare <img class="chap-orn ...">
        // the ornaments became content photographs as far as every static-page
        // image rule was concerned. Codex measured acolourlesslife.ca/about at
        // 1920: corner ornament 734x734, SIDE ornament 734x3145.7 spanning
        // y -1010 to 2135, laying strokes straight across the heading and the
        // owner's text. The div restores the shape skins/chaplin/style.css was
        // written against, where .chap-orn-tl sizes the BOX.
        //
        // Why the image is still a URL and not an inlined SVG. e18cd233,
        // "Restore secure Chaplin frame presentation", deliberately moved these
        // to same-origin asset URLs, and an SVG fetched through <img> cannot
        // execute. The deleted frame-deco.php inlined the file and rewrote its
        // colours; that is NOT reinstated here, because overturning a commit
        // titled "secure" is not a rendering decision. The consequence is
        // recorded rather than hidden: the art's own colours reach the page.
        $model = is_array($data['model'] ?? null) ? $data['model'] : [];
        $pieces = is_array($model['pieces'] ?? null) ? $model['pieces'] : [];
        $body = '';
        foreach ($pieces as $piece) {
            if (!is_array($piece)) continue;
            $position = trim((string)($piece['position'] ?? ''));
            $url = trim((string)($piece['url'] ?? ''));
            if ($position === '' || $url === '') continue;
            $body .= '<div class="chap-orn chap-orn-masked ' . snap_escape_attr($position) . '">'
                . '<img src="' . snap_escape_url($url) . '" alt="" aria-hidden="true">'
                . '</div>';
        }
        $html = $body === '' ? '' : '<div class="chap-frame-deco" aria-hidden="true">' . $body . '</div>';
    } elseif ($name === 'scroll-time') {
        // THE SKIN ASKS; THE CMS PROVIDES IF IT IS SAFE.
        //
        // Sean's model: a skin requests a function in its manifest, the
        // function lives in the CMS, and the CMS hands it over if it exists and
        // is safe. A skin CANNOT call snapsmack_scrolltime_tag() itself --
        // core/skin-security-policy.php allows exactly eight function names
        // inside a strict layout and that is not one of them -- so the request
        // arrives through the component registry, which is already allowlisted
        // and is how the dock, the footer and registered-assets reach a skin.
        //
        // THE GRANT: the skin must list the page in scrolltime_pages in its own
        // manifest. Core reads that to decide WHETHER this skin gets the
        // capability at all, never WHERE to emit -- the template decides where
        // by choosing to call this. So there is no per-skin placement logic in
        // core, and a skin that asks for nothing gets nothing.
        //
        // Named by function, not by skin.
        $slug = (string)($data['site']['skin_slug'] ?? '');
        $granted = false;
        if ($slug !== '' && function_exists('load_skin_manifest')) {
            $mf = load_skin_manifest($slug);
            $pages = is_array($mf['scrolltime_pages'] ?? null) ? $mf['scrolltime_pages'] : [];
            $granted = $pages !== [];
        }
        // snapsmack_scrolltime_tag() keeps every safety check it already had:
        // a real logged hit, the site-mode sanity test, and its one-shot guard
        // so two calls in one request cannot emit two tags.
        if ($granted && function_exists('snapsmack_scrolltime_tag')) {
            ob_start();
            snapsmack_scrolltime_tag($GLOBALS['settings'] ?? []);
            $html .= (string)ob_get_clean();
        }
    } elseif ($name === 'registered-assets') {
        if (snap_community_dock_block() !== null) $html .= (string)snap_community_dock_block();
        $assets=is_array($data['assets']??null)?$data['assets']:[];
        // SS-1042: the owner's saved settings (SNAP_BASE_URL, SNAP_SITE_MODE,
        // the PWA registration and SMACK_CONFIG), printed by the same code as
        // classic pages (core/public-config.php). Only when the view asks:
        // index.php sets config on public and SMACKTALK pages; a skin page
        // (core/skin-pages.php) does not, so it loads only what it names.
        // First, and without defer, so the globals exist before any engine.
        if (($assets['config'] ?? false) === true) {
            require_once __DIR__ . '/public-config.php';
            $html .= snapsmack_public_config_markup(
                is_array($GLOBALS['settings'] ?? null) ? $GLOBALS['settings'] : [],
                defined('BASE_URL') ? (string)BASE_URL : '/',
                defined('SNAPSMACK_VERSION_SHORT') ? (string)SNAPSMACK_VERSION_SHORT : '',
                // SS-1911: set by snapsmack_build_skin_view() on an archive
                // with the calendar on, and nowhere else.
                is_bool($assets['calendar_open'] ?? null) ? $assets['calendar_open'] : null);
        }
        foreach(($assets['styles']??[]) as $url)$html.='<link rel="stylesheet" href="'.snap_escape_url($url).'">';
        foreach(($assets['scripts']??[]) as $url)$html.='<script src="'.snap_escape_url($url).'" defer></script>';
        // Strict pages do not include the legacy footer. Keep telemetry in the
        // CMS, using the actual logged hit and the same eligibility rules.
        if (function_exists('snapsmack_scrolltime_tag')) {
            ob_start();
            snapsmack_scrolltime_tag($GLOBALS['settings'] ?? []);
            $html .= (string)ob_get_clean();
        }
        // And the consent banner, for the same reason and in the same place:
        // its markup was in core/consent-banner.php, included only from the
        // legacy core/footer-scripts.php, so no strict page has shown it since
        // September. The owner asked for it back. Printed AFTER the engine's
        // own script tag above, which is how the legacy order ran too.
        if (function_exists('snapsmack_consent_banner_tag')) {
            ob_start();
            snapsmack_consent_banner_tag();
            $html .= (string)ob_get_clean();
        }
        // And the anonymous Thomas discover-ping id, same place and reason: a
        // hidden data attribute the Easter-egg engine reads, since the inline
        // window.ssUid it used to ride is blocked by the strict public CSP and
        // lived only on the legacy footer path. See core/thomas-uid.php.
        if (function_exists('snapsmack_thomas_uid_tag')) {
            ob_start();
            snapsmack_thomas_uid_tag();
            $html .= (string)ob_get_clean();
        }
    } elseif ($name === 'navigation') {
        // SS-1563: ONYX reaches its navigation through THIS component, not
        // through navigation-tree, and ONYX is one of the two skins that style
        // a[aria-current="page"]. So the marker has to be emitted here as
        // well, from the same flags the view model sets.
        //
        // NOT FIXED HERE, and it is not a marking fault: this component
        // renders no children at all -- no submenu, no nested <ul> -- so a
        // Menu Manager tree with child items loses them on ONYX before any
        // current-page question arises. Giving it children would change ONYX's
        // markup and its appearance, which is a skin decision and nobody has
        // asked for it. Reported rather than done.
        $html = '<nav class="navigation" aria-label="Primary"><ul class="nav-menu">';
        foreach (($data['items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $classes = [];
            if (!empty($item['current'])) $classes[] = 'current-menu-item';
            if (!empty($item['current_ancestor'])) $classes[] = 'current-menu-ancestor';
            $current = !empty($item['current']) ? ' aria-current="page"' : '';
            $html .= '<li' . ($classes !== [] ? ' class="' . implode(' ', $classes) . '"' : '') . '>'
                . '<a href="' . snap_escape_url($item['url'] ?? '') . '"'
                . snapsmack_nav_target_attributes($item) . $current . snapsmack_nav_ref_attribute($item) . '>'
                . snap_escape_html($item['label'] ?? '') . '</a></li>';
        }
        $html .= '</ul></nav>';
    } elseif ($name === 'social-dock') {
        // THE SHARED DOCK, PLACEABLE BY A STRICT SKIN.
        //
        // Codex's item 4, which I had passed and should not have. ALFRED's own
        // footer social markup was removed in favour of "the shared dock", but
        // nothing on the strict SMACKTALK path emits one: index.php renders the
        // strict template and exits, and neither registered-assets nor the
        // public engine assets render core/social-dock.php. So the links went
        // and nothing replaced them. The browser proof inserted the dock by
        // hand and then asserted its own markup existed.
        //
        // This is the seam that was missing. It renders from the view model
        // core has already built -- $view['site']['crop_circles'] -- so the
        // skin performs no query, holds no social logic and knows no platform
        // names. Identical markup to the dock inside 'crop-circles', from one
        // shared helper rather than a second copy: the two differ only in
        // where they sit.
        //
        // The implementation assets are already handled: a skin with a
        // social_dock block in its manifest gets ss-engine-social-dock.css
        // registered by snapsmack_skin_declared_assets() (core/asset-registry
        // .php:42-45). A skin that places this component without declaring
        // that block gets unstyled links, which is visible rather than silent.
        $model = is_array($data['model'] ?? null) ? $data['model'] : [];
        if (!empty($data['outline']) && !empty($model['icon_sprite_url'])) {
            $model['icon_sprite_url'] = (string)preg_replace('/crop-circles\.svg$/', 'crop-circles-outline.svg', (string)$model['icon_sprite_url']);
        }
        $html = snapsmack_social_dock_markup(
            $model,
            (string)($data['position'] ?? $model['position'] ?? 'inline'),
            (string)($data['label'] ?? 'Social links')
        );
    } elseif ($name === 'crop-circles') {
        $model = is_array($data['model'] ?? null) ? $data['model'] : [];
        $sprite = (string)($model['icon_sprite_url'] ?? '');
        $icon = static fn(string $name): string => '<svg viewBox="0 0 24 24" aria-hidden="true"><use href="' . snap_escape_url($sprite) . '#' . snap_escape_attr($name) . '"></use></svg>';
        $navItems = is_array($model['navigation'] ?? null) ? $model['navigation'] : [];
        $html = '<nav class="scroll-sticky-nav ss-grid-sticky-nav ' . (!empty($data['solo']) ? 'ss-grid-nav-always-visible scroll-solo-nav' : 'ss-grid-nav-inline-then-sticky') . '" aria-label="Site navigation"' . (empty($data['solo']) ? ' data-grid-nav-observer="scroll-profile"' : '') . '>';
        $html .= '<div class="ss-grid-nav-identity"><a class="ss-grid-nav-name" href="' . snap_escape_url($model['home_url'] ?? snap_route_url('home')) . '">' . snap_escape_html($model['identity'] ?? '') . '</a></div><div class="ss-grid-nav-links">';
        foreach ($navItems as $item) {
            if (!is_array($item) || empty($item['url'])) continue;
            $label = (string)($item['label'] ?? '');
            $probe = strtolower($label);
            $glyph = str_contains($probe, 'home') ? 'home' : (str_contains($probe, 'about') ? 'about' : (str_contains($probe, 'blogroll') ? 'blogroll' : 'link'));
            // SS-1563: SCROLL's sticky nav is this component, not
            // navigation-tree, so the current-page marker has to be emitted
            // here too or SCROLL is the one skin left out. Same two
            // conventions as everywhere else.
            $navClasses = 'ss-grid-nav-link';
            if (!empty($item['current'])) $navClasses .= ' current-menu-item';
            if (!empty($item['current_ancestor'])) $navClasses .= ' current-menu-ancestor';
            $navCurrent = !empty($item['current']) ? ' aria-current="page"' : '';
            $target = snapsmack_nav_target_attributes($item);
            $html .= '<a class="' . $navClasses . '" href="' . snap_escape_url($item['url']) . '" title="' . snap_escape_attr($label) . '"' . $target . $navCurrent . '>' . $icon($glyph) . '<span class="ss-grid-nav-label">' . snap_escape_html($label) . '</span></a>';
        }
        $search = is_array($model['search'] ?? null) ? $model['search'] : [];
        $html .= '<details class="scroll-nav-search"><summary class="ss-grid-nav-link" title="Search">' . $icon('search') . '<span class="ss-grid-nav-label">Search</span></summary><form class="scroll-nav-search-panel" method="get" action="' . snap_escape_url($search['action'] ?? '') . '"><label class="ss-grid-nav-label" for="crop-circles-search">Search photographs</label><input id="crop-circles-search" type="search" name="q" placeholder="' . snap_escape_attr($search['placeholder'] ?? 'Search or #tag…') . '" autocomplete="off"><button type="submit">GO</button></form></details>';
        $groups = is_array($model['filters'] ?? null) ? $model['filters'] : [];
        if ($groups) {
            $html .= '<div class="saf-wrap scroll-nav-filter"><button id="smack-archive-filter-btn" type="button" class="ss-grid-nav-link" aria-expanded="false" aria-controls="smack-archive-filter-panel" title="Filter">' . $icon('filter') . '<span class="ss-grid-nav-label saf-btn-label">Filter</span></button><div id="smack-archive-filter-panel" class="saf-panel" role="dialog" aria-label="Filter photographs"><input type="text" id="smack-archive-filter-search" class="saf-search" placeholder="SEARCH FILTERS…" autocomplete="off" spellcheck="false">';
            foreach ($groups as $group) {
                if (!is_array($group)) continue;
                $html .= '<div class="saf-group"><div class="saf-group-header">' . snap_escape_html(strtoupper((string)($group['label'] ?? ''))) . '</div>';
                foreach (($group['items'] ?? []) as $item) {
                    if (!is_array($item)) continue;
                    $html .= '<label class="saf-item"><input type="checkbox" class="saf-checkbox" data-type="' . snap_escape_attr($group['type'] ?? '') . '" value="' . snap_escape_attr($item['id'] ?? '') . '"><span class="saf-label">' . snap_escape_html(strtoupper((string)($item['label'] ?? ''))) . '</span></label>';
                }
                $html .= '</div>';
            }
            $html .= '</div></div>';
        }
        // ONE DOCK IMPLEMENTATION, TWO PLACEMENTS. This used to build the dock
        // inline here, and the strict component now needs the same markup, so
        // it comes from snapsmack_social_dock_markup() rather than existing
        // twice. The visible difference is nil: same classes, same style
        // variables, same sprite glyphs. The helper also drops the wrapper
        // entirely when no platform is configured, where this printed an empty
        // .social-dock.
        $dockModel = $model;
        if (!empty($data['outline']) && !empty($dockModel['icon_sprite_url'])) {
            $dockModel['icon_sprite_url'] = (string)preg_replace('/crop-circles\.svg$/', 'crop-circles-outline.svg', (string)$dockModel['icon_sprite_url']);
        }
        $html .= '</div><div class="ss-grid-nav-actions">'
            . snapsmack_social_dock_markup($dockModel, 'inline', 'Social links')
            . '</div></nav>';
    } elseif ($name === 'grid-nav-links') {
        // SCROLL and the other wall skins style a row of round icon buttons
        // (.ss-grid-nav-link + svg). The pre-migration component that emitted
        // them reads globals and was never wired into the strict component
        // system, so the strict templates fell back to the generic list
        // component and the icon row rendered as a bulleted <ul>.
        // The markup is fixed here; the skin supplies only bounded link data.
        $icons = [
            'home'      => '<path d="M3 11.5 12 4l9 7.5v8a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="1.8"/>',
            'archive'   => '<path d="M4 7h16v13H4zM3 4h18v3H3zm6 7h6" fill="none" stroke="currentColor" stroke-width="1.8"/>',
            'people'    => '<circle cx="9" cy="8" r="3" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M3 20c0-4 2-6 6-6s6 2 6 6M16 5a3 3 0 0 1 0 6m1 3c2.7.3 4 2.3 4 6" fill="none" stroke="currentColor" stroke-width="1.8"/>',
            'about'     => '<circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 11v6m0-10v2" fill="none" stroke="currentColor" stroke-width="1.8"/>',
        ];
        $fallback = '<circle cx="12" cy="12" r="7" fill="none" stroke="currentColor" stroke-width="1.8"/>';
        $html = '<div class="ss-grid-nav-links">';
        foreach (($data['items'] ?? []) as $item) {
            if (!is_array($item)) continue;
            $label = (string)($item['label'] ?? '');
            $icon = strtolower((string)($item['icon'] ?? ''));
            if ($icon === '') {
                // Derive the icon from the label so an ordinary menu still
                // gets sensible glyphs without the owner configuring anything.
                $probe = strtolower($label);
                if (str_contains($probe, 'home')) $icon = 'home';
                elseif (str_contains($probe, 'blogroll') || str_contains($probe, 'friend')) $icon = 'people';
                elseif (preg_match('/\babout\b/i', $label)) $icon = 'about';
                elseif (str_contains($probe, 'archive') || str_contains($probe, 'album')) $icon = 'archive';
            }
            $html .= '<a class="ss-grid-nav-link" href="' . snap_escape_url($item['url'] ?? '')
                . '" title="' . snap_escape_attr($label) . '"' . snapsmack_nav_target_attributes($item) . '>'
                . '<svg viewBox="0 0 24 24" aria-hidden="true">'
                . ($icons[$icon] ?? $fallback) . '</svg>'
                . '<span class="ss-grid-nav-label">' . snap_escape_html($label) . '</span></a>';
        }
        $html .= '</div>';
    } elseif ($name === 'photo-filmstrip') {
        $items = $data['items'] ?? [];
        if ($items) {
            $base = defined('BASE_URL') ? (string)BASE_URL : '/';
            $current = (int)($data['current_id'] ?? 0);
            $html = '<div class="htbs-filmstrip">';
            foreach ($items as $photo) {
                $thumb = (string)($photo['img_thumb_square'] ?? '');
                $original = (string)($photo['img_file'] ?? '');
                if ($thumb === '' && $original !== '') {
                    $thumb = dirname($original) . '/thumbs/t_' . basename($original);
                }
                $url = snap_route_url_raw('photo', ['slug' => $photo['img_slug'] ?? '']);
                $title = snap_escape_attr($photo['img_title'] ?? '');
                $active = (int)($photo['id'] ?? 0) === $current ? ' active' : '';
                $html .= '<a href="' . snap_escape_url($url) . '" class="htbs-filmstrip-item' . $active
                    . '" title="' . $title . '"><img src="' . snap_escape_url($base . ltrim($thumb, '/'))
                    . '" alt="' . $title . '" loading="lazy"></a>';
            }
            $html .= '</div>';
        }
    } elseif ($name === 'photo-navigation') {
        $comments = is_array($data['comments'] ?? null) ? $data['comments'] : [];
        $enabled = !array_key_exists('comments_enabled', $data) || !empty($data['comments_enabled']);
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $current = (string)($item['url'] ?? ($item['img_slug'] ?? ''));
        $destination = static fn(mixed $value): array => is_array($value) ? $value : [];
        // rel="prev"/"next" is standard HTML, and it is also how the hotkey
        // engine finds where the arrow keys should go. It used to read a
        // window.SNAP_DATA global that nothing has set since the pre-CMS
        // code, so arrow and spacebar navigation has been dead on every skin
        // for a long time. A link the page already renders cannot go stale
        // the way a parallel global does.
        $link = static function (array $target, string $label, string $title, string $current, string $rel = ''): string {
            $url = (string)($target['url'] ?? '');
            $slug = (string)($target['img_slug'] ?? '');
            if ($url === '' || ($current !== '' && ($url === $current || $slug === $current))) {
                return '<span class="dim">' . snap_escape_html($label) . '</span>';
            }
            return '<a href="' . snap_escape_url($url) . '"'
                . ($rel !== '' ? ' rel="' . snap_escape_attr($rel) . '"' : '')
                . ' title="' . snap_escape_attr($title) . '">' . snap_escape_html($label) . '</a>';
        };
        $html = '<div class="nav-links"><span class="left">'
            . $link($destination($data['next'] ?? []), '« NEXT', 'Next Entry', $current, 'next')
            . '<span class="sep">|</span>'
            . $link($destination($data['first'] ?? []), 'FIRST', 'Jump to First Entry', $current)
            . '</span><span class="sep">|</span><span class="center"><a href="#" id="show-details">INFO</a>';
        if ($enabled) $html .= '<span class="sep">|</span><a href="#" id="show-comments">COMMENTS (' . count($comments) . ')</a>';
        $html .= '</span><span class="sep">|</span><span class="right">'
            . $link($destination($data['last'] ?? []), 'LAST', 'Jump to Latest Entry', $current)
            . '<span class="sep">|</span>'
            . $link($destination($data['previous'] ?? []), 'PREV »', 'Previous Entry', $current, 'prev')
            . '</span></div>';
    } elseif ($name === 'image') {
        $class = trim((string)($data['class'] ?? ''));
        $lightboxSource = trim((string)($data['attributes']['data-lightbox-src'] ?? ''));
        $width = filter_var($data['attributes']['data-w'] ?? null, FILTER_VALIDATE_INT);
        $height = filter_var($data['attributes']['data-h'] ?? null, FILTER_VALIDATE_INT);
        // SS-1386: the smaller m_ candidate, READ rather than passed. Every
        // skin already calls this component with a url and an alt; adding an
        // argument would mean editing, bumping, repackaging and reinstalling
        // about thirty skins, which OPAUDIT 025 records the result of. The
        // runtime prepares a map keyed by this same url, and a photograph with
        // no m_ derivative is absent from it, so this is '' and the tag is
        // exactly what it was before. COMPUTES NOTHING: it looks up a string.
        $display = $data['post_display'] ?? [];
        $srcset = $display['srcset'] ?? (empty($data['original_only']) && function_exists('snap_image_srcset')
            ? snap_image_srcset((string)($data['url'] ?? '')) : '');
        $html = '<img' . ($class !== '' ? ' class="' . snap_escape_attr($class) . '"' : '') . ' src="' . snap_escape_url($data['url'] ?? '') . '" alt="'
            . snap_escape_attr($data['alt'] ?? '') . '"'
            . ($srcset !== '' ? ' srcset="' . snap_escape_attr($srcset) . '" sizes="'
                . snap_escape_attr($display['sizes'] ?? (defined('SNAPSMACK_GRID_IMAGE_SIZES')
                    ? SNAPSMACK_GRID_IMAGE_SIZES : '100vw')) . '"' : '')
            . ($lightboxSource !== '' ? ' data-lightbox-src="' . snap_escape_url($lightboxSource) . '"' : '')
            . (($data['attributes']['data-pg-lightbox'] ?? false) === true ? ' data-pg-lightbox draggable="false"' : '')
            . ($width !== false && $width > 0 ? ' data-w="' . $width . '"' : '')
            . ($height !== false && $height > 0 ? ' data-h="' . $height . '"' : '')
            . ' loading="lazy">';
    } elseif ($name === 'comments') {
        // The real comment system -- thread, form, guest fields, likes,
        // reactions, moderation state, fediverse replies -- is
        // core/community-component.php, rendered on the CMS side of the
        // boundary and read here from snap_community_block().
        //
        // It is read rather than passed as $data on purpose. Every skin
        // already calls this component where its own stylesheet puts
        // comments, so reading it here restores the feature in all 26 of
        // them with no change to any skin -- and therefore no manifest bump,
        // no repackaging, and no per-site skin update. A CMS deploy is the
        // whole delivery. The rails matter (OPAUDIT 025): a fix that needed
        // 26 skin packages installed would have reached almost nobody.
        //
        // The list below is the fallback when there is no community block:
        // comments switched off for the site or the post, or the community
        // migration not yet run. Author and text, which is all it ever was.
        $community = snap_community_block();
        if ($community !== null) return $community;
        $html = '<ol class="snap-comments">';
        foreach (($data['items'] ?? []) as $comment) {
            if (!is_array($comment)) continue;
            $html .= '<li><strong>' . snap_escape_html($comment['author'] ?? $comment['comment_author'] ?? '') . '</strong><p>'
                . nl2br(snap_escape_html($comment['text'] ?? $comment['comment_text'] ?? ''), false) . '</p></li>';
        }
        $html .= '</ol>';
    } elseif ($name === 'archive-thumb') {
        // One thumbnail in a thumbs-view archive. It exists because a skin may
        // not compute: the aspect ratio, the clamp and the portrait test are
        // arithmetic, and the strict boundary keeps arithmetic in the CMS.
        // ONYX's layout was rejected by the security gate for doing exactly
        // that, which is the gate working. The class prefix is the skin's
        // (fsog, pfd), bounded to letters and dashes.
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $prefix = preg_match('/^[a-z][a-z0-9-]{0,15}$/', (string)($data['prefix'] ?? ''))
            ? (string)$data['prefix'] : 'archive';
        $url = snap_escape_url($item['url'] ?? snap_route_url('photo', ['slug' => $item['img_slug'] ?? '']));
        $title = (string)($item['img_title'] ?? $item['title'] ?? $item['name'] ?? '');
        // Honours THUMB STYLE instead of taking the aspect thumb whatever
        // the owner picked. ONYX renders through this component, so ONYX
        // ignored the setting as well -- a third affected skin, in core's own
        // lane. The prepared field from the view is preferred, so the choice
        // is made in exactly one place; the fallback is here for the callers
        // that build an item array themselves. Default 'cropped' leaves ONYX
        // exactly as it was unless the owner picks square. SS-1043.
        $style = ((string)($data['thumb_style'] ?? $item['thumb_style'] ?? 'cropped')) === 'square'
            ? 'square' : 'cropped';
        $thumb = (string)($item['thumb_url'] ?? '');
        if ($thumb === '') {
            $thumb = $style === 'square'
                ? (string)($item['img_thumb_square'] ?? $item['img_thumb_aspect'] ?? $item['img_file'] ?? '')
                : (string)($item['img_thumb_aspect'] ?? $item['img_thumb_square'] ?? $item['img_file'] ?? '');
        }
        $w = max(1, (int)($item['img_width'] ?? 1));
        $h = max(1, (int)($item['img_height'] ?? 1));
        // Square means square. Clamping the natural ratio to 2/3..3/2 is the
        // right answer for the aspect style and the wrong one for a 1:1 tile,
        // which is the visible half of the setting.
        $ratio = $style === 'square' ? 1.0 : max(2 / 3, min(3 / 2, $w / $h));
        $html = '<a class="' . $prefix . '-archive-item" href="' . $url
            . '" title="' . snap_escape_attr($title) . '">';
        if ($thumb !== '') {
            $html .= '<div class="' . $prefix . '-thumb' . ($ratio < 1 ? ' ' . $prefix . '-thumb-portrait' : '')
                . '" style="aspect-ratio:' . snap_escape_attr((string)round($ratio, 4)) . '">'
                . (string)snap_render_component('image', [
                    'url' => $thumb, 'alt' => $item['img_alt'] ?? $title])
                . '</div>';
        }
        $html .= '<div class="' . $prefix . '-archive-title">' . snap_escape_html($title) . '</div></a>';
    } elseif ($name === 'static-page') {
        // The markup page.php emitted before this moved into the CMS, tag for
        // tag and class for class. Moving code out of the skins was supposed
        // to change WHERE it lives, not what it produces; my first version
        // invented its own wrapper and classes and every difference cost Sean
        // something real:
        //
        //   static-transmission belongs on <body>. I put it on this element,
        //   and IMPACT PRINTER styles it as a fixed-height scrolling panel --
        //   so the About page got a scrollbar down the middle of the page.
        //   snap_body_class() gives it back to the body where it belongs.
        //
        //   page-hero--full|medium|small and --left|right|center and
        //   --shadow are what float the photograph beside the text. I emitted
        //   a bare "page-hero", so the columns collapsed into one. The runtime
        //   has bounded these three fields all along; I simply never read them.
        //
        //   <div class="description">, not a <main>, and no e-content: the
        //   skins' rules are written against the original.
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $title = (string)($item['title'] ?? $data['page_title'] ?? '');
        $body = $item['content'] ?? $item['description'] ?? $data['rendered_content'] ?? '';
        $hero = trim((string)($item['image_asset'] ?? ''));
        $base = defined('BASE_URL') ? (string)BASE_URL : '/';

        $html = '<div class="static-content">'
            . '<h1 class="static-page-title">' . snap_escape_html($title) . '</h1>';

        $html .= snap_page_hero_html($item, $title);

        $rendered = snap_render_html($body);
        if (trim(strip_tags($rendered)) === '' && !str_contains($rendered, '<img')) {
            $rendered = "<p class='dim'>No content signal found for this sector.</p>";
        }
        $html .= '<div class="description">' . $rendered . '</div></div>';
    } elseif ($name === 'post-cover') {
        // A SMACKTALK post's cover, "ALSO SHOW THIS IMAGE AT THE TOP OF THE
        // POST" (SS-1760). MOVED from the v0.7.772D ALFRED, STANLEY and
        // WRITING WITH IMPACT preloads, which each printed exactly this figure
        // and differed only in the aspect (their manifest cover_aspect) and
        // WWI's extra frame class. A strict skin cannot compute the generated
        // object-position / scale style, so the figure lives here and the
        // controller hands over the inputs: post.show_featured_image,
        // post.cover_url, post.cover_aspect, post.cover_pos_x/y, post.cover_zoom.
        // Prints nothing when the box is unticked or there is no cover.
        $html = snap_post_cover_html(
            is_array($data['post'] ?? null) ? $data['post'] : [],
            (string)($data['class'] ?? '')
        );
    } elseif ($name === 'page-hero') {
        // The About page photograph, on its own, for the skins that render
        // their own static-page markup instead of calling 'static-page'.
        //
        // Thirteen of them printed a title and a body and dropped the
        // photograph entirely, and two more -- GAME ON and SLICKR -- printed
        // image_asset exactly as stored. A skin cannot do better unaided. The
        // template policy in skin-security-policy.php allows eight functions
        // and snap_page_hero_html() is not one of them; it allows neither
        // BASE_URL nor string concatenation, so a skin cannot turn the stored
        // relative path ('media_assets/about-hero.jpg') into an absolute URL
        // either. Left relative the browser resolves it against whatever page
        // it is on: right at /about, wrong the moment that address gains a
        // trailing slash or another path segment. Every other skin emits an
        // absolute URL, so this was one shape out of step with sixteen.
        //
        // So the hero gets a component. One allowlisted call per skin, and
        // the URL and the size/align/shadow bounding stay in the one function
        // that has always done them.
        //
        // 'prefix' is for a skin that already styles its own hero classes.
        // GAME ON has .go-page-hero and five modifiers in its stylesheet and
        // emitted a <figure>; handing it the shared markup would have left
        // those rules dead and quietly restyled its About page. It keeps its
        // own shape and gets the absolute URL and the bounding.
        $item = is_array($data['item'] ?? null) ? $data['item'] : [];
        $title = (string)($data['title'] ?? '');
        $prefix = (string)($data['prefix'] ?? '');
        if ($prefix === '') {
            $html = snap_page_hero_html($item, $title);
        } elseif (in_array($prefix, ['go'], true)) {
            $hero = trim((string)($item['image_asset'] ?? ''));
            if ($hero !== '') {
                if ($title === '') $title = (string)($item['title'] ?? '');
                $base = defined('BASE_URL') ? (string)BASE_URL : '/';
                $size = in_array(($item['image_size'] ?? ''), ['medium', 'small'], true)
                    ? (string)$item['image_size'] : 'full';
                $align = in_array(($item['image_align'] ?? ''), ['left', 'right'], true)
                    ? (string)$item['image_align'] : 'center';
                $html = '<figure class="' . $prefix . '-page-hero ' . $prefix . '-page-hero--' . $size
                    . ' ' . $prefix . '-page-hero--' . $align
                    . (!empty($item['image_shadow']) ? ' ' . $prefix . '-page-hero--shadow' : '') . '">'
                    . '<img src="' . snap_escape_url(rtrim($base, '/') . '/' . ltrim($hero, '/'))
                    . '" alt="' . snap_escape_attr($title) . '"></figure>';
            }
        }
    } elseif ($name === 'search-summary') {
        $term = trim((string)($data['term'] ?? ''));
        if ($term !== '') {
            $posts = is_array($data['posts'] ?? null) ? $data['posts'] : [];
            $photoCount = count(is_array($data['tiles'] ?? null) ? $data['tiles'] : []);
            $html = '<section class="ss-search-summary"><h1>Search results for &ldquo;'
                . snap_escape_html($term) . '&rdquo;</h1>';
            if (!$posts && $photoCount === 0) $html .= '<p>No results found.</p>';
            if ($posts) {
                $html .= '<h2>Posts</h2><ul>';
                foreach ($posts as $post) {
                    $html .= '<li><a href="' . snap_escape_url((string)($post['url'] ?? '')) . '">'
                        . snap_escape_html((string)($post['title'] ?? '')) . '</a></li>';
                }
                $html .= '</ul>';
            }
            if ($photoCount > 0) $html .= '<h2>Photographs</h2>';
            $html .= '</section>';
        }
    } elseif ($name === 'search-results') {
        // SS-1409. THE WHOLE SEARCH RESULT, for every skin, in one place.
        //
        // Sean searched "drumheller" on fauxlaroid.fyi and got "Not found",
        // on a site whose caption says "...in Drumheller." Nothing was wrong
        // with the query: core/public-repository.php::search() already reads
        // img_title, img_description, img_alt, the tag slug, album and
        // category names, and the Instagram importer writes the caption into
        // img_description and the hashtags into snap_tags. The rows matched.
        // INSTANT CAMERA's layout simply had no branch for kind='search', so
        // every search on it fell through to the catch-all and printed "Not
        // found" -- for every term, on 16 of the 30 skins.
        //
        // THE SECOND FAULT, which is why this is a component and not a line
        // of markup copied 16 times: the skins that DID render a search
        // printed the title and nothing else. An imported Instagram
        // photograph has an EMPTY img_title, so even where search worked it
        // returned a list of blank, unclickable headings. The caption
        // fallback below is the fix for that, and it has to be in one place
        // or the next skin repeats it.
        $results = is_array($data['results'] ?? null) ? $data['results'] : [];
        $photographs = is_array($results['photographs'] ?? null) ? $results['photographs'] : [];
        $posts = is_array($results['posts'] ?? null) ? $results['posts'] : [];
        $term = trim((string)($data['query'] ?? ''));
        $prefix = preg_match('/^[a-z][a-z0-9-]{0,15}$/', (string)($data['prefix'] ?? ''))
            ? (string)$data['prefix'] : 'ss';
        $heading = trim((string)($data['page_title'] ?? ''));
        // THE SKIN'S OWN PHOTOGRAPH TILES, ASKED FOR, NOT ASSUMED (SS-2087).
        // A skin may ask for its tile class on each photograph, the prepared
        // like heart inside it, and data-music-ring on the grid (the music
        // engine lights any box marked so). Nothing changes for a skin that
        // does not ask. tile_class is one bounded class token.
        $tileClass = preg_match('/^[a-z][a-z0-9-]{0,31}$/', (string)($data['tile_class'] ?? ''))
            ? ' ' . (string)$data['tile_class'] : '';
        $tileLike = !empty($data['tile_like']);
        $ringAttr = !empty($data['ring']) ? ' data-music-ring' : '';
        // A LABEL FOR A ROW THAT HAS NO TITLE. Plain text only: the caption is
        // owner HTML and this is an <h2>, not a body.
        $label = static function (array $row): string {
            foreach (['img_title', 'title'] as $key) {
                $value = trim((string)($row[$key] ?? ''));
                if ($value !== '') return $value;
            }
            foreach (['img_description', 'description', 'img_alt'] as $key) {
                $text = trim(preg_replace('/\s+/', ' ',
                    (string)strip_tags((string)($row[$key] ?? ''))) ?? '');
                if ($text === '') continue;
                $cut = function_exists('mb_substr') ? mb_substr($text, 0, 90) : substr($text, 0, 90);
                $long = function_exists('mb_strlen') ? mb_strlen($text) > 90 : strlen($text) > 90;
                return $long ? rtrim($cut) . '…' : $cut;
            }
            return '';
        };
        $html = '<section class="' . $prefix . '-search-results search-results">';
        $html .= '<h1 class="search-results-title">'
            . snap_escape_html($heading !== '' ? $heading
                : ($term === '' ? 'Search' : 'Search results for “' . $term . '”'))
            . '</h1>';
        if (!$photographs && !$posts) {
            $html .= '<p class="search-results-empty">'
                . snap_escape_html($term === ''
                    ? 'Type something to search.'
                    : 'Nothing matched “' . $term . '”.')
                . '</p>';
        }
        if ($photographs) {
            $html .= '<div class="' . $prefix . '-search-grid search-results-grid public-grid archive-grid"' . $ringAttr . '>';
            foreach ($photographs as $row) {
                if (!is_array($row)) continue;
                $slug = trim((string)($row['img_slug'] ?? ''));
                if ($slug === '') continue;
                $text = $label($row);
                $thumb = (string)($row['img_thumb_aspect'] ?? $row['img_thumb_square'] ?? $row['img_file'] ?? '');
                $likeHost = $tileLike && trim((string)($row['tile_like'] ?? '')) !== '' ? ' ss-tile-like-host' : '';
                $html .= '<article class="' . $prefix . '-search-result search-result search-result--photograph' . $tileClass . $likeHost . '">'
                    . '<a class="' . $prefix . '-search-link search-result-link" href="'
                    . snap_route_url('photo', ['slug' => $slug]) . '" title="'
                    . snap_escape_attr($text) . '">';
                if ($thumb !== '') {
                    $html .= (string)snap_render_component('image', [
                        'url' => $thumb,
                        'alt' => $row['img_alt'] ?? $text,
                    ]);
                }
                $html .= '<h2 class="search-result-title">' . snap_escape_html($text) . '</h2>'
                    . '</a>' . ($tileLike ? (string)snap_render_component('tile-like', ['item' => $row]) : '') . '</article>';
            }
            $html .= '</div>';
        }
        if ($posts) {
            $html .= '<ul class="' . $prefix . '-search-posts search-results-posts">';
            foreach ($posts as $row) {
                if (!is_array($row)) continue;
                $slug = trim((string)($row['slug'] ?? ''));
                if ($slug === '') continue;
                $html .= '<li class="search-result search-result--post"><a class="search-result-link" href="'
                    . snap_route_url('post', ['slug' => $slug]) . '">'
                    . snap_escape_html($label($row)) . '</a></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</section>';
    } elseif ($name === 'blogroll') {
        // The markup blogroll.php has always emitted, class for class. The
        // skins already style .blogroll-canvas, .blogroll-category-block,
        // .blogroll-category-heading, .blogroll-grid, .blogroll-peer,
        // -peer-name, -peer-desc and -peer-url, and five manifest controls
        // target those names -- Column Layout, Content Max Width, Column
        // Gutter, Show Peer Description, Show Peer URL. Inventing different
        // names would have left every one of those controls doing nothing,
        // which is exactly how the About page lost its photograph frame.
        // blogroll.php wrapped all of this in <div class="blogroll-canvas">
        // with the heading inside it. I left the canvas out and let each skin
        // supply its own wrapper, so on IMPACT PRINTER the peers ran the full
        // width of the window while the masthead and the menu stayed inside
        // their column. The canvas is what holds it to the content width.
        $groups = is_array($data['groups'] ?? null) ? $data['groups'] : [];
        // The canvas only. blogroll.php also put the <h1> inside it, but
        // twenty-six skins render their own heading before calling this, and
        // emitting one here would give every one of them two. The canvas is
        // the part that was missing and the part that holds the width.
        $html = '<div class="blogroll-canvas">';
        foreach ($groups as $group) {
            if (!is_array($group)) continue;
            $items = is_array($group['items'] ?? null) ? $group['items'] : [];
            $peers = '';
            foreach ($items as $peer) {
                if (!is_array($peer)) continue;
                $url = snap_escape_url($peer['url'] ?? '');
                if ($url === '') continue;
                $peers .= '<div class="blogroll-peer"><div class="blogroll-peer-name">'
                    . '<a href="' . $url . '" target="_blank" rel="noopener noreferrer">'
                    . snap_escape_html($peer['name'] ?? $peer['url'] ?? '') . '</a></div>';
                // Always emitted, empty or not: blogroll.php did, and the
                // skins' spacing is measured from it being there.
                $peers .= '<p class="blogroll-peer-desc">'
                    . snap_escape_html(trim((string)($peer['description'] ?? ''))) . '</p>';
                $peers .= '<a class="blogroll-peer-url dim" href="' . $url
                    . '" target="_blank" rel="noopener noreferrer">'
                    . snap_escape_html($peer['url'] ?? '') . '</a></div>';
            }
            if ($peers === '') continue;
            $label = trim((string)($group['label'] ?? ''));
            $html .= '<div class="blogroll-category-block">';
            if ($label !== '') {
                // blogroll.php uppercased this in PHP. I thought that was
                // presentation leaking into the CMS and stopped doing it --
                // but the job here is to emit what the skins were written
                // against, not to improve it. Restored.
                $html .= '<h2 class="blogroll-category-heading">'
                    . snap_escape_html(strtoupper($label)) . '</h2>';
            }
            $html .= '<div class="blogroll-grid">' . $peers . '</div></div>';
            $rendered = true;
        }
        // blogroll.php's empty state, and the canvas has to be closed.
        if (empty($rendered)) {
            $html .= '<p class="dim">The network is currently offline. No peers found.</p>';
        }
        $html .= '</div>';
    } elseif ($name === 'post-meta') {
        // "Posted in <category> in <album> | N Comments", centred under a post
        // in the classic blog manner (Sean, PM 13719). The data is
        // snapsmack_smacktalk_post_meta(); any part a post lacks is left out,
        // and with nothing to say nothing is printed.
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $links = static function ($items): string {
            $out = [];
            foreach ((array)$items as $item) {
                if (!is_array($item) || trim((string)($item['label'] ?? '')) === '') continue;
                // The name's crossover reference, when the response carries one.
                $ref = trim((string)($item['ref'] ?? ''));
                $out[] = '<a href="' . snap_escape_url($item['url'] ?? '') . '"'
                    . ($ref !== '' ? ' data-ref="' . snap_escape_attr($ref) . '"' : '') . '>' . snap_escape_html($item['label']) . '</a>';
            }
            return implode(', ', $out);
        };
        $cats = $links($meta['categories'] ?? []);
        $albums = $links($meta['albums'] ?? []);
        $parts = [];
        if ($cats !== '' || $albums !== '') {
            $parts[] = 'Posted in ' . ($cats !== '' ? $cats . ($albums !== '' ? ' in ' . $albums : '') : $albums);
        }
        if (!empty($meta['comments_enabled']) && trim((string)($meta['comments_label'] ?? '')) !== '') {
            $parts[] = '<a href="' . snap_escape_url($meta['comments_url'] ?? '') . '">'
                . snap_escape_html($meta['comments_label']) . '</a>';
        }
        $html = $parts ? '<p class="post-meta">' . implode(' <span class="sep">|</span> ', $parts) . '</p>' : '';
    } elseif ($name === 'footer') {
        $footer = is_array($data['footer'] ?? null) ? $data['footer'] : [];
        $parts = [];
        $partSlots = [];   // which footer setting each part came from, for the credit-lines arrangement
        foreach (($footer['slots'] ?? []) as $slot) {
            if (!is_array($slot)) continue;
            $before = count($parts);
            switch ((string)($slot['kind'] ?? '')) {
                case 'copyright':
                    $siteRef = trim((string)($slot['site_name_ref'] ?? ''));
                    $parts[] = '&copy; ' . snap_escape_html($slot['year'] ?? '') . ' <a class="p-name u-url footer-link" href="' . snap_route_url('home') . '"'
                        . ($siteRef !== '' ? ' data-ref="' . snap_escape_attr($siteRef) . '"' : '') . '>' . snap_escape_html($slot['site_name'] ?? '') . '</a>';
                    break;
                case 'email':
                    // SAME TREATMENT AS core/footer.php:48, which is the point.
                    //
                    // The strict rail printed the address straight into the
                    // markup while the classic footer reversed it and let
                    // .reverse-email in assets/css/public-base.css turn it
                    // back the right way round for a reader. So the same
                    // footer_slot_email setting left an owner's address
                    // harvestable on a strict skin and obfuscated on a classic
                    // one, decided by which skin they happened to pick.
                    //
                    // It is weak protection either way -- it stops a naive
                    // scraper reading the page text and nothing cleverer --
                    // but one rail having it and the other not is not a
                    // decision anybody made. mccormickphotography.com is a
                    // strict ALFRED site, so this is the rail Sean's own
                    // address is on.
                    //
                    // The href is NOT reversed: a mailto must still work when
                    // clicked. Only the visible text is, exactly as the
                    // classic footer does it.
                    $email = trim((string)($slot['email'] ?? ''));
                    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $parts[] = 'EMAIL: <a class="footer-link" href="mailto:'
                            . snap_escape_attr($email) . '">'
                            . '<span class="reverse-email">'
                            . snap_escape_html(strrev($email))
                            . '</span></a>';
                    }
                    break;
                case 'theme':
                    $themeName = trim((string)($slot['name'] ?? ''));
                    if ($themeName !== '') {
                        $name = snap_escape_html($themeName);
                        if (!empty($slot['crossover_other'])) {
                            // Keep the older cached engine working until its asset is refreshed.
                            $legacyCredit = isset($footer['crossover']['selector']) ? ' data-stanley-theme-credit' : '';
                            $name = '<span' . $legacyCredit
                                . ' data-ss-crossover-classic="' . snap_escape_attr($slot['crossover_classic'] ?? '')
                                . '" data-ss-crossover-other="' . snap_escape_attr($slot['crossover_other']) . '">'
                                . $name . '</span>';
                        }
                        $parts[] = 'THEME: ' . $name;
                    }
                    break;
                case 'powered':
                    $parts[] = 'POWERED BY <a class="footer-link" href="https://snapsmack.ca" target="_blank" rel="nofollow noopener">SNAPSMACK</a> ' . snap_escape_html($slot['version'] ?? '');
                    break;
                case 'link':
                    $parts[] = '<a class="footer-link" href="' . snap_escape_url($slot['url'] ?? '') . '">' . snap_escape_html($slot['label'] ?? '') . '</a>';
                    break;
                case 'text': $parts[] = snap_escape_html($slot['text'] ?? ''); break;
            }
            if (count($parts) > $before) {
                $partSlots[] = ['slot' => (string)($slot['slot'] ?? ''), 'kind' => (string)($slot['kind'] ?? ''),
                    'html' => $parts[count($parts) - 1], 'version' => (string)($slot['version'] ?? ''),
                    'url' => (string)($slot['url'] ?? '')];
            }
        }
        // The hidden h-card core/footer.php published. It is how a fediverse or
        // IndieWeb reader learns whose site this is, and every strict skin lost
        // it when the footer stopped being rendered by that file.
        $card = '';
        $name = trim((string)($footer['site_name'] ?? ''));
        if ($name !== '') {
            $card = '<span class="h-card snapsmack-indieweb-properties" hidden aria-hidden="true">'
                . '<data class="p-name" value="' . snap_escape_attr($name) . '"></data>'
                . '<a class="u-url" href="' . snap_escape_url($footer['site_url'] ?? '') . '"></a>';
            $note = trim((string)($footer['site_note'] ?? ''));
            if ($note !== '') $card .= '<data class="p-note" value="' . snap_escape_attr($note) . '"></data>';
            $card .= '</span>';
        }
        if (!empty($footer['crossover'])) {
            $config = json_encode($footer['crossover'], JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_string($config)) {
                $card .= '<span hidden data-ss-crossover-config="' . snap_escape_attr($config) . '"></span>';
            }
        }
        if ((string)($data['arrangement'] ?? '') === 'credit-lines') {
            // THE CREDIT LINES: the same footer, set as two centred lines in
            // the manner of a classic blog footer, so a skin that wants that
            // look does not print the footer twice (STANLEY 0.3.4 did: its
            // own "proudly powered by" and "Entries (RSS)" lines sat above
            // this footer's POWERED BY and RSS. Sean's ruling, PM 13719/13720).
            // Built from the SAME slots, so every footer setting still works
            // -- copyright holder, each slot on, off or custom, the privacy
            // link -- and from the same per-slot markup above, so the email
            // treatment and the h-card are identical.
            //   line 1: copyright · {site} is proudly powered by SNAPSMACK {version}
            //   line 2: Entries (RSS). · EMAIL · THEME · privacy
            $site = trim((string)($footer['site_name'] ?? ''));
            $line1 = $line2 = [];
            foreach ($partSlots as $p) {
                if ($p['slot'] === 'copyright') {
                    $line1[] = $p['html'];
                } elseif ($p['slot'] === 'powered') {
                    $line1[] = $p['kind'] === 'powered'
                        ? (trim((string)($footer['site_name_ref'] ?? '')) !== ''
                            ? '<span data-ref="' . snap_escape_attr($footer['site_name_ref']) . '">' . snap_escape_html($site) . '</span>'
                            : snap_escape_html($site)) . ' is proudly powered by <a class="footer-link" href="https://snapsmack.ca" target="_blank" rel="nofollow noopener">SNAPSMACK</a>'
                          . ($p['version'] !== '' ? ' ' . snap_escape_html($p['version']) : '')
                        : $p['html'];
                } elseif ($p['slot'] === 'rss') {
                    // First on its line, as the classic footer has it. SnapSmack
                    // has no comments feed, so none is named (PM 13720).
                    array_unshift($line2, '<a class="footer-link" href="' . snap_escape_url($p['url']) . '">Entries (RSS)</a>.');
                } else {
                    $line2[] = $p['html'];
                }
            }
            $lines = array_values(array_filter([implode(' &middot; ', $line1), implode(' &middot; ', $line2)],
                static fn(string $line): bool => $line !== ''));
            // footer-metadata-bar kept: it marks the real shared footer, which
            // the every-skin regression requires on every page.
            $html = $card . '<div class="footer-metadata-bar footer-credit"><p>' . implode('<br>', $lines) . '</p></div>';
        } else {
            $html = $card . '<div class="footer-metadata-bar"><p>' . implode(' <span class="sep">|</span> ', $parts) . '</p></div>';
        }
    }
    return SnapTrustedHtml::__snapsmackCmsOnly($html);
}
// ===== SNAPSMACK EOF =====
