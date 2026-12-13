/**
 * SNAPSMACK - THE OTHER SIDE crossover engine
 *
 * Purpose: crosses a dual-reality skin over to its other side -- the random
 * sub-second glimpse, and the FAUXLIVIA crossover that also swaps the page's
 * words for their alternates and stays until OLIVIA.
 * Presentation lives in the skin stylesheet; this engine only crosses the
 * documented class boundary and swaps text on elements carrying data-ref.
 *
 * Contract:
 *   retro-flicker  start classic, briefly show Other Side
 *   other-flicker  start on the Other Side, briefly show classic
 *   *-stable variants never glimpse; the FAUXLIVIA box still works
 *   retro-classic never glimpses and has no box (plain Kubrick, room 12221)
 *   [data-ref="p12.t"]  a reference crossover.php may hold an alternate for
 *
 * THE GLIMPSE is moved unchanged from ss-engine-other-side.js (renamed in
 * 1015D): every 25-35 minutes on a *-flicker variant, swap at 120 ms, back
 * at 980 ms, visual only (room 12200 default 2), never under reduced motion.
 *
 * THE CROSSOVER (rooms 11615, 12206, 14862): Shift+Ctrl+F opens a box.
 * FAUXLIVIA starts fetching the page's alternates at once and crosses two seconds later or
 * once the alternates are ready, whichever is later. A reference with no
 * alternate keeps its original. If the fetch fails, it crosses visually.
 *
 * IT STAYS CROSSED UNTIL OLIVIA, ACROSS PAGES (Sean, 9 Dec 11:19, room 15496).
 * It used to reset on every page ("each page starts normal"), so any link sent
 * the visitor back. FAUXLIVIA now remembers the crossing the way the archive
 * layout and calendar engines remember a choice: a guarded localStorage entry
 * plus a first-party cookie. OLIVIA forgets it; nothing else does. A page that
 * loads remembered crosses at once, without the wait or the tear, and fetches
 * its own alternates. Nothing is fetched at page load unless remembered.
 *
 * THE LABEL (room 15485): the box shows a label whose words come from the
 * SKIN, never this engine: data-crossover-label-retro / -other on the page
 * element, for the classic and the other side. No attribute, no label.
 *
 * Enable: declare "crossover": true in the skin manifest, mark a template
 * container with data-ss-crossover-root, and render the shared footer.
 * Optional "crossover_theme" supplies the alternate footer credit.
 * ("smack-other-side" is kept as an alias so an older skin manifest still
 * loads this engine).
 * Family: Skin engines (ss-engine-*) -- public-facing behaviour a skin can switch on
 *
 * SNAPSMACK_EOF_HEADER
 *     // ===== SNAPSMACK EOF =====
 * Last non-empty line of this file MUST match the line above.
 */

document.addEventListener('DOMContentLoaded', function (scriptUrl) {
    'use strict';

    const configElement = document.querySelector('[data-ss-crossover-config]');
    if (!configElement) return;
    const config = JSON.parse(configElement.dataset.ssCrossoverConfig);
    const page = document.querySelector(config.selector || '[data-ss-crossover-root]');
    if (!page) return;

    const variant = config.variant;
    const productionEnabled = variant === 'retro-flicker' || variant === 'other-flicker';
    const testMode = config.test === true;
    const boxEnabled = variant !== 'retro-classic';
    if (!productionEnabled && !testMode && !boxEnabled) return;

    // An atmospheric surprise, not essential information: under reduced motion
    // the random glimpse never runs and the crossover skips its tear animation.
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const body = document.body;
    const themeCredit = document.querySelector('[data-ss-crossover-classic][data-ss-crossover-other]');
    const visualTargets = new Set([page, body]);
    page.classList.add('ss-crossover-root');
    body.classList.add('ss-crossover-enabled');
    const baseIsOther = variant.startsWith('other-');
    const minimumDelay = 25 * 60 * 1000;
    const delayRange = 10 * 60 * 1000;
    let timer = null;
    let currentIsOther = baseIsOther;
    let crossing = false;
    let crossed = false;

    // The favicon swap lives in the reusable favicon engine; load it from this
    // engine's own folder if the skin did not declare it.
    if (!window.SnapFavicon && scriptUrl) {
        const helper = document.createElement('script');
        helper.src = new URL('ss-engine-favicon.js', scriptUrl).href;
        document.head.append(helper);
    }

    function setVisualState(active, ...states) {
        for (const state of states) {
            const alias = config.aliases?.[state];
            for (const element of visualTargets) {
                element.classList.toggle('ss-crossover-' + state, active);
                if (alias) element.classList.toggle(alias, active);
            }
        }
    }

    function setOtherSide(active) {
        currentIsOther = active;
        setVisualState(active, 'active');
        if (themeCredit) {
            themeCredit.textContent = active ? themeCredit.dataset.ssCrossoverOther : themeCredit.dataset.ssCrossoverClassic;
        }
    }

    // --- REMEMBERING A CROSSING ----------------------------------------------
    // The sibling pattern from ss-engine-archive-toggle.js: a cookie and a
    // guarded localStorage entry, either of which is enough to remember.
    // Remembering is a stored preference, so it follows the storage consent
    // engine's contract (ss-engine-consent.js: "other engines check before
    // writing to storage"): it is written only when snapConsent.ok(). A
    // visitor who has not allowed preferences crosses page by page, as before.
    // Forgetting is always allowed.
    const memoryKey = 'snapsmack_crossover';
    function mayRemember() {
        return !!(window.snapConsent && typeof window.snapConsent.ok === 'function' && window.snapConsent.ok());
    }
    function rememberCrossing(on) {
        if (on && !mayRemember()) return;
        document.cookie = memoryKey + '=' + (on ? 'other' : '') + '; path=/; max-age='
            + (on ? 31536000 : 0) + '; SameSite=Lax';
        try {
            if (on) localStorage.setItem(memoryKey, 'other');
            else localStorage.removeItem(memoryKey);
        } catch (e) { /* storage blocked: the cookie still remembers */ }
    }
    function crossingRemembered() {
        try { if (localStorage.getItem(memoryKey) === 'other') return true; } catch (e) { /* blocked */ }
        return String(document.cookie || '').split(';').some(function (part) {
            return part.trim() === memoryKey + '=other';
        });
    }

    function showObserverFavicon() {
        if (!scriptUrl || !window.SnapFavicon) return function () {};
        return window.SnapFavicon.swap(new URL('../site-images/september.png', scriptUrl).href);
    }

    function schedule() {
        window.clearTimeout(timer);
        if (!productionEnabled || reducedMotion) return;
        const delay = minimumDelay + Math.floor(Math.random() * delayRange);
        timer = window.setTimeout(cross, delay);
    }

    function cross() {
        if (document.hidden || crossing || crossed) {
            schedule();
            return;
        }

        crossing = true;
        const startingSide = currentIsOther;
        const restoreFavicon = showObserverFavicon();
        setVisualState(true, 'tear');

        window.setTimeout(function () {
            setOtherSide(!startingSide);
        }, 120);

        window.setTimeout(function () {
            setOtherSide(startingSide);
            setVisualState(true, 'snap');
        }, 980);

        window.setTimeout(function () {
            setVisualState(false, 'tear', 'snap');
            restoreFavicon();
            crossing = false;
            schedule();
        }, 1160);
    }

    // --- THE CROSSOVER ---------------------------------------------------------
    const refPattern = /^[spicalgmx][a-z0-9_-]{1,64}\.[a-z]$/;
    const preloadMs = 2 * 1000;
    const originals = new Map();
    const originalCaptions = new Map();
    let restoreCrossFavicon = function () {};
    let manualSnapTimer = null;
    let manualClearTimer = null;
    // Bumped by OLIVIA so a crossover still waiting out the preload window is
    // called off rather than landing after the visitor changed their mind.
    let crossToken = 0;

    function pageRefs() {
        const seen = new Set();
        document.querySelectorAll('[data-ref], [data-excerpt-ref]').forEach(function (el) {
            const ref = el.getAttribute('data-ref') || el.getAttribute('data-excerpt-ref') || '';
            if (refPattern.test(ref)) seen.add(ref);
        });
        document.querySelectorAll('img[data-caption-ref]').forEach(function (el) {
            const ref = el.getAttribute('data-caption-ref') || '';
            if (/^x[1-9][0-9]{0,9}\.c$/.test(ref)) seen.add(ref);
        });
        return Array.from(seen);
    }

    function fetchAlternates(refs) {
        if (!scriptUrl || !refs.length) return Promise.resolve({});
        const endpoint = new URL('../../crossover.php', scriptUrl);
        const batches = [];
        for (let i = 0; i < refs.length; i += 200) {
            const url = new URL(endpoint.href);
            url.searchParams.set('r', refs.slice(i, i + 200).join(','));
            batches.push(fetch(url.href, { credentials: 'omit', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : {}; })
                .catch(function () { return {}; }));
        }
        return Promise.all(batches).then(function (parts) {
            return Object.assign.apply(null, [{}].concat(parts.map(function (p) {
                return p && typeof p === 'object' ? p : {};
            })));
        });
    }

    function applyAlternates(alternates) {
        document.querySelectorAll('[data-ref], [data-excerpt-ref]').forEach(function (el) {
            const ref = el.getAttribute('data-ref') || el.getAttribute('data-excerpt-ref') || '';
            const entry = alternates[ref];
            if (!entry || typeof entry !== 'object') return;
            if (el.getAttribute('data-excerpt-ref')) {
                if (typeof entry.excerpt !== 'string' || entry.excerpt === '') return;
                if (!originals.has(el)) originals.set(el, el.innerHTML);
                el.textContent = entry.excerpt;
                return;
            }
            if (!originals.has(el)) originals.set(el, el.innerHTML);
            // Only a BODY reference may carry markup (rendered by the server's
            // own content pipeline); every other field is set as plain text.
            if (/\.b$/.test(ref) && typeof entry.html === 'string') el.innerHTML = entry.html;
            else if (typeof entry.text === 'string') el.textContent = entry.text;
        });
        document.querySelectorAll('img[data-caption-ref]').forEach(function (el) {
            const entry = alternates[el.getAttribute('data-caption-ref')];
            if (!entry || typeof entry.text !== 'string') return;
            if (!originalCaptions.has(el)) originalCaptions.set(el, el.getAttribute('data-caption'));
            el.setAttribute('data-caption', entry.text);
        });
        document.dispatchEvent(new Event('snapsmack:crossover:updated'));
    }

    function playManualBoundary() {
        if (reducedMotion) return;

        const tearMs = Number(page.dataset.crossoverTearMs) || 120;
        const snapMs = Number(page.dataset.crossoverSnapMs) || 300;
        window.clearTimeout(manualSnapTimer);
        window.clearTimeout(manualClearTimer);
        setVisualState(false, 'snap');
        setVisualState(true, 'manual', 'tear');

        manualSnapTimer = window.setTimeout(function () {
            setVisualState(false, 'tear');
            setVisualState(true, 'snap');
        }, tearMs);
        manualClearTimer = window.setTimeout(function () {
            setVisualState(false, 'snap', 'manual');
        }, snapMs);
    }

    function returnToClassic() {
        if (currentIsOther) playManualBoundary();
        setOtherSide(false);
    }

    // remembered: a page loading after an earlier FAUXLIVIA. It crosses now,
    // with no preload wait and no tear, so moving between pages is quiet.
    function crossOver(remembered) {
        if (crossed || crossing) return;
        crossing = true;
        window.clearTimeout(timer);
        const token = ++crossToken;
        const started = Date.now();
        if (remembered) setOtherSide(true);
        else rememberCrossing(true);
        fetchAlternates(pageRefs()).then(function (alternates) {
            if (token !== crossToken) return;
            window.setTimeout(function () {
                if (token !== crossToken) return;
                if (!remembered) playManualBoundary();
                setOtherSide(true);
                applyAlternates(alternates);
                restoreCrossFavicon = showObserverFavicon();
                crossing = false;
                crossed = true;
            }, remembered ? 0 : Math.max(0, preloadMs - (Date.now() - started)));
        });
    }

    function crossBack() {
        rememberCrossing(false);
        if (crossing && !crossed) {
            // OLIVIA during the preload window: call the crossover off.
            crossToken++;
            crossing = false;
            returnToClassic();
            schedule();
            return;
        }
        if (!crossed) {
            returnToClassic();
            return;
        }
        originals.forEach(function (html, el) { el.innerHTML = html; });
        originals.clear();
        originalCaptions.forEach(function (caption, el) {
            if (caption === null) el.removeAttribute('data-caption');
            else el.setAttribute('data-caption', caption);
        });
        originalCaptions.clear();
        document.dispatchEvent(new Event('snapsmack:crossover:updated'));
        returnToClassic();
        restoreCrossFavicon();
        restoreCrossFavicon = function () {};
        crossed = false;
        schedule();
    }

    if (boxEnabled) {
        const box = document.createElement('dialog');
        box.className = 'ss-crossover-box';
        const form = document.createElement('form');
        form.method = 'dialog';
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'ss-crossover-input';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.setAttribute('aria-label', 'Word');
        // The skin's words for each side, shown above the box (room 15485).
        const labelRetro = page.dataset.crossoverLabelRetro || '';
        const labelOther = page.dataset.crossoverLabelOther || '';
        const label = document.createElement('label');
        label.className = 'ss-crossover-label';
        input.id = 'ss-crossover-input';
        label.htmlFor = input.id;
        if (labelRetro || labelOther) form.append(label);
        form.append(input);
        const hintText = page.dataset.crossoverHint || '';
        if (hintText) {
            const hint = document.createElement('p');
            hint.className = 'ss-crossover-hint';
            hint.textContent = hintText;
            form.append(hint);
        }
        box.append(form);
        body.append(box);

        form.addEventListener('submit', function () {
            const word = input.value.trim().toUpperCase();
            input.value = '';
            if (word === 'FAUXLIVIA') crossOver();
            else if (word === 'OLIVIA') crossBack();
        });

        document.addEventListener('keydown', function (event) {
            if (!(event.ctrlKey && event.shiftKey && (event.key === 'F' || event.key === 'f'))) return;
            event.preventDefault();
            if (box.open) return;
            input.value = '';
            label.textContent = currentIsOther ? labelOther : labelRetro;
            if (label.textContent) input.removeAttribute('aria-label');
            else input.setAttribute('aria-label', 'Word');
            if (typeof box.showModal === 'function') box.showModal();
            else box.setAttribute('open', '');
            input.focus();
        });
    }

    // Ensure the body matches the server-rendered page before the first crossing.
    setOtherSide(baseIsOther);
    if (boxEnabled && !baseIsOther && crossingRemembered()) {
        crossOver(true);
    } else if (testMode) {
        timer = window.setTimeout(cross, 1500);
    } else {
        schedule();
    }
}.bind(null, document.currentScript?.src));
// ===== SNAPSMACK EOF =====
