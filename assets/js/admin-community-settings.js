/**
 * Community settings form interactions.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

(function () {
    'use strict';

    var master = document.getElementById('community-master-toggle');
    var warning = document.getElementById('community-master-warning');
    if (master && warning) {
        // SS-1548: every dependent control's own "OVERRIDDEN" note follows
        // the master switch with the banner. Values are never changed.
        var overrideNotes = document.querySelectorAll('.community-override');
        var syncMasterWarning = function () {
            warning.hidden = master.checked;
            overrideNotes.forEach(function (note) {
                note.hidden = master.checked;
            });
            // A control outside a label names its note only while it shows.
            document.querySelectorAll('[data-override-note]').forEach(function (control) {
                if (master.checked) {
                    control.removeAttribute('aria-describedby');
                } else {
                    control.setAttribute('aria-describedby', control.getAttribute('data-override-note'));
                }
            });
        };
        master.addEventListener('change', syncMasterWarning);
        syncMasterWarning();
    }

    document.querySelectorAll('.radio-option').forEach(function (label) {
        var input = label.querySelector('input');
        if (!input) return;
        input.addEventListener('change', function () {
            document.querySelectorAll('.radio-option').forEach(function (option) {
                var optionInput = option.querySelector('input');
                option.classList.toggle('is-selected', !!optionInput && optionInput.checked);
            });
        });
    });
})();
// ===== SNAPSMACK EOF =====
