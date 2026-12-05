<?php
/**
 * SNAPSMACK — Sticky Header Engine Template
 *
 * Outputs CSS custom properties onto the <html> element for the sticky
 * header engine. Included by core/footer-scripts.php.
 * The JS engine (ss-engine-sticky-header.js) handles the actual behaviour.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     <?php // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


// SS-1028: the variables are built in core/public-config.php, which strict
// pages share; this classic include prints the same block. Nothing is printed
// unless the owner switched the sticky header on.
require_once __DIR__ . '/public-config.php';
echo snapsmack_sticky_header_vars_style($settings ?? []);
?>
<?php // ===== SNAPSMACK EOF =====
