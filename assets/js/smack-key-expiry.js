/**
 * SNAPSMACK - Key expiry choices (admin)
 *
 * SS-2024: the expiry list offers only what the chosen key type accepts. The
 * server decides either way; this keeps the page from offering what it won't give.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
(function () {
    var type = document.getElementById('key-type');
    var expiry = document.getElementById('key-expiry');
    var note = document.getElementById('key-expiry-note');
    if (!type || !expiry || !note) return;
    var picked = false; // the owner chose a length; keep it while the key type allows it
    function match() {
        var chosen = type.options[type.selectedIndex];
        var longest = expiry.querySelector('option[value="3m"]');
        var standing = chosen.hasAttribute('data-standing');
        longest.hidden = longest.disabled = !standing;
        // Each type starts at its longest, as the server does when no length is sent.
        if (!picked || (!standing && expiry.value === '3m')) {
            picked = false;
            expiry.value = standing ? '3m' : '4w';
        }
        note.textContent = chosen.getAttribute('data-expiry-note');
    }
    type.addEventListener('change', match);
    expiry.addEventListener('change', function () { picked = true; });
    match();
})();
// ===== SNAPSMACK EOF =====
