/**
 * SNAPSMACK — Music Lights: audio player and lights that follow the music
 * assets/js/ss-engine-music-lights.js
 *
 * Self-contained HTML5 <audio> + Web Audio AnalyserNode engine.
 * - Renders & drives the docked hardware transport bar ([data-music-bar])
 *   with an inline 16-bar micro-VU meter ([data-bb="vu"]).
 * - Drives Musical Mayhem ([data-music-bg] .om-card): each beat lights
 *   background photographs, chosen only from the ones the visitor can see.
 * - Drives the level ring around each tile (--bb-bdr-len).
 *
 * THE BEAT DETECTOR IS NEW CODE, written for this engine from a prototype measured
 * against recorded songs (December 2026). It is not a copy of a published library.
 *
 * FLASHING. This page can flash. Nothing lights until the visitor has answered the
 * warning ([data-bb-warning]); their answer is kept in their browser, and a computer
 * that asks for less motion counts as "lights off".
 * SAFE LIMITS is the owner's switch. On: one band cannot hit twice, and one photograph
 * cannot light twice, within SAFE_GAP; brightness stops at SAFE_BOOST; a hit that would
 * light more than BIG_FLASH of the screen gets that area only once per gap, and in
 * between lights only as many photographs as fit, always at least one. The area counted
 * is the photographs that can be seen, not the ring or the small meter.
 * The whole background also moves with the meter; its swing is held under SAFE_SWING, too
 * small for even a white photograph to count as a flash, however fast it moves.
 * Off: the owner's own settings decide, all the way to the end of each slider.
 *
 * Activated by: require_scripts[] = 'smack-music-lights' in skin manifest.
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

(function () {
    'use strict';

    var VOL_KEY = 'ss_bb_vol';
    var DARK_KEY = 'ss_bb_lights_off';
    var VU_BARS = 16;
    var TUNE_KEY = 'ss_bb_tune';
    var FOLD_KEY = 'ss_bb_tune_folded';
    var PLAYER_KEY = 'ss_bb_player_folded';
    var SEE_THROUGH = 0.85;   // a header band less opaque than this does not hide the photographs behind it

    /** The alpha of an element's computed background colour, 0..1 (rgba() or color(srgb ... / a)). */
    function backgroundAlpha(el) {
        var c = getComputedStyle(el).backgroundColor || '';
        if (c === 'transparent') return 0;
        var slash = c.match(/\/\s*([\d.]+)(%?)\s*\)$/);
        if (slash) return parseFloat(slash[1]) / (slash[2] ? 100 : 1);
        var rgba = c.match(/^rgba\([^)]*,\s*([\d.]+)\s*\)$/);
        if (rgba) return parseFloat(rgba[1]);
        // Solid only when the colour is read as solid: rgb() or color(srgb ...) with three
        // channels and no alpha. Anything this cannot read counts as see-through, so the
        // photographs behind it are still counted as lit.
        if (/^rgb\(\s*[\d.]+(\s*,\s*|\s+)[\d.]+(\s*,\s*|\s+)[\d.]+\s*\)$/.test(c)) return 1;
        if (/^color\(srgb(\s+[\d.]+){3}\s*\)$/.test(c)) return 1;
        return 0;
    }
    var SAFE_GAP = 350;       // ms: under three flashes a second
    var SAFE_BOOST = 200;     // percent: as bright as the flash measurements went
    var BIG_FLASH = 0.12;     // share of the screen that counts as a big flash
    var SAFE_SWING = 0.09;    // of full light. WCAG 2.3.1 counts a change of 0.10 or more as a flash
    var RUN_LASTS = 1100;     // ms without a beat before a photograph's run of repeats is over

    /**
     * Everything the owner can tune, in plain words. The panel is built from this
     * list, so a setting cannot exist without a name, a unit and a line of help.
     */
    var SETTINGS = [
        { key: 'mode', label: 'Mode', def: 'meter', help: 'SPECTRUM: each photo follows low, middle or high sounds. METER: low sounds and high sounds have their own areas. DISCO: any photo, any beat.',
          options: { spectrum: 'SPECTRUM', meter: 'METER', disco: 'DISCO' } },
        { key: 'lowend', label: 'Low end', def: 'outside', help: 'METER only: where the low sounds light up.',
          options: { outside: 'OUTSIDE', inside: 'INSIDE' } },
        { key: 'expand', label: 'Meter spread', unit: '%', min: 0, max: 200, step: 5, def: 0, help: 'METER only: how much more a hard hit spreads than a soft one. 0 = the same.' },
        { key: 'often', label: 'How often', unit: '%', min: 0, max: 100, step: 1, def: 100, help: '100 = every beat the software hears. Lower skips more beats.' },
        { key: 'sens', label: 'Sensitivity', unit: '%', min: 0, max: 100, step: 1, def: 82, help: 'Higher hears softer beats. 0 = none.' },
        { key: 'gate', label: 'Silence gate', unit: ' dB', min: -90, max: -30, step: 1, def: -90, help: 'Sounds quieter than this never light anything.' },
        { key: 'imgcount', label: 'Photos per hit', unit: '', min: 1, max: 24, step: 1, def: 8, help: 'The most photos a hard hit lights.' },
        { key: 'repeats', label: 'Repeats', unit: ' times', min: 1, max: 5, step: 1, def: 5, help: 'How many beats in a row the same photo can answer before others take over.' },
        { key: 'gap', label: 'Photo gap', unit: ' ms', min: 100, max: 1000, step: 10, def: 100, help: 'The shortest time before the same photo can light again. 1000 = one second. Safe limits holds this at 350 or more.' },
        { key: 'edge', label: 'Edge bias', unit: '%', min: 0, max: 100, step: 5, def: 85, help: 'How much the lit photos favour the edges of the page. 0 = even.' },
        { key: 'rest', label: 'Rest', unit: '%', min: 8, max: 100, step: 1, def: 28, help: 'The darkest the background gets: how it looks when the music is quiet.' },
        { key: 'mid', label: 'Wall ceiling', unit: '%', min: 10, max: 100, step: 1, def: 70, help: 'The brightest the whole background gets with the border meter. Beats still take single photos above it.' },
        { key: 'depth', label: 'Wall depth', unit: '%', min: 0, max: 100, step: 1, def: 70, help: 'How much of the way from Rest to Wall ceiling the background moves with the border meter. 0 = it stays at Rest. Safe limits holds the movement small.' },
        { key: 'boost', label: 'Boost', unit: '%', min: 100, max: 400, step: 5, def: 200, help: 'How bright a hard hit gets. 100 = the photo as it was taken. Safe limits stops this at 200.' },
        { key: 'rise', label: 'Rise', unit: ' ms', min: 0, max: 150, step: 5, def: 110, help: 'How long a photo takes to light up. 0 = at once.' },
        { key: 'fall', label: 'Fall', unit: ' ms', min: 100, max: 1800, step: 10, def: 450, help: 'How long a photo takes to fade out.' },
        { key: 'bdr', label: 'Border strength', unit: '%', min: 0, max: 100, step: 1, def: 86, help: 'How strongly the border around each photo reacts to the sound.' },
        { key: 'thick', label: 'Border thickness', unit: ' px', min: 1, max: 10, step: 1, def: 3, help: 'How thick the border is. It does not change how it reacts.' },
        { key: 'release', label: 'Border release', unit: ' ms', min: 10, max: 600, step: 10, def: 50, help: 'How slowly the border drops after a loud sound.' },
        { key: 'soft', label: 'Soft start', unit: ' px', min: 0, max: 120, step: 2, def: 0, help: 'How gradually the colour comes out of the grey at the corner.' },
        { key: 'pip', label: 'Peak marker', def: 'on', help: 'A small marker that stays at the loudest recent point, then slides back.', options: { on: 'ON', off: 'OFF' } },
        { key: 'pipwidth', label: 'Marker width', unit: ' px', min: 2, max: 40, step: 1, def: 12, help: 'How long the marker is along the border.' },
        { key: 'pipedge', label: 'Marker edge', unit: '%', min: 0, max: 100, step: 5, def: 60, help: '0 = sharp ends. 100 = fades into the border at both ends.' },
        { key: 'pipbright', label: 'Marker brightness', unit: '%', min: 30, max: 100, step: 5, def: 100, help: 'How bright the marker is. Its colour is the meter colour for how far along it sits: green, yellow, then red.' },
        { key: 'pipslide', label: 'Marker slide', unit: ' ms', min: 300, max: 8000, step: 100, def: 1300, help: 'How long the marker takes to slide all the way back.' },
        { key: 'size', label: 'Photo size', unit: '%', min: 40, max: 100, step: 1, def: 53, help: 'How big the background photos are. Changing it lays them out again.' },
        { key: 'float', label: 'Float speed', unit: '%', min: 15, max: 240, step: 5, def: 130, help: 'How fast the background drifts.' },
        { key: 'tint', label: 'Background tint', def: 'rgb', help: 'The colour of the resting background. Lit photos keep their own colours.',
          options: { grey: 'GREY', colour: 'ONE COLOUR', rgb: 'SLOW RGB' } },
        { key: 'hue', label: 'Tint colour', unit: '\u00b0', min: 0, max: 359, step: 1, def: 215, help: 'ONE COLOUR only: the place on the colour wheel. 0 red, 120 green, 240 blue.' },
        { key: 'cycle', label: 'RGB cycle', unit: ' s', min: 30, max: 600, step: 10, def: 30, help: 'SLOW RGB only: the time to go once through every colour.' },
        { key: 'shuffle', label: 'Shuffle', def: 'on', help: 'ON plays the songs in a random order and starts on a random one. No song repeats until all have played. OFF plays them in your order. Either way, music a visitor picks starts by itself.',
          options: { on: 'ON', off: 'OFF' } },
        { key: 'safe', label: 'Safe limits', def: 'on', help: 'ON holds flashing to the measured limits. OFF lets every slider go all the way: the page can then flash more than three times a second, which can trigger seizures in some people.',
          options: { on: 'ON', off: 'OFF' } }
    ];

    /**
     * Beat detector. Feed it the 60 readings a second that makeListener returns.
     * Silence gate: a band quieter than gateDb never hits, whatever SENS says.
     * gap is the shortest time in ms between two hits in the same band.
     * Returns the hits in that frame: [{band: 0 low | 1 mid | 2 high, strength: 0..1}].
     * SENS (0..1) changes the threshold only. Nothing about the display can silence a hit.
     */
    function makeBeatDetector(sampleRate) {
        var HZ = sampleRate / 1024;
        var bands = [[40, 130], [300, 2500], [5000, 11000]].map(function (r) {
            return { lo: Math.max(1, Math.round(r[0] / HZ)), hi: Math.round(r[1] / HZ), flux: [], level: [], peak: -90, last: -1e9 };
        });
        var older = null, old = null;
        function db(v) { return -90 + v * 80 / 255; }
        function median(a) { var s = a.slice().sort(function (x, y) { return x - y; }); return s[s.length >> 1]; }
        return function (frame, nowMs, sens, gap, gateDb) {
            var hits = [];
            bands.forEach(function (b, n) {
                var rise = 0, power = 0, count = b.hi - b.lo + 1;
                for (var i = b.lo; i <= b.hi; i++) {
                    var d = db(frame[i]);
                    if (older) rise += Math.max(0, d - db(older[i]));   // against two frames ago
                    power += Math.pow(10, d / 10);
                }
                var level = 10 * Math.log10(power / count);
                b.flux.push(rise / count); b.level.push(level);
                if (b.flux.length > 92) { b.flux.shift(); b.level.shift(); }
                b.peak = Math.max(level, b.peak - 0.03);                // loudest lately, falling about 2 dB a second
                var f = b.flux, m = f.length - 2;                        // judge the frame before this one
                if (m < 2 || sens <= 0) return;
                var med = median(f), mad = median(f.map(function (x) { return Math.abs(x - med); }));
                var need = med + (6 - 4.5 * sens) * 1.4826 * mad + (5 - 3.5 * sens);
                if (f[m] < need || f[m] < f[m - 1] || f[m] <= f[m + 1] || level < gateDb || nowMs - b.last < gap) return;
                b.last = nowMs;
                var jump = Math.max(level, b.level[m]) - Math.min.apply(null, b.level.slice(-8));
                var loud = 1 + (Math.max(level, b.level[m]) - b.peak) / 16;          // 16 dB under the loudest is nothing
                hits.push({ band: n, strength: Math.max(0.1, Math.min(1, jump / 12, loud)) });
            });
            older = old; old = Uint8Array.from(frame);
            return hits;
        };
    }

    /**
     * Border meter. rms = square root of the mean square of
     * getFloatTimeDomainData, fftSize 1024, taken BEFORE the volume control.
     * dt = milliseconds since the last call, release = how slowly it drops, in ms. Returns 0..1, the share of the ring lit.
     * The ring spans the track's own recent range, so it reaches both ends on real music.
     */
    function makeRingMeter() {
        var top = -20, bottom = -32, lit = 0;
        return function (rms, dt, release) {
            var db = 20 * Math.log10(Math.max(rms, 1e-5));
            top = db > top ? db : Math.max(-45, top - dt * 0.0015);   // loudest lately, falling 1.5 dB a second
            bottom = db < bottom ? db : bottom + dt * 0.004;          // quietest lately, rising 4 dB a second
            bottom = Math.min(top - 7, Math.max(top - 16, bottom));   // never a wider or narrower scale than this
            var want = db < -55 ? 0 : Math.max(0, Math.min(1, (db - bottom) / (top - bottom)));
            want = want * want * (3 - 2 * want);                       // spend less time in the middle
            lit = want > lit ? want + (lit - want) * Math.exp(-dt / 12) : Math.max(want, lit * Math.exp(-dt / release));
            return lit < 0.01 ? 0 : lit;
        };
    }

    /**
     * Reads the sound 60 times a second by the music's clock, not the screen's.
     * A slow or busy computer draws fewer frames; reading once per frame made the
     * detector miss half the beats at 30 frames a second. Give it the analyser's
     * latest samples and the audio clock; it returns every reading since last time.
     * Each reading matches what an AnalyserNode (1024, no smoothing, -90 to -10 dB)
     * would have reported at that moment.
     */
    function makeListener(sampleRate) {
        var N = 1024, HOP = sampleRate / 60, win = new Float32Array(N), turn = new Uint16Array(N);
        var cos = new Float32Array(N / 2), sin = new Float32Array(N / 2), re = new Float32Array(N), im = new Float32Array(N);
        var next = -1;                                          // sample number the next reading ends on
        for (var i = 0; i < N; i++) {
            win[i] = 0.42 - 0.5 * Math.cos(2 * Math.PI * i / N) + 0.08 * Math.cos(4 * Math.PI * i / N);
            for (var b = 0, v = i, t = 0; b < 10; b++, v >>= 1) t = (t << 1) | (v & 1);
            turn[i] = t;
            if (i < N / 2) { cos[i] = Math.cos(2 * Math.PI * i / N); sin[i] = -Math.sin(2 * Math.PI * i / N); }
        }
        function spectrum(x, from) {
            var i, out = new Uint8Array(N / 2);
            for (i = 0; i < N; i++) { re[turn[i]] = x[from + i] * win[i]; im[i] = 0; }
            for (var size = 2; size <= N; size *= 2) {
                for (var s = 0; s < N; s += size) {
                    for (var k = 0; k < size / 2; k++) {
                        var c = cos[k * N / size], d = sin[k * N / size], p = s + k, q = p + size / 2;
                        var r = re[q] * c - im[q] * d, m = re[q] * d + im[q] * c;
                        re[q] = re[p] - r; im[q] = im[p] - m; re[p] += r; im[p] += m;
                    }
                }
            }
            for (i = 0; i < N / 2; i++) {
                var db = 20 * Math.log10(Math.max(1e-9, Math.hypot(re[i], im[i]) / N));
                out[i] = Math.max(0, Math.min(255, Math.floor((db + 90) * 255 / 80)));
            }
            return out;
        }
        return function (samples, clock) {
            var end = Math.round(clock * sampleRate), first = end - samples.length, readings = [];
            if (next < first + N || next > end + HOP) next = end;   // first time, or away longer than the buffer
            for (; next <= end; next += HOP) {
                readings.push({ ms: next / sampleRate * 1000, bins: spectrum(samples, Math.max(0, Math.round(next) - N - first)) });
            }
            return readings;
        };
    }

    function clamp(v, lo, hi) {
        return v < lo ? lo : (v > hi ? hi : v);
    }

    function fmtTime(sec) {
        if (!isFinite(sec) || sec < 0) return '0:00';
        var s = Math.floor(sec);
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    function parseTracks(root) {
        var raw = root.getAttribute('data-bb-tracks');
        if (!raw) {
            var script = document.querySelector('script[data-bb-playlist]');
            if (script) raw = script.textContent || '';
        }
        if (!raw && window.SMACK_CONFIG && window.SMACK_CONFIG.music && Array.isArray(window.SMACK_CONFIG.music.tracks)) {
            return window.SMACK_CONFIG.music.tracks;
        }
        if (!raw) return [];
        try {
            var parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    function isSafeAudioUrl(url) {
        if (typeof url !== 'string' || !url.trim()) return false;
        var u = url.trim();
        if (/^(https?:\/\/|\/(?![\/\\])|\.\.?\/)/i.test(u)) return true;
        return !/^[a-z][a-z0-9+.-]*:/i.test(u);
    }

    // Follow GLIDE's Fullscreen API pattern. Keep the original anchor links on
    // browsers where the API is unavailable.
    function initFullscreen() {
        var anchor = document.getElementById('bb-clean');
        var enter = document.querySelector('.bb-fs-enter');
        var exit = document.querySelector('.bb-fs-exit');
        var root = document.documentElement;
        if (!anchor || !enter || !exit || !document.fullscreenEnabled || !root.requestFullscreen) return;

        function updateFullscreen() {
            if (document.fullscreenElement === root) {
                anchor.setAttribute('data-bb-fullscreen', '');
                if (document.activeElement === enter) exit.focus({ preventScroll: true });
            } else if (anchor.hasAttribute('data-bb-fullscreen')) {
                anchor.removeAttribute('data-bb-fullscreen');
                if (document.activeElement === exit) enter.focus({ preventScroll: true });
            }
        }

        enter.addEventListener('click', async function (event) {
            event.preventDefault();
            try {
                await root.requestFullscreen();
            } catch {
                location.hash = enter.hash;
            }
        });
        exit.addEventListener('click', async function (event) {
            // An old #bb-clean link may still be in use. Let that link exit
            // normally when the document is already out of browser fullscreen.
            if (document.fullscreenElement !== root) return;
            event.preventDefault();
            try {
                await document.exitFullscreen();
            } catch {
                updateFullscreen();
            }
        });
        document.addEventListener('fullscreenchange', updateFullscreen);
    }

    function init() {
        initFullscreen();
        var root = document.querySelector('[data-music]');
        var bar = document.querySelector('[data-music-bar]');
        if (!root || !bar) return;

        var bg = document.querySelector('[data-music-bg]');
        var tracks = parseTracks(root).filter(function (t) {
            return t && isSafeAudioUrl(t.src || t.url || '');
        });

        var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        // Build hardware transport DOM cleanly if not pre-populated
        var artEl = bar.querySelector('[data-bb="art"]');
        var titleEl = bar.querySelector('[data-bb="title"]');
        var artistEl = bar.querySelector('[data-bb="artist"]');
        var prevBtn = bar.querySelector('[data-bb="prev"]');
        var playBtn = bar.querySelector('[data-bb="play"]');
        var nextBtn = bar.querySelector('[data-bb="next"]');
        var progEl = bar.querySelector('[data-bb="prog"]');
        var fillEl = bar.querySelector('[data-bb="progfill"]');
        var timeEl = bar.querySelector('[data-bb="time"]');
        var vuEl = bar.querySelector('[data-bb="vu"]');
        var volEl = bar.querySelector('[data-bb="vol"]');
        // SS-2064: every Lights button on the page, not only the one in the bar, so a skin
        // can keep one where the visitor can reach it when the player is folded away.
        var lightsBtns = Array.prototype.slice.call(document.querySelectorAll('[data-bb="lights"]'));
        var tuneBar = document.querySelector('[data-bb-tune]');
        var warning = document.querySelector('[data-bb-warning]');
        // The ring changes every frame. Kept on the grid and on any box a skin marks with
        // [data-music-ring] (a photo pop-up, a page), not the page, so the browser does not have
        // to work out the style of every background photograph again.
        var ringHosts;
        function refreshRingHosts() {
            ringHosts = Array.prototype.slice.call(
                document.querySelectorAll('#browse-grid, [data-music-ring]'));
            if (!ringHosts.length) ringHosts = [root];
        }
        refreshRingHosts();
        function putRing(name, value) {
            for (var i = 0; i < ringHosts.length; i++) ringHosts[i].style.setProperty(name, value);
        }
        var mayhem = bg ? bg.querySelector('[data-mayhem]') : null;
        var wallHigh = 0;
        var wallValue = '';
        var wallOwed = 0;
        var wallTurn = 0;
        var inView = [];
        var ring = 0;                                           // the meter's level as drawn, 0..1
        var FLOAT_MS = (mayhem && parseInt(mayhem.getAttribute('data-drift-ms'), 10)) || 3600;
        var visible = [];
        var visibleAt = -1e9;
        var set = {};
        var owned = {};
        try { owned = JSON.parse(root.getAttribute('data-bb-settings') || '{}') || {}; } catch (e) {}
        var kept = {};
        if (tuneBar) { try { kept = JSON.parse(localStorage.getItem(TUNE_KEY) || '{}') || {}; } catch (e) {} }

        function valid(item, value) {
            if (item.options) return Object.prototype.hasOwnProperty.call(item.options, value) ? value : undefined;
            var n = parseFloat(value);
            return isFinite(n) ? clamp(n, item.min, item.max) : undefined;
        }
        function ownDefault(item) {
            var v = valid(item, owned[item.key]);
            return v === undefined ? item.def : v;
        }
        SETTINGS.forEach(function (item) {
            var v = valid(item, kept[item.key]);
            set[item.key] = v === undefined ? ownDefault(item) : v;
        });

        function safe() { return set.safe === 'on'; }
        function photoGap() { return safe() ? Math.max(SAFE_GAP, set.gap) : set.gap; }

        // Screen brightness (0..1, as CSS uses it) to light, and back.
        function toLight(v) { return v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }
        function fromLight(l) { return l <= 0.0031308 ? l * 12.92 : 1.055 * Math.pow(l, 1 / 2.4) - 0.055; }

        /** The brightest the whole background may get with the meter at its top. */
        function wallTop() {
            var low = set.rest / 100;
            var top = low + Math.max(0, set.mid / 100 - low) * set.depth / 100;
            return safe() ? Math.min(top, fromLight(Math.min(1, toLight(low) + SAFE_SWING))) : top;
        }

        function applySettings() {
            var put = function (el, name, value) { if (el) el.style.setProperty(name, value); };
            put(bg, '--bb-rest', (set.rest / 100).toFixed(2));
            wallHigh = wallTop();
            wallValue = '';
            for (var n = 0; n < 7; n++) showWall(ring);
            put(bg, '--bb-rise', Math.round(set.rise) + 'ms');
            put(bg, '--bb-fall', Math.round(set.fall) + 'ms');
            put(bg, '--bb-boost', ((safe() ? Math.min(SAFE_BOOST, set.boost) : set.boost) / 100).toFixed(2));
            put(bg, '--bb-tint-sat', set.tint === 'grey' ? '0%' : '70%');
            // The same saturation for page content, beside the hue on the
            // document root: a grey light show gives a grey page accent.
            put(document.documentElement, '--bb-tint-sat', set.tint === 'grey' ? '0%' : '70%');
            put(root, '--bb-thick', set.thick + 'px');
            put(root, '--bb-soft', set.soft + 'px');
            put(root, '--bb-pip-edge', (set.pipwidth / 2 * set.pipedge / 100).toFixed(2) + 'px');
            if (window.OrganizedMayhem && window.OrganizedMayhem.setOptions) {
                window.OrganizedMayhem.setOptions({ driftMs: FLOAT_MS * 100 / set.float, cardScale: set.size / 100 });
            }
            visibleAt = -1e9;
            showTint();
        }

        /**
         * The whole background, at the same level the ring is drawn from and in the same
         * frame, so the photographs and the border cannot drift apart.
         */
        function showWall(level) {
            if (!bg) return;
            var low = set.rest / 100;
            var value = (reducedMotion || lightsOff ? low : low + (wallHigh - low) * level).toFixed(3);
            if (value === wallValue && !wallOwed) return;
            // The photographs in view change in this very frame. The rest are off the page
            // or behind the tiles, so they take turns, a sixth at a time: changing a hundred
            // every frame cut the frame rate in half.
            wallOwed = value === wallValue ? wallOwed - 1 : 6;    // turns until every one has this value
            wallValue = value;
            wallTurn = (wallTurn + 1) % 6;
            var all = bg.getElementsByClassName('om-card');
            inView.forEach(function (el) { el.style.setProperty('--bb-base', value); });
            for (var i = wallTurn; i < all.length; i += 6) all[i].style.setProperty('--bb-base', value);
        }

        /** The owner's panel, built from SETTINGS. A page without [data-bb-tune] has no panel. */
        function buildPanel() {
            if (!tuneBar) return;
            tuneBar.textContent = '';
            var make = function (tag, parent, text) {
                var el = document.createElement(tag);
                if (text) el.textContent = text;
                parent.appendChild(el);
                return el;
            };
            var sync = [];
            var resize = 0;
            // The panel covers photographs, so it can be folded down to this one button.
            var fold = make('button', tuneBar);
            fold.type = 'button';
            fold.className = 'bb-btn';
            var showFold = function () {
                var folded = tuneBar.hasAttribute('data-folded');
                fold.textContent = folded ? 'Show settings' : 'Hide settings';
                fold.setAttribute('aria-expanded', folded ? 'false' : 'true');
                visibleAt = -1e9;
            };
            try { if (localStorage.getItem(FOLD_KEY) === '1') tuneBar.setAttribute('data-folded', ''); } catch (e) {}
            showFold();
            fold.addEventListener('click', function () {
                var folded = tuneBar.toggleAttribute('data-folded');
                try { localStorage.setItem(FOLD_KEY, folded ? '1' : '0'); } catch (e) {}
                showFold();
            });
            SETTINGS.forEach(function (item) {
                var wrap = make('label', tuneBar);
                wrap.className = 'bb-tctrl';
                wrap.title = item.help;
                make('span', wrap, item.label);
                var input = make(item.options ? 'select' : 'input', wrap);
                input.setAttribute('data-bb', item.key);
                input.setAttribute('aria-label', item.label + '. ' + item.help);
                var out = null;
                if (item.options) {
                    Object.keys(item.options).forEach(function (value) { make('option', input, item.options[value]).value = value; });
                } else {
                    input.type = 'range';
                    input.min = item.min; input.max = item.max; input.step = item.step;
                    out = make('output', wrap);
                }
                var show = function () {
                    input.value = String(set[item.key]);
                    if (out) out.textContent = set[item.key] + item.unit;
                };
                sync.push(show);
                show();
                input.addEventListener('input', function () {
                    var v = valid(item, input.value);
                    if (v === undefined) return;
                    set[item.key] = v;
                    if (out) out.textContent = v + item.unit;
                    try { localStorage.setItem(TUNE_KEY, JSON.stringify(set)); } catch (e) {}
                    // Laying the photographs out again is slow: wait until the slider stops.
                    clearTimeout(resize);
                    if (item.key === 'size') resize = setTimeout(applySettings, 300);
                    else applySettings();
                });
            });
            var reset = make('button', tuneBar, 'Reset to defaults');
            reset.type = 'button';
            reset.className = 'bb-btn';
            reset.addEventListener('click', function () {
                SETTINGS.forEach(function (item) { set[item.key] = ownDefault(item); });
                try { localStorage.removeItem(TUNE_KEY); } catch (e) {}
                sync.forEach(function (show) { show(); });
                applySettings();
            });
        }

        // The resting tint. The turn through the colours is slow enough that no
        // single step can be seen: at the fastest setting, 3 degrees of 360.
        function showTint() {
            if (!bg) return;
            var hue = set.hue;
            if (set.tint === 'rgb') hue = reducedMotion ? 0 : (Date.now() / 1000 / set.cycle * 360) % 360;
            bg.style.setProperty('--bb-hue', hue.toFixed(1));
            var steadyOrLive = (lightsOff || reducedMotion ? set.hue : hue).toFixed(1);
            bar.style.setProperty('--bb-hue', steadyOrLive);
            // The same live hue for page content, on the document root, so a
            // page's own colours can follow the light show. Steady, like the
            // bar, when the lights are off or the visitor asks for less motion.
            document.documentElement.style.setProperty('--bb-hue', steadyOrLive);
        }
        setInterval(function () { if (set.tint === 'rgb' && !document.hidden) showTint(); }, 250);

        var vuNodes = [];
        if (vuEl) {
            while (vuEl.firstChild) vuEl.removeChild(vuEl.firstChild);
            for (var b = 0; b < VU_BARS; b++) {
                var pip = document.createElement('i');
                vuEl.appendChild(pip);
                vuNodes.push(pip);
            }
        }

        var audio = new Audio();
        audio.preload = 'metadata';

        var savedVol = 0.8;
        try {
            var v = parseFloat(localStorage.getItem(VOL_KEY) || '0.8');
            if (isFinite(v)) savedVol = clamp(v, 0, 1);
        } catch (e) {}
        audio.volume = savedVol;
        if (volEl) volEl.value = String(Math.round(savedVol * 100));

        // A visitor's own choice, kept in their browser. Nothing lights until they have
        // made it. Afterwards only the button changes it: Play must not turn the lights
        // on, or a visitor who needs them off would get them every time they played music.
        var chosen = null;
        try { chosen = localStorage.getItem(DARK_KEY); } catch (e) {}
        var lightsOff = chosen !== '0';
        function putOut() {
            showPips(null);
            putRing('--bb-bdr-len', '0%');
            putRing('--bb-pip-w', '0px');
            showWall(0);
            Array.prototype.forEach.call(document.querySelectorAll('.om-card.bb-hit'), function (el) {
                el.classList.remove('bb-hit');
            });
        }
        function setLights(on) {
            lightsOff = !on;
            try { localStorage.setItem(DARK_KEY, on ? '0' : '1'); } catch (e) {}
            if (warning) warning.hidden = true;
            if (lightsOff) putOut();
            showLightsButton();
            showTint();
        }
        function showLightsButton() {
            lightsBtns.forEach(function (btn) {
                btn.textContent = lightsOff ? 'Lights on' : 'Lights off';
                btn.hidden = !!reducedMotion;           // already off: the computer asks for no motion
            });
        }
        showLightsButton();
        lightsBtns.forEach(function (btn) {
            btn.addEventListener('click', function () { setLights(lightsOff); });
        });

        // SS-2064. The player can be folded away by any [data-bb="fold"] button the skin
        // prints (BEATBOX: a round note button). Folding only hides the bar: the music is
        // its own Audio object and keeps playing. The visitor's choice is kept in their
        // browser. With no songs there is no bar, so there is nothing to fold either.
        // The skin that prints a fold button must also print a Lights button outside the
        // bar: every [data-bb="lights"] is bound above, so a folded player never leaves a
        // visitor without the switch.
        var foldBtns = Array.prototype.slice.call(document.querySelectorAll('[data-bb="fold"]'));
        function setFolded(folded, keep) {
            if (folded) bar.setAttribute('data-folded', ''); else bar.removeAttribute('data-folded');
            foldBtns.forEach(function (btn) {
                btn.setAttribute('aria-expanded', folded ? 'false' : 'true');
                btn.setAttribute('aria-label', folded ? 'Show the music player' : 'Hide the music player');
            });
            if (keep) { try { localStorage.setItem(PLAYER_KEY, folded ? '1' : '0'); } catch (e) {} }
        }
        if (foldBtns.length) {
            foldBtns.forEach(function (btn) {
                btn.hidden = bar.hidden;
                btn.addEventListener('click', function () { setFolded(!bar.hasAttribute('data-folded'), true); });
            });
            var foldKept = null;
            try { foldKept = localStorage.getItem(PLAYER_KEY); } catch (e) {}
            setFolded(foldKept === '1', false);
        }
        if (warning) {
            warning.hidden = chosen !== null || !!reducedMotion;
            Array.prototype.forEach.call(warning.querySelectorAll('[data-bb-lights]'), function (el) {
                el.addEventListener('click', function () { setLights(el.getAttribute('data-bb-lights') === 'on'); });
            });
        }

        var idx = 0;
        var playbackKey = 'ss_bb_playback:' + (window.SNAP_BASE_URL || '/');
        var playbackSelected = false;
        var pendingResume = null;
        var leavingPage = false;
        var ctx = null;
        var analyser = null;
        var timeAnalyser = null;
        var freqData = null;
        var timeData = null;
        var rafId = 0;
        var hitAnalyser = null;
        var hitData = null;
        var gain = null;
        var listen = null;
        var detect = null;
        var ringMeter = makeRingMeter();
        var lastTickAt = 0;
        var lastLightAt = -1e9;
        var lastBigAt = -1e9;
        var peak = 0;
        var peakAt = -1e9;

        function ensureAnalyser() {
            if (analyser) return true;
            var AC = window.AudioContext || window.webkitAudioContext;
            if (!AC) return false;
            try {
                ctx = new AC();
                analyser = ctx.createAnalyser();
                analyser.fftSize = 256;
                analyser.minDecibels = -65;
                analyser.maxDecibels = -10;
                analyser.smoothingTimeConstant = 0.35;
                timeAnalyser = ctx.createAnalyser();
                timeAnalyser.fftSize = 1024;
                hitAnalyser = ctx.createAnalyser();
                hitAnalyser.fftSize = 32768;         // the last 0.7 s of sound, so a stutter loses nothing
                // Every reading is taken before the volume control, so turning
                // the music down does not turn the lights down.
                gain = ctx.createGain();
                gain.gain.value = audio.volume;
                var src = ctx.createMediaElementSource(audio);
                src.connect(analyser);
                src.connect(timeAnalyser);
                src.connect(hitAnalyser);
                src.connect(gain);
                gain.connect(ctx.destination);
                audio.volume = 1;
                hitData = new Float32Array(hitAnalyser.fftSize);
                listen = makeListener(ctx.sampleRate);
                detect = makeBeatDetector(ctx.sampleRate);
                freqData = new Uint8Array(analyser.frequencyBinCount);
                timeData = new Float32Array(timeAnalyser.fftSize);
                return true;
            } catch (e) {
                analyser = null;
                timeAnalyser = null;
                hitAnalyser = null;
                return false;
            }
        }

        /**
         * The order the songs play in. With Shuffle on, a fresh random one each time round,
         * so every song plays before any repeats, and never the same song twice running.
         */
        var order = [];
        var place = 0;
        var dealtFor = '';
        function deal(justPlayed) {
            order = tracks.map(function (t, i) { return i; });
            dealtFor = set.shuffle;
            if (set.shuffle !== 'on') return;
            for (var i = order.length - 1; i > 0; i--) {
                var j = Math.floor(Math.random() * (i + 1)), held = order[i];
                order[i] = order[j];
                order[j] = held;
            }
            if (order.length > 1 && order[0] === justPlayed) order.push(order.shift());
        }
        function step(by, autoplay) {
            if (dealtFor !== set.shuffle) {                     // the owner just changed it: carry on from this song
                deal(-1);
                if (set.shuffle === 'on') { order.splice(order.indexOf(idx), 1); order.unshift(idx); }
                place = order.indexOf(idx);
            }
            var to = place + by;
            if (to >= order.length) { deal(idx); to = 0; }
            setTrack(order[to < 0 ? order.length - 1 : to], autoplay);
        }
        /** New music, chosen by the visitor: start straight away. Lights still wait for the warning. */
        function setPlaylist(list) {
            tracks = (Array.isArray(list) ? list : []).filter(function (t) { return t && isSafeAudioUrl(t.src || t.url || ''); });
            [playBtn, prevBtn, nextBtn].forEach(function (b) { if (b) b.disabled = !tracks.length; });
            deal(-1);
            setTrack(order[0] || 0, true);
        }

        function trackUrl(track) {
            return (track.src || track.url || '').trim();
        }

        function setTrack(newIndex, autoplay) {
            pendingResume = null;
            if (!tracks.length) {
                if (titleEl) titleEl.textContent = 'No audio tracks loaded';
                if (artistEl) artistEl.textContent = '';
                if (playBtn) playBtn.disabled = true;
                if (prevBtn) prevBtn.disabled = true;
                if (nextBtn) nextBtn.disabled = true;
                return;
            }
            idx = ((newIndex % tracks.length) + tracks.length) % tracks.length;
            place = Math.max(0, order.indexOf(idx));
            playbackSelected = true;
            var t = tracks[idx];
            var srcUrl = trackUrl(t);
            if (/^https?:\/\//i.test(srcUrl) && srcUrl.indexOf(location.origin) !== 0) {
                audio.crossOrigin = 'anonymous';
            } else {
                audio.removeAttribute('crossorigin');
            }
            audio.src = srcUrl;
            if (titleEl) titleEl.textContent = String(t.title || 'Untitled Track');
            if (artistEl) artistEl.textContent = String(t.artist || '');
            if (artEl) {
                artEl.style.backgroundImage = t.art && isSafeAudioUrl(t.art) ? 'url("' + encodeURI(t.art) + '")' : '';
            }
            if (fillEl) fillEl.style.width = '0%';
            if (timeEl) timeEl.textContent = '0:00 / 0:00';
            if (autoplay) play();
        }

        function rememberPlayback() {
            if (!playbackSelected || !tracks[idx]) return;
            var state = pendingResume || {
                track: trackUrl(tracks[idx]),
                position: audio.currentTime,
                playing: !audio.paused && !audio.ended
            };
            try { sessionStorage.setItem(playbackKey, JSON.stringify(state)); } catch (e) {}
        }

        function resumeAfterMetadata() {
            if (!pendingResume) return;
            var saved = pendingResume;
            pendingResume = null;
            // Duration can change if the owner replaces a track at the same URL.
            // Restore up to the new end, but don't automatically play from the end.
            var position = Math.min(saved.position, audio.duration);
            if (position > 0) {
                try { audio.currentTime = position; } catch (e) {}
            }
            if (saved.playing && audio.paused && !(position >= audio.duration)) play();
        }

        function restorePlayback() {
            var saved;
            try { saved = JSON.parse(sessionStorage.getItem(playbackKey) || 'null'); } catch (e) {}
            if (!saved || typeof saved.track !== 'string' || !Number.isFinite(saved.position)
                || saved.position < 0 || typeof saved.playing !== 'boolean') return false;
            var savedIndex = tracks.findIndex(function (t) { return trackUrl(t) === saved.track; });
            if (savedIndex < 0) return false;
            // A cached document can still have its audio loaded. Reuse it when
            // it matches the tab's current choice; otherwise use the new list.
            if (audio.getAttribute('src') !== saved.track) setTrack(savedIndex, false);
            playbackSelected = true;
            pendingResume = saved;
            if (audio.readyState >= HTMLMediaElement.HAVE_METADATA) resumeAfterMetadata();
            return true;
        }

        function updatePlayState(playing) {
            if (playBtn) {
                playBtn.setAttribute('data-playing', playing ? '1' : '0');
                playBtn.setAttribute('aria-label', playing ? 'Pause' : 'Play');
                playBtn.textContent = playing ? '❚❚' : '▶';
            }
            root.setAttribute('data-bb-playing', playing ? '1' : '0');
        }

        function play() {
            if (!tracks.length) return;
            ensureAnalyser();
            if (ctx && ctx.state === 'suspended') {
                ctx.resume().catch(function () {});
            }
            var p = audio.play();
            if (p && typeof p.then === 'function') {
                p.then(function () {
                    updatePlayState(true);
                    startLoop();
                }).catch(function () {
                    updatePlayState(false);
                });
            } else {
                updatePlayState(true);
                startLoop();
            }
        }

        function pause() {
            if (pendingResume) pendingResume.playing = false;
            audio.pause();
            updatePlayState(false);
        }

        function toggle() {
            if (audio.paused) play();
            else pause();
        }

        /**
         * The photographs that can be seen right now. The pile is mostly behind
         * the tiles, and its photographs overlap each other, so lighting any of
         * them at random mostly lights nothing. Looks through a 24 px mesh of
         * screen points and gives each point to the topmost photograph there.
         */
        function findVisible(now) {
            if (now - visibleAt < 150) return visible;
            visibleAt = now;
            visible = [];
            var STEP = 24;
            var w = window.innerWidth, h = window.innerHeight;
            var rectOf = function (el) { return el.getBoundingClientRect(); };
            var onScreen = function (r) { return r.right > 0 && r.bottom > 0 && r.left < w && r.top < h; };
            // SS-2064. The header bands are covers only while they are close to solid. An
            // owner can make them see-through (BEATBOX Header Opacity), and then the
            // photographs behind them can be seen flashing, so they must be counted: a band
            // below SEE_THROUGH hides nothing here. That errs toward counting more lit area,
            // which is the safe direction for the big-flash limit.
            var bands = Array.prototype.slice.call(document.querySelectorAll('#header, .bb-profile, .bb-sticky-nav'))
                .filter(function (el) { return backgroundAlpha(el) >= SEE_THROUGH; });
            var covers = [bar].concat(bands, Array.prototype.slice.call(document.querySelectorAll(
                '.bb-tile, .thumb-container, .post-image-wrap, .gram-strip img, [data-bb-tune]'
            ))).map(rectOf).filter(onScreen);
            var cards = [];
            Array.prototype.forEach.call(bg.querySelectorAll('.om-card'), function (el, order) {
                var r = rectOf(el);
                if (onScreen(r)) cards.push({ el: el, r: r, order: order, z: parseInt(getComputedStyle(el).zIndex, 10) || 0, points: 0 });
            });
            cards.sort(function (a, b) { return b.z - a.z || b.order - a.order; });
            var inside = function (r, x, y) { return x >= r.left && x < r.right && y >= r.top && y < r.bottom; };
            for (var y = STEP / 2; y < h; y += STEP) {
                for (var x = STEP / 2; x < w; x += STEP) {
                    var hidden = false;
                    for (var c = 0; c < covers.length && !hidden; c++) hidden = inside(covers[c], x, y);
                    if (hidden) continue;
                    for (var k = 0; k < cards.length; k++) {
                        if (inside(cards[k].r, x, y)) { cards[k].points++; break; }
                    }
                }
            }
            var big = Math.hypot(w, h) / 2;
            // Enough of it must show: 5000 square px of a full-size print, less for a smaller one.
            var least = 5000 * Math.pow(set.size / 100, 2);
            inView = cards.filter(function (card) { return card.points > 0; }).map(function (card) { return card.el; });
            cards.forEach(function (card) {
                card.area = card.points * STEP * STEP;
                card.away = Math.hypot(card.r.left + card.r.width / 2 - w / 2, card.r.top + card.r.height / 2 - h / 2) / big;
                if (card.area >= least) visible.push(card);
            });
            // SPECTRUM: a photograph keeps its band for as long as it is in view.
            var held = [0, 0, 0];
            visible.forEach(function (card) {
                if (card.el.bbBand !== undefined) held[card.el.bbBand]++;
            });
            visible.forEach(function (card) {
                if (card.el.bbBand !== undefined) return;
                card.el.bbBand = held.indexOf(Math.min.apply(null, held));
                held[card.el.bbBand]++;
            });
            // METER: thirds of what can be seen. Outside is low, inside is high.
            visible.slice().sort(function (a, b) { return b.away - a.away; }).forEach(function (card, n) {
                card.zone = Math.min(2, Math.floor(n * 3 / visible.length));
                if (set.lowend === 'inside') card.zone = 2 - card.zone;
                card.outer = visible.length > 1 ? 1 - n / (visible.length - 1) : 1;     // 1 = the furthest out
            });
            return visible;
        }

        /** A random order in which the outer photographs tend to come first, by EDGE BIAS. */
        function shuffle(list) {
            return list.map(function (card) {
                return { card: card, turn: Math.pow(Math.random(), 1 / Math.exp(set.edge / 100 * 4 * (card.outer - 0.5))) };
            }).sort(function (a, b) { return b.turn - a.turn; }).map(function (x) { return x.card; });
        }

        /** Would this photograph make a vertical strip of three or more with the ones already chosen? */
        function makesStrip(card, chosen) {
            var mid = function (c) { return { x: (c.r.left + c.r.right) / 2, y: (c.r.top + c.r.bottom) / 2, w: c.r.width, h: c.r.height }; };
            var strip = [mid(card)], left = chosen.map(mid), grew = true;
            while (grew && strip.length < 3) {
                grew = false;
                left = left.filter(function (other) {
                    var touches = strip.some(function (one) {
                        return Math.abs(one.x - other.x) < 0.5 * Math.min(one.w, other.w)
                            && Math.abs(one.y - other.y) < 1.35 * Math.max(one.h, other.h);
                    });
                    if (touches) { strip.push(other); grew = true; }
                    return !touches;
                });
            }
            return strip.length >= 3;
        }

        /** Adds up to `many` of these to the chosen ones, in order, passing over any that would make a strip. */
        function addPicks(chosen, list, many) {
            var last = chosen.length + Math.max(0, many);
            list.forEach(function (card) {
                if (chosen.length < last && chosen.indexOf(card) < 0 && !makesStrip(card, chosen)) chosen.push(card);
            });
            return chosen;
        }

        function lightPhotos(band, strength, now) {
            if (!bg || reducedMotion || lightsOff) return;
            if (now - lastLightAt < (100 - set.often) * 9) return;       // the owner's choice
            var gap = photoGap();
            var ready = findVisible(now).filter(function (card) {
                var since = now - (card.el.bbLitAt || -1e9);
                if (since > RUN_LASTS) card.el.bbRun = 0;
                // SS-2065: a print the wall is swapping for another photograph is never lit.
                return !card.el.classList.contains('bb-hit') && !card.el.hasAttribute('data-swapping') && since >= gap;
            });
            if (!ready.length) return;
            var again = [], mine = [], rest = [], spent = [];
            shuffle(ready).forEach(function (card) {
                var own = set.mode === 'disco' || (set.mode === 'meter' ? card.zone : card.el.bbBand) === band;
                var run = card.el.bbRun || 0;
                (run >= set.repeats ? spent : !own ? rest : run > 0 ? again : mine).push(card);
            });
            var count = again.length + mine.length;
            var want = set.mode === 'meter' ? count * Math.pow(strength, set.expand / 100) * set.imgcount / 8 : set.imgcount * strength;
            // Keep some in hand: a photograph just lit cannot answer the next beat.
            want = Math.max(2, Math.min(Math.round(want), Math.floor(ready.length * 0.6)));
            // REPEATS: up to half of a hit goes to photographs already answering this band,
            // so the same picture is seen to follow the music. Once one has answered
            // REPEATS beats in a row it waits for the others.
            var picks = addPicks([], again, Math.ceil(want / 2));
            addPicks(picks, mine, want - picks.length);
            addPicks(picks, again, want - picks.length);
            // Beside the tiles the wall is only a column or two wide, so the photographs of one
            // band are a column, and a beat used to light it whole. In place of the third in a
            // stack, take one from the next band; a stack only when nothing else is left.
            addPicks(picks, rest, want - picks.length);
            again.concat(mine).forEach(function (card) {
                if (picks.length < want && picks.indexOf(card) < 0) picks.push(card);
            });
            // Borrow only to reach the two that make a hit visible.
            if (picks.length < 2) picks = picks.concat(rest.concat(spent).slice(0, 2 - picks.length));
            // Most hits measure 0.4 and up, so stretch that range: soft must look soft.
            var shown = Math.pow(clamp((strength - 0.3) / 0.7, 0, 1), 0.6).toFixed(3);
            var room = window.innerWidth * window.innerHeight * BIG_FLASH;
            var mayBeBig = !safe() || now - lastBigAt >= SAFE_GAP;
            var area = 0;
            picks.forEach(function (card, n) {
                if (n > 0 && !mayBeBig && area + card.area > room) return;
                area += card.area;
                var el = card.el;
                el.bbLitAt = now;
                el.bbRun = (el.bbRun || 0) + 1;
                el.style.setProperty('--bb-card-e', shown);
                el.classList.add('bb-hit');
                setTimeout(function () { el.classList.remove('bb-hit'); }, Math.max(70, Math.round(set.rise + 40)));
            });
            if (area > room) lastBigAt = now;
            lastLightAt = now;
        }

        function showRing(level, now, dt) {
            if (reducedMotion) return;
            if (lightsOff) level = 0;
            // BDR 70 shows the meter as measured; lower shortens it, higher fills it sooner.
            var len = clamp(level * (set.bdr <= 0 ? 0 : 0.3 + set.bdr / 100), 0, 1) * 100;
            putRing('--bb-bdr-len', len.toFixed(1) + '%');
            ring = len / 100;
            showWall(ring);
            // The marker jumps to a new peak, waits a moment, then slides back.
            if (len >= peak) { peak = len; peakAt = now; }
            else if (now - peakAt > 250) peak = Math.max(len, peak - dt * 100 / set.pipslide);
            // It shrinks away over the last tenth, so nothing is left at the corner in silence.
            var wide = set.pip === 'on' && !lightsOff ? set.pipwidth * Math.min(1, peak / 10) : 0;
            putRing('--bb-pip', peak.toFixed(1) + '%');
            putRing('--bb-pip-w', wide.toFixed(1) + 'px');
            putRing('--bb-pip-colour', meterColour(peak / 100, set.pipbright / 100));
        }

        /**
         * The meter's colour at this point along it, from the stylesheet's own three, so the marker and
         * the ring share one palette: green, turning yellow between 35 and 55, yellow, turning red between
         * 65 and 85, red. Dimmed towards the dark edge beside it.
         */
        var BLENDS = [[0.35, 0.55], [0.65, 0.85]], palette = null;
        function meterColour(at, bright) {
            if (!palette) {
                var css = getComputedStyle(ringHosts[0]);
                palette = ['--bb-meter-low', '--bb-meter-mid', '--bb-meter-high', '--bb-meter-edge'].map(function (name) {
                    var hex = (css.getPropertyValue(name).trim().match(/^#([0-9a-f]{6})$/i) || [0, 'ffffff'])[1];
                    return [0, 2, 4].map(function (i) { return parseInt(hex.substr(i, 2), 16); });
                });
            }
            var from = palette[0], to = palette[0], part = 0;
            if (at >= BLENDS[1][1]) { from = to = palette[2]; }
            else if (at > BLENDS[1][0]) { from = palette[1]; to = palette[2]; part = (at - BLENDS[1][0]) / (BLENDS[1][1] - BLENDS[1][0]); }
            else if (at >= BLENDS[0][1]) { from = to = palette[1]; }
            else if (at > BLENDS[0][0]) { from = palette[0]; to = palette[1]; part = (at - BLENDS[0][0]) / (BLENDS[0][1] - BLENDS[0][0]); }
            return 'rgb(' + from.map(function (v, i) {
                return Math.round(palette[3][i] + (v + (to[i] - v) * part - palette[3][i]) * bright);
            }).join(',') + ')';
        }

        function showPips(bins) {
            if (lightsOff || reducedMotion) bins = null;
            if (vuNodes.length) {
                for (var i = 0; i < vuNodes.length; i++) {
                    var bVal = bins ? clamp(bins[i] / 255, 0, 1) : 0;
                    var px = Math.round(3 + bVal * 17);
                    vuNodes[i].style.height = px + 'px';
                    if (bVal > 0.78) {
                        vuNodes[i].setAttribute('data-level', 'peak');
                    } else if (bVal > 0.35) {
                        vuNodes[i].setAttribute('data-level', 'mid');
                    } else {
                        vuNodes[i].removeAttribute('data-level');
                    }
                }
            }
        }

        function tick() {
            var now = performance.now();
            var dt = clamp(now - lastTickAt, 1, 100);
            lastTickAt = now;
            rafId = 0;
            if (audio.paused || !analyser) {
                showRing(ringMeter(0, dt, set.release), now, dt);
                showPips(null);
                if (ring > 0 || peak > 0 || !audio.paused) rafId = requestAnimationFrame(tick);
                return;
            }
            timeAnalyser.getFloatTimeDomainData(timeData);
            var sq = 0;
            for (var s = 0; s < timeData.length; s++) sq += timeData[s] * timeData[s];
            if (now - visibleAt > 500) findVisible(now);          // the wall needs to know what is in view, hits or not
            showRing(ringMeter(Math.sqrt(sq / timeData.length), dt, set.release), now, dt);

            hitAnalyser.getFloatTimeDomainData(hitData);
            listen(hitData, ctx.currentTime).forEach(function (reading) {
                detect(reading.bins, reading.ms, set.sens / 100, photoGap(), set.gate).forEach(function (hit) {
                    lightPhotos(hit.band, hit.strength, now);
                });
            });

            analyser.getByteFrequencyData(freqData);
            var bins = [];
            var step = Math.max(1, Math.floor(freqData.length / VU_BARS));
            for (var k = 0; k < VU_BARS; k++) bins.push(freqData[Math.min(freqData.length - 1, k * step)]);
            showPips(bins);
            rafId = requestAnimationFrame(tick);
        }

        function startLoop() {
            if (!rafId) rafId = requestAnimationFrame(tick);
        }

        // Inline navigation swaps main for both fetched and cached pages.
        var ringMain = document.querySelector('main[data-inline-content]');
        if (ringMain) {
            var mainParent = ringMain.parentNode;
            new MutationObserver(function () {
                var currentMain = mainParent.querySelector(':scope > main[data-inline-content]');
                if (currentMain === ringMain) return;
                ringMain = currentMain;
                refreshRingHosts();
                palette = null;
                startLoop();
            }).observe(mainParent, { childList: true });
        }

        // Transport events
        if (playBtn) playBtn.addEventListener('click', toggle);
        if (prevBtn) prevBtn.addEventListener('click', function () { step(-1, !audio.paused); });
        if (nextBtn) nextBtn.addEventListener('click', function () { step(1, !audio.paused); });

        if (progEl) {
            function seekAt(clientX) {
                if (!isFinite(audio.duration) || audio.duration <= 0) return;
                var rect = progEl.getBoundingClientRect();
                var ratio = clamp((clientX - rect.left) / Math.max(1, rect.width), 0, 1);
                var time = ratio * audio.duration;
                if (audio.currentTime !== time) audio.currentTime = time;
                playbackSelected = true;
            }

            var seekStartX = 0;
            var seekDragged = false;
            // A touch that moves on the seek strip belongs to the player.
            progEl.addEventListener('touchmove', function (e) {
                if (e.cancelable) e.preventDefault();
            }, { passive: false });
            progEl.addEventListener('click', function (e) { seekAt(e.clientX); });
            progEl.addEventListener('pointerdown', function (e) {
                if (!e.isPrimary || e.button !== 0) return;
                seekStartX = e.clientX;
                seekDragged = false;
                progEl.setPointerCapture(e.pointerId);
            });
            progEl.addEventListener('pointermove', function (e) {
                if (!progEl.hasPointerCapture(e.pointerId)) return;
                if (!seekDragged && Math.abs(e.clientX - seekStartX) < 3) return;
                seekDragged = true;
                seekAt(e.clientX);
            });
            progEl.addEventListener('pointerup', function (e) {
                if (seekDragged && progEl.hasPointerCapture(e.pointerId)) seekAt(e.clientX);
            });
        }

        if (volEl) {
            volEl.addEventListener('input', function () {
                var v = clamp(parseFloat(volEl.value) / 100, 0, 1);
                if (gain) gain.gain.value = v;
                else audio.volume = v;
                try { localStorage.setItem(VOL_KEY, String(v)); } catch (e) {}
            });
        }

        // Music can also be started or stopped from a keyboard or headset.
        audio.addEventListener('play', function () {
            playbackSelected = true;
            updatePlayState(true);
            startLoop();
        });
        audio.addEventListener('pause', function () { updatePlayState(false); });

        function showProgress() {
            if (!isFinite(audio.duration) || audio.duration <= 0) return;
            var pct = clamp((audio.currentTime / audio.duration) * 100, 0, 100);
            if (fillEl) fillEl.style.width = pct.toFixed(2) + '%';
            if (timeEl) timeEl.textContent = fmtTime(audio.currentTime) + ' / ' + fmtTime(audio.duration);
        }
        audio.addEventListener('timeupdate', showProgress);
        audio.addEventListener('loadedmetadata', function () {
            resumeAfterMetadata();
            showProgress();
        });

        audio.addEventListener('ended', function () {
            if (tracks.length > 1) {
                step(1, true);
            } else if (root.getAttribute('data-bb-loop') === '1') {
                audio.currentTime = 0;
                play();
            } else {
                updatePlayState(false);
            }
        });

        // SCROLL TIME: someone listening is still here, even with their hands off the mouse. The
        // site's own counter takes these two signals. It stops counting by itself when the tab is
        // hidden; this stops it when another window is in front, or the music is not playing.
        var sounding = false, listening = false;
        function tellListening() {
            var now = sounding && document.visibilityState === 'visible' && document.hasFocus();
            if (now === listening) return;
            listening = now;
            window.dispatchEvent(new CustomEvent('snapsmack:engagement-' + (now ? 'start' : 'stop'), { detail: { source: 'music' } }));
        }
        audio.addEventListener('playing', function () { sounding = true; tellListening(); });
        ['pause', 'ended', 'waiting', 'emptied', 'error'].forEach(function (name) {
            audio.addEventListener(name, function () { sounding = false; tellListening(); });
        });
        ['focus', 'blur'].forEach(function (name) { window.addEventListener(name, tellListening); });
        document.addEventListener('visibilitychange', function () {
            tellListening();
            if (!leavingPage && document.visibilityState === 'hidden') rememberPlayback();
        });
        window.addEventListener('pagehide', function () {
            rememberPlayback();
            leavingPage = true;
            audio.pause();
        });
        window.addEventListener('pageshow', function (event) {
            leavingPage = false;
            if (event.persisted) restorePlayback();
        });

        ['scroll', 'resize'].forEach(function (name) {
            window.addEventListener(name, function () { visibleAt = -1e9; }, { passive: true });
        });

        buildPanel();
        applySettings();
        updatePlayState(false);
        deal(-1);
        if (!restorePlayback()) {
            setTrack(order[0] || 0, false);
            playbackSelected = false;
        }

        window.SmackMusic = {
            play: play,
            pause: pause,
            toggle: toggle,
            next: function () { step(1, !audio.paused); },
            prev: function () { step(-1, !audio.paused); },
            setPlaylist: setPlaylist,
            setTrack: function (i, auto) { setTrack(i, !!auto); },
            hit: function (band, strength) { lightPhotos(band, clamp(strength, 0, 1), performance.now()); },
            level: function (share) { showRing(clamp(share, 0, 1), performance.now(), 16); },
            trackCount: function () { return tracks.length; }
        };
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

// ===== SNAPSMACK EOF =====
