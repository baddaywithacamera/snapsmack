<?php defined('SNAPSMACK_SKIN_RENDER') || exit; /* SNAPSMACK_EOF_HEADER */ ?>
<!doctype html><html lang="<?php echo snap_escape_attr($view['site']['language']); ?>" dir="<?php echo snap_escape_attr($view['site']['direction']); ?>">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo snap_escape_html($view['response']['page_title'] ?? $view['site']['site_name']); ?></title><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['base_style_url'] ?? ''); ?>"><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['skin_style_url']); ?>"><?php echo snap_render_html($view['site']['skin_custom_style'] ?? ''); ?><?php echo snap_render_html($view['site']['skin_presentation']['style'] ?? ''); ?></head>
<body class="photogram-v2"><div id="pg-app"><div class="pg-content">
<?php if (($view['response']['kind'] ?? '') === 'blogroll'): ?><main class="blogroll-page" role="main"><div class="blogroll-canvas"><h1 class="static-page-title blogroll-page-title"><?php echo snap_escape_html($view['response']['page_title'] ?? 'Blogroll'); ?></h1><?php echo snap_render_html(snap_render_component('blogroll', ['groups' => $view['response']['blogroll_groups'] ?? []])); ?></div></main><?php elseif (($view['response']['kind'] ?? '') === 'landing' || ($view['response']['kind'] ?? '') === 'archive' || ($view['response']['kind'] ?? '') === 'hashtag' || ($view['response']['kind'] ?? '') === 'albums' || ($view['response']['kind'] ?? '') === 'collections'): ?>
<header class="pg-profile-header"><span class="pg-profile-header-title"><?php echo snap_escape_html($view['site']['site_name']); ?></span></header>
<section class="pg-profile" aria-label="Profile"><div class="pg-profile-top">
<?php if (!empty($view['site']['avatar_url'])): ?><div class="pg-avatar"><?php if (!empty($view['response']['about_url'])): ?><a class="pg-avatar-link" href="<?php echo snap_escape_url($view['response']['about_url']); ?>" aria-label="About"><?php endif; ?><img src="<?php echo snap_escape_url($view['site']['avatar_url']); ?>" alt="<?php echo snap_escape_attr($view['site']['site_name']); ?>" width="80" height="80"><?php if (!empty($view['response']['about_url'])): ?></a><?php endif; ?></div><?php else: ?><div class="pg-avatar-placeholder" aria-hidden="true"></div><?php endif; ?>
<div class="pg-profile-stats"><div class="pg-stat"><span class="pg-stat-count"><?php echo snap_escape_html($view['response']['photo_count_display'] ?? $view['response']['photo_count'] ?? ''); ?></span><span class="pg-stat-label">Posts</span></div><div class="pg-stat"><span class="pg-stat-count"><?php echo snap_escape_html($view['response']['like_count_display'] ?? $view['response']['like_count'] ?? ''); ?></span><span class="pg-stat-label">Likes</span></div><div class="pg-stat"><span class="pg-stat-count"><?php echo snap_escape_html($view['response']['comment_count_display'] ?? $view['response']['comment_count'] ?? ''); ?></span><span class="pg-stat-label">Comments</span></div></div></div>
<?php if (!empty($view['site']['site_description'])): ?><div class="pg-profile-bio"><p class="pg-bio-text"><?php echo snap_escape_html($view['site']['site_description']); ?></p></div><?php endif; ?></section><div class="pg-divider"></div>
<main class="pg-grid h-feed" id="pg-grid" aria-label="Photos"><?php foreach (($view['response']['items'] ?? []) as $item): ?><?php echo snap_render_html(snap_render_component('photogram-grid-cell', ['item'=>$item])); ?><?php endforeach; ?><?php if (empty($view['response']['items'])): ?><div class="pg-grid-empty">No photos yet.</div><?php endif; ?></main><?php if (!empty($view['response']['next_page'])): ?><div id="pg-grid-sentinel" class="pg-feed-sentinel pg-feed-loading" data-page="<?php echo snap_escape_attr($view['response']['next_page']); ?>" data-has-more="1" aria-hidden="true"></div><?php endif; ?>
<?php elseif (($view['response']['kind'] ?? '') === 'photo' || ($view['response']['kind'] ?? '') === 'post' || ($view['response']['kind'] ?? '') === 'collection'): ?>
<header class="pg-top-bar"><a class="pg-top-bar-btn pg-back-btn" href="<?php echo snap_route_url('home'); ?>" aria-label="Back">&#x2039;</a><span class="pg-top-bar-title">Post</span><span class="pg-top-bar-btn" aria-hidden="true">&#x2026;</span></header>
<article class="h-entry"><div class="pg-post-author"><?php if (!empty($view['site']['avatar_url'])): ?><?php if (!empty($view['response']['about_url'])): ?><a class="pg-post-avatar" href="<?php echo snap_escape_url($view['response']['about_url']); ?>" aria-label="About"><?php else: ?><span class="pg-post-avatar"><?php endif; ?><img src="<?php echo snap_escape_url($view['site']['avatar_url']); ?>" alt=""><?php if (!empty($view['response']['about_url'])): ?></a><?php else: ?></span><?php endif; ?><?php else: ?><span class="pg-post-avatar-placeholder"></span><?php endif; ?><div class="pg-post-author-info"><span class="pg-post-author-name p-author"><?php echo snap_escape_html($view['site']['site_name']); ?></span><span class="pg-post-author-sub p-name"><?php echo snap_escape_html($view['response']['item']['img_title'] ?? $view['response']['item']['title'] ?? ''); ?></span></div></div>
<?php if (($view['response']['kind'] ?? '') === 'photo' && !empty($view['response']['photographs'])): ?>
<?php echo snap_render_html(snap_render_component('photogram-carousel', ['photographs' => $view['response']['photographs'], 'community_id' => $view['response']['item']['post_id']])); ?>
<?php else: ?>
<div class="pg-post-image-wrap"><?php if (!empty($view['response']['item']['img_file']) || !empty($view['response']['item']['featured_image_path'])): ?><?php echo snap_render_html(snap_render_component('photo-download', ['link' => $view['response']['item']['download_link'] ?? []])); ?><?php echo snap_render_html(snap_render_component('image',['url'=>$view['response']['item']['img_file'] ?? $view['response']['item']['featured_image_path'],'alt'=>$view['response']['item']['img_alt'] ?? $view['response']['item']['img_title'] ?? '','class'=>'pg-post-image u-photo','attributes'=>['data-pg-lightbox'=>true]])); ?><?php endif; ?></div>
<?php endif; ?>
<div class="pg-action-bar">
    <?php if (!empty($view['response']['photo_social']['likes_enabled'])): ?>
        <button class="pg-action-btn pg-like-btn<?php if (!empty($view['response']['photo_social']['liked'])): ?> liked<?php endif; ?>"
                id="pg-like-btn" type="button"
                data-image-id="<?php echo snap_escape_attr($view['response']['photo_social']['like_target_id'] ?? ''); ?>"
                data-liked="<?php if (!empty($view['response']['photo_social']['liked'])): ?>1<?php else: ?>0<?php endif; ?>"
                aria-label="<?php echo snap_escape_attr($view['response']['photo_social']['like_label'] ?? 'Like'); ?>">
            <svg class="pg-heart-outline" width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>
            </svg>
            <svg class="pg-heart-filled" width="26" height="26" viewBox="0 0 24 24" fill="#ED4956" stroke="#ED4956" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/>
            </svg>
        </button>
    <?php endif; ?>
    <?php if (!empty($view['response']['photo_social']['comments_enabled'])): ?>
        <button class="pg-action-btn pg-comment-btn" id="pg-comment-btn" type="button" aria-label="Comment">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
            </svg>
        </button>
    <?php endif; ?>
</div>
<?php if (!empty($view['response']['photo_social']['likes_enabled'])): ?>
    <div class="pg-like-count" id="pg-like-count"><?php if (!empty($view['response']['photo_social']['like_count'])): ?><?php echo snap_escape_html($view['response']['photo_social']['like_count_display'] ?? ''); ?><?php endif; ?></div>
<?php endif; ?>
<div class="pg-caption e-content"><span class="pg-caption-username"><?php echo snap_escape_html($view['site']['site_name']); ?></span> <?php echo snap_render_html($view['response']['item']['content'] ?? $view['response']['item']['description'] ?? $view['response']['item']['img_description'] ?? ''); ?></div>
<?php if (!empty($view['response']['photo_social']['comments_enabled'])): ?>
    <button class="pg-view-comments" id="pg-open-comments" type="button"
            aria-label="<?php echo snap_escape_attr($view['response']['photo_social']['comments_aria_label'] ?? 'Open comments'); ?>"><?php echo snap_escape_html($view['response']['photo_social']['comments_label'] ?? ''); ?></button>
<?php endif; ?>
<?php if (!empty($view['response']['item']['img_date'])): ?><time class="pg-post-time dt-published" datetime="<?php echo snap_escape_attr($view['response']['item']['img_date']); ?>"><?php echo snap_escape_html($view['response']['item']['date_display'] ?? $view['response']['item']['img_date']); ?></time><?php endif; ?></article>
<?php if (!empty($view['response']['photo_social']['comments_enabled'])): ?>
    <div id="pg-sheet-backdrop"></div>
    <div id="pg-comments-sheet" role="dialog" aria-modal="true" aria-label="Comments"
         data-image-id="<?php echo snap_escape_attr($view['response']['item']['id'] ?? ''); ?>">
        <div class="pg-sheet-handle" id="pg-sheet-handle"></div>
        <div class="pg-sheet-header">
            <span class="pg-sheet-title">Comments</span>
            <button class="pg-sheet-close" id="pg-sheet-close" type="button" aria-label="Close comments">&times;</button>
        </div>
        <div class="pg-sheet-body" id="pg-sheet-body">
            <?php echo snap_render_html($view['response']['community'] ?? ''); ?>
        </div>
        <div class="pg-sheet-input-row">
            <input type="text" class="pg-sheet-input" id="pg-sheet-input"
                   placeholder="Add a comment…" maxlength="500" autocomplete="off">
            <button class="pg-sheet-send" id="pg-sheet-send" type="button" aria-label="Post comment">Post</button>
        </div>
    </div>
<?php endif; ?>
<?php elseif (($view['response']['kind'] ?? '') === 'page'): ?>
<main class="pg-page-content">
<article class="h-entry single-image-page">
<h1 class="p-name photo-title-footer pg-page-title"><?php echo snap_escape_html($view['response']['item']['img_title'] ?? $view['response']['item']['title'] ?? $view['response']['item']['name'] ?? ''); ?></h1>
<?php if (!empty($view['response']['item']['img_date']) || !empty($view['response']['item']['created_at'])): ?><time class="dt-published" datetime="<?php echo snap_escape_attr($view['response']['item']['img_date'] ?? $view['response']['item']['created_at']); ?>"><?php echo snap_escape_html($view['response']['item']['img_date'] ?? $view['response']['item']['created_at']); ?></time><?php endif; ?>
<?php if (!empty($view['site']['owner_name'])): ?><span class="p-author h-card"><span class="p-name"><?php echo snap_escape_html($view['site']['owner_name']); ?></span></span><?php endif; ?>
<?php echo snap_render_html(snap_render_component('page-hero', ['item' => $view['response']['item'] ?? []])); ?>
<div id="infobox" class="entry-content e-content static-transmission pg-page-body static-content"><?php echo snap_render_html($view['response']['item']['content'] ?? $view['response']['item']['description'] ?? $view['response']['item']['img_description'] ?? ''); ?></div>
</article>
</main>
<?php elseif (($view['response']['kind'] ?? '') === 'search'): ?><main class="pg-search-wrap"><h1 class="pg-section-label"><?php echo snap_escape_html($view['response']['page_title'] ?? 'Search'); ?></h1><?php foreach (($view['response']['results'] ?? []) as $group): ?><?php foreach ($group as $item): ?><a class="pg-search-meta" href="<?php echo snap_escape_url($item['url'] ?? '#'); ?>"><?php echo snap_escape_html($item['img_title'] ?? $item['title'] ?? ''); ?></a><?php endforeach; ?><?php endforeach; ?></main>
<?php else: ?><main class="pg-grid-empty"><h1>Not found</h1></main><?php endif; ?>
</div></div>
<nav id="pg-nav" role="navigation" aria-label="Main navigation">
    <a href="<?php echo snap_route_url('home'); ?>" class="pg-nav-tab<?php if (($view['response']['kind'] ?? '') === 'landing'): ?> active<?php endif; ?>" aria-label="Home">
        <svg class="pg-icon-outline" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9.5 12 3l9 6.5V20a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9.5Z"/><path d="M9 21v-9h6v9"/></svg>
        <svg class="pg-icon-filled" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M3 9.5 12 3l9 6.5V20a1 1 0 0 1-1 1h-5v-9H9v9H4a1 1 0 0 1-1-1V9.5Z"/></svg>
    </a>
    <a href="<?php echo snap_route_url('archive'); ?>" class="pg-nav-tab<?php if (($view['response']['kind'] ?? '') === 'archive'): ?> active<?php endif; ?>" aria-label="Browse photographs">
        <svg class="pg-icon-outline" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
        <svg class="pg-icon-filled" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
    </a>
    <a href="<?php echo snap_route_url('search'); ?>" class="pg-nav-tab<?php if (($view['response']['kind'] ?? '') === 'search'): ?> active<?php endif; ?>" aria-label="Search">
        <svg class="pg-icon-outline" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
        <svg class="pg-icon-filled" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
    </a>
    <?php if (!empty($view['response']['about_url'])): ?><a href="<?php echo snap_escape_url($view['response']['about_url']); ?>" class="pg-nav-tab<?php if (($view['response']['kind'] ?? '') === 'page'): ?> active<?php endif; ?>" aria-label="About">
        <svg class="pg-icon-outline" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        <svg class="pg-icon-filled" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
    </a><?php endif; ?>
</nav>
<?php if (($view['response']['kind'] ?? '') === 'landing'): ?><?php echo snap_render_html(snap_render_component('scroll-time', $view)); ?><?php endif; ?><?php echo snap_render_html(snap_render_component('registered-assets',['assets'=>$view['site']['registered_assets'] ?? []])); ?><?php echo snap_render_html($view['site']['owner_custom_code'] ?? ''); ?></body></html>
<?php // ===== SNAPSMACK EOF =====
