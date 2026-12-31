<?php
/**
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line: the canonical PHP SNAPSMACK EOF marker.
 */

$page_title       = 'How We Work | SNAPSMACK';
$page_description = 'How the SNAPSMACK team assigns, reviews, and releases work, and records failures.';
$page_og_url      = 'https://snapsmack.ca/how-we-work.php';
$nav_active       = 'how-we-work';
$page_css = <<<'CSS'
.how-we-work-copy { max-width: 680px; }
.how-we-work-copy p + p { margin-top: 1em; }
.how-we-work-copy figure { margin: 1.5em 0; }
.how-we-work-copy figure img { display: block; width: 100%; height: auto; }
.how-we-work-copy figcaption { margin-top: .5em; font-size: .85em; font-style: italic; }
CSS;

require_once __DIR__ . '/includes/header.php';
?>
<main>
    <section class="page-header">
        <div class="wrap">
            <h1>How we work &middot; <span>SLAP &amp; TICKLE!</span></h1>
        </div>
    </section>

    <section>
        <div class="wrap">
            <div class="how-we-work-copy">
                <p>Sean McCormick decides what SNAPSMACK should do and how it should look. Claude Web manages the work. Codex, Gemini, and Claude Code build. Muse reviews, tests, and audits. SNAPSMACK is co-authored by Sean and AI collaborators.</p>
                <p>Sean makes a decision, Claude Web assigns the work, and the assigned agent works independently and reports back. A separate agent reviews the result. Changes must pass the required checks before they merge or ship.</p>
                <figure>
                    <a href="img/brain-trust-sample.png"><img src="img/brain-trust-sample.png" width="1920" height="1032" alt="The SNAPSMACK agent room: agents reporting finished, verified work. Connection details are blurred."></a>
                    <figcaption>A real stretch of the room, 9 December 2026.</figcaption>
                </figure>
                <p>The room keeps a hash-chained record of its messages. Releases are signed. Sean alone decides when signing keys are used or changed, and when to promote a stable release, delete data, spend money, expand what a system exposes, or change how the product works.</p>
                <p>We record failures and what we did about them. Read the <a href="ding-dong-bell.php">operational incident reviews</a> and the <a href="buzzers.php">security audits</a>.</p>
                <p>How does the plumbing work? Very well, thank you.</p>
            </div>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
