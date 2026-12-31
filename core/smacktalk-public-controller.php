<?php
/**
 * SNAPSMACK_EOF_HEADER — last non-empty line: // ===== SNAPSMACK EOF =====
 * SNAPSMACK - Public SMACKTALK Controller
 *
 * Owns request interpretation, publication policy, data access and derived
 * display data. Skins receive the returned view only; they never receive PDO
 * or inspect request globals themselves.
 */

require_once __DIR__ . '/parser.php';
require_once __DIR__ . '/public-repository.php';
require_once __DIR__ . '/public-route-aliases.php';

function snapsmack_smacktalk_request(PDO $pdo, array $settings, array $request,
                                     array $skin_manifest = []): array
{
    $base = defined('BASE_URL') ? BASE_URL : '/';
    $view = trim((string)($request['view'] ?? ''));
    $post_slug = trim((string)($request['post_slug'] ?? ''));
    $post_id = max(0, (int)($request['post_id'] ?? 0));
    $page_slug = trim((string)($request['page_slug'] ?? ''));
    $requested_slug = trim((string)($request['requested_slug'] ?? ''));
    $route_aliases = is_array($request['route_aliases'] ?? null) ? $request['route_aliases'] : [];

    // OWNER CONTENT WINS HERE TOO. Muse caught this in review and he was
    // right: the canonicalization below asks for the canonical archive slug,
    // and that answer depends on whether owner content owns the word
    // 'archive'. This function is reached straight from index.php and NEVER
    // goes through snapsmack_public_runtime(), which was the only place that
    // asked the question -- so on this path the answer defaulted to "nothing
    // in the way" and an old address could be sent to /archive, which on a
    // colliding site serves the OWNER'S PAGE. The archive would then be
    // reachable at no address at all.
    // That is the mirror image of the fault the guard was added to prevent,
    // and just as bad: neither the owner's page nor his archive may vanish.
    // Asked once here, with the handle this function already receives.
    $canonicalArchiveRequest = false;
    $archiveSlugTaken = snapsmack_public_archive_slug_taken($pdo);

    // The search form always emits the canonical archive path, even when
    // the owner has hidden or removed its menu entry (SS-1175).
    if ($requested_slug === snapsmack_public_canonical_slug(
            'archive', $route_aliases, 'archive', $archiveSlugTaken)
        && !($archiveSlugTaken && $requested_slug === 'archive')) {
        $view = 'archive';
        $requested_slug = '';
        $canonicalArchiveRequest = true;
    }

    // Public navigation uses readable paths. Query-string controller routes
    // remain accepted only as compatibility entrances and canonicalize once.
    if ($requested_slug !== '' && isset($route_aliases[$requested_slug])) {
        $view = (string)$route_aliases[$requested_slug];
        // AN OLD ADDRESS KEEPS WORKING AND ARRIVES AT THE CANONICAL ONE.
        // /archive-view and /images are real aliases and still resolve; they
        // now send the visitor on to /archive rather than being the
        // destination. Sean's requirement is that an old URL must NEVER 404,
        // and a 301 is how a bookmark, an old post and a federated reference
        // all keep working once the canonical form moves.
        //
        // LOOP-SAFE BY CONSTRUCTION, which this file has to care about: six
        // live sites answered /archive.php with an endless 301 in October. The
        // canonical slug is a FIXED POINT -- asking for the canonical returns
        // itself -- so this fires at most once, and on a default-label site
        // /archive is not an alias key at all, so it never enters this branch.
        //
        // ARCHIVE ONLY, DELIBERATELY. The same reasoning would redirect
        // /albums to a site's label-derived /galleries, which nobody asked
        // for and which would change four other views at a release tip. The
        // ruling was about the archive; the blast radius matches the ruling.
        if ($view === 'archive') {
            $_canonical = snapsmack_public_canonical_slug($view, $route_aliases, $view);
            if ($_canonical !== $requested_slug) {
                $target = rtrim($base, '/') . '/' . rawurlencode($_canonical);
                $query = [];
                if (!empty($request['category'])) $query['category'] = max(0, (int)$request['category']);
                if (!empty($request['album'])) $query['album'] = max(0, (int)$request['album']);
                if (SnapPublicRepository::monthRange((string)($request['month'] ?? '')) !== null) $query['month'] = (string)$request['month'];
                if (trim((string)($request['search'] ?? '')) !== '') $query['q'] = trim((string)$request['search']);
                if ($query) $target .= '?' . http_build_query($query);
                return ['handled' => true, 'redirect' => $target, 'redirect_status' => 301];
            }
        }
        $requested_slug = '';
    } elseif (!$canonicalArchiveRequest && $view !== '' && $requested_slug === '' && in_array($view, $route_aliases, true)) {
        $target = snapsmack_public_route_url($base, $route_aliases, $view, $view);
        $query = [];
        if ($view === 'diary' && (int)($request['page'] ?? 1) > 1) {
            $query['page'] = (int)$request['page'];
        }
        if ($view === 'archive') {
            if (!empty($request['category'])) $query['category'] = max(0, (int)$request['category']);
            if (!empty($request['album'])) $query['album'] = max(0, (int)$request['album']);
            if (SnapPublicRepository::monthRange((string)($request['month'] ?? '')) !== null) $query['month'] = (string)$request['month'];
                if (trim((string)($request['search'] ?? '')) !== '') $query['q'] = trim((string)$request['search']);
        }
        if ($query) $target .= '?' . http_build_query($query);
        return ['handled' => true, 'redirect' => $target, 'redirect_status' => 301];
    }

    // Old controller-style links remain valid, but they are no longer the
    // public address. Send browsers and crawlers to the readable root slug.
    if ($view === 'page' && $page_slug !== '') {
        return ['handled' => true, 'redirect' => snapsmack_smacktalk_slug_url($base, $page_slug), 'redirect_status' => 301];
    }
    if ($post_slug !== '' && $post_id === 0) {
        return ['handled' => true, 'redirect' => snapsmack_smacktalk_slug_url($base, $post_slug), 'redirect_status' => 301];
    }

    if ($view === 'categories' || $view === 'albums') {
        try {
            $repo = new SnapPublicRepository($pdo);
            $groups = $view === 'categories' ? $repo->publicCategories() : $repo->publicAlbums();
        } catch (Throwable $e) { $groups = []; }
        foreach ($groups as &$group) {
            $id = (int)($group['id'] ?? 0);
            $group['label'] = (string)($view === 'categories' ? ($group['cat_name'] ?? '') : ($group['album_name'] ?? ''));
            $group['description'] = (string)($group['album_description'] ?? '');
            $group['url'] = snapsmack_public_route_url($base, $route_aliases, 'archive', 'archive')
                . '?' . ($view === 'categories' ? 'category' : 'album') . '=' . $id;
            $group['cover_url'] = !empty($group['cover_path']) ? $base . ltrim((string)$group['cover_path'], '/') : '';
        }
        unset($group);
        return ['handled' => true, 'kind' => 'taxonomy', 'taxonomy' => $view,
            'page_title' => strtoupper($view), 'groups' => $groups];
    }

    if ($view === 'blogroll') {
        if (($settings['blogroll_enabled'] ?? '1') !== '1') {
            return ['handled' => true, 'redirect' => $base];
        }
        return ['handled' => true, 'kind' => 'blogroll', 'page_title' => 'BLOGROLL']
            + snapsmack_smacktalk_blogroll($pdo, $settings);
    }

    if ($view === 'diary') {
        return ['handled' => true, 'kind' => 'feed', 'page_title' => 'DIARY', 'is_diary' => true]
            + snapsmack_smacktalk_feed($pdo, $settings, $base, max(1, (int)($request['page'] ?? 1)));
    }

    if ($view === 'archive') {
        if (($settings['archive_layout'] ?? 'square') === 'none') {
            return ['handled' => true, 'redirect' => $base];
        }
        // The search box every SMACKTALK skin draws posts ?q= at this route and
        // nothing here had ever read it, so the archive answered every search
        // with the whole library.
        $archiveSearch = trim((string)($request['search'] ?? ''));
        $searchPosts = [];
        if ($archiveSearch !== '') {
            $searchPosts = (new SnapPublicRepository($pdo))->archiveSearchPosts($archiveSearch);
            foreach ($searchPosts as &$searchPost) {
                $searchPost['url'] = snapsmack_smacktalk_slug_url($base, (string)$searchPost['slug']);
            }
            unset($searchPost);
        }
        // SS-1211. A skin whose archive was always a wall of its POSTS (each
        // featured photograph linking to its post) says so in its manifest
        // with "archive_source": "featured-posts". Searching still answers
        // with the photograph matches and the writing list above, as before.
        $featuredPosts = $archiveSearch === ''
            && (string)($skin_manifest['archive_source'] ?? '') === 'featured-posts';
        $tileLayout = snapsmack_smacktalk_archive_tile_layout($settings);
        return ['handled' => true, 'kind' => 'archive',
            'page_title' => $archiveSearch === '' ? 'ARCHIVE' : 'SEARCH',
            'search_term' => $archiveSearch === '' ? null : $archiveSearch,
            'search_posts' => $searchPosts,
            'tile_layout' => $tileLayout,
            'tiles' => $featuredPosts
                ? snapsmack_smacktalk_featured_post_tiles($pdo, $base, $tileLayout,
                    max(0, (int)($request['category'] ?? 0)), max(0, (int)($request['album'] ?? 0)),
                    (string)($request['month'] ?? ''))
                : snapsmack_smacktalk_archive_tiles(
                    $pdo, $base, max(0, (int)($request['category'] ?? 0)), max(0, (int)($request['album'] ?? 0)),
                    $archiveSearch
                )];
    }

    // Pretty page URLs arrive as a requested path. Resolve an active CMS page
    // before treating that path as a post slug; pages and posts remain ordinary
    // canonical SnapSmack records, not skin-owned compatibility content.
    if ($requested_slug !== '' && $post_slug === '' && $post_id === 0) {
        try { $page = (new SnapPublicRepository($pdo))->activePageBySlug($requested_slug); }
        catch (Throwable $e) { $page = null; }
        if ($page) return ['handled' => true] + snapsmack_smacktalk_page($pdo, $requested_slug, $page);
    }

    $candidate_from_path = false;
    if ($post_slug === '' && $post_id === 0 && $requested_slug !== '') {
        $post_slug = $requested_slug;
        $candidate_from_path = true;
    }

    if ($post_slug !== '' || $post_id > 0) {
        $single = snapsmack_smacktalk_single($pdo, $settings, $base, $post_slug, $post_id,
                                            null, $skin_manifest);
        if ($single !== null) return ['handled' => true, 'kind' => 'single'] + $single;
        if (!$candidate_from_path || trim((string)($request['post_slug'] ?? '')) !== '' || $post_id > 0) {
            return ['handled' => true, 'kind' => 'not_found', 'page_title' => '404 — Not Found'];
        }
        return ['handled' => false];
    }

    if ($requested_slug !== '') return ['handled' => false];

    // SS-1409. A BARE ?q= AT THE ROOT WAS SILENTLY IGNORED. The PM asked what
    // a SMACKTALK skin does with one, and the answer was worse than the
    // "Not found" the photoblog skins give: it fell through to the branch
    // below and returned the ordinary landing feed. The visitor searched, got
    // the front page back, and nothing on screen said the term had been
    // dropped -- which reads as "everything matched" rather than as a search
    // that never ran. Only ?view=archive&q= was ever read (the handler above).
    // So a root search is sent to the address that answers it, carrying the
    // term. 302, not 301: a search result is not a permanent address.
    $_rootSearch = trim((string)($request['search'] ?? ''));
    if ($_rootSearch !== '') {
        return ['handled' => true, 'redirect_status' => 302,
            'redirect' => snapsmack_public_route_url($base, $route_aliases, 'archive', 'archive')
                . '?' . http_build_query(['q' => $_rootSearch])];
    }

    return ['handled' => true, 'kind' => 'feed']
        + snapsmack_smacktalk_feed($pdo, $settings, $base, max(1, (int)($request['page'] ?? 1)), $skin_manifest);
}

function snapsmack_smacktalk_slug_url(string $base, string $slug): string
{
    $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', trim($slug));
    return rtrim($base, '/') . '/' . rawurlencode($slug);
}

function snapsmack_smacktalk_page(PDO $pdo, string $slug, ?array $page = null): array
{
    try {
        $page = $page ?? (new SnapPublicRepository($pdo))->activePageBySlug($slug);
    } catch (Throwable $e) { $page = null; }
    if (!$page) return ['kind' => 'not_found', 'page_title' => '404 — Not Found'];

    $parser = new SnapSmack($pdo);
    // Prose that sits between two inline photographs arrives here as a loose
    // text node with no paragraph spacing of its own. The repair lives in
    // trusted-html.php and this road never called it. See
    // snap_wrap_bare_paragraphs() for what that cost.
    require_once __DIR__ . '/trusted-html.php';
    $rendered = snap_wrap_bare_paragraphs($parser->parseContent((string)($page['content'] ?? '')));
    $photo_count = snapsmack_smacktalk_photo_count($rendered);
    $plain = preg_replace('/\[[^\]]+\]/', ' ', (string)($page['content'] ?? ''));
    $plain = html_entity_decode(strip_tags((string)$plain), ENT_QUOTES | ENT_HTML5);
    preg_match_all('/[\p{L}\p{N}]+(?:[’\'\-][\p{L}\p{N}]+)*/u', $plain, $words);
    return [
        'kind' => 'page',
        'page_title' => (string)($page['title'] ?? ''),
        'item' => $page,
        'rendered_content' => $rendered,
        'publication_date' => (string)($page['created_at'] ?? ''),
        'photo_count' => $photo_count,
        'word_count' => count($words[0]),
    ];
}

/**
 * The photographs a SMACKTALK page or post shows: every rendered <img>, plus
 * the members of each mosaic, LESS decorative images (SS-1356).
 *
 * MOVED from the two copies in the page and post builders, unchanged except
 * for the decorative exclusion. [img:N|decorative] renders an <img> carrying
 * the class snap-decorative-img (core/parser.php; a class because
 * trusted-html strips data- attributes on img). It is a small mark, not a
 * photograph: it opens no lightbox and is no step in the viewer's sequence,
 * so the visible photo count must not include it either (Codex 13128: TILEZ
 * showed 2 for a page with one photograph).
 */
function snapsmack_smacktalk_photo_count(string $rendered): int
{
    $count = 0;
    if (preg_match_all('/<img\b[^>]*>/i', $rendered, $tags)) {
        foreach ($tags[0] as $tag) {
            if (preg_match('/\bclass\s*=\s*(?:"[^"]*\bsnap-decorative-img\b[^"]*"|\'[^\']*\bsnap-decorative-img\b[^\']*\')/i', $tag)) continue;
            $count++;
        }
    }
    if (preg_match_all('/\bdata-mosaic=(?:"([^"]*)"|\'([^\']*)\')/i', $rendered, $mosaics, PREG_SET_ORDER)) {
        foreach ($mosaics as $mosaic) {
            $json = html_entity_decode((string)($mosaic[1] !== '' ? $mosaic[1] : $mosaic[2]), ENT_QUOTES | ENT_HTML5);
            $items = json_decode($json, true);
            if (is_array($items)) $count += count($items);
        }
    }
    return $count;
}

function snapsmack_smacktalk_blogroll(PDO $pdo, array $settings = []): array
{
    // SS-1800: this builder grouped the blogroll with no order at all, so on
    // STANLEY and ALFRED the owner's own section stayed wherever its name fell
    // alphabetically. It now uses the one shared function: peers A to Z, the
    // owner's own fleet last.
    try {
        $rows = (new SnapPublicRepository($pdo))->blogrollPeers();
    } catch (Throwable $e) { $rows = []; }
    require_once __DIR__ . '/blogroll-groups.php';
    return ['blogroll_groups' => snapsmack_blogroll_groups($rows, $settings)];
}

function snapsmack_smacktalk_archive_tiles(PDO $pdo, string $base, int $categoryId = 0, int $albumId = 0, string $search = ''): array
{
    try {
        $images = (new SnapPublicRepository($pdo))->archivePhotographs(10000, 0, $categoryId, $albumId, $search);
    } catch (Throwable $e) { return []; }
    return snapsmack_smacktalk_photo_tiles($images, $base);
}

/** The archive tiles for photographs already fetched: the archive's, or one collection's. */
function snapsmack_smacktalk_photo_tiles(array $images, string $base): array
{
    $tiles = [];
    foreach ($images as $image) {
        $full = ltrim((string)($image['img_file'] ?? ''), '/');
        if ($full === '' || !is_file(dirname(__DIR__) . '/' . $full)) continue;
        $thumb = '';
        foreach ([$image['img_thumb_aspect'] ?? '', $image['img_thumb_square'] ?? '', $full] as $candidate) {
            $candidate = ltrim((string)$candidate, '/');
            if ($candidate !== '' && is_file(dirname(__DIR__) . '/' . $candidate)) {
                $thumb = $candidate;
                break;
            }
        }
        if ($thumb === '') continue;
        $tiles[] = ['image_id' => (int)($image['id'] ?? 0),
            'full' => $base . $full, 'thumb' => $base . $thumb,
            'title' => (string)($image['img_title'] ?? ''),
            'width' => max(1, (int)($image['img_width'] ?? 3)),
            'height' => max(1, (int)($image['img_height'] ?? 2))];
    }
    return $tiles;
}

/**
 * SS-1211. 'square' when the owner picked square, otherwise 'cropped' -- the
 * exact test STANLEY and WRITING WITH IMPACT made before 300fbff7.
 */
function snapsmack_smacktalk_archive_tile_layout(array $settings): string
{
    return (string)($settings['archive_layout'] ?? 'cropped') === 'square' ? 'square' : 'cropped';
}

/**
 * SS-1211. The post tiles STANLEY's and WRITING WITH IMPACT's preload.php
 * built until the strict-skin conversion (300fbff7^), moved here so a strict
 * layout only prints them. Same thumbnail preference (square layout takes the
 * square thumb first; otherwise aspect, then square, then the photograph),
 * same ratio (1 for square; the photograph's own shape clamped to 2:3..3:2
 * for cropped, 1 when the size is unknown), same link (the post).
 *
 * 'ratio' is a ready-to-print CSS number, so the layout writes it straight
 * into the generated aspect-ratio without a cast or a calculation of its own.
 */
function snapsmack_smacktalk_featured_post_tiles(PDO $pdo, string $base, string $layout,
                                                 int $categoryId = 0, int $albumId = 0, string $month = ''): array
{
    try {
        $posts = (new SnapPublicRepository($pdo))->archiveFeaturedPosts($categoryId, $albumId, $month);
    } catch (Throwable $e) { return []; }

    $tiles = [];
    foreach ($posts as $post) {
        if (!empty($post['cover_is_rotated'])) {
            $thumb = ltrim((string)$post['img_file'], '/');
        } elseif ($layout === 'square' && !empty($post['img_thumb_square'])) {
            $thumb = ltrim((string)$post['img_thumb_square'], '/');
        } elseif (!empty($post['img_thumb_aspect'])) {
            $thumb = ltrim((string)$post['img_thumb_aspect'], '/');
        } elseif (!empty($post['img_thumb_square'])) {
            $thumb = ltrim((string)$post['img_thumb_square'], '/');
        } else {
            $thumb = ltrim((string)($post['img_file'] ?? ''), '/');
        }
        if ($thumb === '') continue;

        $ratio = 1.0;
        if ($layout === 'cropped') {
            $w = (int)($post['img_width'] ?? 0);
            $h = (int)($post['img_height'] ?? 0);
            if ($w > 0 && $h > 0) $ratio = max(2 / 3, min(3 / 2, $w / $h));
        }

        $tiles[] = [
            'image_id' => (int)($post['featured_image_id'] ?? 0),
            'url' => snapsmack_smacktalk_slug_url($base, (string)($post['slug'] ?? '')),
            'full' => $base . ltrim((string)($post['img_file'] ?? ''), '/'),
            'thumb' => $base . $thumb,
            'title' => (string)($post['title'] ?? ''),
            'ratio' => number_format($ratio, 4, '.', ''),
            'width' => max(1, (int)($post['img_width'] ?? 1)),
            'height' => max(1, (int)($post['img_height'] ?? 1)),
        ];
    }
    return $tiles;
}

function snapsmack_smacktalk_single(PDO $pdo, array $settings, string $base, string $slug,
                                    int $id, ?array $previewPost = null,
                                    array $skin_manifest = [], ?array $previewMosaic = null): ?array
{
    try {
        $repository = new SnapPublicRepository($pdo);
        // Authenticated editor previews supply unsaved data internally. Public
        // request handling never forwards an override from request parameters.
        $post = $previewPost ?? ($slug !== '' ? $repository->postBySlug($slug, 'longform') : $repository->postById($id, 'longform'));
        if ($post && !empty($post['featured_image_id'])) {
            $post['featured_image_path'] = $repository->photographPathById((int)$post['featured_image_id']);
            require_once __DIR__ . '/longform-image-rotation.php';
            $rendition = snapsmack_longform_cover_rendition((string)($post['content'] ?? ''),
                (int)$post['featured_image_id'], (string)$post['featured_image_path'], dirname(__DIR__));
            if ($rendition !== null) $post['featured_image_path'] = $rendition['img_file'];
        }
    } catch (Throwable $e) { return null; }
    if (!$post) return null;

    // "ALSO SHOW THIS IMAGE AT THE TOP OF THE POST" (smack-post-long.php saves
    // show_featured_image). Until 300fbff7 (28 Sep) ALFRED, STANLEY and WRITING
    // WITH IMPACT each read it in their own layout:
    //   (int)($_alfred_post['show_featured_image'] ?? 1) === 1
    // The strict-skin conversion dropped that check and 0cc521d0 took the
    // column out of the public lookup (on purpose: an un-synced site must not
    // fatal), so the box has been saved and ignored ever since (room 11735).
    // Restored here, read the way the signature surfaces below are read: a
    // separate query carrying the visibility clause, tolerant of a missing
    // column. Unset or unreadable means 1, the column's own default and the
    // old layouts' default.
    //
    // The cover FRAMING travels with it. Those same layouts framed the cover
    // to the skin's manifest cover_aspect with the post's pan/zoom
    // (cover_pos_x / cover_pos_y / cover_zoom, set in the editor's cover
    // stage), and a strict skin cannot compute that style itself. So the
    // three values and the skin's aspect are handed over here, and the
    // 'post-cover' component prints the figure those layouts printed.
    $post['show_featured_image'] = 1;
    $post['cover_pos_x'] = 50; $post['cover_pos_y'] = 50; $post['cover_zoom'] = 100;
    $cover_source = [];
    if ($previewPost !== null) {
        $cover_source = $previewPost;
    } else {
        // One read per column group, each tolerant on its own: the flag and the
        // framing columns arrived at different times, and a site missing one
        // must not lose the other. 'description' (the excerpt, SS-1069) rides
        // the same tolerant read: postBySlug/postById do not select it.
        foreach (['show_featured_image', 'cover_pos_x, cover_pos_y, cover_zoom', 'description'] as $cover_cols) {
            try {
                $cov_q = $pdo->prepare("SELECT {$cover_cols} FROM snap_posts
                                        WHERE id=? AND status='published' AND created_at <= NOW()
                                        LIMIT 1");
                $cov_q->execute([(int)$post['id']]);
                $cov = $cov_q->fetch(PDO::FETCH_ASSOC);
                if (is_array($cov)) $cover_source = array_merge($cover_source, $cov);
            } catch (Throwable $e) {
                // Column(s) not there yet (schema-sync has not run): keep the defaults.
            }
        }
    }
    if (array_key_exists('show_featured_image', $cover_source) && $cover_source['show_featured_image'] !== null) {
        $post['show_featured_image'] = (int)$cover_source['show_featured_image'] === 1 ? 1 : 0;
    }
    foreach (['cover_pos_x' => [0, 100], 'cover_pos_y' => [0, 100], 'cover_zoom' => [100, 300]] as $cover_key => [$lo, $hi]) {
        if (isset($cover_source[$cover_key]) && is_numeric($cover_source[$cover_key])) {
            $post[$cover_key] = max($lo, min($hi, (int)$cover_source[$cover_key]));
        }
    }
    // SS-1069: the post's excerpt, resolved exactly as the feed resolves it
    // (its description, else its body), so a shared link to this post carries
    // the description written for sharing. Only the share card reads it here;
    // the skins print an excerpt in their feed, not on the post page.
    $post['excerpt'] = snapsmack_smacktalk_excerpt(
        (string)($cover_source['description'] ?? $post['description'] ?? ''),
        (string)($post['content'] ?? '')
    );
    // post_cover_aspect, when a skin declares it, is the shape of the cover on
    // the POST page; cover_aspect stays the shape of its cards and wall. TILEZ
    // is the case: its wall went native (d4e6b351) while its post cover was,
    // and is, 3:2 (67907ae4) -- one value could not describe both (Codex 11748).
    $aspect = strtolower(trim((string)(($skin_manifest['post_cover_aspect'] ?? '') !== ''
        ? $skin_manifest['post_cover_aspect'] : ($skin_manifest['cover_aspect'] ?? '1/1'))));
    $post['cover_aspect'] = preg_match('~^(native|[1-9][0-9]?/[1-9][0-9]?)$~', $aspect) ? $aspect : '1/1';
    $post['cover_url'] = !empty($post['featured_image_path'])
        ? $base . ltrim((string)$post['featured_image_path'], '/') : '';
    $coverSizes = $skin_manifest['features']['post_cover_sizes'] ?? '';
    if (is_string($coverSizes) && $coverSizes !== '' && !empty($post['show_featured_image'])
        && $post['cover_zoom'] === 100 && $previewPost === null && !empty($post['cover_url'])) {
        try { $cover = $repository->photographDisplaySourceById((int)$post['featured_image_id']); }
        catch (Throwable $e) { $cover = null; }
        if ($cover !== null && $cover['img_file'] === $post['featured_image_path']) {
            $shape = $post['cover_aspect'];
            $ratio = $shape === 'native' ? null : explode('/', $shape, 2);
            // In a wider source with object-fit: cover the rendered photo
            // extends beyond the frame. Keep its original, as with zoom.
            if ($ratio === null || (int)$cover['img_width'] * (int)$ratio[1]
                <= (int)$cover['img_height'] * (int)$ratio[0]) {
                require_once __DIR__ . '/image-srcset.php';
                $post['cover_display'] = snap_post_display_sources($cover, $coverSizes);
            }
        }
    }

    $previous = $next = null;
    $categories = $albums = [];
    $signature = null;
    $author = trim((string)($settings['site_author'] ?? ''));
    try {
        $previous = $repository->adjacentPosts((int)$post['id'], 'longform', false);
        $next = $repository->adjacentPosts((int)$post['id'], 'longform', true);
        foreach (['previous' => &$previous, 'next' => &$next] as &$adjacent) {
            if (is_array($adjacent) && !empty($adjacent['slug'])) {
                $adjacent['url'] = snapsmack_smacktalk_slug_url($base, (string)$adjacent['slug']);
            }
        }
        unset($adjacent);
        $stmt = $pdo->prepare("SELECT c.cat_name FROM snap_post_cat_map m JOIN snap_categories c ON c.id=m.cat_id WHERE m.post_id=? ORDER BY c.cat_name");
        $stmt->execute([(int)$post['id']]); $categories = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt = $pdo->prepare("SELECT a.album_name FROM snap_post_album_map m JOIN snap_albums a ON a.id=m.album_id WHERE m.post_id=? ORDER BY a.album_name");
        $stmt->execute([(int)$post['id']]); $albums = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($post['user_id'])) {
            $stmt = $pdo->prepare("SELECT COALESCE(NULLIF(display_name,''),username) FROM snap_users WHERE id=? LIMIT 1");
            $stmt->execute([(int)$post['user_id']]);
            $author = trim((string)($stmt->fetchColumn() ?: $author));
        }
        // THE SIGNATURE, THROUGH THE CONTRACT. The two surface columns are read
        // HERE rather than added to the repository's SELECT on purpose: a core
        // update can reach a site before schema-sync has added them, and a
        // SELECT naming a missing column would fatal on every post page on that
        // site. This block already exists to tolerate exactly that, and
        // snap_signature_resolve() falls back to the legacy field when the
        // columns are absent, so an un-synced site behaves as it does today.
        // THE QUERY CARRIES THE VISIBILITY CLAUSE. The first version did not,
        // and tests/skin-visibility-parity-regression.php refused it -- rightly.
        // The row has already been vetted by postBySlug/postById, so nothing
        // was actually broadened, but a bare snap_posts read in a public
        // controller is the SHAPE that leaks and the ratchet does not care
        // about my reasoning. It also closes a real gap: if a post is
        // unpublished between the two reads, this returns no row and the
        // signature falls back to nothing rather than rendering -- and that is
        // true because the no-row branch below SETS both surfaces to an
        // explicit opt-out. It was not true when this comment first said it.
        //
        // AN EDITOR PREVIEW IS NOT QUERIED AT ALL. $previewPost is the whole
        // post array the editor supplied, unsaved and usually a draft, so a
        // published-only query would find nothing and the preview would
        // disagree with the page. The preview's own array is used as it stands,
        // and snap_signature_resolve() falls back to the legacy meaning when it
        // does not carry the two columns.
        require_once __DIR__ . '/signature-contract.php';
        $signature_row = $post;
        $author_row = [];
        $author_id = (int)($post['user_id'] ?? 0);
        if ($previewPost === null) {
            try {
                $sig_q = $pdo->prepare("SELECT user_id, signature_light_image_id, signature_dark_image_id
                                        FROM snap_posts
                                        WHERE id=? AND status='published' AND created_at <= NOW()
                                        LIMIT 1");
                $sig_q->execute([(int)$post['id']]);
                $surfaces = $sig_q->fetch(PDO::FETCH_ASSOC);
                if (is_array($surfaces)) {
                    $signature_row = array_merge($post, $surfaces);
                    $author_id = (int)($surfaces['user_id'] ?? $author_id);
                } else {
                    // NO ROW MEANS THE POST IS NOT PUBLICLY VISIBLE RIGHT NOW,
                    // and both surfaces are set to an explicit opt-out so no
                    // signature renders. (Muse, on 21401a73.)
                    //
                    // Leaving the keys ABSENT instead -- which is what the
                    // first version did -- made the resolver fall through to
                    // the legacy field, so a post unpublished between the two
                    // reads still rendered its legacy signature. My comment
                    // claimed it fell back to nothing. It did not. Rather than
                    // narrow the claim I made the code do what I had said,
                    // because that is the behaviour I would want: the query
                    // already proved the post is not public, and nothing of a
                    // non-public post should be on the page.
                    //
                    // The query succeeding with no row is a DIFFERENT fact from
                    // the query failing, which is the un-synced-install case
                    // below; the two must not be collapsed.
                    $signature_row = array_merge($post, [
                        'signature_light_image_id' => 0,
                        'signature_dark_image_id'  => 0,
                    ]);
                }
            } catch (Throwable $e) {
                $signature_row = $post;   // columns not added yet: legacy meaning
            }
        }
        if ($author_id > 0) {
            try {
                $auth_q = $pdo->prepare("SELECT default_signature_light_image_id, default_signature_dark_image_id
                                         FROM snap_users WHERE id=? LIMIT 1");
                $auth_q->execute([$author_id]);
                $fetched_author = $auth_q->fetch(PDO::FETCH_ASSOC);
                if (is_array($fetched_author)) {
                    $author_row = $fetched_author;
                }
            } catch (Throwable $e) {
                $author_row = [];         // user default columns not added yet
            }
        }
        // WHICH SURFACE COMES FROM THE SKIN, NOT FROM A GUESS HERE. The skin
        // manifest declares "signature_surface"; light is the default and no
        // skin declares anything yet, so every site behaves as before until
        // one does. PM ruling, 2026-11-27, on Gemini's v2 contract.
        //
        // The other surface's id travels alongside it. A client that wants to
        // offer both, or a skin that switches, needs to know what the unused
        // one resolves to -- and sending only the chosen one would make the
        // response depend on the skin in a way a caller cannot see.
        $signature_surface = snap_signature_surface($skin_manifest);
        // SS-1778: resolved as a REFERENCE, because a blog default chosen
        // from the site graphics library is a snap_assets row ("asset:N"),
        // not a snap_images id. A gallery image is read exactly as before.
        $signature_refs = [
            'light' => snap_signature_resolve_ref($signature_row, $settings, 'light', $author_row),
            'dark'  => snap_signature_resolve_ref($signature_row, $settings, 'dark', $author_row),
        ];
        $signature_chosen = $signature_refs[$signature_surface] ?? snap_signature_ref_parse('');   // no reference
        if ($signature_chosen['kind'] === 'image') {
            $image = $repository->photographById($signature_chosen['id']);
            if ($image) $signature = ['url' => $base . ltrim((string)$image['img_file'], '/'),
                'alt' => (string)($image['img_alt'] ?: $image['img_title'])];
        } elseif ($signature_chosen['kind'] === 'asset') {
            $graphic = snap_signature_ref_row($pdo, $signature_chosen);
            if ($graphic) $signature = ['url' => $base . ltrim($graphic['file'], '/'), 'alt' => $graphic['alt']];
        }
    } catch (Throwable $e) { /* optional relationships may not exist on older installs */ }
    // SS-1817. A published post's photographs use the display-size file, and
    // the lightbox keeps the original. 0fe260c19 made this a STANLEY opt-in
    // and no other skin ever declared it, so TILEZ, ALFRED, COMRADE, TELEGRAM
    // and WRITING WITH IMPACT kept sending the full original to a 564-800 CSS
    // px column (measured). It is now the default for every SMACKTALK skin --
    // STANLEY's own behaviour, moved, not rewritten. A skin whose column
    // really paints wider than the display file can still say false.
    $parser = new SnapSmack(
        $pdo,
        adminPreview: $previewPost !== null,
        previewMosaic: $previewMosaic,
        preferPostPhotoDerivative: $previewPost === null
            && ($skin_manifest['features']['prefer_display_size_post_images'] ?? true) !== false
    );
    require_once __DIR__ . '/trusted-html.php';
    $rendered = snap_wrap_bare_paragraphs($parser->parseContent((string)($post['content'] ?? '')));
    $colophon = trim(html_entity_decode(strip_tags((string)($post['colophon'] ?? '')), ENT_QUOTES | ENT_HTML5));
    $photo_count = snapsmack_smacktalk_photo_count($rendered);
    $plain = preg_replace('/\[[^\]]+\]/', ' ', (string)($post['content'] ?? ''));
    $plain = html_entity_decode(strip_tags((string)$plain), ENT_QUOTES | ENT_HTML5);
    preg_match_all('/[\p{L}\p{N}]+(?:[’\'\-][\p{L}\p{N}]+)*/u', $plain, $words);

    return [
        'page_title' => (string)$post['title'], 'post' => $post, 'rendered_content' => $rendered,
        'signature' => $signature, 'previous' => $previous, 'next' => $next,
        'categories' => $categories, 'albums' => $albums,
        'categories_label' => implode(', ', $categories), 'albums_label' => implode(', ', $albums), 'author' => $author,
        'colophon' => $colophon, 'photo_count' => $photo_count,
        'published_post_count' => $repository->publishedPostCount('longform'),
        'word_count' => count($words[0]), 'comments_enabled' => !empty($post['allow_comments']),
        'post_meta' => snapsmack_smacktalk_post_meta($pdo, [['id' => $post['id'] ?? 0,
            'url' => snapsmack_smacktalk_slug_url($base, (string)($post['slug'] ?? ''))]])[(int)($post['id'] ?? 0)] ?? [],
        'comments' => $repository->approvedComments(null, (int)$post['id']),
    ];
}

/**
 * The "Posted in <category> in <album> | N Comments" line under each post, as
 * data. Sean's ruling for STANLEY (PM 13719): Kubrick's post metadata, centred
 * under each excerpt and post; category and album link to their archives, the
 * comment count links to the post's comments. Any part a post does not have is
 * left out. Batched: one query per relationship for a whole page of posts.
 *
 * The counts follow approvedComments(): approved and not spam. The comment
 * part appears only where the post allows comments, as the single post's
 * comments_enabled already decides.
 *
 * @param list<array{id:int|string,url?:string}> $posts
 * @return array<int,array{categories:list<array{label:string,url:string}>,albums:list<array{label:string,url:string}>,
 *               comments_enabled:bool,comment_count:int,comments_label:string,comments_url:string}>
 */
function snapsmack_smacktalk_post_meta(PDO $pdo, array $posts): array
{
    $urls = [];
    foreach ($posts as $post) {
        $id = (int)($post['id'] ?? 0);
        if ($id > 0) $urls[$id] = (string)($post['url'] ?? '');
    }
    if ($urls === []) return [];
    $ids = array_keys($urls);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $meta = [];
    foreach ($ids as $id) {
        $meta[$id] = ['categories' => [], 'albums' => [], 'comments_enabled' => false, 'comment_count' => 0,
                      'comments_label' => '', 'comments_url' => $urls[$id] . '#comments'];
    }
    $rows = static function (string $sql) use ($pdo, $ids): array {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($ids);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];   // optional map tables may not exist on older installs
        }
    };
    foreach ($rows("SELECT m.post_id, c.id, c.cat_name AS label FROM snap_post_cat_map m
                    JOIN snap_categories c ON c.id=m.cat_id WHERE m.post_id IN ({$marks}) ORDER BY c.cat_name, c.id") as $r) {
        $meta[(int)$r['post_id']]['categories'][] = ['id' => (int)$r['id'], 'label' => (string)$r['label'],
            'url' => snap_route_url_raw('archive', ['category' => (int)$r['id']])];
    }
    foreach ($rows("SELECT m.post_id, a.id, a.album_name AS label FROM snap_post_album_map m
                    JOIN snap_albums a ON a.id=m.album_id WHERE m.post_id IN ({$marks}) ORDER BY a.album_name, a.id") as $r) {
        $meta[(int)$r['post_id']]['albums'][] = ['id' => (int)$r['id'], 'label' => (string)$r['label'],
            'url' => snap_route_url_raw('archive', ['album' => (int)$r['id']])];
    }
    foreach ($rows("SELECT id, allow_comments FROM snap_posts WHERE id IN ({$marks})") as $r) {
        $meta[(int)$r['id']]['comments_enabled'] = !empty($r['allow_comments']);
    }
    foreach ($rows("SELECT post_id, COUNT(*) AS n FROM snap_comments
                    WHERE post_id IN ({$marks}) AND is_approved=1 AND is_spam=0 GROUP BY post_id") as $r) {
        $meta[(int)$r['post_id']]['comment_count'] = (int)$r['n'];
    }
    foreach ($meta as &$m) {
        $n = $m['comment_count'];
        $m['comments_label'] = $n === 0 ? 'No Comments' : ($n === 1 ? '1 Comment' : $n . ' Comments');
    }
    unset($m);
    return $meta;
}

function snapsmack_smacktalk_feed(PDO $pdo, array $settings, string $base, int $page,
                                   array $skin_manifest = []): array
{
    $per_page = max(1, min(100, (int)($settings['posts_per_page'] ?? 12)));
    $offset = ($page - 1) * $per_page;
    $excerptWords = $skin_manifest['features']['feed_excerpt_words'] ?? 0;
    // A skin may let the owner choose the feed image: it names one of its own
    // select options in features.feed_image_option, whose value is 'square'
    // (the stored 400 px square derivative) or 'full'. A skin that declares
    // nothing, and a call with no manifest (the diary), keep today's image in
    // mode 'original': the 75vh cap belongs to the owner's 'full' choice on the
    // home feed only (Sean, room 14981; Muse 14992).
    $feedImageMode = 'original';
    $feedImageOption = (string)($skin_manifest['features']['feed_image_option'] ?? '');
    if ($feedImageOption !== '' && is_array($skin_manifest['options'][$feedImageOption] ?? null)) {
        $feedImageValue = (string)($settings[$feedImageOption]
            ?? $skin_manifest['options'][$feedImageOption]['default'] ?? 'full');
        $feedImageMode = $feedImageValue === 'square' ? 'square' : 'full';
    }
    try {
        $repository = new SnapPublicRepository($pdo);
        $total = $repository->publishedPostCount('longform');
        $posts = $repository->longformLanding($per_page, $offset);
    } catch (Throwable $e) { $total = 0; $posts = []; }

    foreach ($posts as &$post) {
        $post['url'] = snapsmack_smacktalk_slug_url($base, (string)$post['slug']);
        $post['image_url'] = !empty($post['featured_image_path']) ? $base . ltrim((string)$post['featured_image_path'], '/') : '';
        $post['width'] = max(1, (int)($post['featured_width'] ?? 3));
        $post['height'] = max(1, (int)($post['featured_height'] ?? 2));
        $post['created_label'] = !empty($post['created_at']) ? date('M j, Y', strtotime((string)$post['created_at'])) : '';
        $published = strtotime((string)($post['created_at'] ?? ''));
        $updated = strtotime((string)($post['updated_at'] ?? ''));
        $post['published_date_label'] = $published === false ? '' : date('F j, Y', $published);
        $post['updated_date_label'] = $published !== false && $updated !== false && $updated > $published
            && date('Y-m-d', $published) !== date('Y-m-d', $updated)
            ? date('F j, Y', $updated)
            : '';
        $post['excerpt'] = snapsmack_smacktalk_excerpt(
            (string)($post['description'] ?? ''),
            (string)($post['content'] ?? ''),
            max_words: is_int($excerptWords) ? $excerptWords : 0
        );
        unset($post['content']);
        // The image the feed shows. 'square' uses the 400 px square derivative
        // when the post has one and falls back to the full image when it does not.
        $squarePath = (string)($post['featured_thumb_square'] ?? '');
        $useSquare = $feedImageMode === 'square' && $post['image_url'] !== '' && $squarePath !== '';
        $post['feed_image_url'] = $useSquare ? $base . ltrim($squarePath, '/') : $post['image_url'];
        // 'square' and 'full' are the owner's two choices. 'original' is
        // today's image with no 75vh cap: a square choice falling back, a skin
        // that offers no choice, or the diary.
        $post['feed_image_mode'] = $useSquare ? 'square'
            : ($feedImageMode === 'full' ? 'full' : 'original');
        if ($post['image_url'] !== '') {
            $path = dirname(__DIR__) . '/' . ltrim((string)$post['featured_image_path'], '/');
            $size = @getimagesize($path);
            if (is_array($size) && ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0) {
                $post['width'] = (int)$size[0]; $post['height'] = (int)$size[1];
            }
            $displayOptions = json_decode((string)($post['featured_display_options'] ?? ''), true);
            $tileAspect = is_array($displayOptions) ? (string)($displayOptions['landing_tile_aspect'] ?? '') : '';
            if ($tileAspect === 'portrait') {
                $post['width'] = 2;
                $post['height'] = 3;
            } elseif ($tileAspect === 'square') {
                $post['width'] = 1;
                $post['height'] = 1;
            } elseif ($tileAspect === 'landscape') {
                $post['width'] = 3;
                $post['height'] = 2;
            } elseif ($post['width'] / $post['height'] > 2) {
                // An uncropped panorama makes a landing tile too shallow to carry
                // its date and title. Keep the source intact on the post, but give
                // automatic feed tiles a bounded 2:1 cover box.
                $post['width'] = 2;
                $post['height'] = 1;
            }
        }
    }
    unset($post);
    $postMeta = snapsmack_smacktalk_post_meta($pdo, $posts);
    foreach ($posts as &$post) {
        $post['meta'] = $postMeta[(int)($post['id'] ?? 0)] ?? [];
    }
    unset($post);
    $totalPages = (int)ceil($total / $per_page);
    return ['posts' => $posts, 'page' => $page, 'total_pages' => $totalPages,
        'next_page' => $page < $totalPages ? $page + 1 : 0,
        'show_titles' => ($settings['show_post_titles'] ?? '0') === '1'];
}

/**
 * Build a plain-text feed excerpt from a post's description or body content,
 * stripping shortcodes and HTML tags for strict skins.
 */
function snapsmack_smacktalk_excerpt(string $description, string $content, int $max_chars = 160, int $max_words = 0): string {
    $source = trim($description) !== '' ? $description : $content;
    if ($source === '') {
        return '';
    }
    $plain = preg_replace('/\[[^\]]+\]/', ' ', $source) ?? $source;
    $plain = html_entity_decode(strip_tags($plain), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = trim((string)(preg_replace('/\s+/u', ' ', $plain) ?? $plain));
    if ($max_words > 0) {
        $words = explode(' ', $plain);
        if (count($words) <= $max_words) {
            return $plain;
        }
        $slice = implode(' ', array_slice($words, 0, $max_words));
        return rtrim($slice, " \t\n\r\0\x0B.,;:") . "\xE2\x80\xA6";
    }
    if ($plain === '' || mb_strlen($plain, 'UTF-8') <= $max_chars) {
        return $plain;
    }
    $slice = mb_substr($plain, 0, $max_chars, 'UTF-8');
    $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
    if ($lastSpace !== false && $lastSpace > (int)($max_chars * 0.5)) {
        $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
    }
    return rtrim($slice, " \t\n\r\0\x0B.,;:") . "\xE2\x80\xA6";
}

// ===== SNAPSMACK EOF =====
