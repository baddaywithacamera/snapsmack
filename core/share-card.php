<?php
/**
 * SNAPSMACK - Share card (Open Graph and Twitter tags) for a public page.
 *
 * SS-1069. This is core/meta.php's own selection, moved here unchanged so the
 * old head and the strict skins give the same answer. Before, only the old
 * head printed these tags, and no strict skin runs it, so a link shared from
 * any site carried no title, description or picture.
 *
 * The picture follows Sean's rule of 15 June 2026: only a deliberately chosen
 * image, never a logo and never the latest photograph. In order:
 *   1. the photograph on its own page;
 *   2. the page's hero image;
 *   3. the owner's OG Image Override;
 *   else no picture at all.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/public-favicon.php';

/**
 * @param array  $settings     site settings
 * @param array  $img          the photograph on its own page, or []
 * @param array  $pageData     the static page's data (image_asset), or []
 * @param string $displayTitle the page title as the head prints it, already escaped
 * @param string $url          this page's address
 * @param string $description  a page description chosen ahead of the photo's (a post excerpt), or ''
 * @return array{site_name:string,title:string,type:string,url:string,description:string,image:string,image_alt:string}
 *         title and site_name are ESCAPED HTML, as meta.php always printed them; the rest are plain text.
 */
function snapsmack_share_card(array $settings, array $img, array $pageData, string $displayTitle, string $url, string $description = ''): array
{
    $og_description = '';
    $og_image = '';
    $og_type = 'website';

    if (!empty($img['img_file'])) {
        // Single image view: use the post image
        $og_image = BASE_URL . ltrim((string)$img['img_file'], '/');
        $og_type  = 'article';
        if (!empty($img['img_description'])) {
            $og_description = mb_substr(strip_tags((string)$img['img_description']), 0, 200);
        }
    } elseif (!empty($pageData['image_asset'])) {
        // Static page with a hero image
        $og_image = BASE_URL . ltrim((string)$pageData['image_asset'], '/');
    }

    if (trim($description) !== '') {
        $og_description = mb_substr(trim(strip_tags($description)), 0, 200);
    }

    // Explicit OG image override: a deliberately chosen site-wide default, used
    // only when the page has no image of its own.
    if (empty($og_image) && !empty($settings['og_image_override'])) {
        $og_image = snapsmack_public_brand_image_url((string)$settings['og_image_override']);
    }

    // Site description fallback; a dedicated bio sentence beats the tagline.
    if (empty($og_description) && !empty($settings['site_description'])) {
        $og_description = (string)$settings['site_description'];
    } elseif (empty($og_description) && !empty($settings['site_tagline'])) {
        $og_description = (string)$settings['site_tagline'];
    }

    // The accessibility text for the share image: the photo's ALT, else its title.
    $og_image_alt = '';
    if ($img !== []) {
        $og_image_alt = trim((string)($img['img_alt'] ?? '')) !== ''
            ? (string)$img['img_alt']
            : (string)($img['img_title'] ?? '');
    }

    return [
        'site_name' => htmlspecialchars((string)($settings['site_name'] ?? 'ISWA.CA')),
        'title' => $displayTitle,
        'type' => $og_type,
        'url' => $url,
        'description' => $og_description,
        'image' => $og_image,
        'image_alt' => $og_image_alt,
    ];
}

/** The tags, exactly as core/meta.php printed them. $skip lists tags a page already has. */
function snapsmack_share_card_tags(array $card, array $skip = []): string
{
    $attr = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $tags = [];
    $tags['og:site_name'] = '<meta property="og:site_name" content="' . $card['site_name'] . '">';
    $tags['og:title'] = '<meta property="og:title" content="' . $card['title'] . '">';
    $tags['og:type'] = '<meta property="og:type" content="' . $attr($card['type']) . '">';
    $tags['og:url'] = '<meta property="og:url" content="' . $attr($card['url']) . '">';
    if ($card['description'] !== '') {
        $tags['og:description'] = '<meta property="og:description" content="' . $attr($card['description']) . '">';
    }
    if ($card['image'] !== '') {
        $tags['og:image'] = '<meta property="og:image" content="' . $attr($card['image']) . '">'
            . '<meta property="og:image:width" content="1200">'
            . ($card['image_alt'] !== '' ? '<meta property="og:image:alt" content="' . $attr($card['image_alt']) . '">' : '');
    }
    $tags['twitter:card'] = '<meta name="twitter:card" content="' . ($card['image'] !== '' ? 'summary_large_image' : 'summary') . '">';
    $tags['twitter:title'] = '<meta name="twitter:title" content="' . $card['title'] . '">';
    if ($card['description'] !== '') {
        $tags['twitter:description'] = '<meta name="twitter:description" content="' . $attr($card['description']) . '">';
    }
    if ($card['image'] !== '') {
        $tags['twitter:image'] = '<meta name="twitter:image" content="' . $attr($card['image']) . '">'
            . ($card['image_alt'] !== '' ? '<meta name="twitter:image:alt" content="' . $attr($card['image_alt']) . '">' : '');
    }
    foreach ($skip as $name) unset($tags[$name]);
    return implode('', $tags);
}
/**
 * The card for a strict page, from the response the page is drawn from. The
 * title follows core/meta.php: "Page | Site" (or the owner's title template),
 * and on the home page "Site | Tagline".
 */
function snapsmack_share_card_for_response(array $settings, array $response): array
{
    $kind = (string)($response['kind'] ?? '');
    $item = is_array($response['item'] ?? null) ? $response['item'] : [];
    $img = [];
    $pageData = [];
    $description = '';
    if ($kind === 'photo') {
        $img = $item;
    } elseif ($kind === 'post') {
        // A photograph post: its cover photograph, else its first one, is the picture.
        $photos = array_values(array_filter((array)($response['photographs'] ?? []), 'is_array'));
        foreach ($photos as $photo) {
            if (!empty($photo['is_cover'])) { $img = $photo; break; }
        }
        if ($img === [] && $photos !== []) $img = $photos[0];
    } elseif ($kind === 'page') {
        $pageData = $item;
    } elseif ($kind === 'single' && is_array($response['post'] ?? null)) {
        // A SMACKTALK essay: its cover and the excerpt written for sharing.
        $post = $response['post'];
        $description = (string)($post['excerpt'] ?? '');
        if (!empty($post['cover_url'])) {
            $pageData = ['image_asset' => (string)$post['cover_url']];
        }
    }

    $site_name = htmlspecialchars($settings['site_name'] ?? 'ISWA.CA');
    $tagline = !empty($settings['site_tagline']) ? ' | ' . htmlspecialchars($settings['site_tagline']) : '';
    $page_title = (string)($response['page_title'] ?? $item['title'] ?? $item['img_title'] ?? $response['post']['title'] ?? '');
    if ($page_title !== '' && !in_array($kind, ['landing', 'feed'], true)) {
        $display_title = !empty($settings['seo_title_template'])
            ? htmlspecialchars(strtr($settings['seo_title_template'], ['{page}' => $page_title, '{site}' => $settings['site_name'] ?? 'ISWA.CA']))
            : htmlspecialchars($page_title) . ' | ' . $site_name;
    } else {
        $display_title = $site_name . $tagline;
    }

    $url = (snap_is_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/');
    $card = snapsmack_share_card($settings, $img, $pageData, $display_title, $url, $description);
    // A cover URL is already absolute.
    if ($pageData !== [] && preg_match('~^https?://~i', (string)($pageData['image_asset'] ?? ''))) {
        $card['image'] = (string)$pageData['image_asset'];
    }
    return $card;
}
// ===== SNAPSMACK EOF =====
