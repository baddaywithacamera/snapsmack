<?php
/**
 * SNAPSMACK.CA — Shared Page Header
 *
 * Include at the top of every page after setting:
 *   $page_title       — <title> content
 *   $page_description — meta description
 *   $page_og_url      — canonical og:url for this page
 *   $nav_active       — key matching a nav link: index|goods|goods-skins|goods-tools|tool-*|security|wotcha|brass-tacks|faq-*|coming|oi|tnb|hairy-muff|buzzers|ding-dong|reckoning|source-code|how-we-work|hows-yer-father|bugger
 *   $page_css         — (optional) additional CSS string for page-specific styles
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

require_once __DIR__ . '/site-version.php';

function ss_site_image_url(string $url): string {
    if (!preg_match('~\A((?:https://snapsmack\.ca/|/)?img/)([\w.-]+(?:/[\w.-]+)*)(?:\?([^#]*))?(#.*)?\z~', $url, $parts)
        || array_intersect(explode('/', $parts[2]), ['.', '..'])) {
        return $url;
    }
    $path = __DIR__ . '/../img/' . $parts[2];
    $mtime = is_file($path) ? filemtime($path) : false;
    if ($mtime === false) {
        return $url;
    }
    $query = array_filter(explode('&', $parts[3] ?? ''), static fn(string $part): bool => $part !== '' && !str_starts_with($part, 'v='));
    $query[] = 'v=' . $mtime;
    return $parts[1] . $parts[2] . '?' . implode('&', $query) . ($parts[4] ?? '');
}

function ss_nav_link(string $href, string $label, string $key, string $active): string {
    $cls = ($active === $key) ? ' class="active"' : '';
    return '            <a href="' . $href . '"' . $cls . '>' . $label . '</a>';
}

$_nav = function(string $active): string {
    // Plain words in the nav; the joke name is the page header once you arrive.
    // (Rework 2026-09-12: 13 joke tabs nobody could decode -> 9 plain tabs + FINE PRINT.)
    $fine_open = in_array($active, ['tnb', 'hairy-muff', 'buzzers', 'ding-dong', 'reckoning', 'source-code', 'how-we-work', 'bugger', 'hows-yer-father'], true) ? ' active' : '';
    $faq_key   = str_starts_with($active, 'faq') ? 'brass-tacks' : $active;
    return ss_nav_link('index.php',       'Home',        'index',       $active) . "
" .
           ss_nav_link('features.php',    'Features',    'goods',       $active) . "
" .
           ss_nav_link('skins.php',       'Skins',       'goods-skins', $active) . "
" .
           ss_nav_link('tools.php',       'Desktop Tools', 'goods-tools', str_starts_with($active, 'tool-') ? 'goods-tools' : $active) . "
" .
           ss_nav_link('security.php',    'Security',    'security',    $active) . "
" .
           ss_nav_link('wotcha.php',      'News',        'wotcha',      $active) . "
" .
           ss_nav_link('brass-tacks.php', 'FAQ',         'brass-tacks', $faq_key) . "
" .
           ss_nav_link('coming-soon.php', 'Coming Soon', 'coming',      $active) . "
" .
           ss_nav_link('oi.php',          'Contact',     'oi',          $active) . "
" .
           '            <details class="nav-group' . $fine_open . '"><summary>Fine Print</summary><div class="nav-flyout">' .
           ss_nav_link('tnb.php',            'Privacy &middot; TWIG N BERRIES!',        'tnb',        $active) .
           ss_nav_link('hairy-muff.php',     'Ethics &amp; licence &middot; HAIRY MUFF!', 'hairy-muff', $active) .
           ss_nav_link('buzzers.php',        'Security audits &middot; BUZZERS!',        'buzzers',    $active) .
           ss_nav_link('ding-dong-bell.php', 'Operability audits &middot; DING DONG BELL!', 'ding-dong', $active) .
           ss_nav_link('how-we-work.php',   'How we work',                        'how-we-work', $active) .
           ss_nav_link('source-code.php',    'Source code',                         'source-code', $active) .
           ss_nav_link('the-reckoning.php',  'By the numbers &middot; THE RECKONING!',   'reckoning',  $active) .
           ss_nav_link('hows-yer-father.php','Architecture &middot; HOW&rsquo;S YER FATHER?', 'hows-yer-father', $active) .
           ss_nav_link('bugger.php',         'Emergency help &middot; BUGGER!',          'bugger',     $active) .
           '</div></details>';
};

$_page_css_block = isset($page_css) && $page_css !== '' ? "\n" . $page_css . "\n" : '';
$_canonical_url = $page_canonical ?? $page_og_url;
$_free_claim = 'Free and open source, no upsells.';
$_page_description_source = trim((string)$page_description);
if (stripos($_page_description_source, $_free_claim) === false) {
    $_page_description_source = rtrim($_page_description_source, ". \t\n\r\0\x0B") . '. ' . $_free_claim;
}
$page_description = $_page_description_source;
$_social_title = $page_social_title ?? $page_title;
$_social_description = trim((string)($page_social_description ?? $page_description));
if (stripos($_social_description, $_free_claim) === false) {
    $_social_description = rtrim($_social_description, ". \t\n\r\0\x0B") . '. ' . $_free_claim;
}
$_social_image = ss_site_image_url($page_social_image ?? 'https://snapsmack.ca/img/logo.png');
$_schema = [[
    '@context' => 'https://schema.org',
    '@type' => 'WebPage',
    'name' => $page_title,
    'description' => $page_description,
    'url' => $_canonical_url,
    'isPartOf' => ['@id' => 'https://snapsmack.ca/#website'],
]];
if ($_canonical_url === 'https://snapsmack.ca/') {
    array_unshift($_schema,
        [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            '@id' => 'https://snapsmack.ca/#website',
            'name' => 'SNAPSMACK',
            'url' => 'https://snapsmack.ca/',
            'description' => 'Free self-hosted photo publishing software.',
        ],
        [
            '@context' => 'https://schema.org',
            '@type' => 'SoftwareApplication',
            'name' => 'SNAPSMACK',
            'applicationCategory' => 'MultimediaApplication',
            'operatingSystem' => 'Linux',
            'description' => 'Free self-hosted photo publishing software for independent photographers.',
            'url' => 'https://snapsmack.ca/',
            'license' => 'https://github.com/baddaywithacamera/snapsmack/blob/master/licenses/SNAPSMACK-LICENSE.txt',
            'offers' => [
                '@type' => 'Offer',
                'price' => '0',
                'priceCurrency' => 'USD',
            ],
        ]
    );
}
?>
<!DOCTYPE html>

<!--
  SNAPSMACK_EOF_HEADER
  Last non-empty line of this file MUST be the canonical EOF
  marker for this file type: an HTML comment containing five
  equals, space, the literal string 'SNAPSMACK EOF', space, five
  equals.
  (Authoritative byte sequence: tools/check-eof.py EOF_MARKERS.)
  Missing or different = truncated/corrupted. Restore before saving.
-->

<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo htmlspecialchars($page_title); ?></title>
<meta name="description" content="<?php echo htmlspecialchars($page_description); ?>">
<meta name="robots" content="index, follow">
<link rel="canonical" href="<?php echo htmlspecialchars($_canonical_url); ?>">

<!-- Favicon -->
<link rel="icon" type="image/png" href="ss_favicon.png">
<link rel="apple-touch-icon" href="ss_favicon.png">

<!-- Open Graph -->
<meta property="og:type" content="website">
<meta property="og:site_name" content="SNAPSMACK">
<meta property="og:url" content="<?php echo htmlspecialchars($_canonical_url); ?>">
<meta property="og:title" content="<?php echo htmlspecialchars($_social_title); ?>">
<meta property="og:description" content="<?php echo htmlspecialchars($_social_description); ?>">
<meta property="og:image" content="<?php echo htmlspecialchars($_social_image); ?>">
<meta property="og:image:width" content="1024">
<meta property="og:image:height" content="1024">
<meta property="og:image:alt" content="SNAPSMACK logo">

<!-- Twitter / X -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="<?php echo htmlspecialchars($_social_title); ?>">
<meta name="twitter:description" content="<?php echo htmlspecialchars($_social_description); ?>">
<meta name="twitter:image" content="<?php echo htmlspecialchars($_social_image); ?>">

<!-- Search-engine structured data; all claims are also visible on the site. -->
<script type="application/ld+json"><?php
echo json_encode($_schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
?></script>

<script defer src="assets/js/ss-engine-next-item.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/ss-engine-next-item.js'); ?>"></script>

<!-- Site styles — extracted from this header to /assets/css/snapsmack-ca.css.
     filemtime cache-bust auto-busts on every change; no manual ?v bump. -->
<link rel="stylesheet" href="assets/css/snapsmack-ca.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/snapsmack-ca.css'); ?>">
<?php if ($_page_css_block !== ''): ?>
<style>
<?php echo $_page_css_block; ?>
</style>
<?php endif; ?>
</head>
<body>

<!-- MINI HEADER -->
<div id="mini-header">
    <div class="mini-inner">
        <a href="index.php" class="mini-logo"><img src="<?php echo htmlspecialchars(ss_site_image_url('img/logo.png')); ?>" alt="SNAPSMACK" width="1024" height="1024"></a>
        <input type="checkbox" id="ss-nav-mini" class="nav-toggle" aria-hidden="true">
        <label for="ss-nav-mini" class="nav-burger" role="button" aria-label="Toggle menu"></label>
        <nav>
<?php echo $_nav($nav_active); ?>
        </nav>
    </div>
</div>

<!-- MAIN HEADER -->
<header id="site-header">
    <div class="header-inner">
        <a href="index.php" class="logo-lockup">
            <img src="<?php echo htmlspecialchars(ss_site_image_url('img/logo.png')); ?>" alt="SNAPSMACK" width="1024" height="1024">
            <div class="logo-text">
                <div class="snap"><em>SNAP</em><strong>SMACK</strong></div>
                <?php
                // Add future taglines here. The first is the non-JavaScript fallback.
                $_site_taglines = [
                    'Photo blogging is back, bitchez.',
                    'Be formal. Be freaky. Be yourself.',
                    'Share your look. In your voice.',
                    "Be the you Zuck said you couldn't.",
                    'No gates. No filters. All you.',
                    'From one photographer to all photographers.',
                    'Because people are not a product.',
                    "Want to own your shit? Here's your chance.",
                    'Photos without the pretense.',
                    'Spend your money on glass, not SaaS.',
                    'Shoot hard. Share harder.',
                    "It's time to lay your thang down.",
                    "We won't make you stand on a street corner.",
                    'Stop paying rent on your own art.',
                    'Stop dancing for the feed.',
                    'Point glass and chew bubblegum.',
                    'Shoot the shit. Then share it.',
                    'Want to meet the boss? Look in a mirror.',
                    'Take your damn dignity back.',
                    'You call the shots with your shots.',
                    'Chase your intrigue, not the algorithm.',
                    'Engagement photos, not bait.',
                    'Gloves off. Elbows up. Camera out.',
                    'Thomas lives here.',
                    'Giving you 50 Shades of Grey.',
                    'No algorithm. No plugins. No mercy.',
                    'Pretty as a picture.',
                    'For photographers first.',
                    "Your camera doesn't matter. You do.",
                    'Doubling your exposure.',
                    'Picking up where Pixelpost left off.',
                    'Where Greymatter still matters.',
                    "Our roll is so big it won't fit in your camera.",
                    'Helping you expose yourself in public.',
                    'You take the shots and you call the shots.',
                    'For the love of the craft.',
                    'Be seen for what you see.',
                    'Shutter closed. Eyes open.',
                    'Lay it down and SMACK it around.',
                    "Post it like it's 2004.",
                    'Proudly Canadian. Proud to have you join us.',
                ];
                // Words shown in the brand red wherever they appear as whole
                // words, in the first line printed here and in every line the
                // rotation shows (Sean, 12 Dec). One list, read by both. The
                // line itself stays plain text: the page and the script each
                // wrap a listed word in a classed span, never raw HTML.
                $_tagline_red_words = ['blogging', 'SMACK'];
                $_tagline_red_pattern = '/\\b(' . implode('|', array_map(static fn($w) => preg_quote($w, '/'), $_tagline_red_words)) . ')\\b/';
                ?>
                <div class="tagline" data-ss-next-item-on-load="<?php echo htmlspecialchars(json_encode($_site_taglines), ENT_QUOTES, 'UTF-8'); ?>" data-ss-next-item-red="<?php echo htmlspecialchars(json_encode($_tagline_red_words), ENT_QUOTES, 'UTF-8'); ?>"><?php echo preg_replace($_tagline_red_pattern, '<span class="tag-red">$1</span>', htmlspecialchars($_site_taglines[0], ENT_QUOTES, 'UTF-8')); ?></div>
            </div>
        </a>
        <div class="header-right">
            <input type="checkbox" id="ss-nav-main" class="nav-toggle" aria-hidden="true">
            <label for="ss-nav-main" class="nav-burger" role="button" aria-label="Toggle menu"></label>
            <nav>
<?php echo $_nav($nav_active); ?>
            </nav>
        </div>
    </div>
</header>

<?php require __DIR__ . '/status-banner.php'; ?>

<?php // ===== SNAPSMACK EOF =====
