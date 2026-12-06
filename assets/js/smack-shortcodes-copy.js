// Copy buttons on the Smackcodes reference page (smack-shortcodes.php).
// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
// Moved unchanged from an inline <script> in smack-shortcodes.php (SS-1824).
document.querySelectorAll('.shortcode-copy').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var text = btn.dataset.copy;
        navigator.clipboard.writeText(text).then(function() {
            var orig = btn.textContent;
            btn.textContent = 'Copied!';
            btn.classList.add('copied');
            setTimeout(function() {
                btn.textContent = orig;
                btn.classList.remove('copied');
            }, 1800);
        }).catch(function() {
            // Clipboard API unavailable — show the text to copy manually
            prompt('Copy this smackcode:', text);
        });
    });
});
// ===== SNAPSMACK EOF =====
