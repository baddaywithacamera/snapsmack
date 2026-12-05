<?php defined('SNAPSMACK_SKIN_RENDER') || exit;
require_once __DIR__ . '/public-route-aliases.php';
require_once __DIR__ . '/archive-pane.php'; ?>
<?php
// The visitor's resolved choice, not the stored default. See core/archive-pane.php:
// this used to re-derive the layout from site.archive_layout and so ignored the URL
// and the cookie, which is why ?layout=thumbs showed the wall and the T button lied.
$archivePane = snap_archive_pane($view);
?>
<!doctype html>
<html lang="<?php echo snap_escape_attr($view['site']['language']); ?>" dir="<?php echo snap_escape_attr($view['site']['direction']); ?>" data-archive-layout="<?php echo snap_escape_attr($archivePane); ?>">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo snap_escape_html($view['response']['page_title'] ?? $view['site']['site_name']); ?></title>
<link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['base_style_url'] ?? ''); ?>"><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['skin_style_url']); ?>">
<?php if (!empty($view['site']['skin_variant_url'])): ?><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['skin_variant_url']); ?>"><?php endif; ?>
<?php echo snap_render_html($view['site']['skin_custom_style'] ?? ''); ?><?php echo snap_render_html($view['site']['skin_presentation']['style'] ?? ''); ?>
</head>
<?php $kind = (string)($view['response']['kind'] ?? ''); $bodyClass = in_array($kind, ['landing', 'archive', 'hashtag', 'albums', 'collections'], true) ? 'archive-page' : (in_array($kind, ['page', 'collection', 'blogroll'], true) ? 'static-transmission' : ''); ?>
<body class="50-shades-of-noah-grey-v2 <?php echo snap_escape_attr($bodyClass); ?>"><div id="page-wrapper"><main id="scroll-stage" class="public-content">
<header id="fsog-header" class="site-header fsog-header" data-sticky-header><div class="fsog-header-inside">
<div class="logo-area"><a href="<?php echo snap_route_url('home'); ?>"><h1 class="site-title-text"><?php echo snap_escape_html($view['site']['site_name']); ?></h1></a></div>
<?php /* SS-1435: the flat 'navigation' component prints no children, so a Menu Manager child never appeared. Same wrapper it printed, filled by the tree renderer twelve skins use; the skin already styles .nav-has-children and .nav-submenu. */ ?>
<nav class="navigation" aria-label="Primary"><ul class="nav-menu"><?php echo snap_render_html(snap_render_component('navigation-tree', ['items' => $view['response']['navigation'] ?? []])); ?></ul></nav>
</div></header>

<?php if (in_array(($view['response']['kind'] ?? ''), ['photo', 'post', 'collection'], true)): ?>
<?php $item = is_array($view['response']['item'] ?? null) ? $view['response']['item'] : []; ?>
<article id="fsog-photobox" class="h-entry single-image-page"><div class="fsog-photo-wrap">
<?php if (!empty($item['img_file']) || !empty($item['featured_image_path'])): ?><img src="<?php echo snap_escape_url($item['img_file'] ?? $item['featured_image_path']); ?>" alt="<?php echo snap_escape_attr($item['img_alt'] ?? $item['img_title'] ?? ''); ?>" class="fsog-image post-image u-photo" id="main-image"><?php endif; ?>
</div></article>
<div id="infobox"><?php echo snap_render_html(snap_render_component('photo-navigation', [
    'item' => $item, 'previous' => $view['response']['previous'] ?? [], 'first' => $view['response']['first'] ?? [],
    'last' => $view['response']['last'] ?? [], 'next' => $view['response']['next'] ?? [],
    'comments' => $view['response']['comments'] ?? [], 'comments_enabled' => $view['response']['comments_enabled'] ?? true,
])); ?></div>
<div id="footer"><div id="pane-info" class="footer-pane">
<h2 class="p-name photo-title-footer"><?php echo snap_escape_html($item['img_title'] ?? $item['title'] ?? $item['name'] ?? ''); ?></h2>
<div class="description entry-content e-content"><?php echo snap_render_html($item['content'] ?? $item['description'] ?? $item['img_description'] ?? ''); ?></div>
<?php if (!empty($item['tags'])): ?><div class="fsog-tags"><?php foreach ($item['tags'] as $tag): ?><a class="fsog-tag" href="<?php echo snap_escape_url($tag['url'] ?? snap_route_url('hashtag', ['slug' => $tag['slug'] ?? ''])); ?>">#<?php echo snap_escape_html($tag['slug'] ?? $tag['name'] ?? ''); ?></a><?php endforeach; ?></div><?php endif; ?>
<?php $technical = is_array($item['technical'] ?? null) ? $item['technical'] : (is_array($item['exif'] ?? null) ? $item['exif'] : []); ?>
<?php if ($technical): ?><div class="meta"><div class="meta-header">TECHNICAL SPECIFICATIONS</div><table class="exif-table"><?php foreach ($technical as $label => $value): ?><?php if ((string)$value !== '' && (string)$value !== 'N/A'): ?><tr><td class="exif-label"><?php echo snap_escape_html($label); ?></td><td class="exif-value"><?php echo snap_escape_html($value); ?></td></tr><?php endif; ?><?php endforeach; ?></table></div><?php endif; ?>
</div><div id="pane-comments" class="footer-pane"><?php echo snap_render_html(snap_render_component('comments', ['items' => $view['response']['comments'] ?? []])); ?></div></div>
<?php elseif (($view['response']['kind'] ?? '') === 'page'): ?>
<?php
// A static page is not a photograph. It used to render through the skin's
// own skin-page.php, deleted on 2026-09-28, after which pages fell into the
// photograph branch and came out with photo navigation and an empty
// technical-specifications slot. This is that file's structure: the skin
// still styles .static-content, .static-page-title, .description and
// #photobox.page-hero, and until now emitted none of them.
$pageItem = is_array($view['response']['item'] ?? null) ? $view['response']['item'] : [];
$pageHero = trim((string)($pageItem['image_asset'] ?? ''));
$pageBase = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') . '/' : '/';
?>
<div class="static-content">
<h1 class="static-page-title"><?php echo snap_escape_html($pageItem['title'] ?? $view['response']['page_title'] ?? ''); ?></h1>
<?php if ($pageHero !== ''): ?><div id="photobox" class="page-hero"><div class="main-photo"><img src="<?php echo snap_escape_url($pageBase . ltrim($pageHero, '/')); ?>" class="post-image" alt="<?php echo snap_escape_attr($pageItem['title'] ?? ''); ?>"></div></div><?php endif; ?>
<div class="description entry-content e-content"><?php echo snap_render_html($pageItem['content'] ?? $pageItem['description'] ?? ''); ?></div>
</div>
<?php elseif (($view['response']['kind'] ?? '') === 'blogroll'): ?>
<div class="static-content static-content--list"><div class="blogroll-canvas">
<h1 class="static-page-title"><?php echo snap_escape_html($view['response']['page_title'] ?? 'Blogroll'); ?></h1>
<?php echo snap_render_html(snap_render_component('blogroll', ['groups' => $view['response']['blogroll_groups'] ?? []])); ?>
</div>
</div>
<?php elseif (($view['response']['kind'] ?? '') === 'search'): ?><?php echo snap_render_html(snap_render_component('search-results', ['results' => $view['response']['results'] ?? [], 'query' => $view['response']['query'] ?? '', 'page_title' => $view['response']['page_title'] ?? ''])); ?><?php else: ?>
<?php
// The archive's control row, below the header and above the grids, exactly
// where this skin has always carried it. It is a shared component: it brings
// no navigation of its own, so the header and menus above are untouched.
echo snap_render_html(snap_render_component('archive-filters', [
    // The skin's own Main Canvas Width control, which is what caps the
    // header, the photo wrap and both grids. There is no separate archive
    // width setting; passing one that does not exist left the row uncapped
    // and its docked controls outside the photographs.
    'content_width' => (string)($view['site']['skin_presentation']['options']['main_canvas_width'] ?? ''),
    // Not snap_route_url('archive'): that returns the literal /archive, which
    // is exactly the unregistered path that sent six sites into a redirect
    // loop. The guarded helper returns the site's real archive slug, or
    // ?view=archive, which the strict controller always renders.
    'show_all_url'  => snapsmack_legacy_archive_target(
        defined('BASE_URL') ? (string)BASE_URL : '/',
        (array)($view['route_aliases'] ?? $view['site']['route_aliases'] ?? []),
        (string)($view['site']['site_mode'] ?? '')
    ),
    'query'         => (string)($view['response']['query'] ?? ''),
    'selected'      => (array)($view['response']['active_filters'] ?? []),
    'filters'       => (array)($view['site']['crop_circles']['filters'] ?? []),
    'search'        => (array)($view['site']['crop_circles']['search'] ?? []),
    'layouts'       => (array)($view['response']['archive_layouts'] ?? []),
    // The two calendar flags, which reached no strict skin in any form until
    // the shared resolver put them on the response.
    'calendar'      => (array)($view['response']['archive_calendar'] ?? []),
]));
?>
<section id="browse-grid" class="fsog-archive-grid archive-grid h-feed"<?php if ($archivePane !== 'thumbs'): ?> data-pane-hidden="1"<?php endif; ?>><?php foreach (($view['response']['items'] ?? []) as $archiveItem): ?><?php $archiveWidth = max(1, (int)($archiveItem['img_width'] ?? 1)); $archiveHeight = max(1, (int)($archiveItem['img_height'] ?? 1)); $archiveThumbStyle = ((string)($archiveItem['thumb_style'] ?? 'cropped')) === 'square' ? 'square' : 'cropped'; $archiveRatio = $archiveThumbStyle === 'square' ? 1.0 : max(2 / 3, min(3 / 2, $archiveWidth / $archiveHeight)); $archiveThumb = (string)($archiveItem['thumb_url'] ?? ''); if ($archiveThumb === '') { $archiveThumb = $archiveThumbStyle === 'square' ? (string)($archiveItem['img_thumb_square'] ?? $archiveItem['img_thumb_aspect'] ?? $archiveItem['img_file'] ?? '') : (string)($archiveItem['img_thumb_aspect'] ?? $archiveItem['img_thumb_square'] ?? $archiveItem['img_file'] ?? ''); } ?><a class="fsog-archive-item" href="<?php echo snap_escape_url($archiveItem['url'] ?? snap_route_url('photo', ['slug' => $archiveItem['img_slug'] ?? ''])); ?>" title="<?php echo snap_escape_attr($archiveItem['img_title'] ?? ''); ?>"><?php if ($archiveThumb !== ''): ?><div class="fsog-thumb<?php if ($archiveRatio < 1): ?> fsog-thumb-portrait<?php endif; ?>" style="aspect-ratio:<?php echo snap_escape_attr(round($archiveRatio, 4)); ?>"><?php echo snap_render_html(snap_render_component('image', ['url' => $archiveThumb, 'alt' => $archiveItem['img_alt'] ?? $archiveItem['img_title'] ?? ''])); ?></div><?php endif; ?><div class="fsog-archive-title"><?php echo snap_escape_html($archiveItem['img_title'] ?? $archiveItem['title'] ?? $archiveItem['name'] ?? ''); ?></div></a><?php endforeach; ?></section>
<section id="justified-grid" class="<?php echo snap_escape_attr(($view['site']['skin_presentation']['options']['masonry_layout'] ?? '') === 'columns' ? 'ss-masonry' : (($view['site']['skin_presentation']['options']['masonry_layout'] ?? '') === 'square' ? 'ss-square-wall' : 'ss-scroll-wall')); ?>" data-masonry-layout="<?php echo snap_escape_attr($view['site']['skin_presentation']['options']['masonry_layout'] ?? ''); ?>"<?php if ($archivePane === 'thumbs'): ?> data-pane-hidden="1"<?php endif; ?>><?php foreach (($view['response']['items'] ?? []) as $archiveItem): ?><?php echo snap_render_html(snap_render_component('wall-tile', ['item' => $archiveItem])); ?><?php endforeach; ?></section>
<?php
// Without this the wall shows only its first page and can never show more.
// ss-engine-rows.js watches for a .scroll-wall-sentinel carrying data-next
// and data-has-more and fetches the next batch of tiles as it nears the
// viewport; SCROLL has carried one all along, 50 Shades never did, so an
// archive of hundreds of photographs stopped at the first 25. The controller
// already returns next_page, has_more and total_count -- nothing but this
// marker was missing.
?>
<?php if (!empty($view['response']['next_page'])): ?><div class="scroll-wall-sentinel" data-next="<?php echo snap_escape_attr($view['response']['next_page']); ?>" data-has-more="1" aria-hidden="true"></div><?php endif; ?>
<?php endif; ?>
<footer id="system-footer" class="site-footer fsog-footer<?php if (!empty($view['site']['footer']['lowercase'])): ?> footer-lowercase<?php endif; ?>"><div class="inside"><?php echo snap_render_html(snap_render_component('footer', ['footer' => $view['site']['footer'] ?? []])); ?></div></footer>
</main></div>
<?php echo snap_render_html($view['before_assets'] ?? ''); ?><?php echo snap_render_html(snap_render_component('registered-assets', ['assets' => $view['site']['registered_assets'] ?? []])); ?><?php echo snap_render_html($view['site']['owner_custom_code'] ?? ''); ?>
</body></html>
