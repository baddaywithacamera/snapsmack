<?php
/**
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line: the canonical PHP SNAPSMACK EOF marker.
 */

$page_title       = 'Source Code | SNAPSMACK';
$page_description = 'SNAPSMACK source code, licence, and signed release information.';
$page_og_url      = 'https://snapsmack.ca/source-code.php';
$nav_active       = 'source-code';
$page_css = <<<'CSS'
.source-code-details { max-width: 680px; }
.source-code-details p + p { margin-top: 1em; }
.source-code-repository {
    display: inline-block;
    margin: 1.5rem 0;
    padding: 12px 18px;
    color: var(--white);
    background: var(--red);
    font-weight: 800;
}
.source-code-repository:hover,
.source-code-repository:focus-visible { color: var(--white); background: var(--black); }
CSS;

require_once __DIR__ . '/includes/header.php';
?>
<main>
    <section class="page-header">
        <div class="wrap">
            <h1>Source code &middot; <span>GET YER KIT OFF!</span></h1>
            <p class="lede">SNAPSMACK is free and open source. Every line is public, anyone may modify and share it under the SMACK PUBLIC LICENSE 2.5, and nobody may sell it, including us. SNAPSMACK is currently in closed alpha.</p>
            <p class="lede">Free to get, free to use, free to change and share. Sell your services around it if you like. Nobody sells SNAPSMACK itself.</p>
        </div>
    </section>

    <section>
        <div class="wrap">
            <div class="source-code-details">
                <h2>WHY NOBODY CAN SELL IT</h2>
                <p>Most open source licences let anyone sell copies of the software. Ours does not. You can charge for your own work around SNAPSMACK: hosting, setup, design, support. You cannot charge for SNAPSMACK. Both kinds are open source. Only one keeps the software free for the people who use it, and we are with the users. Plenty of people are done being charged <a href="https://tapas.io/episode/2587057" target="_blank" rel="noopener noreferrer">just for existing</a>. We will not add to the bill.</p>
                <p>A note on the words. The Open Source Initiative applied to trademark "open source" in 1998 and let the application lapse in 1999. <a href="https://opensource.org/?p=456" target="_blank" rel="noopener noreferrer">By its own account</a>, the US trademark office would almost certainly refuse it because the mark is too descriptive. Even OSI's registered trademark on its own name disclaims the words "open source". Nobody owns them. They mean what they say.</p>
                <a class="source-code-repository" href="https://github.com/baddaywithacamera/snapsmack">View source on GitHub</a>
                <p>The code is published under the <a href="hairy-muff.php">SMACK PUBLIC LICENSE 2.5</a>.</p>
                <p>Sean McCormick and AI collaborators co-author SNAPSMACK.</p>
                <p>SNAPSMACK releases are signed, and the installer verifies each release before installing it.</p>
            </div>
        </div>
    </section>
</main>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
<?php // ===== SNAPSMACK EOF =====
