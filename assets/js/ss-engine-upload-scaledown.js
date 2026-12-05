/**
 * SNAPSMACK - Upload scale-down (SS-1151)
 *
 * Sean, 5 December 2026: uploads to SNAPSMACK are for display, 4000 px on the
 * long side, 16 MP at most; "scale down. it should be checked in the browser
 * before upload and not on the server." "ask if okay to downrez or cancel."
 *
 * It runs ONLY where a page opts in (PM 13211): a display-photo picker or drop
 * zone carrying data-snap-scaledown (solo, carousel, gram, gallery, photo
 * swap, Media Library photo uploads). Branding, logos, favicons and SVGs are
 * never marked and are never touched. There it runs FIRST, before the page's
 * own handlers. A photo larger than the limits is offered a
 * scale-down to 4000 px on the long side, or removal; scaled photos are made
 * here, on the uploader's computer, and the page then receives the smaller
 * files exactly as if they had been picked. The server never sees the large
 * file. The server keeps its own pre-decode refusal at 16 MP as a backstop for
 * anything that skips this page (API clients, scripts).
 *
 * METADATA: a canvas export drops EXIF, and Sean's rule is to keep all EXIF.
 * For a JPEG the original EXIF (APP1) segment is copied into the scaled file,
 * with Orientation set to 1
 * because the browser has already turned the pixels upright.
 *
 * COLOUR PROFILE: the scaled file carries exactly ONE ICC profile (PM 13211).
 * The canvas exports sRGB pixels with its own sRGB profile. If the original's
 * profile is itself sRGB, the original's is kept and the canvas's dropped; if
 * the original is anything else (Adobe RGB, Display P3, ...), it no longer
 * describes the converted pixels, so the canvas's profile is kept instead. PNG, WebP and
 * other formats are scaled in their own format without metadata, and the
 * offer says so.
 *
 * The scaling arithmetic is the one already used by ss-engine-ai-enrichment.js
 * (downscaleToDataUrl): scale = min(1, maxEdge / longest side). The export
 * step follows ss-engine-photo-editor.js (canvas.toBlob, posted as a file).
 *
 * Limits come from core/image-limits.php through
 * <meta name="snapsmack-image-limits">, so browser and server agree.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
(function () {
    'use strict';
    if (window.__snapsmackUploadScaledown) return;
    window.__snapsmackUploadScaledown = true;

    var limits = { maxEdge: 4000, maxPixels: 16000000 };
    try {
        var meta = document.querySelector('meta[name="snapsmack-image-limits"]');
        if (meta) {
            var parsed = JSON.parse(meta.getAttribute('content') || '{}');
            if (parsed.maxEdge > 0) limits.maxEdge = parsed.maxEdge;
            if (parsed.maxPixels > 0) limits.maxPixels = parsed.maxPixels;
        }
    } catch (e) { /* defaults stand */ }

    var replayed = new WeakSet();

    // DISPLAY PHOTOS ONLY (Codex 13209, PM 13211). JPEG, PNG and WebP
    // photographs, and only inside an element marked data-snap-scaledown.
    // Never SVG (a vector logo has no pixels to scale, and turning it into JPEG
    // bytes under a .svg name broke it), never GIF (scaling flattens an
    // animation). The branding names stay refused even if someone marks them.
    var PHOTO_TYPES = { 'image/jpeg': true, 'image/png': true, 'image/webp': true };
    var NOT_PHOTO_INPUTS = { 'favicon_upload': true, 'site_logo_file': true };
    function isImage(file) { return !!file && PHOTO_TYPES[(file.type || '').toLowerCase()] === true; }
    function optedIn(el) {
        if (!el || !el.closest) return false;
        if (el.name && NOT_PHOTO_INPUTS[el.name]) return false;
        if (el.closest('[data-snap-no-scaledown]')) return false;
        return !!el.closest('[data-snap-scaledown]');
    }

    function decode(file) {
        if (window.createImageBitmap) {
            // imageOrientation 'from-image' (the default) gives upright pixels and
            // upright dimensions, which is what the long side means to a person.
            return createImageBitmap(file).catch(function () { return decodeWithImage(file); });
        }
        return decodeWithImage(file);
    }
    function decodeWithImage(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () { resolve(img); };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('undecodable')); };
            img.src = url;
        });
    }
    function size(source) {
        return { w: source.width || source.naturalWidth || 0, h: source.height || source.naturalHeight || 0 };
    }
    function tooBig(d) {
        return Math.max(d.w, d.h) > limits.maxEdge || d.w * d.h > limits.maxPixels;
    }

    // --- JPEG metadata carry-over ------------------------------------------------
    // Walks the header segments of a JPEG up to the start of scan.
    function headerSegments(bytes) {
        var out = [];
        if (bytes.length < 4 || bytes[0] !== 0xFF || bytes[1] !== 0xD8) return out;
        var i = 2;
        while (i + 4 <= bytes.length && bytes[i] === 0xFF) {
            var marker = bytes[i + 1];
            if (marker === 0xDA || marker === 0xD9) break;           // start of scan / end
            var len = (bytes[i + 2] << 8) | bytes[i + 3];
            if (len < 2 || i + 2 + len > bytes.length) break;
            out.push({ marker: marker, start: i, end: i + 2 + len, seg: bytes.slice(i, i + 2 + len) });
            i += 2 + len;
        }
        return out;
    }
    function isIcc(s) { return s.marker === 0xE2 && ascii(s.seg, 4, 12) === 'ICC_PROFILE\0'; }
    // An ICC profile names its colour space in its description tag, as ASCII
    // ('desc') or UTF-16 ('mluc'). sRGB profiles say "sRGB" in either form.
    function iccIsSrgb(chunks) {
        var text = '';
        chunks.forEach(function (c) { text += ascii(c.seg, 18, c.seg.length - 18); });
        return text.indexOf('sRGB') !== -1 || text.indexOf('s\0R\0G\0B') !== -1;
    }
    // What the scaled file carries from the original: EXIF (upright), and the
    // original ICC profile only when it is sRGB. keepIcc tells the caller to
    // drop the canvas's own profile so exactly one remains.
    function jpegMetaSegments(bytes) {
        var head = headerSegments(bytes);
        var out = [];
        head.forEach(function (s) {
            if (s.marker === 0xE1 && ascii(s.seg, 4, 6) === 'Exif\0\0') out.push(uprightExif(s.seg));
        });
        var icc = head.filter(isIcc);
        var keepIcc = icc.length > 0 && iccIsSrgb(icc);
        if (keepIcc) icc.forEach(function (s) { out.push(s.seg); });
        out.keepIcc = keepIcc;
        return out;
    }
    function withoutIcc(bytes) {
        var drop = headerSegments(bytes).filter(isIcc);
        if (!drop.length) return bytes;
        var parts = [], at = 0, total = 0;
        drop.forEach(function (s) { parts.push(bytes.subarray(at, s.start)); at = s.end; });
        parts.push(bytes.subarray(at));
        parts.forEach(function (p) { total += p.length; });
        var out = new Uint8Array(total), o = 0;
        parts.forEach(function (p) { out.set(p, o); o += p.length; });
        return out;
    }
    function ascii(b, at, n) {
        var s = '';
        for (var k = 0; k < n && at + k < b.length; k++) s += String.fromCharCode(b[at + k]);
        return s;
    }
    // Orientation (0x0112) in IFD0 is set to 1: the pixels are already upright.
    function uprightExif(seg) {
        var t = 10;                                  // FF E1 LL LL 'Exif\0\0' -> TIFF header
        if (seg.length < t + 8) return seg;
        var le = seg[t] === 0x49 && seg[t + 1] === 0x49;
        var u16 = function (o) { return le ? seg[o] | (seg[o + 1] << 8) : (seg[o] << 8) | seg[o + 1]; };
        var u32 = function (o) { return le ? (seg[o] | (seg[o + 1] << 8) | (seg[o + 2] << 16)) + seg[o + 3] * 16777216
                                           : seg[o] * 16777216 + ((seg[o + 1] << 16) | (seg[o + 2] << 8) | seg[o + 3]); };
        var ifd = t + u32(t + 4);
        if (ifd + 2 > seg.length) return seg;
        var n = u16(ifd);
        for (var e = 0; e < n; e++) {
            var p = ifd + 2 + e * 12;
            if (p + 12 > seg.length) break;
            if (u16(p) === 0x0112) {
                if (le) { seg[p + 8] = 1; seg[p + 9] = 0; } else { seg[p + 8] = 0; seg[p + 9] = 1; }
                break;
            }
        }
        return seg;
    }
    function withMeta(original, scaled, segments) {
        if (scaled.length < 2) return scaled;
        if (segments.keepIcc) scaled = withoutIcc(scaled);
        if (!segments.length) return scaled;
        var total = 2;
        segments.forEach(function (s) { total += s.length; });
        var out = new Uint8Array(total + scaled.length - 2);
        out[0] = 0xFF; out[1] = 0xD8;
        var at = 2;
        segments.forEach(function (s) { out.set(s, at); at += s.length; });
        out.set(scaled.subarray(2), at);
        return out;
    }

    // --- scaling ------------------------------------------------------------------
    function outputType(file) {
        var t = (file.type || '').toLowerCase();
        if (t === 'image/png' || t === 'image/webp') return t;
        return 'image/jpeg';
    }
    function scale(file, source) {
        var d = size(source);
        var s = Math.min(1, limits.maxEdge / Math.max(d.w, d.h), Math.sqrt(limits.maxPixels / (d.w * d.h)));
        var canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(d.w * s));
        canvas.height = Math.max(1, Math.round(d.h * s));
        canvas.getContext('2d').drawImage(source, 0, 0, canvas.width, canvas.height);
        var type = outputType(file);
        return new Promise(function (resolve, reject) {
            canvas.toBlob(function (blob) {
                if (!blob) { reject(new Error('export failed')); return; }
                Promise.all([blob.arrayBuffer(), type === 'image/jpeg' && /jpe?g$/i.test(file.type) ? file.arrayBuffer() : Promise.resolve(null)])
                    .then(function (bufs) {
                        var bytes = new Uint8Array(bufs[0]);
                        if (bufs[1]) bytes = withMeta(new Uint8Array(bufs[1]), bytes, jpegMetaSegments(new Uint8Array(bufs[1])));
                        resolve(new File([bytes], file.name, { type: type, lastModified: file.lastModified }));
                    }, reject);
            }, type, 0.92);
        });
    }

    function offerText(file, d) {
        var mp = (d.w * d.h / 1e6).toFixed(1);
        var keeps = /jpe?g$/i.test(file.type)
            ? 'Its camera details (EXIF) are kept; colours are saved in sRGB, with one colour profile.'
            : 'This format\'s camera details are not carried over.';
        // Plain ASCII on purpose: this file may be served without a charset.
        return '"' + file.name + '" is ' + d.w + ' x ' + d.h + ' (' + mp + ' MP).\n\n'
            + 'SNAPSMACK keeps display photos at ' + limits.maxEdge + ' px on the long side. '
            + 'Full-size originals for download belong on Drive or B2.\n\n'
            + 'OK: scale it down to ' + limits.maxEdge + ' px on the long side and upload it. ' + keeps + '\n'
            + 'Cancel: leave this photo out.';
    }

    // Returns the files to hand on, or null when nothing needed changing.
    function review(files) {
        var list = Array.prototype.slice.call(files || []);
        if (!list.some(isImage)) return Promise.resolve(null);
        var changed = false;
        return list.reduce(function (chain, file) {
            return chain.then(function (kept) {
                if (!isImage(file)) { kept.push(file); return kept; }
                return decode(file).then(function (src) {
                    var d = size(src);
                    if (!tooBig(d)) { kept.push(file); return kept; }
                    changed = true;
                    if (!window.confirm(offerText(file, d))) return kept;     // cancelled: left out
                    return scale(file, src).then(function (small) { kept.push(small); return kept; });
                }, function () { kept.push(file); return kept; });       // undecodable here: the server decides
            });
        }, Promise.resolve([])).then(function (kept) { return changed ? kept : null; });
    }

    function asFileList(files) {
        var dt = new DataTransfer();
        files.forEach(function (f) { dt.items.add(f); });
        return dt;
    }

    // File pickers: hold the change, review, then hand the page its files.
    document.addEventListener('change', function (event) {
        var input = event.target;
        if (replayed.has(event) || !input || input.type !== 'file' || !input.files || !input.files.length) return;
        if (!optedIn(input)) return;
        if (!Array.prototype.some.call(input.files, isImage)) return;
        event.stopImmediatePropagation();
        review(input.files).then(function (kept) {
            if (kept) input.files = asFileList(kept).files;
            var again = new Event('change', { bubbles: true });
            replayed.add(again);
            input.dispatchEvent(again);
        });
    }, true);

    // Drop zones: same, re-dispatching an identical drop carrying the files.
    document.addEventListener('drop', function (event) {
        var dt = event.dataTransfer;
        if (replayed.has(event) || !dt || !dt.files || !dt.files.length) return;
        if (!optedIn(event.target)) return;
        if (!Array.prototype.some.call(dt.files, isImage)) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        var target = event.target;
        var original = Array.prototype.slice.call(dt.files);
        review(original).then(function (kept) {
            var again = new DragEvent('drop', { bubbles: true, cancelable: true,
                dataTransfer: asFileList(kept || original), clientX: event.clientX, clientY: event.clientY });
            replayed.add(again);
            target.dispatchEvent(again);
        });
    }, true);

    window.snapsmackUploadScaledown = { limits: limits, review: review, jpegMetaSegments: jpegMetaSegments };
}());
// ===== SNAPSMACK EOF =====
