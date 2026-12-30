<?php
/**
 * SNAPSMACK.CA - BRASS TACKS! / Your content (FAQ section)
 * Question wording + #q-* anchors verbatim from the original single-page FAQ.
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'BRASS TACKS! Content | Free photoblog software';
$page_description = 'SNAPSMACK FAQ, your content: Lock-in (none), what you can bring, and who this is for.';
$page_og_url      = 'https://snapsmack.ca/faq-content.php';
$faq_slug    = 'faq-content';
$faq_section = 'Your content';
$faq_lede    = 'Lock-in (none), what you can bring, and who this is for.';
$faq_qas = <<<'HTML'
            <div class="qa" id="q-content-locked">
                <h3>I've got content locked in elsewhere: do I have to abandon it?</h3>
                <p>Instagram stash or years of Flickr? You don't have to abandon it. Import tools take your Flickr and Instagram data exports and bring across what those exports actually contain — photos, captions, dates, and the likes and counts the platform packaged in. What a platform didn't put in the export, no importer can invent, and we won't claim otherwise. That curated three-across Instagram feed the new scroll broke? It's still in your export, and we can give it back: look at <a href="https://unzucked.ca">unzucked.ca</a>.</p>
            </div>

            <div class="qa" id="q-snapsmack-lock-in">
                <h3>Does SNAPSMACK lock in my content?</h3>
                <p>No. Your photographs and writing stay on your server. Backups preserve the complete site for recovery. Today: a WordPress export exists in the export tool. Being built, not shipped yet: a standard exit package inside every backup (media, readable metadata, import material), and Ghost as a destination. We'll date-stamp it here when it ships, not before. Fediverse export carries a portable copy of your follow graph; no one can lift an account's identity or signing keys off a server and we say so plainly. TAKE YOUR SHIT WITH YOU is the companion tool for the exit itself; optional AI-assisted conversion for it is planned, not built, and will never be required to leave. If you love someone, set them free. I will never hold your data hostage. Just remember: if we break up, I'm not crying; you are.</p>
            </div>

            <div class="qa" id="q-business">
                <h3>Can I use SNAPSMACK to run my business website?</h3>
                <p>Probably, but you're not our target audience and you'll hear crickets in the support forum if you ask for help. This is free software from an unpaid volunteer who is not your support department. Neither are the other photographers using SNAPSMACK.</p>
            </div>

            <div class="qa" id="q-business-photoblog">
                <h3>I'm a business owner, but I want to have a real photoblog to show my work to my customers. Is that okay?</h3>
                <p>Hells, yes. You're sharing images that tell a story you're proud of. If you're a hair stylist with pics of hair styles. If you're a tattoo artist with photos of amazeballs work you're doing. If you're showing off custom rods you've built, dishes from your restaurant, pets you've groomed, yards you've cleaned, pottery you have made, etc. There are people who want to see it and they want to see it in style. SNAPSMACK helps you with that.</p>
                <p>Just please remember, we are not a commercial product and there is no commercial support. We'll try to have your back, but it happens when it happens. Keep that in mind before basing a business critical function on this software, please. Other than that, go for it.</p>
            </div>

            <div class="qa" id="q-artist">
                <h3>I'm an artist, not a photographer. Can I use SNAPSMACK to share my paintings, drawings, or other non-photographic work?</h3>
                <p>Yes, but you're not our target audience and support is limited: small volunteer project. You also can't participate in photoblogs.fyi or PHOTOFRI.DAY — those are photography communities and paintings there are off-topic and unfair to the photographers. Everything is on <a href="https://github.com/baddaywithacamera/snapsmack">GitHub</a> under the Smack Public License; fork it yourself if you're the right person to run it.</p>
            </div>
HTML;
if (defined('SNAPSMACK_FAQ_ASSEMBLY')) {
    return;
}
header('Location: brass-tacks.php#faq-content', true, 301);
exit;
// ===== SNAPSMACK EOF =====
