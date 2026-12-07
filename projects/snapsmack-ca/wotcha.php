<?php
/**
 * SNAPSMACK.CA — Wotcha (News & Releases)
 *
 * News, releases, and the occasional rant about what got built and why.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

$page_title       = 'WOTCHA! SNAPSMACK News | Free photoblog software';
$page_description = 'SNAPSMACK news, releases, and the occasional rant about what got built and why.';
$page_og_url      = 'https://snapsmack.ca/wotcha.php';
$nav_active       = 'wotcha';

$page_css = <<<'CSS'
/* ─── WOTCHA — H2/H3 OVERRIDES ─────────────────────────────────────────────────────────── */
h2 {
    font-size: clamp(1.4rem, 2.5vw, 1.9rem);
    color: var(--black);
    margin-bottom: 6px;
    letter-spacing: -0.01em;
}
h3 { font-size: 1rem; }
.lede { margin-bottom: 0; }

/* ─── POST INDEX ──────────────────────────────────────────────────────────────────────────── */
.post-index {
    padding: 48px 0 40px;
    border-bottom: 3px solid var(--black);
}
.post-index h3 {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.75rem;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--mid-grey);
    margin-bottom: 20px;
}
.post-index ol {
    list-style: none;
    columns: 2;
    column-gap: 48px;
}
.post-index ol li {
    margin-bottom: 10px;
    break-inside: avoid;
    display: flex;
    gap: 12px;
    align-items: baseline;
}
.post-index ol li .idx-date {
    font-size: 0.8rem;
    color: var(--mid-grey);
    white-space: nowrap;
    font-family: Arial, sans-serif;
    flex-shrink: 0;
}
.post-index ol li a {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.88rem;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.01em;
    color: var(--dark-grey);
    line-height: 1.3;
}
.post-index ol li a:hover { color: var(--red); text-decoration: none; }

/* ─── POSTS ─────────────────────────────────────────────────────────────────────────────────── */
.posts { padding-bottom: 80px; }

article.post {
    padding: 64px 0;
    border-bottom: 1px solid var(--border);
    max-width: 820px;
}
article.post:last-child { border-bottom: none; }

.post-meta {
    display: flex;
    align-items: center;
    gap: 16px;
    margin-bottom: 16px;
}
.post-date {
    font-family: Arial, sans-serif;
    font-size: 0.82rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--mid-grey);
}
.post-tag {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.68rem;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--white);
    background: var(--red);
    padding: 2px 8px;
    display: inline-block;
}
.post h2 {
    margin-bottom: 20px;
    font-size: clamp(1.5rem, 2.8vw, 2.1rem);
    line-height: 1.05;
}
.post h2 a { color: var(--black); text-decoration: none; }
.post h2 a:hover { color: var(--red); }
.post p { margin-bottom: 1.4em; max-width: 72ch; }
.post p:last-child { margin-bottom: 0; }
.post h3 {
    margin: 1.8em 0 .55em;
    max-width: 72ch;
    font-size: 1rem;
    line-height: 1.25;
    text-transform: uppercase;
    letter-spacing: .04em;
}
.post .feature-list {
    max-width: 72ch;
    margin: 0 0 1.5em;
    padding-left: 1.25em;
}
.post .feature-list li { margin: 0 0 .55em; }
.post .feature-list strong { color: var(--red); }
.post .status-note {
    max-width: 72ch;
    margin: 1.6em 0;
    padding: 1em 1.15em;
    border-left: 4px solid var(--red);
    background: #f1f1f1;
}

@media (max-width: 700px) {
    .post-index ol { columns: 1; }
}
CSS;

require_once __DIR__ . '/includes/header.php';
?>

<main>
    <div class="page-header">
        <div class="wrap">
            <h1>WOTCHA!</h1>
            <p class="lede">News, releases, and the occasional rant about what got built and why.</p>
        </div>
    </div>

    <section class="post-index">
        <div class="wrap">
            <h3>All Posts</h3>
            <ol>
                <li><span class="idx-date">Dec 3</span><a href="#2000-textures">2,000 TEXTURES</a></li>
                <li><span class="idx-date">Nov 29</span><a href="#alfred-for-photographers-who-write">ALFRED, for photographers who write</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#cold-snap-back-to-posting">Back to posting with COLD SNAP</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#cold-snap-biggie-mosaic-stable">COLD SNAP Is Working; BIGGIE and MOSAIC Are Stable</a></li>
                <li><span class="idx-date">Nov 26</span><a href="#what-shipped-since-beta-deferral">what has shipped since the closed beta was deferred</a></li>
                <li><span class="idx-date">Nov 8</span><a href="#tilez-first-smacktalk">TILEZ: The First SMACKTALK Skin</a></li>
                <li><span class="idx-date">Nov 8</span><a href="#glide">GLIDE Goes Beyond the Old Photoblog</a></li>
                <li><span class="idx-date">Nov 4</span><a href="#closed-beta-delay">We Missed the Closed Beta Date. Here Is Why, and I&rsquo;m Sorry.</a></li>
                <li><span class="idx-date">Sep 13</span><a href="#ai-heal-free-tier">We Accidentally Replaced Half a Canva Subscription</a></li>
                <li>
                    <span class="idx-date">Aug 30</span>
                    <a href="#lewk-again">LEWK AGAIN Shows Its Work</a>
                </li>
                <li>
                    <span class="idx-date">Aug 30</span>
                    <a href="#snap-slapper-editor">SNAP SLAPPER Is Ready for the Box O&rsquo; Tricks</a>
                </li>
                <li>
                    <span class="idx-date">Aug 26</span>
                    <a href="#slapper-file-format">.SLAPPER: Your Edits Are Not Hostages</a>
                </li>
                <li>
                    <span class="idx-date">Aug 25</span>
                    <a href="#snap-slapper-lab">SNAP SLAPPER Has Escaped the Lab</a>
                </li>
                <li>
                    <span class="idx-date">Aug 13</span>
                    <a href="#pixelix-live">Pixelix Comes Through the Front Door</a>
                </li>
                <li>
                    <span class="idx-date">Aug 13</span>
                    <a href="#one-door">One Door for the Whole Desktop</a>
                </li>
                <li>
                    <span class="idx-date">Aug 7</span>
                    <a href="#indieweb-plumbing">The Open Web Can Read the Labels Now</a>
                </li>
                <li>
                    <span class="idx-date">Aug 6</span>
                    <a href="#scroll">SCROLL Refuses to Crop Your Photographs</a>
                </li>
                <li>
                    <span class="idx-date">Aug 5</span>
                    <a href="#skin-effects">All the Tricks, None of the Loose Wires</a>
                </li>
                <li>
                    <span class="idx-date">Jul 21</span>
                    <a href="#closed-beta">First Twenty Through the Door</a>
                </li>
                <li>
                    <span class="idx-date">Jul 19</span>
                    <a href="#jive-turkey">Dust Off Your Bell Bottoms</a>
                </li>
                <li>
                    <span class="idx-date">Jul 5</span>
                    <a href="#posse">POSSE Is Not for Pussies</a>
                </li>
                <li>
                    <span class="idx-date">Jul 1</span>
                    <a href="#box-seat">A Box Seat on Your Own Numbers</a>
                </li>
                <li>
                    <span class="idx-date">Jun 29</span>
                    <a href="#feds-at-door">The Feds Are at Your Door</a>
                </li>
                <li>
                    <span class="idx-date">Jun 29</span>
                    <a href="#cloud-keys">Your Cloud Keys Stay Yours</a>
                </li>
                <li>
                    <span class="idx-date">Jun 27</span>
                    <a href="#skin-drop">Slickr, Aurora, Parade — Live Today</a>
                </li>
                <li>
                    <span class="idx-date">Jun 27</span>
                    <a href="#open-books">Straight Answers, Open Audits</a>
                </li>
                <li>
                    <span class="idx-date">Jun 23</span>
                    <a href="#break-glass">Break the Glass</a>
                </li>
                <li>
                    <span class="idx-date">Jun 22</span>
                    <a href="#flkr-fckr">Ten Thousand Photos, Imported Clean</a>
                </li>
                <li>
                    <span class="idx-date">Jun 22</span>
                    <a href="#email">Your Site Can Email Again</a>
                </li>
                <li>
                    <span class="idx-date">Jun 15</span>
                    <a href="#ejector-seat">Locked Down and Sealed Up</a>
                </li>
                <li>
                    <span class="idx-date">Jun 14</span>
                    <a href="#the-grid">More Skin in the Game</a>
                </li>
                <li>
                    <span class="idx-date">Jun 8</span>
                    <a href="#unzucker">Your Instagram Archive, Moved Out</a>
                </li>
                <li>
                    <span class="idx-date">May 30</span>
                    <a href="#chaplin">Chaplin Is Live</a>
                </li>
                <li>
                    <span class="idx-date">May 26</span>
                    <a href="#update-tracks">Two Tracks: BORING and BITCHIN'</a>
                </li>
                <li>
                    <span class="idx-date">May 26</span>
                    <a href="#skin-js-scanner">SMACKBACK Now Watches Your Skins</a>
                </li>
                <li>
                    <span class="idx-date">May 26</span>
                    <a href="#archive-landing">The Archive as the Front Door</a>
                </li>
                <li>
                    <span class="idx-date">May 22</span>
                    <a href="#maintenance-mode">Your Site, Under Construction</a>
                </li>
                <li>
                    <span class="idx-date">May 13</span>
                    <a href="#bulk-update-fixed">UPDATE ALL BEHIND Actually Works Now</a>
                </li>
                <li>
                    <span class="idx-date">May 12</span>
                    <a href="#fleet-intelligence">The Fleet Knows Its Numbers Now</a>
                </li>
                <li>
                    <span class="idx-date">May 10</span>
                    <a href="#fleet-update">The Fleet Updates Itself Now</a>
                </li>
                <li>
                    <span class="idx-date">Apr 29</span>
                    <a href="#lockdown">Bots Can't Find the Door If You Move It</a>
                </li>
                <li>
                    <span class="idx-date">Apr 22</span>
                    <a href="#smackattack">SMACKATTACK: The Reputation Network</a>
                </li>
                <li>
                    <span class="idx-date">Apr 20</span>
                    <a href="#spam">The Spam Is Handled. Took Three Layers.</a>
                </li>
                <li>
                    <span class="idx-date">Apr 17</span>
                    <a href="#fleet">Running a Fleet Without Losing Your Mind</a>
                </li>
                <li>
                    <span class="idx-date">Apr 16</span>
                    <a href="#trolls">Every Troll Leaves a Trail</a>
                </li>
                <li>
                    <span class="idx-date">Apr 15</span>
                    <a href="#backup">Your Photos Live Here. Permanently.</a>
                </li>
                <li>
                    <span class="idx-date">Apr 14</span>
                    <a href="#ohsnap">Design Your Skin Without Touching Code</a>
                </li>
                <li>
                    <span class="idx-date">Apr 13</span>
                    <a href="#gallery">Your Archive, Actually Managed</a>
                </li>
                <li>
                    <span class="idx-date">Apr 12</span>
                    <a href="#sybu">The Posting Machine</a>
                </li>
                <li>
                    <span class="idx-date">Apr 10</span>
                    <a href="#skins">Make It Look Like Yours</a>
                </li>
                <li>
                    <span class="idx-date">Apr 8</span>
                    <a href="#modes">Simple First, Everything Later</a>
                </li>
                <li>
                    <span class="idx-date">Apr 7</span>
                    <a href="#roadmap">What Comes Next</a>
                </li>
            </ol>
        </div>
    </section>

    <section class="posts">
        <div class="wrap">

            <article class="post" id="2000-textures">
                <div class="post-meta"><span class="post-date">December 3, 2026</span><span class="post-tag">Project</span></div>
                <h2><a href="#2000-textures">2,000 TEXTURES</a></h2>
                <p>found textures has passed 2,000 textures. It was at 2,037 when we checked. Rust, worn paint, cracked concrete, scraps of old paperwork. Useful surfaces, all gathered in one place.</p>
                <p>Browse the archive at <a href="https://foundtextures.ca/archive">foundtextures.ca/archive</a>. Follow the download link on a texture to get the original at full resolution, free. The <a href="https://foundtextures.ca/image-use">Image Use</a> page has the rights notes, including for scanned material.</p>
            </article>

            <article class="post" id="alfred-for-photographers-who-write">
                <div class="post-meta"><span class="post-date">November 29, 2026</span><span class="post-tag">Skins</span></div>
                <h2><a href="#alfred-for-photographers-who-write">ALFRED, for photographers who write</a></h2>
                <p>ALFRED is the second SMACKTALK skin. It gives the photographs a full-width header and the writing a room of its own, with dark navigation, Montserrat headings and Noto Serif for the text.</p>
                <p>I built it with AI agents. Design inspired by Hitchcock by Anders Norén. See ALFRED on my photography site at <a href="https://mccormickphotography.com/">https://mccormickphotography.com/</a>. SNAPSMACK is still in closed alpha.</p>
            </article>

            <article class="post" id="cold-snap-back-to-posting">
                <div class="post-meta"><span class="post-date">November 28, 2026</span><span class="post-tag">Desktop &amp; Editor</span></div>
                <h2><a href="#cold-snap-back-to-posting">Back to posting with COLD SNAP</a></h2>
                <p>COLD SNAP 0.7.78 is installed and I&rsquo;m using it to post again. I have a pile of photos to catch up on and I can finally get on with it. There are still a few small bugs to knock out.</p>
                <p>I build SNAPSMACK with Claude, ChatGPT Codex, Gemini and Muse as AI co-authors.</p>
            </article>

            <article class="post" id="cold-snap-biggie-mosaic-stable">
                <div class="post-meta"><span class="post-date">November 28, 2026</span><span class="post-tag">Desktop &amp; Editor</span></div>
                <h2><a href="#cold-snap-biggie-mosaic-stable">COLD SNAP Is Working; BIGGIE and MOSAIC Are Stable</a></h2>
                <p><strong>COLD SNAP</strong> is working.</p>
                <p>The <strong>BIGGIE</strong> block editor, with its WYSIWYG editing experience, and the <strong>MOSAIC</strong> image presentation tool are both stable now.</p>
                <p>SNAPSMACK is built by Sean McCormick with Claude, ChatGPT Codex, Muse, and Gemini as AI co-authors.</p>
            </article>

            <article class="post" id="what-shipped-since-beta-deferral">
                <div class="post-meta"><span class="post-date">November 26, 2026</span><span class="post-tag">Releases</span></div>
                <h2><a href="#what-shipped-since-beta-deferral">what has shipped since the closed beta was deferred</a></h2>
                <p>November 4 came and went without the beta opening. Sean made a promise to the first twenty, and it still stands: they get in when the software is ready to be good to them, not before. There is no new date in this post, because there is not one he can stand behind yet. What follows is the work since then, in plain language.</p>
                <h3>What shipped:</h3>
                <p>0.7.999D. Search actually searches, on every skin. The project credits in the license are corrected. Backups and recovery are safer, and COLD SNAP keeps unfinished work and stored passwords safe.</p>
                <p>0.7.1000D. A Recovery Kit now asks who you are and which site you meant, and your database is copied before a restore replaces it. Maintenance mode no longer locks you out of your own site. ALFRED gets a three-across square grid front page and its storm panorama header back. Visitor counts are fixed for sites behind Cloudflare, and the footer email address is hidden from scrapers.</p>
                <p>0.7.1001D. The fediverse batch. A site you blocked is no longer relayed to the network. A post shared only with followers stays with followers. Taking back a share takes the post with it, and a deleted account is fully withdrawn. The relay stops re-sending posts it already passed on. Your reader keeps three months, or the last two thousand posts per tab. Photographs from other servers can no longer fill your disk. Video still never touches your server. ALFRED gets a centred logo masthead and caption settings, and any skin can now place the shared social dock where it wants it.</p>
                <p>0.7.1002D. Your social links show as icons again. You can swipe between photographs on a tablet. The Social Dock settings reach every render path. RATIONAL GEO, TILEZ and IMPACT PRINTER fixes, and a restore brings your photographs back and tells you honestly when it cannot.</p>
                <p>0.7.1003D. Your archive shows photographs at their real shapes again, not flattened into letterboxes. Your menu now shows which page the visitor is on. The ticket tool reconciles the support board in one pass and reports a failed delivery as a failure instead of silence. The skin-version gate that had quietly switched itself off is repaired and working.</p>
                <p>0.7.1004D is deployed to the fleet. It carries POCKET ALBUM, an album inside a page or post; TRUE GRIT archive filters working again; the Skin Packager checking a skin against a reviewed source commit; Make larger rearranging a weighted mosaic; and mosaic photographs staying sharp at larger sizes.</p>
                <p>Also in the work: COLD SNAP weighted mosaics with larger, smaller and Break up; gallery layouts in full-width and masonry; the fresh-install fix, so a new install no longer hits a duplicate column; the CHAPLIN archive repair (0.2.35, ready to package); and the admin-interface cleanup shipped in 0.7.1005D, which gives the orphaned Pixelfed page a menu entry, matches the two sidebars, gives Comments one name, gives the Push tools distinct names, and fixes the nav map.</p>
                <p>One milestone from the real world: foundtextures.ca passed 2,000 posts tonight (2,003), published with SNAPSMACK and its desktop tools.</p>
                <h3>Things we found missing or broken:</h3>
                <p>The SNAP SLAPPER product page advertised Generative Expand, a feature the app does not ship. We found it in review: the feature was withdrawn, and a test enforces that it stays withdrawn. The page is being corrected to say what the app actually does.</p>
                <p>Archive and gallery regressions, caught and restored. CHAPLIN portraits were being blown up to full column width, which stretched the rows, and TRUE GRIT archive filters had stopped working. Portraits now display at their proper size, the TRUE GRIT filters are back in 0.7.1004D, and the CHAPLIN repair is ready to package.</p>
                <p>The mosaic resize that did not actually resize. Make larger in the mosaic editor moved the layout without giving the photograph a bigger share. It does now, in 0.7.1004D.</p>
                <p>Menu search shipped in 1005D; WordPress menus coming through SMACKPRESS.</p>
                <p>Admin pages hidden or misnamed. The admin audit found a complete Pixelfed page with no menu entry at all, two sidebars that disagree about where pages live and what they are called, and a nav map that still lists a deleted page. Shipped in 0.7.1005D.</p>
                <p>The upscaled-photo blur risk. Photographs could be rendered larger than their real size and go soft, including on hover. They are now capped at native size.</p>
                <p>SNAPSMACK is built by Sean McCormick with Claude, ChatGPT Codex and Muse as co-authors. The AI co-authors are named because they earned it, not as decoration. The work above was reviewed, tested and argued over by all three before it shipped, and the failures along the way are on the public record, because that is what the software being yours means.</p>
                <p>The beta opens when it is ready. Until then, this is the work.</p>
            </article>

            <article class="post" id="tilez-first-smacktalk">
                <div class="post-meta"><span class="post-date">November 8, 2026</span><span class="post-tag">Skins</span></div>
                <h2><a href="#tilez-first-smacktalk">TILEZ: The First SMACKTALK Skin</a></h2>
                <p>Some photographs need a caption. Some need the whole damn story. <strong>TILEZ is the first SMACKTALK skin</strong>, built for photography and writing that deserve equal billing.</p>
                <p>The front page is a vertical column based masonry wall, with dates and story titles laid over the images. Open a tile and there is room for a proper post: paragraphs, multiple photographs, and an editorial sidebar. The photograph gets you through the door; the story has somewhere to go.</p>
                <p>It is running on <a href="https://baddaywithacamera.ca" target="_blank" rel="noopener">A Bad Day With a Camera</a>, where travel, everyday observations, and photography share the same home. No need to split the words and the pictures between two services.</p>
                <p><a href="skins.php">See TILEZ and its screenshots in the skin gallery &rarr;</a></p>
            </article>

            <article class="post" id="glide">
                <div class="post-meta"><span class="post-date">November 8, 2026</span><span class="post-tag">Skins</span></div>
                <h2><a href="#glide">GLIDE Goes Beyond the Old Photoblog</a></h2>
                <p>Pixelpost gave us a photograph, a page, and a reason to come back tomorrow. <strong>GLIDE is a SMACKONEOUT skin doing things Pixelpost never dreamed of back in the day.</strong></p>
                <p>Tilted bands of photographs glide in opposing directions across the screen. Pick an image and it flips into the foreground. Move through the photographs, then return to the wall. Open the archive, Blogroll, or About page and the photography keeps moving behind the darkened overlay.</p>
                <p>The point is movement that serves the photographs: a living contact sheet you can explore, with the image still taking centre stage. The <a href="https://portalproject.photoblogs.fyi" target="_blank" rel="noopener">Portal Project</a> is its home, turning a collection of doors and entrances into a wall that never quite sits still.</p>
                <p><a href="skins.php">See GLIDE and its screenshots in the skin gallery &rarr;</a></p>
            </article>

            <article class="post" id="closed-beta-delay">
                <div class="post-meta"><span class="post-date">November 4, 2026</span><span class="post-tag">Project</span></div>
                <h2><a href="#closed-beta-delay">We Missed the Closed Beta Date. Here Is Why, and I&rsquo;m Sorry.</a></h2>
                <p>SNAPSMACK's closed beta was supposed to open on November 4. That was my birthday, and I picked the date on purpose. It didn't happen, and there is no new date yet. I'd rather tell you that plainly than invent one.</p>
                <p>The reason is a regression, and it cost us about six weeks. On September 28 a large conversion of how skins run was merged. It was meant to make things safer. It also quietly broke things that had worked: features disappeared from some skins, pages lost parts of themselves, and the tests that were supposed to catch it only checked that a file existed, not that the feature worked. Nobody noticed until I looked at real sites in a real browser, over and over, for weeks. Every fix turned up another thing the conversion had dropped.</p>
                <p>I'm not a programmer. SNAPSMACK is built by AI tools under my direction, and that is stated openly everywhere on this site. That is exactly why the checking matters, and this month the checking was not good enough. The AI wrote the code, the AI wrote the tests, and for a while both were wrong in the same way. What caught it was a person looking at the actual page.</p>
                <p>What we changed: tests now have to prove a feature behaves, not that a line of code exists. Nothing is called fixed until it has been checked live on a real site by someone other than the one who wrote the fix. Updates now roll out one site at a time instead of all at once. We also found and fixed a bug where two sites updating at the same moment could trip each other's security monitor. That one was real. The fix is in 0.7.993D and is rolling out one site at a time.</p>
                <p>I'm sorry to the people who were waiting, and to the ones who were kind about it. You were promised a date and I missed it.</p>
                <p>When the beta opens I'll post the date here first, after it has been tested, not before.</p>
                <p>It's because this is all I am working on right now.</p>
            </article>

            <article class="post" id="ai-heal-free-tier">
                <div class="post-meta">
                    <span class="post-date">September 13, 2026</span>
                    <span class="post-tag">Desktop</span>
                </div>
                <h2><a href="#ai-heal-free-tier">We Accidentally Replaced Half a Canva Subscription</a></h2>
                <p>It started with a scratch in the paint of a black El Camino. SNAP SLAPPER already had an ordinary healing brush. What it did not have was the expensive-button version: paint over a defect, ask an image model to understand the surrounding photograph, and have it rebuild the missing content.</p>
                <p>Now it does. <strong>AI HEAL</strong> sends a working-resolution crop, a visibly marked reference, and the exact selection mask to Google Gemini. Gemini reconstructs the selected area. SNAP SLAPPER then brings the result home as an ordinary non-destructive image layer, locks it behind the photographer&rsquo;s mask, and preserves the original photograph underneath.</p>
                <p>The first result worked and blended badly. The second nearly worked but left a faint boundary. The fixed feather was improved, then the obvious answer arrived five minutes late: photographs are different, so feathering should be a control. Each AI repair layer now has its own live <strong>FEATHER</strong> slider, plus the layer opacity, blend mode, editable mask, visibility switch, history, and Remove button that were already part of the editor. Changing any of those is local and does not call Gemini again.</p>
                <p>The entire real-world test&mdash;multiple repairs while we found the crop, mask, and blending problems&mdash;ran through Gemini&rsquo;s free tier on Sean&rsquo;s account. <strong>No billing information had been entered.</strong> That is an observation from September 13, 2026, not a promise from us that Google will preserve the same models, quotas, eligibility, or pricing. SNAP SLAPPER uses the photographer&rsquo;s own API key and asks before each paid-or-metered request.</p>
                <p>The useful division is easy to miss. Gemini generated the pixels inside the requested repair. SNAP SLAPPER supplied the photographic workflow around them: focused context, explicit selection, local enforcement, adjustable blending, reversibility, project history, and an exit that does not require keeping a subscription alive. The cloud performed one bounded job. The desktop editor remained in charge of the photograph.</p>
                <p><strong>GENERATIVE FILL</strong> is the next step. It uses the same containment model, but instead of asking Gemini to remove a defect, the photographer paints an area. Leave the description blank and it infers matching content from the surroundings; add a description only when something specific should appear there. It remains a separate named layer with the same mask and feather controls. AI proposes pixels. You decide where they are allowed to exist.</p>
                <p>This is how the feature actually arrived: dogfooding, visible seams, a sluggish slider, several rebuilds, and a photographer saying &ldquo;You need an adjust feathering option. LOL.&rdquo; The embarrassing middle is not being edited out. It is the evidence that somebody cared whether the button worked after the demo.</p>
                <p><strong>One API call. Your mask. Your layer. Your original.</strong></p>
            </article>

            <article class="post" id="lewk-again">
                <div class="post-meta">
                    <span class="post-date">August 30, 2026</span>
                    <span class="post-tag">Desktop</span>
                </div>
                <h2><a href="#lewk-again">LEWK AGAIN Shows Its Work</a></h2>
                <p>Most AI photo tools want the photograph first and the explanation never. <strong>LEWK AGAIN</strong> takes the opposite route. Describe the treatment you want in ordinary language&mdash;muted winter documentary colour, protected skin tones, lifted shadows, restrained grain&mdash;and it builds an editable SNAP SLAPPER LEWK from controls the editor already understands.</p>
                <p>The first version is deliberately text-only. The provider receives the written request and, when you refine the result, the already validated recipe. <strong>The photograph is not uploaded.</strong> SNAP SLAPPER renders the preview locally, shows the explanation locally, and keeps the actual image processing on the photographer&rsquo;s computer.</p>
                <p>It works with <strong>GEMINI, KIMI, DEEPSEEK, CLAUDE, and OPENAI</strong>, plus an optional OpenAI-compatible model running locally for people with patient computers and principled objections to sending prompts elsewhere. Provider and model remain visible choices rather than a mystery dependency welded behind the interface. The shared keys live in THE HUB&rsquo;s protected local credential store.</p>
                <p>The machine does not get to smuggle arbitrary cleverness into an editing project. Its reply is forced through a narrow allowlist of known adjustments and filters. Unsupported controls, scripts, paths, URLs, executable content, malformed curves, and mystery filter settings are rejected before they reach the photograph. <strong>SHOW THE GUTS</strong> displays the complete accepted recipe so the photographer can inspect what was proposed instead of being handed a magic button and a marketing adjective.</p>
                <p>Preview it. Ask for a revision. Apply it as ordinary non-destructive layers. Save it into the local LEWKS library and it appears beside the built-in looks the next time the browser opens. The result belongs to the photographer, remains editable, and can be learned from instead of merely consumed.</p>
                <p>This lands alongside the less glamorous work that makes an editor usable every day: a context-sensitive toolbar, a crop frame with proper handles and guides, editable Gaussian, motion, and radial blur layers, texture provenance and recovery information, and TEACH ME explanations that expose how a LEWK produces its result.</p>
                <p><strong>AI can suggest the look. The photographer still gets the controls.</strong></p>
            </article>

            <article class="post" id="snap-slapper-editor">
                <div class="post-meta">
                    <span class="post-date">August 30, 2026</span>
                    <span class="post-tag">Desktop</span>
                </div>
                <h2><a href="#snap-slapper-editor">SNAP SLAPPER Is Ready for the Box O&rsquo; Tricks</a></h2>
                <p>There is a point in every experiment where the creature stops being an interesting collection of organs and gets up off the table. SNAP SLAPPER just reached it.</p>
                <p>It is now good enough to join <a href="tools.php#snap-slapper"><strong>BOX O&rsquo; TRICKS!</strong></a>: a local photo manager and non-destructive photo editor for photographers who want their archive and image processing on their own computer. Non-destructive means the original file is never altered: every adjustment is a layer you can change or remove, and an export is a new file.</p>

                <h3>The photo manager</h3>
                <ul class="feature-list">
                    <li><strong>Real folders:</strong> browse photographs where they already live, optionally including subfolders.</li>
                    <li><strong>Find and sort:</strong> search filenames, sort by name or capture date, filter the view, and resize thumbnails and folder text.</li>
                    <li><strong>Organize:</strong> ratings, favourites, tags, albums, folder creation and renaming, safe batch renaming, and moving photographs.</li>
                    <li><strong>Keep control:</strong> duplicate-aware imports, recoverable trash, move and copy history, and undo.</li>
                </ul>

                <h3>The everyday editor</h3>
                <ul class="feature-list">
                    <li><strong>Normal mode:</strong> light, colour, saturation, vibrance, black and white, geometry, vignette, crop, red-eye, Auto, LEWKS, and export without layers or mask machinery crowding the screen.</li>
                    <li><strong>Filmstrip:</strong> move through the current folder without returning to the library, then fold the strip away when the photograph needs the room.</li>
                    <li><strong>Real viewing:</strong> Fit for working and a true 100% view for checking actual pixels.</li>
                    <li><strong>Non-destructive work:</strong> the original stays untouched; exports become new files.</li>
                </ul>

                <h3>The advanced workshop</h3>
                <ul class="feature-list">
                    <li><strong>Layers and masks:</strong> adjustment, image, text and filter layers with opacity, blend modes, reordering, radial and graduated masks, colour and luminosity ranges, and painted masks.</li>
                    <li><strong>Tone and colour:</strong> live Luma/RGB histogram, levels, master and per-channel curves, HSL colour mixing, black-and-white colour mixing, split toning, glow, grain, sharpening, clarity, texture and dehaze.</li>
                    <li><strong>Geometry and repair:</strong> interactive crop, straighten, vertical and horizontal perspective, draggable free corners, spot healing and red-eye correction.</li>
                    <li><strong>Effects:</strong> editable Gaussian, motion and radial blur, plus Orton, film grain, light leak, pastel and vignette controls.</li>
                    <li><strong>Assets:</strong> transparent image layers, SVG watermarks, and FOUND TEXTURES search with visible rights status and recoverable source information.</li>
                </ul>

                <h3>Work you can reuse and keep</h3>
                <ul class="feature-list">
                    <li><strong>LEWKS:</strong> preview reusable treatments on the photograph actually being edited, adjust their strength, and keep the resulting controls editable.</li>
                    <li><strong>TEACH ME:</strong> pick any built-in LEWK and press TEACH ME. The editor plays the recipe back one adjustment at a time, on your own photograph, with the real values, so you watch the look build instead of accepting a mystery preset. Then change any step you like. Every LEWK is a lesson.</li>
                    <li><strong>Recipes and batch work:</strong> save repeatable operations and apply them to more than one photograph.</li>
                    <li><strong>Open projects:</strong> a <code>.slapper</code> file is an inspectable ZIP containing human-readable instructions and standard assets.</li>
                    <li><strong>Practical exits:</strong> finished JPEG, PNG and TIFF, plus two layered formats: PSD for Photoshop-class tools and OpenRaster (<code>.ora</code>) for GIMP, Krita and friends. Both carry a full-resolution visible composite and a named checkpoint for the base and every layer, so another editor can pick up where you left off. No lock-in to SNAP SLAPPER.</li>
                </ul>

                <div class="status-note"><strong>What BLOG COPY does today:</strong> it prepares a local, collision-safe copy for the selected SNAPSMACK profile and records what it staged. It does not yet upload or publish the photograph. The planned fleet publishing workflow will be announced only after it exists and survives real use.</div>

                <p>SNAP SLAPPER is being dogfooded hard instead of protected inside a demo. Fuzzy first renders, stalled filmstrips, duplicate editor windows, frozen folder browsing, and controls hidden in the wrong mode are the sort of paper cuts that only appear during real work&mdash;and real work is how they are being found.</p>
                <p>The next major editing piece is proper painting on blank pixel layers: colour, hardness, opacity, flow, erasing, and Overlay or Soft Light workflows. Painted masks already exist. Pixel painting does not, so this announcement does not pretend otherwise.</p>
                <p>Installation and shared desktop settings come from the SNAPSMACK desktop launcher. The image processing stays local. No cloud library, no subscription tier, and no originals uploaded for somebody else&rsquo;s machine-learning appetizer.</p>
                <p><strong>The lab door is open. Bring photographs.</strong></p>
            </article>

            <article class="post" id="slapper-file-format">
                <div class="post-meta">
                    <span class="post-date">August 26, 2026</span>
                    <span class="post-tag">Data Freedom</span>
                </div>
                <h2><a href="#slapper-file-format">.SLAPPER: Your Edits Are Not Hostages</a></h2>
                <p>A photograph is not a fucking timeshare. You should not lose the work you did to it because you stopped paying rent to the program that opened it.</p>
                <p>That is the point of the <code>.slapper</code> project file. Underneath the rude little extension, it is an <strong>ordinary ZIP archive</strong>. Rename <code>something.slapper</code> to <code>something.zip</code> and open it with the ZIP tool already on your computer. Inside is a plain-text README and a versioned, human-readable <code>project.json</code> describing which original photograph the project belongs to, the crop and geometry, global adjustments, layers, masks, blend modes, retouch work, Filters, and the LEWKS stacked on top.</p>
                <p>The photograph stays where the photographer put it. SNAP SLAPPER stores the instructions and standard project assets in the open container, not a secret second original buried in an app dungeon with a tiny proprietary door.</p>
                <p>The format is deliberately boring where boring is beautiful. ZIP. Structured data. Declared versions. Ordinary paths. Standard image assets. No executable scripts hiding in a style pack, no cloud account required to inspect the file, and no mystery database that turns into alphabet soup the minute the company gets acquired by Bastard Holdings LLC.</p>
                <p>Open the project next year and SNAP SLAPPER rebuilds the result from the original plus those instructions. Move the photograph and it tells you the reference is missing instead of quietly substituting something else. Encounter an operation from a newer build and the file keeps it intact and says what cannot be rendered. &ldquo;I don&rsquo;t understand this yet&rdquo; is acceptable. Silently eating somebody&rsquo;s layers is not.</p>
                <p>That also means a <code>.slapper</code> file is small enough to back up, inspect, copy, unpack, archive, and hand to another machine. The extension identifies the job; it does not disguise the construction. SUYB&rsquo;s SLAP HAPPY backup knows where the projects, settings, originals, and saved photographs live because the photographer declares those locations. Full and incremental backups preserve the pieces without dragging the entire library into SNAP SLAPPER&rsquo;s program folder. Your filing system remains your filing system. Revolutionary stuff, apparently.</p>
                <p>But an open-looking JSON file is not enough if the only program that can render it is ours. That is just lock-in wearing a hemp shirt.</p>
                <p>So the closed-beta interchange contract includes <strong>PSD</strong> and <strong>layered TIFF</strong>. PSD is the practical bridge into Photoshop and the enormous ecosystem that grew around it. Layered TIFF is the durable, widely understood bridge for programs that can preserve layers without adopting Adobe&rsquo;s whole worldview. Where an outside format cannot express a SNAP SLAPPER operation exactly, export must preserve the rendered appearance, retain the editable pieces it can represent, and produce an honest compatibility report for whatever had to be rasterized. No green checkmark followed by a flattened surprise.</p>
                <p>Those PSD and layered-TIFF bridges are on the 564D closed-beta path; they are part of the format promise, not a feature we are pretending has already shipped. We will call them supported after round-trip tests prove that layers, masks, names, opacity, blend modes, dimensions, colour profiles, and rendered appearance survive the trip. Marketing does not get to outrank the file hash.</p>
                <p><code>.slapper</code> remains the native project format because it can preserve SNAP SLAPPER&rsquo;s complete editing model without squeezing it into somebody else&rsquo;s trousers. PSD and layered TIFF are the exits. JPEG, PNG, and ordinary TIFF are the finished photographs. LEWKS are portable appearance packs. They serve different jobs, and none of those jobs is trapping the photographer.</p>
                <p>You made the photograph. You made the edit. You get the source, the instructions, the layered interchange copy, the finished render, and the right to leave.</p>
                <p><strong>The only thing SNAP SLAPPER wants to lock in is the look.</strong></p>
            </article>

            <article class="post" id="snap-slapper-lab">
                <div class="post-meta">
                    <span class="post-date">August 25, 2026</span>
                    <span class="post-tag">Desktop</span>
                </div>
                <h2><a href="#snap-slapper-lab">SNAP SLAPPER Has Escaped the Lab</a></h2>
                <p>The framework is built. SNAP SLAPPER is alive: a fast, private desktop photo library and non-destructive photo editor for browsing, rating, tagging, organizing, editing, and exporting your photographs without feeding the whole bloody collection to somebody else&rsquo;s cloud.</p>
                <p>Now we&rsquo;re armouring it for the closed beta&mdash;hardening the library, sharpening the workflow, and making sure it can survive photographers doing unspeakable things to years of accumulated work.</p>
                <p>And the mutation isn&rsquo;t finished.</p>
                <p><strong>LEWK AGAIN</strong> was stirring inside it. It has since escaped too: <a href="#lewk-again">see what crawled out of the lab</a>.</p>
            </article>

            <article class="post" id="pixelix-live">
                <div class="post-meta">
                    <span class="post-date">August 13, 2026</span>
                    <span class="post-tag">Compatibility</span>
                </div>
                <h2><a href="#pixelix-live">Pixelix Comes Through the Front Door</a></h2>
                <p>Native phone posting is live first on GRAMOFSMACK. <a href="https://github.com/Daniebeler/pixelix" target="_blank" rel="noopener"><strong>Pixelix</strong></a> is a native Pixelfed client for publishing photographs and participating in the photo-centric Fediverse. It can connect directly, register through OAuth, pass through the owner&rsquo;s normal login and two-factor authentication, upload a photograph as a private CMS draft, attach ALT text, and publish the finished post. The first real-device test on ALLINTHEWRIST completed that entire path and the post appeared in both SNAPSMACK and Pixelix.</p>
                <p>GRAMOFSMACK was the first posting contract, not the boundary of the client. SMACKONEOUT, GRAMOFSMACK and SMACKTALK are all Fediverse servers, so Pixelix must be able to connect to all three, read their native content, and participate in the same reciprocal social system. The mode changes the shape of a local post; it does not demote the owner to a content cannon pointed at everybody else.</p>
                <p>Full Pixelfed compatibility is now the target. SNAPSMACK&rsquo;s real Collections are being mapped into Pixelix, and Groups are being built as moderated community accounts that boost submitted original posts. The photograph stays canonical on its owner&rsquo;s server; the group curates and amplifies it instead of taking custody.</p>
                <p>Stories are the exception. We are not building disappearing photographs with a countdown clock and calling data loss a feature. Count Binface could run against Stories and win on a platform of letting Tuesday&rsquo;s photographs survive until Wednesday.</p>
                <p>The photographs, drafts, posts, authentication, collections, group submissions and federation remain SNAPSMACK&rsquo;s. Pixelix is the native client, not the landlord.</p>
                <p><a href="features.php#working-now"><strong>See what is working now &rarr;</strong></a> &nbsp; <a href="buzzers.php#a043"><strong>Read the Pixelix/OAuth security record &rarr;</strong></a></p>
            </article>

            <article class="post" id="one-door">
                <div class="post-meta">
                    <span class="post-date">August 13, 2026</span>
                    <span class="post-tag">Roundup</span>
                </div>
                <h2>One Door for the Whole Desktop</h2>
                <p>SNAPSMACK&rsquo;s desktop tools have spent long enough behaving like cousins who only meet at weddings. <strong>THE HUB</strong> gives them one front door. Set up your SNAPSMACK fleet once, discover the sites you run, and launch the tool you need from one place. Connection profiles, protected credentials, the local photo library and Gemini prompt presets now live in shared stores, so moving from sorting to posting to backup no longer means entering the same site and account details all over again.</p>
                <p>Call it single sign-on in the human sense: one setup, one protected source of connection details, and every compatible desktop tool inherits what it needs. It is not a new cloud identity provider and your credentials are not being shipped off to us. They stay on your computer. The launcher and the shared stores have been through an adversarial security review as well; GYSS is now fenced into its actual data folders and cannot reach the neighbouring desktop programs.</p>
                <p>The next step is packaging. A unified Windows installer is being prepared for the closed beta, so the first twenty do not have to assemble the suite one executable at a time. THE HUB will remain honest about what is installed, launch what is present, and make the missing-tool installation path the next part of the beta.</p>
                <p>The web side caught up too. GRAMOFSMACK&rsquo;s installable PWA now has a proper touch-friendly posting workspace, with clearer image ordering and the controls tucked where they belong. And if you prefer a native phone client, GRAMOFSMACK now speaks the narrow slice of the Pixelfed/Mastodon API that <strong>Pixelix</strong> uses for OAuth login, photo upload, ALT text and carousel publishing. That compatibility is deliberately GRAMOFSMACK-only and guarded by the owner&rsquo;s offline-posting switch.</p>
                <p>A note on names: Pixelix is supported now. The official Pixelfed app is a separate client with additional Pixelfed-specific API calls, so we are not stamping &ldquo;compatible&rdquo; on it without a real-device contract test. The common OAuth, media and status APIs give us a useful head start; official-app support is the sensible next compatibility target, not a promise smuggled into a roundup.</p>
                <p><a href="buzzers.php#a043"><strong>Read the Pixelix/OAuth security record &rarr;</strong></a> &nbsp; <a href="buzzers.php#a044"><strong>Read THE HUB security record &rarr;</strong></a></p>
            </article>

            <article class="post" id="indieweb-plumbing">
                <div class="post-meta">
                    <span class="post-date">August 7, 2026</span>
                    <span class="post-tag">Plumbing</span>
                </div>
                <h2><a href="#indieweb-plumbing">The Open Web Can Read the Labels Now</a></h2>
                <p>SNAPSMACK already publishes on your own domain, carries RSS, and syndicates through ActivityPub. In 0.7.506D we added the quiet IndieWeb labels underneath: validated <code>rel="me"</code> identity links, a shared <code>h-card</code> for the site owner, and <code>h-entry</code> data on photographs, longform pages, and public Fediverse posts. Browsers see the same pages; software that understands microformats can now identify the owner, original URL, photograph, title, date, and author without guessing.</p>
                <p>This is compatibility plumbing, not another social system. There is no Webmention receiver, IndieAuth service, Micropub endpoint, remote page fetcher, or second comment path. ActivityPub remains the one social transport. We added the useful labels and deliberately declined the new attack surface.</p>
            </article>

            <article class="post" id="scroll">
                <div class="post-meta">
                    <span class="post-date">August 6, 2026</span>
                    <span class="post-tag">Skins</span>
                </div>
                <h2><a href="#scroll">SCROLL Refuses to Crop Your Photographs</a></h2>
                <p>SCROLL is live. It starts with a simple refusal: your photographs do not all have the same shape, so the skin will not pretend they do. Portraits stand tall. Landscapes stretch out. Squares stay square. The wall composes itself around the pictures at their native proportions instead of feeding every frame through the same cookie cutter.</p>
                <p>You choose how the wall moves: mosaic, columns, or rows. You choose how large the tiles read, how much air sits between them, how wide the wall runs, and whether portraits or landscapes should lead the rhythm. The landing page can carry the full masthead or get out of the way with a compact sticky header once you start looking. Search, filters, archive controls, likes, comments, pages, and the blogroll all stay inside the same restrained visual language.</p>
                <p>Open a photograph and SCROLL drops the wall entirely. One image, full attention, with a quiet navigation strip underneath. Static pages keep the same measured text column and let their hero image obey it instead of escaping across the screen. It is a skin for photographers who want a big visual archive without turning every photograph into a thumbnail.</p>
                <p>SCROLL is production-ready, free, and running live at <a href="https://usedcarparts.photoblogs.fyi" target="_blank" rel="noopener">usedcarparts.photoblogs.fyi</a>. It is also the thirteenth real site in the homepage skin gallery. Click through, drag the wall around, change its shape, and let the photographs keep theirs.</p>
            </article>

            <article class="post" id="skin-effects">
                <div class="post-meta">
                    <span class="post-date">August 5, 2026</span>
                    <span class="post-tag">Architecture</span>
                </div>
                <h2><a href="#skin-effects">All the Tricks, None of the Loose Wires</a></h2>
                <p>SNAPSMACK skins can do considerably more than swap colours and typefaces. Film scratches, aurora, fireworks, moving flags, masonry walls, infinite feeds, lightboxes, photo reveals, animated backgrounds &mdash; the effects use JavaScript because some jobs genuinely need JavaScript. What changed is where that code is allowed to live.</p>
                <p>A Gallery skin now ships no JavaScript of its own. It declares the effects it needs in its manifest, and SNAPSMACK checks those engines out of one shared, reviewed library in the CMS. Fix an engine once and every skin using it gets the repair. No abandoned copy hiding in an old skin folder. No mystery script fetched from a package registry. No twenty slightly different versions of the same trick.</p>
                <p>The rule is enforced, not suggested. A clean-gate scanner checks every skin for bundled scripts, inline code, event handlers, JavaScript links, remote script tags, and embedded active content. Smack Central runs that same check before it packages, signs, or publishes a skin. If executable browser code is hiding in the skin, the build stops.</p>
                <p>So the spectacle stays. The loose wires do not. Skin authors choose from a growing box of effects; site owners control how far those effects go; and the executable machinery stays in one place where it can be inspected, patched, and watched by SMACKBACK. The full closure record is public in <a href="buzzers.php#a038">SECAUDIT 038</a>.</p>
            </article>

            <!-- POST: POSSE -->
            <article class="post" id="closed-beta">
                <div class="post-meta">
                    <span class="post-date">July 21, 2026</span>
                    <span class="post-tag">Beta</span>
                </div>
                <h2><a href="#closed-beta">First Twenty Through the Door</a></h2>
                <p>Why twenty, and why closed? Because we'd rather break this thing quietly, in front of twenty people who'll tell us the truth, than loudly in front of everyone. A small first crew means we can harden SNAPSMACK against real archives &mdash; real volume, real mess, real edge cases &mdash; before we throw the doors open. You're not a tester filling out a form. You're the reason the software gets good.</p>
                <p>So it's built for people with a real back-catalogue. You'll want <strong>at least 500 images</strong> ready to post &mdash; this isn't a toy for three snaps and a coffee cup, it's the tool for the archive you've been dragging from platform to platform for a decade, watching each one enshittify around your work.</p>
                <p>And if you're one of the people getting out &mdash; pulling a whole collection off Flickr before it's paywalled into a coma, or off Instagram before the algorithm decides your photographs aren't &ldquo;engaging&rdquo; enough to show the people who <em>asked</em> to see them &mdash; then you are exactly who we're building this wave for. Migrating a real archive off a dying platform is the story we most want to tell, and the workflow we most want to get bulletproof. Bring the whole mess. We want it.</p>
                <p>No ads. No feed deciding your fate. No posting your art between commercials for hemorrhoid cream. Just your photographs, on your own site, in the order <em>you</em> choose, seen by the people who came to see <em>you</em>. Own your archive. Own your audience. Roll your own.</p>
            </article>

            <article class="post" id="jive-turkey">
                <div class="post-meta">
                    <span class="post-date">July 19, 2026</span>
                    <span class="post-tag">Skins</span>
                </div>
                <h2><a href="#jive-turkey">Dust Off Your Bell Bottoms</a></h2>
                <p>JIVE TURKEY is live, and it does not whisper. Men, grow the porn stache. Ladies, bust out that macram&eacute; plant hanger. Everyone, dust off the bell bottoms &mdash; the 70s are back, and we&rsquo;ve got some fresh Gen Z catnip right here.</p>
                <p>It&rsquo;s the loud one in the GRAMOFSMACK family: a 3-across square grid riding an animated flat-graphic background that never sits still. Pick your poison &mdash; a spinning kaleidoscope, a scrolling field of flowers, racing-stripe ribbons that slide off one edge and reappear on the next, a sunburst daisy, or a Bauhaus shuffle of hard-edged shapes. A colour border pulses across the tiles in a wave, and SURPRISE rolls a fresh look every single visit, so no two loads of your blog land the same.</p>
                <p>Maximalist on purpose &mdash; but the photographs still win. Every bit of the racket is tuned to frame the work, not bury it: palette, motion speed, border, spacing all dial up or down in the skin settings, so you can run it full acid-trip or pull it back to a warm retro hum. Loud when you want loud, restrained when the pictures ask for it.</p>
                <p>The 70s revival is doing real numbers with a generation that wasn&rsquo;t there the first time, and this is the skin that meets the moment: nostalgia they never lived, rendered in pure CSS and canvas, wrapped around your own photos on your own site. JIVE TURKEY is production-ready and available now through the SNAPSMACK Skin Packager. Free, like everything here. Go make your blog groovy.</p>
            </article>

            <article class="post" id="posse">
                <div class="post-meta">
                    <span class="post-date">July 5, 2026</span>
                    <span class="post-tag">Federation</span>
                </div>
                <h2><a href="#posse">POSSE Is Not for Pussies</a></h2>
                <p>There's an old web principle with an ugly acronym: POSSE — Publish on your Own Site, Syndicate Elsewhere. Around here it reads a little blunter: <strong>Put On Server, Syndicate Elsewhere</strong>. Your photographs live on a server or instance you control. Copies go out to the networks where the people are. The original never leaves home.</p>
                <p>That's the whole design of SNAPSMACK's Fediverse support, and it's the opposite of how the silos want it. Instagram wants your work to live on <em>their</em> server, so that the day you leave, you leave it behind. POSSE flips that. The canonical thing — the full-resolution image, the caption you wrote, the date you took it — sits on your site, at your URL, under your control. What goes out to the Fediverse is a syndicated copy that points back home. Delete the copy, break the network, watch the platform get bought and gutted — your archive doesn't care. It was never theirs to lose.</p>
                <p>And it runs both ways. The likes, the replies, the boosts your syndicated posts pick up out there don't stay stranded on someone else's server. They feed back to the post they belong to, on your site. Syndicate out, gather the conversation back. Your work and its audience end up in the same place: yours.</p>
                <p>We're drawing the line at one network, on purpose: the <strong>Fediverse</strong> — ActivityPub, Pixelfed, Mastodon, and anything else that speaks the protocol. Not because it's the biggest room, but because it's the only one where the ethos is baked into the wiring itself — open, self-hostable, federated, owned by nobody. Every other network is somebody's property wearing a friendly face, and syndicating into a silo to chase reach is just handing your work back to a landlord through a different door. So we don't. No Threads, no Bluesky, no chasing whatever launches next quarter, no reach for reach's sake. One open protocol, chosen on principle, door closed.</p>
                <p>Here's the part the name is honest about. POSSE is not for pussies. It asks the one thing the free silos never do: that you run your own patch of ground. Here's the part that surprises people, though — that doesn't take expensive iron. SNAPSMACK is light; it doesn't hammer a server the way WordPress does, so it runs happily on ordinary, modest hosting. What it asks isn't horsepower, it's ownership — that you take responsibility for your own site instead of renting a room in someone else's tower. The reward is that nobody can deplatform you, rug-pull you, train a model on your catalogue, or quietly turn a decade of your work into engagement bait. The bill is that it's yours to run. If that trade sounds like too much, the silos are right over there, waiting to own you. If it sounds like freedom, you already knew that before you finished reading this.</p>
                <p>Pixelfed support is live now — SMACKONEOUT and GRAMOFSMACK can speak the Fediverse the moment you want them to. Flip the switch and your posts syndicate out to the whole party; leave it off and your blog stays a quiet night in, lights low and door locked, with anyone who wants you coming to your place on your terms. Federating is a switch you flip — never a default we flip for you.</p>
            </article>

            <!-- POST: BOX SEAT -->
            <article class="post" id="box-seat">
                <div class="post-meta">
                    <span class="post-date">July 1, 2026</span>
                    <span class="post-tag">Stats</span>
                </div>
                <h2><a href="#box-seat">A Box Seat on Your Own Numbers</a></h2>
                <p>Here's an uncomfortable truth about a photoblog: most of the people who look never click. They land on your grid, scroll through a dozen frames, take it in, and leave without ever opening a single post. Your view counts never saw them. As far as your stats were concerned, they were never there.</p>
                <p><strong>SCROLL TIME</strong> changes that. On GRAMOFSMACK landing feeds and SMACKONEOUT archives, SNAPSMACK now measures how long a visitor was actually <em>engaged</em> — the clock only runs while they're on the page and doing something, and it stops the moment they tab away or go idle, so a tab left open in the background never inflates the number. It reports home when they leave, and it never sets a cookie. The result is one honest figure: how long people really spend with your work, including everyone who browsed and bounced without clicking a thing.</p>
                <p>You can also see where they're coming from. The <strong>COUNTRIES</strong> panel breaks your traffic down by country — resolved entirely on your own server against a local database, because shipping your visitors' IP addresses off to some geolocation API is exactly the kind of thing we tell you never to do. Your readers' locations are your business, not a third party's.</p>
                <p>And the fleet rollup finally counts straight. A SMACKONEOUT post is one photograph; a GRAMOFSMACK carousel is one post carrying up to ten. Lumping those together was never honest, so the FLEET STATS page now counts <strong>posts and images separately</strong> — nine tiles across, TOTAL POSTS and TOTAL IMAGES sitting alongside views, visitors, bots, and your peak day. A box seat on your own numbers, and none of it phones home.</p>
            </article>

            <!-- POST: FEDS AT DOOR -->
            <article class="post" id="feds-at-door">
                <div class="post-meta">
                    <span class="post-date">June 29, 2026</span>
                    <span class="post-tag">Federation</span>
                </div>
                <h2><a href="#feds-at-door">The Feds Are at Your Door</a></h2>
                <p>Photoblogs are so last decade (or so we're told). Today is social, connected. So we built an Einstein Rosen Bridge to connect your photoblog of yesterday to the wider Fediverse of the present. Get the social aspect of ActivityPub based networks like Pixelfed without handing over your art to some stranger running a sketchy server out of his mom's basement.</p>
                <p>Your images stay under your control and are presented exactly how you like. You get to keep your blog while presenting as your own Pixelfed server instance through a compatibility layer. Fediverse users see what they expect from your Pixelfed user-id URL. You see more traffic. You see integrated comments and likes. You see yourself in control of your art the way it should be.</p>
                <p>Here's the surprise: it barely costs you anything to run. Federation is just HTTP going back and forth — signed messages out, signed messages in — so it doesn't stress the box or demand a beefy server. No heavy daemon, no queue chewing your CPU, no reason it can't live on the same ordinary hosting your photoblog already sits on. The Fediverse makes the old new again, without making your server sweat.</p>
                <p>Live now, and entirely your call — SMACKONEOUT and GRAMOFSMACK can present to the Fediverse straight from your own server the moment you switch it on, and stay dark until you do.</p>
            </article>

            <!-- POST: CLOUD KEYS -->
            <article class="post" id="cloud-keys">
                <div class="post-meta">
                    <span class="post-date">June 29, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#cloud-keys">Your Cloud Keys Stay Yours</a></h2>
                <p>We pulled a feature this week, and we'd rather tell you why than quietly let it rot in the menu. SNAPSMACK used to push your backups straight to Google Drive or OneDrive from your web host. It sounded handy. It was a mistake — one we only made because it seemed like a good idea until we thought about it properly.</p>
                <p>Here's the problem. For the server to upload to your Drive on its own, it had to hold a long-lived key with broad permission over your cloud, and sit on it — on a shared web host — indefinitely. That key is a loaded gun pointed at your account. Shared servers get compromised; it's a question of when, not if. Whoever gets in doesn't just get your blog — they get a key that can read, overwrite, or <em>delete</em> your cloud files, including the very backups you set this up to protect. That's the "convenient integration turns into breach multiplier" pattern that's bitten every big CMS in turn. We're not going to be the next one.</p>
                <p>So we took it out — not disabled, gone. The code's deleted, the menu item's gone, and the next time your site updates it deletes the stored keys itself, so a blog that had Drive linked ends up with nothing on the server to steal. Still want cloud backups? Push them from the desktop tool, where your keys live on your own machine and never touch a server we don't control — or just download or FTP your backup straight off the box. Your photos, your cloud, your keys. None of it parked somewhere it can be turned against you.</p>
            </article>

            <!-- POST: SKIN DROP -->
            <article class="post" id="skin-drop">
                <div class="post-meta">
                    <span class="post-date">June 27, 2026</span>
                    <span class="post-tag">Skins</span>
                </div>
                <h2><a href="#skin-drop">Slickr, Aurora, Parade — Live Today</a></h2>
                <p>SLICKR ships today, and it brings the cover with it. It's the magazine skin — an editorial layout built around a full-width masthead cover, the kind of front page a printed photography quarterly would run. New in this release: you position and zoom that cover by dragging it into place against a live preview, so a panorama or an off-centre subject sits exactly where you want it instead of wherever a fixed crop happened to land. Nothing is re-encoded, the move is fully reversible, and the banner always fills its frame. The archive underneath carries a unified filter panel and browse-by-date, so a deep catalogue stays walkable.</p>
                <p>AURORA and PARADE ship alongside it. AURORA is the quiet one: a slow wash of pastel light behind the grid, animated nav lines, and a border that drifts rather than blinks. PARADE is the LGBT+ identity skin: a full-screen waving flag behind the photographs with coordinated flag-coloured tile borders. Choose Rainbow, Progress Pride, Trans, Bisexual, Non-Binary, Pansexual, Lesbian, Asexual, Aromantic, Genderfluid, Genderqueer, or Two-Spirit. Wave speed, depth, opacity, nav-line opacity, and spacing are adjustable, and reduced-motion visitors receive a still flag.</p>
                <p>Two more are close. INSTANT CAMERA is the instant-film skin — the white-bordered, slightly-imperfect snapshot look, for archives that want that warmth. ORGANIZED MAYHEM is a background engine rather than a full skin: controlled motion behind your content, chaotic on the surface and deliberate underneath. Both are nearing completion and land shortly.</p>
                <p>SLICKR, AURORA, and PARADE are available now through the SNAPSMACK Skin Packager. INSTANT CAMERA and ORGANIZED MAYHEM follow when they're ready — which, going by where they are, won't be long.</p>
            </article>

            <!-- POST: OPEN BOOKS -->
            <article class="post" id="open-books">
                <div class="post-meta">
                    <span class="post-date">June 27, 2026</span>
                    <span class="post-tag">Transparency</span>
                </div>
                <h2><a href="#open-books">Straight Answers, Open Audits</a></h2>
                <p>Two pages went up on this site today, and both exist for the same reason: you shouldn't have to take our word for anything.</p>
                <p><strong>BRASS TACKS</strong> is the FAQ — straight answers to the questions people actually ask before trusting a platform with years of their work. What it costs (nothing), who owns your photographs (you), what happens if the project goes away (you still have everything, because it's on your server), and the blunter ones we'd rather answer head-on than dodge. It's written the way we talk, which is to say not always gently.</p>
                <p><strong>BUZZERS</strong> is the security ledger. Every security audit we've run on SNAPSMACK and its tools, the findings, and the releases that closed them — published once they're closed. Today that list grew: site-wide protection against cross-site request forgery, the one item we'd carried as deferred across the early review series, is now in place everywhere, and the reports that were waiting on it are public. What you won't find there is the blueprint for a live, unpatched hole — those stay private until they're fixed, then they join the list. That's the deal, and now you can read it.</p>
                <p>The codebase has always been open for inspection. These two pages just make the rest of the story — what we fixed, and what we won't pretend we did — open too.</p>
            </article>

            <!-- POST: BREAK THE GLASS -->
            <article class="post" id="break-glass">
                <div class="post-meta">
                    <span class="post-date">June 23, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#break-glass">Break the Glass</a></h2>
                <p>Two-factor authentication keeps the wrong people out of your site. The obvious problem with a lock that good is the day you're the one standing outside it — password forgotten, phone replaced, recovery codes in a notebook you can no longer find. Most systems answer that with a "contact support" link and a shrug. We don't have a support desk, and you own your own server, so we built you a fire axe instead.</p>
                <p>It's called Break the Glass. You generate a small recovery file ahead of time and keep it somewhere safe and offline — an encrypted USB stick, a password manager — well away from the site it belongs to. If you're ever completely locked out, you upload that one file to your site, visit the recovery page, verify the account it names, and burn it. SNAPSMACK revokes the old password, authenticator, recovery codes, trusted devices, reset links, sessions, and the card itself before making you establish everything again. No email round-trip, no third party, no begging a platform to believe you're really you.</p>
                <p>The reason a forged card can't be turned against you is the cryptography under it. The file is signed with a key that only your install trusts, using Ed25519 — the same class of signature your SSH connections and your browser already lean on. Your site checks that signature before it does anything, and a faked or substituted file is rejected on sight: nobody can edit yours, mint one of their own, or swap in a different key. The glass is bulletproof, and only the right axe goes through on the first swing.</p>
                <p>But understand what that axe is: a one-use master key, and it is yours to guard. The real card works — that's the entire point of it — which means whoever holds the genuine file can get into your site, exactly the way your house key works for anyone holding it. Making a replacement kills the previous card; using one kills it before access is restored. So keep it offline and out of sight, treat it like the spare key to everything you own, and never write down or mention which site it unlocks. Naming the site turns a lost file into an instant break-in. Forgeries fail; the real one doesn't — so the real one stays secret.</p>
                <p>It is also, deliberately, the <em>only</em> time SNAPSMACK wants you to put a file on your site by hand. The rest of the time, an unexpected file appearing is exactly what an attack looks like, and the software treats it as one. Break the Glass is the documented exception — the signed envelope that says "this really is the owner, having a very bad day." Make one now, while you still can, then lock it away somewhere only you can reach — and don't breathe a word of which site it opens until the day you need it.</p>
            </article>

            <!-- POST: FLKR FCKR -->
            <article class="post" id="flkr-fckr">
                <div class="post-meta">
                    <span class="post-date">June 22, 2026</span>
                    <span class="post-tag">Tools</span>
                </div>
                <h2><a href="#flkr-fckr">Ten Thousand Photos, Imported Clean</a></h2>
                <p>Flickr isn't dead, exactly, but it has the look of a place being quietly managed toward the exit. If your photographs have been living there, you can ask for them back — and what comes down is the familiar pile of JSON and image files that means everything and nothing until something reads it. FLKR FCKR reads it, and puts the whole thing on a site you own.</p>
                <p>Point the desktop tool at your Flickr export and it parses the lot: images, titles, descriptions, tags, and — the part that matters most for an archive — the original upload dates. It connects to your SNAPSMACK site over HTTPS and posts everything in order, spread across as many days as your server can comfortably handle, so a decade of photographs doesn't all land on the same timestamp and collapse into a single day. Throttle and off-peak controls keep a shared host from falling over while it works.</p>
                <p>This release brings two things across that earlier imports left behind. Your <strong>album covers</strong> now come over and map to the right albums, so the gallery looks the way it did on Flickr instead of defaulting to whatever happened to be newest. And your <strong>Flickr fave counts</strong> ride along as each post's starting like tally — not the individual people who faved you, Flickr never handed those over, but the number, so the work doesn't arrive looking like nobody ever saw it.</p>
                <p>We don't ask you to trust a figure we made up. FLKR FCKR just ran a real ten-thousand-image archive — a decade of one photographer's actual Flickr — onto a live SNAPSMACK site, and it landed clean: every image, the albums rebuilt, the dates intact, in order. That's the bar. Your archive, your server, your dates, your order. To Flickr: thanks for the photographs. We'll take it from here.</p>
            </article>

            <!-- POST: EMAIL -->
            <article class="post" id="email">
                <div class="post-meta">
                    <span class="post-date">June 22, 2026</span>
                    <span class="post-tag">Platform</span>
                </div>
                <h2><a href="#email">Your Site Can Email Again</a></h2>
                <p>Email is the unglamorous plumbing every site needs and no self-hosted setup handles gracefully. Password resets, contact-form messages, the alert that fires when something is wrong — all of it depends on your server actually being able to send mail, and on a cheap shared host that's a coin flip at best. Run a handful of sites and you have a handful of separate mail headaches.</p>
                <p>SNAPSMACK now sends its mail through a single, reliable path. Drop in one key from a transactional email provider and every message — resets, recovery links, contact replies, breach alerts — goes out over plain HTTPS, the same way the rest of the software talks to the world. No SMTP ports to wrestle open, no exposing your home connection to your ISP, and no dependency on some central hub being awake. If no provider key is set, it quietly falls back to the old method, so nothing breaks on the way in.</p>
                <p>The part that matters if you run more than one site: you configure it once, on your hub, and push it to every site you manage in a single action. One key, one setting, the whole fleet emailing properly. The breach alert in particular now leaves each site directly, so even a site having a genuinely bad day can still shout for help. It isn't exciting. It's just supposed to work now, and it does.</p>
            </article>

            <!-- POST: EJECTOR SEAT -->
            <article class="post" id="ejector-seat">
                <div class="post-meta">
                    <span class="post-date">June 15, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#ejector-seat">Locked Down and Sealed Up</a></h2>
                <p>This release is about keeping your site yours — even on a bad day. Six security and platform features land together, and most of them you will never have to think about until the one moment they matter.</p>
                <p><strong>Two-factor authentication is now mandatory.</strong> Every install gets a 30-day grace period, then admins who haven't switched it on get walked to the setup screen and can't go further until they do. We point you at open-source authenticator apps first — Aegis, Ente, 2FAS — because that is the company we keep. Lost your phone and your recovery codes? There is a documented emergency override file so you are never permanently locked out of your own site. A password alone stopped being enough a long time ago.</p>
                <p><strong>If a file gets tampered with, the site seals itself.</strong> SNAPSMACK already watches its own files for tampering. Now, when it catches something, the public side drops behind a plain "temporarily unavailable" page so a compromised install can't be used to throw malicious code at the people who read your work — and it never announces the breach to the public. On the admin side you are held to four things: the breach screen, the updater to replace the bad files, the support forum to get help, and your backups so you can grab a copy before you fix anything. Everything else waits. The point is to make you deal with it, not click past it. And because a breached box is exactly what an attacker would use to spam a forum, posting to the community forum during a lockdown requires you to re-confirm who you are first.</p>
                <p><strong>Turning the watchdog off now takes more than a click.</strong> Disabling file-integrity monitoring asks for your password and your 2FA code first. Turning it on stays a single click — friction belongs on the dangerous direction, not the safe one.</p>
                <p><strong>And two quality-of-life additions.</strong> Basic SEO settings are here — a real meta description, a per-page title template, an XML sitemap at <code>/sitemap.xml</code>, and honest control over your social-share image: it uses a photo you actually chose, never a logo or a random recent shot. There is also an opt-in page cache for sites that get real traffic — anonymous visitors only, never logged-in admins, with a dev-mode switch that pauses it for anywhere from five minutes to a week while you work, then turns itself back on.</p>
                <p>None of this costs anything. None of it phones home. It is just the locks being good locks.</p>
            </article>

            <!-- POST: THE GRID -->
            <article class="post" id="the-grid">
                <div class="post-meta">
                    <span class="post-date">June 14, 2026</span>
                    <span class="post-tag">Skins</span>
                </div>
                <h2><a href="#the-grid">More Skin in the Game</a></h2>
                <p>The Grid ships today as a production skin. It is the square-grid, three-across, tap-a-tile-to-open experience — Instagram on the desktop, from back when Instagram was a place you looked at photographs rather than a video platform that occasionally remembers it has a feed. If that is the layout your work belongs in, The Grid is now a download and a click away.</p>
                <p>Every tile resolves to a square and crops to fill it, so the grid stays even no matter what aspect ratios you feed it. Click a tile and the post opens in a modal over the grid — not a navigation to a separate page — showing the image at its natural proportions inside a square frame, with the border drawn in CSS rather than baked into the file. Deep links open the modal too: send someone a direct post URL and they land on the grid with that post already open. Close it and they are back in the grid where they started, no reload.</p>
                <p>Carousels work the way carousels should. A multi-image post opens as a swipeable set inside the modal — dots, arrows, swipe — with one like and one comment thread for the whole post rather than a separate set of reactions per frame. The grid marks anything with more than one image with a small stacked-squares badge, so you know what you are about to open before you open it.</p>
                <p>This is the part that matters if you ever composed for the grid. The Grid preserves the triptych — a panoramic image cut into three squares that sit side by side across a row, reading as one wide photograph and as three tiles at the same time — and it preserves the larger carousel post with a shared cover, a set held together under a single frame. The square chunks line up the way you arranged them, the cover stays the cover, and the composition holds across the row. This is what a curated feed looked like when the grid was the point: before Instagram handed the scroll to 3:4 vertical video and quietly stopped rewarding anyone who treated their profile as a composed surface. If you built a feed back then, with intent, it renders here the way you meant it — and the same triptychs and shared-cover carousels carry through to Photogram on the phone.</p>
                <p>The Grid is more than the grid. A background treatment system sits behind the content — a full-bleed image (1920×1080 or larger) or a solid colour, with a single bidirectional overlay slider that runs from dark through none to light, so you can settle the contrast against your own photographs without touching code. The profile header is centred and identical on every page of the site, the avatar opens in a lightbox, and the network blogroll is restyled to match. All of it lives in the skin settings.</p>
                <p>Photogram is the other half of the same idea — the phone-native skin SNAPSMACK serves automatically to mobile visitors — and it is now updated to match. Bringing a carousel-heavy archive in had exposed that Photogram wasn't rendering this content properly on the phone. That's fixed. Multi-image posts now open as swipeable carousels with dot indicators, likes and comments keyed to the post rather than the individual image, and carousel badges in the grid. The Grid on the desktop and Photogram on the phone now speak the same square-grid language — the same content, each rendered the right way for the screen it lands on.</p>
                <p>This is where your Instagram archive was always headed. Move it out with UNZUCKER, and your carousels import as carousels — and now they look like carousels, on the desktop with The Grid and on the phone with Photogram. The Grid is available through the SNAPSMACK Skin Packager and is the default skin for GramOfSmack installs. It is live now at <a href="https://unzucked.ca" target="_blank">unzucked.ca</a>.</p>
            </article>

            <!-- POST: UNZUCKER -->
            <article class="post" id="unzucker">
                <div class="post-meta">
                    <span class="post-date">June 8, 2026</span>
                    <span class="post-tag">Tools</span>
                </div>
                <h2><a href="#unzucker">Your Instagram Archive, Moved Out</a></h2>
                <p>Instagram will give you your data if you ask for it. A folder arrives: JSON files, image files, a structure that makes sense to a machine and not immediately to a person. What it does not give you is a way to put that data somewhere you control. That is what UNZUCKER does.</p>
                <p>UNZUCKER is a Windows desktop application. Point it at your Instagram export folder and it parses the archive: every post, every carousel, every caption, every hashtag extracted and stripped from the body text, timestamps preserved. The result is a three-column square-thumbnail grid — the same layout Instagram uses — showing your posts in chronological order. Click any post to see the full caption and, for carousels, all images in the set. The grid shows a small stacked-squares badge on anything with more than one image so you know what you're looking at before you click.</p>
                <p>Connect UNZUCKER to a SNAPSMACK site with an API key and hit Transfer &amp; Post. Each post is uploaded image by image over HTTPS — no FTP, no separate file transfer tool — and created in SNAPSMACK with its original caption, hashtags converted to tags, and the original posting date preserved. Carousels import as carousel posts. Singles import as singles. The whole export can process in one session, with a progress bar and per-post status so you can see what landed and what didn't.</p>
                <p>One caveat, stated plainly: importing a carousel-heavy archive exposed that the Photogram mobile skin — the phone-native interface SNAPSMACK serves automatically to mobile visitors — does not yet handle this content properly. The import broke it. Multi-image posts and the profile grid don't render the way they should on the phone. Photogram was always the right skin for an Instagram archive, and getting it to handle carousels fully — swipe, dot indicators, post-level likes and comments, the carousel badge in the grid — is the next thing on the list. We would rather tell you that than pretend it already works.</p>
                <p>SNAPSMACK is where we eat our own dog food, so that's where UNZUCKER shipped first. If SNAPSMACK isn't your destination, Pixelfed support is coming — the import side is the same either way, and we'll add Pixelfed as a target when it's confirmed stable. Your archive. Your server. Your call where it lands.</p>
            </article>

            <!-- POST: CHAPLIN -->
            <article class="post" id="chaplin">
                <div class="post-meta">
                    <span class="post-date">May 30, 2026</span>
                    <span class="post-tag">Skins</span>
                </div>
                <h2><a href="#chaplin">Chaplin Is Live</a></h2>
                <p>The sixth production skin ships today. Chaplin is a silent-film-era theme built specifically for black and white photography — which is what it looks like when a creative constraint is treated as a design brief instead of a limitation.</p>
                <p>The frame system is the thing. Every image in Chaplin sits inside a multi-rule Art Deco border built from CSS outline and box-shadow layers — a thin outer line, a measured gap, a heavier inner rule — with SVG ornaments at the corners and midpoints. The number of rules, their weights, the gap between them, the ornament style, all of it is adjustable in the skin settings without touching a line of code. The border isn't decorative trim. It's the point.</p>
                <p>The film engine runs on canvas. On page load, Chaplin applies a grain texture, a periodic flicker, and intermittent vertical scratch effects to the photograph — not as CSS filters, but as a JavaScript canvas layer composited over the image. The intensity of each effect is independently tunable. Turn them all the way down and you have a clean dark-room presentation. Turn them up and the image looks like it arrived on a print that has been handled a few times. The grain is subtle by design. The scratches are not.</p>
                <p>Typography is Cinzel and Cormorant — both pulled from Google Fonts, both chosen to feel like a title card from something made before sound was the default. The archive uses a justified Flickr-style grid that lets aspect ratios breathe rather than forcing every photograph into the same crop. The INFO and SIGNALS overlays are full-screen intertitles, not drawers. They disappear the same way they appeared: cleanly, all at once.</p>
                <p>Chaplin is live now at <a href="https://acolourlesslife.ca" target="_blank">acolourlesslife.ca</a>. It will be available through the SNAPSMACK Skin Packager once the content is settled.</p>
            </article>

            <!-- POST: UPDATE TRACKS -->
            <article class="post" id="update-tracks">
                <div class="post-meta">
                    <span class="post-date">May 26, 2026</span>
                    <span class="post-tag">Admin</span>
                </div>
                <h2><a href="#update-tracks">Two Tracks: BORING and BITCHIN'</a></h2>
                <p>There has always been one update track in SNAPSMACK. A release ships when it's tested and signed. You update to it when you're ready. That works fine if your definition of "ready" is "it's been through a full release cycle and confirmed stable on production sites." But if you want new features as they land — not after a full release cycle, not weeks later, now — that one track was a ceiling.</p>
                <p>0.7.184 introduces update tracks. Every SNAPSMACK site now has a track setting in Settings → Update Track: <strong>BORING</strong> or <strong>BITCHIN'</strong>. BORING means stable releases only. The same tested, signed packages that have always been the default. Nothing changes for you if you don't touch this setting. BITCHIN' means development builds: features as they ship, version numbers with a D suffix (0.7.184D, 0.7.185D, and so on). Development builds are real code — they just haven't had the full release cycle run on them. Not for sites with real visitors who will be annoyed when something breaks. Explicitly not for that.</p>
                <p>On multisite fleet dashboards, each spoke's row now shows a <strong>BORING</strong> or <strong>BITCHIN'</strong> badge alongside the version number. If you've got a mix — test spoke on dev, production spokes on stable — you can see that at a glance without drilling into each site individually. The hub has its own track setting independent of its spokes, so running the hub on dev while keeping spokes on stable is a supported configuration.</p>
                <p>The intended use is straightforward: keep production on BORING and stop thinking about it. If you're running a development install, or you want to test a new feature before it hits stable, or you are constitutionally incapable of not having the very latest thing — BITCHIN' is for you. Switch back any time. No data migrations, no drama.</p>
                <p>Alpha 0.7.184. Available through the in-admin updater.</p>
            </article>

            <!-- POST: SKIN JS SCANNER -->
            <article class="post" id="skin-js-scanner">
                <div class="post-meta">
                    <span class="post-date">May 26, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#skin-js-scanner">SMACKBACK Now Watches Your Skins</a></h2>
                <p>SMACKBACK has been watching SNAPSMACK's core PHP and JavaScript files since it shipped — hashing them at install time, re-verifying on schedule, screaming in high-contrast red if anything changes. That coverage was always deliberately limited to core files. Skins were excluded. The logic was sound: skins are distributed through Smack Central, reviewed before they ship, and covered by the signed release process. A skin from the gallery is as trusted as the core. What SMACKBACK wasn't watching was what happens to a skin after it lands on your server.</p>
                <p>A skin that gets modified on-server — by an attacker who found a foothold, or by a plugin from somewhere else that decided your skin files were a convenient place to leave something — can run arbitrary JavaScript in every visitor's browser. The core file check wouldn't catch it, because skin files aren't in the core manifest. That gap closes in 0.7.184.</p>
                <p>The new Skin JS Security Scanner in SMACKBACK audits every non-base skin for patterns that should not be there: <code>eval()</code> calls, <code>atob()</code> (the base64 decoder that shows up reliably in obfuscated injection payloads), <code>document.write()</code>, external script tags loading resources from outside your domain, and inline <code>&lt;script&gt;</code> blocks embedded in template PHP files. The scan runs on demand from the SMACKBACK admin page. Findings are presented per skin in collapsible panels — if a result is something you deliberately put there, you can see exactly what triggered it and decide accordingly.</p>
                <p>There's a site-level toggle: <strong>Allow Custom Skin JS</strong>. Off by default — the scanner treats any of the patterns above as a violation regardless of whether they look benign, so nothing ends up in a skin that the original signed package didn't put there. Turn it on only if you deliberately maintain your own JavaScript in a skin and would rather those patterns be reported as warnings than as violations.</p>
                <p>The base skins — 50 Shades of Noah Grey and New Horizon — are excluded. They're covered by the core integrity manifest. Everything else gets scanned.</p>
                <p><strong>Correction, September 29, 2026:</strong> that exception-and-toggle design has been retired. Every skin now passes the same strict gate, no skin may ship PHP behaviour or JavaScript, and there is no “Allow Custom Skin JS” bypass. Owner custom code is a separate, off-by-default CMS control with an explicit browser-security warning; it is not a skin capability.</p>
                <p>Alpha 0.7.184. Available through the in-admin updater.</p>
            </article>

            <!-- POST: ARCHIVE AS LANDING PAGE -->
            <article class="post" id="archive-landing">
                <div class="post-meta">
                    <span class="post-date">May 26, 2026</span>
                    <span class="post-tag">Admin</span>
                </div>
                <h2><a href="#archive-landing">The Archive as the Front Door</a></h2>
                <p>The homepage options in SNAPSMACK have always been: a static welcome page, or your most recent post. Both are reasonable choices. Neither is right if your photoblog is the kind of site where visitors are supposed to land in the middle of your back catalogue — where the archive grid is the experience, not a destination you navigate to from somewhere else. A texture blog, a daily photo archive, a years-deep body of work that rewards browsing. For those sites, the front door has always been slightly wrong.</p>
                <p>0.7.184 adds a third option. Under Settings → Homepage, you can now set your homepage to <strong>Archive</strong>. Visitors land directly on the archive — the same grid, the same calendar engine, the same filters, pagination, and layout — as your front page. No extra click. No static page asking them what they'd like to do. The archive.</p>
                <p>Two layout choices: <strong>Grid</strong> (the justified thumbnail grid, same as the standard archive page) and <strong>List</strong>. Two thumbnail styles: <strong>Square</strong> (cropped to a consistent ratio) and <strong>Natural</strong> (full image proportions, letterboxed). These are site-level settings rather than skin settings, so they survive a skin swap without needing to be reconfigured.</p>
                <p>Static pages still work exactly as they did. This is an additional option for sites where the archive is the point. If your front door should be the grid — it can be now.</p>
                <p>Alpha 0.7.184. Available through the in-admin updater.</p>
            </article>

            <!-- POST: MAINTENANCE MODE -->
            <article class="post" id="maintenance-mode">
                <div class="post-meta">
                    <span class="post-date">May 22, 2026</span>
                    <span class="post-tag">Admin</span>
                </div>
                <h2><a href="#maintenance-mode">Your Site, Under Construction</a></h2>
                <p>Not every site goes live the moment the domain resolves. Sometimes you're building something, and you'd rather nobody see it until it's ready. Sometimes you're running maintenance — pushing an update, reworking a skin, doing something you don't want a visitor to walk into mid-process. Until now SNAPSMACK had no answer for that. You could take the whole server offline, or hope nobody visited, or hand-craft an <code>.htaccess</code> redirect and remember to undo it. None of those are good answers.</p>
                <p>0.7.168 adds maintenance mode. You turn it on from <strong>Settings</strong>. Visitors get a clean, self-contained holding page — your site name, a title and a short message you write yourself, a slow-rocking wrench icon, nothing else. No external dependencies. No skin assets. The page returns a proper <code>503 Service Unavailable</code> with a <code>Retry-After</code> header so search engines know to come back later, and a <code>noindex,nofollow</code> meta tag as a belt-and-suspenders for crawlers that ignore the status code. Your archive doesn't get deindexed during a maintenance window.</p>
                <p>If you're logged in, you see the normal site. This matters. It means you can check your work in a real browser, at full resolution, with real content, while the public sees the holding page. No preview toggle. No separate staging domain. You're looking at the same thing your visitors will see once you turn it back on.</p>
                <p>Turning it off is the same as turning it on: the toggle in Settings, a save, and the site is live again immediately.</p>
                <p>Alpha 0.7.168. Available through the in-admin updater.</p>
            </article>

            <!-- POST: BULK UPDATE FIXED -->
            <article class="post" id="bulk-update-fixed">
                <div class="post-meta">
                    <span class="post-date">May 13, 2026</span>
                    <span class="post-tag">Multisite</span>
                </div>
                <h2><a href="#bulk-update-fixed">UPDATE ALL BEHIND Actually Works Now</a></h2>
                <p>The UPDATE ALL BEHIND button has been on the fleet dashboard for a while. The description of what it does — instructs each out-of-date spoke to pull the latest release, verify the signature and checksum, apply migrations, and report back, all without you touching FTP or SSH — is accurate and has been accurate since it was written. What was also true, and less prominently advertised, is that it has not actually worked since 0.7.105.</p>
                <p>The endpoint the hub calls on each spoke to trigger a remote update is <code>multisite/updates/trigger</code>. It was introduced in 0.7.102 alongside the hub update push feature. In 0.7.105 — a masonry borders release, completely unrelated — the handler for that endpoint was silently dropped from the spoke-side API file. The hub kept calling it. The spokes kept returning 404. The update button sat there looking confident and doing nothing.</p>
                <p>0.7.115 restores the handler. The endpoint is back. The button now does what it says. If you have been on a multisite setup and have been manually FTP-ing updates to each spoke because the button never seemed to work, this is why, and it is fixed. UPDATE ALL BEHIND will now pull the latest release to every behind spoke in sequence, run migrations, and show you a tick or a cross for each one. One button. The whole fleet.</p>
                <p>Alpha 0.7.115. Available through the in-admin updater on any site running 0.7.x, or by updating the hub and using UPDATE ALL BEHIND to push it to the spokes — which, as of this version, will actually work.</p>
            </article>

            <!-- POST: FLEET INTELLIGENCE -->
            <article class="post" id="fleet-intelligence">
                <div class="post-meta">
                    <span class="post-date">May 12, 2026</span>
                    <span class="post-tag">Multisite</span>
                </div>
                <h2><a href="#fleet-intelligence">The Fleet Knows Its Numbers Now</a></h2>
                <p>Running a network of photo blogs is one thing. Knowing how it is actually performing — which images are pulling traffic, which sites are getting hammered by bots, which day last month was your best across the whole fleet — is another thing entirely. Until now Fleet Stats gave you aggregate views and unique visitors, a sparkline, and a referrer list. Useful, but thin. That changes in 0.7.105.</p>
                <p>The Fleet Stats rollup page now pulls enriched data from each spoke on every load. The summary tiles have expanded: alongside total views and unique visitors you now see <strong>bot views with a percentage</strong> (so you know how much of your traffic is actually people), <strong>average views per day</strong> (excluding zero-traffic days so an outage doesn't tank the average), and a <strong>peak day</strong> tile showing the single best day in the selected window and how many views it generated across the entire fleet. The old three tiles have become six.</p>
                <p>The new <strong>Most Viewed — Fleet Wide</strong> panel is the part that required the most work. Each spoke now queries its raw per-hit stats table and returns its top ten most-viewed images for the period, with titles, thumbnail URLs, and view counts. The hub collects these from every spoke, merges them with its own top images queried locally, sorts the combined pool by views, and renders a grid of image cards — each one linked directly to its live page on the spoke it came from. You can see at a glance which images in your network are resonating, regardless of which site posted them. The grid shows the top twelve across the fleet.</p>
                <p>The <strong>Network Breakdown</strong> table has two new columns. <strong>Bots</strong> shows each site's bot traffic as a percentage of its total traffic — if one spoke is sitting at 40% bot views while the others are in single digits, something on that server is attracting attention it shouldn't be. <strong>Top Image</strong> shows a small thumbnail and title of the most-viewed image on that site for the period, linking directly to it. No more clicking into each spoke individually to see what is working.</p>
                <p>Time windows now run from 7 days to all-time. The 6-month and 1-year options were added in the previous release; the all-time option removes the date filter entirely and returns every stat row in the database. On sites that have been running for a while this gives a full career view of what has been most popular — useful to look at occasionally, not something you need every day.</p>
                <p>Alpha 0.7.105. Available through the in-admin updater on any site running 0.7.x.</p>
            </article>

            <!-- POST: FLEET UPDATE -->
            <article class="post" id="fleet-update">
                <div class="post-meta">
                    <span class="post-date">May 10, 2026</span>
                    <span class="post-tag">Multisite</span>
                </div>
                <h2><a href="#fleet-update">The Fleet Updates Itself Now</a></h2>
                <p>The part of running a multisite network that nobody talks about is update day. You know a new version shipped. You have four sites. Each one needs to be logged into, backed up, updated through the admin, and verified. In sequence. Because running them all simultaneously and having two fail at once is how you spend a Saturday afternoon you didn't plan to spend that way. Update day is fine when everything goes smoothly and genuinely terrible when it doesn't.</p>
                <p>The hub now handles this. The fleet dashboard has always shown which spokes are behind on version. Now it does something about it. An UPDATE button sits next to each out-of-date spoke. Click it and the hub instructs that spoke to pull the latest release package, verify the Ed25519 cryptographic signature and SHA-256 checksum before extracting a single file, apply any pending database migrations in order, acquire and release the maintenance lock cleanly, and report back. The spoke does the work. The hub watches. The row shows live status — a spinner while it runs, a green tick and updated version number when it finishes, a red cross with the error text if it doesn't. UPDATE ALL BEHIND does the whole fleet in sequence with one click. No SSH. No FTP. No logging into each site individually.</p>
                <p>The same release ships a fix for blogroll sync that anyone running a multisite hub should apply promptly. The hub's My Blogs push — which maintains a network-wide blogroll section on every site in the fleet — now includes the hub itself alongside the spokes. Previously the hub omitted its own entry, which meant the hub's own blog was the one site in the network that visitors couldn't find from the blogroll. That is fixed. The hub pushes its own name, URL, and tagline alongside every active spoke. Run Blogroll Sync from the hub dashboard once after updating and it propagates to the whole network.</p>
                <p>One note on timing: the My Blogs section uses each spoke's site tagline as the description. The tagline is returned by the heartbeat that runs when the hub checks in with each spoke. If you have just updated and run the blogroll sync immediately, the taglines may be blank until the first heartbeat sweep completes. Let the hub run its scheduled heartbeat after updating — or trigger it manually from the multisite dashboard — before pushing the blogroll sync. After that, descriptions populate correctly and stay current automatically.</p>
                <p>Alpha 0.7.102. Available now through the in-admin updater on any site running 0.7.x.</p>
            </article>

            <!-- POST 1 -->
            <!-- POST: LOCKDOWN -->
            <article class="post" id="lockdown">
                <div class="post-meta">
                    <span class="post-date">April 29, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#lockdown">Bots Can't Find the Door If You Move It</a></h2>

                <p>The standard WordPress login URL is <code>/wp-login.php</code>. Every bot on the internet knows this. They scan every server they find, try the URL, and start spraying credentials. The attacks are not sophisticated. They do not need to be. They just need enough targets and enough time.</p>

                <p>SNAPSMACK's login does not live at a predictable path. You set the URL slug yourself — anything you want, under Configuration → Security. The default is <code>/snap-in</code>, but it could be anything. The actual <code>snap-in.php</code> file returns a 403 if accessed directly. The only way in is through the slug. Bots scanning <code>wp-login.php</code>, <code>admin</code>, <code>login</code>, and several hundred other common paths get nothing. No error page that confirms the software. No redirect. Nothing to work with.</p>

                <p>The second gate is the Probe Guard. A list of known scanner paths — <code>wp-login.php</code>, <code>xmlrpc.php</code>, <code>.env</code>, shell upload filenames, phpmyadmin variants, Git directory probes, SQL dump filenames, and others — is wired into the server routing layer. Any request for one of those paths is intercepted before it reaches any application code, the source IP is automatically banned for thirty days, and a 403 is returned with no body. There is no error message. There is no application fingerprint. The scanner learns nothing except that the request stopped.</p>

                <p>The third gate is User-Agent filtering. Every real browser identifies itself. Curl does not claim to be Chrome. Python-requests does not claim to be Safari. Any request that arrives at the login endpoint with a blank, scripted, or obviously automated User-Agent is dropped with a 403 before any authentication logic runs. They do not learn whether the credentials were wrong. They do not learn whether the page exists. The request just stops.</p>

                <p>The fourth gate is automatic IP banning on failed logins. Failed login attempts are counted per IP in a ten-minute window. Five failures means a seven-day ban. The IP is blocked at the start of every subsequent request — before the page renders, before credentials are checked. The counter resets when the ban is issued. The ban is noted in the database with a reason and an expiry time. You can review the list and lift individual bans early from the IP Shield tab in Troll Control if the system catches a real user who fat-fingered their password too many times.</p>

                <p>If you forget your own login slug, there is a recovery token. Put a long random string in Configuration → Security as the Recovery Token. If you need to find the login page again, visit <code>snap-in.php?key=TOKEN</code> and you will be redirected to the correct URL. The recovery path is disabled by default and is only active when you have set a token.</p>

                <p>None of this stops a determined, targeted attack from a human being who knows what they are looking at. What it stops is the automated, undifferentiated internet noise that hits every server constantly and compromises the ones that were not paying attention.</p>
            </article>

            <!-- POST: SMACKATTACK -->
            <article class="post" id="smackattack">
                <div class="post-meta">
                    <span class="post-date">April 22, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#smackattack">SMACKATTACK: The Reputation Network</a></h2>

                <p>A single SNAPSMACK install can ban someone. SMACKATTACK is what happens when all opted-in SNAPSMACK installs share that information — anonymously, automatically, and without any of the raw identifying data leaving your server.</p>

                <p>When a comment is banned on a participating site, a SHA-256 hash of the relevant fingerprint — browser signature, IP, or email — is reported to the SMACKATTACK hub. The hub maintains a running score for each fingerprint across all reporting sites, weighted by how reliable each site's reports have historically been and adjusted for time decay so that old reports matter less than recent ones. A fingerprint that a dozen sites have independently flagged in the last week scores very differently from one that a single site flagged eight months ago.</p>

                <p>The output is a colour-coded threat level. Green is fine. Yellow is a watch. Orange means the network has seen this before and you should look at it. Red means auto-ban is reasonable. Black means the network has extensive, recent, multi-site evidence and the default action is silence with no explanation to the commenter.</p>

                <p>SMACKATTACK also runs coordination detection. When multiple fingerprints score above threshold and their reports cluster temporally — the same wave of activity across multiple sites — the system flags it as a coordination event. This surfaces in the SMACKATTACK admin tab as a cluster, and you can inspect it, escalate individual fingerprints to the hub's shared registry, or dismiss it.</p>

                <p>The fourth layer — and the one that required building a separate analysis system — is GOBSMACKED. It does not use fingerprints or IPs at all. It builds a stylometric profile from comment text: a 25-dimension vector measuring sentence length, vocabulary range, punctuation patterns, the specific idioms someone reaches for. When a new comment arrives, its vector is compared against all prior submissions. A cosine similarity above 55% means this new account writes like an existing banned account, regardless of what IP they are coming from or what browser they are using.</p>

                <p>A VPN changes your IP. GOBSMACKED does not care. A new email address changes your identity. GOBSMACKED does not care. People write the way they write. This is not something most of them think to change, and changing it consistently under pressure is harder than it sounds.</p>

                <p>SMACKATTACK is opt-in. Join from Configuration → SMACKATTACK. You can opt out at any time, at which point your site is removed from the network and your contribution to the shared registry is marked for expiry. The hub stores hashes, not content. Your commenters' text never leaves your installation.</p>
            </article>

            <article class="post" id="spam">
                <div class="post-meta">
                    <span class="post-date">April 20, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#spam">The Spam Is Handled. Took Three Layers.</a></h2>

                <p>Somewhere along the way, during a settings page rebuild, the Akismet API key field quietly disappeared from the admin. Nobody noticed until the comment queue started filling up with the kind of enthusiastic pharmaceutical advertising that suggests the internet has given up on subtlety entirely. It's back now, and it has company.</p>

                <p>SNAPSMACK's anti-spam stack now runs three layers deep. First, Akismet — the battle-hardened cloud filter that has been reading spam for longer than most current web developers have been working. It has processed north of 800 billion spam comments at this point and is, to put it politely, very good at its job. The API key goes in under Admin → Settings → Global Comments, there is a test button so you know immediately whether it's working, and then you mostly forget it exists. That's the goal.</p>

                <p>Second layer: SNAPSMACK Shield. When a SNAPSMACK multisite installation bans a fingerprint — a browser signature, an IP hash, an email hash — that ban propagates automatically to every site in the network. Not the raw data. SHA-256 hashes only. No IP addresses leave your server. The hub maintains a central registry of consolidated hashes, distributes them to each spoke, and spokes block matching fingerprints silently before a comment is ever posted. It costs nothing extra and requires no configuration once multisite is running.</p>

                <p>Third layer, and the one that required the most engineering: SMACKATTACK. A distributed reputation network across all opted-in SNAPSMACK installations. Every site that opts in contributes anonymised fingerprint reports; the network scores each fingerprint by weighted site reputation, applies time decay so old reports fade, detects coordination clusters where the same bad actor is operating across multiple accounts, and issues a colour-coded threat level. Green is fine. Black means the network has seen this fingerprint at enough sites with enough frequency that auto-banning is entirely reasonable.</p>

                <p>One anti-spam layer is not enough. Anyone who has run a public comment section for more than fifteen minutes already knows this. Three layers might be more than strictly necessary. It probably isn't.</p>
            </article>

            <!-- POST 2 -->
            <article class="post" id="fleet">
                <div class="post-meta">
                    <span class="post-date">April 17, 2026</span>
                    <span class="post-tag">Multisite</span>
                </div>
                <h2><a href="#fleet">Running a Fleet Without Losing Your Mind</a></h2>

                <p>Managing three separate SNAPSMACK installations from three separate browser tabs, three separate logins, and three separate bookmark folders is the kind of administrative friction that makes you question every decision that led to running more than one site. The hub/spoke multisite architecture exists because that situation is deeply, unnecessarily stupid.</p>

                <p>The hub is a SNAPSMACK install that knows about all the others. Spokes register with a one-time token, exchange Bearer keys, and from that point forward the hub can see the entire fleet from a single dashboard: version, post count, pending comments, last backup, disk usage, whether anyone is online. When a spoke goes quiet the hub marks it offline and stops bothering it until it comes back.</p>

                <p>The useful parts go further than a status board. The hub can push posts from one site to any spoke — image, EXIF, title, all of it — which is how cross-posting a texture from foundtextures.ca to a secondary site takes thirty seconds instead of a morning. The blogroll sync pushes the hub's link list to all spokes in one button press. The fleet stats page rolls up traffic across all sites into a single view: combined daily sparkline, per-spoke share bars, top referrers across the whole network.</p>

                <p>The thing that gets used most often is the SSO drill-through. There is a REMOTE LOGIN button next to each spoke on the hub dashboard. Click it. The hub generates a one-time token, bounces the browser to the spoke with that token in the URL, and the spoke validates it, burns it, creates a session, and drops the admin into the spoke dashboard — already logged in. No username. No password. Five seconds. It sounds like a small thing. It is not a small thing.</p>

                <p>When a new version of SNAPSMACK ships, the hub knows which spokes are behind. The fleet dashboard shows each spoke's current version against the latest release, marks anything out of date, and puts an UPDATE button next to it. Clicking it tells the hub to instruct that spoke to download, verify, and apply the release package — cryptographic checksum and Ed25519 signature checked before a single file is extracted, migrations run automatically, maintenance lock acquired and released cleanly. The update happens on the spoke. The hub watches. Each row shows live progress: spinning while it runs, a version number change and a green tick when it's done, a red cross with the error if it fails. UPDATE ALL BEHIND does the whole fleet in sequence with a single click. No SSH. No FTP. No logging into each site individually. The hub does it.</p>

                <p>My Blogs takes the fleet in the other direction — outward instead of inward. Every site in your network gets a blogroll section called My Blogs, automatically maintained by the hub, listing every site in the fleet. The hub pushes its own entry plus every active spoke's name, URL, and tagline to each spoke's blogroll on demand. A visitor to any site in your network can see the whole family from there. One sync button on the hub. Done across all spokes simultaneously.</p>
            </article>

            <!-- POST 3 -->
            <article class="post" id="trolls">
                <div class="post-meta">
                    <span class="post-date">April 16, 2026</span>
                    <span class="post-tag">Security</span>
                </div>
                <h2><a href="#trolls">Every Troll Leaves a Trail</a></h2>

                <p>The obvious troll countermeasure is the IP ban. The IP ban works until the troll discovers VPNs, which takes approximately four minutes. Then you're banning a new IP every other day and achieving nothing except an ever-growing ban list and a gradually deteriorating mood.</p>

                <p>Browser fingerprinting goes further. A modern browser leaks a lot of information: screen resolution, installed fonts, canvas rendering characteristics, timezone, language preferences, hardware concurrency, GPU model. None of these are individually identifying. Combined, they produce a signature that is specific enough to distinguish one visitor from another across sessions even when the IP address changes. When someone is banned on SNAPSMACK, the ban includes their fingerprint hash. A VPN changes the IP. It does not change the browser.</p>

                <p>But fingerprints can be spoofed with enough effort. Which is why there is a third detection layer that does not depend on anything technical at all: semantic analysis. The system stores the text of every comment posted through a SNAPSMACK install and builds a TF-IDF vector from it — a mathematical representation of how someone writes. Their vocabulary, their idioms, the phrases they reach for, how they structure a sentence. When a new comment arrives, its vector is compared against all prior submissions. A cosine similarity above 55% means this new account writes like an existing banned account. The comment gets flagged before a human looks at it.</p>

                <p>A VPN does not change how you write. Neither does a new email address. People have characteristic patterns of expression that persist whether or not they think they're being clever. The system exploits this quietly and without announcement. There is also a keyword and phrase ban list, with exact match, substring match, and regex match, and two severity levels: flag for review or reject silently. Silent rejection tells the troll their comment posted successfully. It did not. This is considered appropriate.</p>
            </article>

            <!-- POST 4 -->
            <article class="post" id="backup">
                <div class="post-meta">
                    <span class="post-date">April 15, 2026</span>
                    <span class="post-tag">Tools</span>
                </div>
                <h2><a href="#backup">Your Photos Live Here. Permanently.</a></h2>

                <p>There is a mental model that treats a photo blog as a website. It is not. It is an archive. An archive that represents years of work, thousands of images, and decisions about what is worth keeping. The difference matters most when the server hosting provider sends an email with the subject line "Important: Your Account" and you realise you have no idea when you last backed anything up.</p>

                <p>Smack Up Your Backup — SUYB — is a Windows desktop application that solves this without requiring any familiarity with rsync, cron, or the FTP client you installed in 2019 and have not opened since. Connect it to a SNAPSMACK site, configure a Google Drive service account, and it pulls the full recovery kit, packages it into a versioned ZIP, and pushes it offsite. The recovery kit is a self-contained archive: all images, the MySQL dump, configuration. Everything needed to restore a complete installation to a different server from cold, with no data loss.</p>

                <p>SUYB also supports Backblaze B2 for object storage and can manage multiple profiles — one per site, each with its own cloud destination. The hub/spoke discovery feature connects to a hub install, finds every spoke in the network, and creates profiles for all of them automatically. Running a fleet backup then becomes a matter of running each profile in sequence rather than logging into every site individually.</p>

                <p>The photos on a hard drive are yours. Hard drives have a mean time between failures measured in years, which sounds fine until you think about how many years of photos are on there. Google Drive is backed by infrastructure that costs more to run per day than most photographers spend on gear in a career. The redundancy is someone else's problem. That is the correct arrangement.</p>
            </article>

            <!-- POST 5 -->
            <article class="post" id="ohsnap">
                <div class="post-meta">
                    <span class="post-date">April 14, 2026</span>
                    <span class="post-tag">Tools</span>
                </div>
                <h2><a href="#ohsnap">Design Your Skin Without Touching Code</a></h2>

                <p>There are people who can look at a CSS file and immediately understand what colour the background will be. There are also people — a much larger group — who want to move a slider and see what happens. Oh Snap! exists for the second group, and also for the first group on days when they would rather not.</p>

                <p>Oh Snap! is a desktop application for designing SNAPSMACK skins. Open it, connect it to a live SNAPSMACK site via API key, and it pulls the active skin's manifest, CSS, and CSS variable definitions and builds a control panel from them automatically. Colour pickers for background colours. Range sliders for typography sizes. Select inputs for layout options. Every change updates a live preview in an embedded browser frame — not a screenshot, not a mock, an actual rendering of the skin with real content pulled from the site. The preview shows three view modes: single post, archive grid, and landing page. Three viewport widths: desktop, tablet, mobile.</p>

                <p>There is an AI assistant built into the bottom of the application. Describe what you want in plain English — "warm charcoal background, amber accent colour, more breathing room between archive tiles" — and the assistant returns a set of CSS variable overrides which are applied directly to the preview. It supports Claude, Gemini, GPT-4o, and local Ollama models. The resulting overrides can be pushed to the live site immediately or exported as a CSS file.</p>

                <p>The push-to-site feature is the important one. Finishing a skin in Oh Snap! and clicking Push sends the CSS variable overrides to the live SNAPSMACK install, where they are stored in the database and injected after all other skin CSS. The change is live in seconds, without uploading a file, without touching the server, and without breaking anything — because variables are overrides, not rewrites. The skin's own defaults remain intact underneath.</p>
            </article>

            <!-- POST 6 -->
            <article class="post" id="gallery">
                <div class="post-meta">
                    <span class="post-date">April 13, 2026</span>
                    <span class="post-tag">Media</span>
                </div>
                <h2><a href="#gallery">Your Archive, Actually Managed</a></h2>

                <p>The old archive management page was a list. A long list. With a search box. On a site with fourteen hundred published posts, it was the kind of interface that makes you feel productive for approximately thirty seconds before you realise you have no practical way to find the image from three years ago that you half-remember had orange in it and was definitely a rust shot of some kind, probably from the rail yard, possibly from 2023.</p>

                <p>The Media Gallery replaces this with a proper digital asset manager: an AJAX-driven grid with lazy-loaded thumbnails, full-text search across titles, descriptions, and tags, and filter combinations for album, category, status, camera model, date range, and colour palette. Multiple images can be selected with rubber-band drag or keyboard shortcuts. Inline quick-edit opens a panel for updating title, status, tags, categories, and albums without leaving the grid. Bulk operations — publish, draft, assign category, assign album — apply to the whole selection at once.</p>

                <p>Alongside the gallery is a canvas-based photo editor accessible from any edit page. Non-destructive in the sense that it operates on the web copy and regenerates thumbnails rather than touching the original file. It handles the operations that come up constantly: crop with freeform or fixed aspect ratios, rotate, flip, brightness and contrast, sharpening, black and white conversion using the luminosity method. Full undo stack. Saves at full resolution. It is not Lightroom. It is not trying to be. It handles the things you should not need to open Lightroom for.</p>

                <p>EXIF copyright embedding was added at the same time: a pure PHP binary IFD0 writer, no external dependencies, that stamps the artist and copyright fields into every image uploaded through the web interface. The fields are configured once in Global Settings. After that it runs silently. If someone lifts an image and strips the filename, the EXIF data goes with it.</p>
            </article>

            <!-- POST 7 -->
            <article class="post" id="sybu">
                <div class="post-meta">
                    <span class="post-date">April 12, 2026</span>
                    <span class="post-tag">Tools</span>
                </div>
                <h2><a href="#sybu">The Posting Machine</a></h2>

                <p>Photographing textures is meditative. Uploading fourteen hundred of them one at a time through a web form is the opposite of meditative. It is the kind of task that makes a person briefly consider whether the photos needed to be on the internet at all and then, in a darker moment, whether anything needs to be on the internet at all. Smack Your Batch Up — SYBU — exists so this never has to happen again.</p>

                <p>SYBU is a Windows desktop application. It connects to a SNAPSMACK site via API key, reads a Google Drive folder, and processes each image in the queue: reads EXIF data for camera model, focal length, and date; sends the image to Google Gemini for a descriptive haiku-style title (SNAPSMACK's native title format — four lines, image-driven, no filler); uploads to Drive; creates the post on the blog. The entire pipeline runs unattended. Walking away while it works is the point.</p>

                <p>The AUDIT tab shows the state of the archive: how many posts have Drive links, how many are missing, how many share a title with another post. The REPAIR tab fixes what the audit finds. Rename Drive Files renames every Drive file to its post ID, giving the folder a stable, sortable naming scheme. Re-enrich Duplicate Titles downloads each flagged image from Drive, sends it back through Gemini with a uniqueness constraint, and updates the blog title. Backfill Missing Drive Links automatically searches Drive for files matching each post's title and saves the URL directly — no manual entry required if the file is there to be found.</p>

                <p>The tool exists because batch operations that used to mean a morning of repetitive clicking now mean starting a job before bed and finding it finished in the morning. Whether that frees up time for more photography or more paddleboarding is left as an exercise for the operator.</p>
            </article>

            <!-- POST 8 -->
            <article class="post" id="skins">
                <div class="post-meta">
                    <span class="post-date">April 10, 2026</span>
                    <span class="post-tag">Design</span>
                </div>
                <h2><a href="#skins">Make It Look Like Yours</a></h2>

                <p>The worst thing about most photo blogging platforms — after the algorithm, after the ads, after the platform's unilateral right to delete your account — is that every site using the same theme looks identical. The default skin is the default skin. A thousand photographers, one aesthetic. It signals nothing about the work itself.</p>

                <p>SNAPSMACK's skin system is built around the idea that a skin is a complete, self-contained design: its own CSS, its own layout templates, its own options. A skin manifest declares what it can do — colour variables, typography options, layout modes, feature flags — and the admin exposes only those controls, compiled into a CSS blob that is injected after the skin's own stylesheet. No skin CSS is in the core. No core CSS is in the skins. The boundary is real and enforced.</p>

                <p>The skin gallery ships skins as signed packages distributed from Smack Central. Installing a skin is a download and a click. Removing it doesn't break anything; the core falls back gracefully. The base release includes two skins: 50 Shades of Noah Grey, a dark editorial skin built around a specific grey palette, and New Horizon, a clean light skin with strong typographic structure. The gallery currently holds another seven stable and beta skins, with more in development.</p>

                <p>The archive layout is independently configurable from the skin: square crop, letterboxed crop, or masonry flow. Visitors can toggle between modes if the site owner enables multiple. The calendar engine — an opt-in sidebar panel with month navigation and recent posts, declared in the skin manifest — overlays any layout without touching the skin itself. The skin controls how the site looks. The owner controls how the archive works. They are different concerns and they are correctly separated.</p>
            </article>

            <!-- POST 9 -->
            <article class="post" id="modes">
                <div class="post-meta">
                    <span class="post-date">April 8, 2026</span>
                    <span class="post-tag">Admin</span>
                </div>
                <h2><a href="#modes">Simple First, Everything Later</a></h2>

                <p>The full SNAPSMACK admin is a lot. There are pages for skin configuration, CSS overrides, script injection, static page appearance, archive appearance, solo image appearance, multisite management, backup configuration, troll control, API keys, and a forum. Presenting all of that to someone who has just installed SNAPSMACK for the first time and wants to post a photo is an error in judgment.</p>

                <p>The admin now starts in Big Wheel mode. Big Wheel shows the essentials: Dashboard, New Post, Manage Archive, Categories, Signals, and the help and settings sections. That is the complete list of things a new user needs for the first hundred posts. Everything else — the skin tooling, the custom CSS editor, the script injector, the multisite management, the full security stack — is hidden until it is needed.</p>

                <p>At 100 published posts, the dashboard shows an offer card explaining Pimpmobile mode and what it unlocks. Accepting switches the admin immediately. Declining defers it; the offer comes back every 100 posts thereafter. After three declines it moves to every 200 posts. After the second decline at that cadence, a permanent "Leave Me Alone" option appears. The mode is also manually toggleable at any time from the bottom of the sidebar, in both directions, with no migration and no consequences. Big Wheel and Pimpmobile use the same database, the same settings, the same everything. The only difference is what the sidebar shows.</p>

                <p>The reasoning behind the unlock threshold is straightforward: 100 posts means the site is real. The person running it has committed. They have been through the process enough times to know what the workflow is and what is missing from it. That is the right moment to say "here is a lot more you can do with this." Not before.</p>
            </article>

            <!-- POST 10 -->
            <article class="post" id="roadmap">
                <div class="post-meta">
                    <span class="post-date">April 7, 2026</span>
                    <span class="post-tag">Roadmap</span>
                </div>
                <h2><a href="#roadmap">What Comes Next</a></h2>
                <p>There are three ways to share photos on the internet and SNAPSMACK currently does one of them. A single image: title, haiku description, download link, EXIF data, one photograph that stands on its own. That is the original SNAPSMACK use case and it will always be the core one. But it is not the only one.</p>
                <p>SMACKEDAROUND is carousel posting mode. A set of related images — the morning's shoot, a series that only makes sense as a group, a before-and-after — presented together as a single post with navigation between frames. Different database structure, different editor, different skin requirements, different archive layout. Incompatible with single-image mode, which is why it installs separately. At six megabytes, running it in a subdirectory alongside a standard SNAPSMACK install is not a significant imposition. Both can share a domain.</p>
                <p>SMACKTALK is long-form photo essay mode. This is the WordPress replacement. Not a content management system in the general sense, not a blogging platform that happens to support images — a tool for writing essays where the photographs and the words are equals, where placement, sizing, and caption matter as much as the image itself. The editor handles this. The skin system is designed for it. It will be in beta for a while, possibly a long while, and the beta warning will not be gentle about the implications of running beta software on a production site. The people who need it most are already comfortable with that tradeoff.</p>
                <p>All three modes share the same security stack, the same backup tooling, the same multisite architecture, and the same skin engine — with skins declaring which modes they support. The work done to make SNAPSMACK stable and defensible carries forward. What changes is what gets posted, and how.</p>
                <p>That is the plan. Plans change. The important thing is that the work is not going backward toward any platform that serves ads between someone's photographs, decides algorithmically who sees them, and reserves the right to delete the entire account if the wrong word appears in the wrong post at the wrong moment. That direction is closed. The only direction is forward and self-hosted.</p>
            </article>
        </div>
    </section>
</main>
<!-- FOOTER -->

<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
