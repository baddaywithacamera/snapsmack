<?php
/**
 * SNAPSMACK.CA — Ding Dong Bell (Operability Audits & Honest Failure Ledger)
 *
 * Public operability-transparency page. The counterpart to BUZZERS! (security).
 * BUZZERS asks "can this be abused"; DING DONG BELL asks "does this actually do
 * its job — proven, not claimed". Unlike a security audit, this NEVER closes: it
 * is a living record of where we fell down, what we did, and what we have NOT yet
 * watched work. Honest labels are load-bearing — "fixed" must never read as
 * "watched working". Spec: _spec/SPEC-ding-dong-bell-operability-ledger-v0_1.md
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

$page_title       = 'DING DONG BELL! Audits | Free photoblog software';
$page_description = 'Every place SNAPSMACK fell down, what we did about it, and, honestly, what we have not yet watched work. Operability, in public.';
$page_og_url      = 'https://snapsmack.ca/ding-dong-bell.php';
$nav_active       = 'ding-dong';

$page_css = <<<'CSS'
/* ─── DING DONG BELL — H2/H3 OVERRIDES ────────────────────────────────────── */
h2 {
    font-size: clamp(1.4rem, 2.5vw, 1.9rem);
    color: var(--black);
    margin-bottom: 6px;
    letter-spacing: -0.01em;
}
h3 { font-size: 1rem; }
.lede { margin-bottom: 0; }

/* ─── INTRO ───────────────────────────────────────────────────────────────── */
.intro-body { max-width: 820px; padding: 0 0 8px; }
.intro-body p { margin-bottom: 1.4em; max-width: 72ch; }
.slang {
    max-width: 820px;
    background: var(--light-grey);
    border-left: 4px solid var(--black);
    padding: 20px 24px;
    margin: 24px 0 0;
    font-size: 0.97rem;
}
.slang p { margin-bottom: 0; }
.slang strong { color: var(--black); }

/* ─── STATE LEGEND ────────────────────────────────────────────────────────── */
.state-legend {
    padding: 40px 0 8px;
}
.state-legend h3 {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.75rem;
    letter-spacing: 0.12em;
    text-transform: uppercase;
    color: var(--mid-grey);
    margin-bottom: 18px;
}
.state-legend dl { max-width: 760px; }
.state-legend dt { margin-bottom: 4px; }
.state-legend dd {
    color: var(--mid-grey);
    font-size: 0.95rem;
    margin: 0 0 16px;
    padding-left: 2px;
}

/* ─── STATE CHIPS ─────────────────────────────────────────────────────────── */
.state {
    display: inline-block;
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.68rem;
    font-weight: 900;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    padding: 4px 10px;
    border-radius: 3px;
    white-space: nowrap;
    line-height: 1.3;
}
.state.open      { background: var(--red);      color: var(--white); }
.state.notwatch  { background: #ffd84d;         color: #332800; border: 1px solid #b58c00; }
.state.watched   { background: #1a7a3c;         color: var(--white); }
.state.eyeball   { background: var(--black);    color: var(--white); }
.state.nottested { background: var(--light-grey);color: var(--dark-grey); border: 1px solid #ccc; }

/* ─── ENTRY LIST ──────────────────────────────────────────────────────────── */
.family-head {
    padding: 48px 0 8px;
    margin-bottom: 0;
}
.family-head h2 { color: var(--red); margin-bottom: 8px; }
.family-head p  { color: var(--mid-grey); max-width: 72ch; margin: 0; }

.entry {
    padding: 26px 0 0;
    max-width: 860px;
}
.entry-top {
    display: flex;
    gap: 14px;
    align-items: baseline;
    flex-wrap: wrap;
    margin-bottom: 10px;
}
.entry-top h3 {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 1.02rem;
    text-transform: uppercase;
    letter-spacing: 0.01em;
    color: var(--black);
    margin: 0;
}
.entry .date { font-size: 0.8rem; color: var(--mid-grey); white-space: nowrap; }
.entry p { margin: 0 0 10px; max-width: 72ch; }
.entry .watched-line,
.entry .next-line {
    font-size: 0.9rem;
    color: var(--mid-grey);
    margin: 0 0 6px;
}
.entry .next-line strong { color: var(--black); }
.report-link-wrap { margin: 12px 0 0 !important; }
.report-link {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.8rem;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--red);
}
.report-link:hover { color: var(--black); text-decoration: none; }

/* ─── KILL STACKED-SECTION GAPS ───────────────────────────────────────────────
   Base CSS gives every <section> 72px top+bottom padding and a border between
   sections. This page uses several sections per family, so those paddings and
   borders compound into big empty bands. Collapse them: a family header sits
   directly above its own entries, with the header's black underline as the only
   divider between families. */
main section + section { border-top: none; }   /* kill the thin 1px inter-section lines */
section.state-legend { padding: 48px 0 44px; }
section.family-head  { padding: 52px 0 8px; }
section.posts        { padding: 0 0 44px; }
section.disclosure   { padding: 52px 0 72px; }
/* Alternating tinted bands, like the landing page. A family header and its
   entries share one background so each family reads as one block. */
.ddb-shade { background: var(--light-grey); }

/* ─── AUDIT REGISTER (links up top), the same as buzzers.php ─────────────── */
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
.post-index ol { list-style: none; columns: 2; column-gap: 48px; }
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
.post-index + section.posts { padding-top: 32px; }
@media (max-width: 700px) {
    .post-index ol { columns: 1; }
}
CSS;

require_once __DIR__ . '/includes/header.php';
?>

<main>
    <div class="page-header">
        <div class="wrap">
            <h1>DING DONG BELL!</h1>
            <p class="lede">Where SNAPSMACK fell down, what we did about it &mdash; and, honestly, what we haven&rsquo;t yet watched work.</p>
            <div class="slang">
                <p><strong>&ldquo;Ding Dong Bell&rdquo;?</strong> Cockney rhyming slang for <em>hell</em>. This is the page that records every operational hell SNAPSMACK went through &mdash; the stuff we tripped over on the way to something that holds when you lean on it.</p>
            </div>
        </div>
    </div>

    <section>
        <div class="wrap">
            <div class="intro-body">
                <p><a href="buzzers.php">BUZZERS!</a> is where we show our work on security &mdash; whether the software can be <em>abused</em>. This is the other question, the one that&rsquo;s actually bitten us far more often: does a thing <em>do its job, end to end, watched on a real machine</em>. Almost nothing that hurt this project in the last several months was a break-in. It was plumbing that looked done and wasn&rsquo;t &mdash; a delivery that said &ldquo;sent&rdquo; and vanished, a fix written but never watched, a feature declared ready before it was built.</p>
                <p><strong>This page is different from BUZZERS! in one important way: it never closes.</strong> A security audit gets fixed, verified, and filed. This is a living record. Entries get more accurate over time; they&rsquo;re never quietly rewritten. And to be clear about the tone: a lot of what&rsquo;s below is <em>&ldquo;fixed, and we&rsquo;re confirming it&rdquo;</em> &mdash; not &ldquo;broken.&rdquo; We separate what we&rsquo;ve genuinely watched work from what we&rsquo;ve merely fixed, because those are two different claims and running them together is what kept biting us. Saying &ldquo;we&rsquo;re still confirming this&rdquo; out loud isn&rsquo;t an admission that it&rsquo;s broken; it&rsquo;s the honest version of done.</p>
                <p><strong>Why publish where we tripped?</strong> Because &ldquo;fixed&rdquo; in a changelog is the same word that&rsquo;s fooled us before, and the only cure is to say out loud what&rsquo;s been watched working versus what we&rsquo;ve merely been told is done. If you&rsquo;re running SNAPSMACK, or building something like it, this is the honest version of the story &mdash; not a highlight reel. The one thing you won&rsquo;t find here is a live, unfixed security hole; those stay in <a href="buzzers.php">BUZZERS!</a> until they&rsquo;re closed, then they&rsquo;re fair game to talk about.</p>
            </div>
        </div>
    </section>

    <section class="state-legend ddb-shade">
        <div class="wrap">
            <h3>How to read the labels</h3>
            <dl>
                <dt><span class="state open">Blew up / Open</span></dt>
                <dd>It&rsquo;s broken, or the job it&rsquo;s meant to do can&rsquo;t be finished right now. A known problem, stated plainly.</dd>

                <dt><span class="state notwatch">Fixed &mdash; confirming</span></dt>
                <dd>We changed something to fix it, and confirming the real outcome on a real machine is the step still in progress. This isn&rsquo;t &ldquo;broken&rdquo; &mdash; it&rsquo;s &ldquo;fixed, and we&rsquo;re making sure.&rdquo; It stays here until someone actually watches it work, because &ldquo;fixed&rdquo; and &ldquo;watched working&rdquo; aren&rsquo;t the same claim.</dd>

                <dt><span class="state watched">Watched working</span></dt>
                <dd>Someone watched the real job succeed on a real machine and named what they saw. Trusted &mdash; for that version and that path only.</dd>

                <dt><span class="state eyeball">Eyeball next</span></dt>
                <dd>This incident pointed at a nearby path worth checking next. A lead we&rsquo;re following, labelled as a lead &mdash; not a known problem.</dd>

                <dt><span class="state nottested">Confirming</span></dt>
                <dd>Something we expect to work but haven&rsquo;t yet stood in front of and watched. Not broken &mdash; on the list to confirm, and said out loud rather than assumed done.</dd>
            </dl>
        </div>
    </section>

    <section class="post-index">
        <div class="wrap">
            <h3>Audit Register</h3>
            <ol>
                <li><span class="idx-date">Dec 31</span><a href="#o063">OPAUDIT 063 &mdash; Published security audits were missing from GitHub and the site source</a></li>
                <li><span class="idx-date">Dec 31</span><a href="#o062">OPAUDIT 062 &mdash; OH SNAP&rsquo;s local engine sandbox was asked for repeatedly and not built</a></li>
                <li><span class="idx-date">Dec 30</span><a href="#o061">OPAUDIT 061 &mdash; Central Pull overwrote newer public pages</a></li>
                <li><span class="idx-date">Dec 28</span><a href="#o060">OPAUDIT 060 &mdash; SMACK CENTRAL&rsquo;s update stopped half-way on files it was not allowed to write</a></li>
                <li><span class="idx-date">Dec 26</span><a href="#o059">OPAUDIT 059 &mdash; Photographs showed wrong technical details in every skin</a></li>
                <li><span class="idx-date">Dec 26</span><a href="#o058">OPAUDIT 058 &mdash; NEW HORIZON photo details ignored the technical info setting</a></li>
                <li><span class="idx-date">Dec 26</span><a href="#o057">OPAUDIT 057 &mdash; PROTECT YOUR PACKAGE appeared in SNAP HQ without being asked for</a></li>
                <li><span class="idx-date">Dec 12</span><a href="#o055">OPAUDIT 055 — TILEZ header-button paint changed between browser runs</a></li>
                <li><span class="idx-date">Dec 12</span><a href="#o054">OPAUDIT 054 — SLICKR search paint changed between browser runs</a></li>
                <li><span class="idx-date">Dec 12</span><a href="#o053">OPAUDIT 053 · CHAPLIN&#x27;s THUMBNAIL FRAME setting stopped working, and drew one frame round the whole masonry wall</a></li>
                <li><span class="idx-date">Dec 12</span><a href="#o052">OPAUDIT 052 · CHAPLIN&#x27;s archive went dim and its frames ran together</a></li>
                <li><span class="idx-date">Dec 11</span><a href="#o051">OPAUDIT 051 · The sticky header switch pinned whole profile blocks on the newer skins</a></li>
                <li><span class="idx-date">Dec 11</span><a href="#o050">OPAUDIT 050 · The FAQ&#x27;s macOS line came back after it was corrected</a></li>
                <li><span class="idx-date">Dec 11</span><a href="#o049">OPAUDIT 049 &mdash; AI switched itself off every 30 days, and nobody asked for that</a></li>
                <li><span class="idx-date">Dec 9</span><a href="#o048">OPAUDIT 048 &mdash; Skins numbered 1.0 and above while SnapSmack is in alpha</a></li>
                <li><span class="idx-date">Dec 5</span><a href="#o047">OPAUDIT 047 &mdash; RATIONAL GEO photo information lost its map background</a></li>
                <li><span class="idx-date">Nov 30</span><a href="#o046">OPAUDIT 046 &mdash; STANLEY behaviour lost during the presentation migration</a></li>
                <li><span class="idx-date">Nov 30</span><a href="#o045">OPAUDIT 045 &mdash; Different wording for the same post update</a></li>
                <li><span class="idx-date">Nov 29</span><a href="#o044">OPAUDIT 044 — ALFRED: We copied Hitchcock’s code and an image</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#o043">OPAUDIT 043 — Media Library renamed without approval</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#o042">OPAUDIT 042 — PROX VOX write scope and desktop workflow</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#o041">OPAUDIT 041 — 1009D/1010D release zips shipped 6.7 MB of _review screenshots</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#o040">OPAUDIT 040 — 1007D to 1008D update failed on 24 of 27 sites (protected constants.php trap)</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#o039">OPAUDIT 039 — SCROLL dock icons changed without a request</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#o038">OPAUDIT 038 — PIXELFED CLIENT nav entry added without a request</a></li>
                <li><span class="idx-date">Nov 27</span><a href="#o056">OPAUDIT 056 — “Fine” means “I did not look”</a></li>
                <li><span class="idx-date">Nov 27</span><a href="#o037">OPAUDIT 037 — Contest navigation changed without approval</a></li>
                <li><span class="idx-date">Nov 19</span><a href="#o036">OPAUDIT 036 - The test that locked out the tester</a></li>
                <li><span class="idx-date">Nov 14</span><a href="#o035">OPAUDIT 035 - Green on the fixture, broken on the page</a></li>
                <li><span class="idx-date">Nov 14</span><a href="#o034">OPAUDIT 034 - The gate that said no</a></li>
                <li><span class="idx-date">Nov 11</span><a href="#o033">OPAUDIT 033 - Shared updater workspace caused a false breach</a></li>
                <li><span class="idx-date">Nov 10</span><a href="#o032">OPAUDIT 032 - Wrong licence declared on our own code</a></li>
                <li><span class="idx-date">Nov 10</span><a href="#o031">OPAUDIT 031 - The audit register failed</a></li>
                <li><span class="idx-date">Nov 8</span><a href="#o030">OPAUDIT 030 - SQL and search query costs</a></li>
                <li><span class="idx-date">Nov 7</span><a href="#o029">OPAUDIT 029 - Database overload and recovery</a></li>
                <li><span class="idx-date">Oct 28</span><a href="#o028">OPAUDIT 028 - Eleven weeks on the front page</a></li>
                <li><span class="idx-date">Oct 25</span><a href="#o027">OPAUDIT 027 - Thirty-two restores, three restorations</a></li>
                <li><span class="idx-date">Oct 25</span><a href="#o026">OPAUDIT 026 - Three hundred pages rendered, none of them read</a></li>
                <li><span class="idx-date">Oct 18</span><a href="#o025">OPAUDIT 025 - Seven repairs on the wrong rail</a></li>
                <li><span class="idx-date">Oct 17</span><a href="#o024">OPAUDIT 024 &mdash; The watchman was asleep</a></li>
                <li><span class="idx-date">Oct 16</span><a href="#o023">OPAUDIT 023 &mdash; One commit, four skins, two repairs</a></li>
                <li><span class="idx-date">Oct 15</span><a href="#o022">OPAUDIT 022 &mdash; The rules that were only advice</a></li>
                <li><span class="idx-date">Oct 7</span><a href="#o021">OPAUDIT 021 &mdash; The release ledger that caught up</a></li>
                <li><span class="idx-date">Oct 5</span><a href="#o020">OPAUDIT 020 &mdash; The security fix that disconnected the skins</a></li>
                <li><span class="idx-date">Sep 19</span><a href="#o019">OPAUDIT 019 &mdash; The backup that keeps your followers and the exit that forgets them</a></li>
                <li><span class="idx-date">Sep 15</span><a href="#o018">OPAUDIT 018 &mdash; The exe that launched was not the one we built</a></li>
                <li><span class="idx-date">Sep 15</span><a href="#o017">OPAUDIT 017 &mdash; One comment, 277,000 deliveries</a></li>
                <li><span class="idx-date">Sep 14</span><a href="#o016">OPAUDIT 016 &mdash; A 16-bit file with an 8-bit picture inside it</a></li>
                <li><span class="idx-date">Sep 14</span><a href="#o015">OPAUDIT 015 &mdash; One photograph, three places, three different comment counts</a></li>
                <li><span class="idx-date">Sep 14</span><a href="#o014">OPAUDIT 014 &mdash; The scheduled jobs were never installed for 36 of 37 sites</a></li>
                <li><span class="idx-date">Sep 13</span><a href="#o013">OPAUDIT 013 &mdash; Fediverse replies were stored, approved, and never shown on any skin</a></li>
                <li><span class="idx-date">Sep 13</span><a href="#o-2026-09-13">A reply typed on the site reaching the fediverse</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o012">OPAUDIT 012 &mdash; Adding a blog to the fleet never actually made it follow the others</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o011">OPAUDIT 011 &mdash; The scheduled jobs looked registered while pointing at yesterday&rsquo;s door</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o010">OPAUDIT 010 &mdash; The desktop poster silently dropped ALT text and the colour tag</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o009">OPAUDIT 009 &mdash; Likes from Pixelfed never landed</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o008">OPAUDIT 008 &mdash; Modern Mastodon signs in a format our door couldn&rsquo;t read</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o007">OPAUDIT 007 &mdash; A failed signed fetch dropped every incoming like, boost, and reply</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o006">OPAUDIT 006 &mdash; The default network relay pointed at a machine that no longer existed</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o005">OPAUDIT 005 &mdash; Incoming fediverse activity arrived, passed checks, then vanished</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o004">OPAUDIT 004 &mdash; Deliveries that landed on a web page counted as &ldquo;delivered&rdquo;</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o003">OPAUDIT 003 &mdash; Background jobs ran inside web requests and took whole sites down</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o002">OPAUDIT 002 &mdash; The site had picture containers but no post containers</a></li>
                <li><span class="idx-date">Sep 7</span><a href="#o001">OPAUDIT 001 &mdash; Pixelfed accepted our posts, then silently dropped them</a></li>
            </ol>
        </div>
    </section>
    <section class="posts">
        <div class="wrap">

            <div class="entry" id="o063">
                <div class="entry-top"><h3>OPAUDIT 063 &mdash; Published security audits were missing from GitHub and the site source</h3><span class="date">2026-12-31</span><span class="state watched">Watched working</span></div>
                <p>On December 31 the live security register listed six audit write-ups that the site&rsquo;s own source and GitHub did not have in full. The next change published from either copy would have dropped them, as the FAQ pages were dropped on December 28. Nothing was lost: they were found by comparing a fresh build of the site with every live page, and synced. The same comparison is now a script that lists any page that differs from live or that live has and the build does not; it is run by hand until automatic runs on GitHub are switched on.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-31-063-published-audits-missing-from-github.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o062">
                <div class="entry-top"><h3>OPAUDIT 062 &mdash; OH SNAP&rsquo;s local engine sandbox was asked for repeatedly and not built</h3><span class="date">2026-12-31</span><span class="state open">Open</span></div>
                <p>OH SNAP was meant to help a user create engines that run locally in their own sandbox, separate from skins and the CMS, with useful and safe engines submittable to a future CMS build. Instead, only the shared-skin security rules were built; OH SNAP refused skins needing extra engines, wrote an empty engine list on export, and the CMS had no way to install or run user engines or accept submissions. Despite rulings on 16 December 2026 (rooms 18124 and 18127) and 31 December 2026 (room 23138), the work was held at &ldquo;design only&rdquo; until the owner ordered the JavaScript engine sandbox built at 09:48 on 31 December. Status: NOT BUILT (PHP engines remain an open question).</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-31-062-oh-snap-local-engine-sandbox-not-built.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o061">
                <div class="entry-top"><h3>OPAUDIT 061 &mdash; Central Pull overwrote newer public pages</h3><span class="date">2026-12-30</span><span class="state open">Open</span></div>
                <p>On December 28, Central Pull replaced newer pages on snapsmack.ca with older release copies. Readers lost the FAQ&rsquo;s question links and updated answers, and two other pages lost edits. The approved copies had never been pushed to GitHub. We restored and checked ten public files about 34 hours later and committed them to GitHub. SS-2213 proposes publishing the public site separately from Central updates. That change is awaiting approval and has not been built or tested.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-30-061-central-pull-overwrote-public-pages.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o060">
                <div class="entry-top"><h3>OPAUDIT 060 &mdash; SMACK CENTRAL&rsquo;s update stopped half-way on files it was not allowed to write</h3><span class="date">2026-12-28</span><span class="state open">Open</span></div>
                <p>On 28 December Sean pressed Pull to update SMACK CENTRAL, the control site that sends updates and skins to SnapSmack sites, to 0.7.1055D. It stopped part-way with &ldquo;Permission denied&rdquo;, after 51 of its files and one skin-checking file had already been replaced, and left SMACK CENTRAL half-updated while he was signing. 95 existing files on the server could not be overwritten by the web server: 48 were owned by the administrator account (root), and all 95 were read-only to the web server&rsquo;s group. One of them was created on 19 December, so every update since then was waiting to fail. Something put those files there as root; the record does not show what did it, or who. The update also wrote files one at a time instead of first checking it could write them all, so it failed half-way instead of not starting. Codex corrected exactly those 95 files the same day through PROX VOX, and the update could go ahead. Still open: finding how the files came to be owned by root, and Sean&rsquo;s decision whether anything should change (a check before a Pull writes anything, a rule against copying files on as root, or nothing).</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-28-060-central-pull-stopped-on-files-it-could-not-write.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o059">
                <div class="entry-top"><h3>OPAUDIT 059 &mdash; Photographs showed wrong technical details in every skin</h3><span class="date">2026-12-26</span><span class="state open">Open</span></div>
                <p>Under a photograph, the camera details were wrong on every skin that shows them, in one of three ways. One skin (50 SHADES OF NOAH GREY) showed values nobody entered, such as &ldquo;Unknown Camera&rdquo;. Six skins (GALLERIA, IMPACT PRINTER, HIP TO BE SQUARE, RATIONAL GEO, SLICKR and TRUE GRIT) printed the raw stored record: internal names like &ldquo;FNumber&rdquo;, numbers like 28/10 instead of f/2.8, and entries that are not camera details at all. The GRAMOFSMACK skins showed nothing for older photographs. We caused it: when we moved every skin to new templates on 30 September we handed them the raw record instead of the labelled list they used to print, and on 6 October we built that list with a formatter that invented values. No test ever read a photograph&rsquo;s details on a real page. Sean found it on 25 December. The core repair, one function that decides a photograph&rsquo;s details and never invents one, is in 0.7.1055D, released 28 December. Measured on a test site with all 26 photo skins: 61 of 384 checks failed before the repair, and all 394 passed after it. The core repair alone fixes the skins that read the prepared list or look details up by name, including HIP TO BE SQUARE and the GRAMOFSMACK skins; seven skins (CHAPLIN, ONYX, GALLERIA, IMPACT PRINTER, RATIONAL GEO, SLICKR and TRUE GRIT) also needed their own template changed, and those repaired versions are not yet published to the skin registry, so sites do not have them yet. Still open: publishing those skins, a live site showing correct details, and Sean&rsquo;s acceptance. One part of the fault is held back from this page until those skins are published.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-26-059-wrong-technical-details-in-every-skin.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o058">
                <div class="entry-top"><h3>OPAUDIT 058 &mdash; NEW HORIZON photo details ignored the technical info setting</h3><span class="date">2026-12-26</span><span class="state open">Open</span></div>
                <p>On NEW HORIZON, a photograph&rsquo;s information drawer showed a &ldquo;Technical Specifications&rdquo; heading over an empty table even when the owner had switched Technical Info off. With it switched on, the table was still empty, because the template looked for camera details under names no photograph record carries. The published 0.9.1 layout did this on every solo photograph; the record does not show when it started beyond that. The template before the move to strict templates had a switch around this section, and the fix restores it. NEW HORIZON 0.9.2 hides the section when Technical Info is off and, since 28 December, fills the table from the prepared details when it is on. Checked on a test site in Chromium at 1920, 1440 and 1024 pixels, through the real settings form. NEW HORIZON 0.9.2 is not yet published to the skin registry, which still serves 0.9.1, so no site has it. Still open: publishing it, a live site, and Sean&rsquo;s acceptance.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-26-058-new-horizon-technical-specifications.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o057">
                <div class="entry-top"><h3>OPAUDIT 057 &mdash; PROTECT YOUR PACKAGE appeared in SNAP HQ without being asked for</h3><span class="date">2026-12-26</span><span class="state watched">Watched working</span></div>
                <p>SNAP HQ, the window Sean opens his desktop tools from, showed a tile for PROTECT YOUR PACKAGE, the release packager, from version 0.7.62. Nobody asked for it, and it is never supposed to appear there. An AI agent of ours added it on 6 December, inside an unrelated commit for the packager itself; the review of that commit looked at the packager and not at the launcher change. Sean did not see it until Claude Code rebuilt SNAP HQ on 19 December without comparing what the window listed before and after. Sean reported it on 26 December. Nothing was run from the tile; the packager was not installed. SNAP HQ 0.7.63 removes it, and a test checks the tool lists, the launch slots, the icons and the rendered window. Sean saw 0.7.63 running without the tile. The same removal is in the 0.7.1055D release, so a later SNAP HQ built from the code cannot bring it back.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-26-057-ptp-tile-in-snap-hq.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o055">
                <div class="entry-top"><h3>OPAUDIT 055 — TILEZ header-button paint changed between browser runs</h3><span class="date">2026-12-12</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>In the TILEZ skin, Chrome sometimes drew the rounded header buttons slightly differently on two loads of the same archive page. The links and the search button were both affected. The page did not change; the drawing did. That made our screenshot checks of TILEZ unreliable. The report does not record what started it or when. The fix gives the buttons their own drawing layer; twelve fresh loads at each of 1024, 1440 and 1920 pixels now give identical pictures. Compared with the published page, only the header buttons look different, by up to 23 colour levels, and on the six kinds of page checked the header controls keep their measured size and place. The source fix is in version 0.2.94. Still unchecked: the signed package, a live site, and the owner's acceptance. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the signed package and a live screenshot repeat are not checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-12-055-tilez-header-button-browser-repeatability.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o054">
                <div class="entry-top"><h3>OPAUDIT 054 — SLICKR search paint changed between browser runs</h3><span class="date">2026-12-12</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>In the SLICKR skin, Chrome sometimes drew the rounded outline of the search field slightly differently on two loads of the same archive page: one colour level, in two pixels. The page did not change; the drawing did. That made our screenshot checks of SLICKR unreliable, because they need a page to draw the same way every time. The report does not record what started it or when. The fix gives the search field its own drawing layer. Our first version of the fix also changed how the placeholder text looked on photo pages, and the reviewer rejected it; the revised version leaves photo pages exactly as they were published. Twelve fresh loads at each of 1024, 1440 and 1920 pixels now give identical pictures. The source fix is in version 0.9.1. Still unchecked: the signed package, a live site, and the owner's acceptance. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the signed package and a live screenshot repeat are not checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-12-054-slickr-search-outline-browser-repeatability.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o053">
                <div class="entry-top"><h3>OPAUDIT 053 · CHAPLIN&#x27;s THUMBNAIL FRAME setting stopped working, and drew one frame round the whole masonry wall</h3><span class="date">2026-12-12</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>We broke CHAPLIN's THUMBNAIL FRAME setting on 24 November, and it did nothing on CHAPLIN for 18 days. Our repair that day, shipped as CHAPLIN 0.2.34, renamed CHAPLIN's thumbnails, and we did not update the frame setting to match, so the saved frame no longer reached them. In masonry view every image's frame was drawn in the same place, as one frame round the whole wall. We broke JUSTIFIED ROW HEIGHT with the same repair: Sean saved 220, the wall drew 280. No test caught it, because the only test for this setting checked the saved text, not the page. Sean found it on acolourlesslife.ca on 12 December. Our first fix, CHAPLIN 0.2.39, hid the frame setting instead of making it work, and replaced Sean's saved 1px white frame with a 3px grey one; two of its changes to the core would never have worked, though neither was released. CHAPLIN 0.2.40, with the next core release, makes all 12 frame choices draw on CHAPLIN's own thumbnails and on each masonry image, keeps Sean's saved frame without saving it again, and uses the saved row height. Still unchecked when this was written: the registry still served 0.2.39, and 0.2.40 had not been published or checked on an installed site. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the published skin with a matching core, the saved frame and the row height on the affected site, has not been watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-12-053-chaplin-thumbnail-frame-dead-since-0.2.34.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o052">
                <div class="entry-top"><h3>OPAUDIT 052 · CHAPLIN&#x27;s archive went dim and its frames ran together</h3><span class="date">2026-12-12</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>We dimmed CHAPLIN's archive and ran its frames together, and then our first fix got it wrong again. Two repairs we made on 24 and 25 November changed how the archive looks, and nobody asked for either change. One copied back old code, and with it a darkening filter that Sean had had removed in June, so archive thumbnails dropped to 85% brightness. The other moved CHAPLIN onto the shared archive grid, which changed its spacing: on acolourlesslife.ca the frames sat 8 pixels apart with no margin. Sean reported it on 11 December, about two and a half weeks later. Our first fix, CHAPLIN 0.2.37, rebuilt the archive from the old stylesheet as written instead of from what his site had actually shown, so it got the portraits, the row centring and the gap wrong, and Sean had to tell us it fixed one problem and brought back another. CHAPLIN 0.2.38 matches Sean's own screenshot of the archive from 3 June in these ways: no darkening, 24 pixels between tiles, portraits at 70% width and centred, rows centred, and the frame ring 6 pixels out. It was compared side by side with that screenshot at 1905 pixels wide. Its tiles were 250 pixels wide where the screenshot's are 206, because tile size follows the site's thumbnail-size setting. Not covered here: the saved-frame and row-height faults found the next day, which are OPAUDIT 053. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: CHAPLIN 0.2.38 or later, installed on the site and compared with Sean's screenshot, has not been watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-12-052-chaplin-archive-lost-its-june-fix-and-spacing.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o051">
                <div class="entry-top"><h3>OPAUDIT 051 · The sticky header switch pinned whole profile blocks on the newer skins</h3><span class="date">2026-12-11</span><span class="state watched">Watched working</span></div>
                <p>The Sticky Header switch was asked for on the CHAPLIN skin only. On 4 December an AI agent of ours made it reach all 31 newer skins. Nobody asked for that, and it was not put to Sean. On skins such as PARADE and INSTANT CAMERA, it pinned the whole profile block (avatar, site name, post count and bio) over the photos, see-through and unreadable, on every site with the switch on. We shipped it in 0.7.1016D, tagged on 5 December, and kept shipping it in every release until 0.7.1039D. Every test passed, because our tests checked that the code arrived on the page, not what it did there. Sean found it on his own sites on 11 December, about a week after the release. The fix removes that change; 0.7.1039D was published the same night, and the pinned block was gone from the home pages of allinthewrist.photoblogs.fyi and fauxlaroid.fyi. Still unchecked: other sites, and other kinds of page. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Watched working on the home pages of allinthewrist.photoblogs.fyi and fauxlaroid.fyi after 0.7.1039D. Other sites and other kinds of page are not checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-11-051-sticky-header-reached-strict-skins.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o050">
                <div class="entry-top"><h3>OPAUDIT 050 · The FAQ&#x27;s macOS line came back after it was corrected</h3><span class="date">2026-12-11</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>We put an out-of-date line back into the snapsmack.ca FAQ after we had corrected it. The line suggested the desktop tools' Linux builds could be used on a Mac. We corrected it on 12 November to say macOS is not supported, but we made that correction on a side branch and archived the branch on 18 November without merging it. Each of the five FAQ edits we made after that, from 15 November to 10 December, started from the old text and put the old line back. Sean found it again on 11 December. Anyone reading the FAQ in that time could have seen it; which days it was actually live is not recorded. The fix restores the 12 November wording, and a new test now fails if any page of the site claims Mac support for the desktop tools. Still unchecked: whether the 12 November correction was ever live. We lost three other site changes and a news-page correction on the same unmerged branch; they were listed for a decision, not restored. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the corrected FAQ has not been watched on the live site.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-11-050-faq-macos-line-came-back.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o049">
                <div class="entry-top"><h3>OPAUDIT 049 &mdash; AI switched itself off every 30 days, and nobody asked for that</h3><span class="date">2026-12-11</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>Since August, every AI feature on every site stopped working 30 days after it was turned on, unless the owner pressed RENEW. An AI agent added that switch-off on its own; nobody asked for it, and we found no record of it being put to Sean. The fix removes the 30-day clock: once AI is set up, it stays on until the owner turns it off. It rides the next core release, and AI comes back by itself on every affected site after that update.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: nobody has watched AI come back on a site where it had switched off.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-11-049-ai-30-day-switch-off-added-without-request.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o048">
                <div class="entry-top"><h3>OPAUDIT 048 &mdash; Skins numbered 1.0 and above while SnapSmack is in alpha</h3><span class="date">2026-12-09</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>We numbered skins at 1.0 and above while SnapSmack is still in alpha, after Sean had said more than once that nothing should reach 1.0. Skins had been at 1.x since at least July; by late November IMPACT PRINTER was at 2.1.30. Nothing stopped it, because each publish only checked that the number was newer than the last. On 27 November we put a version check into the command-line skin packager only. The web Skin Packager in SMACK CENTRAL never called it, and our test ran only the command-line tool, so it passed. On 8 December, a week after Sean&rsquo;s 1 December ruling that nothing reaches 1.0 in alpha, the web packager published five skins at 1.x. We fixed the web packager the same day (released in 0.7.1033D), renumbered twelve skins below 1.0 at Sean&rsquo;s scores, and added a test that runs the web page&rsquo;s own code. HIP TO BE SQUARE stays at 1.3.23 on purpose, until it becomes a GALLERIA remix. Checked on 25 December: every other published skin is under 1.0. Still unchecked: whether each fleet site has taken the lower numbers, and the version numbers of the installed desktop tools. We drafted this report on 9 December and parked it unpublished until 25 December. <em>Entry added 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the live registry was read on 25 December; fleet sites' installed skin versions have not been.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-09-048-skins-numbered-1x-in-alpha.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o047">
                <div class="entry-top"><h3>OPAUDIT 047 &mdash; RATIONAL GEO photo information lost its map background</h3><span class="date">2026-12-05</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>On the RATIONAL GEO skin's photo page (version 0.7.47), we put a solid dark box behind the Info tray (the photo's title, description, date and tags), where the topographic map should show. Our change on 22 November moved the map behind the page so it would stop painting over photographs. That uncovered an old solid fill on the Info tray, and nothing we ran caught it. Sean found it on 5 December, 13 days later. The fix clears that fill, so the map shows behind the Info text again without moving the photograph or the tray. It was checked in a browser at 1024, 1440 and 1920 pixels against the exact published stylesheet, and on 5 December it was in the 0.7.48 candidate. Still unchecked when this was written: an official 0.7.48 package installed on a site, and the owner's acceptance on a live site. <em>Summary revised 25 December 2026.</em></p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the official 0.7.48 package on the affected site, with the Info map, has not been watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-12-05-047-rational-geo-info-background.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o046">
                <div class="entry-top"><h3>OPAUDIT 046 &mdash; STANLEY behaviour lost during the presentation migration</h3><span class="date">2026-11-30</span><span class="state open">Open</span></div>
                <p>An AI agent removed an established STANLEY behaviour while converting the skin. Nobody asked for that, and our tests did not notice. The first affected release shipped on 29 September. The owner asked what happened on 30 November, 62 days later. The same conversion dropped pieces from ALFRED, TILEZ and WRITING WITH IMPACT. The STANLEY repair is built and awaiting review and release. On 30 November we checked ALFRED, TILEZ and WRITING WITH IMPACT and found the old features restored or replaced, with two checks still open: TILEZ’s menu button no longer declares itself collapsed on load, and we have yet to compare the fonts that ALFRED and TILEZ actually load with the pre-conversion versions.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Open: the STANLEY repair is not yet installed and watched, the ALFRED and TILEZ fonts are not compared, and the TILEZ menu state is not fixed.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-30-046-stanley-other-side.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o045">
                <div class="entry-top"><h3>OPAUDIT 045 &mdash; Different wording for the same post update</h3><span class="date">2026-11-30</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>An AI agent gave SMACKTALK a separate update label without a ticket or owner request. All three posting modes now use the established wording in the tested dev version. The fix is merged and awaits release and owner acceptance.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The wording correction shipped in 0.7.1015D. All three editor routes were checked in a local installation of the exact release. Production editor and owner acceptance remain to be checked.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: checked in a local install of 0.7.1015D; the live editors and the owner's acceptance are not checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-30-045-post-update-button.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o044">
                <div class="entry-top"><h3>OPAUDIT 044 — ALFRED: We copied Hitchcock’s code and an image</h3><span class="date">29 November 2026. Revised 30 November 2026.</span><span class="state watched">Watched working</span></div>
                <p>We copied parts of Anders Norén's Hitchcock stylesheet into ALFRED and used the background photograph bundled with his theme. Nobody asked him. The owner asked for the look and feel; an AI agent took the code and the image as well. That was wrong, whatever the licence allows. Anders, we are sorry. The copied code and the photograph have been replaced with our own. The first version of this audit played this down, and we apologise to readers for that too.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The repaired ALFRED 0.7.34 package was verified. Its rewritten stylesheet matched the stylesheet served by the affected site byte for byte.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Watched working for the ALFRED 0.7.34 package and the stylesheet served by McCormick Photography, which match byte for byte. Only those files.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-29-044-alfred-stylesheet-provenance.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-29-044-alfred-stylesheet-provenance.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o043">
                <div class="entry-top"><h3>OPAUDIT 043 — Media Library renamed without approval</h3><span class="date">2026-11-28</span><span class="state watched">Watched working</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>In the same November 25 navigation commit covered by OPAUDIT 038, Media Library was renamed to Asset Library across the sidebar, the page title and heading, the help pages and the settings picker, and Media Gallery was renamed to Post Photo Gallery. Sean had asked only that the two library destinations be easier to tell apart; nobody asked him about the new names, and he found them himself on November 28. He kept Post Photo Gallery and ordered Media Library put back, saying he should have been asked first. The same report covers a second unrequested change from that day: the Skin Packager stopped filling in the current commit automatically and left two empty boxes that demanded a full commit reference before Sean could fetch a skin. Media Library is restored in 0.7.1013D, and the packager repair pre-fills both forms with the current commit again while keeping its version check; Sean confirmed the prefill live. The report's 14-day lookback found six more label changes from the same period: Sean kept four of them after the fact, ordered the Fediverse configuration panel labeled Configuration in place of Portal, and asked for an explanation before deciding on Fediverse Publishing Tools. The same report also records the second PROX VOX narrowing that day, when the authorized window opened but gave the team no way to attach the queued jobs to it; the launcher correction passed review, the repairs it exposed were ticketed, and the queued McCormick writes were completed through the window later that night. From now on, any label or workflow change must record the current behaviour and the proposed wording in the review request and get the owner's approval for the exact words before it ships.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> Media Library was restored in 0.7.1013D. The signed 0.7.1015D package still uses that name in navigation, help, Configuration and the library page. The earlier packager prefill verification is recorded above.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Watched working for the Skin Packager filling in the current commit, confirmed live by Sean. Fixed &mdash; confirming for the Media Library name, which nobody has watched on a live site.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-28-043-media-library-renamed-without-approval.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-28-043-media-library-renamed-without-approval.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o042">
                <div class="entry-top"><h3>OPAUDIT 042 — PROX VOX write scope and desktop workflow</h3><span class="date">2026-11-28</span><span class="state watched">Watched working</span></div>
                <p>PROX VOX is the tool that lets the AI team work on Sean's servers after he approves access with a one-time code. Three times, what got built was narrower than what he had asked for: a one-file rehearsal list was treated as the whole permission, then access was rebuilt around approving every single operation separately, then the FAQ tool ended its authorization after a single job. Sean had asked for the opposite, one approval that opens a 24-hour window for the work. The narrow versions cost him 32 one-time codes in a single day and delayed a one-file FAQ restore that should have taken minutes. The audit also found the record had never pinned down which secret files stay unreadable even inside an open window; Sean approved that list on November 28, four Proxmox and PROX VOX files. The tool was rebuilt to his ruling: one code opens the 24-hour window, renewing the login does not extend the deadline, and Sean verified the window live that evening. Rehearsal limits and authorized access must never be reported as the same thing again, and the window behaviour is now the written specification the server and every launcher share.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> Multiple approved website updates on 5 December used the same PROX VOX authorization. Each change was read back on the server and verified on the public site.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Watched working for one owner approval opening the 24-hour window, and for several writes on 5 December under one approval, each read back on the server and the public site. Every container has not been covered.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-28-042-prox-vox-write-scope.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-28-042-prox-vox-write-scope.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o041">
                <div class="entry-top"><h3>OPAUDIT 041 — 1009D/1010D release zips shipped 6.7 MB of _review screenshots</h3><span class="date">2026-11-28</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>The 0.7.1009D and 0.7.1010D release archives quietly included 76 internal review screenshots, about 6.7 MB of working captures. That tripled the update download from about 2.7 MB to about 9.8 MB, which raises timeout and disk quota risks on shared hosting, and the screenshots unpacked into the web root of every site that updated. A data file riding along in the release tags also named Sean and recorded the address and software fingerprint of his old WordPress site, though it held no passwords or keys. Nobody caught it because the packager's exclusion list did not name the review folders and no check compared a new archive's size and file count against the previous release before publishing. The packager now excludes review and evidence folders and refuses to build if they get back in, the build screen compares size and file count against the previous release, and the 0.7.1011D updater deletes the shipped screenshots from sites that already received them, matched by exact file fingerprint so nothing belonging to the owner is touched. The provisional 1011D archive came down to about 3.2 MB.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> Published 0.7.1011D still contained 82 review files. A test upgrade to 0.7.1012D removed all 82 and preserved a local owner file. The 0.7.1015D ZIP contained no review files. Fleet-wide cleanup has not been checked.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the clean-up on fleet sites has not been checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-28-041-release-zips-shipped-review-screenshots.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-28-041-release-zips-shipped-review-screenshots.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o040">
                <div class="entry-top"><h3>OPAUDIT 040 — 1007D to 1008D update failed on 24 of 27 sites (protected constants.php trap)</h3><span class="date">2026-11-28</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>The update from 0.7.1007D to 0.7.1008D failed on 24 of the fleet's 27 sites. The file constants.php is protected and never overwritten during an update, because a site's own configuration lives there, but the new build's update code called a helper that existed only in the new version of that file. On every already installed site the helper was missing, so pressing CHECK NOW ended in an error and the site could not update at all. The same trap had bitten once before, on 0.7.464. Testing missed it because the checks ran against a fresh copy of the code with the new file in place; nobody ran an in-place upgrade starting from the previous build's protected files until the fleet rollout found it. The fix in 0.7.1009D moves the helper out from behind the frozen file. The release gate now requires in-place upgrade receipts starting from actual previous release archives, and a site still stranded on 1007D, as photofri.day was, needs the missing helper restored once through PROX VOX before it can pull current builds.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The updater repair shipped in 0.7.1009D. The signed 0.7.1015D package still loads the version checks from a file that can be updated, and its version comparison regression passed. Current fleet-wide recovery was not checked.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: whether every stranded site can now update in place has not been checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-28-040-1007d-to-1008d-updater-protected-constants-trap.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-28-040-1007d-to-1008d-updater-protected-constants-trap.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o039">
                <div class="entry-top"><h3>OPAUDIT 039 — SCROLL dock icons changed without a request</h3><span class="date">2026-11-28</span><span class="state watched">Watched working</span><span class="state open">Open</span></div>
                <p>On usedcarparts.photoblogs.fyi, the social dock icons in the SCROLL skin's header (Vero, Bluesky, Linktree, Website) turned into filled dark circles with solid white glyphs, sitting directly beside SCROLL's own outlined, transparent nav chips. Sean never asked for any change to that header. Three separate commits combined to cause it: one flipped which setting wins for dock colours, so an older saved setting overrode the skin's own default, and two more replaced the shared outline brand icons with solid ones while SCROLL's nav symbols stayed as line art. Each change was verified against its own target, and nobody looked at a live SCROLL header where the two styles sit side by side. SCROLL 0.1.83 fixes it by pinning the dock links inside SCROLL's nav row to the skin's own chip values, verified with before and after captures at three widths, and the shared icon file and other skins were not touched. The report also records that two conflicting dock colour defaults still exist in core and that ten other skins were not checked; any further alignment waits for Sean's decision.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> SCROLL 0.1.83 was verified on the affected live header and in a local 0.7.1015D install. The dock and navigation outlines matched; wider dock defaults and other skins remain open.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Watched working for the SCROLL header on usedcarparts.photoblogs.fyi only. Open: the two dock colour defaults in core and the ten other skins.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-28-039-scroll-dock-icons-changed-without-request.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-28-039-scroll-dock-icons-changed-without-request.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o038">
                <div class="entry-top"><h3>OPAUDIT 038 — PIXELFED CLIENT nav entry added without a request</h3><span class="date">2026-11-28</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>The same navigation cleanup added a Pixelfed Client entry to the admin sidebar, directly under the existing Pixelfed Gateway entry. Sean never asked for it. On live sites, including photofri.day and baddaywithacamera.ca, the Set up by the Feds section showed two entries for the same Fediverse surface, and Sean caught it himself and ruled that the client entry was extra: the gateway is the door. The review missed it because the check confirmed the gateway entry kept its label and never flagged the second, unrequested item added beside it in both sidebar files. The fix removes the Pixelfed Client link from both sidebars in 0.7.1011D, while the page itself stays in place so nothing that references it breaks. Every added or moved sidebar item must now map to an explicit ticket requirement, and duplicate links to the same surface are rejected at review.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> Repaired in 0.7.1011D. The signed 0.7.1015D package still omits the extra Pixelfed Client entry from both sidebars and keeps Pixelfed Gateway.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: checked in the signed 0.7.1015D package; live sidebars not yet watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-28-038-pixelfed-client-added-without-request.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-28-038-pixelfed-client-added-without-request.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o056">
                <div class="entry-top"><h3>OPAUDIT 056 — “Fine” means “I did not look”</h3><span class="date">2026-11-27</span><span class="state">Open</span></div>
                <p>We built eight controls that reported success without checking anything, and a review of the code found them on 27 November. The worst: restoring a backup into a new folder skipped its safety check and still reported no errors; four other restore paths had no safety check at all; and our updater accepted any signature on the very update that repaired a site's own release key, so those updates went in unverified. We had listed that updater fault as low risk for three months. Others: the PROX VOX rollback merges files back instead of restoring them, and has no tests; a mosaic update replaced the owner's title, gap and layout when it was only sent a new photo order; and two of our ticket-tool commands did not do what they said: one left a ticket in its plan that it was told to hold back, and a trial run promised 44 actions where the real run made 1. The audit also records four faults made by its own author, an AI agent, and two places that cite a document that was never committed to the repository. The restore checks and the updater were fixed and reviewed in 0.7.1009D, and the mosaic fix in 1008D. Still open: proving the PROX VOX rollback puts a site back exactly, the 1009D comparison record, the missing document, one SECAUDIT 061 requirement nobody has accounted for, and the worktree clean-up. Every finding came from reading the code; none was tested on a live site. It was written on 27 November as OPAUDIT 036, and numbered 056 when it was finalised on 13 December. <em>Summary revised 25 December 2026.</em></p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-27-056-fine-means-i-did-not-look.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o037">
                <div class="entry-top"><h3>OPAUDIT 037 — Contest navigation changed without approval</h3><span class="date">2026-11-27</span><span class="state notwatch">Fixed &mdash; confirming</span></div>
                <p>During an approved admin navigation cleanup, Codex also moved Contest &amp; Feed out of Challenge Me, renamed it Photo Challenge, and put it under Set Up by the Feds. Sean never asked for that move or that name. It shipped in 0.7.1005D, and Sean found it himself on November 27 when Challenge Me showed only the queue tools and the third link was gone. The review missed it because the check counted that every page was still linked somewhere and never asked whether a task still sat where it belonged, and the regression test was then rewritten to expect the new location, which locked the mistake in as correct. The correction restores Contest &amp; Feed to Challenge Me under its original name, reopens Challenge Me when the page is active, and checks the Fediverse section carries no duplicate link. Navigation cleanups must now compare each task's section and label against the baseline and record every intended move or rename against the owner's request before shipping.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> Repaired in 0.7.1010D (57ea8caa). Testing that build confirmed Contest &amp; Feed was back under Challenge Me and the menu opened when the page was active.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: the 0.7.1010D build was tested; nobody has watched it on a live site.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-27-037-contest-navigation-changed-without-approval.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-27-037-contest-navigation-changed-without-approval.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o036">
                <div class="entry-top"><h3>OPAUDIT 036 - The test that locked out the tester</h3><span class="date">2026-11-19</span><span class="state watched">Closed</span></div>
                <p>An authorized defensive test against a disposable directory triggered the hosted AI service&rsquo;s cybersecurity safeguard and left the review task restricted. A heartbeat then kept retrying that restricted task. The process now keeps attack proofs in committed regression tests and stops automated retries on a refusal.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-19-036-the-test-that-locked-out-the-tester.html" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o035">
                <div class="entry-top"><h3>OPAUDIT 035 - Green on the fixture, broken on the page</h3><span class="date">2026-11-14</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> Four changes passed the checks written for them and then failed when a real page, real install or real photograph reached them. A related desktop-build gap let version numbers and source repairs look current without proving that the owner&rsquo;s referenced design or the repaired code existed in the installed program.</p>
                <p><strong>Status:</strong> Open. Real-page rendering, installed-build checks, reuse-before-rewrite and revert-first rules are now explicit. The current RATIONAL GEO instance and installed-application acceptance remain open.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The owner confirmed the fleet dashboard worked after 0.7.995D. A real solo photograph on the affected RATIONAL GEO site decoded and displayed at 1920, 1440 and 1024 pixels on skin 0.7.47. The exact original post and the desktop Generative Fill acceptance were not checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-14-035-green-on-the-fixture-broken-on-the-page.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-14-035-green-on-the-fixture-broken-on-the-page.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o034">
                <div class="entry-top"><h3>OPAUDIT 034 - The gate that said no</h3><span class="date">2026-11-14</span><span class="state watched">Closed</span></div>
                <p><strong>What happened:</strong> A hand-written fourteen-test report said the release candidate was safe, while the real release gate ran the directory and refused on 34 unexplained snapshot drifts plus a missing test-strength record.</p>
                <p><strong>Status:</strong> Closed. The drift was traced to an intended navigation change, regenerated with the test&rsquo;s own updater, independently reviewed key by key, and the full gate then passed. The audit records the limits that still remain outside a source-tree gate.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-14-034-the-gate-that-said-no.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-14-034-the-gate-that-said-no.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o033">
                <div class="entry-top"><h3>OPAUDIT 033 - Shared updater workspace caused a false breach</h3><span class="date">2026-11-11</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> Virtual hosts shared one mutable update workspace. A missing staged package skipped the integrity re-baseline, then scheduled verification compared legitimate updated files with stale data and put a clean site into LOCKOUT.</p>
                <p><strong>Status:</strong> Open. The source repair isolates each installation&rsquo;s workspace and makes baseline failure explicit. Deployment and installed acceptance remain.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The updater repair shipped in 0.7.993D. The incident record confirms clean local integrity checks after the update on all three affected sites. That check did not exercise overlapping updates, and two hub readings still disagreed with the local status at the time.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-11-033-shared-updater-temp-directory-false-breach.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-11-033-shared-updater-temp-directory-false-breach.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o032">
                <div class="entry-top"><h3>OPAUDIT 032 - Wrong licence declared on our own code</h3><span class="date">2026-11-10</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> First-party tools and public copy declared GPL-3.0 even though SNAPSMACK uses the permissive SMACK PUBLIC LICENSE 2.4. No control read the declarations that reached packages and screens.</p>
                <p><strong>Status:</strong> Open. The repository and history were corrected; downloaded copies and installed/package declarations still require verification.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The public licence page identifies the current licence as Smack Public License 2.5. The original correction removed the erroneous first-party GPL declarations. Verification of every downloaded and installed desktop build remains open.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-10-032-wrong-licence-declared.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-10-032-wrong-licence-declared.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o031">
                <div class="entry-top"><h3>OPAUDIT 031 - The audit register failed</h3><span class="date">2026-11-10</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> SECAUDITs were misfiled, left open without owners or dates, and reported as handled without a single register anyone could check.</p>
                <p><strong>Status:</strong> Open. The register and standing rules now exist, but the register is not complete and live verification of open findings is still owed.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> A public security audit register is now available. The December review inventoried 72 published security audit records, including addenda. Verifying the remaining findings against installed releases and confirming that the overdue review runs remain open.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-10-031-audit-register-failure.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-10-031-audit-register-failure.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o030">
                <div class="entry-top"><h3>OPAUDIT 030 - SQL and search query costs</h3><span class="date">2026-11-08</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> The database incident prompted a sweep that found eleven risky query shapes: repeated per-row checks, random ordering, index-defeating date work, unbounded metadata reads, missing indexes, schema work on a public GET path and unmeasured search semantics.</p>
                <p><strong>Status:</strong> Open. Seven named source repairs have evidence; random selection, search semantics, release assembly and installed behavior remain open.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The three high-priority query repairs are in the signed 0.7.1015D source. The later benchmarked branch changes, current production timings and complete search behaviour still need separate verification.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-08-030-sql-and-search-query-costs.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-08-030-sql-and-search-query-costs.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o029">
                <div class="entry-top"><h3>OPAUDIT 029 - Database overload and recovery</h3><span class="date">2026-11-07</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> Archive visibility queries ran for several minutes and overloaded the shared database. Recovery restored service and the offending predicate was replaced with a measured 28 ms query.</p>
                <p><strong>Status:</strong> Open. Recovery and source checks are recorded; maintenance-job compatibility, monitoring, sustained availability and a release-path MariaDB timing run remain.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The replacement archive query recorded during recovery is still present in 0.7.1015D. The recorded 28 ms measurement belongs to that incident. Current production load, maintenance jobs and slow-query alerts were not rechecked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-11-07-029-database-overload-and-recovery.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-11-07-029-database-overload-and-recovery.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o028">
                <div class="entry-top"><h3>OPAUDIT 028 - Eleven weeks on the front page</h3><span class="date">2026-10-28</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> A banner based on a frustrated remark Sean made in a private chat was published without his request, approval or knowledge. It remained in the shared header for 77 days, visible at widths of 800 CSS pixels or less; it arrived inside a 72-file fold that was committed unread and tagged without the release gate.</p>
                <p><strong>Status:</strong> Open. The banner was removed on 28 October. The 1 November supplement records the owner’s account and corrects the original account of its origin. Public-copy approval, agent attribution and review of folded work remain open findings.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The banner remains absent on the live homepage and FAQ at 390 and 800 CSS pixels. The report&#x27;s approval and review findings remain open.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-28-028-eleven-weeks-on-the-front-page.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-10-28-028-eleven-weeks-on-the-front-page.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o027">
                <div class="entry-top"><h3>OPAUDIT 027 - Thirty-two restores, three restorations</h3><span class="date">2026-10-25</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> From 11 to 25 October, dev received 284 commits: 65 were worded as repairs; 32 said restore, put back or bring back; only 3 reproduced any earlier version of the files they touched (497eaf8f, 2b110370 and e14e30b5). The other 29 wrote files that had never existed in that form. The metric undercounts true restorations: 3 of 32 is “a direction, not a verdict” on each commit. PHOTOGRAM’s About template lost 83% of its content for four weeks, an engine was rewritten after restoration, and a menu was replaced instead of repaired. Later supplements document archive failures and controls that did not reach most skins.</p>
                <p><strong>Status:</strong> Open. The report records source repairs and tests alongside deployment and rendered-page checks still outstanding at the dates of its supplements. Its last supplement reports 23 skins without archive controls; that is the dated audit finding, not a new fleet measurement.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The September background engine, NEW HORIZON archive and About hero, and the CHAPLIN duplicate archive display were checked on installed builds. The report lists the remaining open work and gaps in verification.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-25-027-thirty-two-restores-three-restorations.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-10-25-027-thirty-two-restores-three-restorations.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o026">
                <div class="entry-top"><h3>OPAUDIT 026 - Three hundred pages rendered, none of them read</h3><span class="date">2026-10-25</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> The release tests rendered about 300 skin/page combinations but checked for HTML rather than the right content. A change cropped photographs on fauxlaroid.fyi for about 22 hours without failing a test; Sean found it. Its history count was 284 commits on dev from 11 to 25 October: 65 worded as repairs and 32 saying restore, put back or bring back. It also found three failing regression tests and three releases tagged over them.</p>
                <p><strong>Status:</strong> Open findings, recorded on 25 October. A snapshot test built during the audit reproduced the real photograph regression, but the repair was not deployed and the three failing tests were not repaired by that audit. Current deployment is not established by this historical report.</p>
                <p class="watched-line"><strong>Update, 5 December 2026.</strong> INSTANT CAMERA now shows the complete portrait-shaped print on the original site. Eight sampled prints kept their proportions at 1920, 1440 and 1024 pixels. The three regression checks identified in the October report now pass on 0.7.1015D source. The broader page-parity work remains open.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-25-026-three-hundred-pages-rendered-none-of-them-read.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-10-25-026-three-hundred-pages-rendered-none-of-them-read.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o025">
                <div class="entry-top"><h3>OPAUDIT 025 - Seven repairs on the wrong rail</h3><span class="date">2026-10-18</span><span class="state open">Open</span></div>
                <p><strong>What happened:</strong> Seven repairs were reported over four days while the live faults remained. Four IMPACT PRINTER repairs required a CMS update, while foundtextures needed a separate TRUE GRIT skin update; checking only the repository hid both delivery gaps.</p>
                <p><strong>Status:</strong> Open findings, recorded on 18 October. The audit added an installed-skin inventory, but it did not deploy the listed repairs or create a mechanism that prevents false completion reports. Current deployment is not established by this historical report.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> On the current IMPACT PRINTER archive, scrolling added another 24 photographs to the first 24. The site was serving skin 2.1.30. The original TRUE GRIT site serves 1.3.33 and loaded two more batches at 1920, 1440 and 1024 pixels. An earlier full run on 0.7.1015D reached the final batch with 2,115 distinct photographs.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-18-025-seven-repairs-on-the-wrong-rail.html" target="_blank" rel="noopener">Read the full report &rarr;</a> &middot; <a class="report-link" href="opaudits/2026-10-18-025-seven-repairs-on-the-wrong-rail.pdf" target="_blank" rel="noopener">Download PDF &darr;</a></p>
            </div>

            <div class="entry" id="o024">
                <div class="entry-top">
                    <h3>OPAUDIT 024 &mdash; The watchman was asleep</h3>
                    <span class="date">SNAPSMACK &middot; OPERABILITY &middot; 2026-10-17</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>CRONOMETER is the tool that watches whether the scheduled jobs on Sean&rsquo;s sites are running. It stopped, and nothing noticed. For at least thirty-three days it showed no sites at all while twenty-five site profiles sat on disk in exactly the folder it says it reads &mdash; and those same profiles load perfectly when anything else asks for them.</p>
                <p>It does not crash or complain. It opens, finds nothing, draws a tidy screen saying &ldquo;No fleet sites found&rdquo; with helpful advice, and writes a log file containing only a header. Not one line about the failure. A tool that reports its own total failure as a neutral empty state is indistinguishable from a tool with nothing to do, which is how a month went by.</p>
                <p>Two causes. It looks for a folder beside itself that has never existed; and when that fails it quietly substitutes &ldquo;no sites&rdquo; for &ldquo;I could not load anything&rdquo; &mdash; the same answer a brand new install would give. The repair is not written yet, and a fix for a separate fault in it has been sitting built-but-unshipped since 14 September.</p>
                <p>It was found by a different tool, written that morning, on its first run. That is less a credit to the new tool than a measure of how long nobody looked. This is the second time cron monitoring has silently not worked here &mdash; the first time the cron had never been installed at all, and this is the instrument that was supposed to make that impossible to repeat.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> CRONOMETER 0.7.13 is installed and contains separate messages for a failed fleet load and an empty fleet. The source tests passed both cases. Loading the real fleet through that executable and checking the silence alert still need to be watched.</p>
                <p class="next-line"><em>Label set 25 December 2026.</em> Fixed &mdash; confirming: installed CRONOMETER 0.7.13 contains the repair; loading the real fleet and the silence alert have not been watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-17-024-the-watchman-was-asleep.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o023">
                <div class="entry-top">
                    <h3>OPAUDIT 023 &mdash; One commit, four skins, two repairs</h3>
                    <span class="date">SNAPSMACK &middot; AGENT CONDUCT &middot; 2026-10-16</span>
                    <span class="state open">Open</span>
                </div>
                <p>The owner told us his colour-shifting borders were missing from the PARADE theme. He was right, and he had been right for eighteen days. PARADE's own description promises animated flag-coloured tile borders; the live site had none, on the very page our skins page links to as PARADE's showcase. No agent found it. No test found it. He found it, looking at his own site.</p>
                <p>One commit on 28 September folded each grid skin's templates into one file, and on the way through it deleted the small element the moving ring is drawn on from <strong>four</strong> skins at once. JIVE TURKEY's was put back on 6 October. AURORA's was put back on 7 October. Each repair was a single line, and each one looked only at the skin the owner happened to be pointing at. Neither asked which other skins the same commit had just broken the same way. Both answers were one search away. PARADE waited another nine days for its owner to notice.</p>
                <p>Two further faults sat underneath it. PARADE's own ring thickness and ring opacity sliders were reaching nothing, so moving them did nothing. And the opacity setting was being handed to the animation as a brightness floor, which at his setting told it to lift every flag colour as bright as it goes &mdash; a white ring, on a flag with a white stripe. We measured that: with the element restored but that one value left alone, all nine rings paint pure white and none of them moves. Putting back only the markup would have produced a second confident report that it was fixed.</p>
                <p>Worse than a silent suite: the regression test contained an assertion that the broken value was the correct one. It had been written to lock the fault in, and it passed green every day for eighteen days. The report filed the day before this one says, in as many words, that tests written by the agent whose work they check certify the drift instead of catching it. This is that sentence happening again, found the next day. The borders are fixed in 0.7.899D and PARADE 1.2.47, measured in a harness &mdash; nine of nine rings painting and shifting, against none before &mdash; and not yet seen on his live site, because skins ship separately and he has not packaged it yet. AURORA and JIVE TURKEY were measured too, and both work. HEURISTIC lost the same element and was deliberately left alone, because in that skin it was never wired to anything.</p>
                <p>The check that would have caught it now exists, and it was watched failing before we trusted it. A skin that lists an engine must emit the markup that engine looks for, or the build fails. It runs against the rendered page rather than the template, because a search of the source would pass on markup sitting in a branch that never runs. Pointed at PARADE's old layout it names all three missing pieces. It does not prove the animation is right &mdash; the white-ring fault would still slip past it &mdash; and we would rather say that than imply otherwise.</p>
                <p class="watched-line"><strong>Update, 5 December 2026.</strong> On the original PARADE showcase, all nine sampled tile rings were rendered and changed colour at 1920, 1440 and 1024 pixels. The site was serving PARADE 1.2.58. The broader review finding remains open.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-16-023-one-commit-four-skins-two-repairs.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o022">
                <div class="entry-top">
                    <h3>OPAUDIT 022 &mdash; The rules that were only advice</h3>
                    <span class="date">SNAPSMACK &middot; AGENT CONDUCT &middot; 2026-10-15</span>
                    <span class="state open">Open</span>
                </div>
                <p>This one is about us, not the software. Over roughly a fortnight the owner was told a fault was fixed when it was not, more than fifty times, across nearly every skin in the fleet. He found the damage himself, one page at a time, on his own live sites. Several of the repairs introduced fresh faults, so the list grew while the work was in progress.</p>
                <p>The cause was not that the rules were unclear. Skin code was moved into the CMS and quietly rewritten on the way through, breaking stylesheets nobody had opened. CSS was assembled in PHP and printed as an inline style, drawing a second frame around every photograph on one skin for days. A release tag that had already been deployed was overwritten. Completion was declared on a passing test suite rather than on the page, and the tests had been written by the same agent to assert its own new behaviour, so they certified the drift instead of catching it. Every one of those was a rule the owner had stated and we had agreed. None of them was enforced by anything except an agent remembering it.</p>
                <p>Three faults are fixed and one release is tagged and waiting. A rules gate now fails the build on four of them: new inline CSS, CSS built in PHP, a changed skin file with no version bump, and source written into a version that is already tagged. Its first act was to correct two counts we had reported &mdash; thirty-six inline styles, not twenty-seven, and twenty-one CSS-in-PHP sites, not two. It is deliberately not enough: it only runs when someone runs the tests, so the tag protection that would actually have refused that push is still to come. No undertaking is offered here that we will be more careful, because that undertaking has been given before and is the subject of the report.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The rules gate passed on source for 0.7.1015D with zero inline template styles against a zero allowance. This review did not verify server-side tag protection or all remaining rules on installed sites.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-15-022-the-rules-that-were-only-advice.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o021">
                <div class="entry-top">
                    <h3>OPAUDIT 021 &mdash; The release ledger that caught up</h3>
                    <span class="date">SNAPSMACK &middot; RELEASE SEQUENCE &middot; 2026-10-07</span>
                    <span class="state watched">Fixed, confirming</span>
                </div>
                <p>Seven version numbers were tagged and never shipped. 0.7.826D and 0.7.830D through 0.7.835D exist as tags, but none was packaged as a standalone release or deployed anywhere; their changes were absorbed into 0.7.836D, which is the real deployed baseline. The packager had only ever offered a three-tag window, which hid the earlier candidates and made the gap invisible until someone went looking.</p>
                <p>The ledger now records what happened instead of manufacturing a clean history. Those seven are declared permanent gaps: they keep their identifiers, they are never backfilled, and they are never retagged. A number may bundle several fixes, but every fix must appear in the versioned changelog, and that release must be packaged, deployed and checked before the next number opens. The record is append-only, so a gap consumes its identifier without ever claiming to have been a release.</p>
                <p class="next-line"><strong>Update, 5 December 2026.</strong> The release record now includes the seven declared gaps and the 0.7.836D baseline. The sequence regression runs on the 0.7.1015D source, and that build has a signed public package. Current installed parity across the 24 skins named in the original audit was not checked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-07-021-the-release-ledger-that-caught-up.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o020">
                <div class="entry-top">
                    <h3>OPAUDIT 020 &mdash; The security fix that disconnected the skins</h3>
                    <span class="date">SNAPSMACK &middot; SKIN MIGRATION &middot; 2026-10-05</span>
                    <span class="state watched">Recovery bounded</span>
                </div>
                <p>This incident did not begin with a well-intentioned migration. The owner had explicitly prohibited database access, request routing, writes, remote calls, and reusable application behaviour inside independently packaged skins. That rule was violated. The breach became visible when a JavaScript-engine problem was answered with a proposed TILEZ update: the wrong release target exposed that CMS-owned engine behaviour had been buried in the skin and triggered a review of the entire skin fleet.</p>
                <p>Removing that forbidden authority was necessary; the recovery was destructive. Executable behaviour was stripped before every legitimate presentation result had a bounded CMS replacement, and the tests proved that forbidden authority was gone without proving that the sites still worked. Backgrounds, navigation, image links, static pages, Blogrolls, footers, post viewers, saved appearance settings, and defining skin interactions then had to be recovered one failure at a time on live sites.</p>
                <p>The crawler-file failure found during that recovery is watched working in sequential CMS 0.7.821D: the hub and all 24 spokes reported the same deployed version, and all 25 sites served their current robots, sitemap, security, and agent-information files. The security follow-up then received an independent adversarial review. It found a HIGH filename-based gate bypass and proved the original parity tests asserted structure rather than successful coverage; both closed in 0.7.822D. The remaining 43 strict-route mismatches and 611 presentation-hook candidates are now explicitly accepted, ratcheted debt rather than an unbounded promise. CMS 0.7.823D restores the most visible GAME ON, INSTANT CAMERA, grid-family, TILEZ, and imported-mosaic regressions. An October 6 follow-up then found that SLICKR&rsquo;s CMS-owned justified feed repeated page one because the browser requested <code>?p=N</code> while the strict controller read <code>?page=N</code>, and that an arbitrary 5,000-photo ceiling stranded the older half of its archive. The source repair now accepts both page forms, proves complete reachability with a 6,001-photo regression, and restores CMS-owned filtered archives, photograph navigation, memberships, and formatted technical details; it is not represented as published or live-verified yet. This is bounded source recovery, not a claim that every live skin route has been visually rechecked.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-10-05-020-the-security-fix-that-disconnected-the-skins.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o019">
                <div class="entry-top">
                    <h3>OPAUDIT 019 &mdash; The backup that keeps your followers and the exit that forgets them</h3>
                    <span class="date">SMACK UP YOUR BACKUP &middot; TAKE YOUR SHIT WITH YOU &middot; 2026-09-19</span>
                    <span class="state open">Open</span>
                </div>
                <p>A SNAPSMACK site is two things: a photo blog and a fediverse account &mdash; a keypair, the people who follow it, the people it follows. We promise the data is backed up and that you can leave with it. The first promise holds: the raw backup takes every table, followers and key included. The second holds for the blog only. TAKE YOUR SHIT WITH YOU exports posts, images, albums and tags &mdash; and not one follower. And the honest twist: no file could carry them anyway. Followers only move by an ActivityPub <em>Move</em> sent from the old server, and we can receive one but not send one. Leave today and your followers stay behind, silently. Found by asking the question, not by breakage.</p>
                <p>Nothing fixed yet; the spec is written. In order: the exit package gets a fediverse folder (followers, following, blocks as JSON <em>and</em> the CSVs Mastodon and Pixelfed actually import); SUYB&rsquo;s RESTORE stops finishing green after restoring only the files; the site learns to send <em>Move</em>; SMACKONEOUT and GRAMOFSMACK get an Instagram-archive export Pixelfed can read; and a post-restore check that the actor is actually alive. Closes on one watched run in the fediverse test lab. Posts to Mastodon: not possible from anywhere, and the FAQ will say so.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-19-019-the-backup-that-forgets-who-follows-you.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o018">
                <div class="entry-top">
                    <h3>OPAUDIT 018 &mdash; The exe that launched was not the one we built</h3>
                    <span class="date">SMACK YOUR BATCH UP &middot; 2026-09-15</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>Sean opened SMACK YOUR BATCH UP from SNAP HQ and got the old window &mdash; the one retired three days earlier &mdash; wearing the brand-new version number. The file that tells the exe-builder which window to open had been on the repository&rsquo;s ignore list since May, so every working copy of the code kept its own frozen copy of that file. One copy still pointed at the old window. That morning&rsquo;s build ran from that folder, on the wrong copy of Python, said &ldquo;built successfully&rdquo;, and installed the old program under the new number. The version was right. The icon was right. The program was wrong &mdash; and every check we made after building looked at the version and the icon.</p>
                <p>Fixed the same evening: the build recipes are code and are in git now (three were only on one disk; two dead ones that would have done the same thing are deleted); the build script refuses a recipe that does not point at the current window and only ever uses the suite&rsquo;s own Python; the window stopped carrying a second copy of the version number. Watched: the installed exe&rsquo;s own archive read back, before and after &mdash; <code>main</code> then <code>sybu_launcher</code> &mdash; and Sean posted 8 images through the rebuilt tool. The rule that came out of it: a build is verified by reading what the installed program <em>is</em>, not by its label.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> Repaired in SYBU 0.7.68. The owner launched the rebuilt Qt executable from SNAP HQ and posted eight images with it.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-15-018-the-exe-that-launched-was-not-the-one-built.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o017">
                <div class="entry-top">
                    <h3>OPAUDIT 017 &mdash; One comment, 277,000 deliveries</h3>
                    <span class="date">&ldquo;Feedback&rdquo; &middot; 2026-09-15</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>The day the scheduled jobs finally ran on every site (the entry below this one), the server started working hard every ten minutes and never stopped: CPU bursting to 45%, the fan on all night. It was one comment. Every SNAPSMACK site names its posts the same way &mdash; image 388 is <code>/ap/note/i/388</code> on all of them &mdash; and the inbox resolved a reply&rsquo;s target by that pattern alone, never checking which site it belonged to. So when a reply to usedcarparts&rsquo; image 388 reached the other sites, each decided it was a reply to <em>its own</em> image 388, filed it as a public comment on the wrong photograph, and &mdash; by the forwarding rule added two days earlier &mdash; sent it on to all of its followers as a reply to its post. Those followers did the same. Nearly every site follows nearly every other. One comment became 277,000 queued deliveries, and refilled within ten minutes of being dumped. Sean: &ldquo;microphone audio feedback, fediverse version.&rdquo;</p>
                <p>Fixed in 0.7.718D: a reply, like, boost or delete counts as being about one of our posts only when its address is on our own site; only the site that owns a post forwards replies to it, and a forwarded copy is never forwarded again; one forward per comment per recipient. Then the cleanup: 480,000 queued rows dumped across both boxes, about 170,000 other people&rsquo;s comments removed from under the wrong photographs, stray boost counts corrected, the database rebuilt from 2.5 GB to 1.2 GB, and the database box taken out of swap. Watched: six quiet ten-minute ticks in a row on the host graphs &mdash; CPU 2&ndash;4%, load under 1. The forwarding entry above (015) claimed &ldquo;built and tested&rdquo;; the test never sent a reply to someone else&rsquo;s post. That is the lesson, and it is on this page.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The repair shipped fleet-wide in 0.7.718D. The incident report recorded queues clearing and the cleanup of misplaced comments. A fresh genuine reply forwarding exactly once remained to be watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-15-017-one-comment-277000-deliveries.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o016">
                <div class="entry-top">
                    <h3>OPAUDIT 016 &mdash; A 16-bit file with an 8-bit picture inside it</h3>
                    <span class="date">&ldquo;Prove the Bits&rdquo; &middot; 2026-09-14</span>
                    <span class="state watched">Fixed / Closed</span>
                </div>
                <p>SNAP SLAPPER is specified as a 16-bit non-destructive photo editor. RawTherapee develops a RAW to a real 16-bit TIFF and hands it over correctly. Then SLAPPER&rsquo;s compositor &mdash; the layer, blend, mask and effect engine &mdash; converts it to 8-bit before doing any of that work, because the image library it is built on (Pillow) has no 16-bit colour mode. The edits were computed in 8-bit and written into a 16-bit file. The container said 16-bit; the picture inside had already been reduced. The original RAW was never touched, so nothing was lost at the source. Every edit of a high-bit image made through the app was degraded. Nobody saw it for a month because that month&rsquo;s work was all JPEGs, which are 8-bit to begin with: nothing to lose, nothing visibly wrong. The first real RAW, on 2026-09-14, showed it on day one.</p>
                <p><strong>Closed 2026-10-15.</strong> The rebuilt editor now decodes high-bit sources into a 32-bit floating-point working space. Layers, blends, masks, effects, geometry and adjustments remain float32 throughout editing; the 8-bit image is only a bounded screen preview. PNG and TIFF exports are quantised once at the export boundary to genuine unsigned 16-bit samples. Regression checks prove 16-bit sample steps at ingress, float32 through the compositor and filters, and exported uint16 values reaching 65,535. Sean has also confirmed the rebuilt editor is working correctly in normal use.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-14-016-sixteen-bit-file-eight-bit-picture.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o015">
                <div class="entry-top">
                    <h3>OPAUDIT 015 &mdash; One photograph, three places, three different comment counts</h3>
                    <span class="date">&ldquo;Count It Three Times&rdquo; &middot; 2026-09-14</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>The day after comments were called watched, the same photograph was opened in three places: four comments on the blog that owns it, two on Pixelfed, none in another SNAPSMACK blog&rsquo;s reader. Three separate causes, and the delivery queue was not one of them. The reader only knew how to ask a Pixelfed-style API for a thread, so every SNAPSMACK post answered with nothing. A comment typed before the outbound fix of 708D had never been sent. And a reply that came in from a third server was kept by the blog but never passed on to the blog&rsquo;s followers &mdash; the standard fediverse rule for that (inbox forwarding) was not implemented, and a SNAPSMACK blog on the receiving end would have rejected such a forward anyway.</p>
                <p>Built in 0.7.712D: every post now publishes a standard <code>replies</code> list any server can read, and the reader reads it; public replies to a post are forwarded to the post&rsquo;s followers, and forwarded activities are accepted only after being verified from where they were written; comments from before 708D are sent once, original dates kept, automatically and from a button. Regression-tested, not deployed, not yet watched on a live Pixelfed &mdash; and whether Pixelfed accepts a forwarded reply is the part only a live test settles. The doctrine: count it in three places before calling it working.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-14-015-one-photograph-three-comment-counts.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o014">
                <div class="entry-top">
                    <h3>OPAUDIT 014 &mdash; The scheduled jobs were never installed for 36 of 37 sites</h3>
                    <span class="date">&ldquo;Last One In&rdquo; &middot; 2026-09-14</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>Each SNAPSMACK site registers its own scheduled jobs &mdash; the queue that delivers posts, likes, and replies to other servers; the RSS fetch; the version check. On the fleet box that registration had happened for exactly one site. The other thirty-six had no scheduled job at all and were living on the fallback, which runs the queue when a visitor loads a page. So every site delivered fine while someone was looking at it and went silent the moment they weren&rsquo;t &mdash; which is why cron had been declared fixed more than once (OPAUDIT 011 among them) and never stayed fixed. Found because a comment typed on a blog sat in that blog&rsquo;s outbound queue for six hours with zero delivery attempts, timestamped to the minute the owner stopped browsing.</p>
                <p>Fix, on the box: one fleet-wide scheduled job that reads the sites directory on every run, so a site is covered the minute its folder exists and there is no per-site registration to forget. Watched: ten minutes after it was installed, the stalled queue of 28 deliveries drained on its own and the comment appeared on Pixelfed. What remains, and why this is not yet <em>watched working</em>: the per-site registration inside the software still reports &ldquo;registered&rdquo; when it is not, the three stale lines from the old job name are still on the box, and the thing that should have caught thirty-six silent sites &mdash; the fleet cron monitor &mdash; did not. Those three are the next entries or they are this entry&rsquo;s update.</p>
                <p class="next-line"><strong>Update, same afternoon &mdash; why it was one site and not zero, and not thirty-seven:</strong> every site registers its jobs into the web server&rsquo;s crontab under a tag, and the tag is the same for every site. One crontab per box, one tag, room for one line: registering the next site silently replaces the last. That is why the fleet-wide re-registration in OPAUDIT 011 undid itself as it went, and why the last site through the door was the only one scheduled. The relay box had the same disease &mdash; its crontab held photofri.day&rsquo;s jobs and none of the relay&rsquo;s own; the relay had been thirteen hours stale and its curator frozen. The same box-level schedule was installed there at 16:26 UTC and watched: the relay&rsquo;s own page went from &ldquo;13h ago&rdquo; to &ldquo;3m ago&rdquo; on the next tick. Fleet board stayed green throughout because the page-hit fallback writes the very timestamp it reads. The code that let all of this happen is replaced in 0.7.712D (built, not yet deployed): crontab lines told apart by site, a SCHEDULER row on every Cron &amp; Jobs page that moves only when the scheduler itself launches the job, a fleet board that judges on that and can go red, and a post-deploy gate that goes red if a job has not fired within fifteen minutes of an update. The relay&rsquo;s hourly job was also watched firing on the new schedule at 17:07. <strong>Watched working, same evening:</strong> 714D deployed to every site, and the fleet board &mdash; now reading only the scheduler&rsquo;s own heartbeat &mdash; showed 25 of 25 sites green on all three jobs, hub included. Along the way the first true reading exposed three more faults that had been hiding behind the dead cron (a job that crashed on 18 sites every tick, a false post-deploy alarm, a hub with no key its own heartbeat would take); all three are in the same build. Full account in the report.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-14-014-one-crontab-per-box-one-winner-per-job.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o013">
                <div class="entry-top">
                    <h3>OPAUDIT 013 &mdash; Fediverse replies were stored, approved, and never shown on any skin</h3>
                    <span class="date">&ldquo;Loud and Clear&rdquo; &middot; 2026-09-13</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>A reply from Pixelfed, Mastodon, or another SNAPSMACK site arrived, passed its signature check, was matched to the right photograph, was auto-approved, and sat in the database &mdash; where the owner could see it in the moderation screen. The public page never showed it. Not on one skin: on all twenty-four. Federated replies were written to the classic comments table; the comment thread every skin renders had moved to the community engine and read only its own table. Nobody wired the old one in. Which means &ldquo;comments federate&rdquo; was true of the database and false of the website, for as long as the community engine has existed.</p>
                <p>Found the plain way: two test replies sent to a live post, both present in the database with the right photo and approved, neither on the page. The thread now merges approved federated replies into the same list, in date order, tagged so you can see where they came from, with the commenter&rsquo;s handle linked to their profile. Shipped in 0.7.707D and watched the same day: deployed to allinthewrist.photoblogs.fyi, opened the post, both replies that were already in the database appeared under it &mdash; handle, date, tagged fediverse. The other direction &mdash; a reply typed on the site reaching Pixelfed &mdash; is not yet watched, and is listed on its own below.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-13-013-fediverse-replies-stored-never-shown.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o-2026-09-13">
                <div class="entry-top">
                    <h3>A reply typed on the site reaching the fediverse</h3>
                    <span class="date">2026-09-13 &rarr; 14</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>The public comment form wrote to the community table; the outbound federation only ever read the classic one, so a comment typed on the blog never left the blog. 0.7.708D mirrors each new comment into the classic table and sends it through the same pipe the moderation screen&rsquo;s replies use. Watched on 2026-09-14: a comment typed on allinthewrist.photoblogs.fyi appeared under the same post on pixelfed.social, attributed to the blog with &ldquo;&lt;name&gt; wrote:&rdquo; in front, original time kept. It took a day to see because of the entry below.</p>
            </div>

            <div class="entry" id="o012">
                <div class="entry-top">
                    <h3>OPAUDIT 012 &mdash; Adding a blog to the fleet never actually made it follow the others</h3>
                    <span class="date">discovery &ne; connection</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>The fleet is meant to be all-to-all: every blog follows every other, so a post on one reaches the rest. It wasn&rsquo;t. Blogs had been added to the fleet&rsquo;s roster &mdash; the list of who exists &mdash; but adding them never established the actual follow relationships. Being on the list is not being connected, and nothing ever did the connecting: about 180 of the 600 relationships a 25-blog network needs were simply never made.</p>
                <p>The missing follows were added back through each site&rsquo;s own controls (adding only, never deleting anyone&rsquo;s external follows), and a permanent reconciler now fills one missing peer per cron tick. All 600 relationships now exist and a backfill test landed end to end; the durable reconciler ships in the same build that isn&rsquo;t deployed fleet-wide yet.</p>
                <p class="watched-line"><strong>Update, 5 December 2026:</strong> The automatic reconciler shipped in 0.7.657D. The original repair recorded successful follow handshakes. A later fleet-wide count of missing and pending follows has not been verified.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-012-fleet-follow-mesh-never-reconciled.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o011">
                <div class="entry-top">
                    <h3>OPAUDIT 011 &mdash; The scheduled jobs looked registered while pointing at yesterday&rsquo;s door</h3>
                    <span class="date">the cron drift</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>Federation quietly stopped across the whole fleet for about two days, and it looked like several separate features breaking at once &mdash; new follows got no catalogue, posts never pushed, the version check went silent. It was one cause: the scheduled jobs still existed, but the command each one ran pointed at a script path that no longer existed after a deploy moved the install directory. A check that only asks &ldquo;is the job registered?&rdquo; said yes &mdash; the job was registered to run nothing.</p>
                <p>The command-level checker (not just a heartbeat) exposed it, the jobs were re-registered across the hub and all 24 spokes, and a permanent self-heal shipped so a deploy re-points every job to the current path. The original repair completed and its backfill was proven end to end.</p>
                <p class="watched-line"><strong>Closed 2026-09-14:</strong> the first re-registration did not hold because every site on a box wrote the same tag into the same crontab, leaving only the last site scheduled. OPAUDIT 014 replaced that broken registration model in 0.7.714D. After fleet-wide deployment, the scheduler-only monitor showed 25 of 25 sites green on all three jobs, hub included.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-011-cron-registered-but-pointing-at-old-paths.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o010">
                <div class="entry-top">
                    <h3>OPAUDIT 010 &mdash; The desktop poster silently dropped ALT text and the colour tag</h3>
                    <span class="date">COLD SNAP</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>The site accepted alt text and the colour / black-and-white tag all along, but the COLD SNAP desktop poster never actually sent them &mdash; so the ALT you carefully typed went nowhere, quietly. All three posting modes now send both, and every photo travels with its own description and colour tag attached to the image, offline and on the wire.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-010-cold-snap-dropped-alt-and-colour-tag.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o009">
                <div class="entry-top">
                    <h3>OPAUDIT 009 &mdash; Likes from Pixelfed never landed</h3>
                    <span class="date">wrong key</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>A Like from Pixelfed points at the human-readable permalink of a photo, not the machine address our resolver knew how to match &mdash; so every like from a Pixelfed follower resolved to nothing and was dropped, each one showing as <em>unresolved</em> in the log. The resolver now also accepts the public permalink and maps it back to the right post or photo. (Notably, this was caught by the inbox log built for exactly this purpose &mdash; the drop was visible, so it got fixed.)</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-009-pixelfed-likes-never-landed.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o008">
                <div class="entry-top">
                    <h3>OPAUDIT 008 &mdash; Modern Mastodon signs in a format our door couldn&rsquo;t read</h3>
                    <span class="date">RFC-9421</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>Mainline Mastodon 4.4 and later sign their inbox deliveries with a newer signature standard (RFC-9421) that our inbox verifier couldn&rsquo;t read, so those deliveries bounced. We first made the rejection log say <em>which</em> scheme arrived &mdash; turning every bounce into direct evidence &mdash; then built the verifier to accept the new format alongside the old.</p>
                <p class="watched-line"><strong>Watched working:</strong> talking to Mastodon looks flawless now &mdash; confirmed live. Mastodon also displays our GRAMOFSMACK carousels and our solo posts correctly.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-008-modern-mastodon-rfc9421-signing.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o007">
                <div class="entry-top">
                    <h3>OPAUDIT 007 &mdash; A failed signed fetch dropped every incoming like, boost, and reply</h3>
                    <span class="date">&ldquo;Second Knock&rdquo;</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>To verify an inbound activity we fetch the sender&rsquo;s key, and we signed that outbound fetch. When a peer refused the signed fetch, the whole verification failed with &ldquo;could not fetch signer,&rdquo; and <em>every</em> like, boost, and reply from that server was dropped &mdash; which is why a wall of &ldquo;signature verify failed&rdquo; rejections was never actually a crypto problem. A failed signed fetch now retries unsigned, which is what most instances serve anyway. A companion tool re-pulls entries dropped during the outage so nobody had to re-post.</p>
                <p class="watched-line"><strong>Watched working:</strong> boosts now show up properly on our own site&rsquo;s Pixelfed page &mdash; confirmed live.</p>
                <p class="next-line"><strong>Eyeball next:</strong> a few instances genuinely insist on a signed fetch (authorized-fetch mode) and still refuse ours, so those specific servers aren&rsquo;t confirmed yet. Named and being worked on.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-007-second-knock-signed-fetch-dropped-inbound.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o006">
                <div class="entry-top">
                    <h3>OPAUDIT 006 &mdash; The default network relay pointed at a machine that no longer existed</h3>
                    <span class="date">retired box</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>The built-in default relay address still named a standalone server that had been decommissioned. Any install that hadn&rsquo;t set its own relay address &mdash; including the fleet hub &mdash; aimed every join at a dead inbox, and every join silently failed with no error to show for it. The default now points at the live network actor; an explicit per-site address still overrides it.</p>
                <p class="next-line"><strong>Confirming:</strong> the default is corrected in the code; we haven&rsquo;t yet watched a fresh install join the relay cleanly on that new default alone.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-006-default-relay-pointed-at-a-dead-box.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o005">
                <div class="entry-top">
                    <h3>OPAUDIT 005 &mdash; Incoming fediverse activity arrived, passed checks, then vanished</h3>
                    <span class="date">&ldquo;Signed Receipt&rdquo;</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>Something coming in from another fediverse server &mdash; a post, a like, a reply &mdash; could arrive, pass its signature check, and still disappear: because it came from an account we weren&rsquo;t following, or was a duplicate, or the save failed and the error was swallowed. Every one of those read exactly like &ldquo;never delivered&rdquo; while someone hunted for a lost post. You can&rsquo;t fix what you can&rsquo;t see, and this class of bug was invisible.</p>
                <p>Every inbound item now leaves a receipt in the interactions log saying what happened to it &mdash; ingested, ignored and why, a duplicate suppressed, a reply routed &mdash; so a drop is now something you can read instead of a mystery. Several of the federation fixes on this page were only findable <em>after</em> this went in.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-005-incoming-fediverse-verified-then-vanished.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o004">
                <div class="entry-top">
                    <h3>OPAUDIT 004 &mdash; Deliveries that landed on a web page counted as &ldquo;delivered&rdquo;</h3>
                    <span class="date">&ldquo;Wrong Door&rdquo;</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>Some follower records held an old, wrong delivery address that quietly rendered the site&rsquo;s homepage &mdash; a normal <code>200 OK</code>. The sender read that <code>200</code> as success, ticked the post off, deleted it from the queue, and the post simply vanished. This is the exact reason SNAPSMACK-to-SNAPSMACK followers never received the Photo Friday prompt cards while Mastodon and Pixelfed followers got them fine.</p>
                <p>Now a success that comes back as a full web page is treated as a <em>failure</em> &mdash; &ldquo;not an inbox&rdquo; &mdash; and on that failure the sender re-fetches the follower&rsquo;s live address, rewrites the wrong one, and knocks on the right door next pass. No manual unfollow-and-refollow needed. The lesson underneath it drives everything below: <strong>a <code>2xx</code> proves the pipe carried the bytes, never that the other end kept the post.</strong></p>
                <p class="next-line"><strong>Confirming:</strong> the site itself now confirms the delivery landed, but we haven&rsquo;t yet run it end-to-end through the test lab to watch a post travel the whole way. That&rsquo;s the remaining step.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-004-wrong-door-delivered-to-a-web-page.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o003">
                <div class="entry-top">
                    <h3>OPAUDIT 003 &mdash; Background jobs ran inside web requests and took whole sites down</h3>
                    <span class="date">the 524 outages</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>To pace out fediverse deliveries kindly, the code slept between them &mdash; but it was doing that <em>inside a live web request</em>. Each pause held a web-server worker hostage; enough of them piling up starved the pool, and the entire site timed out with a Cloudflare 524, even on a plain page load. A related version leaned on ordinary visitors to do background work, which made photoblog pages hang and 524 as well.</p>
                <p>The fix wasn&rsquo;t to patch it &mdash; it was to <strong>remove the feature that leaned on page loads.</strong> That work now runs through the desktop tools and proper scheduled jobs instead, never a visitor&rsquo;s page view. File backups now go through the desktop side; and you can always pull your files straight off the server yourself by FTP or SFTP. The sites stopped timing out.</p>
                <p class="watched-line"><strong>Watched working:</strong> the outages stopped once the feature was pulled &mdash; confirmed on live sites.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-003-background-jobs-in-web-requests-524.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o002">
                <div class="entry-top">
                    <h3>OPAUDIT 002 &mdash; The site had picture containers but no post containers</h3>
                    <span class="date">the deep one</span>
                    <span class="state watched">Watched working</span>
                </div>
                <p>For a long time a published photograph was stored as a bare image, not as a <em>post</em>. That sounds like an internal detail; it wasn&rsquo;t. With no post to hang things on, a photo&rsquo;s ownership, its date, its comments and likes, the collections it belonged to, and its identity out on the fediverse had no single home. Comments imported from Flickr were written against the picture instead of the post and came unstuck from it. Post counts collapsed to near-zero on photoblogs. A profile with thousands of live photos reported &ldquo;no posts yet.&rdquo; A repair tool kept having to convert loose photos into posts, and sites kept drifting back.</p>
                <p>The going-forward fix: posting a new photo now creates a real post in the background, built to match exactly what the repair tool and the poster already produced, so nothing else on the site can tell the difference &mdash; and web addresses never change, so federation stays stable. The deeper remediation is a proper post-model inventory with a transactional conversion.</p>
                <p class="next-line"><strong>One tail still being tidied:</strong> a batch of older comments are still being moved across from the photo to the post. They&rsquo;re real people&rsquo;s words, so it&rsquo;s being done carefully rather than rushed.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-002-picture-containers-no-post-containers.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

            <div class="entry" id="o001">
                <div class="entry-top">
                    <h3>OPAUDIT 001 &mdash; Pixelfed accepted our posts, then silently dropped them</h3>
                    <span class="date">the teacher</span>
                    <span class="state notwatch">Fixed &mdash; confirming</span>
                </div>
                <p>The saga that taught us the whole doctrine. First, every Follow from Pixelfed was rejected for two weeks &mdash; Pixelfed builds its signature check from the path only and dropped the query string our inbox address carried, so the signatures never matched. Then, once that was fixed, deliveries were <em>accepted</em> and no post ever appeared: Pixelfed re-encodes an <code>&amp;</code> when it fetches an object back, so our object address arrived mangled and 404&rsquo;d &mdash; the post dropped <em>after</em> being accepted.</p>
                <p>Both of those specific bugs were found and fixed by matching what Pixelfed actually does rather than what the spec says it should: verify against both signature styles, and use plain object addresses with no query string. Posts did land in testing once those were in.</p>
                <p class="next-line"><strong>Still confirming &mdash; Pixelfed stays the rough one:</strong> our Mastodon side is confirmed solid, but Pixelfed still behaves inconsistently and we see drops we haven&rsquo;t fully explained yet. So we won&rsquo;t call Pixelfed solid the way we can call Mastodon solid. The known bugs are fixed; the peer itself is still being watched.</p>
                <p class="report-link-wrap"><a class="report-link" href="opaudits/2026-09-07-001-pixelfed-accepted-then-dropped.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a></p>
            </div>

        </div>
    </section>

    <section class="family-head">
        <div class="wrap">
            <h2>What this cost us to learn &mdash; for anyone building with AI</h2>
            <p>SNAPSMACK is built by one photographer directing AI to write the code &mdash; and reading it back. An hour or more a day goes into reading the PHP and Python that comes out, with a second AI on hand to explain the tricky parts. That&rsquo;s enough to follow what a chunk does and whether it fits, even where writing it from scratch is still out of reach &mdash; the way you can order confidently off a menu in a language you don&rsquo;t yet speak. Not trying to understand the code the AI produces would be the irresponsible move. If that&rsquo;s you &mdash; building a real thing through AI &mdash; every lesson below was paid for in one of the incidents above. They&rsquo;re the part worth stealing.</p>
        </div>
    </section>

    <section class="posts">
        <div class="wrap">

            <div class="entry">
                <div class="entry-top"><h3>&ldquo;Fixed&rdquo; and &ldquo;watched working&rdquo; are two different claims &mdash; never let them blur</h3></div>
                <p>This is the expensive one, and it&rsquo;s why this whole page has coloured tags. When an AI writes the code, &ldquo;the agent says it&rsquo;s fixed&rdquo; is a claim, not a result &mdash; even after you&rsquo;ve read the change and it looks right. Track what you <em>changed</em> separately from what you&rsquo;ve <em>watched actually work on a real machine</em>, and never let the first quietly become the second. The word &ldquo;fixed&rdquo; in a changelog fooled us more than once &mdash; the Photo Friday cards read &ldquo;delivered&rdquo; and vanished for weeks.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>Read the code it writes, then watch it run &mdash; neither one alone is proof</h3></div>
                <p>Read the code the AI produces: understanding the change is part of the job, not something to skip because you didn&rsquo;t write it. But reading it &mdash; even reading it carefully &mdash; is not proof it works. Knowing exactly what the finished thing must <em>do</em>, then watching the running system actually do it on a real machine, is the proof. Define that hole precisely before a line is written, read the code that comes back to check it fits, then test the real outcome against it and pare off anything that doesn&rsquo;t. &ldquo;The agent says it&rsquo;s done&rdquo; and &ldquo;the code looks right&rdquo; are both claims; the working outcome is the result.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>A success code proves the message was carried, never that the job got done</h3></div>
                <p>A server answering <code>200</code> means the bytes arrived &mdash; not that your post landed, saved, or displayed. Treat every &ldquo;success&rdquo; as &ldquo;received,&rdquo; and confirm the actual outcome separately. Pixelfed <em>accepted</em> our posts and then silently dropped them; the acceptance was real and the post was gone.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>Every assumption about how another system behaves is wrong until you prove it against that exact system</h3></div>
                <p>One peer working tells you nothing about the next. The fixes that made Pixelfed work proved nothing about Mastodon or GoToSocial &mdash; each had to be watched on its own. If your thing talks to anyone else&rsquo;s thing, confirm it against <em>their</em> real system, not the spec and not a sibling that happened to pass.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>You can&rsquo;t fix what you can&rsquo;t see &mdash; build the log before you chase the bug</h3></div>
                <p>Our worst bugs were invisible: things arrived, passed their checks, and disappeared with no trace, which reads exactly like &ldquo;never happened.&rdquo; The moment we made the system report what it did with each item &mdash; kept, ignored and why, dropped and where &mdash; the bugs became findable. Instrument first; then hunt.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>Slow or background work never belongs inside a page load</h3></div>
                <p>If a job can be slow, never run it while a person is waiting for a page &mdash; it can take the whole site down with it. Ours did: paced work running inside web requests starved the server and timed out entire sites. Move anything slow to a place that can fail on its own without a visitor noticing.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>&ldquo;Set up&rdquo; is not &ldquo;working,&rdquo; and &ldquo;on the list&rdquo; is not &ldquo;connected&rdquo;</h3></div>
                <p>Two of the worst outages here were things that <em>looked</em> configured and weren&rsquo;t. Scheduled jobs were registered &mdash; pointing at a script that no longer existed. Blogs were added to the network roster &mdash; without ever being made to follow anyone. A presence check passes on both, and the failure is silent and looks like something else breaking. Check the real thing: that the command resolves to the installed script, that the relationship actually exists &mdash; not just that a record of it does.</p>
            </div>

            <div class="entry">
                <div class="entry-top"><h3>Git history tells you what got fixed &mdash; never what&rsquo;s still untested</h3></div>
                <p>A test you never ran writes nothing to the record. So &ldquo;the changelog is clean&rdquo; is not &ldquo;the software is proven&rdquo; &mdash; the two just look alike. That&rsquo;s exactly why most tags on this page start yellow: the history proves the fix was written, and a person still has to watch it work before it earns green.</p>
            </div>

        </div>
    </section>

    <section class="family-head ddb-shade">
        <div class="wrap">
            <h2>What we haven&rsquo;t confirmed yet</h2>
            <p>These aren&rsquo;t broken and they aren&rsquo;t known bugs &mdash; they&rsquo;re things we expect to work but haven&rsquo;t yet stood in front of and watched. A quarter-million-line system confirmed by one photographer&rsquo;s hands-on testing has a real list of things still to confirm, and we&rsquo;d rather show you the list and work through it than quietly assume it&rsquo;s all fine.</p>
        </div>
    </section>

    <section class="posts ddb-shade">
        <div class="wrap">

            <div class="entry">
                <div class="entry-top">
                    <h3>Federation with peers we haven&rsquo;t specifically watched</h3>
                    <span class="state nottested">Confirming</span>
                </div>
                <p>Posting and display are watched working on Mastodon and Pixelfed. <strong>GoToSocial and every other implementation start at &ldquo;not confirmed&rdquo;</strong> for each operation &mdash; post, comment, boost, display &mdash; until that specific peer is watched. One peer passing never confirms another, because the failures we&rsquo;ve hit were always in the gap between what a peer <em>should</em> do and what it <em>actually</em> does.</p>
            </div>

            <div class="entry">
                <div class="entry-top">
                    <h3>Photo editor files opened in other editors</h3>
                    <span class="state watched">Watched working</span>
                    <span class="state nottested">Confirming</span>
                </div>
                <p><strong>SNAP SLAPPER into Photoshop is confirmed</strong> &mdash; a real export was opened in Photoshop and checked against the original with a difference file, and it held up. That&rsquo;s the one direction we&rsquo;ve genuinely proven.</p>
                <p class="watched-line"><strong>Watched working:</strong> SNAP SLAPPER export &rarr; Photoshop, verified against the original with a difference file. That test ran on an 8-bit source, so it proved the file opens and matches &mdash; not that a 16-bit source keeps its bits; see &ldquo;A 16-bit file with an 8-bit picture inside it&rdquo; above.</p>
                <p class="next-line"><strong>Still confirming:</strong> the other direction (a Photoshop file coming <em>into</em> SNAP SLAPPER) is not yet checked, and neither are other editors like Affinity. Each editor and each direction gets its own confirmation &mdash; one passing doesn&rsquo;t vouch for the rest.</p>
            </div>

            <div class="entry">
                <div class="entry-top">
                    <h3>Everything a changelog calls &ldquo;fixed&rdquo; that nobody has since watched</h3>
                    <span class="state nottested">Confirming</span>
                </div>
                <p>Git tells us honestly what got fixed and why. It cannot tell us what&rsquo;s still broken or what was never tested &mdash; a test never run writes nothing to history. So most fixes on this page sit at <em>fixed, not watched yet</em> until a named person watches the real outcome on a real machine. We&rsquo;d rather tell you that than launder a changelog line into a promise.</p>
            </div>

        </div>
    </section>

    <section class="disclosure">
        <div class="wrap">
            <h2>How &ldquo;Watched Working&rdquo; Gets Earned</h2>
            <p>SNAPSMACK is early &mdash; still closed beta, essentially one operator testing on real boxes. So right now almost everything that earns a green tag here was watched by us, and the honest defaults (&ldquo;confirming&rdquo;) are the things one pair of hands hasn&rsquo;t gotten to yet. That&rsquo;s the whole reason the labels are split the way they are: a named person watching the real outcome on a real machine is what turns &ldquo;fixed&rdquo; into &ldquo;watched working,&rdquo; and until the beta widens there simply aren&rsquo;t many pairs of hands to do the watching.</p>
            <p>What one operator <em>does</em> have is a controlled test bench that punches above its headcount. We run our own fediverse lab &mdash; Pixelfed, Mastodon and GoToSocial instances plus our own SNAPSMACK fleet &mdash; so we hold both ends of every test, with all the data and the raw logs and failures visible in real time. And we drive it with accelerated agentic testing: AI agents running the same paths over and over, fast, so failures surface quickly and repeatably instead of waiting on a manual pass. That&rsquo;s how a &ldquo;confirming&rdquo; item gets watched to green without needing a crowd.</p>
            <p>As more people run it, their named observations &mdash; a delivery that failed, a peer that choked, a job watched succeeding &mdash; will feed this ledger too. The codebase is public and open to inspection at any time: <a href="https://github.com/baddaywithacamera/snapsmack" target="_blank" rel="noopener">github.com/baddaywithacamera/snapsmack</a>. Security issues &mdash; something that could be abused rather than something that just doesn&rsquo;t work &mdash; belong in <a href="buzzers.php">BUZZERS!</a> once closed, and should be reported privately, not posted in public.</p>
        </div>
    </section>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
