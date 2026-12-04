/**
 * SNAPSMACK - Favicon engine
 *
 * Purpose: swap the page's favicon for another image and put the original back.
 * window.SnapFavicon.swap(url) shows url as the tab icon and returns restore().
 * A small reusable helper for easter eggs: THE OTHER SIDE uses it for the
 * September observer icon while crossed over.
 *
 * Moved, not rewritten, out of THE OTHER SIDE engine (1015D, design room
 * 12206): this is its showObserverFavicon() with the icon URL as a parameter.
 *
 * Enable: declare "smack-favicon" in the skin manifest require_scripts. The
 * crossover engine loads this file itself when a skin has not declared it.
 * Family: Skin engines (ss-engine-*) -- public-facing behaviour a skin can switch on
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

(function () {
    'use strict';
    if (window.SnapFavicon) return;

    const faviconSelector = 'link[rel~="icon" i][href]';
    const implicitFavicon = document.head.querySelector(faviconSelector) ? null : new Image();
    if (implicitFavicon) implicitFavicon.src = new URL('/favicon.ico', location.href).href;

    function swap(url) {
        if (!url) return function () {};
        const originalIcons = Array.from(document.head.querySelectorAll(faviconSelector));
        const implicitReady = implicitFavicon && implicitFavicon.complete && implicitFavicon.naturalWidth > 0;
        if (!originalIcons.length && !implicitReady) return function () {};
        const originalRelationships = originalIcons.map(function (icon) {
            const relationship = icon.getAttribute('rel');
            icon.removeAttribute('rel');
            return relationship;
        });
        const observer = document.createElement('link');
        observer.rel = 'icon';
        observer.type = 'image/png';
        observer.sizes = '64x64';
        observer.href = url;
        document.head.append(observer);

        return function () {
            if (!originalIcons.length) {
                // Browsers retain the last icon when the link disappears.
                observer.removeAttribute('sizes');
                observer.removeAttribute('type');
                observer.href = implicitFavicon.src;
                return;
            }
            observer.remove();
            originalIcons.forEach(function (icon, index) {
                icon.setAttribute('rel', originalRelationships[index]);
            });
        };
    }

    window.SnapFavicon = { swap: swap };
})();
// ===== SNAPSMACK EOF =====
