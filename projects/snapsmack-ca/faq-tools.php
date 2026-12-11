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
                <p>Depends what you're doing. <strong>Editing a photograph:</strong> SNAP SLAPPER. <strong>Writing a post with no internet:</strong> COLD SNAP. <strong>Publishing a whole shoot:</strong> SMACK YOUR BATCH UP. <strong>Fixing a messy archive:</strong> GET YOUR SHIT SORTED. <strong>Leaving Instagram / Flickr / WordPress:</strong> THE UNZUCKER / FLKR FCKR / SMACKPRESS. <strong>Backing up:</strong> SMACK UP YOUR BACKUP. <strong>Running more than one site:</strong> SNAP HQ. Start with SNAP HQ: it launches the rest and holds your site details so you only type them once.</p>
            </div>

            <div class="qa" id="q-tools-required">
                <h3>Do I have to use them?</h3>
                <p>One of them, yes: backup. The website used to back itself up, and on a large archive that slaughtered the server, a shared host will kill a job that big before it finishes, so it was taken out of the site and lives in SMACK UP YOUR BACKUP on your own computer. Everything else the website does on its own. The other tools exist because some jobs, editing eighty RAW files, importing fifteen years of Flickr, are miserable through a browser and cruel to a shared host, so they move that work onto your machine. If you post one photograph a week from your phone, backup is the only one you&rsquo;ll ever open. If you won&rsquo;t run the backup tool, or you&rsquo;re on a Mac, you will have to dump the database and copy the files yourself from your host&rsquo;s control panel. We are not putting the feature back into the website for you: it simply does not work on shared hosting.</p>
            </div>

            <div class="qa" id="q-slapper-site-required">
                <h3>Will you be releasing SNAP SLAPPER as a standalone photo editor and organizer without requiring running SNAPSMACK to use it?</h3>
                <p>No. SNAP SLAPPER was intended to be part of the SNAPSMACK ecosystem from day one, not a separate product or project. Anyone who truly feels it should be a standalone software package can pull the code out of our repo, fork it, rename it, and offer their own standalone version. Just please follow the licensing terms and handle your own support for it; we&rsquo;re not taking on that kind of support burden.</p>
                <p>SNAP SLAPPER needs a working SNAPSMACK installation and a key issued by that installation. It is your installation and your key; there is no charge, subscription, or account with us. It does not harvest your information, report your activity back to us, or phone home with your photographs. The requirement is a technical-support boundary, not paid activation or telemetry.</p>
            </div>

            <div class="qa" id="q-tools-platforms">
                <h3>Windows only?</h3>
                <p>Windows and Linux. macOS is not supported and isn't planned: the reasons are in the <a href="faq-running.php#q-macos">Running it</a> section, and they're not going to change. SNAP HQ is currently Windows only.</p>
            </div>

            <div class="qa" id="q-tools-originals">
                <h3>Do the tools upload my originals anywhere? Copy them somewhere I didn't ask for?</h3>
                <p>No, and this is a rule, not a setting. Every tool treats its local store as a <em>cache of your site</em>, never a second copy of your originals. Nothing shadow-copies your RAW files into some tool folder. You archive your own work; the tools work beside it. SNAP SLAPPER reads photographs where they live and never modifies the original file. Exports are new files. If a tool ever quietly duplicated your archive, that would be a bug, and a serious one.</p>
            </div>

            <div class="qa" id="q-tools-ai-record">
                <h3>Can I turn off the AI edit record in SNAP SLAPPER?</h3>
                <p>No. Generative Fill, AI Heal, and whole-image restoration are all written into the exported file&rsquo;s metadata: tool, purpose, region, how much of the frame, provider and model, the instruction sent, and when. There is no setting that disables it and none is coming. If you want to hide that a generative model touched a photograph, you will need a third-party tool to strip the metadata, and that is your decision to make in your software, not something ours will do for you. We&rsquo;re not driving your getaway car if you rob the pixel bank. Ordinary corrections (crop, levels, colour, sharpening, a non-generative clone) are recorded as ordinary edits and carry no AI flag.</p>
            </div>
            <div class="qa" id="q-tools-ai">
                <h3>The AI enrichment: whose key, whose data?</h3>
                <p>Your key, your bill, your data relationship. You pick the provider (Claude, ChatGPT, Gemini, Kimi, Deepseek), you paste your own API key into SNAP HQ once, and the tools use it. The photograph and your site's prompt go to the provider you chose; nothing goes through us. Every tool that writes for a site reads the same per-site prompt, so a caption from GYSS sounds like a caption from SMACK YOUR BATCH UP sounds like you. And it's optional: leave the key blank and the tools simply don't offer it.</p>
            </div>

            <div class="qa" id="q-tools-safe">
                <h3>Are they safe to run against my live site?</h3>
                <p>They're built to be, and the failures we found are documented. Site credentials live in an encrypted vault, not a text file. Anything destructive, delete, recover-over-the-top, push-to-site, is a step-up action: password and 2FA, every time. The suite guards hardest against the one failure that would really hurt: pushing to the <em>wrong</em> site. That bug existed once, in GYSS. It was found, fixed, and tested, and it's written up on <a href="ding-dong-bell.php">DING DONG BELL</a> because you're entitled to know.</p>
            </div>

            <div class="qa" id="q-tools-download">
                <h3>Where do I download them?</h3>
                <p>Through SNAP HQ, which also keeps them updated. SNAP HQ itself comes with the closed beta. Releases are signed; if a download doesn't verify, don't run it, and <a href="bugger.php">tell us</a>.</p>
            </div>

            <div class="qa" id="q-stability-comfy">
                <h3>Why doesn't SNAPSMACK support Stability AI or ComfyUI?</h3>
                <p>In December 2026 Stability AI moved its image API to ComfyUI and told us one day before the switch. Our prepaid image credits didn't carry over. We don't build on services that treat paying users that way, so neither will ever be added to SNAPSMACK.</p>
            </div>
HTML;
if (defined('SNAPSMACK_FAQ_ASSEMBLY')) {
    return;
}
header('Location: brass-tacks.php#faq-tools', true, 301);
exit;
// ===== SNAPSMACK EOF =====
