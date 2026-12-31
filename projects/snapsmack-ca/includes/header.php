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
           ss_nav_link('how-we-work.php',   'How we work &middot; SLAP &amp; TICKLE!',                        'how-we-work', $active) .
           ss_nav_link('source-code.php',    'Source code &middot; GET YER KIT OFF!',                         'source-code', $active) .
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
                    ['Photo blogging is back, bitchez.', 'blogging'],
                    ['Be formal. Be freaky. Be yourself.', 'freaky'],
                    ['Share your look. In your voice.', 'voice'],
                    ["Be the you Zuck said you couldn't.", 'Zuck'],
                    ['No gates. No filters. All you.', 'filters'],
                    ['From one photographer to all photographers.', 'photographer'],
                    ['Because people are not a product.', 'product'],
                    ["Want to own your shit? Here's your chance.", 'shit'],
                    ['Photos without the pretense.', 'pretense'],
                    ['Spend your money on glass, not SaaS.', 'glass'],
                    ['Shoot hard. Share harder.', 'harder'],
                    ["It's time to lay your thang down.", 'thang'],
                    ["We won't make you stand on a street corner.", 'corner'],
                    ['Stop paying rent on your own art.', 'rent'],
                    ['Stop dancing for the feed.', 'dancing'],
                    ['Point glass and chew bubblegum.', 'bubblegum'],
                    ['Shoot the shit. Then share it.', 'shit'],
                    ['Want to meet the boss? Look in a mirror.', 'mirror'],
                    ['Take your damn dignity back.', 'dignity'],
                    ['You call the shots with your shots.', 'shots'],
                    ['Chase your intrigue, not the algorithm.', 'algorithm'],
                    ['Engagement photos, not bait.', 'bait'],
                    ['Gloves off. Elbows up. Camera out.', 'Elbows'],
                    ['Thomas lives here.', 'Thomas'],
                    ['Giving you 50 Shades of Grey.', 'Grey'],
                    ['No algorithm. No plugins. No mercy.', 'algorithm'],
                    ['Pretty as a picture.', 'picture'],
                    ['For photographers first.', 'first'],
                    ["Your camera doesn't matter. You do.", 'You'],
                    ['Doubling your exposure.', 'exposure'],
                    ['Picking up where Pixelpost left off.', 'Pixelpost'],
                    ['Where Greymatter still matters.', 'Greymatter'],
                    ["Our roll is so big it won't fit in your camera.", 'roll'],
                    ['Helping you expose yourself in public.', 'expose'],
                    ['You take the shots and you call the shots.', 'shots'],
                    ['For the love of the craft.', 'craft'],
                    ['Be seen for what you see.', 'seen'],
                    ['Shutter closed. Eyes open.', 'open'],
                    ['Lay it down and SMACK it around.', 'SMACK'],
                    ["Post it like it's 2004.", '2004'],
                    ['Proudly Canadian. Proud to have you join us.', 'Canadian'],
                    ['Everyone is entitled to your opinion.', 'opinion'],
                    ['Helping you smack your batch up.', 'batch'],
                    ['A healing brush for your soul.', 'soul'],
                    ['Helping you share your perspective.', 'perspective'],
                    ['For people who are negative by nature.', 'negative'],
                    ['Point. Shoot. Share.', 'Share'],
                    ["Because being free shouldn't cost you.", 'free'],
                    ['Carrying the craft forward.', 'craft'],
                    ['The photo first blogging platform.', 'photo first'],
                    ['New tools to go back to the old ways.', 'old ways'],
                    ['Shoot on manual, post on automatic.', ['manual', 'automatic']],
                    ['You handle the shoot, we handle the shit.', ['shoot', 'shit']],
                    ['Take back your art.', ['back', 'art']],
                    ['If your photos matter to you then they matter to us.', ['you', 'us']],
                    ["We're here to show you off.", 'you'],
                    ['Because photographers deserve respect.', 'respect'],
                    ['Camera in your pocket, or happy to see us?', ['pocket', 'happy']],
                    ['Longer exposure for your long exposures.', 'exposure'],
                    ['The only feed here is your ego.', ['feed', 'ego']],
                    ['Made by AI but powered by people.', 'people'],
                    ['Be personal again. Globally.', 'personal'],
                    ['Serving you as a guest, not an entrée.', 'guest'],
                    ['Putting the depth back in your field.', 'depth'],
                    ["It's the new print salon.", 'print salon'],
                    ['Walk softly and carry a big lens.', ['softly', 'big lens']],
                    ["We're here to... pimp you up.", 'pimp'],
                    ['Spill the tea. Keep the receipts.', ['tea', 'receipts']],
                    ['Make your photos slap.', 'slap'],
                    ['We let you cook.', 'cook'],
                    ["For when you're tired of the influencer LARP.", 'influencer LARP'],
                    ['We make people stop and stare.', ['stop', 'stare']],
                    ['Share it like you mean it.', 'mean'],
                    ["It's only free when it frees you.", 'frees you'],
                    ['Stop paying the photography tax.', 'photography tax'],
                    ['Here for your art, not your wallet.', ['art', 'wallet']],
                    ['post them PIXELS', 'PIXELS'],
                    ['shoot MORE. spend LESS.', ['MORE', 'LESS']],
                    ['CANCEL your subscriptions', 'CANCEL'],
                    ['toy cameras are GOOD. toy software is NOT.', ['GOOD', 'NOT']],
                    ['Playful. Elegant. Yours.', 'Yours'],
                    ['Your photos. Your server. Our whoopie cushions.', 'whoopie cushions'],
                ];
                // Each line has one red word or phrase, or a list of them.
                // Match whole words with the exact case in that line only.
                $_tagline_texts = array_column($_site_taglines, 0);
                $_tagline_red = [];
                foreach ($_site_taglines as [$_t_text, $_t_red]) $_tagline_red[$_t_text] = (array) $_t_red;
                $_tagline_first = htmlspecialchars($_tagline_texts[0], ENT_QUOTES, 'UTF-8');
                $_tagline_first_red = array_map(
                    static fn(string $phrase): string => preg_quote(htmlspecialchars($phrase, ENT_QUOTES, 'UTF-8'), '/'),
                    $_tagline_red[$_tagline_texts[0]]
                );
                if ($_tagline_first_red !== []) {
                    $_tagline_first = preg_replace('/\\b(' . implode('|', $_tagline_first_red) . ')\\b/', '<span class="tag-red">$1</span>', $_tagline_first);
                }
                ?>
                <div class="tagline" data-ss-next-item-on-load="<?php echo htmlspecialchars(json_encode($_tagline_texts), ENT_QUOTES, 'UTF-8'); ?>" data-ss-next-item-red="<?php echo htmlspecialchars(json_encode($_tagline_red), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $_tagline_first; ?></div>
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
