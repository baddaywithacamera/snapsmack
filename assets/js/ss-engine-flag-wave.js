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
 * points is given a height by several waves of different size, angle and
 * speed that cross each other, from zero at the hoist (pinned) to full at the
 * free end, which also rises, drops and twists as a whole. Each row and each column is then laid out by
 * its true length, so the cloth pulls in where it folds and the stripes
 * compress in the folds (foreshortening). Each stripe is drawn as one shape
 * with curved edges through the mesh, and the light of every mesh point is laid
 * over the whole flag in one smooth pass. The wind breathes on a gust built from
 * two incommensurate rhythms, so it never repeats exactly.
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
    var MESHES = [[58, 19], [46, 15], [36, 12], [27, 10]];
    // One light, to the left and above, so folds at every angle are modelled.
    var LIGHT = norm3(-0.56, -0.42, 0.71);
    // The wind's waves: size (against the main fold length), angle across the
    // flag, strength, and how fast each travels. They cross each other, and no
    // two speeds share a simple ratio, so the cloth never repeats.
    var WAVES = [
        { size: 1.00, angle:  0.42, deep: 1.00, pace: 1.00, from: 0.0 },
        { size: 0.68, angle: -0.62, deep: 0.55, pace: 1.27, from: 2.1 },
        { size: 0.43, angle:  0.95, deep: 0.20, pace: 1.71, from: 4.4 },
        { size: 1.75, angle: -0.25, deep: 0.55, pace: 0.59, from: 1.2 }
    ];
    var PEAK = 1.9;                                // the most the waves add up to, in practice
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

        // The cloth is drawn at one canvas pixel per CSS pixel on every screen.
        // It is a soft background behind the content.
        var W = 0, H = 0, dpr = 1;
        var emblemImg = null;
        var meshStep = 0, C = MESHES[0][0], R = MESHES[0][1];

        // Cloth geometry, set by sizeToHost(): the flag's rest size (FW x FH),
        // where it hangs (hoist at FX, centre line at FCY), fold length, depth.
        var FW = 0, FH = 0, FX = 0, FCY = 0, lambda = 0, depth = 0, viewY = VIEW_Y;
        var waves = [], lift = 0;
        var xs = null, ys = null, zs = null;        // per-vertex position + height

        function sizeToHost() {
            W = host.clientWidth || window.innerWidth;
            H = host.clientHeight || window.innerHeight;
            canvas.width  = Math.max(1, Math.round(W * dpr));
            canvas.height = Math.max(1, Math.round(H * dpr));

            lambda = Math.max(240, W / 2.3);
            waves = WAVES.map(function (w) {
                var turn = 2 * Math.PI / (lambda * w.size);
                return { x: turn * Math.cos(w.angle), y: turn * Math.sin(w.angle),
                         deep: w.deep, pace: w.pace, from: w.from };
            });
            // Fold depth from the Amplitude control, held below the slope at
            // which the cloth would fold back on itself (cos >= ~0.9), so the
            // pulled-in flag still covers the window.
            var maxDepth = 0.78 * lambda / (2 * Math.PI * PEAK);
            depth = Math.min(ampFrac * H, maxDepth);
            // Past the fold-back limit the Amplitude control still works: it
            // leans the cloth further to the eye, so the stripes wave higher
            // without the folds turning back on themselves.
            viewY = VIEW_Y * Math.max(1, Math.min(1.7, (ampFrac * H) / (maxDepth || 1)));
            // How far the free end lifts and drops as a whole.
            lift = ampFrac * H * 0.62;

            // Rest size: a little larger than the window so the folds' pull
            // never shows the free end: at full wind they take up to ~20%. The hoist
            // sits just off the left edge.
            var peak = depth * PEAK;
            FX  = -2;
            FW  = (W + 4) * 1.24 + peak * VIEW_X;
            // The outer stripes run on past the cloth, so no edge can show above
            // or below however far it lifts.
            FH  = (H + 4) * 1.06;
            FCY = H / 2;
            allocMesh();
        }

        // The light lives in a small image laid over the whole window in one
        // smooth pass, so no seam can show between neighbouring points.
        var shade = document.createElement('canvas'), shadectx = shade.getContext('2d'), shadeImg = null;
        var darks = null;                           // per-vertex light: above 0 dark, below 0 sheen

        function allocMesh() {
            var n = (C + 1) * (R + 1);
            xs = new Float32Array(n); ys = new Float32Array(n); zs = new Float32Array(n);
            darks = new Float32Array(n);
            shade.width = Math.round(C * 1.6); shade.height = Math.round(R * 2);
            shadeImg = shadectx.createImageData(shade.width, shade.height);
        }

        if (emblemUrl) {
            emblemImg = new Image();
            emblemImg.onload = function () { if (prefersReduced) still(); };
            emblemImg.onerror = function () { fault('emblem load', emblemUrl); emblemImg = null; };
            emblemImg.src = emblemUrl;
        }

        // ── The cloth ────────────────────────────────────────────────────
        // Height of the cloth at rest position (px along the fly, py down the
        // hoist), for fold phase ph and gust g. Nothing at the pinned hoist,
        // calm beside it, liveliest at the free end.
        function height(px, py, ph, g) {
            var u = px / FW, v = py / FH;
            // A gust crosses the flag: it reaches the free end after the hoist,
            // and the top and bottom at different moments.
            var blow = 0.5 + 0.5 * Math.sin(ph * 0.37 - u * 3.4 + v * 1.6);
            var env = (1 - Math.exp(-5 * u)) * (0.46 + 0.54 * u) * (0.58 + 0.24 * g + 0.30 * blow);
            // The folds bend and swing as they travel; a straight fold sliding
            // along reads as water.
            var bend = 0.85 * Math.sin(v * 3.3 + ph * 0.23) * u +
                       0.60 * Math.sin(u * 4.1 - ph * 0.31 + v * 2.2);
            var z = 0, n;
            for (n = 0; n < waves.length; n++) {
                var w = waves[n];
                z += w.deep * Math.sin(px * w.x + py * w.y - ph * w.pace + w.from + (n % 2 ? -bend : bend));
            }
            return depth * env * z;
        }

        // The free end as a whole rises, drops and twists; the hoist does not.
        function sway(u, v, ph, g) {
            return lift * u * Math.sqrt(u) * (0.55 + 0.45 * g) *
                (0.75 * Math.sin(ph * 0.41 - u * 1.5) + 0.35 * Math.sin(ph * 0.67 + 1.9 - u * 2.4) +
                 0.55 * (v - 0.5) * Math.sin(ph * 0.53 + 0.7));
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
                ys[k] += zs[k] * viewY + sway((k % (C + 1)) / C, Math.floor(k / (C + 1)) / R, ph, g);
            }
            // The free end never comes inside the window.
            for (j = 0; j <= R; j++) {
                k = j * (C + 1) + C;
                if (xs[k] < W + 1) xs[k] = W + 1;
            }
        }

        // Light each mesh point by its surface normal against one light: dark is
        // thin where the cloth turns to the light and deep where it turns away or
        // lies in the bottom of a fold; below zero is a sheen, only on the crests
        // that face the light most.
        function lightPoints() {
            var sw = FW / C, sh = FH / R, flat = LIGHT[2], i, j;
            for (j = 0; j <= R; j++) {
                for (i = 0; i <= C; i++) {
                    var k = j * (C + 1) + i;
                    var l = i > 0 ? k - 1 : k, r = i < C ? k + 1 : k;
                    var u = j > 0 ? k - C - 1 : k, dn = j < R ? k + C + 1 : k;
                    var gx = (zs[r] - zs[l]) / (sw * ((r - l) || 1));
                    var gy = (zs[dn] - zs[u]) / (sh * (((dn - u) / (C + 1)) || 1));
                    var lit = (-gx * LIGHT[0] - gy * LIGHT[1] + LIGHT[2]) / Math.sqrt(gx * gx + gy * gy + 1) - flat;
                    // The bottom of a fold sees less of the sky than its crest.
                    var low = Math.max(0, -zs[k] / (depth * PEAK || 1));
                    darks[k] = FLAT_SHADE - lit * (lit > 0 ? 0.9 : 1.55) + low * 0.16;
                }
            }
        }

        // The value of a per-vertex field at a fractional mesh position.
        function at(field, ci, rj) {
            var i = Math.max(0, Math.min(C - 1, Math.floor(ci))), j = Math.max(0, Math.min(R - 1, Math.floor(rj)));
            var fx = Math.max(0, Math.min(1, ci - i)), fy = Math.max(0, Math.min(1, rj - j)), k = j * (C + 1) + i;
            return (field[k] * (1 - fx) + field[k + 1] * fx) * (1 - fy) +
                   (field[k + C + 1] * (1 - fx) + field[k + C + 2] * fx) * fy;
        }

        // Lay the light over the window. For each point of the small image, find
        // the spot of cloth that is drawn there, starting from where the spot
        // beside it was found.
        function layLight() {
            var w = shade.width, h = shade.height, px = shadeImg.data, x, y, n;
            var perC = C / (xs[C] - xs[0]), perR = R / FH;
            for (y = 0; y < h; y++) {
                var ty = (y + 0.5) / h * H, ci = 0, rj = (ty - (H - FH) / 2) * perR;
                for (x = 0; x < w; x++) {
                    var tx = (x + 0.5) / w * W;
                    ci = Math.min(C, ci + W / w * perC);
                    for (n = 0; n < 4; n++) {
                        ci = Math.max(0, Math.min(C, ci + (tx - at(xs, ci, rj)) * perC));
                        rj = Math.max(0, Math.min(R, rj + (ty - at(ys, ci, rj)) * perR));
                    }
                    var dark = at(darks, ci, rj), o = (y * w + x) * 4;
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
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            ctx.drawImage(shade, 0, 0, W, H);
        }

        // Draw each stripe from its first edge to the far side of the window; the
        // next one covers the rest, so neighbours always meet exactly.
        function draw() {
            var total = 0, done = 0, n, q;
            for (n = 0; n < stripes.length; n++) total += stripes[n][1];
            ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
            ctx.clearRect(0, 0, W, H);
            var across = orient === 'v', steps = across ? R : C;
            for (n = 0; n < stripes.length; n++) {
                ctx.fillStyle = stripes[n][0];
                if (n === 0) { ctx.fillRect(0, 0, W, H); done += stripes[n][1]; continue; }
                var edge = done / total * (across ? C : R), bx = 0, by = 0;
                ctx.beginPath();
                for (q = 0; q <= steps; q++) {
                    var ex = across ? at(xs, edge, q) : at(xs, q, edge);
                    var ey = across ? at(ys, edge, q) : at(ys, q, edge);
                    if (q === 0) ctx.moveTo(across ? ex : -2, across ? -2 : ey);
                    else ctx.quadraticCurveTo(bx, by, (bx + ex) / 2, (by + ey) / 2);
                    bx = ex; by = ey;
                }
                ctx.lineTo(across ? bx : W + 2, across ? H + 2 : by);
                ctx.lineTo(W + 2, H + 2);
                ctx.lineTo(across ? W + 2 : -2, across ? -2 : H + 2);
                ctx.closePath();
                ctx.fill();
                done += stripes[n][1];
            }
            if (emblemImg && emblemImg.naturalWidth) drawEmblem();
            lightPoints();
            layLight();
        }

        // The emblem sits in the middle of the cloth and tilts with it.
        function drawEmblem() {
            var size = Math.min(W, H) * 0.38, iw = emblemImg.naturalWidth, ih = emblemImg.naturalHeight || iw;
            var scale = size / Math.max(iw, ih), ew = iw * scale, eh = ih * scale;
            var ca = C * (0.5 - ew / FW / 2), cb = C * (0.5 + ew / FW / 2);
            var ra = R * (0.5 - eh / FH / 2), rb = R * (0.5 + eh / FH / 2), cm = C / 2, rm = R / 2;
            var ax = at(xs, cb, rm) - at(xs, ca, rm), ay = at(ys, cb, rm) - at(ys, ca, rm);
            var dx = at(xs, cm, rb) - at(xs, cm, ra), dy = at(ys, cm, rb) - at(ys, cm, ra);
            ctx.save();
            ctx.transform(ax, ay, dx, dy, at(xs, cm, rm), at(ys, cm, rm));
            try { ctx.drawImage(emblemImg, -0.5, -0.5, 1, 1); } catch (e) { fault('emblem draw', e); }
            ctx.restore();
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
