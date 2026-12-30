<?php
/**
 * SNAPSMACK.CA - BRASS TACKS! / Trust & the future (FAQ section)
 * Question wording + #q-* anchors verbatim from the original single-page FAQ.
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'BRASS TACKS! Trust | Free photoblog software';
$page_description = 'SNAPSMACK FAQ, trust & the future: Why trust it, will it stay free, and what is (and isn\'t) coming.';
$page_og_url      = 'https://snapsmack.ca/faq-future.php';
$faq_slug    = 'faq-future';
$faq_section = 'Trust &amp; the future';
$faq_lede    = 'Why trust it, will it stay free, and what is (and isn\'t) coming.';
$faq_qas = <<<'HTML'
            <div class="qa" id="q-contribute">
                <h3>Can I contribute?</h3>
                <p>To the codebase, no — we don't need our own XZ Utils backdoor, and that was a social-engineering job years in the making. What you can contribute: bug reports, skin submissions through the gallery process, feedback. All welcome. The codebase is public for inspection any time and gets ongoing security audits; high and medium findings are treated as fix-first priority, low ones on a schedule — that's policy and disposition, not an unconditional SLA, and anyone promising you 'immediately' forever is selling something. Find something we missed? Tell us.</p>
            </div>

            <div class="qa" id="q-trust">
                <h3>Why should I trust you or your software?</h3>
                <p>You should not. Assume the software will fail; assume I will fail; at some point we both will. I've been on the Net since 1992 and nothing I used then still exists. I give my word I'll do my best while I can, and the day will come when I can't. So: a succession plan, already chosen and coming up to speed, to be named when the time is right; and every line of code on GitHub, so anyone can carry it forward with or without me. Backup and export tools are separate desktop downloads, not inside every install — get them, run them, and test your own backups anyhow. Don't trust my word. Distrust is the sanest choice.</p>
            </div>

            <div class="qa" id="q-stay-free">
                <h3>Is SNAPSMACK going to stay free?</h3>
                <p>See <a href="#q-catch">What's the catch?</a></p>
            </div>

            <div class="qa" id="q-add-feature">
                <h3>Will you add [feature]?</h3>
                <p>Odds are no, but I'm open to ideas. Hard rule: no bloat. SNAPSMACK is a photo publishing tool first; if a feature doesn't serve that, it doesn't ship. What's next beyond that? Honest answer: I don't know. Six months ago SNAPSMACK didn't exist. I'm not guessing what can happen next — which is also why this page doesn't promise dates for things that haven't shipped, the 2027 video tutorials aside. That one I'll stand behind.</p>
            </div>

            <div class="qa" id="q-whats-next">
                <h3>What's next?</h3>
                <p>See <a href="#q-add-feature">Will you add [feature]?</a></p>
            </div>

            <div class="qa" id="q-video">
                <h3>When is video support coming?</h3>
                <p>Never — and be clear what never means. SNAPSMACK is photo blogging software; videos are not photos, and every time a photo product bolts on video it goes straight into the crapper. <em>cough</em> Instagram <em>cough</em> You cannot upload a video natively in SNAPSMACK. That is the whole of the ban. You can post a link to a video in the body of a post: a YouTube link on its own line plays inline in a privacy-enhanced player, a link in your text stays a link, and a link to video hosted anywhere else works as a link. Watching video from elsewhere was never the thing being refused; originating it here is. The Fediverse timeline can play a video-only post on click. The video plays from its original server and SNAPSMACK does not cache it.</p>
            </div>

            <div class="qa" id="q-private-galleries">
                <h3>Will you be adding support for private image galleries?</h3>
                <p>No. SNAPSMACK is a photo blogging platform. Blogging is, by its very nature, public sharing of content. Adding private galleries is mission creep away from the software's intended purpose. The other issue is that private content online quite often gets exposed by accident or by malicious intent, creating legal liability issues for the creator of the software that hosted them. I do not wish to have this kind of headache and refuse to go there for this other reason. There's lots of good, free software already for maintaining private galleries. We suggest using that instead.</p>
            </div>

            <div class="qa" id="q-watermarking">
                <h3>Will you add image watermarking as a feature?</h3>
                <p>No. Watermarking is mostly superfluous these days and AI tools can negate much of it; it is not the protection it looks like. If you want watermarks, add them in post production, where you control them.</p>
            </div>
HTML;
if (defined('SNAPSMACK_FAQ_ASSEMBLY')) {
    return;
}
header('Location: brass-tacks.php#faq-future', true, 301);
exit;
// ===== SNAPSMACK EOF =====
