<?php defined('SNAPSMACK_SKIN_RENDER') || exit; // SNAPSMACK_EOF_HEADER ?>
<?php if (!empty($view['response']['fragment']) && ($view['response']['kind'] ?? '') === 'photo'): ?>
<?php echo snap_render_html(snap_render_component('grid-photo-fragment', ['prefix' => 'bb', 'item' => $view['response']['item'] ?? [], 'photographs' => $view['response']['photographs'] ?? [], 'comments' => $view['response']['comments'] ?? [], 'site' => $view['site']])); ?>
<?php else: ?>
<!doctype html><html lang="<?php echo snap_escape_attr($view['site']['language'] ?? 'en'); ?>" dir="<?php echo snap_escape_attr($view['site']['direction'] ?? 'ltr'); ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo snap_escape_html($view['response']['page_title'] ?? $view['site']['site_name'] ?? 'BEATBOX'); ?></title><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['base_style_url'] ?? ''); ?>"><link rel="stylesheet" href="<?php echo snap_escape_url($view['site']['skin_style_url'] ?? 'style.css'); ?>"><?php echo snap_render_html($view['site']['skin_custom_style'] ?? ''); ?><?php echo snap_render_html($view['site']['skin_presentation']['style'] ?? ''); ?></head>
<body class="beatbox-v2" data-music data-bb-bg-mode="<?php echo snap_escape_attr($view['site']['skin_presentation']['options']['bb_bg_mode'] ?? 'musical_mayhem'); ?>" data-bb-loop="1" data-bb-tracks="<?php echo snap_escape_attr($view['site']['skin_presentation']['music']['tracks'] ?? '[]'); ?>" data-bb-settings="<?php echo snap_escape_attr($view['site']['skin_presentation']['options']['bb_light_settings'] ?? ''); ?>">
<?php if (($view['site']['skin_presentation']['options']['bb_bg_mode'] ?? 'musical_mayhem') === 'musical_mayhem' || ($view['site']['skin_presentation']['options']['bb_bg_mode'] ?? 'musical_mayhem') === 'organized_mayhem'): ?>
<div data-music-bg aria-hidden="true"><div id="organized-mayhem" data-mayhem data-api-url="?ajax=mayhem" data-pan="0" data-ambient="1" data-initial-count="90" data-max-width="260" data-overlap-max="75" data-drift="1" data-drift-ms="3600" data-card-scale="0.53"<?php if (!empty($view['site']['skin_presentation']['wall_image']['url'])): ?> data-wall-image="<?php echo snap_escape_url($view['site']['skin_presentation']['wall_image']['url']); ?>" data-wall-image-every="<?php echo snap_escape_attr($view['site']['skin_presentation']['wall_image']['every'] ?? 20); ?>"<?php endif; ?> data-warp="subtle"></div><div class="bb-scrim"></div></div>
<?php endif; ?>
<?php if (($view['site']['skin_presentation']['options']['bb_profile_header'] ?? '') === '1'): ?><section class="bb-profile">
<?php if (!empty($view['site']['avatar_url'])): ?><div class="bb-profile-avatar"><img src="<?php echo snap_escape_url($view['site']['avatar_url']); ?>" alt="Profile avatar"></div><?php else: ?><div class="bb-profile-avatar"><span class="bb-profile-avatar-initials"><?php echo snap_escape_html($view['site']['site_name']); ?></span></div><?php endif; ?>
<div class="bb-profile-info"><div class="bb-profile-nameline"><h1 class="bb-profile-username"><?php echo snap_escape_html($view['site']['site_name']); ?></h1><?php if (($view['site']['skin_presentation']['options']['bb_show_tagline'] ?? '') === '1' && !empty($view['site']['tagline'])): ?><span class="bb-profile-tagline-sep">/</span><p class="bb-profile-tagline"><?php echo snap_escape_html($view['site']['tagline']); ?></p><?php endif; ?></div>
<div class="bb-profile-stats"><div class="bb-profile-stat"><span class="bb-profile-stat-num"><?php echo snap_escape_html($view['response']['photo_count'] ?? ''); ?></span><span class="bb-profile-stat-label">posts</span></div></div><?php if (!empty($view['site']['site_description'])): ?><p class="bb-profile-bio"><?php echo snap_escape_html($view['site']['site_description']); ?></p><?php endif; ?></div></section><?php endif; ?>
<nav class="bb-sticky-nav" aria-label="Site navigation"><div class="bb-sticky-nav-inner"><ul class="bb-sticky-nav-links"><?php if (!empty($view['response']['navigation'])): ?><?php echo snap_render_html(snap_render_component('navigation-tree', ['items' => $view['response']['navigation']])); ?><?php else: ?><li><a class="active" href="<?php echo snap_route_url('home'); ?>">Home</a></li><?php endif; ?></ul></div></nav>
<main id="scroll-stage">
<?php if (($view['response']['kind'] ?? '') === 'post' || ($view['response']['kind'] ?? '') === 'collection'): ?>
<article class="single-post h-entry"><h1 class="photo-title-footer p-name"><?php echo snap_escape_html($view['response']['item']['title'] ?? $view['response']['item']['img_title'] ?? ''); ?></h1>
<div id="photobox" class="post-image-wrap"><?php if (!empty($view['response']['item']['img_file']) || !empty($view['response']['item']['featured_image_path'])): ?><?php echo snap_render_html(snap_render_component('image', ['url' => $view['response']['item']['img_file'] ?? $view['response']['item']['featured_image_path'], 'alt' => $view['response']['item']['img_alt'] ?? $view['response']['item']['title'] ?? $view['response']['item']['img_title'] ?? '', 'class' => 'post-image u-photo'])); ?><?php endif; ?></div>
<?php if (!empty($view['response']['photographs'])): ?><div class="gram-strip"><?php foreach ($view['response']['photographs'] as $photograph): ?><figure><a href="<?php echo snap_route_url('photo', ['slug' => $photograph['img_slug'] ?? '']); ?>"><?php echo snap_render_html(snap_render_component('image', ['url' => $photograph['img_file'] ?? $photograph['url'] ?? '', 'alt' => $photograph['img_alt'] ?? $photograph['img_title'] ?? '', 'class' => 'post-image'])); ?></a></figure><?php endforeach; ?></div><?php endif; ?>
<div class="description entry-content e-content"><?php echo snap_render_html($view['response']['item']['content'] ?? $view['response']['item']['description'] ?? $view['response']['item']['img_description'] ?? $view['response']['rendered_content'] ?? ''); ?></div>
<nav id="infobox" aria-label="Photograph navigation"><?php if (!empty($view['response']['previous'])): ?><a rel="prev" href="<?php echo snap_escape_url($view['response']['previous']['url'] ?? snap_route_url('photo', ['slug' => $view['response']['previous']['img_slug'] ?? $view['response']['previous']['slug'] ?? ''])); ?>">Previous</a><?php endif; ?><?php if (!empty($view['response']['next'])): ?><a rel="next" href="<?php echo snap_escape_url($view['response']['next']['url'] ?? snap_route_url('photo', ['slug' => $view['response']['next']['img_slug'] ?? $view['response']['next']['slug'] ?? ''])); ?>">Next</a><?php endif; ?></nav>
<?php echo snap_render_html(snap_render_component('comments', ['items' => $view['response']['comments'] ?? []])); ?>
</article>
<?php elseif (($view['response']['kind'] ?? '') === 'page'): ?>
<article class="bb-page" data-music-ring><h1 class="static-page-title"><?php echo snap_escape_html($view['response']['item']['title'] ?? $view['response']['page_title'] ?? ''); ?></h1><?php echo snap_render_html(snap_render_component('page-hero', ['item' => $view['response']['item'] ?? []])); ?><div class="entry-content"><?php echo snap_render_html($view['response']['item']['content'] ?? $view['response']['item']['description'] ?? $view['response']['rendered_content'] ?? ''); ?></div></article>
<?php elseif (($view['response']['kind'] ?? '') === 'blogroll'): ?>
<section class="bb-page"><h1>Blogroll</h1><?php echo snap_render_html(snap_render_component('blogroll', ['groups' => $view['response']['blogroll_groups'] ?? []])); ?></section>
<?php elseif (($view['response']['kind'] ?? '') === 'search'): ?>
<section class="bb-page"><h1><?php echo snap_escape_html($view['response']['page_title'] ?? 'Search'); ?></h1><div id="browse-grid" class="archive-grid"><?php foreach (($view['response']['results']['photographs'] ?? []) as $item): ?><article class="bb-tile thumb-container"><a href="<?php echo snap_escape_url($item['url'] ?? snap_route_url('photo', ['slug' => $item['img_slug'] ?? ''])); ?>"><?php echo snap_render_html(snap_render_component('image', ['url' => $item['img_thumb_square'] ?? $item['img_thumb_aspect'] ?? $item['img_file'] ?? '', 'alt' => $item['img_alt'] ?? $item['img_title'] ?? ''])); ?></a></article><?php endforeach; ?></div></section>
<?php elseif (($view['response']['kind'] ?? '') === 'not_found'): ?>
<section class="bb-page"><h1>Not found</h1></section>
<?php else: ?>
<section id="browse-grid" class="archive-grid h-feed">
<?php foreach (($view['response']['items'] ?? []) as $item): ?><?php if (!empty($item['is_phantom'])): ?><div class="bb-tile bb-tile--phantom" aria-hidden="true"></div><?php else: ?><article class="bb-tile thumb-container"><a href="<?php echo snap_escape_url($item['url'] ?? snap_route_url('photo', ['slug' => $item['img_slug'] ?? ''])); ?>"><?php if (!empty($item['presentation_image']) || !empty($item['img_thumb_square']) || !empty($item['img_thumb_aspect']) || !empty($item['img_file'])): ?><?php echo snap_render_html(snap_render_component('image', ['url' => (($item['presentation_image'] ?? '') ?: ($item['img_thumb_square'] ?? '') ?: ($item['img_thumb_aspect'] ?? '') ?: ($item['img_file'] ?? '')), 'alt' => $item['img_alt'] ?? $item['presentation_title'] ?? $item['img_title'] ?? ''])); ?><?php endif; ?></a></article><?php endif; ?><?php endforeach; ?>
</section>
<?php if (!empty($view['response']['next_url'])): ?><div id="beatbox-sentinel" class="ss-feed-sentinel" data-feed data-grid-selector="#browse-grid" data-item-selector="#browse-grid > .bb-tile" data-next-url="<?php echo snap_escape_url($view['response']['next_url']); ?>" data-next="<?php echo snap_escape_attr($view['response']['next_page'] ?? ''); ?>" data-base="<?php echo snap_escape_url($view['site']['base_url'] ?? ''); ?>"><a class="next-page" href="<?php echo snap_escape_url($view['response']['next_url']); ?>">More photographs</a></div><?php endif; ?>
<?php endif; ?>
</main>
<?php echo snap_render_html(snap_render_component('gram-search-dock', ['dock' => $view['site']['search_dock'] ?? []])); ?><footer id="system-footer" class="site-footer<?php if (!empty($view['site']['footer']['lowercase'])): ?> footer-lowercase<?php endif; ?>"><div id="footer" class="inside"><?php echo snap_render_html(snap_render_component('footer', ['footer' => $view['site']['footer'] ?? []])); ?></div></footer>
<div id="bb-modal-overlay" class="bb-modal-overlay" data-music-ring hidden data-grid-url="<?php echo snap_route_url('home'); ?>"<?php if (!empty($view['response']['autoopen'])): ?> data-autoopen="1"<?php endif; ?>><div class="bb-modal-backdrop"></div><div id="bb-modal-frame" class="bb-modal-frame"></div></div>
<section data-bb-warning role="dialog" aria-labelledby="bb-warning-title" hidden>
  <h2 id="bb-warning-title">This page flashes with the music</h2>
  <p>It has flashing lights and fast-changing images. These can trigger seizures in people with photosensitive epilepsy.</p>
  <p>The music plays either way. You can change this at any time with the button beside the volume.</p>
  <div class="bb-choices"><button type="button" data-bb-lights="on">Lights on</button><button type="button" data-bb-lights="off">Lights off</button></div>
</section>
<?php if (!empty($view['site']['viewer_is_owner'])): ?><div data-bb-tune aria-label="BEATBOX tuning controls"></div><?php endif; ?>
<aside data-music-bar aria-label="BEATBOX audio player"<?php if (empty($view['site']['skin_presentation']['music']['count'])): ?> hidden<?php endif; ?>>
  <div class="bb-art" data-bb="art" aria-hidden="true"></div>
  <div class="bb-meta"><div class="bb-t" data-bb="title">BEATBOX</div><div class="bb-a" data-bb="artist">Ready</div></div>
  <button type="button" class="bb-btn" data-bb="prev" aria-label="Previous track">◀◀</button>
  <button type="button" class="bb-btn" data-bb="play" data-playing="0" aria-label="Play">▶</button>
  <button type="button" class="bb-btn" data-bb="next" aria-label="Next track">▶▶</button>
  <div data-bb="prog" role="slider" aria-label="Track progress"><div data-bb="progfill"></div></div>
  <span data-bb="time">0:00 / 0:00</span>
  <div data-bb="vu" aria-hidden="true"></div>
  <button type="button" class="bb-btn" data-bb="lights">Lights off</button>
  <input type="range" min="0" max="100" value="80" data-bb="vol" aria-label="Volume">
</aside>
<?php echo snap_render_html(snap_render_component('registered-assets', ['assets' => $view['site']['registered_assets'] ?? []])); ?>
<?php echo snap_render_html($view['site']['owner_custom_code'] ?? ''); ?>
</body></html>
<?php endif; ?>
<?php // ===== SNAPSMACK EOF ===== ?>
