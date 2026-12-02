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
$page_title       = 'Free Windows and Linux photo tools — SnapSmack';
$page_description = 'Free Windows and Linux desktop tools for SnapSmack: a non-destructive photo editor, offline composer, batch publisher, archive sorter, importers for Instagram, Flickr and WordPress, backup, and fleet management.';
$page_og_url      = 'https://snapsmack.ca/tools.php';
$nav_active       = 'goods-tools';

$page_css = <<<'CSS'
.tools-intro { max-width: 780px; }
.why-desktop { padding: 48px 0 56px; }
.why-desktop h2 { margin-bottom: 20px; }
.why-desktop-cols { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 32px; }
.why-desktop-cols p { margin: 0; font-size: .98rem; line-height: 1.55; color: var(--dark-grey); }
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
.tool-card-copy { padding: 20px 22px 24px; }
.tool-card-copy .meta { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; margin-bottom: 8px; }
.tool-card-copy .platform { color: var(--mid-grey); font: 700 .66rem/1.2 'Courier New', monospace; text-transform: uppercase; letter-spacing: .08em; }
.tool-card-copy .status { padding: 4px 8px; background: var(--black); color: var(--white); font: 700 .62rem/1 Arial, sans-serif; text-transform: uppercase; }
.tool-card-copy .status--beta { background: var(--red); }
.tool-card-copy h3 { margin-bottom: 8px; color: var(--black); font-size: 1.05rem; }
.tool-card-copy h3::after { content: " \2192"; color: var(--red); }
.tool-card-copy p { margin: 0; font-size: .9rem; line-height: 1.55; }
.suite-band { padding: 22px 26px; margin-top: 34px; border-left: 5px solid var(--red); background: var(--black); color: var(--white); font: 900 clamp(1rem, 1.9vw, 1.25rem)/1.4 Arial Black, Arial, sans-serif; }
@media (max-width: 700px) { .tool-cards { grid-template-columns: 1fr; } }
CSS;

require_once __DIR__ . '/includes/header.php';

function ss_tool_card(string $href, string $name, string $platform, string $status, string $line, ?string $shot, string $alt = ''): string {
    $beta = (stripos($status, 'beta') !== false) ? ' status--beta' : '';
    $img  = $shot
        ? '<div class="tool-card-shot"><img src="' . htmlspecialchars(ss_site_image_url('img/' . $shot)) . '" alt="' . htmlspecialchars($alt) . '" width="1920" height="1080" loading="lazy"></div>'
        : '<div class="tool-card-shot tool-card-shot--none" aria-hidden="true">' . '<span>' . htmlspecialchars($name) . '</span><small>screenshot coming soon</small>' . '</div>';
    return '<a class="tool-card" href="' . $href . '">' . $img .
        '<div class="tool-card-copy"><p class="meta"><span class="platform">' . htmlspecialchars($platform) . '</span><span class="status' . $beta . '">' . htmlspecialchars($status) . '</span></p>' .
        '<h3>' . htmlspecialchars($name) . '</h3><p>' . $line . '</p></div></a>';
}
?>
<main>
    <section class="page-header">
        <div class="wrap">
            <p class="site-discovery-kicker">BOX O' TRICKS!</p>
            <h1>The heavy lifting<br><span>happens on your desk.</span></h1>
            <p class="lede tools-intro">Free desktop tools for editing, publishing, migration, and running a SnapSmack fleet. The suite is currently in closed alpha.</p>
        </div>
    </section>

    <div class="wrap goods-nav-wrap">
        <nav class="goods-nav" aria-label="The Goods">
            <a href="features.php"><strong>THE GOODS!</strong><span>What SnapSmack actually does.</span></a>
            <a href="skins.php"><strong>GLAD RAGS!</strong><span>Skins: different sites, same dependable engine.</span></a>
            <a class="active" href="tools.php"><strong>BOX O' TRICKS!</strong><span>The free desktop suite.</span></a>
        </nav>
    </div>

    <section class="why-desktop" id="why-desktop">
        <div class="wrap">
            <p class="site-discovery-kicker">Why desktop</p>
            <h2>We said nothing here is new. This is the exception.</h2>
            <div class="why-desktop-cols">
                <p>For twenty years developers have pretended a browser tab was all you needed to publish a website. It was tolerable in the early days of Web 2.0. It is not workable now. Hosting has consolidated, and you pay more every year for less: your host kills your processes before they finish, you never get the memory you need or the storage you want, and your large backup job never completes. Running a real archive on budget hosting under most current publishing systems is becoming impossible.</p>
                <p>So SnapSmack does it the other way round. The server side is built to use as little as possible, and the heavy work moves to your desktop or laptop &mdash; a ten-year-old machine still beats a shared host. The desktop tools are powerful, work offline in many cases, and are always free. No hidden tiers, no upsells.</p>
                <p>Content management systems are old. Desktop applications are old. Using the second to drive the first is the one thing SnapSmack does that nobody else does. It just made sense.</p>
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
                <?php echo ss_tool_card('tool-snap-slapper.php', 'SNAP SLAPPER', 'Windows / Linux', 'Closed alpha', 'A private photo library and a real non-destructive editor. Normal mode for most photographs, Advanced mode when one needs the whole bench. LEWKS you can see, change, and keep. Generative Fill and Expand &mdash; and every AI edit goes on the record in the export, no off switch.', 'snapslapper-editor-norm.png', 'SNAP SLAPPER editor in Normal mode'); ?>
                <?php echo ss_tool_card('tool-cold-snap.php', 'COLD SNAP', 'Windows / Linux', 'Closed alpha', 'Write posts and build BIGGIE photo essays with no connection, from a local cold-storage copy of your site. Sync when the internet comes back.', 'coldsnap-workspace.png', 'COLD TAKE visual editor with a draft and the photo tray'); ?>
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
                <?php echo ss_tool_card('tool-sybu.php', 'SMACK YOUR BATCH UP', 'Windows / Linux', 'Closed alpha', 'Load a shoot, reorder it, assign categories and albums, keep the EXIF copyright, and publish the entire batch. Optional AI writes the captions and tags while the queue runs.', 'sybu-uploading.png', 'Smack Your Batch Up publishing a batch of photographs'); ?>
                <?php echo ss_tool_card('tool-gyss.php', 'GET YOUR SHIT SORTED', 'Windows / Linux', 'Closed alpha', 'An offline sorter for a whole blog. Repair missing titles, captions, alt text, tags and albums; reorder the feed; build carousels. Then push it back.', 'gyss-workspace.png', 'GET YOUR SHIT SORTED categories and albums workspace'); ?>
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
                <?php echo ss_tool_card('tool-unzucker.php', 'UNZUCKER', 'Windows / Linux', 'Closed alpha', 'Instagram export in, classic three-across grid out. Images, captions, hashtags, carousels, and original dates intact. Arrange the grid, lock the panoramas, walk away.', 'unzucker-gridsorter.png', 'Unzucker arranging an imported Instagram grid'); ?>
                <?php echo ss_tool_card('tool-flkr-fckr.php', 'FLKR FCKR', 'Windows / Linux', 'Closed alpha', 'A Flickr archive without resetting its history. Photographs, titles, descriptions, tags, upload dates, views, comments, and likes all make the trip.', 'flkr-fckr.png', 'FLKR FCKR importing a Flickr archive'); ?>
                <?php echo ss_tool_card('tool-smackpress.php', 'SMACKPRESS', 'Windows / Linux', 'Closed alpha', 'A WordPress photo blog into SMACKTALK, one post at a time, with a review step for each. For the blogs where every post deserves a look.', 'smackpress-workspace.png', 'SMACKPRESS WordPress source panel and post editor'); ?>
            </div>
            <ul>
                <li><strong>BLOGGER FLOGGER</strong> imports a Blogger archive from Google Takeout into SMACKTALK.</li>
                <li><strong>GHOSTED</strong> imports Ghost posts into SMACKTALK.</li>
                <li><strong>FED UP</strong> imports Fediverse content into SNAPSMACK.</li>
            </ul>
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
                <?php echo ss_tool_card('tool-suyb.php', 'SMACK UP YOUR BACKUP', 'Windows / Linux', 'Closed alpha', 'Back up one site or a fleet to local storage and cloud providers, audit what exists where, and recover from nothing. Long transfers checkpoint and resume.', 'suyb-backupinprogress-01.png', 'Smack Up Your Backup transferring a photography site backup'); ?>
                <?php echo ss_tool_card('tool-snap-hq.php', 'SNAP HQ', 'Windows', 'Closed alpha', 'Local headquarters for the suite. Launch every tool from one place, discover the sites in your fleet, and share protected profiles, libraries, and prompts between the tools that need them.', 'snap-hq-new.png', 'SNAP HQ launcher and shared setup'); ?>
            </div>
            <p class="suite-band">One rule across the whole suite: the local store is a cache of your <em>site</em>, never a second copy of your originals. You archive your own files. The tools never quietly shadow-copy them anywhere.</p>
        </div>
    </section>

    <section class="tool-group" id="more-in-snap-hq">
        <div class="wrap">
            <div class="tool-group-head">
                <h2>More tools in SNAP HQ</h2>
            </div>
            <ul>
                <li><strong>OH SNAP</strong> designs skins.</li>
                <li><strong>SMACK YOUR MOUTH</strong> moderates comments and writes replies.</li>
                <li><strong>SHOTS FIRED</strong> shows the publishing schedule.</li>
                <li><strong>CRONOMETER</strong> shows the health of scheduled fleet jobs.</li>
                <li><strong>INSTANT REPLAY</strong> restores a backup to a test blog.</li>
                <li><strong>KEYS PLEASE</strong> manages and audits API keys.</li>
                <li><strong>DRIVE BY</strong> inventories backups and helps prune them.</li>
            </ul>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
