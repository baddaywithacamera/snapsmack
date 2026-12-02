/**
 * Shared keyboard disclosure for URL-less public navigation folders.
 * The original mouse and touch navigation engine is independent.
 * SNAPSMACK_EOF_HEADER
 * Last non-empty line must be // ===== SNAPSMACK EOF =====
 */

(function () {
    'use strict';

    function bindKeyboardFolder(trigger) {
        var parent = trigger.parentElement;
        function setExpanded(expanded) {
            parent.setAttribute('data-nav-folder-keyboard', expanded ? 'open' : 'closed');
            trigger.setAttribute('aria-expanded', String(expanded));
        }

        trigger.addEventListener('focus', function () {
            if (trigger.matches(':focus-visible') && !parent.hasAttribute('data-nav-folder-keyboard')) {
                setExpanded(false);
            }
        });
        trigger.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            event.preventDefault();
            if (!event.repeat) setExpanded(trigger.getAttribute('aria-expanded') !== 'true');
        });
        parent.addEventListener('keydown', function (event) {
            if (event.defaultPrevented || event.key !== 'Escape'
                || trigger.getAttribute('aria-expanded') !== 'true') return;
            event.preventDefault();
            trigger.focus();
            setExpanded(false);
        });
        parent.addEventListener('focusout', function (event) {
            if (!parent.contains(event.relatedTarget)) {
                parent.removeAttribute('data-nav-folder-keyboard');
                trigger.setAttribute('aria-expanded', 'false');
            }
        });
    }

    document.querySelectorAll('.nav-has-children > span[role="button"]').forEach(bindKeyboardFolder);
})();

// ===== SNAPSMACK EOF =====
