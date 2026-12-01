/**
 * Starts a paragraph on Enter in CMS post prose fields.
 * SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
 */

document.querySelectorAll('textarea[data-post-prose]').forEach(function (field) {
    field.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey
                || event.isComposing || event.keyCode === 229 || event.defaultPrevented || field.readOnly) {
            return;
        }

        event.preventDefault();
        // Keep the replacement in the browser's undo history when supported.
        if (!document.execCommand('insertText', false, '\n\n')) {
            field.setRangeText('\n\n', field.selectionStart, field.selectionEnd, 'end');
            field.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
});

// ===== SNAPSMACK EOF =====
