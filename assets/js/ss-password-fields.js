/**
 * SNAPSMACK - Password field helpers, shared by the installer and the admin
 *
 * SHOW / HIDE: the toggle that has been in the installer since SS-1041,
 * moved here unchanged from assets/js/ss-install-forms.js so the admin's
 * Edit User page uses the same code (PM room 16401, Sean: "right now you can
 * enter a typoed password without being able to tell"). A button names its
 * field with data-toggle-pass; the markup needs no inline handler.
 *
 * CONFIRM: a field marked data-pass-confirm="<id of the first field>" reports,
 * in the element marked data-pass-match-for="<its own id>", whether the two
 * match. Colour comes from classes in the stylesheet, never from element.style.
 * A blank confirmation hides the message. This only informs; the page's own
 * server-side check is what refuses a mismatch.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

(function () {
    'use strict';

    function wirePasswordToggles() {
        document.querySelectorAll('[data-toggle-pass]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var field = document.getElementById(this.getAttribute('data-toggle-pass'));
                if (!field) return;
                var hidden = field.type === 'password';
                field.type = hidden ? 'text' : 'password';
                this.textContent = hidden ? 'HIDE' : 'SHOW';
            });
        });
    }

    function wireConfirmFields() {
        document.querySelectorAll('[data-pass-confirm]').forEach(function (confirmField) {
            var first = document.getElementById(confirmField.getAttribute('data-pass-confirm'));
            var msg = document.querySelector('[data-pass-match-for="' + confirmField.id + '"]');
            if (!first || !msg) return;
            function check() {
                if (!confirmField.value) { msg.hidden = true; msg.className = 'pass-match'; return; }
                var same = first.value === confirmField.value;
                msg.hidden = false;
                msg.className = same ? 'pass-match pass-match--ok' : 'pass-match pass-match--bad';
                msg.textContent = same ? 'Passwords match.' : 'Passwords do not match.';
            }
            first.addEventListener('input', check);
            confirmField.addEventListener('input', check);
        });
    }

    function wire() {
        wirePasswordToggles();
        wireConfirmFields();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', wire);
    } else {
        wire();
    }
}());

// ===== SNAPSMACK EOF =====
