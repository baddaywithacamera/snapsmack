<?php defined('SNAPSMACK_SKIN_RENDER') || exit; /* SNAPSMACK_EOF_HEADER: final line must contain SNAPSMACK EOF. */ ?>
<!doctype html>
<html lang="<?php echo snap_escape_attr($view['site']['language']); ?>" dir="<?php echo snap_escape_attr($view['site']['direction']); ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?php echo snap_escape_html($view['response']['page_title'] ?? $view['site']['site_name']); ?></title>
    <link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['base_style_url'] ?? ''); ?>"><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['skin_style_url']); ?>">
    <?php echo snap_render_html($view['site']['skin_presentation']['style'] ?? ''); ?>
    <?php echo snap_render_html($view['site']['skin_custom_style'] ?? ''); ?>
</head>
<body class="telegram-v2">
<nav class="navigation" aria-label="Primary"><div class="section-inner"><ul class="main-menu"><?php echo snap_render_html(snap_render_component('navigation-tree', ['items' => $view['response']['navigation'] ?? []])); ?></ul><button class="nav-toggle" type="button" aria-label="Toggle navigation"><span class="bars"><span class="bar"></span><span class="bar"></span><span class="bar"></span></span></button><div class="mobile-navigation"><ul class="mobile-menu"><?php echo snap_render_html(snap_render_component('navigation-tree', ['items' => $view['response']['navigation'] ?? []])); ?></ul></div></div></nav>
<div class="header-image" aria-hidden="true"><?php if (!empty($view['site']['skin_presentation']['header_media']['image'])): ?><img class="header-media-image" src="<?php echo snap_escape_url($view['site']['skin_presentation']['header_media']['image']); ?>" alt=""><?php endif; ?></div>
<header class="site-header header section-inner" data-sticky-header="false">
    <a class="site-title" href="<?php echo snap_route_url('home'); ?>"><?php if (!empty($view['site']['skin_presentation']['header_media']['logo'])): ?><img class="site-logo<?php if (!empty($view['site']['skin_presentation']['header_media']['retina'])): ?> site-logo-retina<?php endif; ?>" src="<?php echo snap_escape_url($view['site']['skin_presentation']['header_media']['logo']); ?>" alt="<?php echo snap_escape_attr($view['site']['site_name']); ?>"><?php else: ?><?php echo snap_escape_html($view['site']['site_name']); ?><?php endif; ?></a>
    <?php if (!empty($view['site']['skin_presentation']['header_media']['show_tagline']) && !empty($view['site']['tagline'])): ?>
        <p class="site-tagline blog-description"><?php echo snap_escape_html($view['site']['tagline']); ?></p>
    <?php endif; ?>
</header>

<main class="post-inner telegram-reading-column">
<?php if (($view['response']['kind'] ?? '') === 'blogroll'): ?><div class="blogroll-page"><div class="blogroll-canvas"><h1 class="static-page-title blogroll-page-title"><?php echo snap_escape_html($view['response']['page_title'] ?? 'Blogroll'); ?></h1><?php echo snap_render_html(snap_render_component('blogroll', ['groups' => $view['response']['blogroll_groups'] ?? []])); ?></div></div><?php elseif (($view['response']['kind'] ?? '') === 'page'): ?><article class="telegram-post static-page"><h1><?php echo snap_escape_html($view['response']['item']['title'] ?? $view['response']['page_title'] ?? ''); ?></h1><div class="telegram-body entry-content e-content"><?php echo snap_render_html(snap_render_component('page-hero', ['item' => $view['response']['item'] ?? []])); ?><?php echo snap_render_html($view['response']['rendered_content'] ?? $view['response']['item']['content'] ?? ''); ?></div></article><?php elseif (($view['response']['kind'] ?? '') === 'single'): ?>
    <article class="telegram-post">
        <h1><?php echo snap_escape_html(($view['response']['post']['title'] ?? '')); ?></h1>
        <p class="telegram-date"><?php echo snap_escape_html(($view['response']['post']['created_at'] ?? '')); ?></p>
        <?php if (!empty($view['response']['author'])): ?><p class="telegram-date p-author h-card"><span class="p-name"><?php echo snap_escape_html($view['response']['author']); ?></span></p><?php endif; ?>
        <?php echo snap_render_html(snap_render_component('post-cover', ['post' => $view['response']['post'] ?? []])); ?>
        <div class="telegram-content"><?php echo snap_render_html($view['response']['rendered_content'] ?? ''); ?></div>
        <?php if (!empty($view['response']['colophon'])): ?>
            <aside class="telegram-colophon"><?php echo snap_escape_html($view['response']['colophon']); ?></aside>
        <?php endif; ?>
        <?php echo snap_render_html($view['response']['community'] ?? ''); ?>
    </article>
<?php elseif (($view['response']['kind'] ?? '') === 'feed'): ?>
    <section class="telegram-feed">
        <?php foreach (($view['response']['posts'] ?? []) as $post): ?>
            <article class="telegram-feed-item">
                <a href="<?php echo snap_escape_url($post['url']); ?>">
                    <?php if (!empty($post['image_url'])): ?>
                        <span class="telegram-feed-thumb"><?php echo snap_render_html(snap_render_component('image', ['url' => $post['image_url'], 'alt' => $post['title']])); ?></span>
                    <?php endif; ?>
                    <h2><?php echo snap_escape_html($post['title']); ?></h2>
                    <?php if (!empty($post['excerpt'])): ?>
                        <p class="telegram-feed-excerpt"><?php echo snap_escape_html($post['excerpt']); ?></p>
                    <?php endif; ?>
                </a>
            </article>
        <?php endforeach; ?>
    <?php if (!empty($view['response']['next_url'])): ?><?php echo snap_render_html(snap_render_component('feed-pager', ['prefix' => 'telegram', 'feed' => true, 'base' => snap_route_url('home'), 'next_url' => $view['response']['next_url'], 'next_page' => $view['response']['next_page'] ?? 0, 'grid_selector' => '.telegram-feed', 'item_selector' => '.telegram-feed > .telegram-feed-item'])); ?><?php endif; ?></section>
<?php elseif (($view['response']['kind'] ?? '') === 'archive'): ?>
    <?php echo snap_render_html(snap_render_component('search-summary', ['term' => $view['response']['search_term'] ?? '', 'posts' => $view['response']['search_posts'] ?? [], 'tiles' => $view['response']['tiles'] ?? []])); ?><section class="telegram-archive">
        <h1><?php echo snap_escape_html($view['response']['page_title'] ?? 'Archive'); ?></h1>
        <?php if (empty($view['response']['tiles'])): ?><p class="telegram-archive-empty">NO PHOTOGRAPHS YET.</p><?php else: ?>
        <div class="alfred-archive-grid"><?php foreach (($view['response']['tiles'] ?? []) as $tile): ?>
            <a href="<?php echo snap_escape_url($tile['full'] ?? ''); ?>" class="alfred-archive-tile" data-full="<?php echo snap_escape_url($tile['full'] ?? ''); ?>" data-title="<?php echo snap_escape_attr($tile['title'] ?? ''); ?>" title="<?php echo snap_escape_attr($tile['title'] ?? ''); ?>">
                <?php echo snap_render_html(snap_render_component('image', ['url' => $tile['thumb'] ?? '', 'alt' => $tile['title'] ?? ''])); ?>
            </a>
        <?php endforeach; ?></div><?php endif; ?>
    </section>
    <div id="alfred-archive-lightbox" class="alfred-lightbox" hidden role="dialog" aria-modal="true" aria-label="Photograph viewer"><button type="button" class="alfred-lb-close" aria-label="Close">&#10005;</button><button type="button" class="alfred-lb-prev" aria-label="Previous photograph">&#8249;</button><img class="alfred-lb-img" src="" alt=""><button type="button" class="alfred-lb-next" aria-label="Next photograph">&#8250;</button><p class="alfred-lb-caption"></p></div>
<?php else: ?>
    <section class="telegram-not-found"><h1>Not found</h1></section>
<?php endif; ?>
</main>

<footer class="site-footer<?php if (!empty($view['site']['footer']['lowercase'])): ?> footer-lowercase<?php endif; ?>"><div class="inside"><?php echo snap_render_html(snap_render_component('footer', ['footer' => $view['site']['footer'] ?? []])); ?></div></footer>
<?php echo snap_render_html(snap_render_component('registered-assets', ['assets' => $view['site']['registered_assets'] ?? []])); ?>
<?php echo snap_render_html($view['site']['owner_custom_code'] ?? ''); ?>
</body>
</html>
<?php // ===== SNAPSMACK EOF =====
