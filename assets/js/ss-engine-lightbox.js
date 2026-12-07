/**
 * SNAPSMACK - Lightbox Engine (navigable gallery)
 *
 * Full-screen image viewer with fade-in overlay and PREV/NEXT navigation across
 * every lightboxable image in scope. Handles:
 *   - Single/post images (.post-image / .pg-post-image)
 *   - Inline images rendered by the [img:ID|size|align] shortcode parser
 *     (identified by the data-lightbox-src attribute — full-size original)
 *
 * Navigation (per Sean: ALL lightboxes navigate, not just the archive):
 *   - On-screen left/right arrow buttons
 *   - Keyboard ArrowLeft / ArrowRight
 *   - Touch swipe left/right (tablet)
 *   - ESC or click background to close
 * Clamps at the ends (arrow hidden at first/last; no wrap). With a single image
 * in scope the arrows never show.
 *
 * 2026-07-18: re-scan support. The GRAM-family solo view is an AJAX modal
 * (ss-engine-grid-modal.js injects the post AFTER load, then fires
 * 'snapsmack:modal:opened'). The old build scanned once on DOMContentLoaded, so
 * modal images were never wired → clicking the solo image did nothing on every
 * GRAM skin. Wiring is now idempotent and re-runnable; on modal-open we reset the
 * gallery to the modal's own images (carousel = a navigable set, single = one).
 *
 * NOTE: the overlay + arrow buttons are built in JS with inline style.cssText.
 * That is PRE-EXISTING (predates the no-inline-styles rule) and is preserved
 * as-is here — NOT expanded. It wants its own de-inline pass (move the overlay
 * chrome into a stylesheet); flagged, out of scope for this lightbox fix.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

if (!window._ssLightboxLoaded) {
window._ssLightboxLoaded = true;

// --- module state (shared across the initial scan + modal re-scans) ---
var _lbItems = [];
var _lbItemIndexes = new Map();
var _lbWired = new WeakSet();
var _lbWiredLinks = new WeakSet();
var _lbOverlay = null, _lbBigImg = null, _lbPrev = null, _lbNext = null, _lbCaption = null;
var _lbCurrent = 0;
var _lbOpacity = (window.SMACK_CONFIG && window.SMACK_CONFIG.lightbox && window.SMACK_CONFIG.lightbox.opacity)
    ? window.SMACK_CONFIG.lightbox.opacity
    : '0.8';

function _lbMulti() { return _lbItems.length > 1; }

function _lbSoloPhoto() {
    return typeof ssSoloPhoto === 'function' && ssSoloPhoto();
}

function _lbFollowPhoto(which) {
    var url = ssNavUrl(which);
    if (!url) return;
    try {
        sessionStorage.setItem('snap-lightbox-destination', new URL(url, location.href).href);
    } catch (error) { /* The same navigation works without storage. */ }
    location.href = url;
}

function _lbNavBtn(glyph, side) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = glyph;
    b.setAttribute('aria-label', side === 'left' ? 'Previous' : 'Next');
    b.style.cssText =
        'position:fixed;top:50%;' + side + ':2vw;transform:translateY(-50%);' +
        'width:52px;height:52px;border:none;border-radius:50%;' +
        'background:rgba(0,0,0,.45);color:#fff;font-size:30px;line-height:1;' +
        'cursor:pointer;z-index:10000;display:flex;align-items:center;justify-content:center;';
    return b;
}

function _lbUpdateArrows() {
    if (!_lbPrev || !_lbNext) return;
    if (!_lbMulti()) { _lbPrev.style.display = 'none'; _lbNext.style.display = 'none'; return; }
    _lbPrev.style.display = _lbCurrent <= 0 ? 'none' : 'flex';
    _lbNext.style.display = _lbCurrent >= _lbItems.length - 1 ? 'none' : 'flex';
}

function _lbSetCaption() {
    if (!_lbCaption) return;
    var cap = _lbItems[_lbCurrent]?.element.getAttribute('data-caption') || '';
    _lbCaption.textContent = cap;
    _lbCaption.style.display = cap ? 'block' : 'none';
}

function _lbGo(i) {
    if (i < 0 || i >= _lbItems.length) return; // clamp, no wrap
    _lbCurrent = i;
    _lbBigImg.setAttribute('src', _lbItems[_lbCurrent].src);
    _lbUpdateArrows();
    _lbSetCaption();
}

function _lbBuildOverlay() {
    _lbOverlay = document.createElement('div');
    _lbOverlay.id = 'ss-lightbox-overlay';
    _lbOverlay.style.cssText =
        'position:fixed;top:0;left:0;width:100vw;height:100vh;' +
        'background:rgba(0,0,0,' + _lbOpacity + ');' +
        'display:flex;align-items:center;justify-content:center;' +
        'z-index:9999;opacity:0;transition:opacity .18s ease-out;cursor:zoom-out;';

    _lbBigImg = document.createElement('img');
    _lbBigImg.style.cssText = 'max-width:95vw;max-height:95vh;object-fit:contain;box-shadow:0 0 40px rgba(0,0,0,.8);cursor:zoom-out;';
    _lbOverlay.appendChild(_lbBigImg);

    // SS-1216: the asset's display caption. Hidden when empty -- the lightbox
    // never shows a page or post title, only the owner-written caption.
    _lbCaption = document.createElement('div');
    _lbCaption.id = 'ss-lightbox-caption';
    _lbCaption.style.cssText =
        'position:fixed;left:0;right:0;bottom:0;padding:14px 20px;' +
        'background:linear-gradient(to top,rgba(0,0,0,.75),rgba(0,0,0,0));' +
        'color:#fff;font-size:15px;line-height:1.4;text-align:center;' +
        'pointer-events:none;z-index:10000;display:none;';
    _lbOverlay.appendChild(_lbCaption);

    _lbPrev = _lbNavBtn('‹', 'left');
    _lbNext = _lbNavBtn('›', 'right');
    _lbOverlay.appendChild(_lbPrev);
    _lbOverlay.appendChild(_lbNext);
    _lbPrev.addEventListener('click', function (e) { e.stopPropagation(); _lbGo(_lbCurrent - 1); });
    _lbNext.addEventListener('click', function (e) { e.stopPropagation(); _lbGo(_lbCurrent + 1); });

    // Click anywhere — background OR the image itself — shrinks/closes. The
    // zoomed image shows a zoom-out cursor, so clicking it to dismiss is the
    // obvious gesture. Nav-arrow clicks stopPropagation above so they don't close.
    _lbOverlay.addEventListener('click', function (e) { if (e.target === _lbOverlay) _lbClose(); });
    _lbBigImg.addEventListener('click', function (e) { e.stopPropagation(); _lbClose(); });

    // Touch swipe (tablet).
    var tsx = 0, tsy = 0, tracking = false;
    _lbOverlay.addEventListener('touchstart', function (e) {
        tracking = e.touches.length === 1;
        if (!tracking) return;
        tsx = e.changedTouches[0].clientX; tsy = e.changedTouches[0].clientY;
    }, { passive: true });
    _lbOverlay.addEventListener('touchcancel', function () {
        tracking = false;
    }, { passive: true });
    _lbOverlay.addEventListener('touchend', function (e) {
        if (!tracking) return;
        tracking = false;
        var dx = e.changedTouches[0].clientX - tsx;
        var dy = e.changedTouches[0].clientY - tsy;
        if (Math.abs(dx) <= 50 || Math.abs(dx) <= Math.abs(dy)) return;
        if (_lbSoloPhoto()) _lbFollowPhoto(dx < 0 ? 'next' : 'prev');
        else if (_lbMulti()) _lbGo(dx < 0 ? _lbCurrent + 1 : _lbCurrent - 1);
    }, { passive: true });

    document.body.appendChild(_lbOverlay);
}

// SS-1143: whoever opened the viewer gets focus back when it closes, so a
// keyboard reader returns to the photograph instead of the top of the page.
var _lbOpener = null;
var _lbClosing = false;

function _lbOpen(index) {
    if (_lbClosing || !_lbItems[index]) return;
    if (!_lbOverlay) _lbBuildOverlay();
    if (!_lbIsOpen()) _lbOpener = document.activeElement;
    _lbCurrent = index;
    _lbBigImg.setAttribute('src', _lbItems[_lbCurrent].src);
    _lbUpdateArrows();
    _lbSetCaption();
    _lbOverlay.style.display = 'flex';
    requestAnimationFrame(function () {
        requestAnimationFrame(function () {
            if (!_lbClosing && _lbOverlay.style.display !== 'none') _lbOverlay.style.opacity = '1';
        });
    });
    window.smackdown = window.smackdown || {};
    window.smackdown.closeLightbox = _lbClose;
}

function _lbClose() {
    if (!_lbOverlay || _lbClosing) return;
    _lbClosing = true;
    _lbOverlay.style.opacity = '0';
    setTimeout(function () {
        _lbOverlay.style.display = 'none';
        _lbBigImg.setAttribute('src', '');
        _lbClosing = false;
    }, 180);
    if (window.smackdown) window.smackdown.closeLightbox = null;
    var opener = _lbOpener;
    _lbOpener = null;
    if (opener && opener !== document.body && document.contains(opener) && opener.focus) {
        opener.focus({ preventScroll: true });
    }
}

function _lbIsOpen() {
    return _lbOverlay && _lbOverlay.style.display !== 'none' && _lbOverlay.style.opacity !== '0';
}

// List membership is rebuilt after a content swap. Each live element is wired once.
function _lbWire(el, src) {
    if (!src || _lbItemIndexes.has(el)) return;
    _lbItemIndexes.set(el, _lbItems.length);
    _lbItems.push({ src: src, element: el });
    if (_lbWired.has(el)) return;
    _lbWired.add(el);
    el.dataset._ssLbWired = '1';
    el.style.cursor = 'zoom-in';
    el.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('a, button') && e.target !== el) return;
        // A PHOTOGRAPH WRAPPED IN A LINK OPENED THE LIGHTBOX AND NAVIGATED AWAY.
        // touchend called preventDefault; click never did. So on a mouse the
        // overlay opened and the browser immediately left for the solo page,
        // which reads as "clicking does not open a lightbox". Every skin that
        // wraps its photographs in an anchor had this, not just GLIDE.
        //
        // Only the PLAIN left click is suppressed. ctrl/cmd/shift/alt and
        // middle-click still reach the anchor, so open-in-new-tab keeps
        // working and the link stays a real link with no JS at all.
        var plain = e.button === 0 && !e.ctrlKey && !e.metaKey
            && !e.shiftKey && !e.altKey;
        if (!plain) return;
        if (el.closest && el.closest('a')) e.preventDefault();
        _lbOpen(_lbItemIndexes.get(el));
    });
    el.addEventListener('touchend', function (e) {
        if (e.target.closest && e.target.closest('a, button') && e.target !== el) return;
        e.preventDefault();
        _lbOpen(_lbItemIndexes.get(el));
    }, { passive: false });
    // SS-1143: THE KEYBOARD COULD NOT REACH A PHOTOGRAPH. A bare image is not
    // focusable, so on TILEZ's long-form post 51 bound photographs had no Tab
    // stop and Enter or Space opened nothing (Codex 12979). A photograph inside
    // a link is already reachable, so only an image with no focusable
    // ancestor becomes a button here.
    //
    // Muse 13403: the key that OPENS the viewer must stop here. Without
    // stopPropagation the same Space bubbled to the document handlers below
    // (and the comms engine's), which treat Space as "previous photograph" on
    // a solo page, so the viewer opened and the page navigated away at once.
    //
    // And Enter on a focused LINK fires click on the <a>, not on the image
    // inside it, so the click handler above never saw it and Enter navigated.
    // A keyboard click (detail 0) on the link that wraps this photograph opens
    // the viewer, exactly as a plain mouse click on the photograph does.
    var wrap = el.closest && el.closest('a[href]');
    if (wrap && !_lbWiredLinks.has(wrap)) {
        _lbWiredLinks.add(wrap);
        wrap.dataset._ssLbKeyWired = '1';
        wrap.addEventListener('keydown', function (e) {
            if (e.target !== wrap || e.key !== ' ') return;
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            if (window.smackdown && window.smackdown.closeLightbox === _lbClose) return;
            e.preventDefault();
            e.stopPropagation();
            if (!e.repeat) _lbOpen(_lbItemIndexes.get(el));
        });
        wrap.addEventListener('click', function (e) {
            if (e.target !== wrap || e.detail !== 0) return;
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
            e.preventDefault();
            _lbOpen(_lbItemIndexes.get(el));
        });
    }
    if (!(el.closest && el.closest('a[href], button, [tabindex]'))) {
        el.setAttribute('tabindex', '0');
        el.setAttribute('role', 'button');
        if (!el.getAttribute('aria-label')) {
            var name = el.getAttribute('alt') || el.getAttribute('data-caption') || '';
            el.setAttribute('aria-label', name ? 'Open photograph: ' + name : 'Open photograph');
        }
        el.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            // Already open (set synchronously by _lbOpen): the photograph
            // keeps focus behind the viewer, and the key belongs to the
            // viewer's own navigation below, as it always did.
            if (window.smackdown && window.smackdown.closeLightbox === _lbClose) return;
            e.preventDefault();
            e.stopPropagation();
            _lbOpen(_lbItemIndexes.get(el));
        });
    }
}

function _lbScan(root) {
    root = root || document;
    root.querySelectorAll('.post-image, .pg-post-image').forEach(function (photo) {
        _lbWire(photo, photo.getAttribute('src'));
    });
    root.querySelectorAll('img[data-lightbox-src]').forEach(function (img) {
        _lbWire(img, img.getAttribute('data-lightbox-src'));
    });
}

function _ssLightboxInit() {
    _lbScan(document);
    try {
        if (_lbItems.length && sessionStorage.getItem('snap-lightbox-destination') === location.href) {
            sessionStorage.removeItem('snap-lightbox-destination');
            _lbOpen(0);
        }
    } catch (error) { /* No pending viewer on this tab. */ }
}

// GRAM-family modal injects its post after load; scope the gallery to that modal
// (reset first so a carousel navigates its own frames and stale frames from a
// previously-opened modal are dropped).
document.addEventListener('snapsmack:modal:opened', function (e) {
    var root = (e && e.target && e.target.querySelectorAll) ? e.target : document;
    _lbItems = [];
    _lbItemIndexes.clear();
    _lbCurrent = 0;
    _lbScan(root);
});

document.addEventListener('snapsmack:crossover:updated', function () {
    if (_lbIsOpen()) _lbClose();
    _lbItems = [];
    _lbItemIndexes.clear();
    _lbCurrent = 0;
    _lbScan(document);
});

// --- KEYBOARD (bound once) ---
document.addEventListener('keydown', function (e) {
    // Accept Escape from the first frame of opening, before opacity changes.
    if (!_lbIsOpen() && window.smackdown?.closeLightbox !== _lbClose) return;
    if (e.key === 'Escape') { _lbClose(); }
    else if (_lbSoloPhoto() && ['ArrowLeft', 'ArrowRight', ' '].includes(e.key)) {
        e.preventDefault();
        _lbFollowPhoto(e.key === 'ArrowLeft' ? 'next' : 'prev');
    }
    else if (_lbMulti() && e.key === 'ArrowLeft')  { _lbGo(_lbCurrent - 1); }
    else if (_lbMulti() && e.key === 'ArrowRight') { _lbGo(_lbCurrent + 1); }
});

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', _ssLightboxInit);
} else {
    _ssLightboxInit();
}

} // end double-load guard
// ===== SNAPSMACK EOF =====
