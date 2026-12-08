/**
 * SNAPSMACK - Feed Rollback Engine (SS-1846)
 *
 * Enable:  skin manifest require_scripts ("smack-feed-rollback") + rollback_enabled = "1"
 * Family:  gramofsmack
 * Purpose: Periodically tumbles three eligible visible feed tiles like slot reels to
 *          surface three random older photographs (> rollback_cutoff_months), holds for
 *          30 seconds, then reels the original tiles back into place every 5 minutes.
 *
 * Behaviour reference only (no code/assets copied): simple-slot-machine-game.
 * Honours prefers-reduced-motion, window.ssMotion, and document.hidden.
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */

(function (global) {
    'use strict';

    var DEFAULTS = {
        initialDelayMs: 5000,
        holdMs: 30000,
        repeatIntervalMs: 300000, // 5 minutes
        staggerMs: 280,
        rollDurationMs: 640,
        cutoffMonths: 2,
        offscreenMode: 'animate'
    };

    function isReducedMotion(win) {
        try {
            return Boolean(
                win &&
                win.matchMedia &&
                win.matchMedia('(prefers-reduced-motion: reduce)').matches
            );
        } catch (e) {
            return false;
        }
    }

    function isMotionAllowed(win) {
        if (isReducedMotion(win)) return false;
        if (win && win.ssMotion && win.ssMotion.allowed === false) return false;
        return true;
    }

    function extractSlugFromHref(href) {
        if (!href) return '';
        var clean = String(href).split('#')[0].split('?')[0].replace(/\/+$/, '');
        var parts = clean.split('/');
        return parts.length ? parts[parts.length - 1] : '';
    }

    function isEligibleTile(el) {
        if (!el || !el.classList) return false;
        var cls = el.className || '';
        if (cls.indexOf('--phantom') !== -1 || cls.indexOf('--pano-') !== -1) return false;
        var trigram = el.getAttribute && el.getAttribute('data-trigram-id');
        if (trigram && trigram !== '') return false;
        var a = el.querySelector('a');
        var img = el.querySelector('img');
        return Boolean(a && img && a.getAttribute('href') && img.getAttribute('src'));
    }

    function collectVisibleKeys(grid) {
        var keys = Object.create(null);
        var slugs = [];
        var articles = grid.querySelectorAll('article');
        for (var i = 0; i < articles.length; i++) {
            var a = articles[i].querySelector('a');
            var img = articles[i].querySelector('img');
            var href = a ? (a.getAttribute('href') || '') : '';
            var src = img ? (img.getAttribute('src') || '') : '';
            var slug = extractSlugFromHref(href);
            if (href) keys[href] = true;
            if (src) keys[src] = true;
            if (slug) {
                keys[slug] = true;
                slugs.push(slug);
            }
        }
        return { keys: keys, slugs: slugs };
    }

    function pickDistinctCandidates(rawItems, visibleKeys, count) {
        var picked = [];
        var seen = Object.create(null);
        for (var i = 0; i < rawItems.length && picked.length < count; i++) {
            var item = rawItems[i];
            if (!item || !item.url || !item.thumb) continue;
            var slug = String(item.slug || extractSlugFromHref(item.url) || '');
            if (visibleKeys[item.url] || visibleKeys[item.thumb] || (slug && visibleKeys[slug])) {
                continue;
            }
            if (seen[item.url] || seen[item.thumb] || (slug && seen[slug])) {
                continue;
            }
            seen[item.url] = true;
            seen[item.thumb] = true;
            if (slug) seen[slug] = true;
            picked.push({
                slug: slug,
                url: item.url,
                thumb: item.thumb,
                title: item.title || '',
                alt: item.alt || item.title || ''
            });
        }
        return picked;
    }

    function pickDistinctIndices(total, count, rng) {
        var pool = [];
        for (var i = 0; i < total; i++) pool.push(i);
        var rand = typeof rng === 'function' ? rng : Math.random;
        for (var j = pool.length - 1; j > 0; j--) {
            var k = Math.floor(rand() * (j + 1));
            var tmp = pool[j];
            pool[j] = pool[k];
            pool[k] = tmp;
        }
        return pool.slice(0, count);
    }

    function snapshotTile(tile) {
        var a = tile.querySelector('a');
        var img = tile.querySelector('img');
        return {
            tile: tile,
            url: a.getAttribute('href') || '',
            title: a.getAttribute('title') || '',
            thumb: img.getAttribute('src') || '',
            alt: img.getAttribute('alt') || ''
        };
    }

    function applyTileData(tile, data) {
        var a = tile.querySelector('a');
        var img = tile.querySelector('img');
        if (a) {
            a.setAttribute('href', data.url);
            a.setAttribute('title', data.title || '');
        }
        if (img) {
            img.setAttribute('src', data.thumb);
            img.setAttribute('alt', data.alt || data.title || '');
        }
    }

    function areAllTilesOffscreen(win, snapshots) {
        if (!win || !snapshots || !snapshots.length) return false;
        var vh = Number(win.innerHeight || 0);
        if (!(vh > 0)) return false;
        for (var i = 0; i < snapshots.length; i++) {
            var tile = snapshots[i].tile;
            if (!tile || typeof tile.getBoundingClientRect !== 'function') return false;
            var rect = tile.getBoundingClientRect();
            if (rect.bottom > 0 && rect.top < vh) {
                return false;
            }
        }
        return true;
    }

    function animateReelTile(doc, scheduleFn, tile, fromThumb, toData, intermediateThumbs, durationMs, onSettled) {
        var anchor = tile.querySelector('a');
        if (!anchor || !doc || typeof doc.createElement !== 'function') {
            applyTileData(tile, toData);
            if (onSettled) onSettled();
            return null;
        }
        anchor.classList.add('ss-rollback-reel-host');
        var strip = doc.createElement('div');
        strip.className = 'ss-rollback-reel-strip';

        var frames = [fromThumb].concat(intermediateThumbs || []).concat([toData.thumb]);
        for (var i = 0; i < frames.length; i++) {
            var frameImg = doc.createElement('img');
            frameImg.className = 'ss-rollback-reel-frame';
            frameImg.setAttribute('src', frames[i]);
            frameImg.setAttribute('alt', '');
            strip.appendChild(frameImg);
        }

        anchor.appendChild(strip);
        // Force layout before applying transition
        void strip.offsetHeight;
        strip.classList.add('ss-rollback-reel-strip--rolling');
        var shiftPct = -100 * (frames.length - 1);
        strip.style.transform = 'translateY(' + shiftPct + '%)';

        function cleanupStrip() {
            if (strip.parentNode === anchor) {
                anchor.removeChild(strip);
            }
            anchor.classList.remove('ss-rollback-reel-host');
        }

        scheduleFn(function () {
            applyTileData(tile, toData);
            cleanupStrip();
            if (onSettled) onSettled();
        }, durationMs);

        return cleanupStrip;
    }

    function createController(opts) {
        var win = opts.window;
        var doc = opts.document;
        var cfg = opts.config || {};
        var grid = opts.grid || (doc && doc.getElementById('browse-grid'));
        var fetchCandidates = opts.fetchCandidates;
        var rng = opts.rng || Math.random;

        var initialDelayMs = Number(cfg.initialDelayMs || DEFAULTS.initialDelayMs);
        var holdMs = Number(cfg.holdMs || DEFAULTS.holdMs);
        var repeatIntervalMs = Number(cfg.repeatIntervalMs || DEFAULTS.repeatIntervalMs);
        var staggerMs = Number(cfg.staggerMs || DEFAULTS.staggerMs);
        var rollDurationMs = Number(cfg.rollDurationMs || DEFAULTS.rollDurationMs);
        var cutoffMonths = Math.max(1, Math.min(120, Number(cfg.cutoffMonths || DEFAULTS.cutoffMonths)));
        var offscreenMode = (cfg.offscreenMode === 'silent') ? 'silent' : 'animate';

        var destroyed = false;
        var active = false;
        var pendingVisibilityRetry = false;
        var cycleTimer = null;
        var activeTimers = [];
        var activeStripCleanups = [];
        var activeHoldCheck = null;

        function trackTimer(fn, ms) {
            var id = win.setTimeout(function () {
                activeTimers = activeTimers.filter(function (t) { return t !== id; });
                if (!destroyed) fn();
            }, ms);
            activeTimers.push(id);
            return id;
        }

        function clearAllTimers() {
            if (cycleTimer !== null) {
                win.clearTimeout(cycleTimer);
                cycleTimer = null;
            }
            for (var i = 0; i < activeTimers.length; i++) {
                win.clearTimeout(activeTimers[i]);
            }
            activeTimers = [];
        }

        function scheduleNext(delayMs) {
            if (destroyed) return;
            if (cycleTimer !== null) win.clearTimeout(cycleTimer);
            cycleTimer = win.setTimeout(function () {
                cycleTimer = null;
                runCycle();
            }, delayMs);
        }

        function runReelSequence(targets, targetDataList, intermediatePool, onAllDone) {
            var settledCount = 0;
            for (var i = 0; i < targets.length; i++) {
                (function (idx) {
                    var orig = targets[idx];
                    var dest = targetDataList[idx];
                    trackTimer(function () {
                        var extras = [
                            intermediatePool[(idx + 1) % intermediatePool.length],
                            intermediatePool[(idx + 2) % intermediatePool.length]
                        ];
                        var cleanup = animateReelTile(doc, trackTimer, orig.tile, orig.thumb, dest, extras, rollDurationMs, function () {
                            activeStripCleanups = activeStripCleanups.filter(function (fn) { return fn !== cleanup; });
                            settledCount += 1;
                            if (settledCount === targets.length && onAllDone) {
                                onAllDone();
                            }
                        });
                        if (cleanup) {
                            activeStripCleanups.push(cleanup);
                        }
                    }, idx * staggerMs);
                })(i);
            }
        }

        function runCycle() {
            if (destroyed || active) return;
            if (!cfg.enabled || !grid || !isMotionAllowed(win)) return;
            if (doc && doc.hidden) {
                pendingVisibilityRetry = true;
                return;
            }

            var allArticles = grid.querySelectorAll('article');
            var eligibleTiles = [];
            for (var i = 0; i < allArticles.length; i++) {
                if (isEligibleTile(allArticles[i])) eligibleTiles.push(allArticles[i]);
            }
            if (eligibleTiles.length < 3) {
                scheduleNext(repeatIntervalMs);
                return;
            }

            var visible = collectVisibleKeys(grid);
            active = true;

            Promise.resolve()
                .then(function () {
                    return fetchCandidates(cutoffMonths, visible.slugs);
                })
                .then(function (data) {
                    if (destroyed || !isMotionAllowed(win)) {
                        active = false;
                        return;
                    }
                    var rawItems = (data && Array.isArray(data.items)) ? data.items : [];
                    var candidates = pickDistinctCandidates(rawItems, visible.keys, 3);
                    if (candidates.length < 3) {
                        active = false;
                        scheduleNext(repeatIntervalMs);
                        return;
                    }

                    var chosenIndices = pickDistinctIndices(eligibleTiles.length, 3, rng);
                    var snapshots = [
                        snapshotTile(eligibleTiles[chosenIndices[0]]),
                        snapshotTile(eligibleTiles[chosenIndices[1]]),
                        snapshotTile(eligibleTiles[chosenIndices[2]])
                    ];
                    var spinPool = [candidates[0].thumb, candidates[1].thumb, candidates[2].thumb];

                    // Phase 1: Roll in 3 older photos (chunk-chunk-chunk)
                    runReelSequence(snapshots, candidates, spinPool, function () {
                        if (destroyed) return;
                        var restored = false;

                        function restoreSilently() {
                            if (restored || destroyed) return;
                            restored = true;
                            detachHoldScroll();
                            for (var k = 0; k < snapshots.length; k++) {
                                applyTileData(snapshots[k].tile, snapshots[k]);
                            }
                            active = false;
                            scheduleNext(repeatIntervalMs);
                        }

                        function detachHoldScroll() {
                            if (activeHoldCheck && win && typeof win.removeEventListener === 'function') {
                                win.removeEventListener('scroll', activeHoldCheck);
                            }
                            activeHoldCheck = null;
                        }

                        if (offscreenMode === 'silent') {
                            activeHoldCheck = function () {
                                if (!restored && !destroyed && areAllTilesOffscreen(win, snapshots)) {
                                    clearAllTimers();
                                    restoreSilently();
                                }
                            };
                            if (win && typeof win.addEventListener === 'function') {
                                win.addEventListener('scroll', activeHoldCheck, { passive: true });
                            }
                        }

                        // Phase 2: Hold 30 seconds, then restore
                        trackTimer(function () {
                            if (restored || destroyed) return;
                            detachHoldScroll();
                            if (offscreenMode === 'silent' && areAllTilesOffscreen(win, snapshots)) {
                                restoreSilently();
                                return;
                            }
                            restored = true;
                            var restoreList = snapshots.map(function (s) {
                                return {
                                    url: s.url,
                                    title: s.title,
                                    thumb: s.thumb,
                                    alt: s.alt
                                };
                            });
                            var curSnapshots = snapshots.map(function (s) {
                                return snapshotTile(s.tile);
                            });
                            runReelSequence(curSnapshots, restoreList, spinPool, function () {
                                active = false;
                                scheduleNext(repeatIntervalMs);
                            });
                        }, holdMs);
                    });
                })
                .catch(function () {
                    active = false;
                    scheduleNext(repeatIntervalMs);
                });
        }

        function onVisibilityChange() {
            if (destroyed) return;
            if (doc && !doc.hidden && pendingVisibilityRetry) {
                pendingVisibilityRetry = false;
                runCycle();
            }
        }

        function start() {
            if (!cfg.enabled || !grid || !isMotionAllowed(win)) return false;
            if (doc && typeof doc.addEventListener === 'function') {
                doc.addEventListener('visibilitychange', onVisibilityChange);
            }
            scheduleNext(initialDelayMs);
            return true;
        }

        function destroy() {
            destroyed = true;
            active = false;
            clearAllTimers();
            for (var i = 0; i < activeStripCleanups.length; i++) {
                activeStripCleanups[i]();
            }
            activeStripCleanups = [];
            if (activeHoldCheck && win && typeof win.removeEventListener === 'function') {
                win.removeEventListener('scroll', activeHoldCheck);
            }
            activeHoldCheck = null;
            if (doc && typeof doc.removeEventListener === 'function') {
                doc.removeEventListener('visibilitychange', onVisibilityChange);
            }
        }

        return {
            start: start,
            destroy: destroy,
            runCycle: runCycle
        };
    }

    function boot() {
        var cfg = global.SMACK_CONFIG && global.SMACK_CONFIG.rollback;
        if (!cfg || !cfg.enabled || !cfg.endpoint) return;
        if (!isMotionAllowed(global)) return;

        var controller = createController({
            window: global,
            document: global.document,
            config: cfg,
            fetchCandidates: function (cutoffMonths, excludeSlugs) {
                var sep = cfg.endpoint.indexOf('?') === -1 ? '?' : '&';
                var url = cfg.endpoint +
                    sep + 'cutoff=' + encodeURIComponent(String(cutoffMonths)) +
                    '&exclude=' + encodeURIComponent(excludeSlugs.slice(0, 120).join(','));
                return global.fetch(url, { credentials: 'same-origin' }).then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                });
            }
        });
        controller.start();
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            DEFAULTS: DEFAULTS,
            isReducedMotion: isReducedMotion,
            isMotionAllowed: isMotionAllowed,
            isEligibleTile: isEligibleTile,
            pickDistinctCandidates: pickDistinctCandidates,
            createController: createController
        };
    } else if (global.document) {
        if (global.document.readyState === 'loading') {
            global.document.addEventListener('DOMContentLoaded', boot);
        } else {
            boot();
        }
    }
})(typeof window !== 'undefined' ? window : globalThis);
// ===== SNAPSMACK EOF =====
