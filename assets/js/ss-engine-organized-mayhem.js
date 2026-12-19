/**
 * SNAPSMACK — Organized Mayhem
 * ss-engine-organized-mayhem.js
 *
 * Tabletop Background FX Engine (spec: _spec/organized-mayhem-spec-v0.1.docx).
 *
 * Renders an infinite, pannable, zoomable "tabletop" of scattered photo
 * thumbnails — the physical-prints-thrown-on-a-table metaphor. Core CMS
 * service; any skin opts in via the manifest (require_scripts =>
 * ['smack-organized-mayhem']). No inline JS ever ships in a skin.
 *
 * RESOURCE MODEL (read before editing)
 *   The 64MB "shared-host defensible" ceiling (spec) is a SERVER budget — the
 *   host only runs ONE cheap minimal query (see the endpoint contract in the
 *   build doc; it must NOT use ORDER BY RAND()). The browser carries all the
 *   render + memory work, and is bounded three ways:
 *     1. MODEL is region-windowed — regions beyond KEEP_REGIONS of the view
 *        are evicted (cards dropped from memory, can regenerate on return).
 *     2. DOM is virtualised — only tiles inside the viewport overscan are
 *        mounted, hard-capped by budget.maxMounted (watchdog-tunable).
 *     3. The update pass is CHANGE-DRIVEN — full scans run only when the view
 *        actually moved or new regions are pending, never idly at 60fps.
 *   Idle "alive" wobble is a CSS animation (GPU/compositor), not per-frame JS.
 *
 * DATA CONTRACT
 *   Mount on a container carrying [data-mayhem] plus:
 *     data-mayhem            — marker (presence triggers init)
 *     data-api-url           — JSON endpoint; GET ?count=N&_=ts returns
 *                              { images: [ {id,title,src,url}, ... ] }.
 *                              MUST exclude GramOfSmack trigram splits /
 *                              panorama rows / carousel covers server-side
 *                              (spec §3.2) and MUST sample cheaply (no RAND).
 *     data-initial-count     — initial photo pool size (spec §3.1)        [120]
 *     data-max-width         — tile max display width in px (400px native)  [300]
 *     data-overlap-max       — max overlap fraction, 0..1 (spec §4.2)     [0.85]
 *     data-cluster-size      — avg cards dropped per organic anchor         [9]
 *     data-drift             — "1"/"0" idle cinematic drift (spec §5)       [1]
 *     data-drift-delay       — ms of idle before drift starts            [4000]
 *     data-warp              — "1"/"0" paper-warp 3D skew (spec §4.4)       [1]
 *     data-max-mounted       — watchdog start cap on live DOM tiles       [180]
 *     data-drift-ms          — ambient sway pace, ms; lower is faster    [11000]
 *     data-card-scale        — ambient print size, 0.4..1. Smaller asks for
 *                              more photographs so the backdrop stays covered  [1]
 *     data-wall-image        — one extra image to show among the photographs [none]
 *     data-wall-image-every  — about 1 in this many prints is that image     [20]
 *     data-recycle           — "1": in ambient mode, slowly swap prints for
 *                              photographs not yet shown (SS-2065)          [0]
 *     data-recycle-ms        — time between swaps, ms                     [4000]
 *     data-table             — ambient table size, 1..3 times the window each
 *                              way; above 1 the view travels across it      [1]
 *     data-loading-label     — loading verb (spec §6)             ["Placing"]
 *
 * Faults fail silently on the front end — no raw error leakage to the public
 * UI (spec §1). Failures are routed to the console error channel only.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


(function () {
    'use strict';

    var container = document.querySelector('[data-mayhem]');
    if (!container) return;

    // ── Silent error pipeline (spec §1) ──────────────────────────────────
    function fault(where, err) {
        try { if (window.console && console.error) console.error('[organized-mayhem] ' + where, err); } catch (e) {}
    }

    try { boot(); } catch (e) { fault('boot', e); }

    function boot() {

        // ── Config from data attributes ──────────────────────────────────
        var d = container.dataset;
        var apiUrl       = d.apiUrl || '';
        var initialCount = clampInt(d.initialCount, 1, 600, 120);
        var maxWidth     = clampInt(d.maxWidth, 80, 800, 300);
        var overlapMax   = clampFloat(d.overlapMax, 0, 0.98, 0.85);
        var clusterSize  = clampInt(d.clusterSize, 2, 40, 9);
        var driftOn      = d.drift !== '0';
        var driftDelay   = clampInt(d.driftDelay, 0, 60000, 4000);
        var driftMs      = clampInt(d.driftMs, 1500, 30000, 11000);
        var cardScale    = clampFloat(d.cardScale, 0.4, 1, 1);
        var tableScale   = clampFloat(d.table, 1, 3, 1);
        var wallImage    = d.wallImage || '';
        var wallEvery    = clampInt(d.wallImageEvery, 2, 100, 20);
        var warpOn       = d.warp !== '0';
        var loadingLabel = d.loadingLabel || 'Placing';
        // Mode knobs (spec: one engine, two behaviours):
        //   data-pan="0"     → not grabbable/zoomable (INSTANT CAMERA backdrop)
        //   data-ambient="1" → always drift, not just when idle (backdrop)
        var panEnabled   = d.pan !== '0';
        var ambient      = d.ambient === '1';
        var prefersReduced = window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        // SS-2065. Opt-in, ambient only, never for a visitor who asks for less motion.
        var recycleOn    = ambient && d.recycle === '1' && !prefersReduced;
        var recycleMs    = clampInt(d.recycleMs, 1500, 60000, 4000);

        // ── Watchdog-tunable budgets (spec §2) ───────────────────────────
        var budget = {
            maxMounted: clampInt(d.maxMounted, 30, 600, 180),
            warp: warpOn && !prefersReduced,
            perspective: !prefersReduced,
            drift: driftOn && !prefersReduced
        };

        // ── World / view state ───────────────────────────────────────────
        var REGION = 1600;            // world px per region cell
        var WORLD_MARGIN = 500;       // viewport overscan (world px) for mounting
        var KEEP_REGIONS = 3;         // evict model regions beyond this Chebyshev radius
        var view = { x: 0, y: 0, z: 1 };
        var minZoom = 0.35, maxZoom = 2.4;

        var pool = [];                // fetched image records (cycled)
        var poolIdx = 0;
        var regions = {};             // key -> { rx, ry, cards: [] }
        var coverageMode = false; // Historical ambient background path (35f06bee).
        var cardCount = 0;            // live model card count (across kept regions)

        // ── DOM scaffold ─────────────────────────────────────────────────
        if (getComputedStyle(container).position === 'static') container.style.position = 'relative';
        container.style.overflow = 'hidden';
        if (panEnabled) {
            container.style.touchAction = 'none';   // we own drag/zoom gestures
            container.style.cursor = 'grab';
        }                                            // backdrop mode leaves touch/scroll to the page

        var world = document.createElement('div');
        world.className = 'om-world';
        world.style.cssText = 'position:absolute;left:0;top:0;width:0;height:0;' +
            'transform-origin:0 0;will-change:transform;';
        container.appendChild(world);

        var hourglass = document.createElement('div');
        hourglass.className = 'om-hourglass';
        hourglass.setAttribute('aria-hidden', 'true');
        hourglass.style.cssText = 'position:absolute;right:14px;bottom:14px;width:34px;height:34px;' +
            'display:none;z-index:5;pointer-events:none;font-size:26px;line-height:34px;text-align:center;' +
            'animation:om-flip 1s linear infinite;';
        hourglass.textContent = '⧖'; // flippy hourglass
        container.appendChild(hourglass);

        injectCssOnce();

        // ── Loading overlay (spec §6) ────────────────────────────────────
        var overlay = document.createElement('div');
        overlay.className = 'om-loading';
        overlay.style.cssText = 'position:absolute;inset:0;z-index:9;display:flex;flex-direction:column;' +
            'align-items:center;justify-content:center;gap:14px;background:inherit;';
        var bar = document.createElement('div');
        bar.style.cssText = 'width:min(60%,360px);height:8px;border-radius:6px;overflow:hidden;background:rgba(127,127,127,.25);';
        var fill = document.createElement('div');
        fill.style.cssText = 'height:100%;width:0%;border-radius:6px;background:currentColor;transition:width .15s ease;opacity:.85;';
        bar.appendChild(fill);
        var counter = document.createElement('div');
        counter.className = 'om-loading-count';
        counter.style.cssText = 'font:14px/1.4 system-ui,sans-serif;opacity:.8;letter-spacing:.02em;';
        counter.textContent = loadingLabel + ' …';
        overlay.appendChild(bar); overlay.appendChild(counter);
        container.appendChild(overlay);

        function setProgress(done, total) {
            var pct = total ? Math.round((done / total) * 100) : 0;
            fill.style.width = pct + '%';
            counter.textContent = loadingLabel + ' ' + done + ' of ' + total + ' photos';
        }
        function hideOverlay() {
            overlay.style.transition = 'opacity .4s ease';
            overlay.style.opacity = '0';
            setTimeout(function () { if (overlay.parentNode) overlay.parentNode.removeChild(overlay); }, 450);
        }

        // ── Helpers ──────────────────────────────────────────────────────
        function rand(min, max) { return Math.random() * (max - min) + min; }
        function rkey(rx, ry) { return rx + ':' + ry; }
        function nextImage() {
            if (!pool.length) return null;
            var img = pool[poolIdx % pool.length]; poolIdx++; return img;
        }

        // ── Fetch the image pool (+ server vitals) ───────────────────────
        // Resolves the whole payload { images:[...], vitals:{...} }. A bare
        // array (legacy) is accepted and wrapped.
        function fetchPool(count) {
            return new Promise(function (resolve) {
                if (!apiUrl) { resolve({ images: [] }); return; }
                var url = apiUrl + (apiUrl.indexOf('?') > -1 ? '&' : '?') + 'count=' + count + '&_=' + Date.now();
                fetch(url)
                    .then(function (r) { return r.json(); })
                    .then(function (data) { resolve(Array.isArray(data) ? { images: data } : (data || { images: [] })); })
                    .catch(function (e) { fault('fetchPool', e); resolve({ images: [] }); });
            });
        }

        // ── Region generation: organic clusters + overlap rule (spec §4) ─
        function generateRegion(rx, ry) {
            var key = rkey(rx, ry);
            if (regions[key] || !pool.length) return false;
            var reg = { rx: rx, ry: ry, cards: [] };
            regions[key] = reg;

            var baseX = rx * REGION, baseY = ry * REGION;
            var anchors = Math.max(2, Math.round(REGION * REGION / (520 * 520)));
            for (var a = 0; a < anchors; a++) {
                var ax = baseX + rand(0.12, 0.88) * REGION;
                var ay = baseY + rand(0.12, 0.88) * REGION;
                var n = Math.max(2, Math.round(clusterSize * rand(0.6, 1.4)));
                for (var c = 0; c < n; c++) {
                    var img = nextImage(); if (!img) break;
                    placeCard(reg, img, ax, ay, rx, ry);
                }
            }
            return true;
        }

        function placeCard(reg, img, anchorX, anchorY, rx, ry) {
            var w = maxWidth * rand(0.66, 1.0);
            var h = w * rand(0.66, 1.45);
            var x = anchorX + rand(-REGION * 0.18, REGION * 0.18);
            var y = anchorY + rand(-REGION * 0.18, REGION * 0.18);

            var neighbours = collectNeighbours(rx, ry);
            var attempts = 0, z = 1;
            while (attempts < 20) {
                var worst = worstOverlap(x, y, w, h, neighbours);
                if (!worst || worst.frac <= overlapMax) { if (worst) z = worst.z + 1; break; }
                var dx = (x + w / 2) - worst.cx, dy = (y + h / 2) - worst.cy;
                var len = Math.hypot(dx, dy) || 1, push = Math.max(w, h) * 0.22;
                x += (dx / len) * push; y += (dy / len) * push;
                attempts++;
            }

            var card = {
                title: img.title || '', src: img.src || '', url: img.url || '#',
                x: x, y: y, w: w, h: h, z: z,
                rot: rand(0, 360), warpX: rand(-7, 7), warpY: rand(-7, 7),
                node: null
            };
            reg.cards.push(card);
            cardCount++;
        }

        function collectNeighbours(rx, ry) {
            var out = [];
            for (var i = -1; i <= 1; i++) for (var j = -1; j <= 1; j++) {
                var reg = regions[rkey(rx + i, ry + j)];
                if (reg) out = out.concat(reg.cards);
            }
            return out;
        }
        function worstOverlap(x, y, w, h, neighbours) {
            var worst = null;
            for (var i = 0; i < neighbours.length; i++) {
                var c = neighbours[i];
                var ox = Math.max(0, Math.min(x + w, c.x + c.w) - Math.max(x, c.x));
                var oy = Math.max(0, Math.min(y + h, c.y + c.h) - Math.max(y, c.y));
                if (ox <= 0 || oy <= 0) continue;
                var frac = (ox * oy) / Math.min(w * h, c.w * c.h);
                if (!worst || frac > worst.frac) worst = { frac: frac, z: c.z, cx: c.x + c.w / 2, cy: c.y + c.h / 2 };
            }
            return worst;
        }

        // ── Tile DOM ─────────────────────────────────────────────────────
        function mount(card) {
            if (card.node) return;
            var a = document.createElement('a');
            a.className = 'om-card';
            a.href = card.url;
            a.style.cssText = 'position:absolute;left:0;top:0;display:block;width:' +
                card.w.toFixed(0) + 'px;z-index:' + card.z + ';will-change:transform;text-decoration:none;' +
                'transform:translate3d(' + card.x.toFixed(1) + 'px,' + card.y.toFixed(1) + 'px,0) rotate(' +
                card.rot.toFixed(2) + 'deg)' + (!ambient && budget.warp ? ' rotateX(' + card.warpX.toFixed(1) +
                'deg) rotateY(' + card.warpY.toFixed(1) + 'deg)' : '') + ';';

            var img = document.createElement('img');
            img.src = card.src; img.alt = card.title;
            img.loading = 'lazy'; img.draggable = false;
            img.className = 'om-img';
            img.style.cssText = 'display:block;width:100%;height:auto;box-shadow:' + shadowFor(card.z) +
                ';background:rgba(127,127,127,.12);';
            img.addEventListener('error', function () { fault('img', card.src); a.style.display = 'none'; });
            a.appendChild(img);
            a.addEventListener('click', function (e) { if (dragMoved) e.preventDefault(); });

            world.appendChild(a);
            card.node = a;
        }
        function unmount(card) {
            if (card.node && card.node.parentNode) card.node.parentNode.removeChild(card.node);
            card.node = null;
        }
        function shadowFor(z) {
            if (!budget.perspective) return '0 1px 3px rgba(0,0,0,.35)';
            var depth = Math.min(z, 12), blur = 4 + depth * 1.6, drop = 2 + depth * 1.1;
            return '0 ' + drop.toFixed(0) + 'px ' + blur.toFixed(0) + 'px rgba(0,0,0,' + (0.28 + depth * 0.02).toFixed(2) + ')';
        }

        // ── Viewport math ────────────────────────────────────────────────
        function visibleWorldRect() {
            var cw = container.clientWidth, ch = container.clientHeight;
            var over = tableScale > 1 && coverageMode ? TABLE_OVERSCAN : WORLD_MARGIN;
            return { x: view.x - over, y: view.y - over,
                     w: cw / view.z + over * 2, h: ch / view.z + over * 2 };
        }
        function viewCenterRegion() {
            var cx = view.x + container.clientWidth / (2 * view.z);
            var cy = view.y + container.clientHeight / (2 * view.z);
            return { rx: Math.floor(cx / REGION), ry: Math.floor(cy / REGION) };
        }

        // Generate every region overlapping rect; returns # newly built.
        function ensureRegionsFor(rect) {
            var built = 0;
            var rx0 = Math.floor(rect.x / REGION) - 1, ry0 = Math.floor(rect.y / REGION) - 1;
            var rx1 = Math.floor((rect.x + rect.w) / REGION) + 1, ry1 = Math.floor((rect.y + rect.h) / REGION) + 1;
            for (var rx = rx0; rx <= rx1; rx++) for (var ry = ry0; ry <= ry1; ry++)
                if (generateRegion(rx, ry)) built++;
            return built;
        }

        // Evict model regions far from the view (bounds RAM — the key fix).
        function evictFarRegions() {
            var ctr = viewCenterRegion();
            for (var key in regions) {
                if (!regions.hasOwnProperty(key)) continue;
                var reg = regions[key];
                if (Math.max(Math.abs(reg.rx - ctr.rx), Math.abs(reg.ry - ctr.ry)) > KEEP_REGIONS) {
                    for (var i = 0; i < reg.cards.length; i++) unmount(reg.cards[i]);
                    cardCount -= reg.cards.length;
                    delete regions[key];
                }
            }
        }

        // Mount/unmount DOM for the visible rect across kept regions only.
        function syncMounted() {
            var rect = visibleWorldRect(), mounted = 0;
            for (var key in regions) {
                if (!regions.hasOwnProperty(key)) continue;
                var cs = regions[key].cards;
                for (var i = 0; i < cs.length; i++) {
                    var c = cs[i];
                    var on = (c.x + c.w > rect.x) && (c.x < rect.x + rect.w) &&
                             (c.y + c.h > rect.y) && (c.y < rect.y + rect.h);
                    if (on && mounted < budget.maxMounted) { mount(c); mounted++; }
                    else if (!on) unmount(c);
                }
            }
        }

        function renderView() {
            world.style.transform = 'scale(' + view.z + ') translate3d(' +
                (-view.x).toFixed(1) + 'px,' + (-view.y).toFixed(1) + 'px,0)';
        }

        // Change-driven update: build frontier, evict, (re)mount. Cheap when still.
        function update() {
            try {
                var built = ensureRegionsFor(visibleWorldRect());
                if (built > 2) flashHourglass();   // gentle catch-up signal (spec §2)
                evictFarRegions();
                syncMounted();
            } catch (e) { fault('update', e); }
        }

        var hgTimer = null;
        function flashHourglass() {
            hourglass.style.display = 'block';
            if (hgTimer) clearTimeout(hgTimer);
            hgTimer = setTimeout(function () { hourglass.style.display = 'none'; }, 320);
        }

        // ── Pan / drag (mouse + touch) ───────────────────────────────────
        var dragging = false, dragMoved = false, lastX = 0, lastY = 0, lastInteract = now();
        function pointerDown(px, py) { if (!panEnabled) return; dragging = true; dragMoved = false; lastX = px; lastY = py; container.style.cursor = 'grabbing'; lastInteract = now(); }
        function pointerMove(px, py) {
            if (!dragging) return;
            var dx = (px - lastX) / view.z, dy = (py - lastY) / view.z;
            if (Math.abs(px - lastX) + Math.abs(py - lastY) > 3) dragMoved = true;
            lastX = px; lastY = py;
            view.x -= dx; view.y -= dy;
            renderView(); update();
            lastInteract = now();
        }
        function pointerUp() { dragging = false; container.style.cursor = 'grab'; lastInteract = now(); }

        function zoomAt(clientX, clientY, factor) {
            if (!panEnabled) return;
            var r = container.getBoundingClientRect();
            var px = clientX - r.left, py = clientY - r.top;
            var wx = view.x + px / view.z, wy = view.y + py / view.z;
            view.z = Math.max(minZoom, Math.min(maxZoom, view.z * factor));
            view.x = wx - px / view.z; view.y = wy - py / view.z;
            renderView(); update();
            lastInteract = now();
        }

        container.addEventListener('wheel', function (e) { e.preventDefault(); zoomAt(e.clientX, e.clientY, e.deltaY < 0 ? 1.12 : 0.89); }, { passive: false });
        container.addEventListener('mousedown', function (e) { e.preventDefault(); pointerDown(e.clientX, e.clientY); });
        window.addEventListener('mousemove', function (e) { pointerMove(e.clientX, e.clientY); });
        window.addEventListener('mouseup', pointerUp);

        var pinchDist = 0;
        container.addEventListener('touchstart', function (e) {
            if (e.touches.length === 1) pointerDown(e.touches[0].clientX, e.touches[0].clientY);
            else if (e.touches.length === 2) pinchDist = touchDist(e);
            lastInteract = now();
        }, { passive: true });
        container.addEventListener('touchmove', function (e) {
            if (e.touches.length === 1) pointerMove(e.touches[0].clientX, e.touches[0].clientY);
            else if (e.touches.length === 2) { e.preventDefault(); var nd = touchDist(e); if (pinchDist) { var m = touchMid(e); zoomAt(m.x, m.y, nd / pinchDist); } pinchDist = nd; }
        }, { passive: false });
        container.addEventListener('touchend', function (e) { if (!e.touches.length) pointerUp(); pinchDist = 0; });
        function touchDist(e) { var a = e.touches[0], b = e.touches[1]; return Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY); }
        function touchMid(e) { var a = e.touches[0], b = e.touches[1]; return { x: (a.clientX + b.clientX) / 2, y: (a.clientY + b.clientY) / 2 }; }

        // ── Hardware-aware watchdog (spec §2) ────────────────────────────
        // Two inputs: server vitals (applyVitals, below) set the STARTING tier;
        // client frame-time is the live guard that ratchets further down.
        var slowStreak = 0, tier = 0;
        function watchdog(dt) {
            if (dt > 40) slowStreak++; else slowStreak = Math.max(0, slowStreak - 1);
            if (slowStreak > 30 && tier < 3) { scaleDown('frame-time'); slowStreak = 0; }
        }
        function scaleDown(reason) {
            tier++;
            if (tier >= 1) { budget.warp = false; }
            if (tier >= 2) { budget.maxMounted = Math.max(40, tableNeed, Math.round(budget.maxMounted * 0.6)); syncMounted(); }
            // The ambient backdrop keeps its sway at every tier (Sean, 18 Dec 2026: on BEATBOX
            // "the wall stops floating ... after a minute"). The sway is one transform on one
            // element; stopping it saved little and left a dead wall for the rest of the visit.
            // The other savings above still apply. The owner's own "no drift" and a visitor who
            // asks for less motion still stop it, as before (budget.drift set at boot).
            if (tier >= 3 && !ambient) { budget.drift = false; }
            fault('watchdog: scaled to tier ' + tier + ' (' + (reason || '') + ')'
                + (tier >= 3 && ambient ? ', the backdrop keeps floating' : ''), null);
        }

        // Server vitals (spec §2) — the dashboard's sys_getloadavg()/memory,
        // emitted in the pool payload's `vitals`. Sets the STARTING tier so a
        // loaded shared host gets a lean engine from frame one; client
        // frame-time then adjusts further down if the device also struggles.
        // (Tiers ratchet down only — same one-way policy as the FPS guard.)
        function applyVitals(v) {
            if (!v) return;
            var load = parseFloat(v.load); if (isNaN(load)) load = 0;
            var ncpu = parseInt(v.ncpu, 10); if (isNaN(ncpu) || ncpu < 1) ncpu = 1;
            var per = load / ncpu;
            var mem = parseFloat(v.mem_used_pct); if (isNaN(mem)) mem = 0;
            var target = 0;
            if (per > 2.0 || mem > 90) target = 2;
            else if (per > 1.0 || mem > 75) target = 1;
            while (tier < target) scaleDown('server-vitals');
        }

        // ── Idle cinematic drift (spec §5) — world transform only ────────
        var driftVX = rand(-0.05, 0.05), driftVY = rand(-0.05, 0.05), driftZ0 = view.z;
        var lastFrame = now(), lastUpd = 0, raf = null, swayed = null;

        function loop(ts) {
            var t = ts || now();
            var dt = t - lastFrame; lastFrame = t;
            try {
                if (document.hidden) { raf = requestAnimationFrame(loop); return; }
                watchdog(dt);
                var idle = ambient || ((now() - lastInteract) > driftDelay && !dragging);

                if (coverageMode) {
                    // Full-coverage backdrop: gentle bounded sway around origin
                    // (always within the field margin) + a slow zoom-IN breath
                    // (never zooms out past the edge). The field is built once and
                    // fully covers the viewport, so NO region (re)generation runs.
                    if (budget.drift && tableScale > 1) {
                        travelTable(t, dt);
                    } else if (budget.drift) {
                        var amp = Math.min(container.clientWidth, container.clientHeight) * 0.05;
                        // Counted up frame by frame, so changing the pace does not jump the view.
                        swayed = swayed === null ? t / driftMs : swayed + dt / driftMs;
                        view.x = Math.sin(swayed) * amp;
                        view.y = Math.cos(swayed / 1.18) * amp;
                        view.z = driftZ0 + (0.5 + 0.5 * Math.sin(swayed / 0.82)) * 0.04;  // 1.00 → 1.04
                        renderView();
                    }
                } else if (budget.drift && idle) {
                    view.x += driftVX * (dt / 16.7);
                    view.y += driftVY * (dt / 16.7);
                    view.z = driftZ0 + Math.sin(t / 9000) * 0.06;
                    if (Math.random() < 0.004) { driftVX = rand(-0.05, 0.05); driftVY = rand(-0.05, 0.05); }
                    renderView();
                    // Drift moves slowly — refresh the mount window ~4x/sec, not every frame.
                    if (t - lastUpd > 250) { update(); lastUpd = t; }
                } else if (!idle) {
                    driftZ0 = view.z;
                }
            } catch (e) { fault('loop', e); }
            raf = requestAnimationFrame(loop);
        }
        function startLoop() { if (!raf) raf = requestAnimationFrame(loop); }

        // ── Chunked, non-blocking initial build (spec §3.1, §6) ──────────
        function build() {
            // ESC-return restores the exact prior view (spec §4.3, set by the
            // 52 PICKUP layer); a plain refresh gets a fresh centred sample.
            var restored = false;
            try {
                if (window.sessionStorage && sessionStorage.getItem('om-restore') === '1') {
                    sessionStorage.removeItem('om-restore');
                    var sv = JSON.parse(sessionStorage.getItem('om-view') || 'null');
                    if (sv && typeof sv.x === 'number') {
                        view.x = sv.x; view.y = sv.y;
                        view.z = Math.max(minZoom, Math.min(maxZoom, sv.z || 1));
                        restored = true;
                    }
                }
            } catch (e) { fault('restore view', e); }
            if (!restored) {
                view.x = -(container.clientWidth / 2);
                view.y = -(container.clientHeight / 2);
            }
            renderView();

            var total = initialCount;
            var ring = Math.max(1, Math.ceil(Math.sqrt(total / clusterSize)));
            var queue = [];
            for (var rx = -ring; rx <= ring; rx++) for (var ry = -ring; ry <= ring; ry++)
                queue.push([rx, ry, Math.max(Math.abs(rx), Math.abs(ry))]);
            queue.sort(function (a, b) { return a[2] - b[2]; });   // spiral out from origin

            function step() {
                var t0 = now();
                while (queue.length && cardCount < total && (now() - t0) < 12) {
                    var rc = queue.shift();
                    generateRegion(rc[0], rc[1]);
                    setProgress(Math.min(total, cardCount), total);
                }
                if (queue.length && cardCount < total) { requestAnimationFrame(step); return; }
                setProgress(total, total);
                syncMounted();
                hideOverlay();
                startLoop();
            }
            requestAnimationFrame(step);
        }

        // ── Ambient backdrop: one-shot FULL COVERAGE (spec: instant-camera) ──
        // Fixed (non-pannable) tabletop that must completely cover the viewport
        // with NO gaps and NO repeats. Each pool image is placed exactly once on
        // a jittered grid sized to the viewport (+ margin for the drift), with
        // each print scaled larger than its cell so neighbours overlap into a
        // solid pile. Few images => big cells => the prints zoom in to still
        // cover. Many images => smaller prints, finer scatter. The loop applies
        // only a gentle bounded sway, so the field never drifts off its edge.
        function buildAmbientCoverage() {
            // reset model
            for (var k in regions) { if (!regions.hasOwnProperty(k)) continue;
                var cz = regions[k].cards; for (var z = 0; z < cz.length; z++) unmount(cz[z]); }
            regions = {}; cardCount = 0; poolIdx = 0;
            view.x = 0; view.y = 0; view.z = 1; driftZ0 = 1;
            renderView();

            var reg = { rx: 0, ry: 0, cards: [] };
            regions['0:0'] = reg;

            var W = container.clientWidth || 1200, H = container.clientHeight || 800;
            var MARGIN = 0.20;                                   // extra field beyond viewport for the sway
            var fieldW = W * (1 + MARGIN * 2), fieldH = H * (1 + MARGIN * 2);
            var ox = -W * MARGIN, oy = -H * MARGIN;              // field origin (view starts at 0,0)

            // Each image once; cap for very large libraries so a backdrop never
            // mounts thousands of nodes (still no repeats — just a subset).
            var M = Math.max(1, Math.min(pool.length, 220));
            var cols = Math.max(1, Math.round(Math.sqrt(M * fieldW / fieldH)));
            var rows = Math.max(1, Math.ceil(M / cols));
            cols = Math.ceil(M / rows);                          // cols*rows >= M, fills the field
            var cellW = fieldW / cols, cellH = fieldH / rows;
            // Print sized well over the cell so rotation + jitter never open a gap.
            var cardW = Math.max(cellW, cellH) * 1.7;
            if (cardScale < 1) {
                // A small library cannot fill the field with small prints. Keep the
                // asked-for size and let the backdrop show through between them.
                cardW = Math.min(cardW, Math.sqrt(fieldW * fieldH / Math.min(pool.length, initialCount)) * 1.7 * cardScale);
            }

            budget.maxMounted = Math.max(budget.maxMounted, M + 4);

            var idx = 0;
            for (var r = 0; r < rows && idx < M; r++) {
                for (var c = 0; c < cols && idx < M; c++) {
                    var img = pool[idx++];                       // each image exactly once
                    var cx = ox + (c + 0.5) * cellW + rand(-cellW * 0.16, cellW * 0.16);
                    var cy = oy + (r + 0.5) * cellH + rand(-cellH * 0.16, cellH * 0.16);
                    var w = cardW * rand(0.94, 1.12);
                    var h = w * rand(0.92, 1.24);
                    var card = {
                        title: img.title || '', src: img.src || '', url: img.url || '#',
                        x: cx - w / 2, y: cy - h / 2, w: w, h: h,
                        z: 1 + ((r * cols + c) % 9),
                        rot: rand(-16, 16), warpX: rand(-5, 5), warpY: rand(-5, 5),
                        wob: rand(7, 12), del: rand(0, 6), node: null
                    };
                    reg.cards.push(card); cardCount++;
                }
            }
            syncMounted();
            hideOverlay();
            startLoop();
        }

        // Prints at two thirds of the size need 2.25 times as many to cover the same field.
        function poolCount() {
            return ambient ? Math.max(initialCount, Math.min(220, Math.round(initialCount / (cardScale * cardScale)))) : initialCount;
        }

        // ── The larger table (data-table above 1) ────────────────────────
        // The September backdrop above is a table one window and a fifth each way, and its
        // sway shows about one screen of it. Owners asked for a much larger table (Sean,
        // 18 Dec 2026). This builder is separate so the September one stays as it was: it
        // lays the same jittered pile over a table tableScale windows each way (plus the same
        // edge margin), and the view then travels across it. Only the prints near the view are
        // in the page at any moment (syncMounted), so the page carries about as many as before.
        var TABLE_MARGIN = 0.10;                                 // of the window, beyond the travel
        var TABLE_MAX = 600;                                     // prints on the whole table
        var tableNeed = 0;                                       // prints one view of the table needs
        var TABLE_OVERSCAN = 200;                                // px put in ahead of the moving view
        var tableBuilt = null;                                   // the window and field the table was laid for
        // The September table is 1.4 windows each way; this one is tableScale + 0.2. The same
        // density of prints over the larger area, up to TABLE_MAX.
        function tableAreaRatio() {
            var side = tableScale + TABLE_MARGIN * 2;
            return (side * side) / (1.4 * 1.4);
        }
        function tableCount() {
            return Math.min(TABLE_MAX, Math.round(poolCount() * tableAreaRatio()));
        }
        function buildLargeTable() {
            for (var k in regions) { if (!regions.hasOwnProperty(k)) continue;
                var cz = regions[k].cards; for (var z = 0; z < cz.length; z++) unmount(cz[z]); }
            regions = {}; cardCount = 0; poolIdx = 0;
            view.x = 0; view.y = 0; view.z = 1; driftZ0 = 1; swayed = null;
            renderView();

            var reg = { rx: 0, ry: 0, cards: [] };
            regions['0:0'] = reg;

            var W = container.clientWidth || 1200, H = container.clientHeight || 800;
            var fieldW = W * (tableScale + TABLE_MARGIN * 2), fieldH = H * (tableScale + TABLE_MARGIN * 2);
            var ox = -(fieldW - W) / 2, oy = -(fieldH - H) / 2;  // the view starts in the middle

            // The September print size, worked out exactly as its builder does for its own table,
            // so the prints look the same. Then the same density over this table; if the library
            // or TABLE_MAX gives fewer prints than that, they grow to keep the table covered.
            var pW = W * 1.4, pH = H * 1.4, pM = Math.max(1, Math.min(pool.length, 220));
            var pCols = Math.max(1, Math.round(Math.sqrt(pM * pW / pH)));
            var pRows = Math.max(1, Math.ceil(pM / pCols));
            pCols = Math.ceil(pM / pRows);
            var septemberW = Math.max(pW / pCols, pH / pRows) * 1.7;
            if (cardScale < 1) {
                septemberW = Math.min(septemberW, Math.sqrt(pW * pH / Math.min(pool.length, initialCount)) * 1.7 * cardScale);
            }
            var wanted = Math.round(pM * tableAreaRatio());
            var M = Math.max(1, Math.min(pool.length, TABLE_MAX, wanted));
            var cols = Math.max(1, Math.round(Math.sqrt(M * fieldW / fieldH)));
            var rows = Math.max(1, Math.ceil(M / cols));
            cols = Math.ceil(M / rows);
            var cellW = fieldW / cols, cellH = fieldH / rows;
            var cardW = septemberW * Math.sqrt(Math.max(1, wanted / M));
            // Enough for every print that can touch the engine's own view rectangle (the window
            // plus WORLD_MARGIN, and a print's width around it), with half again for the uneven
            // pile. Too few and prints the view needs are never put in: the table shows gaps.
            // The watchdog's savings never take it below this (scaleDown).
            tableBuilt = { W: W, H: H, fieldW: fieldW, fieldH: fieldH, M: M, cardW: cardW };
            sizeTableNeed();

            var idx = 0;
            for (var r = 0; r < rows && idx < M; r++) {
                for (var c = 0; c < cols && idx < M; c++) {
                    var img = pool[idx++];
                    var cx = ox + (c + 0.5) * cellW + rand(-cellW * 0.16, cellW * 0.16);
                    var cy = oy + (r + 0.5) * cellH + rand(-cellH * 0.16, cellH * 0.16);
                    var w = cardW * rand(0.94, 1.12);
                    var h = w * rand(0.92, 1.24);
                    reg.cards.push({
                        title: img.title || '', src: img.src || '', url: img.url || '#',
                        x: cx - w / 2, y: cy - h / 2, w: w, h: h,
                        z: 1 + ((r * cols + c) % 9),
                        rot: rand(-16, 16), warpX: rand(-5, 5), warpY: rand(-5, 5),
                        wob: rand(7, 12), del: rand(0, 6), node: null
                    });
                    cardCount++;
                }
            }
            syncMounted();
            hideOverlay();
            startLoop();
        }
        // The view's path over the larger table: the same two slow waves as the September sway,
        // stretched to the table's edges. The pace is the owner's float speed, slowed by the
        // square root of the longer distance, so it travels the table without rushing.
        // The prints near the view are put in and taken out four times a second.
        // Enough mounted prints for every print that can touch the view rectangle at the
        // window's CURRENT size; called after a build and again when the window grows.
        function sizeTableNeed() {
            if (!tableBuilt) return;
            var b = tableBuilt, reach = visibleWorldRect();
            tableNeed = Math.ceil(b.M * Math.min(1, (reach.w + 2 * b.cardW) * (reach.h + 2 * b.cardW) / (b.fieldW * b.fieldH)) * 1.5) + 20;
            budget.maxMounted = Math.max(budget.maxMounted, Math.min(b.M, tableNeed));
        }
        // The travel is measured on the field that was BUILT, not on the window alone, so a
        // window that has grown since (maximised) never carries the view past the table's
        // edge (Codex review of 3d703054). The field runs from -(fieldW - builtW)/2 to
        // (fieldW + builtW)/2; the window, wherever it is, must stay inside that, keeping the
        // built margin at the edges.
        function travelTable(t, dt) {
            var W = container.clientWidth, H = container.clientHeight;
            var b = tableBuilt || { W: W, H: H, fieldW: W * tableScale, fieldH: H * tableScale };
            var ax = Math.max(0, (b.fieldW - W) / 2 - b.W * TABLE_MARGIN);
            var ay = Math.max(0, (b.fieldH - H) / 2 - b.H * TABLE_MARGIN);
            var cx = (b.W - W) / 2, cy = (b.H - H) / 2;          // the middle of the field, for this window
            var slow = Math.sqrt(Math.max(1, Math.max(ax, ay) / (Math.min(W, H) * 0.05)));
            swayed = swayed === null ? t / (driftMs * slow) : swayed + dt / (driftMs * slow);
            view.x = cx + Math.sin(swayed) * ax;
            view.y = cy + Math.cos(swayed / 1.18) * ay;
            view.z = driftZ0 + (0.5 + 0.5 * Math.sin(swayed / 0.82)) * 0.04;
            renderView();
            if (t - lastUpd > 250) { syncMounted(); lastUpd = t; }
        }
        // When the window changes: more prints may now be in view, so the cap grows with it;
        // and a window too big for the built field gets the table laid again for its size.
        var tableResizeTimer = null;
        window.addEventListener('resize', function () {
            if (!(tableScale > 1 && coverageMode && tableBuilt)) return;
            if (tableResizeTimer) clearTimeout(tableResizeTimer);
            tableResizeTimer = setTimeout(function () {
                try {
                    var W = container.clientWidth, H = container.clientHeight, b = tableBuilt;
                    var fits = (b.fieldW - W) / 2 >= b.W * TABLE_MARGIN && (b.fieldH - H) / 2 >= b.H * TABLE_MARGIN;
                    if (fits) {
                        // A wall that is not moving (the owner's "no drift", or less motion
                        // asked for) is centred on the table for the new window, the way the
                        // moving one already is; it stays still (Codex re-review of 1417020d).
                        if (!budget.drift) {
                            view.x = (b.W - W) / 2; view.y = (b.H - H) / 2;
                            renderView();
                        }
                        sizeTableNeed(); syncMounted();
                    } else { buildLargeTable(); }
                } catch (e) { fault('table resize', e); }
            }, 300);
        });

        // The owner's own image among the photographs: about 1 print in wallEvery, and at least
        // one. A random place in each run of that many, so it never settles into a column.
        function withWallImage(images) {
            if (!wallImage || !images.length) return images;
            var own = { title: '', src: wallImage, url: '#' }, out = [], run = wallEvery - 1;
            for (var i = 0; i < images.length; i += run) {
                var part = images.slice(i, i + run);
                if (part.length === run || i === 0) part.splice(Math.floor(Math.random() * (part.length + 1)), 0, own);
                out = out.concat(part);
            }
            return out;
        }

        // ── Slow recycling (SS-2065) ─────────────────────────────────────
        // The backdrop shows at most 220 prints, fixed for the visit. With recycling on, one
        // print at a time fades to a photograph not shown yet, from a second, larger sample
        // fetched once. The number on screen, and so the page's weight at any moment and
        // the music lights' work, stay the same; over a visit far more of the library is
        // seen. A print being swapped carries data-swapping, which the music lights never
        // light, and a print the lights are using is never swapped.
        var reserve = [];
        var recycleTimer = null;
        var SWAP_FADE_MS = 700;
        var SWAP_LOAD_MS = 15000;   // a photograph that has not loaded by then is given up on
        // One swap at a time. A print is marked data-swapping from the moment it is chosen,
        // through its photograph loading, until the new photograph has finished fading in,
        // so the music lights never light it at any point of the swap. recycleGen changes
        // on every reshuffle: a callback from an older wall only releases its mark.
        var swapBusy = false;
        var recycleGen = 0;
        // The larger sample is asked for ONCE per page load. A reshuffle, or a new print size,
        // reuses it. If that one request fails, recycling quietly stays off for the visit.
        var reserveRequest = null;
        function stopRecycle() {
            if (recycleTimer) { clearInterval(recycleTimer); recycleTimer = null; }
            recycleGen++;
            swapBusy = false;
        }
        function startRecycle() {
            stopRecycle();
            if (!recycleOn) return;
            var gen = recycleGen;
            var shown = {};
            var cards = (regions['0:0'] && regions['0:0'].cards) || [];
            for (var i = 0; i < cards.length; i++) shown[cards[i].src] = true;
            if (!reserveRequest) reserveRequest = fetchPool(600);
            reserveRequest.then(function (payload) {
                if (gen !== recycleGen) return;
                var imgs = (payload && payload.images) || [];
                reserve = imgs.filter(function (img) { return img && img.src && !shown[img.src]; });
                for (var j = reserve.length - 1; j > 0; j--) {          // shuffle
                    var k = Math.floor(Math.random() * (j + 1)), t = reserve[j]; reserve[j] = reserve[k]; reserve[k] = t;
                }
                if (reserve.length && !recycleTimer) recycleTimer = setInterval(swapOne, recycleMs);
            }).catch(function (e) { fault('recycle pool', e); });
        }
        function swapOne() {
            if (swapBusy || document.hidden || !reserve.length) return;
            var cards = ((regions['0:0'] && regions['0:0'].cards) || []).filter(function (c) {
                return c.node && c.src !== wallImage && !c.node.hasAttribute('data-swapping')
                    && !c.node.classList.contains('bb-hit');
            });
            if (!cards.length) return;
            var card = cards[Math.floor(Math.random() * cards.length)];
            var node = card.node, img = node.querySelector('img');
            if (!img) return;
            var next = reserve.shift();
            var gen = recycleGen;
            var finished = false;
            swapBusy = true;
            node.setAttribute('data-swapping', '');
            // Ends the swap exactly once: releases the print and, if this wall is still the
            // current one, lets the next swap start.
            var finish = function () {
                if (finished) return;
                finished = true;
                clearTimeout(giveUp);
                node.removeAttribute('data-swapping');
                if (gen === recycleGen) swapBusy = false;
            };
            var current = function () { return gen === recycleGen && card.node === node; };
            var probe = new Image();
            var giveUp = setTimeout(function () {
                probe.onload = probe.onerror = null;
                if (gen === recycleGen) reserve.push(next);
                finish();
            }, SWAP_LOAD_MS);
            probe.onload = function () {
                if (finished) return;
                clearTimeout(giveUp);
                if (!current() || node.classList.contains('bb-hit')) {
                    if (gen === recycleGen) reserve.push(next);
                    finish();
                    return;
                }
                // The fade is an animation, not a style: it leaves the skin's own transitions
                // on the print (the music lights use them) untouched.
                var fade = function (from, to, done) {
                    if (!img.animate) { done(); return; }
                    var a = img.animate([{ opacity: from }, { opacity: to }], { duration: SWAP_FADE_MS, easing: 'ease', fill: 'forwards' });
                    var once = function () { a.onfinish = a.oncancel = null; done(a); };   // finish or cancel, never both
                    a.onfinish = once;
                    a.oncancel = once;
                };
                fade(1, 0, function (out) {
                    if (!current()) { if (out) out.cancel(); finish(); return; }
                    reserve.push({ title: card.title, src: card.src, url: card.url });   // it comes round again later
                    card.title = next.title || ''; card.src = next.src; card.url = next.url || '#';
                    img.src = card.src; img.alt = card.title; node.href = card.url;
                    fade(0, 1, function (back) {
                        if (out) out.cancel();
                        if (back) back.cancel();
                        finish();
                    });
                });
            };
            probe.onerror = function () {
                if (finished) return;
                fault('recycle img', next.src);
                finish();
            };
            probe.src = next.src;
        }

        function reshuffle() {
            for (var key in regions) { if (!regions.hasOwnProperty(key)) continue; var cs = regions[key].cards; for (var i = 0; i < cs.length; i++) unmount(cs[i]); }
            regions = {}; cardCount = 0; poolIdx = 0;
            overlay.style.opacity = '1'; if (!overlay.parentNode) container.appendChild(overlay);
            setProgress(0, initialCount);
            fetchPool(tableScale > 1 && ambient ? tableCount() : poolCount()).then(function (payload) {
                var imgs = payload && payload.images;
                pool = (imgs && imgs.length) ? withWallImage(imgs) : pool;
                applyVitals(payload && payload.vitals);
                if (ambient) { coverageMode = true; if (tableScale > 1) buildLargeTable(); else buildAmbientCoverage(); startRecycle(); } else { build(); }
            }).catch(function (e) { fault('reshuffle', e); });
        }
        var reBtn = document.querySelector('[data-mayhem-reshuffle]');
        if (reBtn) reBtn.addEventListener('click', function (e) { e.preventDefault(); reshuffle(); });

        // ── Public API (consumed by the 52 PICKUP layer for ESC return) ──
        try {
            window.OrganizedMayhem = window.OrganizedMayhem || {};
            window.OrganizedMayhem.getView = function () { return { x: view.x, y: view.y, z: view.z }; };
            window.OrganizedMayhem.setView = function (v) {
                if (!v) return;
                if (typeof v.x === 'number') view.x = v.x;
                if (typeof v.y === 'number') view.y = v.y;
                if (typeof v.z === 'number') view.z = Math.max(minZoom, Math.min(maxZoom, v.z));
                renderView(); update();
            };
            window.OrganizedMayhem.reshuffle = function () { reshuffle(); };
            // Change the sway pace or the print size after loading. Same limits as the attributes.
            window.OrganizedMayhem.setOptions = function (o) {
                o = o || {};
                driftMs = clampInt(o.driftMs, 1500, 30000, driftMs);
                var size = clampFloat(o.cardScale, 0.4, 1, cardScale);
                if (size === cardScale) return;
                cardScale = size;
                reshuffle();
            };
        } catch (e) { fault('expose api', e); }

        // ── Go ───────────────────────────────────────────────────────────
        setProgress(0, initialCount);
        fetchPool(tableScale > 1 && ambient ? tableCount() : poolCount()).then(function (payload) {
            pool = withWallImage((payload && payload.images) || []);
            if (!pool.length) { fault('empty pool', null); hideOverlay(); return; }
            applyVitals(payload && payload.vitals);
            if (ambient) { coverageMode = true; if (tableScale > 1) buildLargeTable(); else buildAmbientCoverage(); startRecycle(); } else { build(); }
        }).catch(function (e) { fault('init', e); hideOverlay(); });
    }

    // ── Pure helpers (module scope) ──────────────────────────────────────
    function now() { return (window.performance && performance.now) ? performance.now() : Date.now(); }
    function clampInt(v, lo, hi, def) { var n = parseInt(v, 10); if (isNaN(n)) return def; return Math.max(lo, Math.min(hi, n)); }
    function clampFloat(v, lo, hi, def) { var n = parseFloat(v); if (isNaN(n)) return def; return Math.max(lo, Math.min(hi, n)); }
    function injectCssOnce() {
        if (document.getElementById('om-keyframes')) return;
        var s = document.createElement('style');
        s.id = 'om-keyframes';
        s.textContent =
            '@keyframes om-flip{0%{transform:rotate(0)}50%{transform:rotate(180deg)}100%{transform:rotate(360deg)}}' +
            '.om-world{transform-style:preserve-3d}.om-card{perspective:900px}';
        document.head.appendChild(s);
    }

})();
// ===== SNAPSMACK EOF =====
