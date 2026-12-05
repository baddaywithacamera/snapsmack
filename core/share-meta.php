<?php
/**
 * SNAPSMACK - share tags (Open Graph and Twitter card) for strict pages (SS-1069)
 *
 * A link shared from any site in the fleet carried no title, description or
 * preview image: the tags were printed only by core/meta.php, the legacy head,
 * and the front controller sends every strict skin through the strict runtime
 * and exits before that head is ever included (30 of 30 skins, measured
 * 30 October 2026; confirmed on rendered 1015D pages, Codex 13262).
 *
 * This file is the VALUE side, prepared once by the CMS for both controllers,
 * and the component that prints it. Each skin's head prints the component;
 * that one line per layout is the skin lane.
 *
 * THE RULES ARE core/meta.php's, MOVED, not new ones:
 *   - og:image is ONLY a deliberately chosen image (Sean, 2026-06-15): the
 *     photograph on a photo page, a page's own image, else the site's OG Image
 *     Override; never a logo, never the latest photo. No image, no og:image.
 *   - og:description is the photograph's description, else the site
 *     description, else the tagline.
 *   - og:title is the page title in the site's title template, or
 *     "Page | Site"; the home page is "Site | Tagline".
 *   - og:image:alt is the photograph's ALT, else its title.
 *   - twitter:card is summary_large_image with an image, summary without.
 * One addition, the ticket's own: a post's EXCERPT is its share description
 * (the excerpt was added for exactly this), and a post's chosen cover is a
 * deliberately chosen image.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

/** Plain text of at most $max characters, for a description. */
function snapsmack_share_plain(string $text, int $max = 200): string
{
    $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
}

/**
 * The share values for one strict response. Raw strings; the component
 * escapes them. $base is the site's BASE_URL, $canonical the page address.
 *
 * @return array{site_name:string,title:string,type:string,url:string,description:string,image:string,image_alt:string,twitter_card:string}
 */
function snapsmack_share_values(array $settings, array $response, string $base, string $canonical): array
{
    $siteName = (string)($settings['site_name'] ?? '');
    $kind = (string)($response['kind'] ?? '');
    $item = is_array($response['item'] ?? null) ? $response['item'] : [];
    $post = is_array($response['post'] ?? null) ? $response['post'] : [];
    $abs = static function (string $path) use ($base): string {
        if ($path === '') return '';
        if (preg_match('~^https?://~i', $path)) return $path;
        return rtrim($base, '/') . '/' . ltrim($path, '/');
    };

    // --- what this page is ---
    $pageTitle = '';
    $image = '';
    $imageAlt = '';
    $description = '';
    $type = 'website';
    if ($kind === 'photo' && !empty($item['img_file'])) {
        $pageTitle = (string)($item['img_title'] ?? '');
        $image = $abs((string)$item['img_file']);
        $type = 'article';
        if (!empty($item['img_description'])) $description = snapsmack_share_plain((string)$item['img_description']);
        $imageAlt = trim((string)($item['img_alt'] ?? '')) !== '' ? (string)$item['img_alt'] : (string)($item['img_title'] ?? '');
    } elseif ($kind === 'post' || ($kind === 'single' && $post)) {
        $p = $kind === 'post' ? $item : $post;
        $pageTitle = (string)($p['title'] ?? '');
        $type = 'article';
        if (!empty($p['excerpt'])) $description = snapsmack_share_plain((string)$p['excerpt']);
        $cover = (string)($p['cover_url'] ?? '') !== '' ? (string)$p['cover_url'] : (string)($p['featured_image_path'] ?? '');
        if ($cover !== '') $image = $abs($cover);
    } elseif ($kind === 'page') {
        $pageTitle = (string)($item['title'] ?? ($response['page_title'] ?? ''));
        if (!empty($item['image_asset'])) $image = $abs((string)$item['image_asset']);
    } else {
        $pageTitle = (string)($response['page_title'] ?? '');
    }

    // --- title, by core/meta.php's rule ---
    $isHome = in_array($kind, ['landing', 'feed'], true) && empty($response['is_diary'])
        || !empty($response['is_homepage']);
    if ($pageTitle !== '' && !$isHome) {
        $title = !empty($settings['seo_title_template'])
            ? strtr((string)$settings['seo_title_template'], ['{page}' => $pageTitle, '{site}' => $siteName])
            : $pageTitle . ' | ' . $siteName;
    } else {
        $title = $siteName . (!empty($settings['site_tagline']) ? ' | ' . (string)$settings['site_tagline'] : '');
    }

    // --- the deliberately chosen site default, only when the page has none ---
    if ($image === '' && !empty($settings['og_image_override']) && function_exists('snapsmack_public_brand_image_url')) {
        $image = (string)snapsmack_public_brand_image_url((string)$settings['og_image_override']);
    }

    if ($description === '') {
        if (!empty($settings['site_description'])) $description = (string)$settings['site_description'];
        elseif (!empty($settings['site_tagline'])) $description = (string)$settings['site_tagline'];
    }

    return [
        'site_name'    => $siteName,
        'title'        => $title,
        'type'         => $type,
        'url'          => $canonical,
        'description'  => $description,
        'image'        => $image,
        'image_alt'    => $image !== '' ? $imageAlt : '',
        'twitter_card' => $image !== '' ? 'summary_large_image' : 'summary',
    ];
}

/** The page address, as core/meta.php builds its canonical URL. */
function snapsmack_share_canonical_url(): string
{
    $https = function_exists('snap_is_https') ? snap_is_https() : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    return ($https ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? '') . (string)($_SERVER['REQUEST_URI'] ?? '/');
}

/** The tags, every value escaped, in core/meta.php's order. Empty input: nothing. */
function snapsmack_share_meta_html(array $share): string
{
    if (($share['title'] ?? '') === '' && ($share['site_name'] ?? '') === '') return '';
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $out = '';
    $prop = static function (string $k, string $v) use (&$out, $e): void {
        if ($v !== '') $out .= '<meta property="' . $k . '" content="' . $e($v) . '">';
    };
    $name = static function (string $k, string $v) use (&$out, $e): void {
        if ($v !== '') $out .= '<meta name="' . $k . '" content="' . $e($v) . '">';
    };
    $prop('og:site_name', (string)($share['site_name'] ?? ''));
    $prop('og:title', (string)($share['title'] ?? ''));
    $prop('og:type', (string)($share['type'] ?? 'website'));
    $prop('og:url', (string)($share['url'] ?? ''));
    $prop('og:description', (string)($share['description'] ?? ''));
    if (($share['image'] ?? '') !== '') {
        $prop('og:image', (string)$share['image']);
        $prop('og:image:width', '1200');
        $prop('og:image:alt', (string)($share['image_alt'] ?? ''));
    }
    $name('twitter:card', (string)($share['twitter_card'] ?? 'summary'));
    $name('twitter:title', (string)($share['title'] ?? ''));
    $name('twitter:description', (string)($share['description'] ?? ''));
    if (($share['image'] ?? '') !== '') {
        $name('twitter:image', (string)$share['image']);
        $name('twitter:image:alt', (string)($share['image_alt'] ?? ''));
    }
    return $out;
}
// ===== SNAPSMACK EOF =====
