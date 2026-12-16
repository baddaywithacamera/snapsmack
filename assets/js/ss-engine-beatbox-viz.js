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
        var freqData = null;
        var rafId = 0;
        var vuSmooth = 0;
        var bassPrev = 0;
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
                analyser.smoothingTimeConstant = 0.78;
                var src = ctx.createMediaElementSource(audio);
                src.connect(analyser);
                analyser.connect(ctx.destination);
                freqData = new Uint8Array(analyser.frequencyBinCount);
                return true;
            } catch (e) {
                analyser = null;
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

        function triggerBeatBlooms() {
            if (!bg || reducedMotion) return;
            var cards = bg.querySelectorAll('.om-card');
            if (!cards.length) return;
            var count = Math.min(cards.length, 1 + Math.floor(Math.random() * 3));
            for (var i = 0; i < count; i++) {
                var pick = cards[Math.floor(Math.random() * cards.length)];
                if (!pick || pick.classList.contains('bb-hit')) continue;
                pick.classList.add('bb-hit');
                (function (el) {
                    setTimeout(function () {
                        el.classList.remove('bb-hit');
                    }, 90);
                })(pick);
            }
        }

        function triggerDuotoneRipple() {
            if (!bg || reducedMotion) return;
            var now = Date.now();
            if (now - lastRippleAt < 900) return;
            lastRippleAt = now;

            var cards = bg.querySelectorAll('.om-card');
            var h = window.innerHeight || 900;
            for (var i = 0; i < cards.length; i++) {
                var rect = cards[i].getBoundingClientRect();
                var distRatio = clamp(1 - (rect.top + rect.height * 0.5) / h, 0, 1);
                cards[i].style.transitionDelay = Math.round(distRatio * 280) + 'ms';
            }
            bg.setAttribute('data-bb-ripple', 'peak');
            if (rippleTimer) clearTimeout(rippleTimer);
            rippleTimer = setTimeout(function () {
                bg.removeAttribute('data-bb-ripple');
                for (var j = 0; j < cards.length; j++) {
                    cards[j].style.transitionDelay = '';
                }
            }, 650);
        }

        function applyVisualLevel(vuLevel, bassLevel, bins) {
            // Fast attack, slow decay VU envelope
            if (vuLevel > vuSmooth) {
                vuSmooth = vuSmooth + (vuLevel - vuSmooth) * 0.45;
            } else {
                vuSmooth = vuSmooth * 0.88 + vuLevel * 0.12;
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
            if ((bassLevel - bassPrev > 0.12 || bassLevel > 0.68) && now - lastBeatAt > 150) {
                lastBeatAt = now;
                triggerBeatBlooms();
            }
            bassPrev = bassLevel;

            if (vuSmooth >= peakThreshold) {
                triggerDuotoneRipple();
            }
        }

        function tick() {
            if (audio.paused) {
                rafId = 0;
                if (vuSmooth > 0.01) {
                    applyVisualLevel(0, 0, null);
                    rafId = requestAnimationFrame(tick);
                }
                return;
            }
            var vu = 0;
            var bass = 0;
            var barBins = null;
            if (analyser && freqData) {
                analyser.getByteFrequencyData(freqData);
                var sum = 0;
                for (var i = 0; i < freqData.length; i++) sum += freqData[i];
                vu = sum / (freqData.length * 255);
                var bassSum = 0;
                var bassCount = Math.min(8, freqData.length);
                for (var b = 0; b < bassCount; b++) bassSum += freqData[b];
                bass = bassSum / (bassCount * 255);
                barBins = [];
                var step = Math.max(1, Math.floor(freqData.length / VU_BARS));
                for (var k = 0; k < VU_BARS; k++) {
                    barBins.push(freqData[Math.min(freqData.length - 1, k * step)]);
                }
            }
            applyVisualLevel(vu, bass, barBins);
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
