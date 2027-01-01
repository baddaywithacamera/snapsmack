<?php
/**
 * SNAPSMACK.CA — Buzzers (Security Audits & Disclosure)
 *
 * Public security-transparency page. Lists CLOSED / resolved security audits
 * only. Reports describing an open, serious, unfixed issue are deliberately NOT
 * published here (responsible disclosure) — they live private until remediated.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

$page_title       = 'BUZZERS! Security Audits | Free photoblog software';
$page_description = 'Every security audit we have filed, including honest open work and verified closures.';
$page_og_url      = 'https://snapsmack.ca/buzzers.php';
$nav_active       = 'buzzers';

$page_css = <<<'CSS'
/* ─── BUZZERS — H2/H3 OVERRIDES ───────────────────────────────────────────── */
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
    background: var(--light-grey);
    border-left: 4px solid var(--black);
    padding: 20px 24px;
    margin: 8px 0 0;
    font-size: 0.97rem;
}
.slang p { margin-bottom: 0; }
.slang strong { color: var(--black); }
.epigraph {
    max-width: 72ch;
    margin: 0 0 1.6em;
    padding: 0 0 0 24px;
    border-left: 4px solid var(--light-grey);
    font-style: italic;
}
.epigraph p { margin-bottom: 0.3em; }
.epigraph cite { display: block; font-style: normal; font-size: 0.9rem; color: var(--grey, #666); }

/* ─── AUDIT INDEX (links up top) ──────────────────────────────────────────── */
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

/* ─── AUDITS ──────────────────────────────────────────────────────────────── */
.posts { padding-bottom: 40px; }
article.post {
    padding: 56px 0;
    border-bottom: 1px solid var(--border);
    max-width: 820px;
}
article.post:last-child { border-bottom: none; }
.post-meta { display: flex; align-items: center; gap: 16px; margin-bottom: 14px; }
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
    background: #1a7f37;
    padding: 2px 8px;
    display: inline-block;
}
.post h2 { margin-bottom: 14px; font-size: clamp(1.4rem, 2.6vw, 1.9rem); line-height: 1.1; }
.post p { margin-bottom: 1.2em; max-width: 72ch; }
.report-link {
    font-family: Arial Black, Arial, sans-serif;
    font-size: 0.8rem;
    font-weight: 900;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--red);
}
.report-link:hover { color: var(--black); text-decoration: none; }
.report-refs { margin-top: 1.2em; font-size: 0.9rem; color: var(--mid-grey); }
.report-refs a { font-weight: 700; color: var(--dark-grey); }
.report-refs a:hover { color: var(--red); text-decoration: none; }

/* ─── DISCLOSURE ──────────────────────────────────────────────────────────── */
.disclosure { padding: 64px 0 96px; max-width: 820px; }
.disclosure h2 { color: var(--red); margin-bottom: 20px; }
.disclosure p { margin-bottom: 1.4em; max-width: 72ch; }

@media (max-width: 700px) {
    .post-index ol { columns: 1; }
}
CSS;

require_once __DIR__ . '/includes/header.php';
?>

<main>
    <div class="page-header">
        <div class="wrap">
            <h1>BUZZERS!</h1>
            <p class="lede">Every security audit we've filed. Open or closed, out in the open on purpose.</p>
        </div>
    </div>

    <section>
        <div class="wrap">
            <div class="intro-body">
                <blockquote class="epigraph">
                    <p>&ldquo;Always acknowledge a fault. This will throw those in authority off their guard and give you an opportunity to commit more.&rdquo;</p>
                    <cite>&mdash; Mark Twain</cite>
                </blockquote>
                <p>We believe a photographer should be able to see how the software guarding their life's work actually holds up — not take our word for it. So here it is: the security audits we've run on SNAPSMACK and its companion tools, the findings, and the releases that closed them.</p>
                <p><strong>Transparency and accountability aren't a marketing line here, they're the deal.</strong> Claude, Codex, Gemini and Muse run ongoing security audits of the codebase, with each checking the others' work. The register below includes closed findings and honest open work. When a finding is still open, we publish its class, severity, status and remediation direction while withholding the paths, payloads and reproduction steps that would turn a record into instructions for attacking an unpatched site. When it closes, the verification and remaining limits are added. That's responsible disclosure, and it's the honest version of "we take security seriously."</p>
                <p><strong>And here's how we audit.</strong> The standard every one of these audits works from &mdash; the method, not the current state of any specific control &mdash; is public too: <a class="report-link" href="secaudits/SECAUDIT-PROCESS-PUBLIC.pdf" target="_blank" rel="noopener">read our audit standard &rarr;</a></p>
                <div class="slang">
                    <p><strong>"Buzzers"?</strong> Victorian thieves' cant. To <em>buzz</em> was to pick pockets, and a <em>buzzer</em> was the pickpocket — the one working the crowd for whatever wasn't nailed down. This is the page where we show our work against the buzzers.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="post-index">
        <div class="wrap">
            <h3>Audit Register</h3>
            <ol>
                <li><span class="idx-date">Dec 30</span><a href="#a081">Forum moderator audit log and removal of stored master key</a></li>
                <li><span class="idx-date">Dec 30</span><a href="#a082">Request token check on SMACK CENTRAL updates</a></li>
                <li><span class="idx-date">Dec 30</span><a href="#a080b">Seven earlier fixes for installs, Recovery Kits and desktop settings</a></li>
                <li><span class="idx-date">Dec 30</span><a href="#a080c">Release signing key replacement and the SMACKBACK baseline</a></li>
                <li><span class="idx-date">Dec 29</span><a href="#a080">Seven more fixes for fleet setup, federation and publishing</a></li>
                <li><span class="idx-date">Dec 29</span><a href="#a080a">Five more fixes for site access, comments and desktop credentials</a></li>
                <li><span class="idx-date">Dec 28</span><a href="#a079">Six More Earlier Fixes &mdash; Alerts, Federation, Backups, AI and Desktop Keys</a></li>
                <li><span class="idx-date">Dec 28</span><a href="#a078">Six Earlier Fixes We Never Wrote Up &mdash; Installer, Update Check, and What Pages Gave Away</a></li>
                <li><span class="idx-date">Dec 28</span><a href="#a077">SMACK CENTRAL Network Alerts &mdash; Request Tokens and One Copy of the Alert Service</a></li>
                <li><span class="idx-date">Dec 28</span><a href="#a076">Two-Factor Sign-In &mdash; No Longer Skips an Expired Fleet Login Address</a></li>
                <li><span class="idx-date">Dec 28</span><a href="#a075">Recovery Kit and Backup &mdash; Four Fixes Since the December 25 Audit</a></li>
                <li><span class="idx-date">Dec 27</span><a href="#a074">Yellow Alert Live Fleet Exercise</a></li>
                <li><span class="idx-date">Dec 25</span><a href="#a067">Recovery Kit Restore &mdash; Database Only, Unguarded, and Two Fixes We Claimed but Never Merged</a></li>
                <li><span class="idx-date">Dec 11</span><a href="#a073">A Database Password in Public History &mdash; Found and Changed</a></li>
                <li><span class="idx-date">Dec 9</span><a href="#a071">Private Login Address &mdash; No Longer Shown to Signed-Out Visitors</a></li>
                <li><span class="idx-date">Nov 28</span><a href="#a070">Updater, alert deduplication, and public write protections</a></li>
                <li><span class="idx-date">Nov 17</span><a href="#a069">Step-Up and SNAP HQ &mdash; Attempt Limits and Device Expiry Now Enforced</a></li>
                <li><span class="idx-date">Nov 17</span><a href="#a066">API Key Generation &mdash; Password and Two-Factor Step-Up Now Required</a></li>
                <li><span class="idx-date">Nov 15</span><a href="#a064">Breach Response &mdash; API Writes Now Stop When Integrity Is Lost</a></li>
                <li><span class="idx-date">Nov 8</span><a href="#a065">Injection Sweep &mdash; No Working Path Found, Hardening Debt Named</a></li>
                <li><span class="idx-date">Nov 3</span><a href="#a063">Code Placement &mdash; Skin Boundary Passed, Policy and Packaging Gaps Remain</a></li>
                <li><span class="idx-date">Oct 21</span><a href="#a062">Upstream PHP Emergency &mdash; SNAPSMACK Infrastructure Patched and Verified</a></li>
                <li><span class="idx-date">Oct 19</span><a href="#a061">Fleet Enrollment &mdash; Step-Up Provenance Can Be Manufactured</a></li>
                <li><span class="idx-date">Oct 6</span><a href="#a060">Skin-Boundary Migration Integrity &mdash; Independent Findings and Ratcheted Closeout</a></li>
                <li><span class="idx-date">Oct 6</span><a href="#a059">Skin Execution Boundary &mdash; Authority Removed, Presentation Follow-Up Named</a></li>
                <li><span class="idx-date">Sep 18</span><a href="#a058">Codebase Sweep &mdash; A Photo Editor That Mailed Its Key to Google, and a Restore That Never Looked Before It Unpacked</a></li>
                <li><span class="idx-date">Sep 16</span><a href="#a057">SNAP SLAPPER Windows Beta &mdash; Re-Verified as Installed</a></li>
                <li><span class="idx-date">Sep 15</span><a href="#a056">SNAP SLAPPER High-Bit Build &mdash; Hostile Images, In-Process Decoders &amp; the Unsigned Package</a></li>
                <li><span class="idx-date">Sep 5</span><a href="#a055">Release Packages Shipped Dev Directories &mdash; and the Integrity Monitor Vouched for Them</a></li>
                <li><span class="idx-date">Sep 2</span><a href="#a054">Desktop &harr; CMS &mdash; Can a Hole in One Half Be Used to Screw the Other?</a></li>
                <li><span class="idx-date">Sep 2</span><a href="#a053">The Shared Content Store &mdash; New Local Database, Same Standard</a></li>
                <li><span class="idx-date">Aug 27</span><a href="#a052"><code>llms.txt</code> &mdash; Agent Instructions, Executable References &amp; Publisher Data</a></li>
                <li><span class="idx-date">Aug 25</span><a href="#a051">Multisite Federation &mdash; Cross-Blog Trust, the Public Directory &amp; SNAP SLAPPER</a></li>
                <li><span class="idx-date">Aug 21</span><a href="#a050">CMS Architecture Assessment &mdash; Direct-Access Guards &amp; Content-Model Integrity</a></li>
                <li><span class="idx-date">Aug 18</span><a href="#a049">CMS Compliance, Image Handling &amp; the Missing Content Invariant</a></li>
                <li><span class="idx-date">Aug 15</span><a href="#a048">Live Penetration Test &mdash; Installer, Bootstrap, JSON-LD &amp; Editor Boundary</a></li>
                <li><span class="idx-date">Aug 14</span><a href="#a047">Full Multi-Dimension Audit &mdash; Authentication, Recovery, Federation &amp; Uploads</a></li>
                <li><span class="idx-date">Aug 14</span><a href="#a046">Audit Process Correction &mdash; Stale-Branch Simulation &amp; Clean Release Delta</a></li>
                <li><span class="idx-date">Aug 13</span><a href="#a045">Pixelix Live Test &amp; Release Lifecycle</a></li>
                <li><span class="idx-date">Aug 13</span><a href="#a044">THE HUB Shared Stores &amp; Launcher Boundary</a></li>
                <li><span class="idx-date">Aug 13</span><a href="#a043">Pixelix Posting &amp; OAuth for GRAMOFSMACK</a></li>
                <li><span class="idx-date">Aug 7</span><a href="#a042">Desktop Tools &mdash; What "Already Fixed" Was Hiding</a></li>
                <li><span class="idx-date">Aug 7</span><a href="#a041">Download Links &mdash; Escaping Is Not Validation</a></li>
                <li><span class="idx-date">Aug 7</span><a href="#a004c">Smack Up Your Backup&rsquo;s First Review &mdash; Closed at Last</a></li>
                <li><span class="idx-date">Aug 6</span><a href="#a040">FLKR FCKR &mdash; Credentials at Rest, in Transit, and Trusted Paths</a></li>
                <li><span class="idx-date">Aug 6</span><a href="#a039">GET YOUR SHIT SORTED &mdash; Desktop Trust Boundary &amp; API Key Lifetime</a></li>
                <li><span class="idx-date">Aug 5</span><a href="#a038">Gallery Skins &mdash; JavaScript Package Boundary</a></li>
                <li><span class="idx-date">Aug 4</span><a href="#a037">Smack Up Your Backup Desktop &mdash; Credential Vault &amp; Transport</a></li>
                <li><span class="idx-date">Aug 4</span><a href="#a036">SmackPress WordPress Migration &mdash; Import Sanitising</a></li>
                <li><span class="idx-date">Jul 27</span><a href="#a035">IP SMACKER &amp; Login Shield &mdash; Client-Address Spoofing</a></li>
                <li><span class="idx-date">Jul 24</span><a href="#a034">Skin Manifest RCE &amp; Credentials Export — Closure</a></li>
                <li><span class="idx-date">Jul 15</span><a href="#a033">Fediverse Client — Attack Surface</a></li>
                <li><span class="idx-date">Jul 4</span><a href="#a032">Fediverse Search — Token Isolation</a></li>
                <li><span class="idx-date">Jun 29</span><a href="#a031">Cloud Backup From the Web Host &mdash; Feature Removed</a></li>
                <li><span class="idx-date">Jun 28</span><a href="#a030">Skin Manifests Could Run Code &mdash; The Finding</a></li>
                <li><span class="idx-date">Jun 27</span><a href="#csrf">Cross-Site Request Forgery — Closed Site-Wide</a></li>
                <li><span class="idx-date">Jun 25</span><a href="#asob">Son of a Batch — Batch Poster Review</a></li>
                <li><span class="idx-date">Jun 20</span><a href="#a028">Dev-File Leak &amp; SMACKBACK Blind Spot</a></li>
                <li><span class="idx-date">Jun 20</span><a href="#a029">Auto File-Deletion Attack Surface</a></li>
                <li><span class="idx-date">Jun 19</span><a href="#a027">SMACKBACK Unknown-File &amp; Cron-Verify Gap</a></li>
                <li><span class="idx-date">Jun 18</span><a href="#a026">Installer Constants &amp; Skin Attack Surface</a></li>
                <li><span class="idx-date">Jun 17</span><a href="#a025">Skin Inline-Script Manifest Bypass</a></li>
                <li><span class="idx-date">Jun 15</span><a href="#amesh">Mesh Roster Key Broadcast</a></li>
                <li><span class="idx-date">Jun 12</span><a href="#a024a">Imported-Caption XSS — Remediation</a></li>
                <li><span class="idx-date">Jun 12</span><a href="#a024">SYBU Recovery &amp; Unzucker Captions</a></li>
                <li><span class="idx-date">Jun 7</span><a href="#a023">Unzucker Attack Surface</a></li>
                <li><span class="idx-date">Jun 7</span><a href="#a022">Canonical-Schema Fetch Hardening</a></li>
                <li><span class="idx-date">Jun 5</span><a href="#a209">SMACKBACK False-Positive Fix Review (0.7.209)</a></li>
                <li><span class="idx-date">Jun 4</span><a href="#a021a">Hub/Spoke Attack Surface — Resolution</a></li>
                <li><span class="idx-date">May 31</span><a href="#a020">PUSH IT Hub-Controls Attack Surface</a></li>
                <li><span class="idx-date">May 26</span><a href="#a019">Deep Review: 0.7.184</a></li>
                <li><span class="idx-date">May 23</span><a href="#a018">Hub-Initiated Maintenance Mode</a></li>
                <li><span class="idx-date">May 22</span><a href="#a017">SMACKBACK File-Integrity Monitoring</a></li>
                <li><span class="idx-date">May 22</span><a href="#a016">Maintenance-Mode Session &amp; Parse Error</a></li>
                <li><span class="idx-date">May 19</span><a href="#a015">2FA Cookie Flags &amp; Recovery Policy</a></li>
                <li><span class="idx-date">May 19</span><a href="#a014">Orphaned login.php at a Predictable URL</a></li>
                <li><span class="idx-date">May 19</span><a href="#a013">Installer Admin-Creation Bypass</a></li>
                <li><span class="idx-date">May 18</span><a href="#a012">Installer Step-5 CSRF Bypass</a></li>
                <li><span class="idx-date">May 18</span><a href="#a011">Post-Remediation Verification</a></li>
                <li><span class="idx-date">May 18</span><a href="#a010">Delta Review: 0.7.147–0.7.152</a></li>
                <li><span class="idx-date">May 10</span><a href="#a009">Multisite Remote-Admin Surface</a></li>
            </ol>
        </div>
    </section>

    <section class="posts">
        <div class="wrap">

            <article class="post" id="a081">
                <div class="post-meta"><span class="post-date">December 30, 2026</span><span class="post-tag">SECAUDIT 081</span></div>
                <h2>Forum moderator audit log and removal of stored master key</h2>
                <p>This report records the forum moderator audit log and removal of the stored master key. It explains which releases include the fix and what owners should check on existing installs.</p>
                <a class="report-link" href="secaudits/2026-12-30-081-forum-moderation-log-and-master-key.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a082">
                <div class="post-meta"><span class="post-date">December 30, 2026</span><span class="post-tag">SECAUDIT 082</span></div>
                <h2>Request token check on SMACK CENTRAL updates</h2>
                <p>This report records the request-token check added to SMACK CENTRAL updates. The check is present on snapsmack.ca. A normal update pull is still pending.</p>
                <a class="report-link" href="secaudits/2026-12-30-082-central-update-request-token.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a080b">
                <div class="post-meta"><span class="post-date">December 30, 2026</span><span class="post-tag">SECAUDIT 080B</span></div>
                <h2>Seven earlier fixes for installs, Recovery Kits and desktop settings</h2>
                <p>This addendum covers fixes to the one-file installer, the update channel assigned to new sites, Recovery Kit and fleet keys, saved COLD SNAP credentials, and the way page settings are loaded.</p>
                <a class="report-link" href="secaudits/2026-12-30-080B-addendum-installs-recovery-kit-fleet-keys-and-desktop-credentials.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a080c">
                <div class="post-meta"><span class="post-date">December 30, 2026</span><span class="post-tag">SECAUDIT 080C</span></div>
                <h2>Release signing key replacement and the SMACKBACK baseline</h2>
                <p>This addendum records the replacement of the release signing key and a SMACKBACK change that lets owners remove stray secrets files without triggering a site lockdown. Both fixes are in stable SnapSmack 0.7.1053.</p>
                <a class="report-link" href="secaudits/2026-12-30-080C-addendum-release-key-rotation-and-smackback-baseline.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a080">
                <div class="post-meta"><span class="post-date">December 29, 2026</span><span class="post-tag">Fixed and Shipped &mdash; Written Up Late</span></div>
                <h2>Seven more fixes for fleet setup, federation and publishing</h2>
                <p>Seven fixes that had shipped without a write-up. The report covers hub enrollment, first login after installation, fediverse reply privacy, photo descriptions and content warnings in app timelines, access to scheduled-task settings, member comments, and album and category assignments in SMACKPRESS. Six fixes are in stable SnapSmack 0.7.1053. The app timeline fix is in development release 0.7.1055D.</p>
                <a class="report-link" href="secaudits/2026-12-29-080-fleet-install-federation-admin-and-post-fixes.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a080a">
                <div class="post-meta"><span class="post-date">December 29, 2026</span><span class="post-tag">SECAUDIT 080A</span></div>
                <h2>Five more fixes for site access, comments and desktop credentials</h2>
                <p>The addendum covers fixes to hub join-key handling, calendar caching, guest comment forms, desktop credential import, and secret redaction in the PROX VOX log. The report explains which updates owners need and how to respond if a password or token appeared in a local log.</p>
                <a class="report-link" href="secaudits/2026-12-29-080A-addendum-join-key-cache-comments-credentials-and-log.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a079">
                <div class="post-meta"><span class="post-date">December 28, 2026 &mdash; fixed November 8 to December 25</span><span class="post-tag">Fixed and Shipped &mdash; Written Up Late</span></div>
                <h2>Six More Earlier Fixes &mdash; Alerts, Federation, Backups, AI and Desktop Keys</h2>
                <p>Six more security fixes that shipped without a write-up, found the same way as SECAUDIT 078. A SMACKBACK breach alert went to one address and a failed send looked like success; it now goes to every administrator, and a failure shows on the dashboard. With the fediverse switched off, a site&rsquo;s fediverse profile could still be looked up; it now follows the switch. Two direct fediverse addresses could return posts the owner had kept out of the fediverse, and drafts and scheduled posts; they now refuse them, and the shared post count is right. SMACK UP YOUR BACKUP could delete backups from cloud storage, the copies meant to survive a disaster; it is now write-only there (0.7.53). The button that tests an AI connection ignored the owner&rsquo;s cost consent and could make a paid call; it now follows it. And photo details changed through a desktop key left no record; each change is now recorded with the old value and the key that made it. The other five are in stable 0.7.1053, each of the six has a passing test, and Codex proved four of them again on local installs.</p>
                <a class="report-link" href="secaudits/2026-12-28-079-alerts-federation-backup-ai-and-key-fixes.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a078">
                <div class="post-meta"><span class="post-date">December 28, 2026 &mdash; fixed October 30 to December 4</span><span class="post-tag">Fixed and Shipped &mdash; Written Up Late</span></div>
                <h2>Six Earlier Fixes We Never Wrote Up &mdash; Installer, Update Check, and What Pages Gave Away</h2>
                <p>These six security fixes shipped between 30 October and 4 December, and we never wrote them up; we found them on 28 December by checking every security ticket against every published audit. The installer, if the file declaring the site&rsquo;s version was missing, invented an old version number, and the updater then acted on it; it now refuses. On servers that run PHP other than as an Apache module, a fresh install answered every address with an error; it now works on them. Anyone on the web could make a site run its scheduled update check, and so make a whole fleet contact the update registry at once; it now runs only from the server&rsquo;s scheduler. The admin Help page switched PHP error display on, so an error there could show server file paths to signed-in users; it no longer does. Any visitor could set Scroll Time, the reading-time figure in a site&rsquo;s own statistics, to its maximum, and a shipped source comment described how; each reading is now tied to its page view and cannot exceed the time since the page was served. And the guard that bans attackers&rsquo; probes banned anyone who asked for <code>setup.php</code>, a file we ship; it no longer does. All six are in stable 0.7.1053, and each has a passing test.</p>
                <a class="report-link" href="secaudits/2026-12-28-078-installer-update-and-exposure-fixes.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a077">
                <div class="post-meta"><span class="post-date">December 28, 2026 &mdash; fixed December 25</span><span class="post-tag">Hardening Shipped in Stable 0.7.1053</span></div>
                <h2>SMACK CENTRAL Network Alerts &mdash; Request Tokens and One Copy of the Alert Service</h2>
                <p>Two pieces of hardening on SMACK CENTRAL, the control site that sends network alerts to SnapSmack sites. Its alert page relied on the owner&rsquo;s sign-in alone and did not also check a per-session token in each form, the usual second check against a request forged by another website. Sign-in was already required and the sign-in cookie already refused cross-site requests in current browsers, so this was a missing second layer, not an open way in; every form now carries a token, and a missing, wrong or borrowed one is refused. And the service sites report to existed as two drifting copies, so a fix made to one could miss the address sites actually use; there is now one, and the public address forwards to it. Both shipped in stable 0.7.1053, and their tests pass (35 and 140 checks). The installed files on SMACK CENTRAL were checked against the release. We found no record of a forged request.</p>
                <a class="report-link" href="secaudits/2026-12-28-077-central-network-alert-hardening.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a076">
                <div class="post-meta"><span class="post-date">December 28, 2026 &mdash; fixed December 10</span><span class="post-tag">Fixed in 0.7.1039D and Stable 0.7.1053</span></div>
                <h2>Two-Factor Sign-In &mdash; No Longer Skips an Expired Fleet Login Address</h2>
                <p>When a fleet site&rsquo;s private login address expires, the site refuses every sign-in until the owner rotates it from the hub. Signing in with two-factor authentication is two steps, the password and then the code, and the code step had a shortcut for an account whose two-factor setting was removed between the two: it signed the account straight in, without checking the expiry. So on an expired fleet site, an account in that position got in when everyone else was refused. The shortcut now checks the expiry first, shows the notice without the private address, and signs nobody in. Gemini fixed it on 10 December; it shipped in 0.7.1039D and stable 0.7.1053, and a test runs the case through a real web request. We found no record of it being used. This write-up is late: we reserved number 072 for it on 11 December without recording which audit it was for, so 072 stays unknown and this is 076.</p>
                <a class="report-link" href="secaudits/2026-12-28-076-two-factor-step-and-fleet-login-expiry.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a075">
                <div class="post-meta"><span class="post-date">December 28, 2026</span><span class="post-tag">Four Fixes Shipped &mdash; Two Items Still Open</span></div>
                <h2>Recovery Kit and Backup &mdash; Four Fixes Since the December 25 Audit</h2>
                <p>SECAUDIT 067 named what was still wrong with the Recovery Kit on 25 December. Four fixes have shipped since. The import log printed names read from a kit as raw HTML, so a tampered kit could put its own markup into your admin page during an import; it now prints them as plain text (0.7.1053). A restore now brings photographs back, checks every listed file against the disk, and only says it succeeded when nothing is missing; this is the fix we had wrongly recorded as done (0.7.1055D). The Help page called a kit &ldquo;encrypted&rdquo;; it is not, and the page now says so (0.7.1053). And SMACK UP YOUR BACKUP&rsquo;s site discovery no longer overwrites another site&rsquo;s settings or keeps sign-in details in stored addresses (0.7.61). Still open: a kit carries account sign-in material, so keep kit files private, and a restored copy keeps the original site&rsquo;s identity.</p>
                <a class="report-link" href="secaudits/2026-12-28-075-recovery-kit-and-backup-follow-ups.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a074">
                <div class="post-meta"><span class="post-date">December 27, 2026</span><span class="post-tag">Live Fleet Exercise</span></div>
                <h2>Yellow Alert Live Fleet Exercise</h2>
                <p>On 27 December, we ran two owner-authorized Yellow Alert exercises on the live SnapSmack fleet. In both runs, SMACK CENTRAL raised Slow Yellow and Fast Yellow automatically, Found Textures displayed both alerts, and the five reporting sites returned to CLEAN. Delivery records showed three failures at each stage.</p>
                <a class="report-link" href="secaudits/2026-12-27-074-yellow-alert-live-drill.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a067">
                <div class="post-meta"><span class="post-date">November 15, 2026 &mdash; recorded December 25</span><span class="post-tag">Partly Fixed &mdash; Open Items Named</span></div>
                <h2>Recovery Kit Restore &mdash; Database Only, Unguarded, and Two Fixes We Claimed but Never Merged</h2>
                <p>The admin's Backup &amp; Recovery page offered what it called one-click recovery: export a Recovery Kit, import it back. We shipped it without ever testing that a site could be recovered with it. On 15 November Sean asked Muse, one of the reviewers who audit our code, to audit it. Muse found twelve faults. The import overwrote the database with no copy taken first, so a bad kit could leave a site with no way back. A kit carries the database only, not the photographs. Nothing checked the kit matched the site. A browser &ldquo;are you sure&rdquo; box was the only guard, and the page said &ldquo;imported successfully&rdquo; even with every photograph missing.</p>
                <p>Six are fixed in shipped code: a copy of the database is taken before anything is overwritten (and the import refuses if it cannot be), the kit is checked against the site first, the database structure is brought up to date afterwards, the import needs your password, your two-factor code and the site address typed out and a backup key can no longer start it, federation keys no longer come back as a placeholder, and the export checks that the request came from your own admin page. Six are open. Two of those we recorded as fixed when they were not: our changelog has said since 19 November that a restore brings photographs back and no longer claims success when files are missing, and a ticket was marked resolved on 4 December. The code for both was written and never merged. Today the success message can still appear with files missing, so read the counts under it. Kits also still contain account sign-in material, so keep kit files private. The report lists every open item with its ticket.</p>
                <a class="report-link" href="secaudits/2026-12-25-067-recovery-kit-restore-database-only-and-unguarded.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a073">
                <div class="post-meta"><span class="post-date">December 11, 2026</span><span class="post-tag">Closed by Changing the Password</span></div>
                <h2>A Database Password in Public History &mdash; Found and Changed</h2>
                <p>On 2 March 2026, one large commit that uploaded fonts and images also included a live site's database settings file, with its database password in plain text. Our repository is public, so anyone reading that commit could see the password. The settings file has been excluded from commits since May, but that did not remove the copy already in history. An AI agent found it on 11 December while reading old history for another reason, and the site's owner changed the password the same day. The old password no longer works.</p>
                <p>We are not rewriting the public history: anyone who downloaded it already has the old password, and the protection that matters, a password that no longer works, is done. The report does not print the password. It also proposes a second commit check that refuses a file holding a secret, alongside the one added this week that refuses a file missing its end marker.</p>
                <a class="report-link" href="secaudits/2026-12-11-073-iswa-database-password-in-public-history.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a071">
                <div class="post-meta"><span class="post-date">December 9, 2026</span><span class="post-tag">High Finding Fixed in 0.7.1034D</span></div>
                <h2>Private Login Address &mdash; No Longer Shown to Signed-Out Visitors</h2>
                <p>Since 0.7.1015D, a SNAPSMACK site can move its login page to a private address only the owner knows, so an attacker cannot find the page to start guessing at it. That protection did not hold: once an owner chose a private address, several pages anyone can open without signing in handed it back. Passwords and two-factor codes were never exposed, and nobody could sign in because of it. We introduced the fault ourselves, in the same change that added the private address.</p>
                <p>SNAPSMACK 0.7.1034D stops every page from telling a signed-out visitor the private address. A test with a real database and web server chooses a random address, requests every signed-out page with no cookie and searches the whole response; it passes on the fixed code and finds the address on eight pages of the code before the fix. No site in the owner's own fleet had chosen a private address, so none of them needs to change anything. If you chose one before updating to 0.7.1034D, choose a new one under Configuration &rarr; CHANGE LOGIN ADDRESS.</p>
                <a class="report-link" href="secaudits/2026-12-09-071-private-login-address-shown-to-signed-out-visitors.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a070">
                <div class="post-meta"><span class="post-date">November 28, 2026</span><span class="post-tag">Fixes Shipped in 1009D–1011D</span></div>
                <h2>Updater, alert deduplication, and public write protections</h2>
                <p>The report covers fixes shipped in 1009D through 1011D and records what was verified on the source, in the release package, and on test upgrades.</p>
                <a class="report-link" href="secaudits/2026-11-28-070-1009d-to-1011d-updater-and-public-write-fixes.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
                <p><a href="secaudits/REGISTER.html">Security audit number register</a></p>
            </article>

            <article class="post" id="a069">
                <div class="post-meta"><span class="post-date">November 17, 2026 &mdash; deployed November 18</span><span class="post-tag">High Findings Fixed in 0.7.999D</span></div>
                <h2>Step-Up and SNAP HQ &mdash; Attempt Limits and Device Expiry Enforced</h2>
                <p>The shared password-and-two-factor step-up check did not have an effective attempt budget, and SNAP HQ device authorisation recorded expiry information without enforcing it end to end. Earlier lockout work could reach only its first delay tier and still had a request race; an expired HQ device could renew outside the documented window, cached authorisation could outlive server-side disablement until the next check-in, and legacy desktop state did not always have a trusted clock baseline.</p>
                <p>SNAPSMACK 0.7.999D gives step-up five attempts before escalating 15-minute, 30-minute and one-hour locks, while preserving a full new attempt budget for a legitimate owner after each lock. It enforces HQ expiry and grace on the server, anchors renewals to the previous term, keeps a clear recovery route open, refreshes revocation state on contact, and derives a trusted clock baseline for older signed entitlements. Independent reviews rejected earlier revisions and passed the final repairs; focused regressions cover the exact races and legacy-state failures those reviews found.</p>
                <p>A signed offline authorisation still cannot learn about a revocation that happened after its last contact. That boundary is stated in the report rather than presented as an unfixed implementation defect. The public report follows the audit method linked above, records its AI-assisted authorship, and separates source evidence from installed-build and owner acceptance checks.</p>
                <a class="report-link" href="secaudits/2026-11-17-069-step-up-attempt-budget-and-hq-device-expiry.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a066">
                <div class="post-meta"><span class="post-date">November 17, 2026</span><span class="post-tag">High Finding Fixed in 0.7.998D</span></div>
                <h2>API Key Generation &mdash; Fresh Password and Two-Factor Proof Added</h2>
                <p>An authenticated administrator session could mint a new API key without re-entering the account password or supplying a current two-factor code. Because an API key can act for a site outside the browser session and remain valid for weeks or months, creating one is a consequential action that needs fresh proof of control. The page already used the shared step-up check for three other actions; its visible password and two-factor fields belonged to offline posting rather than key generation, which made the missing protection easy to mistake for a protected flow.</p>
                <p>SNAPSMACK 0.7.998D moves key generation behind the existing password-and-two-factor boundary before any key material is created or stored, and gives the form its own labelled authentication fields. Regression coverage exercises the credential outcomes against a real in-memory user table and TOTP secret, pins the handler ordering, keeps the existing CSRF control in scope, and checks that credentials and plaintext keys are not exposed. The release ancestry was independently verified; installed-build verification and owner acceptance were not checked by this audit.</p>
                <p>Further step-up hardening is in review and will be published separately.</p>
                <a class="report-link" href="secaudits/2026-11-17-066-api-key-generation-requires-step-up.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a064">
                <div class="post-meta"><span class="post-date">November 11, 2026 &mdash; closed in source November 15</span><span class="post-tag">High Containment Finding Closed in Source</span></div>
                <h2>Breach Response &mdash; Detection Now Stops Authenticated API Writes</h2>
                <p>The integrity monitor could lock the administrator interface after detecting tampered files, but the machine-facing write surfaces did not consult that state. A site could say BREACH on its own dashboard while continuing to accept remote content, configuration and relationship changes. That was a HIGH containment failure: detection existed, but it did not contain the condition it detected.</p>
                <p>The incorporated gate now refuses authenticated writes while breach state is unresolved and fails closed when that state cannot be read. Safe reads remain available so fleet monitoring can still tell the owner what is wrong, and signed updates remain available so the owner can repair the site. Dedicated regression coverage exercises the three integrity states, read and write methods, authorization presence, exemptions, header fallbacks, default-deny fleet actions and placement before the individual API surfaces.</p>
                <p>This is closed in source, not declared deployed everywhere. The exact patch was independently reviewed and the full top-level PHP suite passed at integration. No installed site or live fleet member was placed into breach for this audit, and owner acceptance is not checked.</p>
                <a class="report-link" href="secaudits/2026-11-11-064-breach-response-api-write-gate.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a065">
                <div class="post-meta"><span class="post-date">November 8, 2026</span><span class="post-tag">Sweep Complete &mdash; Hardening Findings Open</span></div>
                <h2>Injection and Prepared Statements &mdash; 2,877 PDO Calls Classified</h2>
                <p>The sweep classified 2,877 production PDO call sites and hand-read the dynamic-looking patterns. It found no working SQL-injection path in the classified sites: no request superglobal reached SQL text, emulated prepares were disabled, and user values at inspected prepared statements reached SQL through placeholders. That is a strong result, but not a claim that injection is impossible; this was a source-pattern review at one fixed revision, not live payload testing.</p>
                <p>One MEDIUM semantic and performance issue remains open: percent and underscore characters in search terms retain SQL wildcard meaning. They cannot change the SQL grammar, but can widen a search and increase its cost. One LOW item remains open too: no central query-enforcement boundary. Two others, a server date unnecessarily interpolated into one query and a redundant integer-cast administrative re-query, were fixed and released in December; the report records how each was checked. Two additional shapes were recorded as trust assumptions rather than demonstrated defects.</p>
                <a class="report-link" href="secaudits/2026-11-08-065-injection-prepared-statement-sweep.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a063">
                <div class="post-meta"><span class="post-date">November 3, 2026</span><span class="post-tag">Boundary Passed &mdash; Policy Debt Open</span></div>
                <h2>Code Placement &mdash; Presentation Stayed in Skins, but the Boundary Still Has Gaps</h2>
                <p>The audited skin tree passed the central rule: thirty skins, one layout template each, no skin-owned JavaScript and no application-authority markers in those layouts. The review nevertheless found policy gaps around SVG and JSON content inspection, one relative cross-skin stylesheet import, and core files and identifiers that still name individual skins beyond what the existing quoted-slug ratchet can enforce.</p>
                <p>The differential release builder also had no path exclusion for changed PHP tests. A reviewed fix exists on a branch but is not incorporated into the current development line, so the register says OPEN rather than pretending that prepared code is shipped code. Marketing, network additions, large commits and vendored-file checks passed at their stated evidence level. Tests were read but not run for the original audit, and no installed site was checked.</p>
                <a class="report-link" href="secaudits/2026-11-03-063-code-placement-boundary-review.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a062">
                <div class="post-meta"><span class="post-date">October 21, 2026</span><span class="post-tag">Upstream Emergency Closed</span></div>
                <h2>PHP2Shell &mdash; The Infrastructure SNAPSMACK Relies On Was Patched and Checked</h2>
                <p>This was not a vulnerability or defect introduced by SNAPSMACK. CVE-2026-109618 and CVE-2026-109619 were critical flaws in the upstream PHP runtime, capable of reaching unauthenticated remote code execution before application code could defend itself. That meant no CMS patch, authentication rule, or plugin update could close the exposure: the runtime beneath SNAPSMACK had to be upgraded.</p>
                <p>The emergency response covered the infrastructure SNAPSMACK relies upon, including production sites, SMACK CENTRAL, forums, the skin registry and repository, directory services, and the Pixelfed applications. CT101 through CT106 were upgraded to PHP 8.4.27; CT107 and CT108 were rebuilt on PHP 8.5.12. Apache and application services were validated, both Pixelfed routes returned HTTP 200, and CT110 was confirmed to be MariaDB-only and outside PHP scope.</p>
                <p>Cloudflare&rsquo;s managed php2shell protections were confirmed active as defense in depth; patched PHP remained the primary fix. A thirty-installation integrity sweep found twenty-nine clean sites and one already-known deliberate hotfix, with no unexplained modifications or evidence of exploitation. The audit closes the infrastructure event without mislabelling an upstream runtime failure as a SNAPSMACK product flaw.</p>
                <a class="report-link" href="secaudits/2026-10-21-062-upstream-php-emergency-infrastructure-assurance.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a061">
                <div class="post-meta"><span class="post-date">October 19, 2026</span><span class="post-tag">High Authorization Findings Open</span></div>
                <h2>Fleet Enrollment &mdash; Database State Was Accepted as Proof of Step-Up</h2>
                <p>SNAPSMACK requires password-plus-two-factor step-up before a site joins a fleet. The audit found that the durable state created by that workflow was accepted as proof that the workflow had happened. A privileged operator with database access could manufacture the expected state and create a functioning relationship without completing the protected application ceremony.</p>
                <p>Three HIGH findings and one MEDIUM auditability finding remain open. The protocol needs a signed, scoped, short-lived grant whose signing authority is outside the database; both sides need independent approval provenance; and one append-only record must bind the two approvals to the relationship and its later revocation. The operating rule is already corrected: infrastructure access describes capability, not authorization, and no site may join a hub without explicit owner approval plus fresh protected authentication.</p>
                <p>No external exploitation or confidentiality loss was found. While the control remains open, the public report names the class, severity, status and remediation direction but deliberately omits database field names, request paths, payloads, relationship material and reproduction steps.</p>
                <a class="report-link" href="secaudits/2026-10-19-061-fleet-enrollment-step-up-provenance.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a060">
                <div class="post-meta"><span class="post-date">October 5, 2026 &mdash; closed October 6</span><span class="post-tag">Independent Findings Closed &mdash; Deferred Debt Named</span></div>
                <h2>Skin-Boundary Migration Integrity &mdash; The Security Fix Had to Preserve the Product Too</h2>
                <p>This incident began before the migration. The owner had explicitly prohibited database access, request routing, writes, remote calls, and reusable application behaviour inside independently packaged skins. Despite that rule, shared JavaScript-engine behaviour was put into skins. The violation surfaced when a JavaScript-engine defect was answered with a proposed TILEZ skin update: the wrong release target exposed that CMS-owned behaviour had been buried in TILEZ and prompted a review of the whole skin fleet. The necessary extraction then failed its rollout job. Legitimate presentation connections were removed before the CMS supplied and proved bounded replacements, while tests stayed green as backgrounds, navigation, saved settings, post viewers, routes, Blogrolls, footers, and defining skin interactions disappeared. The original boundary violation and the destructive recovery were both security-program failures.</p>
                <p>The independent review found two things the first audit missed. A declared PHP template whose filename contained <code>gitignore</code> skipped the top-level scanner even though it could still be packaged, signed, and rendered &mdash; a HIGH bypass, reproduced rather than theorised. And the original parity tests checked that the audit returned the right JSON fields without asserting that a route was actually covered. CMS 0.7.822D closes both: every declared template is scanned, and the parity half now fails on any new route fallthrough, any increased per-skin presentation-hook count, or any repaired baseline entry left behind.</p>
                <p>The audit closes honestly, not perfectly. At 0.7.823D, 43 strict-render route mismatches and 611 presentation-hook candidates remain as accepted, ratcheted debt. Live evidence showed those route figures were initially overstated: legacy core entrances currently serve the affected search, album, and collection pages, so the mismatch is latent rather than proof that each live page is broken. The CSS inventory mixes genuine omissions with intentional retirements, dynamic classes, and script hooks. Both inventories may shrink but cannot silently grow. The full 166-program regression directory and targeted security, wiring, and parity gates pass.</p>
                <a class="report-link" href="secaudits/2026-10-05-060-skin-boundary-migration-integrity.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a059">
                <div class="post-meta"><span class="post-date">September 28, 2026 &mdash; closed October 6</span><span class="post-tag">High Architectural Risk Closed</span></div>
                <h2>Skin Execution Boundary &mdash; Signed Presentation Is Not Trusted Application Code</h2>
                <p>Before this work, the skin tree held 254 PHP files and 109 of them touched the database. Presentation packages could also inspect requests, make routing decisions, and load executable behaviour directly. The strict schema-v2 runtime reduces that trust: the current skin tree has 30 PHP templates, receives bounded display data from CMS-owned controllers and view models, and contains no database, request, filesystem, process, or dynamic-include authority. Shared JavaScript and CSS are CMS-owned, inventoried, registered, and explicitly reviewed.</p>
                <p>Independent review verified the authority removal and found the filename bypass described in 060. That bypass is closed and regression-tested in 0.7.822D. Fourteen direct-engine-tag warnings remain named as registration cleanup; they point to reviewed CMS-owned assets and do not grant a skin executable authority. The audit closes the authority problem while explicitly transferring migration parity to 060 and the living operability record. It does not rewrite a painful rollout into a clean one.</p>
                <a class="report-link" href="secaudits/2026-09-28-059-skin-execution-boundary-and-asset-authority.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a058">
                <div class="post-meta"><span class="post-date">September 18, 2026</span><span class="post-tag">High Finding Closed &mdash; Same Day</span></div>
                <h2>Codebase Sweep &mdash; A Photo Editor That Mailed Its Key to Google, and a Restore That Never Looked Before It Unpacked</h2>
                <p>A full read of the current code, two reviewers working independently. The first pass rated the worst item &ldquo;medium&rdquo; on the theory that a hostile server would have to be involved. The second pass showed it was the ordinary path: SNAP SLAPPER&rsquo;s texture browser attached the site&rsquo;s API key to <em>every</em> image it fetched &mdash; thumbnails, full images, and the high-resolution download link, which is a Google Drive address by design. So every high-res texture download handed the key to Google. Depending on how the site had been set up, that key could be the full hub credential, not the read-only one the browser needs. Nobody stole anything that we know of; the bug simply talked to a third party it had no business talking to, with a credential in its hand. Re-rated HIGH.</p>
                <p>Fixed the same day and shipped in 0.7.724D. Image fetches now carry no credential at all and refuse anything that isn&rsquo;t a web address; the one request that does carry the key &mdash; the catalogue search on the configured site &mdash; is HTTPS-only and refuses to follow redirects. Two smaller items closed alongside: SMACK UP YOUR BACKUP&rsquo;s restore used to unpack a backup package wholesale before checking what was inside, so a damaged or crafted package could fill the disk before the restore even read the manifest &mdash; it now inventories every entry, checks free space, and refuses anything that looks like a decompression bomb, then cleans up after itself whether it succeeded or not. And a stale security test that had gone permanently red was corrected, along with two backup-tool tests that were quietly copying the operator&rsquo;s real site keys into a temp folder every time they ran. Twenty-nine new regression checks. The SLAPPER build in the field still has the leak until its next release; if you use the texture browser, that release is the one to take.</p>
                <a class="report-link" href="secaudits/2026-09-18-058-current-codebase-security-sweep.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a057">
                <div class="post-meta"><span class="post-date">September 16, 2026</span><span class="post-tag">Beta Cleared &mdash; Code Findings Closed</span></div>
                <h2>SNAP SLAPPER Windows Beta &mdash; Re-Verified as Installed</h2>
                <p>The day after the high-bit audit below, the actual installed package was checked file by file: 366 files listed, 366 on disk, every hash matching, nothing extra, nothing missing. The dangerous SVG parser is gone &mdash; not sandboxed, not wrapped, <em>gone</em>: SVG is refused at the file picker, the engine refuses it before any image library sees it, and the Qt SVG runtime files are not in the package. Convert to PNG first. The install folder no longer lets ordinary users write into it, which matters for a program that loads libraries from the folder it lives in. Project files are fully validated before anything on disk is touched. 94 + 90 + 43 tests green; dependency audit clean.</p>
                <p>What&rsquo;s left is not code. The executable carries no Microsoft-recognised publisher certificate, and it never will: we are not paying a third party every year so Windows will stop calling our software presumptively untrustworthy. The report says so plainly. SNAPSMACK releases are signed with our own key &mdash; the same Ed25519 signature the CMS updater and SMACKBACK already verify on every package &mdash; and that is the publisher identity we stand behind. Windows will show its warning on first run. That is Windows&rsquo; choice, not a hole in the software.</p>
                <a class="report-link" href="secaudits/2026-09-16-057-snap-slapper-windows-beta.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a056">
                <div class="post-meta"><span class="post-date">September 15, 2026</span><span class="post-tag">Critical Findings Closed</span></div>
                <h2>SNAP SLAPPER High-Bit Build &mdash; Hostile Images, In-Process Decoders &amp; the Unsigned Package</h2>
                <p>SNAP SLAPPER grew real 16-bit and RAW support, which means it grew real native image decoders &mdash; the exact kind of code that a booby-trapped file goes after. This audit rated it CRITICAL, twice over. First: the pinned Qt line carries a vendor-confirmed memory bug in its SVG parser, and a user-opened SVG layer reached it directly. Second: the RAW and high-bit decoders ran inside the editor&rsquo;s own process with no memory or time ceiling, so a hostile TIFF or EXR could take the whole program down &mdash; or worse &mdash; before the editor had any say. Three HIGH items around them: an unsigned package sitting in a folder any user could write to (drop a fake DLL beside the exe and it loads), RawTherapee found by searching the system path (a fake one earlier in the path wins), and imported projects that could trigger file decoding before the project had been fully checked.</p>
                <p>Every code finding was fixed overnight and the next day. Decoding now happens in separate worker processes with hard memory and time limits, killed on overrun, so a hostile file can crash a worker and nothing else. Caches carry integrity tags. Hostile project archives are rejected before extraction. External tools need explicit approval and their integrity is checked. The SVG parser was removed outright the next day (see 057 above). Verified with packaged accept/reject tests against real hostile files. The one non-code item &mdash; signing &mdash; is handled at public release, as 057 explains.</p>
                <a class="report-link" href="secaudits/2026-09-15-056-snap-slapper-high-bit-release.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a054">
                <div class="post-meta"><span class="post-date">September 2, 2026 &mdash; closed September 18</span><span class="post-tag">Critical &amp; High Findings Closed</span></div>
                <h2>Desktop &harr; CMS &mdash; Can a Hole in One Half Be Used to Screw the Other?</h2>
                <p>The question was asked plainly: could a compromised blog push a miner or ransomware down to the desktop tools, and could a booby-trapped image run code in the photo editor? Four reviewers, six chokepoints, both directions. The server held: uploads are re-encoded (which strips hidden payloads), HTML goes through a real allowlist, skins are signed, and no server path can be pointed at the internal network. The desktop side had never had that kind of pass, and it showed. Three things mattered. A tampered profile file could quietly send a real posting key to an attacker&rsquo;s address, because the tool acted on whatever URL the file said &mdash; CRITICAL. The sorting tool (GYSS) ran its interface with no content-security policy and had a privileged file-write that could overwrite another tool&rsquo;s executable for the hub to launch later &mdash; the cleanest code-execution chain in the set. And server-supplied images reached native decoders with no size ceiling or format check.</p>
                <p>All of it is closed in code. Profile URLs must match the file they live in; discovery refuses to send the hub&rsquo;s key anywhere but a clean HTTPS origin, and validates every node the hub names. GYSS got a real content-security policy, its file-write is jailed and refuses executables, and the hub checks each tool&rsquo;s fingerprint before launching it. Decoding moved into a shared safe-open module and, in SNAP SLAPPER, into separate bounded worker processes. Every request that carries a key now refuses to follow redirects. One item was built and then deliberately dropped: signing backup packages. The owner&rsquo;s backup in the owner&rsquo;s cloud is theirs, not ours to vouch for. What stays is that our tool is careful with the owner&rsquo;s disk while unpacking one. Three items remain as decisions rather than defects &mdash; whether the credential vault should be mandatory, server-side enforcement of key scope, and a domain rule for discovered nodes &mdash; and they&rsquo;re listed in the report as exactly that.</p>
                <a class="report-link" href="secaudits/2026-09-02-054-desktop-cms-attack-surface-duty-of-care.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a053">
                <div class="post-meta"><span class="post-date">September 2, 2026 &mdash; closed September 18</span><span class="post-tag">No Critical or High &mdash; Closed</span></div>
                <h2>The Shared Content Store &mdash; New Local Database, Same Standard</h2>
                <p>The desktop tools grew a shared local database so the long-form editor can compose posts offline and record what it published. A new local database with file writes, new outbound calls, and cross-tool access to stored keys is new attack surface, so it got a full pass before it went near a live site. Result: clean. No Critical, no High. Three mediums and lows: the media store built filenames without containing them (an extension could escape or plant an arbitrary type) &mdash; fixed, filename jailed, image types allowlisted; full-EXIF originals with GPS were being copied into a shared, backup-eligible store &mdash; resolved by not copying at all (the tool records what it posted, it does not hoard the owner&rsquo;s files); and the sorter could report &ldquo;ok&rdquo; when resuming against a same-named different site &mdash; fixed to say not-found.</p>
                <p>The report is also honest about its own shortcomings: it reviewed a diff, and a diff review cannot find a hole that already existed in code the diff didn&rsquo;t touch. That&rsquo;s why 054 (above) followed the same day as a full-surface pass. The leftovers closed later: a silent failure in the library recorder now logs; a same-photo-in-two-posts case now keeps both; and the suite-wide rule that a request carrying a key never follows a redirect.</p>
                <a class="report-link" href="secaudits/2026-09-02-053-desktop-suite-audit-fixes-branch.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a055">
                <div class="post-meta"><span class="post-date">September 5, 2026</span><span class="post-tag">High Findings Closed</span></div>
                <h2>Release Packages Shipped Dev Directories &mdash; and the Integrity Monitor Vouched for Them</h2>
                <p>A routine FTP look at a live blog turned up folders that had no business being there: our own regression tests, developer scratch space, and a stale copy of the release-packaging tooling &mdash; on every install in the fleet. Nobody attacked anything; our packager shipped them, and nothing ever cleaned them off. The audit&rsquo;s real headline was worse than the folders: SMACKBACK, the file-integrity monitor whose whole job is flagging files that don&rsquo;t belong, had been <em>guaranteeing</em> them &mdash; because its baseline blessed whatever was on disk the first time it looked. A scanner that mints trust from disk at first sight cannot catch what shipped before it looked. The one genuinely dangerous possibility &mdash; that the fleet&rsquo;s release-signing key had ridden along inside the packaging folder &mdash; was checked first, by direct inspection of the live servers: absent everywhere. It is excluded from packaging by construction and never shipped.</p>
                <p>The fix landed at every layer at once. The packagers now exclude the dev directories <em>and</em> refuse outright to produce a release if any dev path somehow reaches the final package. SMACKBACK now treats those directories as never-trust paths: they can never enter its baseline no matter how they arrive, previously-absorbed entries are purged, and anything found there is reported in its own loud bucket. Updates now remove the leaked directories themselves, using a deletion list fixed inside signed code &mdash; never something a server can be told to delete remotely &mdash; and the web server returns not-found for those paths independently of cleanup. Deployed fleet-wide the day after the audit: the folders vanished from every install automatically, with zero admins locked out, verified live. Twenty-six regression checks pin every layer so this class stays dead.</p>
                <a class="report-link" href="secaudits/2026-09-04-055-release-package-dev-dir-leak.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a052">
                <div class="post-meta"><span class="post-date">August 27, 2026</span><span class="post-tag">Preventive Finding Closed</span></div>
                <h2><code>llms.txt</code> &mdash; When Descriptive Data Looks Like Instructions</h2>
                <p><code>llms.txt</code> does not execute code. The risk starts when an outside AI agent reads machine-oriented documentation, mistakes untrusted text for instructions, and has permission to run commands. SNAPSMACK&rsquo;s generated file contained no installers, packages, fetch-and-run commands, or <code>llms-full.txt</code>, so this audit did not uncover a live command payload. It did find the boundary worth fixing before somebody had a reason to abuse it: the site name, description, and configured URL were inserted directly into agent-readable Markdown. A poisoned setting could manufacture headings, arbitrary links, role-labelled prompt text, or command-shaped prose for a badly sandboxed agent to follow.</p>
                <p>Release 0.7.575 makes those fields inert. Names and descriptions become single-line, length-bounded descriptive text; Markdown controls and publisher links are removed; descriptions containing prompt overrides, role injection, install commands, command substitution, or fetch-and-run syntax are omitted. Site URLs must be valid HTTP or HTTPS addresses with no credentials or control characters. Generated links are limited to the current site and hard-coded SNAPSMACK attribution, and SNAPSMACK continues not to publish the much larger <code>llms-full.txt</code> surface. Twenty-one regression checks pin the boundary. The detailed report also corrects an initially over-broad proposal: SMACKBACK protects the shipped generator, while each site&rsquo;s generated output is compared with that site&rsquo;s expected content rather than one impossible universal hash.</p>
                <a class="report-link" href="secaudits/2026-08-27-052-llmstxt-agent-execution-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a051">
                <div class="post-meta"><span class="post-date">August 25, 2026</span><span class="post-tag">Serious Findings Closed</span></div>
                <h2>Multisite Federation &mdash; Cross-Blog Trust, the Public Directory &amp; SNAP SLAPPER</h2>
                <p>SNAPSMACK blogs can now connect into a hub-and-spoke network &mdash; one blog sends commands to the others &mdash; and photoblogs.fyi runs a public directory blogs can opt into. Both are exactly the kind of new machinery worth attacking, so they got a dedicated review: four reviewers reading the shipped code in parallel, every finding re-checked by hand. The engine itself &mdash; the cryptographic signatures on federated messages, the outbound requests, the remote-job runner &mdash; held up. Two serious issues were in the access-control layer around it. First, because a hub and a spoke share one secret key, and four hub commands weren&rsquo;t checking that the caller really was the hub, a spoke &mdash; or an attacker who had compromised one &mdash; could turn its own key around and, on the hub, mint a posting credential, read the email address and IP of everyone with a pending comment, add posts, or rewrite the blogroll. All four now require the caller to be the hub, the same check every other command already carried.</p>
                <p>Second, the public directory sign-up had no login and trusted whatever was posted to it, so anyone could overwrite an approved listing with their own content &mdash; and it stayed live &mdash; or delist any blog by address. The hub now verifies every request by calling the site back and reading the listing <em>straight from the site itself</em>, so a forged submission can only make the hub re-read that blog&rsquo;s own truth: it cannot inject content, and it cannot remove a site that still lists itself. New members still wait for human review. Three more were closed alongside: a hub-to-spoke image fetch that could be pointed at the private network, a photo-editor build (SNAP SLAPPER) that shipped the fleet&rsquo;s credential code it never runs &mdash; no secret was ever embedded in it &mdash; and two minor items, a directory tracking-beacon trick and a one-in-a-million join-key race. Closed in 0.7.559, and published here only after the fix was live on every blog &mdash; because a working description of an unpatched hole is the opposite of protecting the people running these sites.</p>
                <a class="report-link" href="secaudits/2026-08-25-051-multisite-federation-and-snap-slapper.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a050">
                <div class="post-meta"><span class="post-date">August 21, 2026 &mdash; corrected September 26</span><span class="post-tag">Correction &mdash; Contained, Open Items Named</span></div>
                <h2>CMS Architecture Assessment &mdash; Direct-Access Guards &amp; Content-Model Integrity</h2>
                <p>Where 047 and 048 reviewed the code line by line and against a live target, 050 was a structural review of the whole CMS against established publishing, media-library, database, recovery, security and federation patterns. It closed one security finding. Sensitive server-side includes &mdash; <code>updater.php</code>, <code>release-pubkey.php</code> (the release-signing public key), <code>skin-registry.php</code>, <code>manifest-inventory.php</code> and the real authentication include <code>auth-smack.php</code> &mdash; carried no PHP execution guard of their own; only <code>smackback.php</code> did. They relied on a single Apache <code>&lt;FilesMatch&gt;</code> deny-by-name list, which evaporates on nginx or any host ignoring <code>.htaccess</code>, leaving each include reachable as its own URL. The list had also drifted: it named dead <code>login</code>/<code>auth</code> entries and omitted <code>auth-smack.php</code>. Severity was medium (a trust-boundary/defence-in-depth gap, not RCE and not a direct leak &mdash; <code>db.php</code> does not echo). Release 0.7.544 adds a server-agnostic 403 direct-access guard to each include and reconciles the <code>&lt;FilesMatch&gt;</code> list to the files that actually ship. The code is released; per-installation verification via the updater/repair path is recorded as pending.</p>
                <p><strong>Correction, September 26, 2026.</strong> The paragraph above was wrong: the guard fix did not ship in 0.7.544. It was written on August 20 and then left on a branch that was never merged, so no release carried it. We found this on September 26 while closing this audit out, and checked every site in the fleet the same day: on all 28 that answered, the web server refused direct requests for the four sensitive files, and <code>auth-smack.php</code> only redirected to the login page. Nothing was exposed. The guard itself now ships in 0.7.759D, where a direct request to any of the five files gets a 404 on any web server, and a regression test fails the build if the guard is ever missing again. The finding is <em>contained</em> until every site is on 0.7.759D and re-checked. &ldquo;Dispositioned&rdquo; in the original label meant every finding had been given an outcome &mdash; fixed, verified, or deferred with an owner &mdash; not that everything was fixed. Six findings remain deferred; they are named in the report and will be disclosed here as each is fixed.</p>
                <p>A long-open data-integrity check for orphaned community records (comments, likes, reactions with no valid parent) was verified against the highest-risk site&rsquo;s database: zero true orphans (comments 3819&rarr;0, likes 4&rarr;0), 9,975 images reconciled against 9,975 posts. It is disclosed with the mistake made during it: an earlier diagnostic used a posts-only definition of &ldquo;orphan&rdquo;, which is wrong because engagement keys to the image identifier by design; that assumption mis-flagged ~1,904 valid comments, which were briefly removed and then restored from backup before the corrected, display-aware check ran clean.</p>
                <p>The review&rsquo;s foundational finding is architectural, and an earlier audit missed it while reporting the code clean: the CMS had no single enforced definition of a published item &mdash; legacy solo publishing stored a photograph as a bare image row rather than a post, so publication state, ownership, dates, engagement, collections and federation identity had no one home. That is a data-model question a code review does not surface; its remediation (post-model inventory and transactional conversion, 0.7.534D onward) is in progress, not finished. Of eight findings dispositioned, the two closed here are disclosed; the remainder &mdash; including further hardening of administrator authorization and URL routing &mdash; are deferred with owners and deliberately not mapped in public until they are fixed and can be disclosed the same way. The review process itself was corrected, not just the finding: our internal compliance standard now requires a comparative review to produce a cited platform-by-platform matrix and a deviation register &mdash; it cannot report &ldquo;clean&rdquo; from internal knowledge alone &mdash; and adds explicit data-model invariants, so a missing post object or an unbenchmarked architecture is a gated check a future review must clear.</p>
                <a class="report-link" href="secaudits/2026-08-21-050-cms-architecture-assessment.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a049">
                <div class="post-meta"><span class="post-date">August 18, 2026 &mdash; updated September 26 and December 25</span><span class="post-tag">Closed &mdash; Open Items Named</span></div>
                <h2>CMS Compliance, Image Handling &amp; the Missing Content Invariant</h2>
                <p>SECAUDIT 049 began as a conventional CMS and image-handling review. It confirmed strong controls around database parameters, escaping, security tokens, authentication, signed updates, upload naming, raster validation, and derivative generation. It also found real hardening gaps: public error disclosure, inconsistent live security-header delivery, no universal pre-decode pixel budget, uneven upload-directory execution guards, and no safe policy for administrator-uploaded SVG branding. Current source closes the code findings: visitor errors are generic, upload directories share one execution guard, local images have a pre-decode 4K ceiling, and branding SVG is strictly sanitised or rejected. Deployment and active-fleet verification remain recorded rather than being quietly marked complete.</p>
                <p><strong>Update, September 26, 2026.</strong> A fleet-wide check on September 26 found no site leaking error details. Security headers (HSTS and Content-Security-Policy) were missing on 12 of 28 sites, varying from one check to the next, because only the CMS's own code sent them and that step was being skipped. From 0.7.759D the web server sends them on every response as well; this stays open until every site passes a re-check. Community sign-in and email-link tokens were still stored in plain text &mdash; an item this audit handed to 050 and 050 never picked up &mdash; and are now stored as SHA-256 hashes in 0.7.759D. &ldquo;Escalated&rdquo; in the original label meant the missing content invariant was passed to a larger review (050), not fixed. It is still not finished: publishing paths that created photographs without posts are closed in 0.7.759D, but five sites have not yet been converted.</p>
                <p><strong>Update, December 25, 2026.</strong> This audit is now closed, with a closing record that goes through each step it proposed and says what happened to it. Two things we said here were wrong. From August 21 this summary said local images had a 4K size check before decoding. That check had been written, but nothing called it, so there was no such limit until 0.7.1016D on December 5, when every upload began to be checked for its real type and its size (at most 16 megapixels) before it is stored or decoded. And the September 26 update above says the web server sends both security headers from 0.7.759D. Three days later, in 0.7.773D, the web server&rsquo;s Content-Security-Policy line was removed; since then that header comes from the CMS alone. In November every CMS site&rsquo;s homepage was measured sending both headers, and the sign-in page, which was missing Content-Security-Policy on 15 of 30 checks, was fixed in 0.7.992D. Sign-in pages have not been measured on live sites since. Still open: snapsmack.ca itself sends neither header (SS-1274), and a few smaller items have no ticket yet. The closing record lists them, along with what we did not check.</p>
                <p>The more important finding was architectural and should have been caught sooner. SNAPSMACK had no single enforced definition of a publishable content unit: legacy solo publishing could treat a photograph as both media and the post itself, while newer group and longform features used a separate post record. That allowed publication state, dates, ownership, engagement identifiers, collections, and federation identity to acquire competing meanings. Releases 0.7.534D through 0.7.536D added inventory and transactional conversion tooling, but the first diagnostic then made the opposite mistake: it treated valid images selected in a draft longform post bucket as old-style posts. Current source reports bucketed and unassigned longform media separately and prohibits photo-to-post conversion outside SMACKONEOUT. The repair is not being misrepresented as proof that the architecture is finished.</p>
                <p>The first draft also wrongly described the intentionally dormant stable track as a fleet-delivery failure. No production installation runs on that track, so the claim was withdrawn. The legitimate delivery question is whether every active development/live installation receives and demonstrates the required controls. The corrected scorecard, the architectural limitation, the remaining verification work, and the limits of this review are all preserved in the report. SECAUDIT 050 is the dedicated comparative assessment of the complete CMS architecture against established publishing, media-library, database, security, recovery, and federation patterns.</p>
                <a class="report-link" href="secaudits/2026-08-17-049-cms-compliance-and-image-handling.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
                <a class="report-link" href="secaudits/2026-08-17-049-steps-forward.pdf" target="_blank" rel="noopener">Read the closing record &rarr;</a>
            </article>

            <article class="post" id="a048">
                <div class="post-meta"><span class="post-date">August 15, 2026</span><span class="post-tag">Serious Findings Closed</span></div>
                <h2>Live Penetration Test &mdash; Installer, Bootstrap, JSON-LD &amp; Editor Boundary</h2>
                <p>SNAPSMACK&rsquo;s first live penetration test attacked a disposable 0.7.527D installation as both an unauthenticated visitor and a compromised content-only editor. It confirmed two critical installation-state failures, one high-severity JSON-LD script-injection flaw, and one medium-severity editor-boundary gap. The test also exercised the major controls added after SECAUDIT 047 and confirmed that upload restrictions, signed downloads, sensitive-file blocking, traversal protection, session handling, login behaviour, reset throttling, and destructive-action security tokens held up.</p>
                <p>The critical installer and bootstrap exposures, the script-injection path, and the missing editor restrictions were corrected in 0.7.528D and verified on the upgraded live site. Two additional LOW findings were also closed there. The report transparently records that HSTS and Content-Security-Policy did not reach upgraded installations through the original protected-file delivery path; their shipping correction is tracked separately and remains subject to live response-header verification.</p>
                <a class="report-link" href="secaudits/2026-08-15-048-live-penetration-test-0.7.527.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a047">
                <div class="post-meta"><span class="post-date">August 14, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Full Multi-Dimension Audit &mdash; Authentication, Recovery, Federation &amp; Uploads</h2>
                <p>Nine focused reviewers examined the live 0.7.525 development code across authentication, authorization, SQL injection, path handling, uploads and code execution, federation and server-side requests, cross-site request forgery, secrets and updates, and cross-site scripting. The review found four critical, seven high, three medium, and nine low issues. The most serious included editor accounts reaching administrator powers, recovery kits writing executable files, federated actors claiming another server&rsquo;s identity, media uploads accepting executable content, and destructive admin actions reachable without a security token.</p>
                <p>The remediation established a central administrator boundary, confined recovery imports, bound federation signatures and comment changes to their real actors, protected mutation links with security tokens, restricted uploads to verified images, generated unique per-site download secrets, hardened the Hub login, and closed the identified script-injection and server-side request paths. An adversarial follow-up found four sibling and race-condition gaps; those were closed as well. The narrow updater fail-open edge case remains documented as a deferred low-risk item because changing the fleet&rsquo;s sole repair path requires a separate deliberate review.</p>
                <a class="report-link" href="secaudits/2026-08-14-047-full-multidimension-audit-0.7.525.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a046">
                <div class="post-meta"><span class="post-date">August 14, 2026</span><span class="post-tag">Process Corrected</span></div>
                <h2>Audit Process Correction &mdash; Stale-Branch Simulation &amp; Clean Release Delta</h2>
                <p>Claude was asked to perform a live penetration test. What it initially delivered was a simulated multi-agent source review, not attacks against a running installation, and the review targeted code roughly 400 versions behind the release under examination. That output could not support claims about the live product. Its findings were invalidated, its stale patches were not released, and its hypotheses were retained only as a checklist for a proper review against current code.</p>
                <p>A separate line-by-line review of the real 0.7.524D-to-0.7.525D shipping delta remained valid and found no security defects. The broad current-code review was rerun as SECAUDIT 047, and the genuine live penetration test followed as SECAUDIT 048. We are publishing 046 because mistakes in the audit process belong in the security record too; removing the number or quietly relabelling the simulation would be less honest than showing what failed and how it was corrected.</p>
                <a class="report-link" href="secaudits/2026-08-14-046-release-524-525-delta-and-full-audit-consolidation.pdf" target="_blank" rel="noopener">Read the full process record &rarr;</a>
            </article>

            <article class="post" id="a045">
                <div class="post-meta"><span class="post-date">August 13, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Pixelix Live Test &amp; Release Lifecycle</h2>
                <p>The real-device contract now works: Pixelix registered, passed through the normal password and two-factor login, received owner consent, staged a photograph as a private draft, updated its ALT text, published it, refreshed the profile, and loaded the resulting thumbnail. The final compatibility patch also stopped optional settings, account, city-search and collections calls from falling through to HTML errors.</p>
                <p>The successful post did not make the first pass clean. It found five follow-up items: abandoned media and OAuth records had no expiry cleanup; a read token could request an unpublished post by numeric ID; bearer rows with a missing access-token deadline failed open; code redemption and refresh rotation were not atomic under concurrency; and the same public 520D tag had been moved repeatedly after deployment.</p>
                <p>All five are closed. A bounded seven-day draft-media lifecycle removes abandoned files and OAuth residue safely; client status reads are published-only; null-expiry bearers are rejected and legacy rows revoked; token redemption and rotation use locked, conditional single-winner updates; and Smack Central now burns every release identifier into a permanent ledger before publication while recording its source commit, checksum and signature. The 520D history cannot be made immutable retroactively, but that identifier is retired and the packaging path now refuses reuse.</p>
                <a class="report-link" href="secaudits/2026-08-13-045-pixelix-live-interoperability-and-release-lifecycle.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a044">
                <div class="post-meta"><span class="post-date">August 13, 2026</span><span class="post-tag">Closed</span></div>
                <h2>THE HUB &mdash; Shared Profiles, Prompts, and the Launcher Boundary</h2>
                <p>The shared profile and Gemini-prompt stores held up: filenames are confined, writes are atomic and recoverable, migrations are repeatable, and no new network or shell surface was introduced. An independent adversarial pass did, however, overturn the first review&rsquo;s low-risk rating on the launcher. THE HUB searched for wildcard-matched programs inside the same folder tree GYSS is allowed to write. A compromised GYSS window could plant a program there and make it appear installed. Hub 0.1.2 removes and defensively rejects those in-jail wildcard searches.</p>
                <p>The follow-up closes the architectural remainder too. GYSS&rsquo;s privileged file commands can now reach only <code>shared_library</code> and its own <code>config_files\gyss</code> data. The sibling SYBU and COLD SNAP executable directories are outside that allowlist, including when addressed by exact path. A Rust regression test pins the legitimate data paths and rejects executable, lookalike-directory and traversal paths.</p>
                <a class="report-link" href="secaudits/2026-08-13-044-hub-readside-shared-profiles-and-prompts.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a043">
                <div class="post-meta"><span class="post-date">August 13, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Pixelix Posting &amp; OAuth &mdash; GRAMOFSMACK Only</h2>
                <p>GRAMOFSMACK can now accept photo and carousel posts from Pixelix through a deliberately narrow Pixelfed-compatible API. The connection uses owner-approved OAuth, expiring access and refresh credentials, explicit read/write scopes, administrative disconnect, and the existing owner switch for offline posting. Other SNAPSMACK install modes fail closed.</p>
                <p>The first security pass found six issues before release: one authorized client could claim another client&rsquo;s staged media; public client registration lacked a throttle; public discovery attempted database schema changes; concurrent uploads could race the hourly posting cap; refresh credentials had no hard lifetime; and recorded scopes were not enforced. All six are remediated. Media is bound to its originating OAuth connection, registration and posting limits are serialized, schema work stays in the updater, refresh credentials expire after 90 days, and every bearer route checks its required scope. Targeted syntax and regression gates pass; a real Pixelix device and live-database concurrency run remain rollout checks.</p>
                <a class="report-link" href="secaudits/2026-08-13-043-pixelix-oauth-and-gram-client-posting.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a042">
                <div class="post-meta"><span class="post-date">August 7, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Desktop Tools &mdash; What &ldquo;Already Fixed&rdquo; Was Hiding</h2>
                <p>Three days earlier we fixed a problem where a desktop tool could send your password or your access key across the internet unencrypted, and we wrote that the fix covered five tools at once. The fix was real. The claim that it covered five tools was not. The repair lived in a shared piece of code, and a shared safety check only protects the tools that actually call it &mdash; three of them never did. Nothing in the code could tell the difference between &ldquo;protected&rdquo; and &ldquo;never connected up&rdquo;, so the record said everything was fine while three tools carried on exactly as before.</p>
                <p>Unzucker, the Instagram importer, sent its access key in the clear on every request if the blog address began with <code>http</code> instead of <code>https</code>. Smack Up Your Backup was worse: it sent your actual <strong>admin password</strong> that way, from two separate places &mdash; one of which was the exact file an audit had flagged a week before and a later audit had marked as fixed. Smack Your Batch Up sent its key unchecked from three different screens. All are now checked before anything is sent. The password paths <em>refuse</em> outright, because a key can be cancelled and reissued but your password cannot be without locking you out of your own site. The key paths warn clearly and ask you to confirm. Connecting to your own computer for testing is unaffected.</p>
                <p>Two smaller things in Unzucker were fixed at the same time. If your computer's password store was unavailable &mdash; locked, or missing on that system &mdash; saving your settings quietly threw the access key away instead of falling back to storing it, so the tool came up blank next time with no explanation. And its settings file, which holds that key when no password store exists, was readable by any other account on the machine; it is now owner-only, as the equivalent file in FLKR FCKR already was.</p>
                <p>The lasting change is in how this is tested. The new checks do not just confirm the safety code works &mdash; they confirm each tool actually calls it, before the credential is sent, in every place a connection is made. Tests that only checked the safety code itself would have passed happily throughout the entire period these tools were exposed. One tool, Oh Snap, has not been examined yet and is scheduled next. No exploitation is known; these are single-operator tools and an attacker would need to be positioned on the network between you and your own server.</p>
                <a class="report-link" href="secaudits/2026-08-07-042-desktop-transport-coverage-unzucker-suyb-sybu.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a041">
                <div class="post-meta"><span class="post-date">August 7, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Download Links &mdash; Escaping Is Not Validation</h2>
                <p>SNAPSMACK lets you attach a download link to a photograph, pointing at a full-resolution copy on Google Drive, OneDrive or anywhere else. That link can be set by the desktop posting tools over their scoped key. Nothing checked what <em>kind</em> of link it was. A link does not have to point at a file &mdash; it can be written so that clicking it runs code in the visitor's browser instead, and that code runs as though it came from your site.</p>
                <p>What makes this one worth reading is why it survived review. The page that draws the download button did pass the link through an escaping function, and escaping is a genuine defence &mdash; it stops a value breaking out of the surrounding HTML. But it works by neutralising particular characters, and this kind of malicious link contains none of them. The code looked defended, was defended against a different problem, and read as correct. Elsewhere, the floating social dock re-read the same link and printed it with no protection at all.</p>
                <p>All four places &mdash; the two that store the link and the two that display it &mdash; now require it to be an ordinary web address before it is used. The two that display it re-check rather than trusting what is already saved, because links stored before this release are still in the database. If a stored link fails the check, the button quietly falls back to SNAPSMACK's own internal download instead of disappearing.</p>
                <p>This was found while reviewing the IndieWeb markup added the same day, which turned out to be sound &mdash; and which had already closed a similar gap on the social dock's profile links on its way past. No exploitation is known: it needs a bad link to have been stored in the first place, and a visitor to click the download button.</p>
                <a class="report-link" href="secaudits/2026-08-07-041-download-url-scheme-and-indieweb-identity-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a004c">
                <div class="post-meta"><span class="post-date">August 7, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Smack Up Your Backup&rsquo;s First Review &mdash; Closed at Last</h2>
                <p>The backup tool&rsquo;s first security review was done back in April. Its findings were fixed over the following months, but the report itself was never updated and never posted here &mdash; so the earliest audit of the tool that holds your server passwords has been the one thing missing from this page. This closes it, with every original finding re-checked against the code as it stands today rather than taken on trust from a later report.</p>
                <p>The one that reads alarmingly in the original is a Google service-account key &mdash; the credential that lets the tool upload to your Drive &mdash; sitting loose in the tool&rsquo;s folder, where the ignore rules would not have stopped it being committed. The April report said, correctly, that if such a key has ever been committed it must be treated as public and rotated immediately. <strong>It never was.</strong> Checking the entire history of the repository, on every branch, turns up no commit of that file at any point. The risk was real &mdash; it was one careless command away from being published &mdash; but the key was never exposed, no rotation was ever needed, and the recommended ignore rule was adopted word for word.</p>
                <p>Of the other four: passwords stored with reversible encoding are now in the passphrase-locked vault that arrived with the August review of the same tool. An unescaped filter that could break a Drive query is escaped. A debug log that quietly recorded activity to a file beside the program on every machine is gone entirely.</p>
                <p>One is <strong>not</strong> fixed, deliberately, and this page would be worth less if it did not say so. FTPS certificate checking is still off by default. Most photographers running this are on inexpensive hosting that ships self-signed or expired certificates, and switching validation on would break the majority of real setups on the first connection &mdash; trading one bad outcome for another. The answer is not to demand a perfect certificate; it is to remember the certificate your server presented the first time and warn you if it ever changes, which is exactly what the tool already does for SFTP. <strong>Built 2026-09-20 (SUYB 0.7.44)</strong>, with one twist the SFTP version did not need: cheap hosts renew their certificate every 60&ndash;90 days, so a naive &ldquo;it changed!&rdquo; alarm would fire on every site every couple of months and train everyone to click through. SUYB now checks whether the <em>new</em> certificate is one a public authority vouches for &mdash; if so it is a renewal and is remembered silently; if not, it stops before your password is sent and shows you both fingerprints.</p>
                <a class="report-link" href="secaudits/2026-08-07-004-closure-suyb-first-review.pdf" target="_blank" rel="noopener">Read the closure record &rarr;</a>
            </article>

            <article class="post" id="a040">
                <div class="post-meta"><span class="post-date">August 6, 2026</span><span class="post-tag">Closed</span></div>
                <h2>FLKR FCKR &mdash; Credentials at Rest, in Transit, and Trusted Paths</h2>
                <p>FLKR FCKR moves a Flickr export into a photo blog. Worth saying plainly, because the name suggests otherwise: it holds no Flickr credentials at all &mdash; it reads the export folder Flickr gave you, off your own disk. What it does hold is the key to <em>your</em> blog. Four findings, all closed.</p>
                <p>The one that mattered was not in this tool alone. When an action needs more than the tool's ordinary permissions, it asks for your account password and a two-factor code and sends them to your blog. That shared piece of code never checked whether the address was encrypted. If a blog address had been entered as <code>http</code> rather than <code>https</code>, your <strong>password and a live two-factor code</strong> crossed the network in the clear, and a code stays usable for the rest of its short window. It now refuses outright &mdash; not a warning, a refusal &mdash; because unlike an access key, a password cannot simply be cancelled and reissued. Connecting to your own machine for testing is unaffected.</p>
                <p>Second, the tool's access key was stored on disk with encoding rather than encryption &mdash; reversible by anyone who had the folder. It now uses the same passphrase-locked vault built for Smack Up Your Backup: your passphrase is never written anywhere, so a copy of the folder is no longer enough. Lose the passphrase and nothing is destroyed; paste the key again or issue a new one. The tool must be rebuilt for this to reach you.</p>
                <p>Two server-side items closed alongside. The blog stored image file paths exactly as the tool sent them, and those same paths are handed to the delete function later when you remove a photograph &mdash; so an unchecked value was a delayed, arbitrary file deletion waiting for an ordinary action to trigger it. Paths must now name a file the upload endpoint itself wrote. And an imported comment's author link was stored without checking it was a real web address, which mattered because that link is later rendered as a clickable link. Both now validated on the way in.</p>
                <p>One thing deliberately <em>not</em> changed: imported photographs keep their EXIF data, including GPS coordinates, exactly as Flickr held it. An importer's job is to move your archive, not to quietly edit it. That is a settled decision, recorded in the report as such, and not a finding. No exploitation is known; the remaining findings require either local access to your own computer or a valid key and an open authorisation window &mdash; which in normal operation means you.</p>
                <a class="report-link" href="secaudits/2026-08-06-040-flkr-fckr-credential-transport-and-import-path-trust.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a039">
                <div class="post-meta"><span class="post-date">August 6, 2026</span><span class="post-tag">Closed</span></div>
                <h2>GET YOUR SHIT SORTED &mdash; Desktop Trust Boundary &amp; API Key Lifetime</h2>
                <p>GET YOUR SHIT SORTED is the desktop sorting tool. Its window displays information fetched from the blog it is connected to, and it also had three unrestricted commands for reading and writing files on the computer running it. Those commands accepted any location on disk, the window had no content-security policy, and a handful of values arriving from the server were displayed without being neutralised first. Individually each was minor. Together they formed a path: a blog that had been tampered with &mdash; or an unencrypted connection someone else was sitting on &mdash; could have caused the tool to write a file somewhere it should never write. No exploitation is known, and the tool is used by one operator on their own machine.</p>
                <p>The file commands are now confined to the tool's own data folder and reject any attempt to climb out of it. Every value arriving from the server is neutralised before display. Connecting over an unencrypted address now warns plainly that the key travels in the clear, and asks for a deliberate confirmation. Separately, the tool's API key was never checked for expiry &mdash; keys are issued with a lifetime of four weeks or less, but this handler honoured them forever. Reviewing that led to a sweep of every key-checking entry point in SNAPSMACK: three more had the same gap, and one accepted a key issued for a completely different tool. All four now verify both the key's type and its expiry.</p>
                <p>Two items remain open by decision rather than oversight. The tool still stores its key with encoding rather than encryption, which will be replaced by the same protected vault that closed the equivalent finding for Smack Up Your Backup. A content-security policy is prepared but needs testing against a running build before it ships. AI enrichment, which spends money with a third-party provider, now states the number of paid requests before a run begins and counts them as it goes; it remains unavailable unless AI has been deliberately enabled and cost accepted on the blog itself. Closed in 0.7.505D.</p>
                <a class="report-link" href="secaudits/2026-08-06-039-gyss-desktop-client-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a038">
                <div class="post-meta"><span class="post-date">August 5, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Gallery Skins &mdash; JavaScript Package Boundary</h2>
                <p>SNAPSMACK skins choose the site's look, while reusable browser behaviour belongs to a shared, reviewed engine library. The code followed that design most of the time, but the Gallery packager did not enforce it: several official skin folders still carried their own JavaScript, and a future package could have included a script, an inline event handler, or a remote script reference and still reached the signing step. The files we found were legitimate features, not malicious code. They exposed a missing rule at the publishing boundary.</p>
                <p>That rule is now absolute: a Gallery skin ships no JavaScript. The official skin-local copies have been removed or moved into SNAPSMACK's shared engine library, where one repair reaches every skin that uses it. A repository scanner checks for bundled files, inline scripts, event handlers, JavaScript links, remote scripts, and active embedded content. Smack Central runs that same check before it creates, signs, or publishes a package; any blocking finding stops the build. A signature now answers who produced the package, while the clean gate separately proves that the package obeys the no-JavaScript policy.</p>
                <p>The complete official skin set scans clean, the moved engines are registered in the core inventory, and the packager fails closed. No exploitation is known. Closed in 0.7.500D.</p>
                <a class="report-link" href="secaudits/2026-08-05-038-skin-javascript-package-boundary.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a037">
                <div class="post-meta"><span class="post-date">August 4, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Smack Up Your Backup Desktop &mdash; Credential Vault &amp; Transport</h2>
                <p>Smack Up Your Backup is the desktop app that copies your whole site &mdash; images, database, everything &mdash; down to your own machine and off to cloud storage. To do that job it has to hold real keys: your FTP password, your site admin password, scoped API keys, and your Google Drive and Box tokens. This audit looked at how it kept them, and how it talked to your server.</p>
                <p>The finding that mattered: those keys were sitting on disk with no real protection &mdash; plain text or trivially-reversible base64. Anyone who got hold of the backup folder (a lost laptop, a synced Dropbox, a shared PC) had working credentials to your site and your cloud backups. It now keeps every secret in a passphrase-locked vault (scrypt key derivation with Fernet encryption); lock it and the secrets are gone from memory, and switching it on leaves no plaintext copy behind. If the vault is locked or a write fails, it stops rather than quietly falling back to the old plaintext &mdash; it fails closed. Two smaller items closed alongside: the restore path can no longer be tricked by a doctored backup manifest into writing outside its target folder, and SFTP now remembers your server's identity on the first connection and warns you if it ever changes, which catches a machine-in-the-middle without needing anything from your host.</p>
                <p>One thing was left as-is on purpose: for plain FTPS, certificate checking stays off by default, because the budget shared hosts most photographers use ship broken or self-signed certificates and turning it on would simply break everyone's backups. That tradeoff is documented in the report, along with the fix &mdash; remembering your host's certificate on first use, the same trick used for SFTP, so you get tamper detection without needing your host to fix their certificate. Credentials closed in SUYB 0.7.19; the certificate memory shipped 2026-09-20 in SUYB 0.7.44 (see the 004 closure entry above for the renewal twist).</p>
                <a class="report-link" href="secaudits/2026-08-04-037-suyb-desktop-client-credential-and-transport-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a036">
                <div class="post-meta"><span class="post-date">August 4, 2026</span><span class="post-tag">Closed</span></div>
                <h2>SmackPress WordPress Migration &mdash; Import Sanitising</h2>
                <p>SmackPress is the tool that moves an existing WordPress blog into SNAPSMACK. This audit walked its whole path &mdash; the authenticated import API, the image upload, and the desktop client &mdash; before the first real blog was migrated. The core held up well: every database query is parameterised, the import key is a short-lived 256-bit token stored only as a hash, and uploaded images are re-encoded so they can't smuggle in code.</p>
                <p>The finding that mattered: a WordPress post body is raw HTML, and plugins inject all manner of things into it &mdash; including scripts. SmackPress was storing that HTML as-is, so anything hostile in a source post could have run on the new site for every visitor. It now passes every imported post and page through a strict allowlist that strips scripts, styles, iframes, event handlers, and <code>javascript:</code> links before anything is saved &mdash; verified against a dozen attack payloads. Two smaller items closed alongside: GIF uploads are now re-encoded like every other image format, and the desktop tool keeps your WordPress and API keys in your operating system's keychain instead of a plain file. Closed in 0.7.496.</p>
                <a class="report-link" href="secaudits/2026-08-04-036-smackpress-migration-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a035">
                <div class="post-meta"><span class="post-date">Updated July 28, 2026</span><span class="post-tag">Closed</span></div>
                <h2>IP SMACKER &amp; Login Shield &mdash; Client-Address Spoofing</h2>
                <p>A fleet check found impossible addresses in every site's shared ban table, including loopback and private-network addresses that could only belong to our own infrastructure. Tracing those records exposed a critical trust mistake: IP SMACKER and the login brute-force shield accepted forwarded-address headers without first proving the request had actually arrived through a trusted proxy. A scanner could therefore choose who was banned, rotate its claimed address to avoid the five-strike login limit, or deliberately lock out a victim.</p>
                <p>SNAPSMACK 0.7.451 closed the remotely exploitable spoofing path; 0.7.453 completed the shipped-code remediation. All four known ban writers and the shared-address rate limiters now use the mandatory trusted resolver and independently refuse infrastructure addresses as ban targets. Trusted proxies accept validated IP or CIDR entries, Configuration shows the observed peer and selected client, and permanent regression tests cover direct, tunnel, forged-header, and malformed-address cases. BREAK THE GLASS also preserves both the selected operator address and the observed network peer.</p>
                <p>The report is <strong>CLOSED in 0.7.454</strong>. The trusted-address fix remains in place, and the remaining operational work is now complete: the backed-up update performs a one-time reset of potentially forged automatic rows, duplicate bans keep a fixed expiry, expired and unsafe rows are pruned, table growth is bounded, and administrator-login bans trigger an out-of-band owner warning.</p>
                <a class="report-link" href="secaudits/2026-07-27-035-ip-smacker-forwarded-header-ban-injection.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a034">
                <div class="post-meta"><span class="post-date">July 24, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Skin Manifest RCE &amp; Credentials Export — Closure</h2>
                <p>An early design decision stored skin metadata as executable PHP. A simple question &mdash; what happens if a submitted skin puts code in its manifest? &mdash; exposed the unnecessary trust boundary: loading the metadata could execute arbitrary code with the web server's privileges. There is no evidence it was exploited. Every skin now uses strictly parsed JSON metadata, official packages require signatures, unsafe ZIP paths are rejected, and the temporary transition bridge is gone now that the whole fleet has migrated.</p>
                <p>The same review removed a redundant USER CREDENTIALS download that exported the complete user table even though the protected Recovery Kit already contained it. A closure pass found the credential-only mode still available through the authenticated SUYB export endpoint, so that second route and the shared engine capability were removed too. Recovery remains intact; the extra attack surface does not.</p>
                <a class="report-link" href="secaudits/2026-07-24-034-manifest-rce-and-credentials-export-closure.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a033">
                <div class="post-meta"><span class="post-date">July 15, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Fediverse Client — Attack Surface</h2>
                <p>SNAPSMACK is a fully integrated, Pixelfed-compatible single-user server &mdash; your blog's own home on the Fediverse, speaking the ActivityPub protocol so it can follow, like, comment on, boost, and message people right across the network, and be followed back. Because it is fully interactive, it shows content written by people on other servers, so this audit walked that entire trust boundary. The engine room held up well: requests arriving from other servers are cryptographically verified before they are allowed to change anything, nobody can pose as someone they aren't, and the software is fenced off from reaching back into your own network.</p>
                <p>Two medium findings were in the browser display code, where a hostile profile or post could have slipped a booby-trapped link into a page you were viewing. Both are closed &mdash; links coming from other servers are now checked to be ordinary web links before they are shown, and the profile-bio display was rebuilt to permit only safe formatting. A low-risk hardening item on an internal search request was tightened for good measure, and two informational notes were reviewed and accepted. Closed in 0.7.405.</p>
                <a class="report-link" href="secaudits/2026-07-15-033-fediverse-client-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a032">
                <div class="post-meta"><span class="post-date">July 4, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Fediverse Search — Token Isolation</h2>
                <p>SNAPSMACK can borrow a login token you hold on a friendly Fediverse instance so your blog can run authenticated searches across the network. This review checked how that token is stored and used. The one finding: the key protecting the stored token was falling back to a shared default value instead of a per-site secret. Fixed — every install now generates its own dedicated, random search key, so no two sites share protection.</p>
                <p>A second item flagged around form security turned out to be a false alarm: every admin form on SNAPSMACK already carries automatic cross-site-request protection. Everything else passed — the outbound requests are guarded against server-side request forgery, results render without script injection, adding an account is gated behind password + two-factor, and the token is never exposed to the browser. Closed in 0.7.376.</p>
                <a class="report-link" href="secaudits/2026-07-04-032-fediverse-search-token-isolation-audit.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a031">
                <div class="post-meta"><span class="post-date">June 29, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Cloud Backup From the Web Host &mdash; Feature Removed</h2>
                <p>SNAPSMACK used to offer a Cloud Backup feature that pushed your backups from the web server straight to your Google Drive or OneDrive. To do that unattended &mdash; on a schedule, without you present &mdash; it had to keep a long-lived access token and the associated secret <strong>on the web host</strong>, in the site's settings table.</p>
                <p>That is a poor place for them. Most photographers running this are on inexpensive shared hosting, where you do not control who else is on the machine. A server compromise, a leaked database dump, a backup folder left readable &mdash; any of those hands someone a working token for your cloud storage, and the token keeps working until it is revoked.</p>
                <p>This was not patched. It was <strong>removed</strong>, in 0.7.324. The right answer was not to guard the credential better but to stop the web host holding it at all. Pushing backups to the cloud now happens from Smack Up Your Backup on your own computer, where the credential lives with you rather than on a rented machine. The Backup page says so plainly where the feature used to be, rather than quietly dropping it.</p>
                <p>Publishing this one late: the fix shipped in June and the write-up was never put on this page. The record should be complete whether or not anyone was watching.</p>
                <a class="report-link" href="secaudits/2026-06-29-031-web-cloud-push-removed.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a030">
                <div class="post-meta"><span class="post-date">June 28, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Skin Manifests Could Run Code &mdash; The Finding</h2>
                <p>Every skin shipped a settings file that SNAPSMACK did not read as data &mdash; it <em>executed</em> it, as program code, on public pages and inside the admin panel. That means any skin present on the site could run whatever it liked with the site's own permissions: read or alter the database, take secrets, write files, change settings, or quietly rewrite what the admin screens showed you.</p>
                <p>The informal worry at the time was &ldquo;a bad skin could change some options&rdquo;. That understated it considerably. It was full remote code execution, limited only by what the web server itself could do &mdash; and skins are exactly the kind of thing people are encouraged to download and try.</p>
                <p>Remediated in 0.7.440. Skin settings are now read as data and cannot execute. Because the fix changed what a valid skin package looks like, deployment was deliberately gated on rebuilding and re-signing every hosted skin, so no site was left able to install an old-format package.</p>
                <p>This report is the <strong>finding</strong>, and it is being published now that it has long been closed &mdash; while it was open, publishing a working description of how to run code on someone's photo blog would have been reckless. The closure record went up in July as <a href="#a034">Skin Manifest RCE &amp; Credentials Export &mdash; Closure</a>; this is the other half of the story.</p>
                <a class="report-link" href="secaudits/2026-06-28-030-skin-manifest-rce.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="csrf">
                <div class="post-meta"><span class="post-date">June 27, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Cross-Site Request Forgery — Closed Site-Wide</h2>
                <p>Cross-Site Request Forgery (CSRF) is a trick where a booby-trapped web page quietly gets your browser to fire a real action on a site you're already logged into — without you clicking anything that means to. The defence is a per-session token that proves a request genuinely came from your own admin screens and not from somewhere else.</p>
                <p>Across our early-2026 review series, site-wide CSRF protection was the one item we flagged and deliberately deferred while higher-severity findings were closed first. It's now done: every admin form and every background request in SNAPSMACK carries and checks that token automatically, with no per-page switch anyone can forget to flip. That closes the single open thread carried through reports 001 to 008.</p>
                <a class="report-link" href="secaudits/2026-06-27-csrf-closure-sweep.pdf" target="_blank" rel="noopener">Read the closure record &rarr;</a>
                <p class="report-refs">Underlying reviews:
                    <a href="secaudits/2026-04-25-001-initial-full-codebase-audit.pdf" target="_blank" rel="noopener">001</a>,
                    <a href="secaudits/2026-04-25-002-contact-form-injection-ratelimiter-race.pdf" target="_blank" rel="noopener">002</a>,
                    <a href="secaudits/2026-04-26-003-installer-credential-overwrite.pdf" target="_blank" rel="noopener">003</a>,
                    <a href="secaudits/2026-04-29-005-login-hardening-ip-shield.pdf" target="_blank" rel="noopener">005</a>,
                    <a href="secaudits/2026-04-29-006-post-release-integrity-verification.pdf" target="_blank" rel="noopener">006</a>,
                    <a href="secaudits/2026-05-03-007-featured-image-picker-dom-xss.pdf" target="_blank" rel="noopener">007</a>,
                    <a href="secaudits/2026-05-05-008-masthead-logo-upload-mime-bypass.pdf" target="_blank" rel="noopener">008</a>.
                </p>
            </article>

            <article class="post" id="asob">
                <div class="post-meta"><span class="post-date">June 25, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Son of a Batch — Batch Poster Review</h2>
                <p>A security review of the batch-posting pipeline that pushes large image sets to your site. Findings fixed or mitigated; desktop-side encryption of stored keys at rest is noted as a tracked follow-up rather than a live exposure.</p>
                <a class="report-link" href="secaudits/2026-06-25-son-of-a-batch.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a028">
                <div class="post-meta"><span class="post-date">June 20, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Dev-File Leak &amp; SMACKBACK Blind Spot</h2>
                <p><strong>CLOSED in 0.7.992D:</strong> stale root sc-config.php removed from all affected sites.</p>
                <a class="report-link" href="secaudits/2026-06-20-028-package-dev-file-leak-and-smackback-blindspot.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a029">
                <div class="post-meta"><span class="post-date">June 20, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Auto File-Deletion Attack Surface</h2>
                <p>A pre-emptive review of the attack surface around automatic file deletion. Confirmed the dangerous capability was never actually shipped; the review closed with no exploitable exposure on any live site.</p>
                <a class="report-link" href="secaudits/2026-06-20-029-auto-file-deletion-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a027">
                <div class="post-meta"><span class="post-date">June 19, 2026</span><span class="post-tag">Closed</span></div>
                <h2>SMACKBACK Unknown-File &amp; Cron-Verify Gap</h2>
                <p>Two SMACKBACK gaps — how it handles unexpected files, and a timing gap in the scheduled verification pass. Both addressed; the only residual was a low-sensitivity information item handled operationally.</p>
                <a class="report-link" href="secaudits/2026-06-19-027-smackback-unknown-file-and-cron-verify-gap.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a026">
                <div class="post-meta"><span class="post-date">June 18, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Installer Constants &amp; Skin Attack Surface</h2>
                <p>An installer self-breach around how configuration constants were written, alongside a review of the skin attack surface. Remediated, with the skin-side hardening folded into the manifest-only JavaScript policy.</p>
                <a class="report-link" href="secaudits/2026-06-18-026-installer-constants-breach-and-skin-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a025">
                <div class="post-meta"><span class="post-date">June 17, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Skin Inline-Script Manifest Bypass</h2>
                <p>Skins could ship an inline script tag that slipped past the manifest-only JavaScript policy — the rule that keeps every install's scripts reviewed and accounted for. The last remaining carrier, Photogram's landing feed, was moved to a manifest-loaded engine file. Closed in 0.7.317.</p>
                <a class="report-link" href="secaudits/2026-06-17-025-skin-js-direct-script-tag-manifest-bypass.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="amesh">
                <div class="post-meta"><span class="post-date">June 15, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Mesh Roster Key Broadcast</h2>
                <p>A review of the multisite mesh-roster key broadcast. The UI key exposure was fixed — keys now show once, then are hidden — and encryption of those keys at rest is a documented, accepted residual rather than a live hole.</p>
                <a class="report-link" href="secaudits/2026-06-15-mesh-roster-key-broadcast.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a024a">
                <div class="post-meta"><span class="post-date">June 12, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Imported-Caption XSS — Remediation</h2>
                <p>The remediation record for a cross-site-scripting risk in captions brought in during import — confirming the fix landed and imported caption text is properly sanitized before it is ever displayed.</p>
                <a class="report-link" href="secaudits/2026-06-12-024A-caption-xss-remediation-addendum.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a024">
                <div class="post-meta"><span class="post-date">June 12, 2026</span><span class="post-tag">Closed</span></div>
                <h2>SYBU Recovery &amp; Unzucker Captions</h2>
                <p>A review of the backup-recovery flows and Unzucker's caption handling. Findings resolved; the caption cross-site-scripting item is closed out in its own remediation addendum (024A above).</p>
                <a class="report-link" href="secaudits/2026-06-12-024-sybu-recovery-and-unzucker-caption-changes.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a023">
                <div class="post-meta"><span class="post-date">June 7, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Unzucker Attack Surface</h2>
                <p>A full review of the Unzucker desktop importer's attack surface. The transport-layer findings are now moot: Unzucker moved to HTTPS with Bearer-token auth, removing the old FTP and cross-site-request surfaces entirely.</p>
                <a class="report-link" href="secaudits/2026-06-07-023-unzucker-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a022">
                <div class="post-meta"><span class="post-date">June 7, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Canonical-Schema Fetch Hardening</h2>
                <p>Closed a gap where a remote database schema could be applied without verifying its signature first. The fetch path now checks the signature before anything touches your database. Fixed in 0.7.214, with no residual open items.</p>
                <a class="report-link" href="secaudits/2026-06-07-022-canonical-schema-fetch-hardening.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a209">
                <div class="post-meta"><span class="post-date">June 5, 2026</span><span class="post-tag">Closed</span></div>
                <h2>SMACKBACK False-Positive Fix Review (0.7.209)</h2>
                <p>A review tied to the 0.7.209 fix for SMACKBACK false-positive breach alerts. The release deliverables shipped clean; two follow-ups were flagged at the time, and the one that mattered for public installs — denying direct web access to the integrity manifest — is closed in 0.7.317.</p>
                <a class="report-link" href="secaudits/2026-06-05-0.7.209-review.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a021a">
                <div class="post-meta"><span class="post-date">June 4, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Hub/Spoke Attack Surface — Resolution</h2>
                <p>The closing record for a deep review of the multisite hub-and-spoke attack surface — the machinery that lets one install manage a fleet of others. Every finding resolved, the bulk of them in 0.7.203.</p>
                <a class="report-link" href="secaudits/2026-06-04-021A-hub-spoke-attack-surface-addendum.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
                <p class="report-refs">Underlying review: <a href="secaudits/2026-06-04-021-hub-spoke-attack-surface.pdf" target="_blank" rel="noopener">021</a>.</p>
            </article>

            <article class="post" id="a020">
                <div class="post-meta"><span class="post-date">May 31, 2026</span><span class="post-tag">Closed</span></div>
                <h2>PUSH IT Hub-Controls Attack Surface</h2>
                <p>A review of the PUSH IT hub controls — the fleet-wide action buttons that let a hub act on every spoke at once. Findings closed, with one accepted low-risk item documented.</p>
                <a class="report-link" href="secaudits/2026-05-31-020-push-it-hub-controls-attack-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a019">
                <div class="post-meta"><span class="post-date">May 26, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Deep Review: 0.7.184</h2>
                <p>A deep review of the large 0.7.184 feature drop — mandatory 2FA, self-sealing breach lockdown, the skin JS scanner, and more. All five findings closed: fixed, or confirmed safe by design.</p>
                <a class="report-link" href="secaudits/2026-05-26-019-deep-review-0.7.184.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a018">
                <div class="post-meta"><span class="post-date">May 23, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Hub-Initiated Maintenance Mode</h2>
                <p>A review of the new multisite feature that lets a hub put its spokes into maintenance mode. Closed with no security findings requiring remediation — it shipped clean in 0.7.171.</p>
                <a class="report-link" href="secaudits/2026-05-23-018-hub-maintenance-mode.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a017">
                <div class="post-meta"><span class="post-date">May 22, 2026</span><span class="post-tag">Closed</span></div>
                <h2>SMACKBACK File-Integrity Monitoring</h2>
                <p>A design review of SMACKBACK, the file-tamper monitor that watches your install for unexpected changes. Items addressed in 0.7.170; no exploitable issues left open.</p>
                <a class="report-link" href="secaudits/2026-05-22-017-smackback-file-integrity-monitoring.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a016">
                <div class="post-meta"><span class="post-date">May 22, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Maintenance-Mode Session &amp; Parse Error</h2>
                <p>Two minor defects in maintenance mode — a session-handling issue and a parse error. Both fixed in 0.7.169.</p>
                <a class="report-link" href="secaudits/2026-05-22-016-maintenance-mode-session-and-parse-error.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a015">
                <div class="post-meta"><span class="post-date">May 19, 2026</span><span class="post-tag">Closed</span></div>
                <h2>2FA Cookie Flags &amp; Recovery Policy</h2>
                <p>Tightened the security flags on the two-factor verification cookie and firmed up the recovery-code policy, so the second factor stays a real second factor. Fixed in 0.7.159.</p>
                <a class="report-link" href="secaudits/2026-05-19-015-2fa-verify-cookie-and-recovery-policy.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a014">
                <div class="post-meta"><span class="post-date">May 19, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Orphaned login.php at a Predictable URL</h2>
                <p>A duplicate login page was sitting at a guessable path, quietly bypassing the configurable login-slug protection that's supposed to hide your front door from bots. Removed and fixed in 0.7.155.</p>
                <a class="report-link" href="secaudits/2026-05-19-014-login-php-orphaned-predictable-url.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a013">
                <div class="post-meta"><span class="post-date">May 19, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Installer Admin-Creation Bypass</h2>
                <p>A leftover installer could be used to create a brand-new admin account on an already-installed site, sidestepping two-factor auth entirely. Closed in 0.7.157.</p>
                <a class="report-link" href="secaudits/2026-05-19-013-installer-admin-creation-bypass.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a012">
                <div class="post-meta"><span class="post-date">May 18, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Installer Step-5 CSRF Bypass</h2>
                <p>A cross-site-request-forgery bypass in step 5 of the installer. Closed as part of the site-wide CSRF work recorded in the closure at the top of this page.</p>
                <a class="report-link" href="secaudits/2026-05-18-012-installer-step5-csrf-bypass.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a011">
                <div class="post-meta"><span class="post-date">May 18, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Post-Remediation Verification</h2>
                <p>A second pass confirming the previous review's fixes were actually applied correctly — because "we fixed it" should be something you can check. All seven items verified resolved or confirmed clean.</p>
                <a class="report-link" href="secaudits/2026-05-18-011-post-remediation-verification.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a010">
                <div class="post-meta"><span class="post-date">May 18, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Delta Review: 0.7.147–0.7.152</h2>
                <p>A routine review of everything that changed across half a dozen releases. Two low-severity housekeeping items found and resolved; no exploitable vulnerabilities.</p>
                <a class="report-link" href="secaudits/2026-05-18-010-delta-review-0.7.147-0.7.152.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

            <article class="post" id="a009">
                <div class="post-meta"><span class="post-date">May 10, 2026</span><span class="post-tag">Closed</span></div>
                <h2>Multisite Remote-Admin Surface</h2>
                <p>A full review of the new hub-and-spoke remote-admin features before they went out. All five findings were remediated in 0.7.102 ahead of release — nothing reached a live site unfixed.</p>
                <a class="report-link" href="secaudits/2026-05-10-009-multisite-remote-admin-surface.pdf" target="_blank" rel="noopener">Read the full report &rarr;</a>
            </article>

        </div>
    </section>

    <section class="disclosure">
        <div class="wrap">
            <h2>Found Something? Tell Us.</h2>
            <p>SNAPSMACK is not bulletproof. No software is, and anyone who tells you theirs is, is lying. If you've found a security issue, we want to know about it — and we'd rather you tell us quietly than tell the internet.</p>
            <p>Report it privately through the SNAPSMACK support forum rather than posting details in public, and give us a chance to contain it before it becomes common knowledge. Open findings can appear above without the paths, payloads and reproduction steps that would endanger an unpatched site; closure adds the full remediation and verification record. <a href="https://github.com/baddaywithacamera/snapsmack" target="_blank" rel="noopener">The codebase is public and open to inspection at any time</a> — if you find something we missed, that's a contribution, and it's welcome.</p>
        </div>
    </section>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
