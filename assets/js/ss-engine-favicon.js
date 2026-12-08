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
    const blankFavicon = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
    let classicFallback = null;
    if (implicitFavicon) {
        implicitFavicon.addEventListener('error', function () {
            // A cached crossover icon can outlive the page that supplied it.
            if (document.head.querySelector(faviconSelector)) return;
            classicFallback = document.createElement('link');
            classicFallback.rel = 'icon';
            classicFallback.href = blankFavicon;
            document.head.append(classicFallback);
        });
        implicitFavicon.addEventListener('load', function () {
            if (classicFallback) classicFallback.href = implicitFavicon.src;
        });
        implicitFavicon.src = new URL('/favicon.ico', location.href).href;
    }

    function swap(url) {
        if (!url) return function () {};
        const originalIcons = Array.from(document.head.querySelectorAll(faviconSelector));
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
                // Give browsers a classic icon candidate even when none exists.
                // Removing the September link alone can leave that icon cached.
                const implicitReady = implicitFavicon && implicitFavicon.complete && implicitFavicon.naturalWidth > 0;
                observer.removeAttribute('sizes');
                observer.removeAttribute('type');
                observer.href = implicitReady ? implicitFavicon.src : blankFavicon;
                if (!implicitReady) classicFallback = observer;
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
