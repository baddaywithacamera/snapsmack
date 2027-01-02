/**
 * SNAPSMACK — AI metadata enrichment (single-pull model)
 *
 * ONE AI call per image fills every field. VISION FILL analyses the photo and
 * populates title, caption, ALT, hashtags, and matching categories/albums in a
 * single request; the result is cached client-side. The per-field buttons
 * (AI TITLE / AI CAPTION / AI HASHTAGS) draw from that cache instead of each
 * firing their own request — so a photo is never billed 2–3× for different
 * fields. If no pull has happened yet, the first field button triggers the one
 * vision run, then fills from it. RE-RUN clears the cache and re-analyses.
 *
 * Sources for the pull: a file picker (#post-file-input, new-post page) or the
 * already-uploaded image URL (data-image-url on #btn-ai-vision, edit page).
 *
 * (Superseded the older per-field mode=enrich text-refine + saved-prompt library
 *  — deliberately removed 0.7.512: it was the source of the triple-bill.)
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

(function () {
    'use strict';

    var endpoint = 'smack-ai-assist.php';
    var rows = [];

    // The single cached vision result for the current image, and an in-flight
    // promise so concurrent clicks share ONE request (never double-bill).
    var visionCache = null;
    var visionCacheFor = '';    // the photo that reading was of
    var visionInFlight = {};    // photo => the one request reading it

    var fieldMap = {
        title: {
            selector: 'input[name="title"]',
            label: 'AI TITLE',
            key: 'title'
        },
        caption: {
            selector: 'textarea[name="desc"], textarea[name="content"]',
            label: 'AI CAPTION',
            key: 'caption'
        },
        hashtags: {
            selector: 'input[name="tags"]',
            label: 'AI HASHTAGS',
            key: 'tags'          // vision returns hashtags under 'tags'
        },
        alt: {
            selector: 'input[name="alt"], textarea[name="alt"]',
            label: 'AI ALT',
            key: 'alt'
        }
    };

    function request(data) {
        var body = new FormData();
        Object.keys(data).forEach(function (key) {
            body.append(key, typeof data[key] === 'string' ? data[key] : JSON.stringify(data[key]));
        });
        return fetch(endpoint, {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: body
        }).then(function (response) {
            return response.json();
        });
    }

    function setStatus(item, message, error) {
        if (!item || !item.status) return;
        item.status.textContent = message || '';
        item.status.classList.toggle('is-error', Boolean(error));
    }

    // ── Image source → downscaled data URL ───────────────────────────────────
    // Vision is billed by image size; a 600px long-edge thumb carries all the
    // detail these fields need (mirrors SYBU's _load_image_part).
    function downscaleToDataUrl(file, maxEdge) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                var w = img.naturalWidth || 1;
                var h = img.naturalHeight || 1;
                var scale = Math.min(1, maxEdge / Math.max(w, h));
                var canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(w * scale));
                canvas.height = Math.max(1, Math.round(h * scale));
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                URL.revokeObjectURL(url);
                try { resolve(canvas.toDataURL('image/jpeg', 0.85)); }
                catch (e) { reject(e); }
            };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('image load failed')); };
            img.src = url;
        });
    }

    // Same, from a same-origin image URL — the edit page has no file picker.
    function downscaleUrlToDataUrl(src, maxEdge) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.onload = function () {
                var w = img.naturalWidth || 1;
                var h = img.naturalHeight || 1;
                var scale = Math.min(1, maxEdge / Math.max(w, h));
                var canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(w * scale));
                canvas.height = Math.max(1, Math.round(h * scale));
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                try { resolve(canvas.toDataURL('image/jpeg', 0.85)); }
                catch (e) { reject(e); }
            };
            img.onerror = function () { reject(new Error('image load failed')); };
            img.src = src;
        });
    }

    // SS-1811 (PM 13331, option B): a page with no file picker and no fixed
    // image -- the long-form editor -- says where its photo is by providing
    // window.snapsmackAiImageUrl(), which returns a same-origin image address
    // or ''. Before this the long-form page had no source at all and every
    // fill button answered "Choose an image first".
    function pageImageUrl() {
        if (typeof window.snapsmackAiImageUrl !== 'function') return '';
        try { return String(window.snapsmackAiImageUrl() || ''); } catch (e) { return ''; }
    }

    // Such a page may also know the photo's own file name, when the address is
    // only a thumbnail or a preview that has none.
    function pageImageName() {
        if (typeof window.snapsmackAiImageName !== 'function') return '';
        try { return String(window.snapsmackAiImageName() || ''); } catch (e) { return ''; }
    }

    // Which photo the buttons would read now. A reading of one photo must not
    // fill in another's words, whether it is kept or still on its way (SS-1814).
    function currentPhoto() {
        var fileInput = document.getElementById('post-file-input');
        var file = fileInput && fileInput.files && fileInput.files[0];
        if (file) return 'file:' + [file.name, file.size, file.lastModified].join('|');
        var vb = document.getElementById('btn-ai-vision');
        return (vb && vb.getAttribute('data-image-url')) || pageImageUrl();
    }

    function haveReading() {
        return Boolean(visionCache) && visionCacheFor === currentPhoto();
    }

    // The image's file name (new post: the chosen file; edit page: the stored
    // upload). Sent alongside the pixels so a prompt can use "the filename".
    function currentImageName() {
        var fileInput = document.getElementById('post-file-input');
        var file = fileInput && fileInput.files && fileInput.files[0];
        if (file && file.name) return file.name;
        if (pageImageName()) return pageImageName();
        var vb = document.getElementById('btn-ai-vision');
        var url = (vb && vb.getAttribute('data-image-url')) || pageImageUrl();
        if (!url) return '';
        try { return decodeURIComponent(url.split('?')[0].split('/').pop() || ''); }
        catch (e) { return url.split('?')[0].split('/').pop() || ''; }
    }

    // Resolve the current image to a data URL, or null if none is available.
    function currentImageDataUrl() {
        var fileInput = document.getElementById('post-file-input');
        var file = fileInput && fileInput.files && fileInput.files[0];
        if (file) return downscaleToDataUrl(file, 600);
        var vb = document.getElementById('btn-ai-vision');
        var url = (vb && vb.getAttribute('data-image-url')) || pageImageUrl();
        if (url) return downscaleUrlToDataUrl(url, 600);
        return Promise.resolve(null);
    }

    // ── The single pull, cached ──────────────────────────────────────────────
    // force=true re-analyses even if a cache exists (RE-RUN). Concurrent callers
    // share the same in-flight promise so a burst of clicks makes ONE request.
    function ensureVisionCache(force) {
        if (!force && haveReading()) return Promise.resolve(visionCache);
        var photo = currentPhoto();
        var name = currentImageName();
        if (visionInFlight[photo]) return visionInFlight[photo];
        visionInFlight[photo] = currentImageDataUrl().then(function (dataUrl) {
            if (!dataUrl) {
                var noimg = new Error('no-image');
                noimg._friendly = 'Choose an image first — vision reads the photo itself.';
                throw noimg;
            }
            return request({ mode: 'vision', image: dataUrl, filename: name });
        }).then(function (result) {
            delete visionInFlight[photo];
            if (photo !== currentPhoto()) {
                var moved = new Error('photo-changed');
                moved._friendly = 'The photo changed. Press again to read this one.';
                throw moved;
            }
            if (!result || !result.ok) {
                var e = new Error('vision-failed');
                e._friendly = (result && result.error) || 'Vision enrichment failed.';
                throw e;
            }
            visionCache = result;
            visionCacheFor = photo;
            return result;
        }).catch(function (e) {
            delete visionInFlight[photo];
            throw e;
        });
        return visionInFlight[photo];
    }

    function clearVisionCache() {
        visionCache = null;
    }

    // ── Fill helpers ─────────────────────────────────────────────────────────
    function setFieldValue(selector, value) {
        var field = document.querySelector(selector);
        if (!field) return;
        field.value = value;
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // Fill EVERY empty field from a pull. Non-destructive: never overwrites text
    // the author already typed (safe to press on the edit page / a half-filled
    // post). To re-derive a filled field, use its per-field button (explicit).
    function applyVision(result) {
        var setEmpty = function (selector, value) {
            if (!value) return;
            var field = document.querySelector(selector);
            if (!field) return;
            if (field.value && field.value.trim() !== '') return;
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
        };
        setEmpty(fieldMap.title.selector, result.title);
        setEmpty(fieldMap.caption.selector, result.caption);
        setEmpty('textarea[name="alt"], input[name="alt"]', result.alt);
        setEmpty(fieldMap.hashtags.selector, result.tags);

        var check = function (name, ids) {
            if (!ids || !ids.length) return;
            var want = {};
            ids.forEach(function (id) { want[String(id)] = true; });
            document.querySelectorAll('input[name="' + name + '"]').forEach(function (box) {
                if (want[String(box.value)] && !box.checked) {
                    box.checked = true;
                    box.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        };
        check('cat_ids[]', result.category_ids);
        check('album_ids[]', result.album_ids);
    }

    // A per-field button click: reuse the cached pull (or trigger the one run),
    // then set THIS field from it. Overwrites the single field — an explicit,
    // user-initiated single-field action.
    function fillField(item) {
        item.button.disabled = true;
        item.button.classList.add('is-working');
        setStatus(item, haveReading() ? 'Filling from the photo…' : 'Reading the photo…', false);
        ensureVisionCache(false).then(function (result) {
            item.button.disabled = false;
            item.button.classList.remove('is-working');
            var value = result[item.key] || '';
            if (!value) {
                setStatus(item, 'The AI returned nothing for this field.', true);
                return;
            }
            setFieldValue(fieldMap[item.type].selector, value);
            item.field.focus();
            setStatus(item, 'Filled from the photo (one AI call, reused).', false);
        }).catch(function (e) {
            item.button.disabled = false;
            item.button.classList.remove('is-working');
            setStatus(item, (e && e._friendly) || 'The AI request failed.', true);
        });
    }

    // The classic two-point "AI" sparkle, drawn in currentColor so it takes the
    // theme accent. Small — it lives INSIDE the field, at the end.
    var SPARK_SVG = '<svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false">' +
        '<path fill="currentColor" d="M12 3l1.5 4.7a4 4 0 0 0 2.8 2.8L21 12l-4.7 1.5a4 4 0 0 0-2.8 2.8L12 21l-1.5-4.7a4 4 0 0 0-2.8-2.8L3 12l4.7-1.5a4 4 0 0 0 2.8-2.8L12 3z"/>' +
        '<path fill="currentColor" d="M18.6 2.5l.6 1.9a2 2 0 0 0 1.4 1.4l1.9.6-1.9.6a2 2 0 0 0-1.4 1.4l-.6 1.9-.6-1.9a2 2 0 0 0-1.4-1.4l-1.9-.6 1.9-.6a2 2 0 0 0 1.4-1.4l.6-1.9z"/></svg>';

    function buildRow(type, field) {
        // Tuck a small theme-coloured AI sparkle at the END of the field itself,
        // rather than bolting a loud labelled button box underneath it. Clicking
        // it fills THIS field from the single vision pull. Wrap the field once so
        // the sparkle can sit inside it regardless of the label above.
        var host = field.parentNode;
        if (!host || !host.classList || !host.classList.contains('ss-ai-field')) {
            host = document.createElement('span');
            host.className = 'ss-ai-field';
            field.parentNode.insertBefore(host, field);
            host.appendChild(field);
        }

        var isArea = field.tagName === 'TEXTAREA';
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'ss-ai-spark' + (isArea ? ' ss-ai-spark--area' : '');
        button.innerHTML = SPARK_SVG;
        button.setAttribute('aria-label', 'Fill ' + (fieldMap[type].label || 'this field') + ' from the photo with AI');
        button.title = 'Fill this field from the photo — reuses the single AI vision pull, no extra charge';
        host.appendChild(button);

        var status = document.createElement('span');
        status.className = 'ss-ai-enrich-status ss-ai-spark-status';
        status.setAttribute('aria-live', 'polite');
        host.insertAdjacentElement('afterend', status);

        var item = {
            type: type,
            key: fieldMap[type].key,
            field: field,
            row: host,
            button: button,
            status: status
        };
        rows.push(item);
        button.addEventListener('click', function () { fillField(item); });
    }

    // ── VISION FILL (fill-all) + RE-RUN ──────────────────────────────────────
    function setVisionStatus(el, message, error) {
        if (!el) return;
        el.textContent = message || '';
        el.classList.toggle('is-error', Boolean(error));
    }

    function runVisionFill(button, status, force) {
        button.disabled = true;
        button.classList.add('is-working');
        setVisionStatus(status, force ? 'Re-analysing the photo…'
                                      : (haveReading() ? 'Filling from the photo…' : 'Reading the photo…'), false);
        ensureVisionCache(force).then(function (result) {
            button.disabled = false;
            button.classList.remove('is-working');
            applyVision(result);
            setVisionStatus(status, 'Filled empty fields from the photo — review before publishing.', false);
        }).catch(function (e) {
            button.disabled = false;
            button.classList.remove('is-working');
            setVisionStatus(status, (e && e._friendly) || 'The vision request failed.', true);
        });
    }

    function wireVision() {
        var button = document.getElementById('btn-ai-vision');
        var fileInput = document.getElementById('post-file-input');
        var status = document.getElementById('ai-vision-status');
        var rerun = document.getElementById('btn-ai-vision-rerun');

        // Choosing a different file invalidates the cached pull.
        if (fileInput) {
            fileInput.addEventListener('change', clearVisionCache);
        }

        if (button && (fileInput || button.getAttribute('data-image-url'))) {
            button.addEventListener('click', function () { runVisionFill(button, status, false); });
        }
        if (rerun) {
            rerun.addEventListener('click', function () {
                clearVisionCache();
                runVisionFill(rerun, status, true);
            });
        }
    }

    function initialise() {
        wireVision();
        // Build the per-field fill buttons wherever those fields exist. No prompt
        // library to load — the buttons just draw from the single vision pull.
        Object.keys(fieldMap).forEach(function (type) {
            var field = document.querySelector(fieldMap[type].selector);
            if (field) buildRow(type, field);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialise);
    } else {
        initialise();
    }
})();

// ===== SNAPSMACK EOF =====
