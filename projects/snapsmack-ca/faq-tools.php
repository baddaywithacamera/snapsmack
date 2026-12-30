<?php
/**
 * SNAPSMACK.CA - BRASS TACKS! / Desktop tools (FAQ section)
 * Question wording + #q-* anchors verbatim from the original single-page FAQ.
 * DRAFT 2026-09-12: this is the NEW desktop-tools section. Sean to read for voice.
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'BRASS TACKS! Desktop Tools | Free photoblog software';
$page_description = 'SNAPSMACK FAQ, desktop tools: The free Windows and Linux suite: which tool does what, where your files go, and what it never does.';
$page_og_url      = 'https://snapsmack.ca/faq-tools.php';
$faq_slug    = 'faq-tools';
$faq_section = 'Desktop tools';
$faq_lede    = 'The free Windows and Linux suite: which tool does what, where your files go, and what it never does.';
$faq_qas = <<<'HTML'
            <div class="qa" id="q-tools-which">
                <h3>There are nine desktop tools. Which one do I actually need?</h3>
                <p>Depends what you're doing, and the roster changes, so no fixed count: editing a photograph, SNAP SLAPPER; writing offline, COLD SNAP; publishing a whole shoot, SMACK YOUR BATCH UP; fixing a messy archive, GET YOUR SHIT SORTED; leaving Instagram/Flickr/WordPress, THE UNZUCKER / FLKR FCKR / SMACKPRESS; backing up, SMACK UP YOUR BACKUP; designing a skin without code, OH SNAP; more than one site, SNAP HQ, which launches the rest and holds your site details so you type them once. <a href="tools.php">tools.php</a> is the current roster; if a tool isn't listed there, don't assume it ships.</p>
            </div>

            <div class="qa" id="q-tools-required">
                <h3>Do I have to use them?</h3>
                <p>One of them, yes: backup. The website used to back itself up and on a large archive that slaughtered the server, so backup lives in SMACK UP YOUR BACKUP on your computer. Everything else the website does on its own; the other tools move miserable-through-a-browser jobs onto your machine. Post one photo a week from your phone and backup is the only one you'll open. Won't run it, or on a Mac? Dump the database and copy the files yourself from your host's control panel. We are not putting backup back into the website: it does not work on shared hosting.</p>
            </div>

            <div class="qa" id="q-slapper-site-required">
                <h3>Will you be releasing SNAP SLAPPER as a standalone photo editor and organizer without requiring running SNAPSMACK to use it?</h3>
                <p>No standalone release. <a href="tool-snap-slapper.php">SNAP SLAPPER for SNAPSMACK</a> is part of the SNAPSMACK ecosystem, not a separate product; fork it, rename it, support your own version under the licence if you disagree. It needs a working SNAPSMACK installation and a key that installation issues — your install, your key, no charge, no subscription, no account with us, no telemetry, no phoning home with your photographs. That requirement is a support boundary, not paid activation.</p>
                <p>The dedicated tool page lists SNAP SLAPPER for the closed beta.</p>
            </div>

            <div class="qa" id="q-tools-platforms">
                <h3>Windows only?</h3>
                <p>See <a href="#q-requirements">What do I need to run SNAPSMACK?</a></p>
            </div>

            <div class="qa" id="q-tools-originals">
                <h3>Do the tools upload my originals anywhere? Copy them somewhere I didn't ask for?</h3>
                <p>No shadow copies, and that's a rule, not a setting: no tool quietly duplicates your RAW archive into a tool folder; local stores are caches of your site, never a second copy of your originals. SNAP SLAPPER reads photographs where they live and exports are new files — with one honest exception stated plainly: a SLAPPER project file can embed a copy of its source image so the project stays editable. For a RAW source it records the file name and checksum and points to the original, which is the same thing <a href="tool-snap-slapper.php">tool-snap-slapper.php</a> says. Your original file on disk is never modified. If a tool ever duplicated your archive without telling you, that would be a bug, and a serious one.</p>
            </div>

            <div class="qa" id="q-tools-ai-record">
                <h3>Can I turn off the AI edit record in SNAP SLAPPER?</h3>
                <p>No. Generative Fill, AI Heal, and whole-image restoration are all written into the exported file&rsquo;s metadata: tool, purpose, region, how much of the frame, provider and model, and when. The exact instruction stays in the local .slapper project. The exported photograph carries a neutral summary of the operation. There is no setting that disables it and none is coming. If you want to hide that a generative model touched a photograph, you will need a third-party tool to strip the metadata, and that is your decision to make in your software, not something ours will do for you. We&rsquo;re not driving your getaway car if you rob the pixel bank. Ordinary corrections (crop, levels, colour, sharpening, a non-generative clone) are recorded as ordinary edits and carry no AI flag.</p>
            </div>

            <div class="qa" id="q-tools-ai">
                <h3>The AI enrichment: whose key, whose data?</h3>
                <p>Your key, your bill, your data relationship. You pick the provider, paste your own API key into SNAP HQ once, and the tools that support AI enrichment use it; the photograph and your site's prompt go to the provider you chose and nothing goes through us. Where a tool writes for a site it reads that site's prompt, so captions sound like you — support varies by tool and provider, so check the tool you're using rather than assuming every tool and every provider behave identically. Optional throughout: leave the key blank and the tools simply don't offer it.</p>
            </div>

            <div class="qa" id="q-tools-safe">
                <h3>Are they safe to run against my live site?</h3>
                <p>They're built to be, and the failures we found are documented. Site credentials live in an encrypted vault, not a text file. Destructive actions — delete, recover over the top, push to site — are step-up actions: password and 2FA opens an authorised work window, it is not a fresh nag on every click. The suite guards hardest against pushing to the wrong site; that bug existed once in GYSS, was found, fixed and tested, and is written up on <a href="ding-dong-bell.php">DING DONG BELL</a>. One fixed bug is not a certificate for the whole suite, and we don't claim it is.</p>
            </div>

            <div class="qa" id="q-tools-download">
                <h3>Where do I download them?</h3>
                <p>Through SNAP HQ, which also keeps them updated. SNAP HQ itself comes with the closed beta. A SHA-256 checksum lets you check that the download matches the published bytes. An Ed25519 signature verified against a trusted release key authenticates the package. If a check that's offered doesn't verify, don't run it, and <a href="bugger.php">tell us</a>.</p>
                <ul>
                    <li><a href="/releases/latest.json">Stable CMS ZIP</a> and <a href="/releases/latest-dev.json">development CMS ZIP</a> — the release manifests supply a SHA-256 checksum and an Ed25519 signature.</li>
                    <li>SNAP HQ and desktop packages distributed through it — check the information supplied for the individual download.</li>
                </ul>
            </div>

            <div class="qa" id="q-stability-comfy">
                <h3>Why doesn't SNAPSMACK support Stability AI or ComfyUI?</h3>
                <p>Stability AI <a href="https://kb.stability.ai/knowledge-base/transitioning-stability-ai-image-3d-api-endpoints-to-comfyui">moved its image and 3D API endpoints to Comfy</a> on 10 December 2026. We got a day's notice, and our prepaid image credits didn't carry over. We don't build on services that treat paying users that way, so neither will ever be added to SNAPSMACK.</p>
            </div>
HTML;
if (defined('SNAPSMACK_FAQ_ASSEMBLY')) {
    return;
}
header('Location: brass-tacks.php#faq-tools', true, 301);
exit;
// ===== SNAPSMACK EOF =====
