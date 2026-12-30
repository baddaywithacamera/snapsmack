<?php
/**
 * SNAPSMACK.CA - BRASS TACKS! / Security (FAQ section)
 * Question wording + #q-* anchors verbatim from the original single-page FAQ.
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'BRASS TACKS! Security | Free photoblog software';
$page_description = 'SNAPSMACK FAQ, security: Is it secure, what SMACKBACK is, why you keep re-authenticating, and what happens if you get hacked.';
$page_og_url      = 'https://snapsmack.ca/faq-security.php';
$faq_slug    = 'faq-security';
$faq_section = 'Security';
$faq_lede    = 'Is it secure, what SMACKBACK is, why you keep re-authenticating, and what happens if you get hacked.';
$faq_qas = <<<'HTML'
            <div class="qa" id="q-secure">
                <h3>Is SNAPSMACK secure?</h3>
                <p>As secure as Claude, Codex, Muse and I could make it. Perfectly secure? No. Assume there are holes; anyone who says their platform is bulletproof is lying. Practice good file and backup hygiene, rotate passwords and API keys, keep them safe. Hobbyist software or not, I have a duty of care to everyone who uses it, and the receipts are public: <a href="buzzers.php">BUZZERS!</a> lists every audit, open and closed. Why care this much? I've been trolled and catfished personally and it sucked, and I'm a senior insurance broker who understands cyber liability. Anyone can get hacked and probably will; you can slow it down enough that they go after softer targets.</p>
            </div>

            <div class="qa" id="q-why-security">
                <h3>Why does SNAPSMACK care so much about security?</h3>
                <p>See <a href="#q-secure">Is SNAPSMACK secure?</a></p>
            </div>

            <div class="qa" id="q-smackback">
                <h3>What is SMACKBACK?</h3>
                <p>SMACKBACK is a file-tamper and filesystem intrusion monitor, an immune system for your CMS, and it can alert you that your blog is being screwed with. When an alert is raised, the response for opted-in owners is to back up, change passwords and rotate API keys.</p>
                <p><strong>Update, 13 December 2026.</strong> Automatic Yellow Alerts have been off since 12 December while we rebuild them to use signed reports. Smack Central still records reports. For now, the Central administrator can raise Yellow by hand. We’ll update this page when automatic alerts return.</p>
            </div>

            <div class="qa" id="q-reauth">
                <h3>Why does it feel like I have to reauthenticate every time I do something?</h3>
                <p>SNAPSMACK forces authentication on any action with a large blast radius: pushing from hubs to spokes, turning off security features, using a companion app that can aim a data hose at your shared host, and similar high-consequence operations. These are exactly the actions bad actors go after. We've put extra friction there on purpose. Sorry not sorry.</p>
                <p>Here's what the complaint usually gets wrong: it's not every ten minutes, and it's not everything. Posting, editing, browsing your own library: no gate, ever. The gate's on the short list of actions that can actually torch you. And when you do trip one, a single auth gets you a window to work in, not a nag on every click. The friction's smaller and a hell of a lot more targeted than it feels at 11pm when you just want to push one thing.</p>
                <p>There's an irony worth naming. We're not going to tell you SNAPSMACK is hackproof: that's BS, and anyone who says it about their platform is lying. We can get hacked. And the day that happens, the same people riding our tits two weeks before about having to type a password and whip out their phone for TOTP every ten minutes will be loudly asking why we didn't make it harder.</p>
                <p>We made it harder. You're welcome.</p>
            </div>

            <div class="qa" id="q-hacked">
                <h3>What happens if my site gets hacked?</h3>
                <p>Short version: SMACKBACK notices tampering and, depending on your settings, locks the site down; with paranoid settings on, you replace tampered files with clean, digitally signed versions through the provided tools. Lockdown behaviour is configuration-dependent and signed recovery is a path, not a guarantee — which is why the real answer is the boring one: you've been running the backup tools daily, right? RIGHT? Full picture on <a href="buzzers.php">BUZZERS!</a> and in the <a href="security.php">security documentation</a>.</p>
            </div>

            <div class="qa" id="q-contribute">
                <h3>Can I contribute?</h3>
                <p>To the codebase, no — we don't need our own XZ Utils backdoor, and that was a social-engineering job years in the making. What you can contribute: bug reports, skin submissions through the gallery process, feedback. All welcome. The codebase is public for inspection any time and gets ongoing security audits; high and medium findings are treated as fix-first priority, low ones on a schedule — that's policy and disposition, not an unconditional SLA, and anyone promising you 'immediately' forever is selling something. Find something we missed? Tell us.</p>
            </div>
HTML;
if (defined('SNAPSMACK_FAQ_ASSEMBLY')) {
    return;
}
header('Location: brass-tacks.php#faq-security', true, 301);
exit;
// ===== SNAPSMACK EOF =====
