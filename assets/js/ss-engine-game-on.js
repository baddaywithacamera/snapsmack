/**
 * SNAPSMACK — GAME ON sliding-puzzle engine
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-game-on]');
    if (!root) return;

    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    var boards = [];
    var active = null;
    var modal = null;
    var modalOpener = null;
    var modalEngaged = false;
    var swipeStart = null;
    var suppressBoardClickUntil = 0;
    var activePalette = null;
    var frames = [];
    var borderCursor = 0;
    var borderTimer = 0;
    var motionTimer = 0;
    var session = { solved: 0, totalMs: 0, bestMs: null };
    var scoreBoard = { periods: {} };
    var scorePeriod = 'daily';
    var palettes = {
        electric: ['#B7FF00', '#FF2B9D', '#00D9FF', '#5A25B5'],
        'film-box': ['#F6C515', '#D82C2C', '#36A8B8', '#563B70'],
        monochrome: ['#F2F0E9', '#B7B7B2', '#626262', '#161616']
    };
    activePalette = palettes.electric;

    function rand(min, max) { return min + Math.random() * (max - min); }
    function shuffled(a) {
        a = a.slice();
        for (var i = a.length - 1; i > 0; i--) {
            var j = Math.floor(Math.random() * (i + 1));
            var t = a[i]; a[i] = a[j]; a[j] = t;
        }
        return a;
    }
    function legal(empty) {
        var r = Math.floor(empty / 4), c = empty % 4, out = [];
        if (r > 0) out.push(empty - 4);
        if (r < 3) out.push(empty + 4);
        if (c > 0) out.push(empty - 1);
        if (c < 3) out.push(empty + 1);
        return out;
    }
    function scramble(count) {
        var slots = [];
        for (var i = 0; i < 15; i++) slots.push(i);
        slots.push(null);
        var empty = 15, prior = -1;
        for (var n = 0; n < count; n++) {
            var moves = legal(empty).filter(function (x) { return x !== prior; });
            if (!moves.length) moves = legal(empty);
            var from = moves[Math.floor(Math.random() * moves.length)];
            slots[empty] = slots[from]; slots[from] = null;
            prior = empty; empty = from;
        }
        return { slots: slots, empty: empty };
    }
    function solved(board) {
        for (var i = 0; i < 15; i++) if (board.slots[i] !== i) return false;
        return board.slots[15] === null;
    }
    // The 1-5 owner controls index five-entry tables below. A value that is
    // not a whole number in range -- a saved 2.5, an empty or garbled
    // attribute -- indexed past the table, threw inside the first
    // scheduleMotion() and stopped the rest of start-up (SS-2169). Round as
    // the border controls already did, and fall back to the default 3.
    function level(value) {
        var n = Math.round(Number(value || 3));
        return isFinite(n) ? Math.max(1, Math.min(5, n)) : 3;
    }
    function durationFor(board) {
        if (board.modal) return 210;
        var speed = level(root.dataset.speed);
        var ranges = [[520, 760], [390, 610], [280, 480], [190, 350], [120, 250]];
        return rand(ranges[speed - 1][0], ranges[speed - 1][1]);
    }
    function delayFor() {
        var activity = level(root.dataset.activity);
        var ranges = [[4200, 7000], [2600, 4800], [1000, 3000], [550, 1700], [250, 900]];
        return rand(ranges[activity - 1][0], ranges[activity - 1][1]);
    }

    function placeSoloPuzzleAction() {
        document.querySelectorAll('.go-play-as-puzzle[data-action-placement="community"]').forEach(function (button) {
            if (button.parentElement && button.parentElement.classList.contains('ss-community-bar')) return;
            var wrap = button.closest('.go-community-wrap');
            var like = wrap && wrap.querySelector('.ss-community-bar .ss-like-btn');
            if (like) {
                like.insertAdjacentElement('afterend', button);
                return;
            }
            // Posts with community actions disabled used to strand this control
            // over the photograph. Keep it with the caption/actions instead.
            var article = button.closest('.go-post-ig');
            var body = article && article.querySelector('.go-post-ig-body');
            if (body) body.appendChild(button);
        });
    }

    // Machines that report little memory or few cores get at most half the
    // boards, whatever the site setting says. A backdrop must never take the
    // browser down; the owner's density control still applies below this cap.
    var lite = false;
    function lowEndCap() {
        var mem = Number(navigator.deviceMemory || 0);        // GB, Chrome/Edge only
        var cores = Number(navigator.hardwareConcurrency || 0);
        if (lite || (mem && mem <= 2) || (cores && cores <= 2)) return 0.5;
        return 1;
    }
    function goLite(reason) {
        if (lite) return;
        lite = true;
        root.classList.add('is-lite');
        root.dataset.activity = '1';   // one board at a time, long pauses
        root.dataset.liteReason = reason;
        layoutField();
    }
    // Firefox never reports deviceMemory, so hardware hints miss most old
    // machines. Measure instead: sample frame times for the first three seconds
    // of motion and, if the page cannot hold ~25 fps, switch to LITE.
    function watchFrameTime() {
        if (reduced.matches) return;
        var frames = 0, slow = 0, last = performance.now(), start = last;
        function tick(now) {
            var dt = now - last; last = now;
            if (dt > 0 && dt < 1000) { frames++; if (dt > 40) slow++; }
            if (now - start < 3000) { window.requestAnimationFrame(tick); return; }
            if (frames >= 20 && slow / frames > 0.35) goLite('frame-time');
        }
        window.requestAnimationFrame(tick);
    }

    function layoutField() {
        var amount = Math.max(0, Math.min(100, Number(root.dataset.puzzleDensity || 100))) / 100;
        amount = Math.min(amount, lowEndCap());
        var viewportWidth = document.documentElement.clientWidth;
        // In quirks-mode documents documentElement.clientHeight can be the
        // entire page height (thousands of pixels), not the visible window.
        // innerHeight is the real viewport height; clientWidth still excludes
        // the vertical scrollbar, which is what the horizontal fit needs.
        var viewportHeight = window.innerHeight;
        var narrow = viewportWidth <= 900;
        var columns = narrow ? Math.round(2 + amount * 4) : Math.round(4 + amount * 12);
        columns = Math.max(2, columns);
        var rows = Math.max(2, Math.round(columns * viewportHeight / viewportWidth));
        while (columns * rows > boards.length && rows > 2) rows--;
        var visible = Math.min(boards.length, columns * rows);
        var edge = 10;
        var size = Math.max((viewportWidth - edge) / columns, (viewportHeight - edge) / rows);
        root.style.setProperty('--go-board', size + 'px');
        root.style.gridTemplateColumns = 'repeat(' + columns + ', var(--go-board))';
        root.style.gridTemplateRows = 'repeat(' + rows + ', var(--go-board))';
        root.style.width = (columns * size) + 'px';
        root.style.height = (rows * size) + 'px';
        boards.forEach(function (board, index) {
            var shown = index < visible;
            board.el.style.display = shown ? 'block' : 'none';
            // Building a board creates fifteen positioned image pieces. The
            // server supplies a broad shuffle pool, but only the boards that
            // can actually cover this viewport should pay that DOM/image cost.
            if (shown && !board.initialized) {
                makeTiles(board, false);
                board.initialized = true;
            }
        });
    }

    function tileImage(tile, board, full) {
        var image = full ? board.full : board.thumb;
        tile.style.backgroundImage = 'url("' + String(image).replace(/"/g, '%22') + '")';
        if (!full) {
            tile.style.backgroundSize = '400% 400%';
            var col = tile._piece % 4, row = Math.floor(tile._piece / 4);
            tile.style.backgroundPosition = (col * 100 / 3) + '% ' + (row * 100 / 3) + '%';
        }
    }

    // A board gets its GPU layers only while it slides (see .is-moving in the
    // skin CSS). Standing will-change on every piece was ~2,160 layers at rest.
    function markMoving(board, dur) {
        board.el.classList.add('is-moving');
        window.clearTimeout(board.movingTimer);
        board.movingTimer = window.setTimeout(function () {
            board.el.classList.remove('is-moving');
        }, dur + 80);
    }

    function positionTiles(board, animate) {
        var dur = animate ? durationFor(board) : 0;
        if (animate) markMoving(board, dur);
        var movable = legal(board.empty);
        board.tiles.forEach(function (tile) {
            var slot = board.slots.indexOf(tile._piece);
            var x = slot % 4, y = Math.floor(slot / 4);
            tile.style.transitionDuration = dur + 'ms';
            tile.style.transform = 'translate3d(' + (x * 100) + '%, ' + (y * 100) + '%, 0)';
            tile.classList.toggle('is-movable', board.modal && !board.previewing && movable.indexOf(slot) !== -1);
        });
        board.busyUntil = performance.now() + dur;
        if (board.modal) updateModalImageGeometry(board);
    }

    function updateModalImageGeometry(board) {
        if (!board.modal || !board.naturalWidth || !board.el.clientWidth) return;
        var size = board.el.clientWidth;
        var base = Math.max(size / board.naturalWidth, size / board.naturalHeight);
        var zoom = Math.max(1, board.zoom / 100);
        var dw = board.naturalWidth * base * zoom;
        var dh = board.naturalHeight * base * zoom;
        var cropX = Math.max(0, dw - size) * board.focusX / 100;
        var cropY = Math.max(0, dh - size) * board.focusY / 100;
        var cell = size / 4;
        board.tiles.forEach(function (tile) {
            var col = tile._piece % 4, row = Math.floor(tile._piece / 4);
            tile.style.backgroundSize = dw + 'px ' + dh + 'px';
            tile.style.backgroundPosition = (-cropX - col * cell) + 'px ' + (-cropY - row * cell) + 'px';
        });
        if (board.complete) {
            board.complete.style.backgroundSize = dw + 'px ' + dh + 'px';
            board.complete.style.backgroundPosition = (-cropX) + 'px ' + (-cropY) + 'px';
        }
    }

    function makeTiles(board, full) {
        board.el.innerHTML = '';
        board.el.classList.remove('is-complete', 'is-previewing', 'is-solved-pulse');
        board.tiles = [];
        board.complete = null;
        for (var i = 0; i < 15; i++) {
            var tile = document.createElement('span');
            tile.className = 'go-puzzle-piece';
            tile._piece = i;
            tileImage(tile, board, full);
            board.el.appendChild(tile);
            board.tiles.push(tile);
        }
        if (board.modal) {
            board.complete = document.createElement('span');
            board.complete.className = 'go-puzzle-complete';
            board.complete.style.backgroundImage = 'url("' + String(board.full || '').replace(/"/g, '%22') + '")';
            board.el.appendChild(board.complete);
        }
        positionTiles(board, false);
    }

    function move(board, from, userMove) {
        if (board.modal && board.previewing) return false;
        if (performance.now() < board.busyUntil) return false;
        if (legal(board.empty).indexOf(from) === -1) return false;
        if (userMove && board.modal && !board.startedAt) board.startedAt = performance.now();
        board.slots[board.empty] = board.slots[from];
        board.slots[from] = null;
        board.empty = from;
        board.moves += userMove ? 1 : 0;
        positionTiles(board, true);
        if (board.modal) {
            updateStats();
            if (userMove && solved(board)) window.setTimeout(function () { finish(board); }, 240);
        }
        return true;
    }

    function autoStep(board) {
        if (document.hidden || reduced.matches || root.dataset.mode !== 'moving' || board.paused || board.el.style.display === 'none') return;
        var choices = legal(board.empty);
        if (choices.length > 1 && board.lastEmpty >= 0) {
            choices = choices.filter(function (x) { return x !== board.lastEmpty; });
        }
        var oldEmpty = board.empty;
        move(board, choices[Math.floor(Math.random() * choices.length)], false);
        board.lastEmpty = oldEmpty;
        if (solved(board) && !board.resetting) finishBackground(board);
    }

    function finishBackground(board) {
        board.resetting = true;
        board.paused = true;
        board.el.classList.add('is-solved-pulse');
        window.setTimeout(function () {
            board.el.classList.remove('is-solved-pulse');
            board.el.classList.add('is-changing');
            window.setTimeout(function () {
                var state = scramble(100 + Math.floor(Math.random() * 151));
                board.slots = state.slots; board.empty = state.empty;
                positionTiles(board, false);
                board.el.classList.remove('is-changing');
                board.resetting = false; board.paused = false;
            }, reduced.matches ? 80 : 650);
        }, reduced.matches ? 150 : 1900);
    }

    function scheduleMotion() {
        window.clearTimeout(motionTimer);
        motionTimer = window.setTimeout(function tick() {
            if (!document.hidden && !reduced.matches && root.dataset.mode === 'moving') {
                var activity = level(root.dataset.activity);
                var candidates = shuffled(boards.filter(function (board) {
                    return !board.paused && board.el.style.display !== 'none';
                }));
                var maximum = [1, 2, 3, 5, 8][activity - 1];
                var count = 1 + Math.floor(Math.random() * maximum);
                candidates.slice(0, count).forEach(autoStep);
            }
            scheduleMotion();
        }, delayFor());
    }

    function boardFrom(el, state, isModal) {
        return {
            el: el,
            thumb: el.dataset.thumb || '',
            full: el.dataset.full || '',
            postUrl: el.dataset.postUrl || '#',
            label: el.dataset.label || 'Photograph',
            focusX: Math.max(0, Math.min(100, Number(el.dataset.focusX || 50))),
            focusY: Math.max(0, Math.min(100, Number(el.dataset.focusY || 50))),
            zoom: Math.max(100, Number(el.dataset.zoom || 100)),
            slots: state.slots.slice(), empty: state.empty,
            tiles: [], moves: 0, lastEmpty: -1, busyUntil: 0,
            paused: false, modal: !!isModal, startedAt: 0, finished: false,
            naturalWidth: 0, naturalHeight: 0,
            previewing: false, previewSlots: null, previewEmpty: -1,
            initialized: !!isModal,
            previewTimer: 0, complete: null
        };
    }

    function selectPalette() {
        var key = root.dataset.palette || 'automatic';
        if (!palettes[key]) {
            var keys = Object.keys(palettes);
            try { key = sessionStorage.getItem('snapsmack-game-on-palette') || ''; } catch (e) { key = ''; }
            if (!palettes[key]) key = keys[Math.floor(Math.random() * keys.length)];
            try { sessionStorage.setItem('snapsmack-game-on-palette', key); } catch (e) { /* private mode */ }
        }
        root.dataset.activePalette = key;
        activePalette = palettes[key];
        root.style.setProperty('--go-c1', palettes[key][0]);
        root.style.setProperty('--go-c2', palettes[key][1]);
        root.style.setProperty('--go-c3', palettes[key][2]);
        root.style.setProperty('--go-c4', palettes[key][3]);
        var direction = root.dataset.direction || 'automatic';
        if (direction === 'automatic') {
            try { direction = sessionStorage.getItem('snapsmack-game-on-direction') || ''; } catch (e) { direction = ''; }
            if (direction !== 'horizontal' && direction !== 'vertical') direction = Math.random() < .72 ? 'horizontal' : 'vertical';
            try { sessionStorage.setItem('snapsmack-game-on-direction', direction); } catch (e) { /* private mode */ }
        }
        root.dataset.activeDirection = direction;
    }

    function visibleFrames() {
        return frames.filter(function (frame) {
            return window.getComputedStyle(frame.el).display !== 'none';
        });
    }

    function adjacentFrame(source, pool) {
        var columns = 3;
        var at = pool.indexOf(source);
        if (at < 0) return null;
        var row = Math.floor(at / columns), col = at % columns;
        var choices = [];
        var direction = root.dataset.activeDirection;
        if (direction !== 'vertical') {
            if (col > 0) choices.push({ board: pool[at - 1], side: 'right' });
            if (col + 1 < columns && at + 1 < pool.length) choices.push({ board: pool[at + 1], side: 'left' });
        }
        if (direction !== 'horizontal') {
            if (row > 0) choices.push({ board: pool[at - columns], side: 'bottom' });
            if (at + columns < pool.length) choices.push({ board: pool[at + columns], side: 'top' });
        }
        // A strictly horizontal walk otherwise bounces forever inside one row;
        // a strictly vertical walk has the equivalent one-column trap. At an
        // edge, permit one perpendicular hand-off so travel covers the grid.
        if (direction === 'horizontal' && (col === 0 || col === columns - 1)) {
            if (row > 0) choices.push({ board: pool[at - columns], side: 'bottom' });
            if (at + columns < pool.length) choices.push({ board: pool[at + columns], side: 'top' });
        }
        if (direction === 'vertical' && (row === 0 || at + columns >= pool.length)) {
            if (col > 0) choices.push({ board: pool[at - 1], side: 'right' });
            if (col + 1 < columns && at + 1 < pool.length) choices.push({ board: pool[at + 1], side: 'left' });
        }
        return choices.length ? choices[Math.floor(Math.random() * choices.length)] : null;
    }

    function borderClip(side, entering) {
        var hidden = {
            left: 'inset(0 100% 0 0)',
            right: 'inset(0 0 0 100%)',
            top: 'inset(0 0 100% 0)',
            bottom: 'inset(100% 0 0 0)'
        }[side] || 'inset(0 100% 0 0)';
        return entering ? [hidden, 'inset(0 0 0 0)'] : ['inset(0 0 0 0)', hidden];
    }

    function animateBorderLayer(frame, colour, side, entering) {
        var image = frame.el.querySelector('img');
        var anchor = frame.el.querySelector('a');
        if (!image || !anchor) return null;
        var imageRect = image.getBoundingClientRect();
        var anchorRect = anchor.getBoundingClientRect();
        var layer = document.createElement('span');
        layer.className = 'go-border-travel-layer';
        layer.style.left = (imageRect.left - anchorRect.left) + 'px';
        layer.style.top = (imageRect.top - anchorRect.top) + 'px';
        layer.style.width = imageRect.width + 'px';
        layer.style.height = imageRect.height + 'px';
        layer.style.borderWidth = getComputedStyle(image).borderTopWidth;
        layer.style.borderColor = colour;
        layer.style.borderRadius = getComputedStyle(image).borderRadius;
        anchor.appendChild(layer);
        var clips = borderClip(side, entering);
        var animation = layer.animate(
            [{ clipPath: clips[0] }, { clipPath: clips[1] }],
            { duration: 560, easing: 'cubic-bezier(.2,.75,.25,1)', fill: 'forwards' }
        );
        return { layer: layer, animation: animation };
    }

    function setFrameBorder(frame, colour) {
        frame.el.style.setProperty('--tile-border-c', colour);
        var image = frame.el.querySelector('img');
        if (image) image.style.setProperty('--tile-border-c', colour);
    }

    function tokenCanOccupy(token, frame, now) {
        return !token.history.has(frame) || now - token.history.get(frame) >= 5000;
    }

    function handOffOneBorder(pool, source, occupied) {
        var next = adjacentFrame(source, pool);
        var target = next && next.board;
        var now = performance.now();
        if (next && !occupied.has(source) && !occupied.has(target) &&
                tokenCanOccupy(source.borderToken, target, now) &&
                tokenCanOccupy(target.borderToken, source, now)) {
            occupied.add(source);
            occupied.add(target);
            var sourceToken = source.borderToken;
            var targetToken = target.borderToken;
            var colour = sourceToken.colour;
            var displaced = targetToken.colour;
            sourceToken.history.set(source, now);
            targetToken.history.set(target, now);
            source.borderToken = targetToken;
            target.borderToken = sourceToken;
            source.borderColour = displaced;
            setFrameBorder(source, displaced);
            if (reduced.matches) {
                target.borderColour = colour;
                setFrameBorder(target, colour);
            } else {
                var departingSide = { left: 'right', right: 'left', top: 'bottom', bottom: 'top' }[next.side];
                var departing = animateBorderLayer(source, colour, departingSide, false);
                var arriving = animateBorderLayer(target, colour, next.side, true);
                window.setTimeout(function () {
                    target.borderColour = colour;
                    setFrameBorder(target, colour);
                    if (departing && departing.layer) departing.layer.remove();
                    if (arriving && arriving.layer) arriving.layer.remove();
                }, 570);
            }
            borderCursor = frames.indexOf(target);
            return true;
        }
        return false;
    }

    function handOffBorder() {
        var pool = visibleFrames();
        if (pool.length < 2) return scheduleBorder();
        var occupied = new Set();
        var activity = level(root.dataset.borderActivity);
        var maximum = [1, 1, 3, 3, 3][activity - 1];
        var limit = Math.max(1, Math.min(maximum, Math.floor(pool.length / 2)));
        var changes = 1 + Math.floor(Math.random() * limit);
        var completed = 0;
        var attempts = 0;
        while (completed < changes && attempts < pool.length * 2) {
            var source = attempts === 0 && pool.indexOf(frames[borderCursor]) >= 0
                ? frames[borderCursor]
                : pool[Math.floor(Math.random() * pool.length)];
            if (handOffOneBorder(pool, source, occupied)) completed++;
            attempts++;
        }
        scheduleBorder();
    }

    function scheduleBorder() {
        window.clearTimeout(borderTimer);
        var activity = level(root.dataset.borderActivity);
        var intervals = [[4200, 7000], [2400, 4400], [700, 1500], [400, 1000], [220, 650]];
        borderTimer = window.setTimeout(handOffBorder, rand(intervals[activity - 1][0], intervals[activity - 1][1]));
    }

    function createModal() {
        var wrap = document.createElement('div');
        wrap.className = 'go-game-modal'; wrap.hidden = true;
        wrap.dataset.theme = root.dataset.modalTheme === 'dark' ? 'dark' : 'light';
        wrap.innerHTML = '<div class="go-game-backdrop"></div>' +
            '<section class="go-game-dialog" role="dialog" aria-modal="true" aria-labelledby="go-game-title">' +
            '<button class="go-game-close" type="button" aria-label="Close puzzle">&times;</button>' +
            '<p id="go-game-title" class="go-game-invite">I WANT TO PLAY A GAME</p>' +
            '<p class="go-game-help">Move a tile beside the empty space to rebuild the image. Arrow keys and WASD work too.</p>' +
            '<div class="go-game-board" role="application" aria-label="Sliding image puzzle"></div>' +
            '<div class="go-game-stats" aria-live="polite">' +
            '<span><b data-stat="time">0:00.0</b> time</span>' +
            '<span><b data-stat="moves">0</b> moves</span>' +
            '<span><b data-stat="solved">0</b> solved</span>' +
            '<span><b data-stat="best">—</b> best</span>' +
            '<span><b data-stat="average">—</b> average</span></div>' +
            '<div class="go-game-actions"><button data-game-preview type="button">View image</button><button data-game-new type="button">New puzzle</button><button data-game-scores type="button">High scores</button><a data-game-help href="' + String(root.dataset.helpUrl || '#').replace(/"/g, '&quot;') + '">How to play</a></div>' +
            '<section class="go-scoreboard" data-scoreboard hidden aria-label="GAME ON high scores">' +
            '<div class="go-scoreboard-head"><b>HIGH SCORES</b><button type="button" data-score-close aria-label="Close high scores">&times;</button></div>' +
            '<div class="go-score-periods" role="tablist" aria-label="Score period"><button type="button" data-score-period="daily">Today</button><button type="button" data-score-period="weekly">Week</button><button type="button" data-score-period="monthly">Month</button><button type="button" data-score-period="all">All time</button></div>' +
            '<div class="go-score-lists"><div><h3>FASTEST</h3><ol data-score-fastest></ol></div><div><h3>MOST SOLVED</h3><ol data-score-most></ol></div></div>' +
            '<form class="go-score-entry" data-score-form hidden><label>YOUR INITIALS <input data-score-initials maxlength="3" pattern="[A-Za-z0-9]{3}" autocomplete="off" required></label><button type="submit">SAVE SCORE</button><span data-score-status></span></form>' +
            '</section>' +
            '</section>';
        document.body.appendChild(wrap);
        wrap.querySelector('.go-game-close').addEventListener('click', closeModal);
        wrap.querySelector('.go-game-backdrop').addEventListener('click', closeModal);
        wrap.querySelector('[data-game-new]').addEventListener('click', nextPuzzle);
        wrap.querySelector('[data-game-preview]').addEventListener('click', togglePreview);
        wrap.querySelector('[data-game-scores]').addEventListener('click', function () { showScores(true); });
        wrap.querySelector('[data-score-close]').addEventListener('click', function () { showScores(false); });
        wrap.querySelectorAll('[data-score-period]').forEach(function (button) {
            button.addEventListener('click', function () {
                scorePeriod = button.dataset.scorePeriod;
                renderScores();
            });
        });
        wrap.querySelector('[data-score-form]').addEventListener('submit', submitScore);
        var gameBoard = wrap.querySelector('.go-game-board');
        gameBoard.addEventListener('pointerdown', function (event) {
            swipeStart = { x: event.clientX, y: event.clientY };
        });
        gameBoard.addEventListener('pointerup', function (event) {
            if (!swipeStart || !active || active.finished) return;
            var dx = event.clientX - swipeStart.x, dy = event.clientY - swipeStart.y;
            swipeStart = null;
            if (Math.max(Math.abs(dx), Math.abs(dy)) < 28) return;
            var rect = active.el.getBoundingClientRect();
            var col = Math.max(0, Math.min(3, Math.floor((event.clientX - rect.left) / (rect.width / 4))));
            var row = Math.max(0, Math.min(3, Math.floor((event.clientY - rect.top) / (rect.height / 4))));
            suppressBoardClickUntil = performance.now() + 400;
            move(active, row * 4 + col, true);
        });
        gameBoard.addEventListener('pointercancel', function () { swipeStart = null; });
        return wrap;
    }

    function scoreDate(value) {
        if (!value) return '';
        var bits = String(value).split('-');
        return bits.length === 3 ? bits[1] + '/' + bits[2] + '/' + bits[0].slice(2) : value;
    }
    function scoreRows(rows, kind) {
        if (!rows || !rows.length) return '<li class="go-score-empty">No scores yet</li>';
        return rows.map(function (row) {
            var score = kind === 'fastest' ? formatMs(Number(row.score_value)) : String(row.score_value);
            return '<li><b>' + String(row.initials || '---').replace(/[^A-Z0-9]/gi, '') + '</b><span>' + score + '</span><time>' + scoreDate(row.score_date) + '</time></li>';
        }).join('');
    }
    function renderScores() {
        if (!modal) return;
        var board = scoreBoard.periods && scoreBoard.periods[scorePeriod] ? scoreBoard.periods[scorePeriod] : { fastest: [], most_solved: [] };
        modal.querySelector('[data-score-fastest]').innerHTML = scoreRows(board.fastest, 'fastest');
        modal.querySelector('[data-score-most]').innerHTML = scoreRows(board.most_solved, 'most');
        modal.querySelectorAll('[data-score-period]').forEach(function (button) {
            var selected = button.dataset.scorePeriod === scorePeriod;
            button.classList.toggle('is-active', selected);
            button.setAttribute('aria-selected', selected ? 'true' : 'false');
        });
    }
    function loadScores() {
        var url = root.dataset.scoreUrl;
        if (!url || !window.fetch) return;
        fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) { if (!response.ok) throw new Error('scoreboard'); return response.json(); })
            .then(function (data) { scoreBoard = data; renderScores(); })
            .catch(function () {
                if (modal) modal.querySelector('[data-score-fastest]').innerHTML = '<li class="go-score-empty">Scores unavailable</li>';
            });
    }
    function showScores(show) {
        if (!modal) return;
        modal.querySelector('[data-scoreboard]').hidden = !show;
        if (show) loadScores();
    }
    function submitScore(event) {
        event.preventDefault();
        if (!session.solved || session.bestMs === null) return;
        var form = event.currentTarget;
        var input = form.querySelector('[data-score-initials]');
        var status = form.querySelector('[data-score-status]');
        var initials = input.value.trim().toUpperCase();
        if (!/^[A-Z0-9]{3}$/.test(initials)) { status.textContent = 'Enter 3 letters'; return; }
        status.textContent = 'Saving…';
        fetch(root.dataset.scoreUrl, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ initials: initials, best_ms: Math.round(session.bestMs), solved_count: session.solved })
        }).then(function (response) { if (!response.ok) throw new Error('save'); return response.json(); })
          .then(function (data) {
              scoreBoard = data; renderScores(); status.textContent = 'Saved';
              try { localStorage.setItem('snapsmack-game-on-initials', initials); } catch (e) { /* private mode */ }
          }).catch(function () { status.textContent = 'Could not save'; });
    }

    function openModal(source) {
        if (!modal) modal = createModal();
        modalOpener = source.el;
        source.paused = true;
        active = boardFrom(modal.querySelector('.go-game-board'), source, true);
        active.source = source;
        active.thumb = source.thumb; active.full = source.full;
        active.postUrl = source.postUrl; active.label = source.label;
        modal.hidden = false;
        if (!modalEngaged) {
            modalEngaged = true;
            window.dispatchEvent(new CustomEvent('snapsmack:engagement-start', {
                detail: { source: 'game-on' }
            }));
        }
        document.documentElement.classList.add('go-game-open');
        makeTiles(active, true);
        var requestedFull = active.full;
        var probe = new Image();
        probe.onload = function () {
            if (!active || active.full !== requestedFull) return;
            active.naturalWidth = probe.naturalWidth; active.naturalHeight = probe.naturalHeight;
            updateModalImageGeometry(active);
        };
        probe.src = active.full;
        modal.querySelector('.go-game-close').focus();
        try { modal.querySelector('[data-score-initials]').value = localStorage.getItem('snapsmack-game-on-initials') || ''; } catch (e) { /* private mode */ }
        updateStats(); startTicker();
    }

    function closeModal() {
        if (!active || !modal) return;
        restorePreview(active, true);
        if (active.source && !active.finished) {
            active.source.slots = active.slots.slice();
            active.source.empty = active.empty;
            positionTiles(active.source, false);
        }
        if (active.source) active.source.paused = false;
        active = null; modal.hidden = true;
        if (modalEngaged) {
            modalEngaged = false;
            window.dispatchEvent(new CustomEvent('snapsmack:engagement-stop', {
                detail: { source: 'game-on' }
            }));
        }
        document.documentElement.classList.remove('go-game-open');
        if (modalOpener && typeof modalOpener.focus === 'function') modalOpener.focus({ preventScroll: true });
        modalOpener = null;
    }

    function nextPuzzle() {
        if (!active) return;
        restorePreview(active, true);
        var current = active.source;
        var candidates = boards.filter(function (b) { return b !== current; });
        var source = candidates.length ? candidates[Math.floor(Math.random() * candidates.length)] : current;
        if (current) current.paused = false;
        // Keep the same modal engagement session alive while its puzzle swaps.
        modal.hidden = true; active = null;
        window.setTimeout(function () { openModal(source); }, 30);
    }

    function formatMs(ms) {
        var total = Math.max(0, ms) / 1000;
        var min = Math.floor(total / 60);
        return min + ':' + (total % 60).toFixed(1).padStart(4, '0');
    }
    function restorePreview(board, immediate) {
        if (!board || !board.previewing || !board.previewSlots) return;
        window.clearTimeout(board.previewTimer);
        board.previewTimer = 0;
        board.el.classList.remove('is-previewing');
        board.slots = board.previewSlots.slice();
        board.empty = board.previewEmpty;
        board.previewSlots = null;
        board.previewEmpty = -1;
        board.previewing = false;
        positionTiles(board, !immediate);
        var button = modal && modal.querySelector('[data-game-preview]');
        if (button) button.disabled = false;
    }
    function togglePreview() {
        if (!active || active.finished || active.previewing) return;
        if (!active.startedAt) active.startedAt = performance.now();
        active.previewing = true;
        active.previewSlots = active.slots.slice();
        active.previewEmpty = active.empty;
        active.slots = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, null];
        active.empty = 15;
        positionTiles(active, true);
        var button = modal.querySelector('[data-game-preview]');
        if (button) button.disabled = true;
        window.setTimeout(function () {
            if (active && active.previewing) active.el.classList.add('is-previewing');
        }, durationFor(active));
        active.previewTimer = window.setTimeout(function () {
            if (active) restorePreview(active, false);
        }, durationFor(active) + 2000);
    }
    function updateStats() {
        if (!modal) return;
        var elapsed = active && active.startedAt ? performance.now() - active.startedAt : 0;
        var values = {
            time: formatMs(elapsed), moves: active ? active.moves : 0,
            solved: session.solved,
            best: session.bestMs === null ? '—' : formatMs(session.bestMs),
            average: session.solved ? formatMs(session.totalMs / session.solved) : '—'
        };
        Object.keys(values).forEach(function (key) {
            var el = modal.querySelector('[data-stat="' + key + '"]');
            if (el) el.textContent = values[key];
        });
    }
    function startTicker() {
        window.requestAnimationFrame(function tick() {
            if (!active) return;
            updateStats(); window.requestAnimationFrame(tick);
        });
    }

    function finish(board) {
        if (board.finished) return;
        board.finished = true;
        var elapsed = board.startedAt ? performance.now() - board.startedAt : 0;
        session.solved++;
        session.totalMs += elapsed;
        session.bestMs = session.bestMs === null ? elapsed : Math.min(session.bestMs, elapsed);
        updateStats();
        board.previewing = false;
        board.el.classList.remove('is-previewing');
        board.el.classList.add('is-complete');
        var previewButton = modal.querySelector('[data-game-preview]');
        if (previewButton) previewButton.disabled = true;
        var scoreForm = modal.querySelector('[data-score-form]');
        if (scoreForm) scoreForm.hidden = false;
        window.setTimeout(function () {
            if (!active) return;
            board.el.classList.add('is-solved-pulse');
            window.setTimeout(function () {
                if (!active) return;
                board.el.classList.remove('is-solved-pulse');
                modal.querySelector('.go-game-dialog').classList.add('is-changing');
                window.setTimeout(function () {
                    if (!active) return;
                    modal.querySelector('.go-game-dialog').classList.remove('is-changing');
                    nextPuzzle();
                }, reduced.matches ? 80 : 650);
            }, reduced.matches ? 150 : 1900);
        }, reduced.matches ? 300 : 2000);
    }

    function clickBoard(event) {
        if (!active || active.finished) return;
        if (performance.now() < suppressBoardClickUntil) return;
        var rect = active.el.getBoundingClientRect();
        var col = Math.max(0, Math.min(3, Math.floor((event.clientX - rect.left) / (rect.width / 4))));
        var row = Math.max(0, Math.min(3, Math.floor((event.clientY - rect.top) / (rect.height / 4))));
        move(active, row * 4 + col, true);
    }
    function keyBoard(event) {
        if (!active) return;
        if (event.key === 'Tab' && modal) {
            var focusable = Array.prototype.slice.call(modal.querySelectorAll('button:not([disabled]),a[href]'));
            if (focusable.length) {
                var at = focusable.indexOf(document.activeElement);
                if (event.shiftKey && at <= 0) { event.preventDefault(); focusable[focusable.length - 1].focus(); }
                if (!event.shiftKey && at === focusable.length - 1) { event.preventDefault(); focusable[0].focus(); }
            }
            return;
        }
        var lower = event.key.toLowerCase();
        var arrow = event.key === 'ArrowUp' || event.key === 'ArrowDown' ||
            event.key === 'ArrowLeft' || event.key === 'ArrowRight';
        var letterMove = lower === 'w' || lower === 'a' || lower === 's' || lower === 'd';
        var editable = event.target && (event.target.matches('input, textarea, select') || event.target.isContentEditable);
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeModal();
            return;
        }
        if (!arrow && !letterMove) return;

        // While the puzzle is open it exclusively owns navigation keys. This
        // listener runs in capture phase so the global post hotkeys cannot
        // navigate away before the puzzle receives the same arrow event.
        event.preventDefault();
        event.stopImmediatePropagation();
        if (active.finished || (editable && letterMove)) return;

        var e = active.empty, from = -1;
        if (event.key === 'ArrowUp' || lower === 'w') from = e + 4;
        if (event.key === 'ArrowDown' || lower === 's') from = e - 4;
        if (event.key === 'ArrowLeft' || lower === 'a') from = e + 1;
        if (event.key === 'ArrowRight' || lower === 'd') from = e - 1;
        if (from >= 0 && from < 16) move(active, from, true);
    }

    selectPalette();
    placeSoloPuzzleAction();
    if (typeof MutationObserver !== 'undefined') {
        new MutationObserver(placeSoloPuzzleAction).observe(document.body, { childList: true, subtree: true });
    }
    // The landing page may come from the anonymous page cache. Draw a fresh
    // browser-side sample from the complete rendered grid, so reloads change
    // the photographs rather than merely their positions.
    var boardElements = shuffled(Array.prototype.slice.call(root.querySelectorAll('.go-puzzle')));
    var poolNode = document.getElementById('go-puzzle-candidates');
    var sample = [];
    if (poolNode) {
        sample = shuffled(Array.prototype.slice.call(poolNode.children).map(function (node) {
            return node.dataset;
        }));
    }
    boardElements.forEach(function (el, index) {
        var image = sample[index];
        if (!image) return;
        el.dataset.thumb = image.thumb;
        el.dataset.full = image.full;
        el.dataset.postUrl = image.postUrl;
        el.dataset.label = image.label || 'Photograph';
        el.dataset.focusX = image.focusX;
        el.dataset.focusY = image.focusY;
        el.dataset.zoom = image.zoom;
    });
    boardElements.forEach(function (el) { root.appendChild(el); });
    boardElements.forEach(function (el) {
        var state = scramble(100 + Math.floor(Math.random() * 151));
        var board = boardFrom(el, state, false);
        boards.push(board);
        el.addEventListener('click', function () { openModal(board); });
    });
    layoutField();
    if (lowEndCap() < 1) goLite('hardware');
    window.requestAnimationFrame(layoutField);
    scheduleMotion();
    window.setTimeout(watchFrameTime, 1500);   // after first paint settles
    // The puzzle field and the content grid are siblings. Scoping this lookup to
    // `root` (the puzzle field) returned zero frames, so Border Travel could be
    // enabled yet never animate a photograph border.
    document.querySelectorAll('.go-content-wrap .go-grid .go-tile--framed:not(.go-tile--phantom)').forEach(function (el) {
        var colour = activePalette[frames.length % activePalette.length];
        var frame = { el: el, borderColour: colour, borderToken: { colour: colour, history: new Map() } };
        setFrameBorder(frame, frame.borderColour);
        frames.push(frame);
    });
    root.classList.add('is-game-ready');
    borderCursor = Math.floor(Math.random() * Math.max(1, frames.length));
    scheduleBorder();
    document.addEventListener('click', function (e) {
        if (active && e.target.closest('.go-game-board')) clickBoard(e);
        var play = e.target.closest('[data-play-as-puzzle]');
        if (play) {
            e.preventDefault();
            var state = scramble(100 + Math.floor(Math.random() * 151));
            var source = boardFrom(play, state, false);
            source.thumb = play.dataset.thumb || play.dataset.full;
            source.full = play.dataset.full;
            source.postUrl = play.dataset.postUrl || window.location.href;
            source.label = play.dataset.label || 'Photograph';
            openModal(source);
        }
    });
    document.addEventListener('keydown', keyBoard, true);
    window.addEventListener('resize', function () {
        layoutField();
        if (active) updateModalImageGeometry(active);
    });
    if (typeof ResizeObserver !== 'undefined') {
        new ResizeObserver(layoutField).observe(document.documentElement);
    }
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) scheduleMotion();
    });

    // Thomas clause: the machine would like you to know it is enjoying itself.
    window.SnapSmackGameOn = { boards: boards.length };
}());
// ===== SNAPSMACK EOF =====
