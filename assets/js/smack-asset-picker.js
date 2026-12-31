/**
 * SNAPSMACK - Asset Picker
 *
 * Visual media library picker shared between the static-page hero field
 * (smack-pages.php) and the shortcode toolbar image button.
 *
 * Data is bootstrapped from data-* attributes on #asset-picker-grid:
 *   data-assets   — JSON array of { id, asset_name, asset_path }
 *   data-base-url — site base URL with trailing slash
 *
 * Exposes: window.ssOpenAssetPicker(mode, textarea)
 *   mode     — 'hero' | 'shortcode'
 *   textarea — the target <textarea> for shortcode insertion (shortcode mode)
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


(function () {
    // SS-1797: a field's "none" button clears the value and its preview, as
    // the skin asset control's own clear button does, without inline script.
    // Bound BEFORE the grid is needed: with an empty Media Library there is no
    // picker on the page, but a saved signature must still be clearable
    // (Codex 13038).
    document.querySelectorAll('[data-asset-picker-clear]').forEach(function (button) {
        button.addEventListener('click', function () {
            var field = document.getElementById(button.dataset.assetPickerClear);
            if (!field) return;
            field.value = '';
            var preview = document.getElementById(field.dataset.previewTarget || '');
            if (preview) {
                var empty = document.createElement('span');
                empty.className = 'dim';
                empty.textContent = button.dataset.emptyLabel || 'NONE';
                preview.replaceChildren(empty);
            }
        });
    });

    // No library on this page: nothing more to wire.
    if (!document.getElementById('asset-picker-grid')) return;

    var assets  = JSON.parse(document.getElementById('asset-picker-grid').dataset.assets);
    var baseUrl = document.getElementById('asset-picker-grid').dataset.baseUrl;

    var overlay  = document.getElementById('ss-asset-picker-overlay');
    var grid     = document.getElementById('asset-picker-grid');
    var scOpts   = document.getElementById('asset-picker-sc-opts');

    var pickerMode     = null; // 'hero' | 'shortcode' | 'field'
    var pickerTarget   = null;
    var selectedAsset  = null;

    var imgExts = ['jpg','jpeg','png','gif','webp','svg','avif'];

    // Build the grid once
    assets.forEach(function (a) {
        var ext  = a.asset_path.split('.').pop().toLowerCase();
        var cell = document.createElement('div');
        cell.className    = 'asset-picker-cell';
        cell.dataset.id   = a.id;
        cell.dataset.path = a.asset_path;

        if (imgExts.indexOf(ext) >= 0) {
            var img = document.createElement('img');
            img.src = baseUrl + a.asset_path;
            img.alt = a.asset_name;
            cell.appendChild(img);
        }

        var label = document.createElement('span');
        label.textContent = a.asset_name;
        cell.appendChild(label);

        cell.addEventListener('click', function () {
            grid.querySelectorAll('.asset-picker-cell').forEach(function (c) {
                c.classList.remove('selected');
            });
            this.classList.add('selected');
            selectedAsset = { id: this.dataset.id, path: this.dataset.path };

            if (pickerMode === 'hero') {
                document.getElementById('image_asset_val').value = selectedAsset.path;
                var preview = document.getElementById('hero-preview');
                preview.innerHTML = '<img src="' + baseUrl + selectedAsset.path + '" alt="">';
                closeAssetPicker();
            } else if (pickerMode === 'field' && pickerTarget) {
                // SS-1797: a field may store the library reference instead of
                // the file path (the blog signature keeps "asset:N", so two
                // graphics that share a path are never confused). Opt-in; every
                // other caller still receives the path.
                pickerTarget.value = pickerTarget.dataset.pickerValue === 'asset-ref'
                    ? 'asset:' + selectedAsset.id
                    : selectedAsset.path;
                var fieldPreview = document.getElementById(pickerTarget.dataset.previewTarget || '');
                if (fieldPreview) {
                    fieldPreview.innerHTML = '<img src="' + baseUrl + selectedAsset.path + '" alt="">';
                }
                closeAssetPicker();
            } else if (pickerMode === 'shortcode') {
                scOpts.classList.remove('d-none');
            }
        });

        grid.appendChild(cell);
    });

    function openAssetPicker(mode, target) {
        pickerMode     = mode;
        pickerTarget   = target || null;
        selectedAsset  = null;
        grid.querySelectorAll('.asset-picker-cell').forEach(function (c) {
            c.classList.remove('selected');
        });
        if (scOpts) scOpts.classList.add('d-none');
        overlay.classList.remove('d-none');
    }

    function closeAssetPicker() {
        overlay.classList.add('d-none');
    }

    // Hero field buttons
    var heroPick = document.getElementById('hero-pick-btn');
    var heroClear = document.getElementById('hero-clear-btn');
    if (heroPick) {
        heroPick.addEventListener('click', function () { openAssetPicker('hero'); });
    }
    if (heroClear) {
        heroClear.addEventListener('click', function () {
            document.getElementById('image_asset_val').value = '';
            document.getElementById('hero-preview').innerHTML = '<span class="dim">No image selected</span>';
        });
    }

    // Close
    document.getElementById('asset-picker-close').addEventListener('click', closeAssetPicker);
    overlay.addEventListener('click', function (e) {
        if (e.target === overlay) closeAssetPicker();
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeAssetPicker();
    });

    // Shortcode insert
    const shortcodeInsert = document.getElementById('asset-sc-insert');
    if (shortcodeInsert && window.SnapShortcodeVocabulary?.enabled) {
        shortcodeInsert.textContent = 'INSERT GREYCODE';
    }
    shortcodeInsert?.addEventListener('click', function () {
        if (!selectedAsset || !pickerTarget) return;
        var size  = document.getElementById('asset-sc-size').value;
        var align = document.getElementById('asset-sc-align').value;
        var tag   = '[img:' + selectedAsset.id + '|' + size + '|' + align + ']';
        tag = window.SnapShortcodeVocabulary?.format(tag) ?? tag;

        var ta    = pickerTarget;
        var start = ta.selectionStart;
        var end   = ta.selectionEnd;
        ta.value  = ta.value.substring(0, start) + tag + ta.value.substring(end);
        ta.selectionStart = ta.selectionEnd = start + tag.length;
        ta.focus();
        closeAssetPicker();
    });

    document.querySelectorAll('[data-asset-picker-field]').forEach(function (button) {
        button.addEventListener('click', function () {
            var field = document.getElementById(button.dataset.assetPickerField);
            if (field) openAssetPicker('field', field);
        });
    });

    // Expose for shortcode-toolbar.js
    window.ssOpenAssetPicker = openAssetPicker;
}());
// ===== SNAPSMACK EOF =====
