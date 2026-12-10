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
    margin-bottom: 1.5rem;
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
            <h1>Source code</h1>
            <p class="lede">SNAPSMACK is free of charge, its source code is public, and anyone may modify and share it under the SMACK PUBLIC LICENSE 2.5. The repository is public on GitHub. SNAPSMACK is currently in closed alpha.</p>
            <p class="lede">Free to get, free to use, free to change and share. Sell your services around it if you like. Nobody sells SNAPSMACK itself.</p>
        </div>
    </section>

    <section>
        <div class="wrap">
            <div class="source-code-details">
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
