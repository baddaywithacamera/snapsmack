/**
 * SNAPSMACK - Media Library engine
 *
 * Drives smack-media.php: AJAX upload + progress, asset swap, shortcode
 * builder/copy, and the per-asset global BORDER controls (width 0-10px +
 * hex colour). Border is global — saved once here, rendered everywhere the
 * [img:ID] shortcode appears (see core/parser.php parseImages()).
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

const fileInput   = document.getElementById('file-input');
const pContainer  = document.getElementById('p-container');
const pBar        = document.getElementById('p-bar');
const nameDisplay = document.getElementById('file-name-display');

/**
 * Rebuild the shortcode string shown on a card from its dropdown values.
 */
function updateShortcode(id) {
    const card    = document.getElementById('asset-' + id);
    const size    = card.querySelector('.size-select').value;
    const align   = card.querySelector('.align-select').value;
    const display = card.querySelector('.shortcode-display');
    const tag = `[img:${id}|${size}|${align}]`;
    display.innerText = window.SnapShortcodeVocabulary?.format(tag) ?? tag;
}

if (fileInput) {
    fileInput.addEventListener('change', function () {
        if (this.files && this.files[0]) {
            nameDisplay.innerText = this.files[0].name;
            uploadFile(this.files[0]);
        }
    });
}

// Drop zone (SS-1151, Codex 13226). The box has always said "drag & drop
// here", but nothing on this page handled a drop, so a dropped photo went
// nowhere. This is the Gallery's drop handler (ss-engine-gallery.js),
// copied and pointed at this page's single-file uploader. The upload
// scale-down engine runs first on a marked zone and hands this the files.
const dropZone = document.getElementById('drop-zone');
if (dropZone) {
    ['dragenter', 'dragover'].forEach(function (evt) {
        dropZone.addEventListener(evt, function (e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.add('drag-over');
        });
    });
    ['dragleave', 'drop'].forEach(function (evt) {
        dropZone.addEventListener(evt, function (e) {
            e.preventDefault();
            e.stopPropagation();
            dropZone.classList.remove('drag-over');
        });
    });
    dropZone.addEventListener('drop', function (e) {
        // One file, as the picker takes one: uploadFile() reloads the page
        // when it finishes, so a second upload would be cut off.
        const files = e.dataTransfer && e.dataTransfer.files;
        if (files && files[0]) {
            nameDisplay.innerText = files[0].name;
            uploadFile(files[0]);
        }
    });
}

/**
 * AJAX upload with progress bar.
 */
function uploadFile(file) {
    pContainer.style.display = 'block';
    const formData = new FormData();
    formData.append('file', file);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'smack-media.php', true);

    xhr.upload.onprogress = (e) => {
        if (e.lengthComputable) {
            pBar.style.width = ((e.loaded / e.total) * 100) + '%';
        }
    };

    xhr.onload = () => {
        if (xhr.status === 200) {
            location.reload();
        } else {
            alert('Transmission Interrupted.');
            pContainer.style.display = 'none';
        }
    };

    xhr.send(formData);
}

/**
 * Copy a shortcode to the clipboard with brief visual feedback.
 */
function copyToClipboard(element) {
    const text = element.innerText.trim();
    navigator.clipboard.writeText(text).then(() => {
        element.innerText = 'COPIED';
        setTimeout(() => { element.innerText = text; }, 1000);
    });
}

/**
 * Swap an existing asset's file without changing its ID.
 * All [img:ID|...] shortcodes keep working automatically.
 */
document.querySelectorAll('[id^="swap-input-"]').forEach(function (input) {
    input.addEventListener('change', function () {
        if (!this.files || !this.files[0]) return;
        const assetId = this.dataset.assetId;
        const card    = document.getElementById('asset-' + assetId);
        const thumb   = card.querySelector('.asset-thumb-wrapper img');
        const swapBtn = card.querySelector('.action-edit');

        if (thumb) thumb.style.opacity = '0.35';
        swapBtn.disabled    = true;
        swapBtn.textContent = '...';

        const formData = new FormData();
        formData.append('swap_id', assetId);
        formData.append('file', this.files[0]);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', 'smack-media.php', true);
        xhr.onload = function () {
            if (xhr.status === 200) {
                location.reload();
            } else {
                if (thumb) thumb.style.opacity = '1';
                swapBtn.disabled    = false;
                swapBtn.textContent = 'SWAP';
                alert('Swap failed. Try again.');
            }
        };
        xhr.send(formData);

        this.value = '';
    });
});

/* ─── GLOBAL BORDER CONTROLS ──────────────────────────────────────────────
   Per-asset border width (0-10px) + hex colour. Live-previews on the card
   thumbnail and auto-saves on release. Applied everywhere via the parser. */

/**
 * Apply a border preview to a card's thumbnail.
 */
function previewBorder(card) {
    const thumb = card.querySelector('.asset-thumb-wrapper img');
    if (!thumb) return;
    const width = parseInt(card.querySelector('.border-width').value, 10);
    const color = card.querySelector('.border-color').value;
    thumb.style.border = width > 0 ? (width + 'px solid ' + color) : 'none';
}

/**
 * Persist a card's border settings.
 */
function saveBorder(card) {
    const id    = card.querySelector('.border-width').dataset.assetId;
    const width = parseInt(card.querySelector('.border-width').value, 10);
    const color = card.querySelector('.border-color').value;
    const note  = card.querySelector('.border-saved-note');

    const formData = new FormData();
    formData.append('border_id', id);
    formData.append('border_width', width);
    formData.append('border_color', color);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'smack-media.php', true);
    xhr.onload = function () {
        if (note) {
            note.textContent = (xhr.status === 200) ? 'saved' : 'error';
            setTimeout(() => { note.textContent = ''; }, 1200);
        }
    };
    xhr.send(formData);
}

document.querySelectorAll('.asset-border-control').forEach(function (ctrl) {
    const card  = ctrl.closest('.asset-card');
    const range = ctrl.querySelector('.border-width');
    const color = ctrl.querySelector('.border-color');
    const label = ctrl.querySelector('.border-width-val');

    range.addEventListener('input', function () {
        if (label) label.textContent = (this.value === '0') ? 'Off' : this.value + 'px';
        previewBorder(card);
    });
    range.addEventListener('change', function () { saveBorder(card); });

    color.addEventListener('input',  function () { previewBorder(card); });
    color.addEventListener('change', function () { saveBorder(card); });
});

/**
 * Persist a card's ALT text (accessibility). Saves on blur/change.
 */
function saveAlt(input) {
    const card = input.closest('.asset-card');
    const note = card ? card.querySelector('.alt-saved-note') : null;
    const formData = new FormData();
    formData.append('alt_id', input.dataset.assetId);
    formData.append('asset_alt', input.value);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'smack-media.php', true);
    xhr.onload = function () {
        if (note) {
            note.textContent = (xhr.status === 200) ? 'saved' : 'error';
            setTimeout(() => { note.textContent = ''; }, 1200);
        }
    };
    xhr.send(formData);
}

document.querySelectorAll('.asset-alt-input').forEach(function (input) {
    input.addEventListener('change', function () { saveAlt(input); });
});

/**
 * Persist a card's display CAPTION (SS-1216). Its own endpoint, so it never
 * touches ALT or the border. Saves on blur/change.
 */
function saveCaption(input) {
    const card = input.closest('.asset-card');
    const note = card ? input.closest('.asset-caption-control').querySelector('.caption-saved-note') : null;
    const formData = new FormData();
    formData.append('caption_id', input.dataset.assetId);
    formData.append(input.dataset.alternateCaption ? 'alt_asset_caption' : 'asset_caption', input.value);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', 'smack-media.php', true);
    xhr.responseType = 'json';
    xhr.onload = function () {
        if (note) {
            note.textContent = (xhr.status === 200 && xhr.response?.status === 'success') ? 'saved' : 'error';
            setTimeout(() => { note.textContent = ''; }, 1200);
        }
    };
    xhr.send(formData);
}

document.querySelectorAll('.asset-caption-input').forEach(function (input) {
    input.addEventListener('change', function () { saveCaption(input); });
});

// ===== SNAPSMACK EOF =====
