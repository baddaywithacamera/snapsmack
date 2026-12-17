/**
 * SNAPSMACK - Feed Rollback Engine (SS-1846)
 *
 * Enable:  skin manifest require_scripts ("smack-feed-rollback") + rollback_enabled = "1"
 * Family:  gramofsmack
 * Purpose: Every 5 minutes, three photographs side by side in one row spin like the reels
 *          of a slot machine and stop one after another, left to right, on three older
 *          photographs (> rollback_cutoff_months). 30 seconds later the row spins back.
 *
 * The tile, its frame and its border never move. Each reel is a window laid exactly over
 * the photograph inside the tile, and the photographs roll down through that window.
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
        spinMs: 1100,         // until the left reel stops
        staggerMs: 420,       // between one reel stopping and the next
        frameMs: 85,          // one photograph passing through the window
        clickMs: 200,         // the small bounce as a reel locks; matches the stylesheet
        noRowRetryMs: 5000,   // no row in view: look again this soon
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

    /**
     * Three eligible tiles next to each other in one row, left to right. Rows come from
     * layout positions, which a tilted or hovered tile does not change. A row that is
     * wholly on screen is preferred; otherwise the one that shows the most. [] = none.
     */
    function pickRow(win, articles, rng) {
        var rows = [];
        for (var i = 0; i < articles.length; i++) {
            var el = articles[i];
            if (!el.offsetWidth) continue;                       // folded away, not laid out
            var row = null;
            for (var r = 0; r < rows.length && !row; r++) {
                if (Math.abs(rows[r].top - el.offsetTop) < 4) row = rows[r];
            }
            if (!row) rows.push(row = { top: el.offsetTop, tiles: [] });
            row.tiles.push(el);
        }
        var vh = Number(win.innerHeight || 0), best = [], most = 0;
        rows.forEach(function (row) {
            row.tiles.sort(function (a, b) { return a.offsetLeft - b.offsetLeft; });
            for (var k = 0; k + 3 <= row.tiles.length; k += 3) {
                var three = row.tiles.slice(k, k + 3);
                if (!three.every(isEligibleTile)) continue;
                var box = three[0].getBoundingClientRect();
                var tall = box.bottom - box.top;
                var shown = tall > 0 ? Math.max(0, Math.min(vh, box.bottom) - Math.max(0, box.top)) / tall : 0;
                if (shown > 0.99) shown = 1;
                if (shown < 0.5 || shown < most) continue;
                if (shown > most) { best = []; most = shown; }
                best.push(three);
            }
        });
        return best.length ? best[Math.min(best.length - 1, Math.floor((rng || Math.random)() * best.length))] : [];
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

    function snapshotTile(tile) {
        var a = tile.querySelector('a');
        var img = tile.querySelector('img');
        return {
            tile: tile,
            url: a.getAttribute('href') || '',
            title: a.getAttribute('title') || '',
            thumb: img.getAttribute('src') || '',
            srcset: img.getAttribute('srcset'),
            sizes: img.getAttribute('sizes'),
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
            // A srcset beats src, so the tile's own must go while another photograph is
            // shown, and come back with it.
            ['srcset', 'sizes'].forEach(function (name) {
                if (data[name]) img.setAttribute(name, data[name]);
                else img.removeAttribute(name);
            });
            img.setAttribute('src', data.thumb);
            img.setAttribute('alt', data.alt || data.title || '');
        }
    }

    /**
     * Keep the photograph's box exactly as it is while another one is shown in it. On a
     * framed tile the border hugs the picture, so a different shape would resize the frame.
     */
    function holdShape(tile, on) {
        var img = tile.querySelector('img');
        if (!img || !img.classList) return;
        if (on && img.offsetWidth && img.offsetHeight) {
            img.style.setProperty('--ss-rollback-shape', img.offsetWidth + ' / ' + img.offsetHeight);
            img.classList.add('ss-rollback-held');
        } else if (!on) {
            img.classList.remove('ss-rollback-held');
            img.style.removeProperty('--ss-rollback-shape');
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

    /**
     * One reel. Spins for spinMs, stops on toData, bounces once, then hands over to the
     * tile's own picture and removes itself. frames is how many photographs pass through.
     */
    function spinReel(doc, scheduleFn, tile, fromThumb, toData, passing, frames, spinMs, clickMs, onSettled) {
        var anchor = tile.querySelector('a');
        var img = tile.querySelector('img');
        if (!anchor || !img || !doc || typeof doc.createElement !== 'function') {
            applyTileData(tile, toData);
            if (onSettled) onSettled();
            return null;
        }
        // The window: the picture itself, inside its border.
        var reel = doc.createElement('span');
        reel.className = 'ss-rollback-reel';
        reel.setAttribute('aria-hidden', 'true');
        [['left', img.offsetLeft + img.clientLeft], ['top', img.offsetTop + img.clientTop],
         ['width', img.clientWidth], ['height', img.clientHeight]].forEach(function (side) {
            reel.style.setProperty('--ss-reel-' + side[0], side[1] + 'px');
        });
        // Inside a border, a rounded corner is tighter by the width of that border.
        var round = doc.defaultView ? parseFloat(doc.defaultView.getComputedStyle(img).borderTopLeftRadius) || 0 : 0;
        reel.style.setProperty('--ss-reel-radius', Math.max(0, round - img.clientLeft) + 'px');
        var strip = doc.createElement('span');
        strip.className = 'ss-rollback-reel-strip';
        // Top to bottom. The strip moves down, so it ends on the second picture; the one
        // above it fills the gap the bounce would open.
        var order = [passing[0], toData.thumb];
        for (var i = 1; i <= frames; i++) order.push(passing[i % passing.length]);
        order.push(fromThumb);
        order.forEach(function (src) {
            var frame = doc.createElement('img');
            frame.className = 'ss-rollback-reel-frame';
            frame.setAttribute('src', src);
            frame.setAttribute('alt', '');
            strip.appendChild(frame);
        });
        strip.style.setProperty('--ss-reel-from', (-100 * (order.length - 1)) + '%');
        strip.style.setProperty('--ss-reel-ms', spinMs + 'ms');
        reel.appendChild(strip);
        anchor.appendChild(reel);

        function cleanup() {
            if (reel.parentNode === anchor) anchor.removeChild(reel);
        }
        scheduleFn(function () {
            applyTileData(tile, toData);
            // The picture is already in memory; give the browser one moment to draw it
            // before the reel that shows the same thing goes away.
            scheduleFn(function () {
                cleanup();
                if (onSettled) onSettled();
            }, 80);
        }, spinMs + clickMs);
        return cleanup;
    }

    /** Every picture in memory before a reel moves, so none rolls past empty. Says which loaded. */
    function preloadPictures(win, urls) {
        if (!win || typeof win.Image !== 'function') return Promise.resolve(urls.map(function () { return true; }));
        return Promise.all(urls.map(function (url) {
            return new Promise(function (resolve) {
                var pic = new win.Image();
                pic.onload = function () { resolve(true); };
                pic.onerror = function () { resolve(false); };
                pic.src = url;
            });
        }));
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
        var spinMs = Number(cfg.spinMs || DEFAULTS.spinMs);
        var frameMs = DEFAULTS.frameMs;
        var clickMs = DEFAULTS.clickMs;
        var preload = opts.preload || preloadPictures;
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

        // All three start together and stop one after another, left to right.
        function runReels(targets, targetDataList, passing, onAllDone) {
            var settledCount = 0;
            targets.forEach(function (orig, idx) {
                var ms = spinMs + idx * staggerMs;
                var turned = passing.slice(idx).concat(passing.slice(0, idx));   // not the same strip three times
                var cleanup = spinReel(doc, trackTimer, orig.tile, orig.thumb, targetDataList[idx], turned,
                    Math.round(ms / frameMs), ms, clickMs, function () {
                        activeStripCleanups = activeStripCleanups.filter(function (fn) { return fn !== cleanup; });
                        settledCount += 1;
                        if (settledCount === targets.length && onAllDone) onAllDone();
                    });
                if (cleanup) activeStripCleanups.push(cleanup);
            });
        }

        function runCycle() {
            if (destroyed || active) return;
            if (!cfg.enabled || !grid || !isMotionAllowed(win)) return;
            if (doc && doc.hidden) {
                pendingVisibilityRetry = true;
                return;
            }

            if (!pickRow(win, grid.querySelectorAll('article'), rng).length) {
                scheduleNext(DEFAULTS.noRowRetryMs);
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
                    var found = pickDistinctCandidates(rawItems, visible.keys, 12);
                    return Promise.resolve(preload(win, found.map(function (c) { return c.thumb; }))).then(function (loaded) {
                        return found.filter(function (c, i) { return loaded[i]; });
                    });
                })
                .then(function (candidates) {
                    if (!candidates) return;
                    if (destroyed || candidates.length < 3) {
                        active = false;
                        scheduleNext(repeatIntervalMs);
                        return;
                    }
                    var chosen = candidates.slice(0, 3);
                    // What rolls past: the other old photographs, or the three if that is all there is.
                    var spinPool = (candidates.length > 5 ? candidates.slice(3) : candidates).map(function (c) { return c.thumb; });
                    // The visitor may have scrolled while the pictures loaded, so choose the row now.
                    var row = pickRow(win, grid.querySelectorAll('article'), rng);
                    if (!row.length) {
                        active = false;
                        scheduleNext(DEFAULTS.noRowRetryMs);
                        return;
                    }
                    var snapshots = row.map(snapshotTile);
                    row.forEach(function (tile) { holdShape(tile, true); });

                    // Phase 1: three older photographs, left, middle, right
                    runReels(snapshots, chosen, spinPool, function () {
                        if (destroyed) return;
                        var restored = false;

                        function restoreSilently() {
                            if (restored || destroyed) return;
                            restored = true;
                            detachHoldScroll();
                            for (var k = 0; k < snapshots.length; k++) {
                                applyTileData(snapshots[k].tile, snapshots[k]);
                                holdShape(snapshots[k].tile, false);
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
                            var curSnapshots = snapshots.map(function (s) {
                                return snapshotTile(s.tile);
                            });
                            runReels(curSnapshots, snapshots, spinPool, function () {
                                snapshots.forEach(function (s) { holdShape(s.tile, false); });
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
            pickRow: pickRow,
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
