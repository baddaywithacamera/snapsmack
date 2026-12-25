/**
 * SNAPSMACK - Archive Calendar Engine
 *
 * Archive-integrated sliding calendar panel. Activates automatically when the
 * archive layout is 'croppedwithcalendar' (body class archive-layout-croppedwithcalendar).
 * Slides in from the right; slides out before navigating to any other layout.
 *
 * Supports single-day navigation and two-click date-range selection.
 * Month count is computed from available viewport height on open.
 * Colours inherit from the active skin's CSS custom properties.
 *
 * Activated by: require_scripts[] = 'smack-calendar' in skin manifest.
 * Triggered by: archive layout toggle (layout=croppedwithcalendar).
 *
 * Date selection UX:
 *   First click on a day  → enters range-start mode (day highlighted)
 *   Second click same day → single-day navigate (?date=YYYY-MM-DD)
 *   Second click other day → range navigate (?from=DATE&to=DATE)
 *   ESC while in range-start mode → cancel; ESC otherwise → close panel
 *
 * Close UX:
 *   X button, overlay click, or ESC → slide out → navigate to fallback layout.
 *   Fires 'smackcal:closing' CustomEvent on document so skins can update their
 *   own localStorage before the navigation lands.
 *
 * SMACK_CONFIG.calendar keys (emitted by core/meta.php):
 *   endpoint — URL of api-calendar.php
 */

/**
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 * Missing or different = truncated/corrupted. Restore before saving.
 */


(function () {
    'use strict';

    // ── Config ─────────────────────────────────────────────────────────────

    var cfg      = (window.SMACK_CONFIG && window.SMACK_CONFIG.calendar) || {};
    var ENDPOINT = cfg.endpoint || '/api-calendar.php';

    // Height of one rendered month block (heading + day-of-week row + grid + margin).
    var MONTH_BLOCK_H = 215;
    var PANEL_CHROME  = 120; // header + nav + padding

    // ── State ──────────────────────────────────────────────────────────────

    var panel       = null;
    var overlay     = null;
    var calBody     = null;
    var rangeHint   = null;
    var isOpen      = false;
    var isLoading   = false;
    var monthOffset = 0;
    var computedMonths = 1;

    var rangeStart  = null;
    var allDayCells = [];

    // ── DOM construction ───────────────────────────────────────────────────

    function buildPanel() {
        // Transparent overlay behind the panel — closes on click-outside
        overlay = document.createElement('div');
        overlay.id = 'smack-cal-overlay';
        overlay.addEventListener('click', closePanel);
        document.body.appendChild(overlay);

        panel = document.createElement('div');
        panel.id = 'smack-cal-panel';
        panel.setAttribute('aria-label', 'Archive Calendar');
        panel.setAttribute('role', 'complementary');
        panel.classList.add(cfg.side === 'left' ? 'smack-cal--left' : 'smack-cal--right');

        var header = document.createElement('div');
        header.className = 'smack-cal-header';

        var title = document.createElement('span');
        title.className = 'smack-cal-title';
        title.textContent = 'Browse by Date';
        header.appendChild(title);

        var closeBtn = document.createElement('button');
        closeBtn.className = 'smack-cal-close';
        closeBtn.setAttribute('aria-label', 'Close calendar');
        closeBtn.innerHTML = '&#x2715;';
        closeBtn.addEventListener('click', closePanel);
        header.appendChild(closeBtn);
        panel.appendChild(header);

        rangeHint = document.createElement('div');
        rangeHint.className = 'smack-cal-range-hint';
        rangeHint.style.display = 'none';
        panel.appendChild(rangeHint);

        calBody = document.createElement('div');
        calBody.className = 'smack-cal-months';
        panel.appendChild(calBody);

        var navRow = document.createElement('div');
        navRow.className = 'smack-cal-nav';

        var prevBtn = document.createElement('button');
        prevBtn.className = 'smack-cal-nav-btn';
        prevBtn.innerHTML = '&larr; Earlier';
        prevBtn.addEventListener('click', function () { monthOffset--; loadData(); });

        var nextBtn = document.createElement('button');
        nextBtn.id = 'smack-cal-next';
        nextBtn.className = 'smack-cal-nav-btn smack-cal-nav-next';
        nextBtn.innerHTML = 'Later &rarr;';
        nextBtn.addEventListener('click', function () {
            if (monthOffset < 0) { monthOffset++; loadData(); }
        });

        navRow.appendChild(prevBtn);
        navRow.appendChild(nextBtn);
        panel.appendChild(navRow);

        document.body.appendChild(panel);
    }

    // ── Close ──────────────────────────────────────────────────────────────

    function closePanel() {
        // 0.7.79: calendar is independent of layout. Just close + persist
        // state. No navigation, no full page reload.
        slideOutThen(function () {
            isOpen = false;
            document.documentElement.setAttribute('data-archive-calendar', 'closed');
            try { localStorage.setItem('smack_archive_calendar', 'closed'); } catch (e) {}
            document.cookie = 'smack_archive_calendar=closed; path=/; max-age=31536000; SameSite=Lax';
            // Update the toggle button's pressed state.
            var btn = document.querySelector('[data-calendar-toggle]');
            if (btn) {
                btn.setAttribute('aria-pressed', 'false');
                btn.classList.remove('alt-btn--active');
            }
            try {
                document.dispatchEvent(new CustomEvent('smackcal:closed'));
            } catch (e) {}
        });
    }

    // ── Viewport height → month count ──────────────────────────────────────
    // Prefer the admin-configured value (SMACK_CONFIG.calendar.months).
    // Fall back to viewport-derived count only when not set.

    function computeMonthCount() {
        if (cfg.months && cfg.months > 0) {
            return cfg.months;
        }
        var available = window.innerHeight - PANEL_CHROME;
        return Math.max(1, Math.floor(available / MONTH_BLOCK_H));
    }

    // ── AJAX ───────────────────────────────────────────────────────────────

    // SS-1912: RECENT POSTS LISTED. The owner's count (5-20, Archive
    // Appearance) arrives as SMACK_CONFIG.calendar.postCount (public-config.php)
    // and api-calendar.php already returns that many recent_posts. Since
    // 0.7.159 this script asked for 5 and never drew the list.
    function recentCount() {
        var n = parseInt(cfg.postCount, 10);
        if (isNaN(n)) n = 10;
        return Math.max(5, Math.min(20, n));
    }

    // A post link the list may draw: an absolute http(s) URL or a site path.
    // "//host" and "/\\host" are paths in form only -- browsers read both as
    // another site -- so they are refused (Muse 16654 and 16784, SS-1916).
    function isPostLink(url) {
        return typeof url === 'string' && /^(https?:\/\/|\/(?![\/\\]))/.test(url);
    }

    // Returns null when no post survives, so no bare "Recent" heading is
    // drawn. Invalid links are dropped BEFORE the owner's count is applied,
    // so they cannot take a slot from a real post (SS-1916).
    function buildRecentBlock(posts) {
        var usable = (posts || []).filter(function (post) {
            return post && isPostLink(post.url);
        }).slice(0, recentCount());
        if (!usable.length) return null;
        var wrap = document.createElement('div');
        wrap.className = 'smack-cal-month smack-cal-recent';
        var heading = document.createElement('div');
        heading.className = 'smack-cal-month-name';
        heading.textContent = 'Recent';
        wrap.appendChild(heading);
        var list = document.createElement('ul');
        list.className = 'smack-cal-recent-list';
        usable.forEach(function (post) {
            var item = document.createElement('li');
            var link = document.createElement('a');
            link.href = post.url;
            link.textContent = String(post.title || '');
            item.appendChild(link);
            if (post.date) {
                var date = document.createElement('span');
                date.className = 'smack-cal-recent-date';
                date.textContent = String(post.date).slice(0, 10);
                item.appendChild(date);
            }
            list.appendChild(item);
        });
        wrap.appendChild(list);
        return wrap;
    }

    function loadData() {
        if (isLoading) return;
        isLoading = true;
        calBody.innerHTML = '<p class="smack-cal-loading-msg">Loading…</p>';

        computedMonths = computeMonthCount();

        var url = ENDPOINT
            + '?offset='  + encodeURIComponent(monthOffset)
            + '&months='  + encodeURIComponent(computedMonths)
            + '&count='   + encodeURIComponent(recentCount());

        var xhr = new XMLHttpRequest();
        xhr.open('GET', url, true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) return;
            isLoading = false;
            if (xhr.status === 200) {
                try { renderCalendar(JSON.parse(xhr.responseText)); }
                catch (e) { calBody.innerHTML = '<p class="smack-cal-error">Parse error.</p>'; }
            } else {
                calBody.innerHTML = '<p class="smack-cal-error">Could not load calendar.</p>';
            }
        };
        xhr.send();

        var nextBtn = document.getElementById('smack-cal-next');
        if (nextBtn) nextBtn.disabled = (monthOffset >= 0);
    }

    // ── Render ─────────────────────────────────────────────────────────────

    function renderCalendar(data) {
        calBody.innerHTML = '';
        allDayCells = [];

        if (!data || !data.months || !data.months.length) {
            calBody.innerHTML = '<p class="smack-cal-error">No data.</p>';
            return;
        }

        data.months.forEach(function (monthData) {
            calBody.appendChild(buildMonthBlock(monthData, data.base_url));
        });
        if (data.recent_posts && data.recent_posts.length) {
            var recent = buildRecentBlock(data.recent_posts);
            if (recent) calBody.appendChild(recent);
        }

        updateRangeHighlights();
    }

    function buildMonthBlock(monthData, baseUrl) {
        var wrap = document.createElement('div');
        wrap.className = 'smack-cal-month';

        var heading = document.createElement('div');
        heading.className = 'smack-cal-month-name';
        heading.textContent = monthData.name + ' ' + monthData.year;
        wrap.appendChild(heading);

        var grid = document.createElement('div');
        grid.className = 'smack-cal-grid';

        ['Mo','Tu','We','Th','Fr','Sa','Su'].forEach(function (d) {
            var hdr = document.createElement('div');
            hdr.className = 'smack-cal-dow';
            hdr.textContent = d;
            grid.appendChild(hdr);
        });

        var firstDate   = new Date(monthData.year, monthData.month - 1, 1);
        var startOffset = (firstDate.getDay() + 6) % 7;
        var daysInMonth = new Date(monthData.year, monthData.month, 0).getDate();

        var today    = new Date();
        var todayKey = today.getFullYear() + '-' + pad(today.getMonth() + 1) + '-' + pad(today.getDate());

        for (var i = 0; i < startOffset; i++) {
            var empty = document.createElement('div');
            empty.className = 'smack-cal-day smack-cal-day--empty';
            grid.appendChild(empty);
        }

        for (var d = 1; d <= daysInMonth; d++) {
            var dateKey = monthData.year + '-' + pad(monthData.month) + '-' + pad(d);
            var count   = monthData.days[dateKey] || 0;

            var cell = document.createElement('div');
            cell.className = 'smack-cal-day';
            if (dateKey === todayKey)  cell.classList.add('smack-cal-day--today');
            if (count > 0)             cell.classList.add('smack-cal-day--has-post');

            cell.dataset.date  = dateKey;
            cell.dataset.count = count;
            cell.textContent   = d;

            if (count > 0) {
                cell.title = count + (count === 1 ? ' photo' : ' photos');
            }

            cell.addEventListener('click', function () { onDayClick(this); });
            cell.addEventListener('mouseenter', function () { onDayHover(this.dataset.date); });

            grid.appendChild(cell);
            allDayCells.push({ dateKey: dateKey, el: cell });
        }

        wrap.appendChild(grid);
        return wrap;
    }

    // ── Day interaction ────────────────────────────────────────────────────

    function onDayClick(cell) {
        var dateKey = cell.dataset.date;

        if (!rangeStart) {
            rangeStart = dateKey;
            showRangeHint('Now click an end date — or click the same date for a single day.');
            updateRangeHighlights();
            calBody.classList.add('smack-cal-range-mode');
        } else if (dateKey === rangeStart) {
            var url = buildArchiveUrl({ date: dateKey });
            navigateTo(url);
        } else {
            var d1 = rangeStart < dateKey ? rangeStart : dateKey;
            var d2 = rangeStart < dateKey ? dateKey : rangeStart;
            var url = buildArchiveUrl({ from: d1, to: d2 });
            navigateTo(url);
        }
    }

    function onDayHover(dateKey) {
        if (!rangeStart) return;
        var lo = rangeStart < dateKey ? rangeStart : dateKey;
        var hi = rangeStart < dateKey ? dateKey : rangeStart;
        allDayCells.forEach(function (c) {
            if (c.dateKey >= lo && c.dateKey <= hi) {
                c.el.classList.add('smack-cal-day--in-range-preview');
            } else {
                c.el.classList.remove('smack-cal-day--in-range-preview');
            }
        });
    }

    function updateRangeHighlights() {
        allDayCells.forEach(function (c) {
            c.el.classList.remove('smack-cal-day--range-start', 'smack-cal-day--in-range-preview');
            if (c.dateKey === rangeStart) {
                c.el.classList.add('smack-cal-day--range-start');
            }
        });
    }

    function clearRange() {
        rangeStart = null;
        rangeHint.style.display = 'none';
        calBody.classList.remove('smack-cal-range-mode');
        allDayCells.forEach(function (c) {
            c.el.classList.remove(
                'smack-cal-day--range-start',
                'smack-cal-day--in-range-preview'
            );
        });
    }

    function showRangeHint(msg) {
        rangeHint.textContent = msg;
        rangeHint.style.display = 'block';
    }

    // ── URL building ───────────────────────────────────────────────────────

    function buildArchiveUrl(params) {
        // 0.7.79: calendar is independent of layout. Date filter URLs no
        // longer need a ?layout= param — server uses cookie + admin default.
        var base = window.location.pathname;
        var parts = [];
        if (params.date) parts.push('date=' + encodeURIComponent(params.date));
        if (params.from) parts.push('from=' + encodeURIComponent(params.from));
        if (params.to)   parts.push('to='   + encodeURIComponent(params.to));
        return parts.length ? (base + '?' + parts.join('&')) : base;
    }

    function navigateTo(url) {
        window.location.href = url;
    }

    function getLayoutSlugFromUrl(url) {
        var m = url.match(/[?&]layout=([^&]+)/);
        return m ? decodeURIComponent(m[1]) : 'cropped';
    }

    // ── Open / Close ───────────────────────────────────────────────────────

    function open() {
        if (isOpen) return;
        isOpen = true;
        if (overlay) overlay.classList.add('smack-cal-overlay--visible');
        panel.getBoundingClientRect();
        panel.classList.add('smack-cal-panel--open');
        document.documentElement.setAttribute('data-archive-calendar', 'open');
        try { localStorage.setItem('smack_archive_calendar', 'open'); } catch (e) {}
        document.cookie = 'smack_archive_calendar=open; path=/; max-age=31536000; SameSite=Lax';
        var btn = document.querySelector('[data-calendar-toggle]');
        if (btn) {
            btn.setAttribute('aria-pressed', 'true');
            btn.classList.add('alt-btn--active');
        }
        loadData();
    }

    function toggle() {
        if (isOpen) closePanel();
        else        open();
    }

    function slideOutThen(cb) {
        if (overlay) overlay.classList.remove('smack-cal-overlay--visible');
        panel.classList.remove('smack-cal-panel--open');
        setTimeout(cb, 340);
    }

    // Find the URL for the first non-calendar layout.
    // Skins may use <a href> or <button data-layout> — handle both.
    function findFallbackLayoutLink() {
        var els = document.querySelectorAll('[data-layout]');
        for (var i = 0; i < els.length; i++) {
            var layout = els[i].dataset.layout;
            if (layout && layout !== 'croppedwithcalendar') {
                return els[i].href || ('archive.php?layout=' + encodeURIComponent(layout));
            }
        }
        return 'archive.php';
    }

    // ── Keyboard ───────────────────────────────────────────────────────────

    function onKeydown(e) {
        if (e.key === 'Escape') {
            if (rangeStart) {
                clearRange();
            } else if (isOpen) {
                closePanel();
            }
        }
    }

    // ── Wire calendar toggle button (the [C] button in archive header) ───
    // and hotkey handler (C key on archive page).

    function wireCalendarToggle() {
        var btn = document.querySelector('[data-calendar-toggle]');
        if (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                toggle();
            });
        }
        document.addEventListener('keydown', function (e) {
            // Only when calendar is enabled and user isn't typing in a field.
            if (!btn) return;
            var t = e.target;
            if (t && (t.tagName === 'INPUT' || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT' || t.isContentEditable)) return;
            if (e.key === 'c' || e.key === 'C') {
                e.preventDefault();
                toggle();
            }
        });
    }

    // ── Util ───────────────────────────────────────────────────────────────

    function pad(n) { return n < 10 ? '0' + n : '' + n; }

    // ── Init ───────────────────────────────────────────────────────────────

    document.addEventListener('DOMContentLoaded', function () {
        // 0.7.79: calendar engine activates whenever the calendar toggle
        // button is present (admin enabled it). Initial open/closed state
        // comes from the <html data-archive-calendar="..."> attribute set
        // server-side from the cookie.
        var hasToggle = !!document.querySelector('[data-calendar-toggle]');
        if (!hasToggle) return;

        buildPanel();
        wireCalendarToggle();

        document.addEventListener('keydown', onKeydown);

        window.addEventListener('resize', function () {
            if (!isOpen || isLoading) return;
            var newCount = computeMonthCount();
            if (newCount !== computedMonths) loadData();
        });

        // Open if server said open (data-attr already set by the inline
        // script in archive.php from the cookie).
        var initialState = document.documentElement.getAttribute('data-archive-calendar');
        // SS-1911: a strict archive page states the server's resolved state in
        // SMACK_CONFIG.calendar.open (core/public-config.php). It is the same
        // answer the shared C button's aria-pressed carries, and it reaches a
        // skin whose own C button carries none (SLICKR).
        if (!initialState && typeof cfg.open === 'boolean') initialState = cfg.open ? 'open' : 'closed';
        // SS-1911: strict skins print no data-archive-calendar. archive.php's
        // ss-archive-state.js set it; the strict path never loads that script,
        // so CALENDAR STARTS OPEN did nothing on every strict skin from
        // CHAPLIN 0.2.17 (46f412a27) on -- the C button lit up and the panel
        // stayed shut. The shared archive controls already print the server's
        // resolved state (owner default, then the visitor's cookie) on the
        // button itself, so read it there when the attribute is absent.
        if (!initialState) {
            var stateBtn = document.querySelector('[data-calendar-toggle]');
            if (stateBtn && stateBtn.getAttribute('aria-pressed') === 'true') initialState = 'open';
        }
        if (initialState === 'open') {
            open();
        }

        window.smackCalendar = { open: open, close: close, toggle: toggle };
    });

}());

// ===== SNAPSMACK EOF =====
