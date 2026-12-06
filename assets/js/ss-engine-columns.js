/**
 * SNAPSMACK - SS-COLUMNS: fixed-column photo wall.
 *
 * A COLUMN wall, not a packer. There is no search, no genome, no annealing and
 * no solve time: the geometry is arithmetic and runs in O(n), about a
 * millisecond for a 400-photo feed.
 *
 * THE DESIGN, in one paragraph. The container is divided into a FIXED number of
 * equal columns (--ss-cols, default 4). Every photograph is drawn at its OWN
 * native aspect ratio - nothing is ever cropped - so a tile's height is decided
 * entirely by its shape. Each photo goes into whichever column is currently
 * shortest, in feed order. That is the whole algorithm.
 *
 * WHY THIS EMPHASISES PORTRAITS, for free. Every column is the same width, so a
 * 2:3 portrait is 1.5 x colW tall while a 3:2 landscape is 0.67 x colW tall:
 * the portrait occupies 2.25x the area WITHOUT any special-casing, any weight,
 * or any crop. Portraits are the rarer shape in this feed, and this is what
 * makes them read as the large pictures. Do not "improve" this with a portrait
 * multiplier - the ratio IS the emphasis, and anything added on top starts
 * cropping.
 *
 * WHY COLUMNS ARE NOT A DEFECT HERE. The predecessor engine
 * (ss-engine-masonry.js) is a skyline packer whose hard requirement was that no
 * vertical edge may run unbroken down the wall. That requirement belongs to a
 * free tessellation. This wall is columnar BY DESIGN: the vertical rhythm is
 * the point, the same way it is on a newspaper page. The two engines are not
 * interchangeable and neither is a fix for the other.
 *
 * BORDERS ARE INSIDE THE BOX. Tile height is computed from the INNER width
 * (colW - 2*border), so a non-zero --scroll-border-width neither crops the
 * photograph nor distorts it. The item is written box-sizing:border-box here,
 * inline, rather than inherited from a skin reset that a fork could drop.
 *
 * HOOKS the skin sets on the container (read once per layout):
 *   --ss-cols   integer, columns across            (default 4)
 *   --ss-gap    px, the ONLY separation            (default 6)
 * plus padding-left / padding-right, which are honoured.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */
(function () {
    'use strict';

    var DEFAULT_COLS = 4;
    var DEFAULT_GAP = 6;
    var FALLBACK_ASPECT = 3 / 2;   // matches the server-side fallback in landing.php

    function cssNum(cs, name, fb) {
        var v = parseFloat(cs.getPropertyValue(name));
        return (typeof v === 'number' && isFinite(v)) ? v : fb;
    }

    /** Photo shapes, read from markup only. NEVER naturalWidth: the lazy loader
     *  swaps src for a 1x1 GIF, so naturalWidth is a lie for anything offscreen. */
    function readItems(grid) {
        var els = grid.querySelectorAll('.ss-masonry-item');
        var out = [], i;
        for (i = 0; i < els.length; i++) {
            var el = els[i], img = el.querySelector('img');
            var w = parseInt(el.getAttribute('data-w'), 10)
                || (img ? (parseInt(img.getAttribute('data-w'), 10) || parseInt(img.getAttribute('width'), 10)) : 0);
            var h = parseInt(el.getAttribute('data-h'), 10)
                || (img ? (parseInt(img.getAttribute('data-h'), 10) || parseInt(img.getAttribute('height'), 10)) : 0);
            var provisional = !(w > 0 && h > 0);
            if (provisional) { w = 3; h = 2; }
            out.push({
                el: el, img: img,
                aspect: w / h,
                provisional: provisional
            });
        }
        return out;
    }

    function boundedTileSize(slotWidth, aspect, borderWidth) {
        aspect = aspect > 0 ? aspect : FALLBACK_ASPECT;
        borderWidth = Math.max(0, borderWidth || 0);
        var slotInnerWidth = Math.max(1, slotWidth - 2 * borderWidth);
        // The original SCROLL presentation is edge-to-edge within each column.
        // Never narrow portraits inside a fixed-width slot: doing so manufactures
        // white gutters that read as broken masonry. Native aspect determines
        // height; the column always determines width.
        var innerWidth = slotInnerWidth;
        return {
            width: innerWidth + 2 * borderWidth,
            height: innerWidth / aspect + 2 * borderWidth
        };
    }

    function layout(grid) {
        var cs = window.getComputedStyle(grid);
        // Rich-text galleries carry numeric geometry through sanitization.
        var columnsData = grid.getAttribute('data-columns');
        var defaultCols = columnsData === '1' || columnsData === '3' ? Number(columnsData) : DEFAULT_COLS;
        var cols = Math.max(1, Math.round(cssNum(cs, '--ss-cols', defaultCols)));
        var gapData = parseInt(grid.getAttribute('data-gap'), 10);
        var defaultGap = Number.isFinite(gapData) ? Math.max(0, Math.min(100, gapData)) : DEFAULT_GAP;
        var gap = Math.max(0, cssNum(cs, '--ss-gap', defaultGap));
        var bw = Math.max(0, cssNum(cs, '--scroll-border-width', 0));
        var padL = cssNum(cs, 'padding-left', 0);
        var padR = cssNum(cs, 'padding-right', 0);

        // getBoundingClientRect, never clientWidth: clientWidth is integer-rounded
        // and a half-pixel short reads as a 1px overflow on the last column.
        var W = grid.getBoundingClientRect().width - padL - padR;
        if (!(W > 0)) return false;
        var widthData = parseInt(grid.getAttribute('data-column-width'), 10);
        var fixedWidth = widthData >= 120 && widthData <= 1200
            ? widthData : cssNum(cs, '--ss-column-width', 0);
        if (fixedWidth > 0) {
            cols = Math.min(cols, Math.max(1, Math.floor((W + gap) / (fixedWidth + gap))));
        }

        var items = readItems(grid);
        if (!items.length) { grid.style.height = '0px'; return true; }

        var colW = (W - gap * (cols - 1)) / cols;
        var offset = padL;
        if (fixedWidth > 0) {
            colW = Math.min(colW, fixedWidth);
            offset += (W - cols * colW - gap * (cols - 1)) / 2;
        }
        if (!(colW > 0)) return false;

        var colH = new Array(cols), c;
        for (c = 0; c < cols; c++) colH[c] = 0;

        var i, anyProvisional = false;
        for (i = 0; i < items.length; i++) {
            var it = items[i];
            if (it.provisional) anyProvisional = true;

            // shortest column wins; ties go to the LEFTMOST so the first row fills
            // left-to-right in feed order rather than by floating-point accident.
            var best = 0;
            for (c = 1; c < cols; c++) if (colH[c] < colH[best] - 1e-6) best = c;

            var top = colH[best] === 0 ? 0 : colH[best] + gap;
            // Preserve native aspect and fill the complete column slot.
            var bounded = boundedTileSize(colW, it.aspect, bw);
            var tileW = bounded.width;
            var h = bounded.height;

            var st = it.el.style;
            st.position = 'absolute';
            st.boxSizing = 'border-box';
            st.margin = '0';
            st.left = (offset + best * (colW + gap)) + 'px';
            st.top = top + 'px';
            st.width = tileW + 'px';
            st.height = h + 'px';
            st.overflow = 'hidden';

            if (it.img) {
                // The tile's inner box IS the photo's aspect, so the image fills it
                // exactly: no cover box, no crop, no object-fit dependency.
                var ist = it.img.style;
                ist.display = 'block';
                ist.width = '100%';
                ist.height = '100%';
                ist.maxWidth = 'none';    // a global img{max-width:100%} would shrink it
                ist.maxHeight = 'none';
            }

            colH[best] = top + h;
        }

        var tallest = 0;
        for (c = 0; c < cols; c++) if (colH[c] > tallest) tallest = colH[c];

        grid.style.position = 'relative';
        grid.style.display = 'block';
        grid.style.height = tallest + 'px';

        grid.dataset.ssCols = String(cols);
        if (anyProvisional) grid.dataset.ssProvisional = '1';
        else if (grid.dataset.ssProvisional) delete grid.dataset.ssProvisional;

        try {
            grid.dispatchEvent(new CustomEvent('ss:columns-layout', {
                bubbles: true,
                detail: { cols: cols, colW: colW, height: tallest, n: items.length }
            }));
        } catch (e) { /* older browsers */ }

        return true;
    }

    function init(grid) {
        if (!grid || grid.__ssColumns) return;
        grid.__ssColumns = true;

        var pending = null;
        function run() {
            if (pending) { clearTimeout(pending); pending = null; }
            try { layout(grid); }
            catch (e) { if (window.console && console.warn) console.warn('[ss-columns]', e); }
        }
        function debounced() {
            if (pending) clearTimeout(pending);
            pending = setTimeout(run, 80);
        }
        grid.__ssColumnsRun = run;

        run();
        // Fonts and scrollbars can settle after first paint and change the width.
        setTimeout(run, 50);
        setTimeout(run, 300);

        if (typeof ResizeObserver !== 'undefined') {
            var ro = new ResizeObserver(debounced);
            ro.observe(grid);
        } else {
            window.addEventListener('resize', debounced, { passive: true });
        }

        // A photo whose dimensions were missing from the markup was laid out at the
        // 3:2 fallback. Once its file actually loads we know the truth, so promote
        // the real shape onto the element and relayout ONCE.
        if (grid.dataset.ssProvisional === '1') {
            var imgs = grid.querySelectorAll('.ss-masonry-item img'), z;
            for (z = 0; z < imgs.length; z++) {
                imgs[z].addEventListener('load', function () {
                    var im = this;
                    if (im.naturalWidth > 1 && im.naturalHeight > 1
                        && !im.getAttribute('data-w')) {
                        im.setAttribute('data-w', String(im.naturalWidth));
                        im.setAttribute('data-h', String(im.naturalHeight));
                        debounced();
                    }
                }, { once: true });
            }
        }
    }

    function initAll(root) {
        var scope = root || document;
        var grids = scope.querySelectorAll('.ss-masonry'), i;
        for (i = 0; i < grids.length; i++) init(grids[i]);
    }

    /** Relayout after items are added or removed from an already-initialised
     *  container (an infinite-scroll append, a filter). O(n) - just call it. */
    function relayout(grid) {
        if (!grid) {
            var all = document.querySelectorAll('.ss-masonry'), i;
            for (i = 0; i < all.length; i++) relayout(all[i]);
            return;
        }
        if (grid.__ssColumnsRun) grid.__ssColumnsRun();
        else init(grid);
    }

    /* ---------- INFINITE SCROLL ----------------------------------------------
     * The wall is paged: the skin renders page 0 into .ss-masonry plus a
     * .scroll-wall-sentinel carrying data-next / data-has-more. As the sentinel
     * nears the viewport we fetch the next CMS-rendered page, extract its tiles,
     * append them into the EXISTING grid, hand them to the lazy loader, and
     * relayout. Because the
     * column placement is deterministic (item i -> shortest column at step i),
     * re-laying out with the new tiles appended leaves every earlier tile in the
     * exact same spot — no reflow, no jump — it just extends the columns. Columns
     * have no ragged join, so appended pages flow in seamlessly. */
    function initInfiniteScroll() {
        var sentinel = document.querySelector('.scroll-wall-sentinel');
        // Square mode uses native CSS Grid for geometry but shares this bounded
        // paging transport with Columns. It needs no JS relayout after append.
        // SS-1290 (Codex 13436/13447/13449): querySelector returns the FIRST
        // match in page order, and 50 SHADES and NEW HORIZON print the hidden
        // #browse-grid before their visible wall. The visibility check below
        // then gave up, so Columns and Square stopped at 24 while Rows (its own
        // engine) went on. Take the first VISIBLE match instead; when the first
        // match is visible, or none is, the result is exactly what it was.
        var grid = null, grids = document.querySelectorAll('.ss-masonry, .ss-square-wall, #browse-grid.archive-grid'), g;
        for (g = 0; g < grids.length; g++) {
            if (grids[g].offsetParent !== null || getComputedStyle(grids[g]).position === 'fixed') { grid = grids[g]; break; }
        }
        if (!grid) grid = grids[0] || null;
        // NEW HORIZON has a separate feed sentinel for Thumbs. Its wall
        // sentinel belongs to Columns/Square only, never to the thumbnail grid.
        var separateWall = sentinel && sentinel.classList.contains('nh-wall-sentinel');
        if (separateWall) {
            grid = document.querySelector('#justified-grid.ss-masonry, #justified-grid.ss-square-wall');
        }
        if (!sentinel || !grid) return;
        // ONLY THE VISIBLE PANE PAGES.
        // CHAPLIN and 50 SHADES render BOTH an archive grid and a scroll wall
        // and let the stylesheet show one, so a bare querySelector finds the
        // hidden one too. With both engines loaded, each fetched page 2 and
        // each bumped the SAME sentinel's data-next, so the two raced and the
        // thumbnail grid's own next page was appended into a pane nobody could
        // see. Measured on acolourlesslife.ca at 0.7.957D: 24 of 40 photographs
        // on screen, sentinel present, data-has-more 1, nothing ever arriving.
        if (!separateWall && grid.offsetParent === null && getComputedStyle(grid).position !== 'fixed') return;

        var loading = false, fails = 0, MAX_FAILS = 4;

        // HOLD PAGE TWO UNTIL PAGE ONE HAS PAINTED.
        //
        // The observer below uses a 1200px lead margin, and a first wall is
        // often shorter than that, so the sentinel starts INSIDE the margin
        // and page two is fetched before a single photograph of page one has
        // arrived. Measured on photowalk.ing at 1920, cold: 24 images in the
        // markup at 178ms, 48 by 592ms, first photograph painted at 442ms.
        // The reader waits for roughly twice the bytes to see the top of the
        // page, and on a real connection that is the difference between a
        // flicker and the 2-4 seconds of empty grid the owner reported.
        //
        // This delays nothing the reader can see: it holds the SECOND page
        // until the FIRST one is on screen.
        //
        // IT FAILS OPEN ON EVERY AXIS, because an archive that stops filling
        // is a worse fault than a slow one: a timeout releases it, any scroll
        // releases it, no images to wait for releases it, and an image that
        // errors counts as settled. A held request is remembered and fired on
        // release, so nothing is lost -- only deferred.
        var released = false, pending = false, releaseTimer = null;

        function release() {
            if (released) return;
            released = true;
            if (releaseTimer) { clearTimeout(releaseTimer); releaseTimer = null; }
            window.removeEventListener('scroll', release);
            if (pending) { pending = false; loadNext(); }
        }

        releaseTimer = setTimeout(release, 2500);
        window.addEventListener('scroll', release, { passive: true });

        (function releaseWhenFirstScreenHasPainted() {
            var imgs = grid.querySelectorAll('img'), waiting = [], i, rect;
            for (i = 0; i < imgs.length; i++) {
                // Only the photographs on the first screen. A lazy image far
                // below the fold may never load at all, and waiting on it
                // would leave the release to the timeout every time.
                rect = imgs[i].getBoundingClientRect();
                if (rect.top > window.innerHeight) continue;
                if (!imgs[i].complete) waiting.push(imgs[i]);
            }
            if (!waiting.length) { release(); return; }
            var remaining = waiting.length;
            var settled = function () { if (--remaining <= 0) release(); };
            for (i = 0; i < waiting.length; i++) {
                waiting[i].addEventListener('load', settled, { once: true });
                waiting[i].addEventListener('error', settled, { once: true });
            }
        })();

        function sentinelState(el) {
            if (!el) return { hasMore: false, next: 0 };
            if (el.hasAttribute('data-has-more')) {
                return {
                    hasMore: el.getAttribute('data-has-more') === '1',
                    next: parseInt(el.getAttribute('data-next'), 10) || 1
                };
            }
            var href = el.getAttribute('href') || '';
            var m = href.match(/[?&]page=(\d+)/);
            if (m) return { hasMore: true, next: parseInt(m[1], 10) || 1 };
            return { hasMore: false, next: 0 };
        }
        function exhausted() { return !sentinelState(sentinel).hasMore; }
        function stop() { sentinel.setAttribute('data-has-more', '0'); if (io) io.disconnect(); }

        function loadNext() {
            if (separateWall && grid.offsetParent === null) return;
            if (!released) { pending = true; return; }
            if (loading || exhausted()) return;
            loading = true;
            var next = sentinelState(sentinel).next || 1;
            var url = new URL(window.location.href);
            url.searchParams.delete('format');
            url.searchParams.delete('pg');
            url.searchParams.delete('c');
            url.searchParams.delete('t');
            url.searchParams.delete('verify');
            url.searchParams.set('page', String(next));
            fetch(url, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.text() : ''; })
                .then(function (html) {
                    if (!html) { stop(); return; }
                    fails = 0;
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    // Take the SAME grid's own children out of the fetched page
                    // rather than guessing at an item class. The archive branch
                    // used to look for .thumb-container, which is archive.php's
                    // and IMPACT PRINTER's name for a tile; 50 SHADES calls them
                    // .fsog-archive-item and GALLERIA .htbs-archive-item, so the
                    // engine fetched page two, recognised nothing in it, and shut
                    // itself off. Measured on photowalk.ing: 48 tiles, sentinel
                    // armed, and data-has-more flipped to 0 on the first fetch.
                    // Every skin names its tiles whatever it likes; none of them
                    // gets to be wrong about it.
                    var incoming = null;
                    if (grid.id) {
                        var sameGrid = doc.getElementById(grid.id);
                        if (sameGrid && sameGrid.children.length) incoming = sameGrid.children;
                    }
                    if (!incoming && grid.classList.contains('snap-pocket-album')) {
                        incoming = doc.querySelectorAll('.snap-pocket-album .ss-masonry-item');
                    }
                    if (!incoming) incoming = doc.querySelectorAll('.ss-masonry-item');
                    if (!incoming.length) { stop(); return; }
                    var added = [], i;
                    for (i = 0; i < incoming.length; i++) {
                        var el = document.importNode(incoming[i], true);
                        grid.appendChild(el); added.push(el);
                    }
                    var nextSentinel = doc.querySelector('.scroll-wall-sentinel');
                    var nextState = sentinelState(nextSentinel);
                    if (nextState.hasMore) {
                        sentinel.setAttribute('data-next', String(nextState.next || (next + 1)));
                        sentinel.setAttribute('data-has-more', '1');
                    } else {
                        sentinel.setAttribute('data-has-more', '0');
                    }
                    // Hand the new tiles to the shared lazy loader, then relayout.
                    if (window.ssLazyScan) window.ssLazyScan(grid);
                    if (grid.matches('.ss-masonry')) relayout(grid);
                    if (exhausted() && io) io.disconnect();
                })
                .catch(function () {
                    // A non-JSON response (another skin answering ?pg=wall) would
                    // fail identically and retry forever — give up after a few.
                    if (++fails >= MAX_FAILS) stop();
                })
                .then(function () {
                    loading = false;
                    // A short append can leave the sentinel continuously inside
                    // the observer margin. IntersectionObserver will not fire
                    // again until it exits and re-enters, so explicitly continue
                    // while the current viewport is still near the end.
                    if (!exhausted() && nearEnd()) loadNext();
                });
        }

        // The nearest ancestor that actually scrolls. On most skins that is the
        // page; on IMPACT PRINTER it is #scroll-stage, a flex child inside a
        // height:100vh wrapper, and the window never scrolls at all. The old
        // fallback below measured window.scrollY against document.body, which
        // on such a skin is two numbers that never change.
        function scroller(el) {
            // BODY can itself scroll while HTML stays fixed (archive layouts).
            // Skipping it makes nearEnd() measure that fixed HTML viewport and
            // continuously fetch pages even when the visitor has not scrolled.
            for (var n = el.parentElement; n && n !== document.documentElement; n = n.parentElement) {
                var oy = getComputedStyle(n).overflowY;
                if ((oy === 'auto' || oy === 'scroll') && n.scrollHeight > n.clientHeight + 1) return n;
            }
            return null;
        }

        function nearEnd() {
            var box = scroller(sentinel);
            if (box) return box.scrollTop + box.clientHeight >= box.scrollHeight - 1200;
            var de = document.scrollingElement || document.documentElement;
            return window.innerHeight + (window.scrollY || de.scrollTop) >= de.scrollHeight - 1200;
        }

        var io = null;
        if (typeof IntersectionObserver !== 'undefined') {
            io = new IntersectionObserver(function (entries) {
                var i;
                for (i = 0; i < entries.length; i++) if (entries[i].isIntersecting) { loadNext(); break; }
            }, { rootMargin: '1200px 0px' });   // ~a screen of lead before the seam
            io.observe(sentinel);
        }

        // Belt as well as braces, and the belt is what held on pixhellated.ca:
        // the observer is built at DOMContentLoaded, when a sentinel that has
        // not been given a height yet has no area to intersect with, and it
        // stays quiet afterwards. A scroll listener on the box that actually
        // scrolls cannot be fooled that way. loadNext() guards itself against
        // running twice, so the two triggers cannot double-load.
        var onScroll = function () { if (nearEnd()) loadNext(); };
        window.addEventListener('scroll', onScroll, { passive: true });
        var box = scroller(sentinel);
        if (box) box.addEventListener('scroll', onScroll, { passive: true });

        // A short archive can end above the fold, in which case nothing ever
        // scrolls and nothing would ever ask for page two.
        if (nearEnd()) loadNext();
    }

    window.SSColumns = {
        init: init,
        initAll: initAll,
        relayout: relayout,
        layout: layout,
        boundedTileSize: boundedTileSize
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { initAll(); initInfiniteScroll(); });
    } else {
        initAll();
        initInfiniteScroll();
    }
    // Late webfont swaps change nothing about tile geometry, but a late scrollbar
    // does. One more pass on full load costs a millisecond.
    window.addEventListener('load', function () {
        var all = document.querySelectorAll('.ss-masonry'), i;
        for (i = 0; i < all.length; i++) relayout(all[i]);
    });
}());
// ===== SNAPSMACK EOF =====
