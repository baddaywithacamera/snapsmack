// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
/**
 * Visual controls for inline image shortcodes in the longform editor.
 * Prose remains plain text. Only [img:gID|size|align|width] entries become
 * WordPress-style visual blocks, and every edit is written back to the source.
 */
(function () {
    'use strict';

    var panel = document.getElementById('long-image-blocks');
    var list = document.getElementById('long-image-block-list');
    var targetId = panel ? (panel.getAttribute('data-target') || '') : '';
    var ta = (targetId && document.getElementById(targetId))
        || document.getElementById('long-content')
        || document.getElementById('page-content')
        || document.getElementById('desc');
    if (!ta || !panel || !list) return;

    // Switchable snap rule pending owner limit decision:
    // set to [25, 33, 50, 67, 100] to snap to COLD SNAP stops, or null for 5%-step clamping.
    var SNAP_WIDTH_STOPS = null;

    var base = panel.getAttribute('data-base') || '';
    var rotationEnabled = panel.getAttribute('data-rotation-enabled') === '1';
    var timer = null;
    // SS-1626: the block objects the visible cards hold. The card list only
    // refreshes 120ms after an edit, so remove() renumbers these in place;
    // otherwise a later card keeps its old ordinal and can rewrite the wrong image.
    var currentBlocks = [];
    var galleryCache = {};
    var libraryCache = {};
    // SS-1792: a caption the author hid with "Show caption" is kept here, so
    // ticking it again brings back the same words. Keyed by image, because
    // the cards are rebuilt 120ms after every edit.
    var captionDrafts = {};
    var rx = /\[img:\s*(g)?\s*(\d+)(?:\s*\|\s*(small|wall|full))?(?:\s*\|\s*(left|center|right|none))?(?:\s*\|\s*(\d{1,3})(?:%)?)?(?:\s*\|\s*(decorative))?(?:\s*\|\s*r(90|180|270))?\s*\]/gi;
    var imageAlias = globalThis.SnapShortcodeVocabulary?.names.img;
    if (imageAlias && /^[a-z][a-z0-9_-]*$/.test(imageAlias)) {
        var imageArgs = rx.source.slice('\\[img:'.length, -'\\]'.length);
        rx = new RegExp('(?:\\[img:|\\{\\{' + imageAlias + ':)' + imageArgs + '(?:\\]|\\}\\})', 'gi');
    }

    function clampWidth(value) {
        return Math.max(20, Math.min(100, Math.round(value)));
    }

    function snapWidth(value) {
        var clamped = clampWidth(value);
        if (Array.isArray(SNAP_WIDTH_STOPS) && SNAP_WIDTH_STOPS.length) {
            return SNAP_WIDTH_STOPS.reduce(function (best, stop) {
                return Math.abs(stop - clamped) < Math.abs(best - clamped) ? stop : best;
            }, SNAP_WIDTH_STOPS[0]);
        }
        return Math.max(20, Math.min(100, Math.round(clamped / 5) * 5));
    }

    function esc(value) {
        return String(value || '').replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function unesc(value) {
        var el = document.createElement('textarea');
        el.innerHTML = String(value || '');
        return el.value;
    }

    function figureWrapperAt(text, start, end) {
        var before = text.substring(0, start);
        var after = text.substring(end);
        var openMatch = before.match(/<figure(?:\s+[^>]*)?>\s*$/i);
        var closeMatch = after.match(/^\s*(?:<figcaption(?:\s+[^>]*)?>([\s\S]*?)<\/figcaption>\s*)?<\/figure>/i);
        if (openMatch && closeMatch) {
            return {
                wrapped: true,
                figStart: start - openMatch[0].length,
                figEnd: end + closeMatch[0].length,
                caption: closeMatch[1] ? unesc(closeMatch[1].replace(/<[^>]+>/g, '')).trim() : ''
            };
        }
        return { wrapped: false, figStart: start, figEnd: end, caption: '' };
    }

    function parse() {
        var blocks = [];
        var match;
        rx.lastIndex = 0;
        while ((match = rx.exec(ta.value)) !== null) {
            var grey = match[0].startsWith('{{');
            if (grey !== match[0].endsWith('}}')) continue;
            var wrap = figureWrapperAt(ta.value, match.index, rx.lastIndex);
            blocks.push({
                ordinal: blocks.length,   // SS-1626: survives a rewrite; offsets do not
                start: match.index,
                end: rx.lastIndex,
                figStart: wrap.figStart,
                figEnd: wrap.figEnd,
                wrapped: wrap.wrapped,
                caption: wrap.caption,
                grey: grey,
                gallery: !!match[1],
                id: parseInt(match[2], 10),
                size: match[3] || 'full',
                // SS-1314: legacy "none" is center, as core/parser.php renders it.
                align: match[4] && match[4].toLowerCase() !== 'none' ? match[4] : 'center',
                width: match[5] ? clampWidth(parseInt(match[5], 10)) : 100,
                decorative: !!match[6],
                rotation: Number(match[7] || 0)
            });
        }
        return blocks;
    }

    function shortcode(block) {
        var tag = '[img:' + (block.gallery ? 'g' : '') + block.id + '|' + block.size + '|' + block.align + '|' + block.width + (block.decorative ? '|decorative' : '') + (block.rotation ? '|r' + block.rotation : '') + ']';
        return globalThis.SnapShortcodeVocabulary?.format(tag, block.grey) ?? tag;
    }

    function renderedBlock(block) {
        var code = shortcode(block);
        var cap = String(block.caption || '').trim();
        if (!cap) return code;
        return '<figure class="snap-image-figure">' + code + '<figcaption>' + esc(cap) + '</figcaption></figure>';
    }

    function currentBounds(block) {
        var blocks = parse();
        var live = blocks[block.ordinal];
        if (!live || live.id !== block.id || live.gallery !== block.gallery) {
            return null;
        }
        return live;
    }

    function replace(block, next) {
        var at = currentBounds(block);
        if (!at) return;
        var merged = Object.assign({}, at, next);
        ta.value = ta.value.substring(0, at.figStart) + renderedBlock(merged) + ta.value.substring(at.figEnd);
        ta.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function remove(block) {
        var at = currentBounds(block);
        if (!at) return;
        ta.value = (ta.value.substring(0, at.figStart) + ta.value.substring(at.figEnd))
            .replace(/\n{3,}/g, '\n\n');
        var gone = block.ordinal;
        currentBlocks.forEach(function (b) {
            if (b === block) b.ordinal = -1;          // its card can no longer write
            else if (b.ordinal > gone) b.ordinal -= 1; // everything after it moved up one
        });
        ta.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function imageUrl(image, rotation) {
        var path = image && (image.img_thumb_aspect || image.img_thumb_square || image.img_file);
        if (rotation && image && image.img_file) {
            var source = String(image.img_file).replace(/\\/g, '/').replace(/^\/+/, '');
            var split = source.lastIndexOf('/');
            path = 'img_uploads/longform-rotations/r' + rotation + '/'
                + source.slice(0, split + 1) + 'thumbs/a_' + source.slice(split + 1);
        }
        return path ? base + String(path).replace(/^\//, '') : '';
    }

    function rotate(block, delta, controls, status) {
        var at = currentBounds(block);
        if (!at) return;
        var angle = (at.rotation + delta + 360) % 360;
        function apply() {
            var live = currentBounds(block);
            if (!live || live.rotation !== at.rotation) return;
            var cover = document.getElementById('long-cover-image-id');
            var placements = live.gallery && !live.decorative && cover && Number(cover.value) === live.id
                ? parse().filter(function (item) { return item.gallery && !item.decorative && item.id === live.id; })
                : [live];
            // Work from the last token backwards to preserve the other offsets.
            for (var index = placements.length - 1; index >= 0; index--) {
                var placement = placements[index];
                placement.rotation = angle;
                ta.value = ta.value.slice(0, placement.start) + shortcode(placement) + ta.value.slice(placement.end);
            }
            ta.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (!angle) { apply(); return; }

        controls.forEach(function (button) { button.disabled = true; });
        status.textContent = 'Rotating…';
        var data = new URLSearchParams({
            action: 'rotate_image_block', image_id: String(at.id),
            gallery: at.gallery ? '1' : '0', angle: String(angle)
        });
        fetch('smack-post-long.php', { method: 'POST', body: data })
            .then(function (response) { return response.json(); })
            .then(function (result) {
                if (!result.ok) throw new Error(result.error || 'Could not rotate this image.');
                status.textContent = '';
                apply();
            })
            .catch(function (error) { status.textContent = error.message; })
            .finally(function () {
                controls.forEach(function (button) { button.disabled = false; });
            });
    }

    function render() {
        var blocks = parse();
        currentBlocks = blocks;
        panel.style.display = blocks.length ? 'block' : 'none';
        list.innerHTML = '';
        if (!blocks.length) return;

        blocks.forEach(function (block, index) {
            var image = block.gallery ? galleryCache[block.id] : libraryCache[block.id];
            // SS-1792: the box shows the caption in the post; failing that,
            // one the author hid; failing that, the image's stored caption
            // (Media Library). Only a caption in the post is shown on the page.
            var captionKey = (block.gallery ? 'g' : '') + block.id;
            var storedCaption = image && image.img_caption ? String(image.img_caption) : '';
            var captionShown = String(block.caption || '').trim() !== '';
            var captionText = captionShown ? block.caption
                : (captionDrafts[captionKey] !== undefined ? captionDrafts[captionKey] : storedCaption);
            var previewPath = imageUrl(image, block.rotation);
            var card = document.createElement('article');
            card.style.cssText = 'position:relative;border:1px solid var(--border);background:var(--card-bg,rgba(255,255,255,.02));padding:12px;border-radius:4px;';
            card.innerHTML =
                '<div style="display:flex;justify-content:space-between;gap:10px;align-items:center;margin-bottom:9px;">' +
                    '<strong style="font-size:11px;">IMAGE ' + (index + 1) + (image && image.img_title ? ' · ' + esc(image.img_title) : ' · #' + block.id) + '</strong>' +
                    '<button type="button" data-remove style="border:0;background:transparent;color:var(--danger,#d66);cursor:pointer;font-size:11px;">REMOVE</button>' +
                '</div>' +
                '<div data-stage style="position:relative;width:100%;min-height:90px;background:var(--input-bg,#111);overflow:hidden;">' +
                    '<div data-visual style="position:relative;width:' + block.width + '%;max-width:100%;margin:' + (block.align === 'left' ? '0 auto 0 0' : block.align === 'right' ? '0 0 0 auto' : '0 auto') + ';">' +
                        (previewPath ? '<img src="' + esc(previewPath) + '" alt="" style="display:block;width:100%;height:auto;max-height:260px;object-fit:contain;background:#111;">' : '<div style="height:110px;display:grid;place-items:center;color:var(--dim,#888);font-size:11px;">IMAGE #' + block.id + '</div>') +
                        // SS-1625: keep the full 16px handle inside overflow:hidden [data-stage] at 100% width.
                        '<button type="button" data-handle title="Drag to resize" style="position:absolute;right:0;top:0;width:16px;height:100%;border:0;border-radius:3px;background:var(--accent,#64d94f);opacity:.88;cursor:ew-resize;touch-action:none;"></button>' +
                    '</div>' +
                '</div>' +
                '<div style="display:grid;grid-template-columns:minmax(150px,1fr) 72px 120px;gap:10px;align-items:center;margin-top:10px;">' +
                    '<input data-width type="range" min="20" max="100" step="5" value="' + block.width + '">' +
                    '<output data-output style="font-size:12px;text-align:right;">' + block.width + '%</output>' +
                    '<select data-align style="width:100%;"><option value="left"' + (block.align === 'left' ? ' selected' : '') + '>Left</option><option value="center"' + (block.align === 'center' ? ' selected' : '') + '>Centre</option><option value="right"' + (block.align === 'right' ? ' selected' : '') + '>Right</option></select>' +
                '</div>' +
                (rotationEnabled && image && image.img_file
                    ? '<div><button type="button" class="btn-smack-ghost btn-sm" data-rotate="-90">Rotate left</button> ' +
                        '<button type="button" class="btn-smack-ghost btn-sm" data-rotate="90">Rotate right</button> ' +
                        '<span data-rotate-status role="status"></span></div>' : '') +
                '<div style="margin-top:8px;">' +
                    '<label class="sib-caption-show"><input data-caption-show type="checkbox"' + (captionShown ? ' checked' : '') + '> Show caption</label>' +
                    '<input data-caption type="text" placeholder="Caption (optional)" value="' + esc(captionText) + '" style="width:100%;font-size:12px;">' +
                '</div>';

            var rotateControls = Array.from(card.querySelectorAll('[data-rotate]'));
            rotateControls.forEach(function (button) {
                button.addEventListener('click', function () {
                    rotate(block, Number(button.getAttribute('data-rotate')), rotateControls,
                        card.querySelector('[data-rotate-status]'));
                });
            });
            var previewImage = card.querySelector('[data-visual] img');
            if (previewImage && block.rotation) {
                previewImage.addEventListener('error', function () { this.src = imageUrl(image, 0); }, { once: true });
            }
            var range = card.querySelector('[data-width]');
            var output = card.querySelector('[data-output]');
            var visual = card.querySelector('[data-visual]');
            var stage = card.querySelector('[data-stage]');
            function previewWidth(value) {
                value = snapWidth(value);
                range.value = value;
                output.textContent = value + '%';
                visual.style.width = value + '%';
                return value;
            }
            range.addEventListener('input', function () { previewWidth(parseInt(this.value, 10)); });
            range.addEventListener('change', function () {
                replace(block, { width: parseInt(this.value, 10) });
            });
            card.querySelector('[data-align]').addEventListener('change', function () {
                replace(block, { align: this.value });
            });
            // SS-1792. Typing a caption shows it, as before. Clearing it removes
            // it. "Show caption" hides it without losing the words, and ticking
            // it shows the words in the box (including a pre-filled stored
            // caption). The text is escaped by renderedBlock(), as before.
            var captionInput = card.querySelector('[data-caption]');
            var captionShow = card.querySelector('[data-caption-show]');
            captionInput.addEventListener('change', function () {
                var text = String(this.value || '');
                if (text.trim() === '') {
                    delete captionDrafts[captionKey];
                    captionShow.checked = false;
                    replace(block, { caption: '' });
                    return;
                }
                captionShow.checked = true;
                replace(block, { caption: text });
            });
            captionShow.addEventListener('change', function () {
                var text = String(captionInput.value || '');
                if (this.checked) {
                    if (text.trim() === '') { this.checked = false; return; }
                    delete captionDrafts[captionKey];
                    replace(block, { caption: text });
                } else {
                    captionDrafts[captionKey] = text;
                    replace(block, { caption: '' });
                }
            });
            card.querySelector('[data-remove]').addEventListener('click', function () { remove(block); });

            card.querySelector('[data-handle]').addEventListener('pointerdown', function (event) {
                event.preventDefault();
                this.setPointerCapture(event.pointerId);
                var handle = this;
                function move(e) {
                    var rect = stage.getBoundingClientRect();
                    if (!rect.width) return;
                    var pct = block.align === 'right'
                        ? ((rect.right - e.clientX) / rect.width) * 100
                        : block.align === 'center'
                            ? (((e.clientX - (rect.left + rect.width / 2)) * 2) / rect.width) * 100
                            : ((e.clientX - rect.left) / rect.width) * 100;
                    previewWidth(pct);
                }
                function up() {
                    handle.removeEventListener('pointermove', move);
                    handle.removeEventListener('pointerup', up);
                    handle.removeEventListener('pointercancel', up);
                    replace(block, { width: parseInt(range.value, 10) });
                }
                handle.addEventListener('pointermove', move);
                handle.addEventListener('pointerup', up);
                handle.addEventListener('pointercancel', up);
            });
            list.appendChild(card);
        });
    }

    function resolveAndRender() {
        var blocks = parse();
        var gIds = blocks.filter(function (b) { return b.gallery; }).map(function (b) { return b.id; });
        gIds = gIds.filter(function (id, i) { return gIds.indexOf(id) === i && !galleryCache[id]; });
        var lIds = blocks.filter(function (b) { return !b.gallery; }).map(function (b) { return b.id; });
        lIds = lIds.filter(function (id, i) { return lIds.indexOf(id) === i && !libraryCache[id]; });

        if (!gIds.length && !lIds.length) { render(); return; }

        var reqs = [];
        if (gIds.length) {
            reqs.push(
                fetch('smack-gallery.php?ajax=1&per_page=100&ids=' + encodeURIComponent(gIds.join(',')))
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        (data.images || []).forEach(function (image) { galleryCache[parseInt(image.id, 10)] = image; });
                    })
            );
        }
        if (lIds.length) {
            reqs.push(
                fetch('smack-media.php?ajax=1&ids=' + encodeURIComponent(lIds.join(',')))
                    .then(function (response) { return response.json(); })
                    .then(function (data) {
                        (data.images || []).forEach(function (image) { libraryCache[parseInt(image.id, 10)] = image; });
                    })
            );
        }
        Promise.all(reqs)
            .then(function () { render(); })
            .catch(render);
    }

    ta.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(resolveAndRender, 120);
    });
    resolveAndRender();
}());
// ===== SNAPSMACK EOF =====
