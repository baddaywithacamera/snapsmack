/**
 * SNAPSMACK — BEATBOX Audio Player & Musical Mayhem Engine
 * assets/js/ss-engine-beatbox-viz.js
 *
 * Self-contained HTML5 <audio> + Web Audio AnalyserNode engine.
 * - Renders & drives the docked hardware transport bar ([data-beatbox-bar])
 *   with an inline 16-bar micro-VU meter ([data-bb="vu"]).
 * - Drives Musical Mayhem ([data-beatbox-bg] .om-card): each beat lights
 *   background photographs, chosen only from the ones the visitor can see.
 * - Drives the level ring around each tile (--bb-bdr-len).
 *
 * FLASH SAFETY, in code and not adjustable: one band cannot hit twice, and one
 * photograph cannot light twice, within PHOTO_GAP. A hit that would light more
 * than BIG_FLASH of the screen gets that area only once per PHOTO_GAP; in between,
 * a hit lights only as many photographs as fit, and always at least one. The area
 * counted is the photographs that can be seen, not the ring or the small meter.
 *
 * Activated by: require_scripts[] = 'smack-beatbox-viz' in skin manifest.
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
    var PHOTO_GAP = 350;      // ms, safety limit: under three flashes a second
    var BIG_FLASH = 0.12;     // share of the screen that counts as a big flash

    /**
     * Beat detector. Feed it the 60 readings a second that makeListener returns.
     * Silence gate: a band quieter than -62 dB never hits, whatever SENS says.
     * Returns the hits in that frame: [{band: 0 low | 1 mid | 2 high, strength: 0..1}].
     * SENS (0..1) changes the threshold only. Nothing about the display can silence a hit.
     */
    function makeBeatDetector(sampleRate) {
        var HZ = sampleRate / 1024, GAP = 350;             // ms, the safety limit: per band, never lower
        var bands = [[40, 130], [300, 2500], [5000, 11000]].map(function (r) {
            return { lo: Math.max(1, Math.round(r[0] / HZ)), hi: Math.round(r[1] / HZ), flux: [], level: [], peak: -90, last: -1e9 };
        });
        var older = null, old = null;
        function db(v) { return -90 + v * 80 / 255; }
        function median(a) { var s = a.slice().sort(function (x, y) { return x - y; }); return s[s.length >> 1]; }
        return function (frame, nowMs, sens) {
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
                if (f[m] < need || f[m] < f[m - 1] || f[m] <= f[m + 1] || level < -62 || nowMs - b.last < GAP) return;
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
     * Border meter for BEATBOX. rms = square root of the mean square of
     * getFloatTimeDomainData, fftSize 1024, taken BEFORE the volume control.
     * dt = milliseconds since the last call. Returns 0..1, the share of the ring lit.
     * The ring spans the track's own recent range, so it reaches both ends on real music.
     */
    function makeRingMeter() {
        var top = -20, bottom = -32, lit = 0;
        return function (rms, dt) {
            var db = 20 * Math.log10(Math.max(rms, 1e-5));
            top = db > top ? db : Math.max(-45, top - dt * 0.0015);   // loudest lately, falling 1.5 dB a second
            bottom = db < bottom ? db : bottom + dt * 0.004;          // quietest lately, rising 4 dB a second
            bottom = Math.min(top - 7, Math.max(top - 16, bottom));   // never a wider or narrower scale than this
            var want = db < -55 ? 0 : Math.max(0, Math.min(1, (db - bottom) / (top - bottom)));
            want = want * want * (3 - 2 * want);                       // spend less time in the middle
            lit = want > lit ? want + (lit - want) * Math.exp(-dt / 12) : Math.max(want, lit * Math.exp(-dt / 50));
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
        if (!raw && window.SMACK_CONFIG && window.SMACK_CONFIG.beatbox && Array.isArray(window.SMACK_CONFIG.beatbox.tracks)) {
            return window.SMACK_CONFIG.beatbox.tracks;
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

    function init() {
        var root = document.querySelector('[data-beatbox]');
        var bar = document.querySelector('[data-beatbox-bar]');
        if (!root || !bar) return;

        var bg = document.querySelector('[data-beatbox-bg]');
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
        var lightsBtn = bar.querySelector('[data-bb="lights"]');
        var tuneBar = document.querySelector('[data-bb-tune]');
        var modeEl = tuneBar ? tuneBar.querySelector('[data-bb="mode"]') : null;
        var restEl = tuneBar ? tuneBar.querySelector('[data-bb="rest"]') : null;
        var riseEl = tuneBar ? tuneBar.querySelector('[data-bb="rise"]') : null;
        var fallEl = tuneBar ? tuneBar.querySelector('[data-bb="fall"]') : null;
        var oftenEl = tuneBar ? tuneBar.querySelector('[data-bb="often"]') : null;
        var imgCountEl = tuneBar ? tuneBar.querySelector('[data-bb="imgcount"]') : null;
        var boostEl = tuneBar ? tuneBar.querySelector('[data-bb="boost"]') : null;
        var sensEl = tuneBar ? tuneBar.querySelector('[data-bb="sens"]') : null;
        var bdrEl = tuneBar ? tuneBar.querySelector('[data-bb="bdr"]') : null;
        var readoutEl = tuneBar ? tuneBar.querySelector('[data-bb="readout"]') : null;

        function readNum(el, fallback, minV, maxV) {
            if (!el) return fallback;
            var v = parseFloat(el.value);
            return isFinite(v) ? clamp(v, minV, maxV) : fallback;
        }
        var bgMode = modeEl ? modeEl.value : 'spectrum';
        var restPct = readNum(restEl, 28, 8, 100);
        var riseMs = readNum(riseEl, 45, 20, 150);
        var fallMs = readNum(fallEl, 450, 250, 1800);
        var often = readNum(oftenEl, 100, 0, 100);
        var imgCountMax = Math.round(readNum(imgCountEl, 8, 1, 24));
        var brightBoost = readNum(boostEl, 125, 100, 200) / 100;
        var sensitivity = readNum(sensEl, 65, 0, 100) / 100;
        var bdrSens = readNum(bdrEl, 70, 0, 100) / 100;

        function syncTuneCss() {
            bgMode = modeEl ? modeEl.value : 'spectrum';
            restPct = readNum(restEl, 28, 8, 100);
            riseMs = readNum(riseEl, 45, 20, 150);
            fallMs = readNum(fallEl, 450, 250, 1800);
            often = readNum(oftenEl, 100, 0, 100);
            imgCountMax = Math.round(readNum(imgCountEl, 8, 1, 24));
            brightBoost = readNum(boostEl, 125, 100, 200) / 100;
            sensitivity = readNum(sensEl, 65, 0, 100) / 100;
            bdrSens = readNum(bdrEl, 70, 0, 100) / 100;
            if (bg) {
                bg.style.setProperty('--bb-rest', (restPct / 100).toFixed(2));
                bg.style.setProperty('--bb-rise', Math.round(riseMs) + 'ms');
                bg.style.setProperty('--bb-fall', Math.round(fallMs) + 'ms');
                bg.style.setProperty('--bb-boost', brightBoost.toFixed(2));
            }
            if (readoutEl) {
                readoutEl.textContent =
                    bgMode.toUpperCase() + ' · REST ' + Math.round(restPct) +
                    '% · RISE ' + Math.round(riseMs) + 'ms · FALL ' + Math.round(fallMs) +
                    'ms · OFTEN ' + Math.round(often) + '% · IMG ' + imgCountMax +
                    ' · BOOST ' + brightBoost.toFixed(2) + 'x · SENS ' + Math.round(sensitivity * 100) +
                    '% · BDR ' + Math.round(bdrSens * 100) + '%';
            }
        }
        syncTuneCss();
        [modeEl, restEl, riseEl, fallEl, oftenEl, imgCountEl, boostEl, sensEl, bdrEl].forEach(function (el) {
            if (el) {
                el.addEventListener('input', syncTuneCss);
                el.addEventListener('change', syncTuneCss);
            }
        });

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

        // A visitor's own switch, kept in their browser. Only this button turns the
        // lights back on: Play must not, or a visitor who needs them off would get
        // them again every time they started the music.
        var lightsOff = false;
        try { lightsOff = localStorage.getItem(DARK_KEY) === '1'; } catch (e) {}
        function showLightsButton() {
            if (!lightsBtn) return;
            lightsBtn.textContent = lightsOff ? 'Lights on' : 'Lights off';
            lightsBtn.hidden = !!reducedMotion;         // already off: the computer asks for no motion
        }
        showLightsButton();
        if (lightsBtn) {
            lightsBtn.addEventListener('click', function () {
                lightsOff = !lightsOff;
                if (lightsOff) showPips(null);
                try { localStorage.setItem(DARK_KEY, lightsOff ? '1' : '0'); } catch (e) {}
                showLightsButton();
                if (!lightsOff) return;
                root.style.setProperty('--bb-bdr-len', '0%');
                Array.prototype.forEach.call(document.querySelectorAll('.om-card.bb-hit'), function (el) {
                    el.classList.remove('bb-hit');
                });
            });
        }

        var idx = 0;
        var ctx = null;
        var analyser = null;
        var timeAnalyser = null;
        var freqData = null;
        var timeData = null;
        var rafId = 0;
        var ring = 0;
        var hitAnalyser = null;
        var hitData = null;
        var gain = null;
        var listen = null;
        var detect = null;
        var ringMeter = makeRingMeter();
        var lastTickAt = 0;
        var lastLightAt = -1e9;
        var lastBigAt = -1e9;
        var visible = [];
        var visibleAt = -1e9;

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

        function setTrack(newIndex, autoplay) {
            if (!tracks.length) {
                if (titleEl) titleEl.textContent = 'No audio tracks loaded';
                if (artistEl) artistEl.textContent = 'BEATBOX';
                if (playBtn) playBtn.disabled = true;
                if (prevBtn) prevBtn.disabled = true;
                if (nextBtn) nextBtn.disabled = true;
                return;
            }
            idx = ((newIndex % tracks.length) + tracks.length) % tracks.length;
            var t = tracks[idx];
            var srcUrl = (t.src || t.url || '').trim();
            if (/^https?:\/\//i.test(srcUrl) && srcUrl.indexOf(location.origin) !== 0) {
                audio.crossOrigin = 'anonymous';
            } else {
                audio.removeAttribute('crossorigin');
            }
            audio.src = srcUrl;
            if (titleEl) titleEl.textContent = String(t.title || 'Untitled Track');
            if (artistEl) artistEl.textContent = String(t.artist || 'BEATBOX');
            if (artEl) {
                artEl.style.backgroundImage = t.art && isSafeAudioUrl(t.art) ? 'url("' + encodeURI(t.art) + '")' : '';
            }
            if (fillEl) fillEl.style.width = '0%';
            if (timeEl) timeEl.textContent = '0:00 / 0:00';
            if (autoplay) play();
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
            var covers = [bar].concat(Array.prototype.slice.call(document.querySelectorAll(
                '#header, .bb-tile, .thumb-container, .post-image-wrap, .gram-strip img, [data-bb-tune]'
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
            cards.forEach(function (card) {
                card.area = card.points * STEP * STEP;
                card.away = Math.hypot(card.r.left + card.r.width / 2 - w / 2, card.r.top + card.r.height / 2 - h / 2) / big;
                if (card.area >= 5000) visible.push(card);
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
            });
            return visible;
        }

        function shuffle(list) {
            for (var i = list.length - 1; i > 0; i--) {
                var j = Math.floor(Math.random() * (i + 1));
                var held = list[i]; list[i] = list[j]; list[j] = held;
            }
            return list;
        }

        function lightPhotos(band, strength, now) {
            if (!bg || reducedMotion || lightsOff) return;
            if (now - lastLightAt < (100 - often) * 9) return;       // OFTEN, the owner's choice
            var ready = findVisible(now).filter(function (card) {
                return !card.el.classList.contains('bb-hit') && now - (card.el.bbLitAt || -1e9) >= PHOTO_GAP;
            });
            if (!ready.length) return;
            var mine = [], rest = [];
            shuffle(ready).forEach(function (card) {
                var own = bgMode === 'disco' || (bgMode === 'meter' ? card.zone : card.el.bbBand) === band;
                (own ? mine : rest).push(card);
            });
            var want = bgMode === 'meter' ? mine.length * strength * imgCountMax / 8 : imgCountMax * strength;
            // Keep some in hand: a photograph just lit cannot answer the next beat.
            want = Math.max(2, Math.min(Math.round(want), Math.floor(ready.length * 0.6)));
            // Borrow from the other bands only to reach the two that make a hit visible.
            var picks = mine.slice(0, want).concat(rest.slice(0, Math.max(0, 2 - mine.length)));
            // Most hits measure 0.4 and up, so stretch that range: soft must look soft.
            var shown = clamp((strength - 0.3) / 0.7, 0, 1).toFixed(3);
            var room = window.innerWidth * window.innerHeight * BIG_FLASH;
            var mayBeBig = now - lastBigAt >= PHOTO_GAP;
            var area = 0;
            picks.forEach(function (card, n) {
                if (n > 0 && !mayBeBig && area + card.area > room) return;
                area += card.area;
                var el = card.el;
                el.bbLitAt = now;
                el.style.setProperty('--bb-card-e', shown);
                el.classList.add('bb-hit');
                setTimeout(function () { el.classList.remove('bb-hit'); }, Math.max(80, Math.round(riseMs + 40)));
            });
            if (area > room) lastBigAt = now;
            lastLightAt = now;
        }

        function showRing(level) {
            ring = level;
            if (reducedMotion) return;
            if (lightsOff) level = 0;
            // BDR 70 shows the meter as measured; lower shortens it, higher fills it sooner.
            var len = (clamp(level * (bdrSens <= 0.001 ? 0 : 0.3 + bdrSens), 0, 1) * 100).toFixed(1) + '%';
            root.style.setProperty('--bb-bdr-len', len);
        }

        function showPips(bins) {
            if (lightsOff) bins = null;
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
                showRing(ringMeter(0, dt));
                showPips(null);
                if (ring > 0 || !audio.paused) rafId = requestAnimationFrame(tick);
                return;
            }
            timeAnalyser.getFloatTimeDomainData(timeData);
            var sq = 0;
            for (var s = 0; s < timeData.length; s++) sq += timeData[s] * timeData[s];
            showRing(ringMeter(Math.sqrt(sq / timeData.length), dt));

            hitAnalyser.getFloatTimeDomainData(hitData);
            listen(hitData, ctx.currentTime).forEach(function (reading) {
                detect(reading.bins, reading.ms, sensitivity).forEach(function (hit) {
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

        // Transport events
        if (playBtn) playBtn.addEventListener('click', toggle);
        if (prevBtn) prevBtn.addEventListener('click', function () { setTrack(idx - 1, !audio.paused); });
        if (nextBtn) nextBtn.addEventListener('click', function () { setTrack(idx + 1, !audio.paused); });

        if (progEl) {
            progEl.addEventListener('click', function (e) {
                if (!isFinite(audio.duration) || audio.duration <= 0) return;
                var rect = progEl.getBoundingClientRect();
                var ratio = clamp((e.clientX - rect.left) / Math.max(1, rect.width), 0, 1);
                audio.currentTime = ratio * audio.duration;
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
        audio.addEventListener('play', function () { updatePlayState(true); startLoop(); });
        audio.addEventListener('pause', function () { updatePlayState(false); });

        audio.addEventListener('timeupdate', function () {
            if (!isFinite(audio.duration) || audio.duration <= 0) return;
            var pct = clamp((audio.currentTime / audio.duration) * 100, 0, 100);
            if (fillEl) fillEl.style.width = pct.toFixed(2) + '%';
            if (timeEl) timeEl.textContent = fmtTime(audio.currentTime) + ' / ' + fmtTime(audio.duration);
        });

        audio.addEventListener('loadedmetadata', function () {
            if (timeEl) timeEl.textContent = '0:00 / ' + fmtTime(audio.duration);
        });

        audio.addEventListener('ended', function () {
            if (tracks.length > 1) {
                setTrack(idx + 1, true);
            } else if (root.getAttribute('data-bb-loop') === '1') {
                audio.currentTime = 0;
                play();
            } else {
                updatePlayState(false);
            }
        });

        ['scroll', 'resize'].forEach(function (name) {
            window.addEventListener(name, function () { visibleAt = -1e9; }, { passive: true });
        });

        updatePlayState(false);
        setTrack(0, false);

        window.SmackBeatbox = {
            play: play,
            pause: pause,
            toggle: toggle,
            next: function () { setTrack(idx + 1, !audio.paused); },
            prev: function () { setTrack(idx - 1, !audio.paused); },
            setTrack: function (i, auto) { setTrack(i, !!auto); },
            hit: function (band, strength) { lightPhotos(band, clamp(strength, 0, 1), performance.now()); },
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
