<?php
declare(strict_types=1);

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/public-repository.php';
require_once __DIR__ . '/photo-technical.php';

/** Turn ambient request input into a small, typed route request. */
function snapsmack_public_parse_request(array $input): array
{
    $route = is_string($input['route'] ?? null) ? strtolower(trim($input['route'])) : 'landing';
    $allowed = ['landing', 'blog', 'resolve', 'photo', 'post', 'archive', 'page', 'blogroll', 'search', 'hashtag', 'albums', 'collections', 'collection'];
    if (!in_array($route, $allowed, true)) $route = 'not_found';
    $slug = is_string($input['slug'] ?? null) ? trim($input['slug']) : '';
    if ($slug !== '' && !preg_match('/^[a-z0-9][a-z0-9_-]{0,199}$/i', $slug)) $slug = '';
    $query = is_string($input['query'] ?? null) ? trim($input['query']) : '';
    $query = function_exists('mb_substr') ? mb_substr($query, 0, 200) : substr($query, 0, 200);
    $request = [
        'route' => $route,
        'slug' => $slug,
        'id' => max(0, (int)($input['id'] ?? 0)),
        'page' => max(1, min(100000, (int)($input['page'] ?? 1))),
        'category_id' => max(0, (int)($input['category_id'] ?? 0)),
        'album_id' => max(0, (int)($input['album_id'] ?? 0)),
        // SS-1290: the archive filter bar's selections, each kept as a list of
        // positive ids under its own key and nothing else.
        'filters' => (static function ($f): array {
            $out = ['cat' => [], 'alb' => [], 'col' => [], 'usr' => []];
            if (!is_array($f)) return $out;
            foreach (array_keys($out) as $k) {
                foreach ((array)($f[$k] ?? []) as $id) {
                    $id = (int)$id;
                    if ($id > 0 && !in_array($id, $out[$k], true)) $out[$k][] = $id;
                }
            }
            return $out;
        })($input['filters'] ?? []),
        'query' => $query,
        // Validated here rather than trusted: the collections route is the
        // only consumer, and an unknown value falls back to 'manual' there.
        'sort' => in_array((string)($input['sort'] ?? ''), ['manual', 'alphabetical', 'newest', 'oldest'], true)
            ? (string)$input['sort'] : '',
    ];
    if (array_key_exists('fragment', $input)) $request['fragment'] = !empty($input['fragment']);
    return $request;
}

/**
 * SS-2018. An album or collection row as the card a skin draws: its name, the
 * address that opens it and its cover. albums.php and collections.php gave their
 * own pages these until 0b86227ff handed skins the bare rows, which have an
 * album_name and a cover_path that only SLICKR reads. Those stay as they were.
 */
function snapsmack_cover_cards(SnapPublicRepository $repository, array $items, string $kind): array
{
    $covers = $repository->coverImages(array_column($items, 'cover_path'));
    foreach ($items as &$item) {
        $path = (string)($item['cover_path'] ?? '');
        $name = (string)($item['title'] ?? $item['album_name'] ?? '');
        $item['title'] = $item['img_title'] = $name;
        $item['url'] = $kind === 'albums'
            ? snap_route_url('archive', ['album' => (int)($item['id'] ?? 0)])
            : snap_route_url('collection', ['slug' => (string)($item['slug'] ?? '')]);
        $item['img_file'] = (string)($covers[$path]['img_file'] ?? $path);
        foreach (['img_thumb_square', 'img_thumb_aspect'] as $thumb) {
            $value = (string)($covers[$path][$thumb] ?? '');
            $item[$thumb] = $value !== '' ? $value : null;
        }
    }
    unset($item);
    return $items;
}

function snapsmack_heuristic_map(string $raw): array
{
    $map = [];
    foreach (preg_split('/\s*;\s*/', trim($raw)) ?: [] as $rule) {
        if ($rule === '' || !str_contains($rule, '=')) continue;
        [$key,$value] = array_map('trim', explode('=', $rule, 2));
        $parts = array_map('trim', explode('|', $value));
        $key = strtolower(substr(preg_replace('/[^a-zA-Z0-9:_-]/', '', $key), 0, 80));
        $code = strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $parts[0] ?? ''), 0, 3));
        if ($key === '' || $code === '') continue;
        $map[$key] = ['code'=>$code,'label'=>substr($parts[1] ?? 'HEURISTIC ANALYSIS',0,48),
            'colour'=>in_array($parts[2] ?? '', ['calm','fault','blue','violet'], true) ? $parts[2] : 'calm',
            'counter'=>strtolower(substr($parts[3] ?? 'total',0,24))];
    }
    return $map;
}

function snapsmack_heuristic_items(array $items, string $raw): array
{
    $map = snapsmack_heuristic_map($raw); $total = count($items);
    foreach ($items as $index => $item) {
        $rule = $map['post:' . (int)($item['post_id'] ?? 0)] ?? $map[strtolower((string)($item['img_slug'] ?? ''))] ?? null;
        if ($rule === null) { $items[$index]['heuristic'] = []; continue; }
        $counter = $rule['counter'];
        $value = $counter === 'total' ? (string)$total : ($counter === 'ordinal' ? (string)($index + 1) : ($counter === 'post' ? (string)(int)($item['post_id'] ?? 0) : ($counter === 'none' ? '' : substr($counter,0,12))));
        $items[$index]['heuristic'] = ['code'=>$rule['code'],'label'=>$rule['label'],'colour'=>$rule['colour'],'value'=>$value,'post'=>(int)($item['post_id'] ?? 0)];
    }
    return $items;
}

function snapsmack_game_on_focus_item(array $item): array
{
    $item['img_focus_x'] = max(0, min(100, is_numeric($item['img_focus_x'] ?? null) ? (float)$item['img_focus_x'] : 50));
    $item['img_focus_y'] = max(0, min(100, is_numeric($item['img_focus_y'] ?? null) ? (float)$item['img_focus_y'] : 50));
    $item['img_zoom'] = max(100, min(500, is_numeric($item['img_zoom'] ?? null) ? (float)$item['img_zoom'] : 100));
    return $item;
}

/** Attach the public photo URL without mutating a temporary array copy. */
function snapsmack_photo_destination(?array $destination): ?array
{
    if (is_array($destination) && !empty($destination['img_slug'])) {
        $destination['url'] = snap_route_url('photo', ['slug' => $destination['img_slug']]);
    }
    return $destination;
}

/**
 * Format stored photograph metadata once, outside every presentation skin.
 *
 * SS-2177: built from snapsmack_photo_technical_fields(), which reads the
 * editor's fields first and invents nothing. It used to go through
 * get_smack_exif(), which knows only the old camera tags, so every photograph
 * saved by today's editor read "Unknown Camera" and "Flash No".
 */
function snapsmack_photo_technical_details(array $item): array
{
    $raw = json_decode((string)($item['img_exif'] ?? ''), true);
    if (!is_array($raw) || $raw === []) return [];
    return snapsmack_photo_technical_labelled(snapsmack_photo_technical_fields($raw));
}

/** Complete bounded detail model shared by traditional single-photo skins. */
function snapsmack_photo_response(SnapPublicRepository $repository, array $item, array $navigation): array
{
    $previous = $repository->adjacentPhotograph((int)$item['id'], false);
    $next = $repository->adjacentPhotograph((int)$item['id'], true);
    $first = $repository->photographBoundary(false);
    $last = $repository->photographBoundary(true);
    $previous = snapsmack_photo_destination($previous);
    $next = snapsmack_photo_destination($next);
    $first = snapsmack_photo_destination($first);
    $last = snapsmack_photo_destination($last);
    $item['technical'] = snapsmack_photo_technical_details($item);
    $item['albums'] = array_map(static function (array $album): array {
        $album['url'] = snap_route_url('archive', ['album' => (int)$album['id']]);
        return $album;
    }, $repository->photographAlbums((int)$item['id']));
    $item['tags'] = array_map(static function (array $tag): array {
        $tag['url'] = snap_route_url('hashtag', ['slug' => (string)$tag['slug']]);
        return $tag;
    }, $repository->photographTags((int)$item['id']));
    return [
        'status' => 200, 'kind' => 'photo', 'item' => $item,
        'comments' => $repository->approvedComments((int)$item['id'], null),
        'comments_enabled' => !empty($item['allow_comments']),
        'navigation' => $navigation, 'previous' => $previous, 'next' => $next,
        'first' => $first, 'last' => $last,
    ];
}

/** Restore the historically ordered PHOTOGRAM carousel on both photo routes. */
function snapsmack_photogram_photo_response(SnapPublicRepository $repository, array $item, array $navigation, array $filmstrip): array
{
    $response = snapsmack_photo_response($repository, $item, $navigation)
        + ['filmstrip' => $filmstrip];
    $postId = (int)($item['post_id'] ?? 0);
    if ($postId > 0 && $repository->postById($postId) !== null) {
        $photographs = $repository->photographsForPost($postId);
        if (count($photographs) > 1) {
            $response['photographs'] = $photographs;
        }
    }
    return $response;
}

function snapsmack_game_on_photo_response(SnapPublicRepository $repository, array $item, array $settings, array $navigation, int $perPage, bool $fragment): array
{
    $previous = $repository->adjacentPhotograph((int)$item['id'], false);
    $next = $repository->adjacentPhotograph((int)$item['id'], true);
    $first = $repository->photographBoundary(false);
    $last = $repository->photographBoundary(true);
    $previous = snapsmack_photo_destination($previous);
    $next = snapsmack_photo_destination($next);
    $first = snapsmack_photo_destination($first);
    $last = snapsmack_photo_destination($last);
    $response = [
        'status' => 200,
        'kind' => 'photo',
        'item' => snapsmack_game_on_focus_item($item),
        'comments' => $repository->approvedComments((int)$item['id'], null),
        'navigation' => $navigation,
        'fragment' => $fragment,
        'previous' => $previous,
        'next' => $next,
        'first' => $first,
        'last' => $last,
    ];
    if ($fragment) return $response;
    $response['items'] = snapsmack_grid_frame_items($repository->photographLanding($perPage, 0), $settings, 'game-on');
    $response['puzzle_items'] = array_map('snapsmack_game_on_focus_item', $repository->gameOnPuzzlePhotographs());
    $response['photo_count'] = $repository->publishedPhotographCount();
    $response['autoopen'] = true;
    return $response;
}

function snapsmack_instant_camera_photo_response(SnapPublicRepository $repository, array $item, array $settings, array $navigation, int $perPage, bool $fragment): array
{
    $previous = $repository->adjacentPhotograph((int)$item['id'], false);
    $next = $repository->adjacentPhotograph((int)$item['id'], true);
    $first = $repository->photographBoundary(false);
    $last = $repository->photographBoundary(true);
    $previous = snapsmack_photo_destination($previous);
    $next = snapsmack_photo_destination($next);
    $first = snapsmack_photo_destination($first);
    $last = snapsmack_photo_destination($last);
    $response = [
        'status' => 200,
        'kind' => 'photo',
        'item' => snapsmack_game_on_focus_item($item),
        'comments' => $repository->approvedComments((int)$item['id'], null),
        'navigation' => $navigation,
        'fragment' => $fragment,
        'previous' => $previous,
        'next' => $next,
        'first' => $first,
        'last' => $last,
    ];
    if ($fragment) return $response;
    $response['items'] = snapsmack_grid_frame_items($repository->photographLanding($perPage, 0), $settings, 'instant-camera');
    $response['photo_count'] = $repository->publishedPhotographCount();
    $response['autoopen'] = true;
    return $response;
}

function snapsmack_grid_modal_photo_response(SnapPublicRepository $repository, array $item, array $settings, array $navigation, int $perPage, bool $fragment, string $skin): array
{
    $previous = $repository->adjacentPhotograph((int)$item['id'], false);
    $next = $repository->adjacentPhotograph((int)$item['id'], true);
    $first = $repository->photographBoundary(false);
    $last = $repository->photographBoundary(true);
    $previous = snapsmack_photo_destination($previous);
    $next = snapsmack_photo_destination($next);
    $first = snapsmack_photo_destination($first);
    $last = snapsmack_photo_destination($last);
    $response = [
        'status' => 200,
        'kind' => 'photo',
        'item' => snapsmack_game_on_focus_item($item),
        'comments' => $repository->approvedComments((int)$item['id'], null),
        'navigation' => $navigation,
        'fragment' => $fragment,
        'previous' => $previous,
        'next' => $next,
        'first' => $first,
        'last' => $last,
    ];
    $postId = (int)($item['post_id'] ?? 0);
    if ($postId > 0) {
        $post = $repository->postById($postId);
        $photographs = $repository->photographsForPost($postId);
        if ($post !== null && $photographs !== []) {
            $response['item'] = array_merge($response['item'], $post);
            $response['photographs'] = snapsmack_grid_frame_items($photographs, $settings, $skin);
            $response['comments'] = $repository->approvedComments(null, $postId);
        }
    }
    if ($fragment && count($response['photographs'] ?? []) < 2) {
        require_once __DIR__ . '/image-srcset.php';
        require_once __DIR__ . '/skin-manifest.php';
        $response['item']['post_display'] = snap_grid_modal_display_sources($response['item'], load_skin_manifest($skin));
    }
    if ($fragment) return $response;
    $items = snapsmack_grid_landing_items($repository, $settings, $skin, $perPage, 0);
    if ($skin === 'heuristic') $items = snapsmack_heuristic_items($items, (string)($settings['he_infomatic_map'] ?? ''));
    $response['items'] = $items;
    $response['photo_count'] = $repository->publishedPostCount();
    $response['autoopen'] = true;
    return $response;
}

/** Preserve the original one-cover-per-post GRAM feed outside the skin. */
function snapsmack_trigram_landing_provider(array $items, ?string $publicRoot = null): array
{
    require_once __DIR__ . '/trigram.php';
    if (function_exists('trigram_align_backfill')) $items = trigram_align_backfill($items);
    $publicRoot = $publicRoot ?? dirname(__DIR__);
    $provided = [];
    $column = 0;
    foreach ($items as $item) {
        $slot = (int)($item['trigram_slot'] ?? 0);
        $orientation = (string)($item['trigram_orientation'] ?? 'h');
        if ($slot === 1 && $orientation !== 'v' && $column !== 0) {
            for ($missing = 3 - $column; $missing > 0; $missing--) {
                $provided[] = ['is_phantom' => true, 'presentation_class' => 'tg-tile tg-tile--phantom'];
                $column = ($column + 1) % 3;
            }
        }
        if ((int)($item['trigram_id'] ?? 0) > 0 && $slot > 0) {
            $labels = $orientation === 'v' ? [1=>'T',2=>'M',3=>'B'] : [1=>'L',2=>'M',3=>'R'];
            $label = $labels[$slot] ?? '';
            $relative = $label === '' ? '' : 'trigrams/trigram-' . (int)$item['trigram_id'] . '-' . $label . '.jpg';
            if ($relative !== '' && is_file(rtrim($publicRoot, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative))) {
                $item['trigram_slice_path'] = $relative;
                $item['is_trigram_slice'] = true;
            }
        }
        $provided[] = $item;
        $column = ($column + 1) % 3;
    }
    return $provided;
}

/**
 * A skin joins the GRAMOFSMACK grid by saying so in its own manifest
 * (features.grid_prefix, the letters its classes start with), so core does not
 * have to know its name. One cover per post, and photographs open over the page.
 */
function snapsmack_declared_grid_prefix(string $skin): string
{
    require_once __DIR__ . '/skin-manifest.php';
    $prefix = load_skin_manifest($skin)['features']['grid_prefix'] ?? '';
    return is_string($prefix) && preg_match('/^[a-z]{2,3}$/D', $prefix) ? $prefix : '';
}

function snapsmack_grid_landing_items(SnapPublicRepository $repository, array $settings, string $skin, int $limit, int $offset = 0): array
{
    $gridFamily = ['the-grid','aurora','sudden-impact','parade','jive-turkey','heuristic','sliders'];
    $declared = snapsmack_declared_grid_prefix($skin);
    $inFamily = $declared !== '' || in_array($skin, $gridFamily, true);
    $items = $inFamily
        ? $repository->carouselPostLanding($limit, $offset)
        : $repository->photographLanding($limit, $offset);
    if ($inFamily) $items = snapsmack_trigram_landing_provider($items);
    $items = snapsmack_grid_frame_items($items, $settings, $skin);
    $prefixes = ['the-grid'=>'tg','aurora'=>'au','sudden-impact'=>'tg','parade'=>'pa','jive-turkey'=>'jt','heuristic'=>'he','sliders'=>'tg'];
    $prefix = $declared !== '' ? $declared : ($prefixes[$skin] ?? 'tg');
    foreach ($items as &$item) {
        if (!empty($item['is_phantom'])) continue;
        $classes = $prefix . '-tile';
        if (!empty($item['is_framed'])) {
            $classes .= ' ' . $prefix . '-tile--framed';
            if (!empty($item['is_portrait'])) $classes .= ' ' . $prefix . '-tile--portrait';
        }
        $slot = (int)($item['trigram_slot'] ?? 0);
        if ($slot > 0) {
            $labels = (($item['trigram_orientation'] ?? 'h') === 'v') ? [1=>'T',2=>'M',3=>'B'] : [1=>'L',2=>'M',3=>'R'];
            $classes .= ' ' . $prefix . '-tile--trigram ' . $prefix . '-tile--trigram-' . ($labels[$slot] ?? 'M');
        }
        $item['presentation_class'] = $classes;
        $item['presentation_image'] = snapsmack_grid_presentation_image($item, $skin);
        $item['presentation_title'] = (string)($item['title'] ?? $item['img_title'] ?? '');
        // Layout engines need the photograph's native shape, but strict skins
        // may only print bounded presentation values prepared by the CMS.
        [$item['presentation_width'], $item['presentation_height']] = snapsmack_presentation_dimensions($item, 3, 2);
        $item['is_carousel'] = (int)($item['image_count'] ?? 0) > 1;
    }
    unset($item);
    return $items;
}

/**
 * A photograph's stored width and height, or the caller's fallback shape when
 * either is unknown. Stored 0 (or missing) means UNKNOWN, as the shared render
 * helpers already treat it; reading it as one pixel made such photographs
 * render square (SS-1117). Both sides fall back together so a half-known
 * size cannot produce a sliver.
 *
 * @return array{0:int,1:int}
 */
function snapsmack_presentation_dimensions(array $item, int $fallbackWidth, int $fallbackHeight): array
{
    $width = (int)($item['img_width'] ?? 0);
    $height = (int)($item['img_height'] ?? 0);
    if ($width <= 0 || $height <= 0) {
        return [$fallbackWidth, $fallbackHeight];
    }
    return [$width, $height];
}

/** Choose the bounded grid source without discarding a whole-print scan. */
function snapsmack_grid_presentation_image(array $item, string $skin): string
{
    if (!empty($item['trigram_slice_path'])) return (string)$item['trigram_slice_path'];
    if ($skin === 'instant-camera' || !empty($item['is_framed'])) {
        return (string)($item['img_thumb_aspect'] ?? $item['img_file'] ?? '');
    }
    return (string)($item['img_thumb_square'] ?? $item['img_file'] ?? '');
}

/** Pack a complete photograph inventory into bounded justified-layout pages. */
function snapsmack_justified_rows(array $items, array $settings, int $page): array
{
    $targetHeight = max(80, min(600, (int)($settings['justified_row_height'] ?? 240)));
    $canvasWidth = max(320, min(3000, (int)($settings['main_canvas_width'] ?? 1400)));
    $gap = 4;
    $rows = [];
    $row = [];
    $scaledWidth = 0.0;
    foreach ($items as $item) {
        [$width, $height] = snapsmack_presentation_dimensions($item, 400, 400);
        $item['presentation_aspect'] = $width / $height;
        $item['presentation_flex'] = (int)round($item['presentation_aspect'] * 100);
        $row[] = $item;
        $scaledWidth += ($item['presentation_aspect'] * $targetHeight) + $gap;
        if ($scaledWidth - $gap >= $canvasWidth) {
            $rows[] = ['items' => $row, 'full' => true];
            $row = [];
            $scaledWidth = 0.0;
        }
    }
    if ($row) $rows[] = ['items' => $row, 'full' => false];
    $perPage = 25;
    return [
        'rows' => array_slice($rows, (max(1, $page) - 1) * $perPage, $perPage),
        'total_pages' => max(1, (int)ceil(count($rows) / $perPage)),
        'target_height' => $targetHeight,
        'gap' => $gap,
    ];
}

/**
 * A strict page's assets: what the skin declares, plus the CMS-owned assets
 * the CMS adds for that skin.
 *
 * SS-2152. Moved unchanged from index.php, where the frame-token list sat
 * inline, so the only strict pages that got ss-frame-tokens.css were the ones
 * index.php drew. collections.php, collection.php, privacy-policy.php and
 * /board are drawn by snapsmack_render_standalone_route()
 * (core/public-runtime.php), which built its list from the skin's declaration
 * alone, and a grid-family skin's frames lost their inset, border and shadow
 * there. One function, both callers.
 *
 * Kept here beside snapsmack_grid_frame_items(), which already names these
 * nine skins for the same frames: core learns no new skin
 * (tests/agreed-rules-gate.php, rule 5).
 */
function snapsmack_strict_page_assets(string $activeSkin, array $manifest, array $settings): array
{
    require_once __DIR__ . '/asset-registry.php';
    $assets = snapsmack_skin_declared_assets($manifest, $settings);
    // These strict grid-family skins render CMS frame tokens. The stylesheet is
    // CMS-owned (skins must not declare it), so strict pages have to register it
    // here just as legacy pages receive it through core/meta.php.
    $frameTokenSkins = ['aurora', 'game-on', 'heuristic', 'instant-camera', 'jive-turkey', 'parade', 'sliders', 'sudden-impact', 'the-grid'];
    if (in_array($activeSkin, $frameTokenSkins, true)) {
        $assets = snapsmack_merge_registered_assets($assets, ['styles' => ['asset:public:ss-frame-tokens']]);
    }
    if (($manifest['features']['sticky_header_engine'] ?? false) === true) {
        $assets['sticky_header'] = true;
    }
    return $assets;
}

function snapsmack_grid_frame_items(array $items, array $settings, string $skin): array
{
    $prefixes = ['the-grid'=>'tg','aurora'=>'au','sudden-impact'=>'tg','parade'=>'pa','jive-turkey'=>'jt','heuristic'=>'he','instant-camera'=>'ic','game-on'=>'go','sliders'=>'ic'];
    // A skin that declares its grid prefix in its manifest (BEATBOX) gets the
    // same frame handling under that prefix, without core naming it.
    $prefix = $prefixes[$skin] ?? snapsmack_declared_grid_prefix($skin); if ($prefix === '') return $items;
    $level = (string)($settings[$prefix.'_customize_level'] ?? 'per_grid');
    $shadowMap = ['0'=>'none','1'=>'3px 3px 8px rgba(0,0,0,.20)','2'=>'6px 6px 18px rgba(0,0,0,.40)','3'=>'12px 12px 32px rgba(0,0,0,.60)'];
    foreach ($items as $index => $item) {
        if (!empty($item['is_phantom'])) continue;
        $hasImageTreatment = (int)($item['img_size_pct'] ?? 100) < 100
            || (int)($item['img_border_px'] ?? 0) > 0
            || (int)($item['img_shadow'] ?? 0) > 0;
        $source = ($level === 'per_image' || $hasImageTreatment) ? 'img_' : ($level === 'per_carousel' ? 'post_' : '');
        if ($source === '') {
            $size=max(1,min(100,(int)($settings[$prefix.'_frame_size_pct']??100)));
            $border=max(0,min(100,(int)($settings[$prefix.'_frame_border_px']??0)));
            $color=(string)($settings[$prefix.'_frame_border_color']??'#000000');
            $bg=(string)($settings[$prefix.'_frame_bg_color']??'#ffffff');
            $shadowToken=(string)($settings[$prefix.'_frame_shadow']??'0');
            $shadow=$shadowMap[$shadowToken]??'none';
        } else {
            $size=max(1,min(100,(int)($item[$source.($source==='img_'?'size_pct':'img_size_pct')]??100)));
            $border=max(0,min(100,(int)($item[$source.'border_px']??0)));
            $color=(string)($item[$source.'border_color']??'#000000');
            $bg=(string)($item[$source.'bg_color']??'#ffffff');
            $shadowToken=(string)($item[$source.'shadow']??'0');
            $shadow=$shadowMap[$shadowToken]??'none';
        }
        if(!isset($shadowMap[$shadowToken]))$shadowToken='0';
        if(!preg_match('/^#[0-9a-f]{6}$/i',$color))$color='#000000';
        if(!preg_match('/^#[0-9a-f]{6}$/i',$bg))$bg='#ffffff';
        // The owner's bare choices travel as numbers. assets/css/ss-frame-tokens.css
        // turns each one into the tile custom property the skins consume, so no
        // frame CSS is assembled here any more and a skin can refuse any of the
        // three in its own stylesheet.
        $items[$index]['frame_size']   = $size;
        $items[$index]['frame_border'] = $border;
        $items[$index]['frame_shadow'] = $shadowToken;
        // Border and background colour are the two free-form values -- the editor
        // offers a full colour picker, so there is no bounded token to pass and
        // RULES.md says to stop and ask rather than quantise a free value and
        // restyle someone's photographs. Until that is decided these two stay as
        // custom properties, and they are the only thing left in this attribute.
        // A site can be on this CMS with a skin it has not updated yet. That
        // skin's template carries no data-frame-* attributes and does not load
        // the token stylesheet, so handing it colours alone would strip the
        // inset, border and drop shadow from every photograph, silently. It
        // gets the old declaration instead, exactly as before.
        // Two keys, and the SKIN decides which it reads -- the CMS does not
        // look at what is installed. A skin that understands tokens reads
        // frame_colours and takes its inset, border and shadow from
        // data-frame-* plus the token stylesheet. A skin that has not been
        // updated yet reads frame_style and gets exactly what it always got,
        // so deploying this CMS cannot strip the frames off a site running an
        // older skin. The old declaration is unchanged from before this work,
        // which is why no new CSS is assembled in PHP by it.
        $items[$index]['frame_style']="--tile-img-size:{$size}%;--tile-border-w:{$border}px;--tile-border-c:{$color};--tile-bg:{$bg};--tile-shadow:{$shadow};";
        $items[$index]['frame_colours']="--tile-border-c:{$color};--tile-bg:{$bg};";
        $items[$index]['is_framed']=empty($item['is_trigram_slice'])&&($size<100||$border>0||$shadow!=='none');
        $orientation = array_key_exists('img_orientation', $item)
            ? filter_var($item['img_orientation'], FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE)
            : null;
        $items[$index]['is_portrait'] = $orientation !== null
            ? $orientation === 1
            : (int)($item['img_height']??0)>(int)($item['img_width']??0);
        // The shared border-wave engine places each tile's ring by where the
        // tile sits in the 3-across grid. AURORA and PARADE both run it.
        if ($skin === 'aurora' || $skin === 'parade') {
            $wavePrefix = $skin === 'parade' ? 'parade' : 'aurora';
            $items[$index][$wavePrefix . '_wave_row'] = intdiv((int)$index, 3);
            $items[$index][$wavePrefix . '_wave_column'] = (int)$index % 3;
        }
    }
    return $items;
}

/**
 * CMS-owned public routing and response modelling. It never emits headers or
 * markup and never reads globals; the entry point applies the returned status.
 */
/** GALLERIA's solo page carries a filmstrip along the bottom. The owner's
 *  switch is htbs_show_filmstrip, default on, exactly as the pre-strict layout
 *  read it: off only when the owner explicitly said 0.
 *
 *  This lives in a function because the solo page is reached by TWO routes and
 *  I wired only one. Every photo link on every site is a bare root slug --
 *  public-route-and-game-on-recovery-regression asserts exactly that -- so the
 *  live path is 'resolve', and the 'photo' branch I fixed in 909D and again in
 *  920D is reached only by ?view=photo or a numeric id, which nothing links to.
 *  Sean reported no filmstrip four times across three builds while I measured
 *  the branch nobody uses and told him the setting was his. */
function snapsmack_filmstrip_for(SnapPublicRepository $repository, array $settings): array
{
    return (string)($settings['htbs_show_filmstrip'] ?? '1') !== '0'
        ? $repository->filmstripPhotographs()
        : [];
}

function snapsmack_public_controller(SnapPublicRepository $repository, array $request, array $settings = [], bool $photoPostCarousel = false): array
{
    $route = (string)($request['route'] ?? 'not_found');
    $slug = (string)($request['slug'] ?? '');
    $id = max(0, (int)($request['id'] ?? 0));
    $page = max(1, (int)($request['page'] ?? 1));
    $fragment = !empty($request['fragment']);
    $perPageCap = 100;
    $skin = (string)($settings['active_skin'] ?? '');
    $pageSizeKey = ['onyx'=>'onyx_wall_page_size', 'scroll'=>'scroll_page_size',
        'show-n-tell'=>'htbs_grid_per_page', 'glide'=>'glide_page_size'][$skin] ?? 'posts_per_page';
    // The GLIDE archive defaults to ten rows of five, with a skin-specific override.
    $pageSizeDefault = $skin === 'glide' && $route === 'archive' ? 50 : ($skin === 'glide' ? (int)($settings['posts_per_page'] ?? 24) : 24);
    $perPage = max(1, min($perPageCap, (int)($settings[$pageSizeKey] ?? $pageSizeDefault)));
    $offset = ($page - 1) * $perPage;
    $navigation = [['label' => 'Home', 'url' => snap_route_url('home')]];
    foreach ($repository->activePages() as $pageItem) {
        $navigation[] = [
            'label' => (string)($pageItem['title'] ?? ''),
            'url' => snap_route_url('page', ['slug' => (string)($pageItem['slug'] ?? '')]),
        ];
    }

    if ($route === 'resolve') {
        $item = $slug !== '' ? $repository->photographBySlug($slug) : null;
        $gridModalSkins = ['the-grid', 'aurora', 'sudden-impact', 'parade', 'jive-turkey', 'heuristic', 'sliders'];
        if ($item !== null && $photoPostCarousel) {
            return snapsmack_photogram_photo_response(
                $repository, $item, $navigation, snapsmack_filmstrip_for($repository, $settings)
            );
        }
        if ($item !== null) return $skin === 'game-on'
            ? snapsmack_game_on_photo_response($repository, $item, $settings, $navigation, $perPage, $fragment)
            : ($skin === 'instant-camera'
            ? snapsmack_instant_camera_photo_response($repository, $item, $settings, $navigation, $perPage, $fragment)
            : (in_array($skin, $gridModalSkins, true) || snapsmack_declared_grid_prefix($skin) !== ''
            ? snapsmack_grid_modal_photo_response($repository, $item, $settings, $navigation, $perPage, $fragment, $skin)
            : (snapsmack_photo_response($repository, $item, $navigation)
                + ['filmstrip' => snapsmack_filmstrip_for($repository, $settings)])));
        $pageItem = $slug !== '' ? $repository->activePageBySlug($slug) : null;
        if ($pageItem !== null) return ['status' => 200, 'kind' => 'page', 'item' => $pageItem, 'navigation' => $navigation];
    }

    // Long-form links use a root slug. Keep the existing photograph and page
    // precedence, then resolve a published story on long-form sites.
    if ($route === 'resolve' || $route === 'post') {
        if ($route === 'resolve') {
            $item = $slug !== '' && ($settings['site_mode'] ?? '') === 'smacktalk'
                ? $repository->postBySlug($slug, 'longform') : null;
        } else {
            $item = $slug !== '' ? $repository->postBySlug($slug) : $repository->postById($id);
        }
        if ($item === null) return ['status' => 404, 'kind' => 'not_found', 'navigation' => $navigation];
        return ['status' => 200, 'kind' => 'post', 'item' => $item,
            'photographs' => $repository->photographsForPost((int)$item['id']),
            'comments' => $repository->approvedComments(null, (int)$item['id']), 'navigation' => $navigation];
    }

    if ($route === 'landing' || $route === 'blog') {
        $mode = (string)($settings['site_mode'] ?? 'photoblog');
        $homepageMode = (string)($settings['homepage_mode'] ?? 'latest_post');
        $skinHasLanding = !empty($settings['skin_has_landing']);
        // THE BLOG ROUTE IS THE LANDING ROUTE WITHOUT THE HOMEPAGE OVERRIDE.
        // When the owner moves the homepage to a static page, the image feed
        // needs somewhere to live, and the navigation adds a BLOG link saying
        // so (core/skin-view-model.php adds it on exactly that setting). That
        // link pointed at a route which then served the static homepage back,
        // so BLOG and HOME were the same page. Everything below this line is
        // the landing contract unchanged; only the static-page branch is
        // skipped, because serving the homepage here is the whole defect.
        // BLOG IS THE LATEST-POST HOMEPAGE, MOVED.
        //
        // When the owner puts a static page on the front door, the image feed
        // does not become a grid -- it becomes whatever that skin's home view
        // always was, at a different address. For a skin with no landing
        // template of its own that is the SOLO newest photograph, which is the
        // SMACKONEOUT contract: one image, one post. Sean: "blog is supposed
        // to bring up the landing page which is a solo page."
        //
        // My first repair sent the blog route down the feed path and gave him
        // a grid of thumbnails on foundtextures.ca, which runs TRUE GRIT
        // (features.has_landing false). Saying latest_post here hands the
        // decision back to the two branches below, which already know how each
        // skin opens: TRUE GRIT gets the solo page, CHAPLIN gets its landing
        // feed because it declares a landing. No skin list, no second contract.
        //
        // It also means the static_page condition below is left literally as it
        // was, which tests/photofri-presentation-recovery-regression.php
        // asserts because that contract was recovered once already.
        $isBlogRoute = ($route === 'blog');
        if ($isBlogRoute) $homepageMode = 'latest_post';
        if ($homepageMode === 'static_page') {
            $homepage = $repository->activePageById((int)($settings['homepage_page_id'] ?? 0));
            if ($homepage !== null) {
                return ['status' => 200, 'kind' => 'page', 'item' => $homepage,
                    'navigation' => $navigation, 'is_homepage' => true];
            }
        }
        // This is the original SMACKONEOUT contract, now expressed without
        // letting skins execute application code: latest-post homepages use
        // the solo-photo response unless the skin explicitly owns a landing.
        // Archive/static choices remain landing routes and are not overridden.
        if ($homepageMode === 'latest_post' && !$skinHasLanding) {
            $latest = $repository->photographLanding(1, 0);
            $latestId = (int)($latest[0]['id'] ?? 0);
            $item = $latestId > 0 ? $repository->photographById($latestId) : null;
            if ($item !== null) {
                // A latest-post homepage IS the solo page, so it gets the
                // filmstrip on the same owner switch as the other two routes.
                return snapsmack_photo_response($repository, $item, $navigation)
                    + ['filmstrip' => snapsmack_filmstrip_for($repository, $settings)];
            }
        }
        $items = $skin === 'glide'
            ? $repository->randomPhotographs(200)
            : ($mode === 'smacktalk'
            ? $repository->longformLanding($perPage, $offset)
            : snapsmack_grid_landing_items($repository, $settings, $skin, $perPage, $offset));
        if ($skin === 'glide' || $skin === 'slickr' || $mode === 'smacktalk') {
            $items = snapsmack_grid_frame_items($items, $settings, $skin);
        }
        $rows = [];
        if ($skin === 'heuristic') $items = snapsmack_heuristic_items($items, (string)($settings['he_infomatic_map'] ?? ''));
        if ($skin === 'glide') {
            $rows = array_fill(0, 9, []);
            foreach ($items as $index => $item) {
                [$width, $height] = snapsmack_presentation_dimensions($item, 3, 2);
                $item['presentation_aspect'] = $width . '/' . $height;
                $items[$index] = $item;
                $rows[$index % 9][] = $item;
            }
        }
        $sliderItems = in_array($skin, ['galleria', 'hip-to-be-square'], true)
            ? array_slice($items, 0, 20)
            : [];
        if ($skin === 'show-n-tell' && ((string)($settings['htbs_slider_enabled'] ?? '1') !== '0')) {
            $assetIds = json_decode((string)($settings['htbs_slider_assets'] ?? '[]'), true);
            $sliderMax = max(1, min(30, (int)($settings['htbs_slider_max'] ?? 10)));
            $assets = $repository->publicAssetsByIds(is_array($assetIds) ? array_slice($assetIds, 0, $sliderMax) : []);
            $imageOverlay = (($settings['htbs_overlay_source'] ?? 'global') === 'image');
            foreach ($assets as $asset) {
                $sliderItems[] = [
                    'img_file' => (string)($asset['asset_path'] ?? ''),
                    'img_alt' => (string)($asset['asset_name'] ?? ''),
                    'overlay_name' => $imageOverlay ? (string)($asset['asset_name'] ?? '') : (string)($settings['htbs_overlay_name'] ?? ''),
                    'overlay_tagline' => $imageOverlay ? '' : (string)($settings['htbs_overlay_tagline'] ?? ''),
                ];
            }
        }
        $totalCount = $mode === 'smacktalk' ? 0 : ($mode === 'carousel'
            ? $repository->publishedPostCount() : $repository->publishedPhotographCount());
        // A full batch may have a successor; a short batch is definitively the
        // end. This follows the actual filtered landing query instead of a
        // broader site-wide count that can include posts without usable covers.
        $nextLandingPage = count($items) === $perPage ? $page + 1 : 0;
        // THE HERO'S NEIGHBOURS, so a landing skin can draw the bottom photo
        // navigation. A skin that declares has_landing gets the feed response
        // instead of the photo response, and the feed response carried no
        // previous / next / first / last -- so CHAPLIN's landing rendered an
        // empty <div id="infobox" aria-hidden="true"></div> where the owner's
        // reference capture shows PREV | FIRST | INFO | COMMENTS | LAST |
        // NEXT. Codex, measuring the live page at 1920: "blank bottom photo
        // nav persist."
        //
        // Computed with the SAME four repository calls snapsmack_photo_response
        // uses, so the two paths cannot disagree about what "next" means, and
        // only when there is a hero to be adjacent to. Four indexed lookups on
        // a page that already ran a feed query; the keys are additive and inert
        // for any skin that does not read them.
        $heroId = (int)($items[0]['id'] ?? 0);
        $heroNav = ['previous' => [], 'next' => [], 'first' => [], 'last' => [],
                    'comments' => [], 'comments_enabled' => false];
        if ($heroId > 0) {
            $heroNav['previous'] = snapsmack_photo_destination($repository->adjacentPhotograph($heroId, false));
            $heroNav['next']     = snapsmack_photo_destination($repository->adjacentPhotograph($heroId, true));
            $heroNav['first']    = snapsmack_photo_destination($repository->photographBoundary(false));
            $heroNav['last']     = snapsmack_photo_destination($repository->photographBoundary(true));
            $heroNav['comments'] = $repository->approvedComments($heroId, null);
            $heroNav['comments_enabled'] = !empty($items[0]['allow_comments']);
        }

        return ['status' => 200, 'kind' => 'landing', 'mode' => $mode, 'items' => $items,
            'previous' => $heroNav['previous'], 'next' => $heroNav['next'],
            'first' => $heroNav['first'], 'last' => $heroNav['last'],
            'comments' => $heroNav['comments'], 'comments_enabled' => $heroNav['comments_enabled'],
            'puzzle_items' => $skin === 'game-on' ? array_map('snapsmack_game_on_focus_item', $repository->gameOnPuzzlePhotographs()) : [],
            'rows' => $rows, 'total_pages' => 1, 'next_page' => $nextLandingPage,
            'slider_items' => $sliderItems, 'navigation' => $navigation, 'page' => $page,
            'photo_count' => $totalCount];
    }
    if ($route === 'photo') {
        $item = $slug !== '' ? $repository->photographBySlug($slug) : $repository->photographById($id);
        if ($item === null) return ['status' => 404, 'kind' => 'not_found', 'navigation' => $navigation];
        $gridModalSkins = ['the-grid', 'aurora', 'sudden-impact', 'parade', 'jive-turkey', 'heuristic', 'sliders'];
        $filmstrip = snapsmack_filmstrip_for($repository, $settings);
        if ($photoPostCarousel) {
            return snapsmack_photogram_photo_response(
                $repository, snapsmack_game_on_focus_item($item), $navigation, $filmstrip
            );
        }
        return $skin === 'game-on'
            ? snapsmack_game_on_photo_response($repository, $item, $settings, $navigation, $perPage, $fragment)
            : ($skin === 'instant-camera'
            ? snapsmack_instant_camera_photo_response($repository, $item, $settings, $navigation, $perPage, $fragment)
            : (in_array($skin, $gridModalSkins, true) || snapsmack_declared_grid_prefix($skin) !== ''
            ? snapsmack_grid_modal_photo_response($repository, $item, $settings, $navigation, $perPage, $fragment, $skin)
            : (snapsmack_photo_response($repository, snapsmack_game_on_focus_item($item), $navigation)
                + ['filmstrip' => $filmstrip])));
    }
    if ($route === 'archive') {
        // DEFAULT LAYOUT -> DISABLED turns the archive off. archive.php sends
        // it home (archive.php:121) and so does the SMACKTALK controller; this
        // photoblog strict path never checked, so CHAPLIN and every other
        // strict photoblog skin kept serving /archive (PM 16620 item 4).
        $_pc_manifest = [];
        if ($skin !== '') {
            if (function_exists('load_skin_manifest')) {
                $_pc_manifest = load_skin_manifest($skin);
            } else {
                $_pc_mpath = dirname(__DIR__) . '/skins/' . basename($skin) . '/manifest.json';
                if (is_file($_pc_mpath)) {
                    $_pc_decoded = json_decode((string)file_get_contents($_pc_mpath), true);
                    if (is_array($_pc_decoded)) $_pc_manifest = $_pc_decoded;
                }
            }
        }
        $_pc_no_archive = !empty($_pc_manifest['features']['instagram_mode'])
            || (isset($_pc_manifest['features']['supports_archive']) && $_pc_manifest['features']['supports_archive'] === false);
        if (($settings['archive_layout'] ?? 'square') === 'none' || $_pc_no_archive) {
            return ['status' => 302, 'kind' => 'redirect', 'redirect' => defined('BASE_URL') ? BASE_URL : '/',
                'navigation' => $navigation];
        }
        $categoryId = max(0, (int)($request['category_id'] ?? 0));
        $albumId = max(0, (int)($request['album_id'] ?? 0));
        // SS-1290: the filter bar's f[] selections (core/archive-filter.php).
        $filters = is_array($request['filters'] ?? null) ? $request['filters'] : [];
        $total = $repository->archivePhotographCount($categoryId, $albumId, $filters);
        $album = null;
        if ($albumId > 0) {
            $row = $repository->publicAlbum($albumId);
            if ($row) {
                $photos = max(0, (int)($row['photograph_count'] ?? 0));
                $views  = max(0, (int)($row['view_count'] ?? 0));
                $album = [
                    'name' => (string)($row['album_name'] ?? ''),
                    'photo_count' => $photos,
                    'view_count' => $views,
                    'photo_count_display' => number_format($photos) . ($photos === 1 ? ' photo' : ' photos'),
                    'view_count_display' => number_format($views) . ($views === 1 ? ' view' : ' views'),
                ];
            }
        }
        return ['status' => 200, 'kind' => 'archive', 'album' => $album,
            'items' => $repository->archivePhotographs($perPage, $offset, $categoryId, $albumId, '', $filters),
            'navigation' => $navigation, 'page' => $page, 'per_page' => $perPage,
            'taxonomy' => ['category_id' => $categoryId, 'album_id' => $albumId, 'filters' => $filters],
            'total_count' => $total, 'total_pages' => (int)ceil($total / $perPage),
            'has_more' => ($offset + $perPage) < $total,
            'previous_page' => $page > 1 ? $page - 1 : null,
            'next_page' => ($offset + $perPage) < $total ? $page + 1 : null];
    }
    if ($route === 'page') {
        $item = $slug !== '' ? $repository->activePageBySlug($slug) : null;
        return $item === null
            ? ['status' => 404, 'kind' => 'not_found', 'navigation' => $navigation]
            : ['status' => 200, 'kind' => 'page', 'item' => $item, 'navigation' => $navigation];
    }
    if ($route === 'blogroll') {
        if (($settings['blogroll_enabled'] ?? '1') !== '1') {
            return ['status' => 404, 'kind' => 'not_found', 'navigation' => $navigation];
        }
        // SS-1800: peers A to Z, the owner's own fleet last, on every skin.
        // The grouping and the order live in core/blogroll-groups.php, which
        // the SMACKTALK controller also calls.
        require_once __DIR__ . '/blogroll-groups.php';
        $bounded = snapsmack_blogroll_groups($repository->blogrollPeers(), $settings);
        return ['status' => 200, 'kind' => 'blogroll', 'page_title' => 'BLOGROLL',
            'blogroll_groups' => $bounded, 'navigation' => $navigation];
    }
    if ($route === 'search') {
        $query = trim((string)($request['query'] ?? ''));
        $results = $query === '' ? ['photographs' => [], 'posts' => []]
            : $repository->search($query, $perPage, $offset, !empty($request['search_json']));
        if (!empty($request['search_json'])) {
            require_once __DIR__ . '/api-input-safety.php';
            $downloadsEnabled = ($settings['global_downloads_enabled'] ?? '0') === '1';
            $photos = array_map(static function (array $row) use ($downloadsEnabled): array {
                $file = snap_validate_url($row['img_file']);
                $thumb = snap_validate_url($row['img_thumb_aspect'] ?: $row['img_thumb_square']);
                return [
                    'id' => (int)$row['id'],
                    'title' => (string)$row['img_title'],
                    'description' => (string)$row['img_description'],
                    'full_url' => $file,
                    'thumb_url' => $thumb ?: $file,
                    'source_page_url' => snap_route_url_raw('photo', ['slug' => $row['img_slug']]),
                    'rights_status' => $row['rights_status'],
                    'licence' => (string)($row['img_license'] ?? ''),
                    'highres_download_url' => $downloadsEnabled
                        ? (snap_api_safe_link((string)($row['download_url'] ?? '')) ?? '') : '',
                ];
            }, $results['photographs']);
            return ['status' => 200, 'kind' => 'search', 'search_json' => [
                'photos' => $photos,
                'next_page' => count($photos) === $perPage ? $page + 1 : null,
            ]];
        }
        if ($skin === 'slickr') {
            $results['photographs'] = snapsmack_grid_frame_items(
                $results['photographs'] ?? [], $settings, $skin
            );
        }
        $nextSearchPage = count($results['photographs'] ?? []) === $perPage ? $page + 1 : 0;
        return ['status' => 200, 'kind' => 'search', 'query' => $query,
            'results' => $results, 'navigation' => $navigation, 'page' => $page,
            'per_page' => $perPage, 'next_page' => $nextSearchPage,
            'has_more' => $nextSearchPage > 0];
    }
    if ($route === 'hashtag') {
        $total = $slug === '' ? 0 : $repository->hashtagPhotographCount($slug);
        return ['status' => 200, 'kind' => 'hashtag', 'slug' => $slug,
            'items' => $slug === '' ? [] : $repository->hashtagPhotographs($slug, $perPage, $offset),
            'navigation' => $navigation, 'page' => $page, 'per_page' => $perPage,
            'total_count' => $total, 'total_pages' => (int)ceil($total / $perPage),
            'has_more' => ($offset + $perPage) < $total,
            'previous_page' => $page > 1 ? $page - 1 : null,
            'next_page' => ($offset + $perPage) < $total ? $page + 1 : null];
    }
    if ($route === 'albums') {
        $items = $repository->publicAlbums();
        if ($skin === 'slickr') {
            foreach ($items as &$item) {
                $count = max(0, (int)($item['photograph_count'] ?? 0));
                $item['presentation_id'] = max(0, (int)($item['id'] ?? 0));
                $item['presentation_count'] = number_format($count) . ($count === 1 ? ' photo' : ' photos');
            }
            unset($item);
        }
        return ['status' => 200, 'kind' => 'albums', 'items' => snapsmack_cover_cards($repository, $items, 'albums'), 'navigation' => $navigation];
    }
    if ($route === 'collections') {
        $sort = (string)($request['sort'] ?? '');
        if (!in_array($sort, ['manual', 'alphabetical', 'newest', 'oldest'], true)) $sort = 'manual';
        $items = $repository->publicCollections($sort);
        if ($skin === 'slickr') {
            foreach ($items as &$item) {
                $count = max(0, (int)($item['photograph_count'] ?? 0));
                $item['presentation_count'] = number_format($count) . ($count === 1 ? ' image' : ' images');
                $timestamp = strtotime((string)($item['latest_date'] ?? ''));
                $item['presentation_posted'] = $timestamp === false ? '' : 'Posted ' . date('j F Y', $timestamp);
            }
            unset($item);
        }
        return ['status' => 200, 'kind' => 'collections', 'items' => snapsmack_cover_cards($repository, $items, 'collections'),
            'sort' => $sort,
            'sort_options' => ['manual' => 'Manual', 'alphabetical' => 'A → Z',
                               'newest' => 'Newest', 'oldest' => 'Oldest'],
            'navigation' => $navigation];
    }
    if ($route === 'collection') {
        $collections = array_values(array_filter($repository->publicCollections(), static fn(array $row): bool => ($row['slug'] ?? '') === $slug));
        if (!$collections) return ['status' => 404, 'kind' => 'not_found', 'navigation' => $navigation];
        // SS-2018. The skin's own archive grid, holding this collection's
        // photographs under its name. No skin has a layout for a collection.
        $items = $repository->collectionPhotographs((int)$collections[0]['id']);
        $about = trim((string)($collections[0]['description'] ?? ''));
        return ['status' => 200, 'kind' => 'archive', 'items' => $items,
            // SLICKR names an album archive from 'album'; a collection reads the same there.
            'album' => ['name' => (string)$collections[0]['title'],
                'photo_count_display' => number_format(count($items)) . (count($items) === 1 ? ' photo' : ' photos'),
                'view_count_display' => $about !== '' ? $about : 'collection'],
            'collection_heading' => ['title' => (string)$collections[0]['title'],
                'description' => $about],
            'page_title' => (string)$collections[0]['title'], 'navigation' => $navigation,
            'page' => 1, 'total_pages' => 1, 'has_more' => false, 'previous_page' => null, 'next_page' => null];
    }
    return ['status' => 404, 'kind' => 'not_found', 'navigation' => $navigation];
}
// ===== SNAPSMACK EOF =====
