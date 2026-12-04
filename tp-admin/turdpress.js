/**
 * TURDPRESS -- every "Log In" is a joke. Nothing is sent, read or kept.
 *
 * The values typed into the two fields are never read: this file only looks
 * at whether the button was pressed. No network request is made here at all.
 *
 * PLACEHOLDER JOKES. Sean writes or picks the real ones (PM room 12183 item
 * 4); until then each line says it is a placeholder.
 */
/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
(function () {
    'use strict';
    var jokes = [
        'PLACEHOLDER JOKE 1 — awaiting Sean.',
        'PLACEHOLDER JOKE 2 — awaiting Sean.',
        'PLACEHOLDER JOKE 3 — awaiting Sean.'
    ];
    var button = document.getElementById('tp-submit');
    var box = document.getElementById('tp-error');
    if (!button || !box) return;
    var next = 0;
    button.addEventListener('click', function () {
        box.textContent = jokes[next % jokes.length];
        box.hidden = false;
        next += 1;
    });
})();
// ===== SNAPSMACK EOF =====
