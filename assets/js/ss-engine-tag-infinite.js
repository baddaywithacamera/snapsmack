/**
 * SNAPSMACK - Hashtag Infinite Scroll (shared engine)
 *
 * Lazily appends the next page of tag results as the reader nears the bottom of a
 * hashtag page. Replaces the per-skin inline <script> that used to live at the
 * foot of each skin's hashtag.php (kept all JS out of skins per the no-inline-JS
 * architecture rule; loaded via the skin manifest instead).
 *
 * PREFIX-DERIVED (shared lib): works for any Grid-family skin (au-, pa-, tg-, …)
 * with no fork. The sentinel <div id="<P>-sentinel" data-tag data-next data-base>
 * is emitted by hashtag.php only when more pages exist; the prefix P is read from
 * that id, and the grid/tile selectors follow the convention .<P>-grid / .<P>-tile.
 * The engine no-ops on any page without such a sentinel, so it is safe to load
 * site-wide from the manifest.
 *
 * Pure client-side: the server endpoint is the same hashtag page (?tag=&p=N).
 *
 * FEED PAGING (2026-09-11): the same engine now pages LANDING feeds. A skin that
 * used to ship every post's tile emits one batch plus
 *   <div id="<P>-sentinel" data-feed data-next="2" data-base="...">
 * and this fetches ?p=N from the same landing and appends the tiles. For the
 * justified skins the sentinel is #justified-sentinel and whole .justified-row
 * elements are appended into #justified-grid. Six skins sent their entire
 * archive on every visit before this; Sean asked for months whether they did.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
(function () {
    'use strict';

    function init(root) {
        var sentinel = root.querySelector('[id$="-sentinel"][data-base][data-tag], [id$="-sentinel"][data-base][data-feed]');
        if (!sentinel || !window.IntersectionObserver) return;

        var P = sentinel.id.replace(/-sentinel$/, '');
        if (!P) return;

        var isFeed    = sentinel.hasAttribute('data-feed');
        var justified = (P === 'justified');
        // A skin whose grid/item classes do not follow the .<prefix>-grid /
        // .<prefix>-tile convention (the SMACKTALK feed's #browse-grid.smacktalk-feed
        // with .smacktalk-feed-item, GLIDE's .archive-grid with .glide-archive-item,
        // etc.) states them outright on the sentinel: data-grid-selector and
        // data-item-selector. When absent, the convention (and the justified
        // special case) is unchanged, so every existing sentinel pages as before.
        var gridSel = sentinel.dataset.gridSelector;
        var itemSelAttr = sentinel.dataset.itemSelector;
        var grid = gridSel ? document.querySelector(gridSel)
                 : (justified ? document.getElementById('justified-grid')
                              : document.querySelector('.' + P + '-grid'));
        if (!grid) return;
        var separateThumbs = P === 'nh' && document.getElementById('justified-grid');
        var itemSel = itemSelAttr ? itemSelAttr
                    : (justified ? '#justified-grid > .justified-row'
                                 : '.' + P + '-grid .' + P + '-tile');

        var loading = false;
        var nextPg  = parseInt(sentinel.dataset.next, 10);
        var tag     = sentinel.dataset.tag;
        var base    = sentinel.dataset.base;
        // SS-1185/NH paging: a skin whose route carries filters (archive
        // ?category=&page=, hashtag) cannot be paged by appending p=N to a base,
        // because that drops the filter. Core prepares the exact next-page URL and
        // the skin hands it over as data-next-url on the sentinel. When present we
        // fetch THAT url verbatim (filters preserved) and copy the fetched batch's
        // own data-next-url for the step after. When absent, the historic p=N path
        // is untouched, so every other skin pages exactly as before.
        var nextUrl = sentinel.dataset.nextUrl;

        var obs = new IntersectionObserver(function (entries) {
            if (!entries[0].isIntersecting || loading) return;
            if (separateThumbs && grid.offsetParent === null) return;
            loading = true;

            var url = nextUrl
                ? nextUrl
                : (isFeed
                    ? base + (base.indexOf('?') === -1 ? '?' : '&') + 'p=' + nextPg
                    : base + '?tag=' + encodeURIComponent(tag) + '&p=' + nextPg);
            fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.text(); })
                .then(function (html) {
                    var tmp = document.createElement('div');
                    tmp.innerHTML = html;

                    // Append the tiles (or justified rows) from the fetched page.
                    var newTiles = tmp.querySelectorAll(itemSel);
                    newTiles.forEach(function (t) {
                        // A sentinel inside the grid must remain after the last
                        // tile. Otherwise page two strands it halfway up the
                        // archive and scrolling farther can never reach it again.
                        if (sentinel.parentNode === grid) grid.insertBefore(t, sentinel);
                        else grid.appendChild(t);
                    });
                    // Other engines (border travel, fade-in, lightbox) re-scan on this.
                    document.dispatchEvent(new CustomEvent(P + ':grid-updated'));

                    // Stop once the fetched page no longer carries a sentinel.
                    var newSentinel = tmp.querySelector('#' + P + '-sentinel');
                    if (newSentinel) {
                        nextPg++;
                        // Carry the fetched batch's own prepared URL for the next
                        // step; undefined for a p=N skin, which then stays on p=N.
                        nextUrl = newSentinel.dataset.nextUrl;
                        sentinel.dataset.next = newSentinel.dataset.next || String(nextPg);
                        if (nextUrl) {
                            sentinel.dataset.nextUrl = nextUrl;
                        } else {
                            sentinel.removeAttribute('data-next-url');
                        }
                        var fallbackLink = sentinel.querySelector('a[href]');
                        var nextLink = newSentinel.querySelector('a[href]');
                        var nextHref = nextUrl || (nextLink ? nextLink.getAttribute('href') : '');
                        if (fallbackLink && nextHref) {
                            fallbackLink.setAttribute('href', nextHref);
                        }
                        loading = false;
                        // Recheck even when a short batch leaves it intersecting:
                        // IntersectionObserver only reports threshold changes.
                        obs.unobserve(sentinel);
                        obs.observe(sentinel);
                    } else {
                        obs.disconnect();
                        sentinel.remove();
                    }
                })
                .catch(function () { loading = false; });
        }, { rootMargin: isFeed ? '1200px' : '400px' });

        obs.observe(sentinel);
    }

    document.addEventListener('snapsmack:main:mounted', function (event) { init(event.target); });
    function initDocument() { init(document); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initDocument);
    else initDocument();
})();
// ===== SNAPSMACK EOF =====
