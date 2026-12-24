/**
 * SNAPSMACK - Hotkey Engine
 *
 * Keyboard navigation and shortcuts. F1 opens help menu, ESC closes overlays,
 * arrow keys navigate gallery (or control slider when present), number keys
 * toggle info panes.
 *
 * Double-load guard: this script is loaded both by skin-footer.php (via the
 * manifest require_scripts list) and globally by core/footer-scripts.php.
 * The guard ensures only one set of event listeners is registered.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


if (!window._ssCommsLoaded) {
window._ssCommsLoaded = true;

// --- HELP SYSTEM ---

document.addEventListener('DOMContentLoaded', () => {
    // Session help persistence: if the user has already seen the help tutorial
    // this session, set a flag so the help toast is suppressed.
    try {
        if (sessionStorage.getItem('snapsmack_help_seen')) {
            window.HIDE_SNAP_HELP = true;
        }
    } catch(e) { /* storage blocked or consent not granted */ }

    // Build SNAP_DATA from data attributes (replaces inline <script> block).
    // Falls back to legacy window.SNAP_DATA for pre-update compatibility.
    if (!window.SNAP_DATA) {
        var navEl = document.getElementById('snap-nav-data');
        if (navEl) {
            window.SNAP_DATA = {
                prevUrl:  navEl.getAttribute('data-prev')  || '',
                nextUrl:  navEl.getAttribute('data-next')  || '',
                firstUrl: navEl.getAttribute('data-first') || '',
                lastUrl:  navEl.getAttribute('data-last')  || ''
            };
        }
    }

    // GRAMOFSMACK (carousel) keeps standard cursor controls only — no F1 help —
    // so the "PRESS F1 FOR HELP" toast must not appear there.
    if (window.SNAP_DATA && window.SNAP_SITE_MODE !== 'carousel') {
        // If the consent banner is still showing, wait until it's dismissed
        // before showing the F1 help toast — don't stack modals on first visit.
        if (window.snapConsent && window.snapConsent.pending()) {
            document.addEventListener('snap:consent-resolved', function () {
                createHelpToast();
            }, { once: true });
        } else {
            createHelpToast();
        }
    }
});

// --- WHAT IS BOUND RIGHT NOW ---
//
// These were expressions inlined in the handler below, and the help modal
// re-derived the same facts with DIFFERENT expressions of its own. They
// drifted. This handler gained a rel="prev"/rel="next" fallback for the
// arrows at 0.7.875D and an #show-details fallback for [1]; the help modal
// kept asking only for window.smackdown and #snap-nav-data, which 18 of the
// 31 skins never set. So the keys worked and the help list stopped naming
// them -- which is exactly how it was reported: "there used to be more help
// options".
//
// Now there is one set of functions. The handler acts on them and
// ssShortcuts() reports them, so a key cannot work without being listed and
// cannot be listed without working. Add a shortcut here and the help modal
// gains a row for free; add one straight into the handler and it will not.

function ssGram()   { return window.SNAP_SITE_MODE === 'carousel'; }
function ssSlider() { return !!document.querySelector('.ss-slider'); }
function ssWall()   { return !!document.getElementById('wall-canvas'); }
function ssSoloPhoto() {
    return !ssGram() && !!(document.getElementById('snap-nav-data')
        || document.querySelector('#infobox .nav-links a[rel="prev"], #infobox .nav-links a[rel="next"]'));
}

function ssRelLink(rel) {
    var el = document.querySelector('a[rel="' + rel + '"][href]');
    return el ? el.getAttribute('href') : '';
}

// Three sources, in the order the handler has trusted them since 875D. The
// page's own prev/next links are last but most durable: a link that is on
// the page cannot drift out of step with the page.
function ssNavUrl(which) {
    var navEl = document.getElementById('snap-nav-data');
    var attr  = which === 'prev' ? 'data-prev' : 'data-next';
    var key   = which === 'prev' ? 'prevUrl'   : 'nextUrl';
    return (window.SNAP_DATA && window.SNAP_DATA[key])
        || (navEl && navEl.getAttribute(attr))
        || ssRelLink(which);
}

// [1] acts through a footer engine when one is loaded, otherwise it clicks
// the skin's own details button. Either one counts as bound.
function ssInfoBound() {
    return !!((window.smackdown && window.smackdown.toggleFooter)
        || document.getElementById('show-details'));
}

// [2] needs the comments button either way: the handler returns early
// without it even when a footer engine is present.
function ssCommentsBound() {
    return !!document.getElementById('show-comments');
}

function ssDownloadBound() {
    return !!document.querySelector('.snap-download-btn');
}

// The live shortcut list, as [key, description] rows in reading order.
// ss-engine-public-help.js renders this verbatim.
function ssShortcuts() {
    // A wall canvas swallows every key: the handler returns below before it
    // reads e.key at all, so nothing is bound on that page.
    if (ssWall()) return [];

    if (document.querySelector('[data-glide-wall]') && document.querySelector('.wall-viewer')) {
        return [
            [ssSoloPhoto() ? 'RIGHT / SPACE' : 'LEFT / SPACE', 'Previous photograph in the lightbox'],
            [ssSoloPhoto() ? 'LEFT' : 'RIGHT', 'Next photograph in the lightbox'],
            ['1', 'Toggle post info in the lightbox'],
            ['2', 'Toggle comments in the lightbox'],
            ['F1', 'Show this help'],
            ['ESC', 'Close the current panel or lightbox']
        ];
    }

    var rows = [];
    var gram = ssGram();

    if (ssSlider()) {
        rows.push(['LEFT',  'Previous slide']);
        rows.push(['RIGHT', 'Next slide']);
    } else {
        var prev = ssNavUrl('prev');
        var solo = ssSoloPhoto();
        if (prev)             rows.push([solo ? 'RIGHT' : 'LEFT', 'Previous photo']);
        if (ssNavUrl('next')) rows.push([solo ? 'LEFT' : 'RIGHT', 'Next photo']);
        if (prev)             rows.push(['SPACE', 'Previous photo']);
        // The swipe below goes to the same two places as the arrows, so it is
        // listed here for the same reason the arrows are: this file's rule is
        // that nothing can work without being listed, and nothing can be
        // listed without working.
        if (prev || ssNavUrl('next')) rows.push(['SWIPE', 'Previous / next photo']);
    }

    // Skipped on gram by the handler, so skipped here.
    if (!gram) {
        if (ssInfoBound())     rows.push(['1', 'Toggle info']);
        if (ssCommentsBound()) rows.push(['2', 'Toggle comments']);
        if (ssDownloadBound()) rows.push(['D', 'Download']);
        rows.push(['F1', 'Show this help']);
    }

    // ESC has no gram check in the handler, so it has none here.
    rows.push(['ESC', 'Close overlays']);
    return rows;
}

window.snapKeyboard = { shortcuts: ssShortcuts };


// --- SWIPE ON A SOLO PHOTOGRAPH (tablet) ---
//
// A tablet has no arrow keys, so on a touch screen the solo page had no way
// to reach the next photograph except the small PREV/NEXT text links. The
// lightbox has had swipe since it was written, but it only engages with two
// or more images in one gallery, and a solo page wires exactly one -- so on
// RATIONAL GEO, and every skin like it, swiping did nothing at all. Reported
// by Sean on his tablet, diagnosed by Muse (SS-1518 thread).
//
// IT GOES WHERE THE ARROWS GO, by construction: the same ssNavUrl() the
// arrow keys read, under the same slider guard, with the same 50px threshold
// and the same "horizontal must beat vertical" test the lightbox already
// uses. Swipe and arrows therefore cannot disagree about a destination, and
// the help modal lists both from one place.
//
// This lives in the hotkey engine rather than a skin or a new engine because
// the destinations already live here. A second copy reading the same links
// is how two answers to one question get into a codebase.
(function () {
    var sx = 0, sy = 0, tracking = false;

    // A swipe that starts inside something the reader can scroll sideways --
    // RATIONAL GEO's EXIF table is overflow-x: auto -- belongs to that
    // element. Navigating the page out from under a half-read table would be
    // worse than not having swipe at all.
    function inHorizontalScroller(node) {
        for (var el = node; el && el !== document.body; el = el.parentElement) {
            if (el.nodeType !== 1) continue;
            var ox = window.getComputedStyle(el).overflowX;
            if ((ox === 'auto' || ox === 'scroll') && el.scrollWidth > el.clientWidth + 1) {
                return true;
            }
        }
        return false;
    }

    document.addEventListener('touchstart', function (e) {
        tracking = false;
        if (!e.touches || e.touches.length !== 1) return;   // a pinch is not a swipe
        if (ssSlider() || ssWall()) return;                 // both handle their own touch
        var lb = document.getElementById('ss-lightbox-overlay');
        if (lb && lb.style.display !== 'none') return;      // the lightbox owns the gesture
        if (inHorizontalScroller(e.target)) return;
        sx = e.touches[0].clientX;
        sy = e.touches[0].clientY;
        tracking = true;
    }, { passive: true });

    // A second finger landing mid-gesture makes it a pinch-zoom, which on a
    // photograph is the thing a reader is most likely to be doing.
    document.addEventListener('touchmove', function (e) {
        if (e.touches && e.touches.length > 1) tracking = false;
    }, { passive: true });

    document.addEventListener('touchend', function (e) {
        if (!tracking) return;
        tracking = false;
        if (!e.changedTouches || !e.changedTouches.length) return;
        var dx = e.changedTouches[0].clientX - sx;
        var dy = e.changedTouches[0].clientY - sy;
        // Vertical always wins: a reader scrolling down a long caption must
        // never be navigated away by the horizontal drift in their thumb.
        if (Math.abs(dx) <= 50 || Math.abs(dx) <= Math.abs(dy)) return;
        var url = dx < 0 ? ssNavUrl('next') : ssNavUrl('prev');
        if (url) window.location.href = url;
    }, { passive: true });
})();

// --- KEYBOARD SHORTCUTS ---

// SS-2041. SPACE PRESSES A FOCUSED BUTTON. A button reached with Tab could not
// be pressed with the spacebar on any skin: the handler below cancelled every
// space outside a text box (so the page would not scroll) and could send the
// reader to the previous photo instead. When focus is on a button-like control
// the space now belongs to the browser, which presses it; everywhere else
// space behaves exactly as before. A link is not in the list: the spacebar
// never presses a link, even in a plain page.
function ssSpacePressesFocused(el) {
    if (!el || !el.closest) return false;
    return !!el.closest('button, select, summary, [role="button"], [role="checkbox"], [role="switch"],'
        + ' [role="menuitem"], [role="tab"], [role="option"], input[type="checkbox"], input[type="radio"],'
        + ' input[type="button"], input[type="submit"], input[type="reset"]');
}
window.ssSpacePressesFocused = ssSpacePressesFocused;

document.addEventListener('keydown', function(e) {
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') return;
    if (e.key === ' ' && (ssSpacePressesFocused(e.target) || ssSpacePressesFocused(document.activeElement))) return;
    if (document.getElementById('wall-canvas')) return;
    if (ssSoloPhoto() && document.getElementById('ss-lightbox-overlay')?.style.display === 'flex'
        && ['ArrowLeft', 'ArrowRight', ' '].includes(e.key)) return;

    // GRAMOFSMACK (carousel) deliberately runs standard cursor controls ONLY —
    // arrow-key navigation + ESC. F1 help and the [1]/[2]/[D] shortcuts are
    // solo-photoblog features, skipped here (Sean: "nothing but standard cursor
    // controls" — the IG paradigm needs no help layer).
    var gram = ssGram();

    // Help menu — delegate to public-help engine if loaded, else own modal.
    if (e.key === 'F1') {
        if (gram) return;                 // F1 dropped on gram
        e.preventDefault();
        if (window.snapPublicHelp) {
            window.snapPublicHelp.toggle();
        } else {
            toggleHelpModal();
        }
        return;
    }

    // Close all overlays
    if (e.key === 'Escape') {
        closeAllOverlays();
        return;
    }

    // Slider detection: if a slider is active on the page, arrow keys and
    // spacebar should control the slider, not navigate between posts.
    var sliderActive = ssSlider();

    // Spacebar must never scroll the page — preventDefault fires regardless
    // of whether SNAP_DATA is populated or a slider is active.
    if (e.key === ' ') e.preventDefault();

    // Gallery navigation with arrow keys (single post view only).
    //
    // This used to read window.SNAP_DATA. Nothing has set that global since
    // the pre-CMS reference code, so the arrow keys and the spacebar have
    // been dead on every skin -- the engine was asking a question no page
    // answered. It now reads the page's OWN previous/next links, which the
    // photo navigation renders and marks rel="prev" / rel="next". A link
    // that is on the page cannot drift out of step with the page the way a
    // parallel global did. SNAP_DATA is still honoured if anything sets it.
    if (!sliderActive) {
        // Some skins load this engine after DOMContentLoaded. In that case the
        // initializer above never ran, but the CMS navigation element is still
        // authoritative and already present. ssNavUrl reads it at key time as
        // a durable fallback so solo-page arrows work regardless of script
        // load order -- and the help modal reads the same function, so the
        // list cannot disagree with the keys again.
        var prevUrl = ssNavUrl('prev');
        var nextUrl = ssNavUrl('next');

        if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
            var previous = ssSoloPhoto() ? e.key === 'ArrowRight' : e.key === 'ArrowLeft';
            var destination = previous ? prevUrl : nextUrl;
            if (destination) window.location.href = destination;
        }

        // Spacebar navigates backward through the archive (newest to oldest)
        if (e.key === ' ' && prevUrl) {
            window.location.href = prevUrl;
        }
    }

    // Quick toggle shortcuts for info panes (solo only — skipped on gram)
    if (e.key === '1' && !gram) {
        const manualInfoScroll = document.getElementById('footer')?.hasAttribute('data-ss-info-manual-scroll');
        if (window.smackdown && window.smackdown.toggleFooter) {
            window.smackdown.toggleFooter('info', null);
            if (!manualInfoScroll) scrollToFooter();
        } else {
            const infoBtn = document.getElementById('show-details');
            if (infoBtn) {
                infoBtn.click();
                if (!manualInfoScroll) scrollToFooter();
            }
        }
    }

    if (e.key === '2' && !gram) {
        const commBtn = document.getElementById('show-comments');
        if (!commBtn) return;
        if (window.smackdown && window.smackdown.toggleFooter) {
            window.smackdown.toggleFooter('comments', null);
            scrollToFooter();
        } else {
            commBtn.click();
            scrollToFooter();
        }
    }

    // Download shortcut (solo only — skipped on gram)
    if ((e.key === 'd' || e.key === 'D') && !gram) {
        const dlBtn = document.querySelector('.snap-download-btn');
        if (dlBtn) dlBtn.click();
    }
});

// --- UTILITY FUNCTIONS ---

// getThemeColors()
// Resolves the modal's bg/text colours in the right priority order:
//   1. CSS custom properties (--bg-primary / --text-primary on :root)
//   2. Computed body backgroundColor / color
//   3. Hard fallbacks (#1a1a1a / #e0e0e0)
//
// This handles skins that set background via background-image only (e.g.
// Impact Printer's tractor-feed texture), where computed backgroundColor
// is rgba(0,0,0,0) — transparent — making the modal invisible.
function getThemeColors() {
    var rootStyle  = getComputedStyle(document.documentElement);
    var bodyStyle  = getComputedStyle(document.body);

    var bgColor   = rootStyle.getPropertyValue('--bg-primary').trim();
    var textColor = rootStyle.getPropertyValue('--text-primary').trim();

    if (!bgColor)   bgColor   = bodyStyle.backgroundColor;
    if (!textColor) textColor = bodyStyle.color;

    // If background is still transparent (no bg-color, background-image only)
    // fall back to a safe near-black so the panel is always visible.
    if (!bgColor || bgColor === 'rgba(0, 0, 0, 0)' || bgColor === 'transparent') {
        bgColor = '#1a1a1a';
    }
    if (!textColor) textColor = '#e0e0e0';

    return { bgColor: bgColor, textColor: textColor };
}

function scrollToFooter() {
    const target = document.getElementById('footer')
        || document.getElementById('htbs-info-overlay')
        || document.querySelector('.pwa-drawer-top')
        || document.querySelector('footer');
    if (target) {
        target.scrollIntoView({ behavior: 'smooth' });
    }
}

// --- HELP UI ---

function createHelpToast() {
    const isMobile = window.innerWidth <= 768 || window.matchMedia("(pointer: coarse)").matches;
    if (isMobile) return;
    // Remembered two ways. localStorage (forever) only with storage consent; the
    // tab's own sessionStorage always — it is first-party, dies with the tab and
    // tracks nothing. Without it a visitor who declined consent got the toast on
    // EVERY page (Sean, 2026-09-16: "keeps coming up over and over").
    let seen = false;
    try { seen = sessionStorage.getItem('snapsmack_help_seen') === 'true'; } catch (e) {}
    if (!seen && window.snapConsent && window.snapConsent.ok()) {
        try { seen = localStorage.getItem('snapsmack_help_seen') === 'true'; } catch (e) {}
    }
    if (seen || window.HIDE_SNAP_HELP) return;
    try { sessionStorage.setItem('snapsmack_help_seen', 'true'); } catch (e) {}

    const { bgColor, textColor } = getThemeColors();

    const toast = document.createElement('div');
    toast.id = 'snap-help-toast';
    toast.innerText = "PRESS F1 FOR HELP";

    toast.style.cssText = `
        position: fixed; bottom: 20px; left: 20px;
        color: ${textColor}; background: ${bgColor};
        padding: 10px 20px; border: 1px solid ${textColor};
        font-family: 'Courier Prime', monospace; font-size: 12px;
        z-index: 9999999; pointer-events: none; opacity: 0;
        transition: opacity 1s; box-shadow: 0 5px 15px rgba(0,0,0,0.5);
    `;

    document.body.appendChild(toast);
    setTimeout(() => toast.style.opacity = '1', 500);

    setTimeout(() => {
        toast.style.opacity = '0';
        if (window.snapConsent && window.snapConsent.ok()) { try { localStorage.setItem('snapsmack_help_seen', 'true'); } catch (e) {} }
    }, 5000);

    setTimeout(() => { if(toast.parentNode) toast.parentNode.removeChild(toast); }, 6000);
}

function toggleHelpModal() {
    let modal = document.getElementById('snap-help-modal');
    if (!modal) {
        createHelpModal();
        modal = document.getElementById('snap-help-modal');
    }
    const isHidden = modal.style.display === 'none' || modal.style.display === '';
    modal.style.display = isHidden ? 'flex' : 'none';
}

function createHelpModal() {
    const { bgColor, textColor } = getThemeColors();

    // Detect available features to show relevant shortcuts
    var sliderPresent = !!document.querySelector('.ss-slider');
    var commentsEnabled = document.getElementById('show-comments') !== null;
    var commentHint = commentsEnabled ? '<strong>[ 2 ]</strong> <span>Toggle Comments</span>' : '';
    var downloadAvail = document.querySelector('.snap-download-btn') !== null;
    var downloadHint = downloadAvail ? '<strong>[ D ]</strong> <span>Download</span>' : '';
    // 0.7.79: archive page hotkeys — only shown when controls are present.
    var layoutToggle  = !!document.querySelector('.archive-layout-toggle');
    var calendarBtn   = !!document.querySelector('.archive-calendar-toggle');
    var thumbsHint    = layoutToggle ? '<strong>[ T ]</strong> <span>Thumbs Layout</span>' : '';
    var masonryHint   = layoutToggle ? '<strong>[ M ]</strong> <span>Masonry Layout</span>' : '';
    var calendarHint  = calendarBtn  ? '<strong>[ C ]</strong> <span>Toggle Calendar</span>' : '';

    // Arrow key labels adapt to slider vs single post context
    var leftLabel = sliderPresent ? 'Prev Slide' : 'Prev Image';
    var rightLabel = sliderPresent ? 'Next Slide' : 'Next Image';
    var spaceLabel = sliderPresent ? '' : '<strong>SPACE</strong> <span>Prev Image</span>';

    const backdrop = document.createElement('div');
    backdrop.id = 'snap-help-modal';
    backdrop.style.cssText = `
        position: fixed; top: 0; left: 0; width: 100vw; height: 100vh;
        background: rgba(0,0,0,0.75); display: flex; align-items: center;
        justify-content: center; z-index: 99999;
    `;

    const panel = document.createElement('div');
    panel.style.cssText = `
        background: ${bgColor}; color: ${textColor}; border: 1px solid ${textColor};
        padding: 40px; min-width: 320px; border-radius: 4px;
        font-family: 'Courier Prime', 'Courier New', monospace;
        text-transform: uppercase; box-shadow: 0 20px 50px rgba(0,0,0,0.9);
    `;

    panel.innerHTML = `
        <h2 style="margin-top:0; margin-bottom:20px; font-size:1.2rem; letter-spacing:2px; border-bottom:1px solid rgba(255,255,255,0.2); padding-bottom:10px; text-align:center;">System Controls</h2>
        <div style="display: grid; grid-template-columns: 100px 1fr; gap: 10px; text-align: left; font-size: 13px; width: fit-content; margin: 0 auto;">
            <strong>LEFT</strong> <span>${leftLabel}</span>
            <strong>RIGHT</strong> <span>${rightLabel}</span>
            ${spaceLabel}
            <strong>[ 1 ]</strong> <span>Toggle Info</span>
            ${commentHint}
            ${downloadHint}
            ${thumbsHint}
            ${masonryHint}
            ${calendarHint}
            <strong>[ F1 ]</strong> <span>This Menu</span>
            <strong>[ ESC ]</strong> <span>Close</span>
        </div>
        <div style="margin-top: 20px; font-size: 10px; opacity: 0.6; text-align:center;">PRESS ESC OR CLICK OUTSIDE TO CLOSE</div>
    `;

    backdrop.appendChild(panel);
    backdrop.addEventListener('click', (e) => { if (e.target === backdrop) backdrop.style.display = 'none'; });
    backdrop.style.display = 'none';
    document.body.appendChild(backdrop);
}

function closeAllOverlays() {
    const modal = document.getElementById('snap-help-modal');
    if (modal) modal.style.display = 'none';

    if (window.snapPublicHelp) window.snapPublicHelp.close();

    if (window.smackdown && window.smackdown.closeFooter) {
        window.smackdown.closeFooter();
    }

    if (window.smackdown && window.smackdown.closeLightbox) {
        window.smackdown.closeLightbox();
    }
}

} // end double-load guard
// ===== SNAPSMACK EOF =====
