<?php
/**
 * SNAPSMACK.CA - BRASS TACKS! / Running it (FAQ section)
 * Question wording + #q-* anchors verbatim from the original single-page FAQ.
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 */
$page_title       = 'BRASS TACKS! Running It | Free photoblog software';
$page_description = 'SNAPSMACK FAQ, running it: How techie you need to be, what it needs, what it runs on, and why the phone is second fiddle.';
$page_og_url      = 'https://snapsmack.ca/faq-running.php';
$faq_slug    = 'faq-running';
$faq_section = 'Running it';
$faq_lede    = 'How techie you need to be, what it needs, what it runs on, and why the phone is second fiddle.';
$faq_qas = <<<'HTML'
            <div class="qa" id="q-how-techie">
                <h3>How techie do I have to be to run this?</h3>
                <p>Honestly? Not very. If you've ever installed WordPress yourself — actually done it, not watched someone — you're overqualified. The installer is browser-based and walks you through it; if you can fill out a form, you can get SNAPSMACK running. Making it look your way needs no code: every skin ships sliders, font pickers and colour pickers. Click until it looks right. CSS door is open if you want it; nobody makes you. Video tutorials are coming in 2027.</p>
            </div>

            <div class="qa" id="q-requirements">
                <h3>What do I need to run SNAPSMACK?</h3>
                <p>PHP 8.3 or newer. MySQL 5.7 / MariaDB equivalent or newer. Disk for your image archive; modest RAM; it runs on cheap shared hosting. No Docker, no Node, no build step, no Composer, no CI pipeline: upload, configure, go. Note the PHP floor: a host running an old WordPress on old PHP does not automatically run SNAPSMACK — check the PHP version first. Server platform: LAMP (Linux, Apache, MySQL/MariaDB, PHP 8.3+). Nginx with PHP-FPM is tester-run and provisional, not officially supported yet. WIMP (Windows/IIS) is not supported and not going to be; don't file bug reports. Desktop companion apps: Windows 10+ and native Linux builds for recent distributions, per tool — check the tool, not a blanket promise; SNAP HQ is currently Windows-only. macOS: see below.</p>
            </div>

            <div class="qa" id="q-resources">
                <h3>Resources needed?</h3>
                <p>See <a href="#q-requirements">What do I need to run SNAPSMACK?</a></p>
            </div>

            <div class="qa" id="q-platforms">
                <h3>Platforms supported?</h3>
                <p>See <a href="#q-requirements">What do I need to run SNAPSMACK?</a></p>
            </div>

            <div class="qa" id="q-mobile">
                <h3>Why such limited mobile support?</h3>
                <p>SNAPSMACK is circa 2001–2005 throwback software, built to be seen on a screen big enough to do the photography justice. Tablets with larger screens: fine. Phones: reading works, GRAMOFSMACK serves PHOTOGRAM, and posting from your phone is a real thing, not a promise — SMACK THAT APP UP is a Progressive Web App you install from your own site; it opens the posting screen for your install, one photo, a carousel, or a longform post depending on your mode. Honest limits: you need a connection to sign in and publish, there is no offline posting queue, and SMACKTHEMUP publishes from the desktop only. That is the shape of it, not every skin on every phone.</p>
            </div>

            <div class="qa" id="q-mobile-app">
                <h3>Will there be a mobile app for posting?</h3>
                <p>See <a href="#q-mobile">Why such limited mobile support?</a></p>
            </div>

            <div class="qa" id="q-companion-apps">
                <h3>Why companion apps instead of plugins?</h3>
                <p>The desktop tools started with one backup app. It worked so well that I built another for batch posting, then realized I preferred working that way altogether. They're faster, easier, and let my own computer do the heavy lifting.</p>
                <p>That matters on shared hosting. Ask a modest web server to process backups, chew through large batches of photographs, and run every other demanding job, and the whole site starts to chug. Even worse, you may crash the server and find yourself pushed onto a more expensive hosting plan. Moving that work offline reduces the friction of blogging for me and leaves the CMS free to do what it does best: serve photographs, handle comments, and keep the site secure.</p>
                <p>So I'm moving as much of the workflow to desktop tools as I can. Not because desktop apps are fashionable (they absolutely are not) but because they make blogging faster, easier, and less dependent on how much horsepower your hosting company has decided to give you.</p>
            </div>

            <div class="qa" id="q-macos">
                <h3>Does SNAPSMACK run on macOS?</h3>
                <p>No native desktop suite for macOS. Windows and Linux are free to develop for; Apple charges developers to build, renew yearly and ship each release, for software we give away free. We can't justify paying rent at every gate to hand you a free tool, and we won't take donations to change that. The CMS itself runs in any browser, so Mac users can run and use SNAPSMACK sites. What Mac users don't get is the desktop backup tool — and that is not a dead end: dump the database and copy the files yourself from your host's control panel, on a schedule you keep. Online backups shred shared hosts, which is why backup lives on your computer, not the website. Apple developer who wants the tools on Mac? The repo is right here; port them and you own the support. We can't test or fix what we can't run.</p>
            </div>

            <div class="qa" id="q-install-modes">
                <h3>Why can't I switch install modes?</h3>
                <p>Four install personalities, pick one at install, no switching later: SMACKONEOUT (single photoblog), GRAMOFSMACK (2016-Instagram shape: three-across grids, carousels up to ten), SMACKTALK (essays and pages alongside the photoblog), SMACKTHEMUP (Picasa-style public albums, managed from SNAP SLAPPER, no Fediverse). Those four are the user modes; there is no fifth personality hiding in the installer. Each mode has its own database conventions and assumptions about what a post is; toggling would mean handling four modes plus every transition state — the road to bloat and data-loss bugs. If your site changes shape, install fresh and move what maps cleanly by hand; a ten-image carousel has no honest translation into a one-image post and we won't pretend otherwise.</p>
            </div>

            <div class="qa" id="q-skins">
                <h3>How do skins work?</h3>
                <p>SNAPSMACK ships with a skin gallery: pick one, apply it, configure it — traditional photoblog layouts, Instagram-style grids, gallery walls, newspaper typography, art-deco black-and-white, more added over time. Architecturally a skin is a stylesheet, a manifest and a layout template. The JavaScript lives in the CMS, not the skin; skins declare which reviewed engines they want by name and the CMS provides them. Gallery skins cannot ship their own PHP behaviour or JavaScript. Every Gallery package goes through the same strict gate regardless of author or signature; older legacy installs may not meet today's gate, which is an argument for updating, not a promise about the past. Build your own from the skin development guide, or use OH SNAP, the skin design tool that needs no code from you (its AI assist needs your own provider key; see the AI entry). Good work from either path can reach the gallery.</p>
            </div>
HTML;
if (defined('SNAPSMACK_FAQ_ASSEMBLY')) {
    return;
}
header('Location: brass-tacks.php#faq-running', true, 301);
exit;
// ===== SNAPSMACK EOF =====
