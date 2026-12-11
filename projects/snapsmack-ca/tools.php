<?php
/**
 * SNAPSMACK.CA - BOX O' TRICKS (desktop suite hub)
 * One card per tool, grouped by the job it does for your site. Each card
 * links to its own page (tool-*.php, shared layout includes/tool-page.php).
 * (Rebuilt 2026-09-12 — was one long page with SNAP SLAPPER's whole story
 * on it and COLD SNAP missing entirely.)
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'Desktop photo tools: SNAPSMACK';
$page_description = 'Desktop tools in the SNAPSMACK private alpha: a non-destructive photo editor, offline composer, batch publisher, archive sorter, importers for Instagram, Flickr and WordPress, backup, and fleet management.';
$page_og_url      = 'https://snapsmack.ca/tools.php';
$nav_active       = 'goods-tools';

$page_css = <<<'CSS'
.tools-intro { max-width: 780px; }
.why-desktop { padding: 48px 0 56px; }
.why-desktop h2 { margin-bottom: 20px; }
.why-desktop-cols { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 32px; }
.tools-hq-shot { display: block; align-self: start; border: 1px solid var(--border); }
.tools-hq-shot img { display: block; width: 100%; height: auto; }
.why-desktop-cols p { margin: 0; font-size: .98rem; line-height: 1.55; color: var(--dark-grey); }
.why-desktop-cols p + p { margin-top: 1em; }
@media (max-width: 850px) { .why-desktop-cols { grid-template-columns: 1fr; gap: 16px; } }
.tool-group { scroll-margin-top: 80px; }
.tool-group + .tool-group { border-top: 1px solid var(--border); }
.tool-group-head { max-width: 780px; margin-bottom: 28px; }
.tool-group-head h2 { margin-bottom: 8px; }
.tool-group-head p { color: var(--mid-grey); }
.tool-cards { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 24px; }
.tool-card { display: grid; grid-template-rows: auto 1fr; border: 1px solid var(--border); background: var(--white); color: var(--dark-grey); }
.tool-card:hover, .tool-card:focus-visible { text-decoration: none; color: var(--dark-grey); box-shadow: inset 0 -5px 0 var(--red); }
.tool-card-shot { aspect-ratio: 16 / 9; overflow: hidden; background: var(--black); border-bottom: 1px solid var(--border); }
.tool-card-shot img { width: 100%; height: 100%; object-fit: cover; object-position: top; }
.tool-card-shot--none { display: grid; place-content: center; text-align: center; background: #1a1a1a; color: #666; font: 900 1.6rem/1.1 Arial Black, Arial, sans-serif; letter-spacing: -.02em; text-transform: uppercase; padding: 20px; }
.tool-card-shot--none small { display: block; margin-top: 10px; color: #444; font: .62rem/1 "Courier New", monospace; letter-spacing: .1em; text-transform: uppercase; }
.tool-card--plain { grid-template-rows: 1fr; }
article.tool-card h3::after { content: none; }
article.tool-card:hover { box-shadow: none; }
.tool-card-copy { padding: 20px 22px 24px; }
.tool-card-copy .meta { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin-bottom: 8px; }
.tool-card-copy .platform { color: var(--mid-grey); font: 700 .66rem/1.2 'Courier New', monospace; text-transform: uppercase; letter-spacing: .08em; }
.tool-card-copy .status { padding: 4px 8px; background: var(--black); color: var(--white); font: 700 .62rem/1 Arial, sans-serif; text-transform: uppercase; }
.tool-card-copy .status--beta { background: var(--red); }
.tool-card-copy h3 { margin-bottom: 8px; color: var(--black); font-size: 1.05rem; }
.tool-card-copy h3::after { content: " \2192"; color: var(--red); }
.tool-card-copy p { margin: 0; font-size: .9rem; line-height: 1.55; }
.workshop { border-top: 8px solid var(--black); background: var(--light-grey); }
.workshop-list { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1px; margin-top: 26px; background: var(--border); border: 1px solid var(--border); }
.workshop-list a { display: block; padding: 18px 20px; background: var(--white); color: var(--black); }
.workshop-list a strong { display: block; font: 900 .85rem/1.2 Arial Black, Arial, sans-serif; text-transform: uppercase; }
.workshop-list a span { display: block; margin-top: 5px; color: var(--mid-grey); font-size: .82rem; line-height: 1.45; }
.workshop-list a:hover { background: var(--white); text-decoration: none; box-shadow: inset 0 -4px 0 var(--red); }
.suite-band { padding: 22px 26px; margin-top: 34px; border-left: 5px solid var(--red); background: var(--black); color: var(--white); font: 900 clamp(1rem, 1.9vw, 1.25rem)/1.4 Arial Black, Arial, sans-serif; }
@media (max-width: 850px) { .workshop-list { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 700px) { .tool-cards, .workshop-list { grid-template-columns: 1fr; } }
CSS;

require_once __DIR__ . '/includes/header.php';

function ss_tool_card(?string $href, string $name, string $platform, string $status, string $line, ?string $shot, string $alt = '', int $shot_height = 1080): string {
    $beta = (stripos($status, 'beta') !== false) ? ' status--beta' : '';
    $img  = $shot
        ? '<div class="tool-card-shot"><img src="' . htmlspecialchars(ss_site_image_url('img/' . $shot)) . '" alt="' . htmlspecialchars($alt) . '" width="1920" height="' . $shot_height . '" loading="lazy"></div>'
        : '';
    $tag = $href === null ? 'article' : 'a';
    $class = 'tool-card' . ($shot ? '' : ' tool-card--plain');
    $link = $href === null ? '' : ' href="' . htmlspecialchars($href) . '"';
    return '<' . $tag . ' class="' . $class . '"' . $link . '>' . $img .
        '<div class="tool-card-copy"><p class="meta"><span class="platform">' . htmlspecialchars($platform) . '</span><span class="status' . $beta . '">' . htmlspecialchars($status) . '</span></p>' .
        '<h3>' . htmlspecialchars($name) . '</h3><p>' . $line . '</p></div></' . $tag . '>';
}
?>
<main>
    <section class="page-header">
        <div class="wrap">
            <p class="site-discovery-kicker">BOX O' TRICKS!</p>
            <h1>The heavy lifting<br><span>happens on your desk.</span></h1>
            <p class="lede tools-intro">These are the tools running in the SNAPSMACK closed alpha, from editing a photograph to bringing an old site home. The apps are in private testing.</p>
        </div>
    </section>

    <div class="wrap goods-nav-wrap">
        <nav class="goods-nav" aria-label="The Goods">
            <a href="features.php"><strong>THE GOODS!</strong><span>What SNAPSMACK actually does.</span></a>
            <a href="skins.php"><strong>GLAD RAGS!</strong><span>Skins: different sites, same dependable engine.</span></a>
            <a class="active" href="tools.php"><strong>BOX O' TRICKS!</strong><span>The free desktop suite.</span></a>
        </nav>
    </div>

    <section class="why-desktop" id="why-desktop">
        <div class="wrap">
            <p class="site-discovery-kicker">Why desktop</p>
            <h2>We said nothing here is new. This is the exception.</h2>
            <div class="why-desktop-cols">
                <div>
                    <p>For twenty years developers have pretended a browser tab was all you needed to publish a website. It was tolerable in the early days of Web 2.0. It is not workable now. Hosting has consolidated, and you pay more every year for less: your host kills your processes before they finish, you never get the memory you need or the storage you want, and your large backup job never completes. Running a real archive on budget hosting under most current publishing systems is becoming impossible.</p>
                    <p>So SNAPSMACK does it the other way round.</p>
                </div>
                <div>
                    <p>The server side is built to use as little as possible, and the heavy work moves to your desktop or laptop: a ten-year-old machine still beats a shared host. The desktop tools are powerful, work offline in many cases, and are always free. No hidden tiers, no upsells.</p>
                    <p>Content management systems are old. Desktop applications are old. Using the second to drive the first is the one thing SNAPSMACK does that nobody else does. It just made sense. Put the work where the muscle is, not where the profit is.</p>
                </div>
                <a class="tools-hq-shot" href="<?php echo htmlspecialchars(ss_site_image_url('img/snap-hq-0.7.60.png')); ?>">
                    <img src="<?php echo htmlspecialchars(ss_site_image_url('img/snap-hq-0.7.60.png')); ?>" alt="SNAP HQ 0.7.60, the local desktop headquarters, listing every SNAPSMACK desktop tool by group with its version." width="1322" height="764">
                </a>
            </div>
        </div>
    </section>

    <section class="tool-group" id="make">
        <div class="wrap">
            <div class="tool-group-head">
                <p class="site-discovery-kicker">Make</p>
                <h2>Edit and compose</h2>
                <p>The photograph and the words, finished on your machine before they go anywhere.</p>
            </div>
            <div class="tool-cards">
                <?php echo ss_tool_card('tool-snap-slapper.php', 'SNAP SLAPPER', 'Windows', 'Private alpha', 'A private photo library and a real non-destructive editor. Normal mode for most photographs, Advanced mode when one needs the whole bench. LEWKS you can see, change, and keep. Generative Fill and Expand put every AI edit on the record in the export.', 'snapslapper-editor-norm.png', 'SNAP SLAPPER editor in Normal mode'); ?>
                <?php echo ss_tool_card('tool-cold-snap.php', 'COLD SNAP', 'Windows', 'Private alpha', 'Write posts and build BIGGIE photo essays with no connection, from a local cold-storage copy of your site. Sync when the internet comes back.', 'coldsnap-biggie.png', 'COLD SNAP 0.7.78: composing a photo post offline, with seven car-dashboard photos laid out in the visual editor.', 1032); ?>
                <?php echo ss_tool_card(null, 'OH SNAP', 'Windows', 'Private alpha', 'Design a skin visually and apply it to a site.', 'oh-snap.png', 'OH SNAP 0.3.5, the SNAPSMACK skin designer: start a new offline skin or connect to a site, with saved site profiles below.', 1032); ?>
            </div>
        </div>
    </section>

    <section class="tool-group" id="publish">
        <div class="wrap">
            <div class="tool-group-head">
                <p class="site-discovery-kicker">Publish &amp; sort</p>
                <h2>Get a shoot onto the site, and keep the archive straight</h2>
                <p>Batch work belongs on a desktop, not in forty browser tabs.</p>
            </div>
            <div class="tool-cards">
                <?php echo ss_tool_card('tool-sybu.php', 'SMACK YOUR BATCH UP', 'Windows', 'Private alpha', 'Load a shoot, reorder it, assign categories and albums, keep the EXIF copyright, and publish the entire batch. Optional AI writes the captions and tags while the queue runs.', 'sybu-enrichment.png', 'SMACK YOUR BATCH UP 0.7.79: a posting queue of texture photos being enriched with titles, captions, alt text and tags.', 1032); ?>
                <?php echo ss_tool_card('tool-gyss.php', 'GET YOUR SHIT SORTED', 'Windows', 'Private alpha', 'An offline sorter for a whole blog. Repair missing titles, captions, alt text, tags and albums; reorder the feed; build carousels. Then push it back.', 'gyss-02-sort.png', 'GET YOUR SHIT SORTED: arranging a grid of building and street photographs before publishing, with the selected photo\'s details on the right.', 1032); ?>
                <?php echo ss_tool_card(null, 'SHOTS FIRED', 'Windows', 'Private alpha', 'See what is scheduled across your sites.', null); ?>
                <?php echo ss_tool_card(null, 'SMACK YOUR MOUTH', 'Windows', 'Private alpha', 'Moderate comments and write replies from your desktop.', null); ?>
            </div>
        </div>
    </section>

    <section class="tool-group" id="get-in">
        <div class="wrap">
            <div class="tool-group-head">
                <p class="site-discovery-kicker">Get in</p>
                <h2>Bring your old sites home</h2>
                <p>Dates, captions, tags, and order survive the trip. Fifteen years of work should still read as fifteen years.</p>
            </div>
            <div class="tool-cards">
                <?php echo ss_tool_card('tool-unzucker.php', 'UNZUCKER', 'Windows', 'Private alpha', 'Instagram export in, classic three-across grid out. Images, captions, hashtags, carousels, and original dates intact. Arrange the grid, lock the panoramas, walk away.', 'unzucker-gridsorter.png', 'The Unzucker arranging an imported Instagram grid'); ?>
                <?php echo ss_tool_card('tool-flkr-fckr.php', 'FLKR FCKR', 'Windows', 'Private alpha', 'A Flickr archive without resetting its history. Photographs, titles, descriptions, tags, upload dates, views, comments, and likes all make the trip.', 'flkr-fckr.png', 'FLKR FCKR importing a Flickr archive'); ?>
                <?php echo ss_tool_card('tool-smackpress.php', 'SMACKPRESS', 'Windows', 'Private alpha', 'A WordPress photo blog into SMACKTALK, one post at a time, with a review step for each. For the blogs where every post deserves a look.', null); ?>
                <?php echo ss_tool_card(null, 'BLOGGER FLOGGER', 'Windows', 'Private alpha', 'Bring a Blogger site into SMACKTALK from a Google Takeout. Posts, pages, labels and photographs come with it.', null); ?>
                <?php echo ss_tool_card(null, 'GHOSTED', 'Windows', 'Test build', 'Bring an archive from Ghost into SMACKTALK.', null); ?>
                <?php echo ss_tool_card(null, 'FED UP', 'Windows', 'Private alpha', 'Bring a Fediverse archive into SNAPSMACK.', null); ?>
            </div>
        </div>
    </section>

    <section class="tool-group" id="keep">
        <div class="wrap">
            <div class="tool-group-head">
                <p class="site-discovery-kicker">Keep</p>
                <h2>Back it up, run the fleet</h2>
                <p>One site or twenty-five. Recoverable even when the original installation is gone.</p>
            </div>
            <div class="tool-cards">
                <?php echo ss_tool_card('tool-suyb.php', 'SMACK UP YOUR BACKUP', 'Windows', 'Private alpha', 'Back up one site or a fleet to local storage and cloud providers, audit what exists where, and recover from nothing. Long transfers checkpoint and resume.', 'suyb-backupinprogress-01.png', 'Smack Up Your Backup transferring a photography site backup'); ?>
                <?php echo ss_tool_card('tool-snap-hq.php', 'SNAP HQ', 'Windows', 'Private alpha', 'Local headquarters for the suite. Launch every tool from one place, discover the sites in your fleet, and share protected profiles, libraries, and prompts between the tools that need them.', 'snap-hq-new.png', 'SNAP HQ launcher and shared setup'); ?>
                <?php echo ss_tool_card(null, 'CRONOMETER', 'Windows', 'Private alpha', 'Check which scheduled jobs are running across your fleet.', null); ?>
                <?php echo ss_tool_card(null, 'INSTANT REPLAY', 'Windows', 'Test build', 'Restore a backup onto a test blog.', null); ?>
                <?php echo ss_tool_card(null, 'KEYS PLEASE', 'Windows', 'Test build', 'Manage and audit your site API keys.', null); ?>
                <?php echo ss_tool_card(null, 'DRIVE BY', 'Windows', 'Test build', 'Inventory backups and review what can be pruned.', null); ?>
            </div>
            <p class="suite-band">One rule across the whole suite: the local store is a cache of your <em>site</em>, never a second copy of your originals. You archive your own files. The tools never quietly shadow-copy them anywhere.</p>
        </div>
    </section>

    <section class="workshop">
        <div class="wrap">
            <p class="site-discovery-kicker">Not on the shelf yet</p>
            <h2>In the workshop</h2>
            <p class="lede">Still on the bench. Details on <a href="coming-soon.php">COMING UP THE REAR!</a></p>
            <div class="workshop-list">
                <a href="coming-soon.php"><strong>Take Your Shit With You</strong><span>The complete export. Ownership includes the right to leave.</span></a>
            </div>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
