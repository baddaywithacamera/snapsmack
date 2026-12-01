// Show the custom field for the selected footer slot mode.
document.querySelectorAll('.footer-slot-toggle').forEach(function(sel) {
    sel.addEventListener('change', function() {
        var field = document.getElementById('field-' + this.getAttribute('data-target'));
        if (field) field.classList.toggle('d-none', this.value !== 'custom');
    });
});

// ===== SNAPSMACK EOF =====
