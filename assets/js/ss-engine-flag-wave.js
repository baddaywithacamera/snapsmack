/**
 * SNAPSMACK — Flag Wave Engine
 * ss-engine-flag-wave.js
 *
 * Full-viewport waving-flag background. Built for PARADE's pride flags, but
 * DATA-DRIVEN so any skin can fly any flag (e.g. a Canada Day skin). One engine,
 * every flag — selected by data attributes; no inline JS lives in a skin.
 *
 * Technique (SS-2067, to Muse's spec in room 18611 / 18931): a mesh cloth.
 * The flat flag is painted once to an offscreen canvas. Every frame a grid of
 * points is given a height by travelling folds that grow from zero at the
 * hoist (pinned) toward the fly. Each row and each column is then laid out by
 * its true length, so the cloth pulls in where it folds and the stripes
 * compress in the folds (foreshortening). Each mesh cell is drawn from the
 * flat flag through its own transform and shaded by its surface normal against
 * one light. The flag is sized once, slightly larger than the window, and
 * never stretched per slice (no overscan stretch). The wind breathes on a
 * gust built from two incommensurate rhythms, so it never repeats exactly.
 *
 * Reduced motion: one still frame of the folded cloth, no animation.
 * A hidden tab draws nothing. A frame-time watchdog coarsens the mesh before
 * the frame rate drops.
 *
 * The 0.7.x travelling-sine slice renderer this replaces drew the flag as
 * vertical slices shifted up and down, with a painted shading band and a
 * vertical overscan stretch; it read flat (SS-2067).
 *
 * MARKUP CONTRACT — mount on a container carrying [data-flag-wave]:
 *   data-flag        built-in: rainbow | bi | trans | canada                  [rainbow]
 *   data-stripes     custom flag as JSON [["#hex",weight], …] (overrides data-flag)
 *   data-orientation stripe direction for custom flags: h | v                       [h]
 *   data-emblem      optional centre emblem image URL (drawn into the flag)
 *   data-speed       wind speed 1–100 (slow drift → active flap)                   [30]
 *   data-amplitude   wind strength 1–100                                           [40]
 *   data-opacity     background opacity 0–100                                     [100]
 * The skin makes the container full-viewport + z-index below all content.
 *
 * Faults fail silently on the public UI; diagnostics go to the console only.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


(function () {
    'use strict';

    var host = document.querySelector('[data-flag-wave]');
    if (!host) return;

    function fault(where, err) {
        try { if (window.console && console.error) console.error('[flag-wave] ' + where, err); } catch (e) {}
    }

    // Built-in flag registry. weight = relative stripe size. (Bi = 40/20/40.)
    var FLAGS = {
        rainbow: { o: 'h', stripes: [['#E40303', 1], ['#FF8C00', 1], ['#FFED00', 1], ['#008026', 1], ['#004DFF', 1], ['#750787', 1]] },
        bi:      { o: 'h', stripes: [['#D60270', 2], ['#9B4F96', 1], ['#0038A8', 2]] },
        trans:   { o: 'h', stripes: [['#55CDFC', 1], ['#F7A8B8', 1], ['#FFFFFF', 1], ['#F7A8B8', 1], ['#55CDFC', 1]] },
        canada:  { o: 'v', stripes: [['#FF0000', 1], ['#FFFFFF', 2], ['#FF0000', 1]], emblem: '' }
    };

    // Mesh sizes, finest first. The watchdog steps down this list.
    // Folds run mostly down the flag, so the columns are the finer ones.
    var MESHES = [[72, 15], [56, 12], [42, 10], [30, 9]];
    // One light, well to the left and a little above. The folds run down the
    // flag, so a light from the side is what models them.
    var LIGHT = norm3(-0.62, -0.30, 0.72);
    // How much of the light the cloth loses lying flat, and at most in a fold.
    // Flat cloth gives up a little so the side of a fold that faces the light
    // can be brighter than it: on a white stripe nothing else could show.
    var FLAT_SHADE = 0.09, DEEP_SHADE = 0.62;
    // The cloth is seen a little from below and to one side: a point that
    // stands out of the flag by z moves on screen by z times these. This is
    // what makes the stripes themselves wave.
    var VIEW_X = 0.18, VIEW_Y = 0.85;

    try { boot(); } catch (e) { fault('boot', e); }

    function boot() {
        var d = host.dataset;

        // ── Resolve the flag definition ──────────────────────────────────
        var flag = FLAGS[(d.flag || 'rainbow')] || FLAGS.rainbow;
        var stripes = flag.stripes;
        var orient  = flag.o || 'h';
        if (d.stripes) {
            try {
                var custom = JSON.parse(d.stripes);
                if (Array.isArray(custom) && custom.length) {
                    // Skin manifests historically publish a simple array of
                    // colour strings.  The shared engine also accepts weighted
                    // [colour, weight] pairs, but must not treat a string as an
                    // array of characters ("#5bcffb" became colour "#").
                    stripes = custom.map(function (s) {
                        return Array.isArray(s)
                            ? [String(s[0]), Math.max(0.01, +s[1] || 1)]
                            : [String(s), 1];
                    });
                    orient  = (d.orientation === 'v') ? 'v' : 'h';
                }
            } catch (e) { fault('parse data-stripes', e); }
        }
        var emblemUrl = d.emblem || flag.emblem || '';

        var prefersReduced = window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        // ── Config (same controls as before) ─────────────────────────────
        var speedCfg = clamp(+d.speed, 1, 100, 30);
        var ampCfg   = clamp(+d.amplitude, 1, 100, 40);
        var opacity  = clamp(+d.opacity, 0, 100, 100) / 100;

        var omega   = 0.00032 * speedCfg;          // fold travel, radians per ms
        var ampFrac = (ampCfg / 100) * 0.20;       // fold depth as a fraction of H

        // ── Canvas ───────────────────────────────────────────────────────
        var canvas = document.createElement('canvas');
        canvas.className = 'flag-wave-canvas';
        canvas.style.cssText = 'display:block;width:100%;height:100%;';
        canvas.style.opacity = String(opacity);
        host.appendChild(canvas);
        var ctx = canvas.getContext('2d');

        var off = document.createElement('canvas');   // the flat flag
        var offctx = off.getContext('2d');
        var lit = document.createElement('canvas');   // the flag with this frame's light on it
        var litctx = lit.getContext('2d');

        // The cloth is drawn at one canvas pixel per CSS pixel on every screen.
        // It is a soft background behind the content, and at double density
        // the mesh cost four times as much and fell to 24 fps (SS-2067).
        var W = 0, H = 0, dpr = 1;
        var emblemImg = null;
        var meshStep = 0, C = MESHES[0][0], R = MESHES[0][1];

        // Cloth geometry, set by sizeToHost(): the flag's rest size (FW x FH),
        // where it hangs (hoist at FX, centre line at FCY), fold length, depth.
        var FW = 0, FH = 0, FX = 0, FCY = 0, lambda = 0, depth = 0, viewY = VIEW_Y;
        var xs = null, ys = null, zs = null;        // per-vertex position + height

        function sizeToHost() {
            W = host.clientWidth || window.innerWidth;
            H = host.clientHeight || window.innerHeight;
            canvas.width  = Math.max(1, Math.round(W * dpr));
            canvas.height = Math.max(1, Math.round(H * dpr));

            lambda = Math.max(240, W / 2.7);
            // Fold depth from the Amplitude control, held below the slope at
            // which the cloth would fold back on itself (cos >= ~0.9), so the
            // pulled-in flag still covers the window.
            var harmonic = 1.55;                       // peak of the summed folds
            var maxDepth = 0.78 * lambda / (2 * Math.PI * harmonic);
            depth = Math.min(ampFrac * H, maxDepth);
            // Past the fold-back limit the Amplitude control still works: it
            // leans the cloth further to the eye, so the stripes wave higher
            // without the folds turning back on themselves.
            viewY = VIEW_Y * Math.max(1, Math.min(3, (ampFrac * H) / (maxDepth || 1)));

            // Rest size: a little larger than the window so the folds' pull
            // and lean never show an edge. The hoist sits just off the left edge.
            // Margins come from the folds' true peak (depth * harmonic): the
            // fly end pulls in by up to ~20% at full wind, and the lean moves
            // the top and bottom rows by up to peak * VIEW_Y.
            var peak = depth * harmonic;
            FX  = -2;
            FW  = (W + 4) * 1.24 + peak * VIEW_X;
            FH  = (H + 4) * 1.12 + peak * viewY * 2;
            FCY = H / 2;
            buildFlag();
            allocMesh();
        }

        // Shading lives in a tiny image, one pixel per mesh point. Each frame it
        // is laid over the flat flag in one smooth pass (in the flag's own
        // space, where the mesh points sit on a regular grid), and the cells
        // are cut from that lit copy. The cells are opaque and overlap by a
        // pixel, so no seam can show; translucent shading drawn cell by cell
        // always left a line where neighbours met.
        var shade = document.createElement('canvas'), shadectx = shade.getContext('2d'), shadeImg = null;

        function allocMesh() {
            var n = (C + 1) * (R + 1);
            xs = new Float32Array(n); ys = new Float32Array(n); zs = new Float32Array(n);
            shade.width = C + 1; shade.height = R + 1;
            shadeImg = shadectx.createImageData(C + 1, R + 1);
        }

        // Paint the flat flag (stripes + optional emblem) to the offscreen, at
        // the cloth's rest size.
        function buildFlag() {
            off.width  = lit.width  = Math.max(1, Math.round(FW * dpr));
            off.height = lit.height = Math.max(1, Math.round(FH * dpr));
            offctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            offctx.clearRect(0, 0, FW, FH);

            var total = 0, i;
            for (i = 0; i < stripes.length; i++) total += stripes[i][1];
            var pos = 0;
            for (i = 0; i < stripes.length; i++) {
                offctx.fillStyle = stripes[i][0];
                var frac = stripes[i][1] / total;
                if (orient === 'v') {
                    var bw = frac * FW;
                    offctx.fillRect(Math.round(pos), 0, Math.ceil(bw) + 1, FH);
                    pos += bw;
                } else {
                    var bh = frac * FH;
                    offctx.fillRect(0, Math.round(pos), FW, Math.ceil(bh) + 1);
                    pos += bh;
                }
            }

            if (emblemImg) {
                var s = Math.min(FW, FH) * 0.38;
                var iw = emblemImg.naturalWidth || s, ih = emblemImg.naturalHeight || s;
                var scale = s / Math.max(iw, ih);
                var ew = iw * scale, eh = ih * scale;
                try { offctx.drawImage(emblemImg, (FW - ew) / 2, (FH - eh) / 2, ew, eh); } catch (e) { fault('emblem draw', e); }
            }
        }

        if (emblemUrl) {
            emblemImg = new Image();
            emblemImg.onload = function () { buildFlag(); if (prefersReduced) still(); };
            emblemImg.onerror = function () { fault('emblem load', emblemUrl); emblemImg = null; };
            emblemImg.src = emblemUrl;
        }

        // ── The cloth ────────────────────────────────────────────────────
        // Height of the cloth at rest position (px along the fly, py down the
        // hoist), for fold phase ph and gust g. Folds lean a little so they are
        // not perfectly vertical, and grow from nothing at the pinned hoist.
        function height(px, py, ph, g) {
            var u = px / FW;
            // The folds start close to the hoist: most of the flag is folded, not
            // only its far end.
            var env = (1 - Math.exp(-4.2 * u)) * (0.72 + 0.28 * g);
            var a = (px / lambda) * 2 * Math.PI - ph + (py / FH) * 1.1;
            var b = (px / lambda) * 2 * Math.PI * 1.83 - ph * 1.37 + (py / FH) * 2.3 + 0.8;
            var c = (px / lambda) * 2 * Math.PI * 0.51 - ph * 0.61 - (py / FH) * 0.7 + 2.1;
            return depth * env * (Math.sin(a) + 0.38 * Math.sin(b) + 0.17 * Math.sin(c));
        }

        // Lay the mesh out. Each row is walked from the hoist by the true
        // length of each step, and each column from the centre line out, so
        // the cloth pulls in where it folds (that is the foreshortening that
        // compresses the stripes).
        function layout(ph, g) {
            var dx = FW / C, dy = FH / R, i, j, k;
            for (j = 0; j <= R; j++) {
                var py = j * dy;
                for (i = 0; i <= C; i++) zs[j * (C + 1) + i] = height(i * dx, py, ph, g);
            }
            for (j = 0; j <= R; j++) {
                var x = FX, row = j * (C + 1);
                xs[row] = FX;                                  // the hoist is pinned
                for (i = 1; i <= C; i++) {
                    var sz = (zs[row + i] - zs[row + i - 1]) / dx;
                    x += dx / Math.sqrt(1 + sz * sz);
                    xs[row + i] = x;
                }
            }
            // The middle row hangs at its rest place, measured from the centre,
            // so a mesh with an odd number of rows (or the watchdog changing
            // the mesh) never moves the flag.
            var mid = Math.round(R / 2), midY = FCY + (mid - R / 2) * dy;
            for (i = 0; i <= C; i++) {
                ys[mid * (C + 1) + i] = midY;
                for (j = mid + 1; j <= R; j++) {
                    k = j * (C + 1) + i;
                    var sd = (zs[k] - zs[k - C - 1]) / dy;
                    ys[k] = ys[k - C - 1] + dy / Math.sqrt(1 + sd * sd);
                }
                for (j = mid - 1; j >= 0; j--) {
                    k = j * (C + 1) + i;
                    var su = (zs[k + C + 1] - zs[k]) / dy;
                    ys[k] = ys[k + C + 1] - dy / Math.sqrt(1 + su * su);
                }
            }
            for (k = 0; k < zs.length; k++) {
                if (xs[k] !== FX) xs[k] += zs[k] * VIEW_X;    // the hoist stays pinned
                ys[k] += zs[k] * viewY;
            }
            // The outer ring of points never comes inside the window, so no
            // edge can show the page behind. Only that ring of cells, which
            // lies off-screen or nearly so, gives a little; nothing visible
            // is stretched.
            for (i = 0; i <= C; i++) {
                if (ys[i] > -1) ys[i] = -1;
                k = R * (C + 1) + i;
                if (ys[k] < H + 1) ys[k] = H + 1;
            }
            for (j = 0; j <= R; j++) {
                k = j * (C + 1) + C;
                if (xs[k] < W + 1) xs[k] = W + 1;
            }
        }

        // Light each mesh point by its surface normal against one light, into
        // the shading image: a dark veil that is thin where the cloth turns to
        // the light and deep where it turns away or lies in the bottom of a
        // fold, and a white sheen only on the crests that face the light most.
        function lightPoints() {
            var sw = FW / C, sh = FH / R, flat = LIGHT[2], px = shadeImg.data, i, j;
            for (j = 0; j <= R; j++) {
                for (i = 0; i <= C; i++) {
                    var k = j * (C + 1) + i;
                    var l = i > 0 ? k - 1 : k, r = i < C ? k + 1 : k;
                    var u = j > 0 ? k - C - 1 : k, dn = j < R ? k + C + 1 : k;
                    var gx = (zs[r] - zs[l]) / (sw * ((r - l) || 1));
                    var gy = (zs[dn] - zs[u]) / (sh * (((dn - u) / (C + 1)) || 1));
                    var lit = (-gx * LIGHT[0] - gy * LIGHT[1] + LIGHT[2]) / Math.sqrt(gx * gx + gy * gy + 1) - flat;
                    // The bottom of a fold sees less of the sky than its crest.
                    var low = Math.max(0, -zs[k] / (depth * 1.55 || 1));
                    var dark = FLAT_SHADE - lit * (lit > 0 ? 0.9 : 1.55) + low * 0.16;
                    var o = k * 4;
                    if (dark >= 0) {
                        px[o] = 14; px[o + 1] = 8; px[o + 2] = 34;
                        px[o + 3] = Math.round(255 * DEEP_SHADE * (1 - Math.exp(-dark / DEEP_SHADE)));
                    } else {
                        px[o] = px[o + 1] = px[o + 2] = 255;
                        px[o + 3] = Math.round(255 * Math.min(0.34, -dark * 1.6));
                    }
                }
            }
            shadectx.putImageData(shadeImg, 0, 0);
        }

        // Light the flat flag, then draw every cell of it through the transform
        // that takes its rest rectangle to its laid-out corners.
        function draw() {
            lightPoints();
            litctx.globalCompositeOperation = 'copy';
            litctx.drawImage(off, 0, 0);
            litctx.globalCompositeOperation = 'source-over';
            litctx.imageSmoothingEnabled = true;
            // Pixel centres of the shading image sit on the mesh points, so the
            // half-pixel inset maps point (i, j) exactly onto the flag at
            // (i * FW / C, j * FH / R) and blends smoothly between them.
            litctx.drawImage(shade, 0.5, 0.5, C, R, 0, 0, lit.width, lit.height);

            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            ctx.imageSmoothingEnabled = true;
            var sw = FW / C, sh = FH / R, i, j;
            for (j = 0; j < R; j++) {
                for (i = 0; i < C; i++) {
                    // A cell is drawn as two parallelograms, one from each of two
                    // opposite corners. Each covers its own half of the cell
                    // exactly, so the pair covers the whole cell however the
                    // cloth shears; one parallelogram alone left slivers open
                    // at full wind. One source pixel of overlap hides seams.
                    var k = j * (C + 1) + i;
                    var x00 = xs[k], y00 = ys[k], x10 = xs[k + 1], y10 = ys[k + 1];
                    var x01 = xs[k + C + 1], y01 = ys[k + C + 1], x11 = xs[k + C + 2], y11 = ys[k + C + 2];
                    var srcX = i * sw * dpr, srcY = j * sh * dpr, srcW = (sw + 1) * dpr, srcH = (sh + 1) * dpr;
                    ctx.setTransform(dpr * (x10 - x00) / sw, dpr * (y10 - y00) / sw,
                                     dpr * (x01 - x00) / sh, dpr * (y01 - y00) / sh, dpr * x00, dpr * y00);
                    ctx.drawImage(lit, srcX, srcY, srcW, srcH, 0, 0, sw + 1, sh + 1);
                    ctx.setTransform(dpr * (x11 - x01) / sw, dpr * (y11 - y01) / sw,
                                     dpr * (x11 - x10) / sh, dpr * (y11 - y10) / sh,
                                     dpr * (x01 + x10 - x11), dpr * (y01 + y10 - y11));
                    ctx.drawImage(lit, srcX, srcY, srcW, srcH, 0, 0, sw + 1, sh + 1);
                }
            }
            ctx.setTransform(1, 0, 0, 1, 0, 0);
        }

        // ── Wind ─────────────────────────────────────────────────────────
        // A gust that breathes: two rhythms whose ratio is the golden ratio,
        // so the pattern never repeats. It deepens the folds and moves them on
        // a little faster; the phase is integrated so a change of speed never
        // jumps the cloth.
        var phase = 1.3;
        function gust(t) {
            var s = t / 1000;
            return 0.5 + 0.5 * (0.62 * Math.sin(s * 0.23) + 0.38 * Math.sin(s * 0.23 * 1.618034 + 1.7));
        }

        function still() {
            try { layout(1.3, 0.8); draw(); } catch (e) { fault('still', e); }
        }

        // ── Loop + watchdog ──────────────────────────────────────────────
        var lastFrame = now(), slowStreak = 0;

        function frame(ts) {
            var t = ts || now();
            var dt = Math.min(100, t - lastFrame); lastFrame = t;
            try {
                if (!document.hidden) {
                    var g = gust(t);
                    phase += omega * dt * (0.75 + 0.5 * g);
                    var a = now();
                    layout(phase, g);
                    draw();
                    // Coarsen the mesh when frames run long, before the frame
                    // rate has to drop.
                    var spent = now() - a;
                    if (spent > 9 || dt > 24) { slowStreak++; } else { slowStreak = Math.max(0, slowStreak - 1); }
                    if (slowStreak > 30 && meshStep < MESHES.length - 1) {
                        meshStep++; C = MESHES[meshStep][0]; R = MESHES[meshStep][1];
                        allocMesh(); slowStreak = 0;
                    }
                }
            } catch (e) { fault('frame', e); }
            requestAnimationFrame(frame);
        }

        // ── Resize (debounced) ───────────────────────────────────────────
        var rzTimer = null;
        window.addEventListener('resize', function () {
            clearTimeout(rzTimer);
            rzTimer = setTimeout(function () {
                sizeToHost();
                if (prefersReduced) still();
            }, 150);
        });

        // ── Go ───────────────────────────────────────────────────────────
        sizeToHost();
        if (prefersReduced) still();
        else requestAnimationFrame(frame);
    }

    // ── Helpers ──────────────────────────────────────────────────────────
    function now() { return (window.performance && performance.now) ? performance.now() : Date.now(); }
    function clamp(v, lo, hi, def) { if (isNaN(v)) return def; return Math.max(lo, Math.min(hi, v)); }
    function norm3(x, y, z) { var l = Math.sqrt(x * x + y * y + z * z); return [x / l, y / l, z / l]; }

})();
// ===== SNAPSMACK EOF =====
