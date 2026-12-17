/**
 * SNAPSMACK — BEATBOX Audio Player & Musical Mayhem Engine
 * assets/js/ss-engine-beatbox-viz.js
 *
 * Self-contained HTML5 <audio> + Web Audio AnalyserNode engine.
 * - Renders & drives the docked hardware transport bar ([data-beatbox-bar])
 *   with an inline 16-bar micro-VU meter ([data-bb="vu"]).
 * - Drives Musical Mayhem ([data-beatbox-bg] .om-card):
 *     * Random 1-3 background print blooms (.bb-hit) on beat/bass hits
 *     * Spatial duotone peak ripple (data-bb-ripple="peak") when smoothed VU
 *       crosses peakThreshold, with cooldown so it never strobes.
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
    var VU_BARS = 16;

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

        var peakThreshold = parseFloat(root.getAttribute('data-bb-peak-threshold') || '0.78');
        if (!isFinite(peakThreshold) || peakThreshold <= 0.1 || peakThreshold >= 1) peakThreshold = 0.78;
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
        var tuneBar = document.querySelector('[data-bb-tune]');
        var modeEl = tuneBar ? tuneBar.querySelector('[data-bb="mode"]') : null;
        var restEl = tuneBar ? tuneBar.querySelector('[data-bb="rest"]') : null;
        var riseEl = tuneBar ? tuneBar.querySelector('[data-bb="rise"]') : null;
        var fallEl = tuneBar ? tuneBar.querySelector('[data-bb="fall"]') : null;
        var gapEl = tuneBar ? tuneBar.querySelector('[data-bb="gap"]') : null;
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
        var fallMs = readNum(fallEl, 650, 250, 1800);
        var minGapMs = Math.max(350, readNum(gapEl, 350, 350, 900));
        var imgCountMax = Math.round(readNum(imgCountEl, 8, 1, 24));
        var brightBoost = readNum(boostEl, 125, 100, 200) / 100;
        var sensitivity = readNum(sensEl, 55, 0, 100) / 100;
        var bdrSens = readNum(bdrEl, 70, 0, 100) / 100;

        function syncTuneCss() {
            bgMode = modeEl ? modeEl.value : 'spectrum';
            restPct = readNum(restEl, 28, 8, 100);
            riseMs = readNum(riseEl, 45, 20, 150);
            fallMs = readNum(fallEl, 650, 250, 1800);
            minGapMs = Math.max(350, readNum(gapEl, 350, 350, 900));
            imgCountMax = Math.round(readNum(imgCountEl, 8, 1, 24));
            brightBoost = readNum(boostEl, 125, 100, 200) / 100;
            sensitivity = readNum(sensEl, 55, 0, 100) / 100;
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
                    'ms · GAP ' + Math.round(minGapMs) + 'ms · IMG ' + imgCountMax +
                    ' · BOOST ' + brightBoost.toFixed(2) + 'x · SENS ' + Math.round(sensitivity * 100) +
                    '% · BDR ' + Math.round(bdrSens * 100) + '%';
            }
        }
        syncTuneCss();
        [modeEl, restEl, riseEl, fallEl, gapEl, imgCountEl, boostEl, sensEl, bdrEl].forEach(function (el) {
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

        var idx = 0;
        var ctx = null;
        var analyser = null;
        var timeAnalyser = null;
        var freqData = null;
        var timeData = null;
        var rafId = 0;
        var vuSmooth = 0;
        var bdrSmooth = 0;
        var recentPeak = 0.25;
        var recentFloor = 0.05;
        var prevB = 0, prevM = 0, prevH = 0;
        var fluxHist = [[], [], []];
        var prevHit = [0, 0, 0];
        var lastBeatAt = 0;
        var lastRippleAt = 0;
        var rippleTimer = 0;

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
                var src = ctx.createMediaElementSource(audio);
                src.connect(analyser);
                analyser.connect(timeAnalyser);
                timeAnalyser.connect(ctx.destination);
                freqData = new Uint8Array(analyser.frequencyBinCount);
                timeData = new Float32Array(timeAnalyser.fftSize);
                return true;
            } catch (e) {
                analyser = null;
                timeAnalyser = null;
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

        function triggerBandCards(bandIdx, strength, count) {
            if (!bg || reducedMotion) return;
            var cards = bg.querySelectorAll('.om-card');
            if (!cards.length) return;
            var pool = [];
            if (bgMode === 'disco') {
                for (var i = 0; i < cards.length; i++) pool.push(cards[i]);
            } else if (bgMode === 'meter') {
                var cx = (window.innerWidth || 1280) * 0.5;
                var cy = (window.innerHeight || 800) * 0.5;
                var maxR = Math.sqrt(cx * cx + cy * cy) || 800;
                for (var j = 0; j < cards.length; j++) {
                    var rect = cards[j].getBoundingClientRect();
                    var dx = (rect.left + rect.width * 0.5) - cx;
                    var dy = (rect.top + rect.height * 0.5) - cy;
                    var r = clamp(Math.sqrt(dx * dx + dy * dy) / maxR, 0, 1);
                    // Outer = low (0), middle = mid (1), inner = high (2)
                    var zone = r >= 0.62 ? 0 : (r >= 0.34 ? 1 : 2);
                    if (zone === bandIdx) pool.push(cards[j]);
                }
            } else {
                // SPECTRUM: fixed band assignment spread through the pile
                for (var k = 0; k < cards.length; k++) {
                    if ((k % 3) === bandIdx) pool.push(cards[k]);
                }
            }
            if (!pool.length) pool = Array.prototype.slice.call(cards);
            var energy = clamp(strength, 0.15, 1.0);
            var targetCount = bgMode === 'meter'
                ? Math.min(pool.length, Math.max(1, Math.round(pool.length * energy)))
                : Math.min(pool.length, Math.max(1, count));
            var holdMs = Math.max(80, Math.round(riseMs + 40));
            for (var n = 0; n < targetCount; n++) {
                var pick = pool[Math.floor(Math.random() * pool.length)];
                if (!pick) continue;
                pick.style.setProperty('--bb-card-e', energy.toFixed(3));
                if (!pick.classList.contains('bb-hit')) {
                    pick.classList.add('bb-hit');
                    (function (el) {
                        setTimeout(function () {
                            el.classList.remove('bb-hit');
                            el.style.removeProperty('--bb-card-e');
                        }, holdMs);
                    })(pick);
                }
            }
        }

        function triggerDuotoneRipple() {
            if (!bg || reducedMotion) return;
            var now = Date.now();
            if (now - lastRippleAt < Math.max(350, minGapMs)) return;
            lastRippleAt = now;

            var cards = bg.querySelectorAll('.om-card');
            var cx = (window.innerWidth || 1280) * 0.5;
            var cy = (window.innerHeight || 800) * 0.5;
            var maxR = Math.sqrt(cx * cx + cy * cy) || 800;
            for (var i = 0; i < cards.length; i++) {
                var rect = cards[i].getBoundingClientRect();
                var dx = (rect.left + rect.width * 0.5) - cx;
                var dy = (rect.top + rect.height * 0.5) - cy;
                var distRatio = clamp(Math.sqrt(dx * dx + dy * dy) / maxR, 0, 1);
                cards[i].style.transitionDelay = Math.round(distRatio * 200) + 'ms';
            }
            bg.setAttribute('data-bb-ripple', 'peak');
            if (rippleTimer) clearTimeout(rippleTimer);
            rippleTimer = setTimeout(function () {
                bg.removeAttribute('data-bb-ripple');
                for (var j = 0; j < cards.length; j++) {
                    cards[j].style.transitionDelay = '';
                }
            }, Math.max(280, Math.round(fallMs * 0.6)));
        }

        function medianAndMad(arr) {
            if (!arr.length) return { med: 0, mad: 0 };
            var sorted = arr.slice().sort(function (a, b) { return a - b; });
            var midIdx = Math.floor(sorted.length / 2);
            var med = sorted[midIdx];
            var devs = [];
            for (var i = 0; i < sorted.length; i++) devs.push(Math.abs(sorted[i] - med));
            devs.sort(function (a, b) { return a - b; });
            return { med: med, mad: devs[Math.floor(devs.length / 2)] || 0 };
        }

        function bandOnset(bandIdx, flux, rawBand) {
            if (sensitivity <= 0.001 || rawBand <= 0.05) return 0;
            var hist = fluxHist[bandIdx];
            var stats = medianAndMad(hist);
            hist.push(flux);
            if (hist.length > 32) hist.shift();
            var k = clamp(3.2 - sensitivity * 2.2, 0.9, 3.2);
            var thresh = Math.max(0.035, stats.med + k * stats.mad);
            if (flux <= thresh) return 0;
            return clamp((flux - thresh) / Math.max(0.12, 0.40 - sensitivity * 0.20), 0.15, 1);
        }

        function applyVisualLevel(vuLevel, bassLevel, bins, midLevel, highLevel) {
            var rawV = clamp(vuLevel, 0, 1);
            var rawB = clamp(bassLevel, 0, 1);
            var rawM = clamp(midLevel !== undefined ? midLevel : vuLevel * 0.85, 0, 1);
            var rawH = clamp(highLevel !== undefined ? highLevel : vuLevel * 0.7, 0, 1);

            var fB = Math.max(0, rawB - prevB); prevB = rawB;
            var fM = Math.max(0, rawM - prevM); prevM = rawM;
            var fH = Math.max(0, rawH - prevH); prevH = rawH;

            var hitB = bandOnset(0, fB, rawB);
            var hitM = bandOnset(1, fM, rawM);
            var hitH = bandOnset(2, fH, rawH);

            // Track's own recent range for full-swing border meter + fast ~220ms release
            if (rawV > 0.005) {
                recentPeak = rawV > recentPeak ? rawV : recentPeak * 0.992 + rawV * 0.008;
                recentFloor = rawV < recentFloor ? rawV : recentFloor * 0.985 + rawV * 0.015;
            }
            var spanR = Math.max(0.12, recentPeak - recentFloor);
            var rangedV = rawV <= 0.005 ? 0 : clamp((rawV - recentFloor) / spanR, 0, 1);
            var bdrIn = (bdrSens <= 0.001 || rawV <= 0.005) ? 0 : clamp(rangedV * (0.35 + bdrSens * 0.85), 0, 1);
            bdrSmooth = bdrIn > bdrSmooth ? bdrSmooth + (bdrIn - bdrSmooth) * 0.88 : bdrSmooth * 0.72;
            if (bdrSmooth < 0.01) bdrSmooth = 0;

            var peakHit = Math.max(hitB, hitM, hitH);
            vuSmooth = peakHit > vuSmooth ? peakHit : vuSmooth * 0.58;

            if (!reducedMotion) {
                var bdrLen = Math.round(bdrSmooth * 100);
                var targets = bg ? [root, bg] : [root];
                for (var t = 0; t < targets.length; t++) {
                    targets[t].style.setProperty('--bb-vu', vuSmooth.toFixed(3));
                    targets[t].style.setProperty('--bb-bdr-len', bdrLen + '%');
                    targets[t].style.setProperty('--bb-bdr-on', bdrSmooth > 0.01 ? '1' : '0');
                }
            }

            if (vuNodes.length) {
                for (var i = 0; i < vuNodes.length; i++) {
                    var bVal = bins ? clamp(bins[i] / 255, 0, 1) : clamp(vuSmooth * (0.65 + 0.35 * Math.sin((i + 1) * 0.6)), 0, 1);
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

            var now = Date.now();
            var capGap = Math.max(350, minGapMs);
            var winBand = hitB >= hitM && hitB >= hitH ? 0 : (hitM >= hitH ? 1 : 2);
            var winStrength = Math.max(hitB, hitM, hitH);
            if (sensitivity > 0.001 && winStrength > 0.15 && winStrength > prevHit[winBand] && now - lastBeatAt >= capGap) {
                lastBeatAt = now;
                var hitCount = Math.max(1, Math.round(imgCountMax * winStrength));
                triggerBandCards(winBand, winStrength, hitCount);
            }
            prevHit[0] = hitB; prevHit[1] = hitM; prevHit[2] = hitH;

            if (sensitivity > 0.001 && (winStrength >= peakThreshold || rawV >= 0.90)) {
                triggerDuotoneRipple();
            }
        }

        function tick() {
            if (audio.paused) {
                rafId = 0;
                if (vuSmooth > 0.01 || bdrSmooth > 0.01) {
                    applyVisualLevel(0, 0, null, 0, 0);
                    rafId = requestAnimationFrame(tick);
                }
                return;
            }
            var vu = 0;
            var bass = 0;
            var mid = 0;
            var high = 0;
            var barBins = null;
            if (analyser && freqData) {
                analyser.getByteFrequencyData(freqData);
                if (timeAnalyser && timeData) {
                    timeAnalyser.getFloatTimeDomainData(timeData);
                    var sq = 0;
                    for (var s = 0; s < timeData.length; s++) sq += timeData[s] * timeData[s];
                    var rms = Math.sqrt(sq / timeData.length);
                    var db = 20 * Math.log10(Math.max(rms, 1e-6));
                    vu = clamp((db + 40) / 34, 0, 1);
                }
                var bassSum = 0;
                var bassCount = Math.min(8, freqData.length);
                for (var b = 0; b < bassCount; b++) bassSum += freqData[b];
                bass = bassSum / (bassCount * 255);
                var midSum = 0;
                for (var m = 8; m < Math.min(24, freqData.length); m++) midSum += freqData[m];
                mid = midSum / (16 * 255);
                var highSum = 0;
                for (var h = 24; h < Math.min(64, freqData.length); h++) highSum += freqData[h];
                high = highSum / (40 * 255);
                if (!timeAnalyser) vu = Math.max(bass, mid, high);
                barBins = [];
                var step = Math.max(1, Math.floor(freqData.length / VU_BARS));
                for (var k = 0; k < VU_BARS; k++) {
                    barBins.push(freqData[Math.min(freqData.length - 1, k * step)]);
                }
            }
            applyVisualLevel(vu, bass, barBins, mid, high);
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
                audio.volume = v;
                try { localStorage.setItem(VOL_KEY, String(v)); } catch (e) {}
            });
        }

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

        updatePlayState(false);
        setTrack(0, false);

        window.SmackBeatbox = {
            play: play,
            pause: pause,
            toggle: toggle,
            next: function () { setTrack(idx + 1, !audio.paused); },
            prev: function () { setTrack(idx - 1, !audio.paused); },
            setTrack: function (i, auto) { setTrack(i, !!auto); },
            injectLevel: function (vu, bass) { applyVisualLevel(clamp(vu, 0, 1), clamp(bass || vu, 0, 1), null); },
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
