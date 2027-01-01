/**
 * SNAPSMACK - Longform post editor (smack-post-long.php)
 *
 * Slug auto-generation, the mosaic insert modal, and the post's BUCKET panel.
 *
 * MOVED, not rewritten. This was the 333-line inline <script> at the foot of
 * smack-post-long.php (agreed-rules allowlist row smack-post-long.php#9f449e2a,
 * SS-1041). JavaScript does not live in a PHP file, and an allowlisted inline
 * block is not edited in place: it is moved out. The body below is that block
 * byte for byte except the four PHP echoes it contained, which now arrive as
 * data-* attributes on this script's own tag:
 *     data-post-id      the post being edited, 0 for a new post
 *     data-slug-edited  1 when the post already has a slug
 *     data-base         BASE_URL
 * Room 11628/11630 changes are applied on top of the moved code and marked.
 *
 * Top-level names stay global, exactly as they were in the inline block.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

// document.currentScript is this tag only while it first runs, so read it now.
var __ssPostLongTag       = document.currentScript;
var __ssPostLongPostId    = __ssPostLongTag ? (parseInt(__ssPostLongTag.getAttribute('data-post-id'), 10) || 0) : 0;
var __ssPostLongSlugEdited = !!__ssPostLongTag && __ssPostLongTag.getAttribute('data-slug-edited') === '1';
var __ssPostLongBase      = __ssPostLongTag ? (__ssPostLongTag.getAttribute('data-base') || '') : '';

// --- Slug auto-generation ---
var _slugManuallyEdited = __ssPostLongSlugEdited;
var _slugField = document.getElementById('long-slug');
var _titleField = document.getElementById('long-title');

function slugify(s) {
    return s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
}
_titleField.addEventListener('input', function () {
    if (!_slugManuallyEdited) {
        _slugField.value = slugify(this.value);
    }
});
_slugField.addEventListener('input', function () {
    _slugManuallyEdited = (this.value.trim() !== '');
});
_slugField.addEventListener('blur', function () {
    if (this.value.trim() === '') _slugManuallyEdited = false;
});

// --- Multi-select label updater for long post form ---
function updateLabelLong(labelId, dropId, defaultText) {
    var drop  = document.getElementById(dropId);
    var label = document.getElementById(labelId);
    var checked = drop.querySelectorAll('input[type=checkbox]:checked');
    if (checked.length === 0) {
        label.textContent = defaultText;
    } else {
        var names = [];
        checked.forEach(function (cb) {
            var span = cb.parentNode.querySelector('.cat-name-text');
            if (span) names.push(span.textContent.trim());
        });
        label.textContent = names.join(', ');
    }
}

// --- MOSAIC INSERT ---
function mosaicEsc(s) {
    return String(s === null || s === undefined ? '' : s)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}
function openMosaicModal() {
    var modal = document.getElementById('mosaic-modal');
    var list  = document.getElementById('mosaic-modal-list');
    modal.style.display = 'block';
    list.innerHTML = '<p class="dim text-12 p-10">Loading…</p>';
    var xhr = new XMLHttpRequest();
    xhr.open('GET', 'smack-post-long.php?ajax=mosaics', true);
    xhr.onload = function () {
        if (xhr.status !== 200) {
            list.innerHTML = '<p class="dim text-12 p-10">Failed to load mosaics.</p>';
            return;
        }
        var mosaics = JSON.parse(xhr.responseText);
        if (!mosaics.length) {
            list.innerHTML = '<p class="dim text-12 p-10">No mosaics yet. <a href="smack-mosaics.php?new=1' + (__ssPostLongPostId > 0 ? '&amp;post=' + __ssPostLongPostId : '') + '" target="_blank" style="color:var(--link);">Build one →</a></p>';
            return;
        }
        var html = '';
        mosaics.forEach(function (m) {
            var id = parseInt(m.id, 10) || 0;
            // SS-1762: a strip of the mosaic's own photos, in saved order, so the
            // row shows which mosaic it is. The photo ids ride on the tiles.
            var photos = Array.isArray(m.photos) ? m.photos : [];
            var strip = '';
            photos.forEach(function (p) {
                strip += '<img src="' + mosaicEsc(__ssPostLongBase + p.path) + '" data-image-id="' + (parseInt(p.id, 10) || 0) + '"'
                       + ' class="img-contain" loading="lazy" alt=""'
                       + ' style="width:56px;height:56px;object-fit:cover;border-radius:2px;flex:0 0 auto;">';
            });
            var more = (parseInt(m.photo_count, 10) || 0) - photos.length;
            if (more > 0) strip += '<span style="font-size:11px;color:var(--dim);align-self:center;">+' + more + '</span>';
            if (!strip) strip = '<span style="font-size:11px;color:var(--dim);">No photos</span>';
            // SS-1757: no inline handlers. The list's one delegated click
            // listener inserts the row's mosaic; the hover is CSS
            // (.mosaic-picker-row:hover in admin-theme-geometry-master.css).
            var mosaicCode = '[mosaic:' + id + ']';
            mosaicCode = window.SnapShortcodeVocabulary?.format(mosaicCode) ?? mosaicCode;
            html += '<div class="mosaic-picker-row" data-mosaic-id="' + id + '" style="'
                  + 'cursor:pointer;padding:10px 14px;border:1px solid var(--border);border-radius:3px;'
                  + 'margin-bottom:6px;transition:background .15s;">'
                  + '<div style="display:flex;justify-content:space-between;align-items:center;">'
                  + '<span style="font-size:13px;">' + mosaicEsc(m.title) + '</span>'
                  + '<code style="font-size:11px;color:var(--dim);">' + mosaicEsc(mosaicCode) + '</code>'
                  + '</div>'
                  + '<div class="mosaic-picker-photos" style="display:flex;gap:4px;margin-top:8px;overflow:hidden;">' + strip + '</div>'
                  + '</div>';
        });
        list.innerHTML = html;
    };
    xhr.send();
}
function closeMosaicModal() {
    document.getElementById('mosaic-modal').style.display = 'none';
}
function insertMosaic(id) {
    var sc = '[mosaic:' + id + ']';
    sc = window.SnapShortcodeVocabulary?.format(sc) ?? sc;
    var ta = document.getElementById('long-content');
    var start = ta.selectionStart, end = ta.selectionEnd;
    var before = ta.value.substring(0, start);
    var after  = ta.value.substring(end);
    // Insert on its own line with surrounding blank lines
    var insert = '\n\n' + sc + '\n\n';
    ta.value = before + insert + after;
    ta.selectionStart = ta.selectionEnd = start + insert.length;
    ta.focus();
    closeMosaicModal();
}
document.getElementById('mosaic-insert-btn').addEventListener('click', openMosaicModal);
document.getElementById('mosaic-modal-list').addEventListener('click', function (e) {
    var row = e.target.closest ? e.target.closest('.mosaic-picker-row') : null;
    if (!row || !this.contains(row)) return;
    var id = parseInt(row.getAttribute('data-mosaic-id'), 10) || 0;
    if (id > 0) insertMosaic(id);
});
document.getElementById('mosaic-modal').addEventListener('click', function (e) {
    if (e.target === this) closeMosaicModal();
});

// --- BUCKET: this post's working set of Gallery photos ---
// Whole block is inert on an unsaved post — there is no post id for a bucket to
// belong to, so the panel renders an explanation instead of these controls.
(function () {
    var panel = document.getElementById('bucket-panel');
    var strip = document.getElementById('bucket-selected');
    if (!panel || !strip) return;

    var POST_ID    = __ssPostLongPostId;
    var BASE       = __ssPostLongBase;
    var bucketIds  = [];      // ordered image ids in the bucket
    var known      = {};      // id → {id, name, path} for everything seen this session
    var gridOrder  = [];      // ids currently listed in the picker
    var lastPickIndex = null; // anchor for shift-click range selection
    var dirty      = false;   // unsaved changes?
    var searchTimer = null;

    // Room 11628: the toolbar IMG button inserts from this post's own photos,
    // including picks not saved yet. The Gallery picker reads the live list here.
    window.ssLongformBucketIds = function () { return bucketIds.slice(); };

    var statusEl = document.getElementById('bucket-status');
    var picker   = document.getElementById('bucket-picker');
    var grid     = document.getElementById('bucket-grid');
    var countEl  = document.getElementById('bucket-count');
    var searchEl = document.getElementById('bucket-search');
    var hideUsedEl = document.getElementById('bucket-hide-used');

    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    var saveBtn = document.getElementById('bucket-save-btn');

    // Room 11656: the bucket travels with the post form in this hidden field,
    // so saving the post saves the bucket. Kept equal to bucketIds at all times.
    var bucketField = document.getElementById('bucket-image-ids');
    function syncField() {
        if (bucketField) bucketField.value = JSON.stringify(bucketIds);
    }
    // Start from the SAVED bucket the server printed into the field, not from
    // an empty list. Codex, room 11660: the bucket request takes a moment, and
    // a Gallery pick made before it answers used to push onto [] and mark the
    // bucket dirty. load() then (rightly) kept the dirty list instead of the
    // server's, so the saved photos were dropped and the next post save wrote
    // the shorter list. Seeded here, an early pick is added to the saved list.
    if (bucketField) {
        try {
            var seeded = JSON.parse(bucketField.value || '[]');
            if (Array.isArray(seeded)) {
                bucketIds = seeded.map(function (n) { return parseInt(n, 10); })
                                  .filter(function (n, i, all) { return n > 0 && all.indexOf(n) === i; });
            }
        } catch (err) { /* malformed field: keep [] and let load() supply the bucket */ }
    }
    // A new post has no id yet, so its bucket can only be saved WITH the post.
    // The separate Save bucket button would always fail there; hide it.
    if (!POST_ID && saveBtn) saveBtn.hidden = true;

    function setStatus(msg) {
        statusEl.textContent = msg;
    }

    function photoCount(n) {
        return n + ' photo' + (n === 1 ? '' : 's');
    }

    // Clean: quiet count, save disabled (nothing to save). Dirty: save lights
    // accent and enables, so the signal to save lives on the button you press.
    function setClean(count) {
        dirty = false;
        syncField();
        if (!POST_ID) {
            setStatus(count ? photoCount(count) + ' — saved with the post' : 'Empty');
        } else {
            setStatus(count ? photoCount(count) + ' saved' : 'Empty');
        }
        if (saveBtn) { saveBtn.classList.remove('is-dirty'); saveBtn.disabled = true; }
    }

    function markDirty() {
        dirty = true;
        syncField();
        setStatus(photoCount(bucketIds.length) + (POST_ID ? ' — unsaved' : ' — saved with the post'));
        if (saveBtn) { saveBtn.classList.add('is-dirty'); saveBtn.disabled = false; }
    }

    // Room 11656 (Sean's ruling): a photo picked from the Gallery goes INTO the
    // bucket as part of being inserted; nothing reaches the post around it.
    // The Gallery picker calls this with the photo's id, name and thumbnail
    // path, so the strip can draw a photo the bucket grid never loaded.
    window.ssLongformBucketAdd = function (id, info) {
        id = parseInt(id, 10);
        if (!id) return false;
        if (info && !known[id]) known[id] = { id: id, name: info.name || '', path: info.path || '' };
        if (bucketIds.indexOf(id) !== -1) return false;
        bucketIds.push(id);
        markDirty();
        renderGrid();
        renderStrip();
        return true;
    };

    function load(q) {
        var url = 'smack-post-long.php?ajax=bucket&post_id=' + POST_ID
                + (q ? '&q=' + encodeURIComponent(q) : '')
                + (hideUsedEl && hideUsedEl.checked ? '&unused=1' : '');
        var xhr = new XMLHttpRequest();
        xhr.open('GET', url, true);
        xhr.onload = function () {
            if (xhr.status !== 200) { setStatus('Could not load the gallery.', true); return; }
            var resp;
            try { resp = JSON.parse(xhr.responseText); }
            catch (e) { setStatus('Could not load the gallery.', true); return; }

            gridOrder = [];
            lastPickIndex = null;   // grid order just changed; the old anchor is meaningless
            (resp.images || []).forEach(function (im) {
                known[im.id] = im;
                gridOrder.push(parseInt(im.id, 10));
            });
            // Known so the strip can draw them, but NOT in gridOrder — the grid
            // shows what the search asked for, the strip shows the bucket.
            (resp.extra || []).forEach(function (im) { known[im.id] = im; });
            // Only adopt the SAVED bucket on the first load. Re-reading it after
            // a search would throw away picks not yet saved.
            if (!dirty) {
                bucketIds = (resp.bucket || []).map(function (n) { return parseInt(n, 10); });
                setClean(bucketIds.length);
            }
            // A capped list must never look like the whole list.
            countEl.textContent = resp.capped
                ? 'Showing the ' + resp.shown + ' newest of ' + resp.total + (resp.unused ? ' unused' : '') + ' photos — search by name to reach the rest.'
                : 'Showing all ' + resp.total + (resp.unused ? ' unused' : '') + ' photo' + (resp.total === 1 ? '' : 's') + '.';
            renderGrid();
            renderStrip();
        };
        xhr.send();
    }

    function renderStrip() {
        if (!bucketIds.length) {
            strip.innerHTML = '<p class="dim" style="padding:10px;margin:0;font-size:12px;">'
                            + 'Nothing in the bucket yet. Add the photos this post is built from.</p>';
            return;
        }
        var html = '';
        bucketIds.forEach(function (id) {
            var im = known[id];
            if (!im) return;
            // object-fit:contain — the shape of a photo is the thing that matters
            // when these are headed for an arrangement.
            html += '<div data-drag-id="' + id + '" draggable="true" style="position:relative;width:72px;height:72px;border:1px solid var(--border);'
                  + 'border-radius:3px;overflow:hidden;flex-shrink:0;background:var(--input-bg, #111);" title="' + esc(im.name || '') + '">'
                  + '<img src="' + BASE + im.path + '" class="img-contain" loading="lazy" alt="">'
                  + '<button type="button" data-remove="' + id + '" title="Remove from bucket" aria-label="Remove from bucket"'
                  + ' style="position:absolute;top:2px;right:2px;background:rgba(0,0,0,.7);border:none;color:var(--danger, #ff5555);'
                  + 'cursor:pointer;width:20px;height:20px;border-radius:50%;font-size:13px;line-height:1;padding:0;'
                  + 'display:flex;align-items:center;justify-content:center;">×</button>'
                  + '</div>';
        });
        strip.innerHTML = html;
    }

    function renderGrid() {
        var html = '';
        gridOrder.forEach(function (id) {
            var im = known[id];
            if (!im) return;
            var inBucket = bucketIds.indexOf(id) !== -1;
            html += '<div data-pick="' + id + '" data-drag-id="' + id + '" draggable="true" title="' + esc(im.name || '') + '"'
                  + ' style="cursor:pointer;position:relative;aspect-ratio:1;border:2px solid '
                  + (inBucket ? 'var(--accent)' : 'transparent') + ';border-radius:3px;overflow:hidden;background:var(--input-bg, #111);">'
                  + '<img src="' + BASE + im.path + '" class="img-contain" loading="lazy" alt="">';
            if (inBucket) {
                html += '<div style="position:absolute;top:3px;right:3px;background:var(--accent);color:var(--text-muted, #111);'
                      + 'border-radius:50%;width:18px;height:18px;display:flex;align-items:center;'
                      + 'justify-content:center;font-size:11px;font-weight:700;">&#10003;</div>';
            }
            html += '</div>';
        });
        grid.innerHTML = html || '<p style="color:var(--dim);font-size:12px;grid-column:1/-1;">No photos match.</p>';
    }

    // Delegated clicks: the grid and strip are re-rendered constantly, so
    // per-tile handlers would be rebound on every keystroke of a search.
    // lastPickIndex is the anchor for shift-click range selection; reset on
    // every load() because the grid order changes with search/scope.
    grid.addEventListener('click', function (e) {
        var tile = e.target.closest('[data-pick]');
        if (!tile) return;
        var id  = parseInt(tile.getAttribute('data-pick'), 10);
        var idx = gridOrder.indexOf(id);

        if (e.shiftKey && lastPickIndex !== null && idx !== -1) {
            // Shift-click grabs the whole run between the last photo you clicked
            // and this one — and ADDS them (never toggles off), so dragging a
            // range can only ever build the selection, not silently gut it.
            var lo = Math.min(lastPickIndex, idx), hi = Math.max(lastPickIndex, idx);
            for (var k = lo; k <= hi; k++) {
                var rid = gridOrder[k];
                if (bucketIds.indexOf(rid) === -1) bucketIds.push(rid);
            }
        } else {
            var i = bucketIds.indexOf(id);
            if (i === -1) bucketIds.push(id); else bucketIds.splice(i, 1);
        }
        lastPickIndex = idx;
        markDirty();
        renderGrid();
        renderStrip();
    });

    // Room 11630: dragging a bucket photo into the body must drop the Gallery
    // shortcode, the same one the GALLERY button inserts. Left to the browser,
    // dragging the <img> drops its src: the 900px aspect THUMBNAIL (a_*.jpg),
    // which then renders stretched across the column. The shortcode lets the
    // site render the original at the size the post asks for.
    var pendingDragId = null;   // a Gallery-grid photo being dragged, not yet in the bucket
    panel.addEventListener('dragstart', function (e) {
        var tile = e.target && e.target.closest ? e.target.closest('[data-drag-id]') : null;
        if (!tile || !e.dataTransfer) return;
        var id = parseInt(tile.getAttribute('data-drag-id'), 10);
        if (!id) return;
        // Room 11656: a photo dragged in from the Gallery grid joins the bucket,
        // but only if it is actually dropped (Codex, room 11663: a cancelled
        // drag must add nothing). Remember it here; dragend decides. Strip tiles
        // are already in the bucket.
        pendingDragId = tile.hasAttribute('data-pick') ? id : null;
        e.dataTransfer.clearData();   // drop the browser's own URL and HTML for the <img>
        var code = '[img:g' + id + '|full|center|100]';
        e.dataTransfer.setData('text/plain', '\n\n' + (window.SnapShortcodeVocabulary?.format(code) ?? code) + '\n\n');
        e.dataTransfer.effectAllowed = 'copy';
    });
    // dropEffect on dragend is 'none' when the drag was cancelled or dropped
    // somewhere that refused it, and 'copy' when the text box accepted it.
    // The drag is over by now, so redrawing the grid cannot cancel it.
    panel.addEventListener('dragend', function (e) {
        var id = pendingDragId;
        pendingDragId = null;
        if (!id || !e || !e.dataTransfer || e.dataTransfer.dropEffect === 'none') return;
        window.ssLongformBucketAdd(id);
    });

    strip.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-remove]');
        if (!btn) return;
        var id = parseInt(btn.getAttribute('data-remove'), 10);
        var i  = bucketIds.indexOf(id);
        if (i !== -1) {
            bucketIds.splice(i, 1);
            markDirty();
            renderGrid();
            renderStrip();
        }
    });

    document.getElementById('bucket-add-btn').addEventListener('click', function () {
        var open = picker.style.display === 'block';
        picker.style.display = open ? 'none' : 'block';
        if (!open && !gridOrder.length) load('');
    });
    document.getElementById('bucket-picker-close').addEventListener('click', function () {
        picker.style.display = 'none';
    });

    searchEl.addEventListener('input', function () {
        clearTimeout(searchTimer);
        var q = searchEl.value.trim();
        searchTimer = setTimeout(function () { load(q); }, 250);
    });
    if (hideUsedEl) {
        hideUsedEl.addEventListener('change', function () {
            load(searchEl.value.trim());
        });
    }

    document.getElementById('bucket-save-btn').addEventListener('click', function () {
        var btn = this;
        btn.disabled = true;
        setStatus('Saving…');
        var body = 'action=save_bucket&post_id=' + POST_ID
                 + '&image_ids=' + encodeURIComponent(JSON.stringify(bucketIds));
        var xhr = new XMLHttpRequest();
        xhr.open('POST', 'smack-post-long.php', true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onload = function () {
            btn.disabled = false;
            var resp;
            try { resp = JSON.parse(xhr.responseText); }
            catch (e) {
                // A 403 from the CSRF guard arrives as plain text, not JSON.
                setStatus('Could not save — reload the page and try again.', true);
                return;
            }
            if (resp.ok) {
                setClean(resp.count);           // disables save, drops the accent
            } else {
                setStatus(resp.error || 'Could not save the bucket.');
            }
        };
        xhr.onerror = function () {
            btn.disabled = false;
            setStatus('Could not save — check your connection and try again.', true);
        };
        xhr.send(body);
    });

    // Leaving with unsaved picks loses them, and the mosaic builder would then
    // show a bucket that does not match what is on screen. BUT submitting the
    // post itself (UPDATE TRANSMISSION / TRANSMIT) is a save, not a "leave" —
    // it must never trigger the warning. Same for the mosaic link, which opens
    // in a new tab. So the guard only fires on a genuine navigation away.
    var postForm = document.getElementById('long-post-form');
    if (postForm) postForm.addEventListener('submit', function () { dirty = false; });

    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });

    load('');
}());

// SS-1811 (PM 13331, option B): the photo the AI fill buttons read on this
// page. The long-form editor has no file picker, so ss-engine-ai-enrichment.js
// found nothing and answered "Choose an image first" on a post that had a
// cover, a bucket and pictures in its body. In order: the chosen cover, else
// the first bucket photo, else the first image block in the body -- each read
// from what the editor already shows, so unsaved picks count too.
window.snapsmackAiImageUrl = function () {
    var coverId = document.getElementById('long-cover-image-id');
    if (coverId && String(coverId.value || '').trim() !== '') {
        var full = document.getElementById('lc-cover-img');
        if (full && full.getAttribute('src')) return full.src;
        var shown = document.querySelector('#long-cover-preview img');
        if (shown && shown.getAttribute('src')) return shown.src;
    }
    var bucket = document.querySelector('#bucket-selected img');
    if (bucket && bucket.getAttribute('src')) return bucket.src;
    var body = document.querySelector('#long-image-block-list img');
    if (body && body.getAttribute('src')) return body.src;
    return '';
};

// ===== SNAPSMACK EOF =====
