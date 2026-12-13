/**
 * SNAPSMACK - NEXT ITEM (SS-1788), standalone site copy
 *
 * SNAPSMACK_EOF_HEADER
 * An output with a JSON line list in data-ss-next-item-on-load can use the
 * shuffled list on load. Its initial HTML is its no-script fallback.
 *
 * Each click of a button shows the next line of a list in a box, looping in
 * order. Button lists make no requests and use no storage or HTML rendering.
 *
 * A skin asks for it by handle (require_scripts: "smack-next-item") and
 * writes three things in its own markup, joined by one shared name:
 *
 *     <button type="button" data-ss-next-item="NAME">...</button>
 *     <p role="alert" data-ss-next-item-out="NAME" hidden></p>
 *     <ol hidden data-ss-next-item-list="NAME"><li>one</li><li>two</li></ol>
 *
 * The lines are the text of the list's children, trimmed, blanks skipped.
 * They are written with textContent, so markup in a line shows as text. The
 * box is un-hidden on the first click. A role="alert" box is announced again
 * on every change, and the button is a real button, so Enter and Space
 * advance it as often as they are pressed. Every button with the same name
 * shares one position in the list. A list can opt into a random starting line
 * with data-ss-next-item-random. An input marked data-ss-next-item-enter="NAME"
 * advances that same list on Enter, without reading the input.
 *
 * WHY IT IS IN CORE. Skins may not ship JavaScript. Sean's ruling (4 Dec
 * 2026) keeps a skin's features in the skin, so this knows no skin and no
 * page: STANLEY's TURDPRESS jokes are one user of it.
 *
 * ===== SNAPSMACK EOF =====
 */
(function () {
    'use strict';

    function byName(attr, name) {
        var nodes = document.querySelectorAll('[' + attr + ']');
        var out = [];
        for (var i = 0; i < nodes.length; i++) {
            if (nodes[i].getAttribute(attr) === name) out.push(nodes[i]);
        }
        return out;
    }

    function linesOf(list) {
        var lines = [];
        var kids = list ? list.children : [];
        for (var i = 0; i < kids.length; i++) {
            var text = (kids[i].textContent || '').trim();
            if (text !== '') lines.push(text);
        }
        return lines;
    }

    function randomPosition(length) {
        return Math.floor(Math.random() * length);
    }

    var rotationKey = 'snapsmack-ca:tagline-rotation';
    var lastOnLoad;

    function nextOnLoad(lines) {
        var listId = JSON.stringify(lines);
        var state;
        try {
            state = JSON.parse(window.localStorage.getItem(rotationKey));
        } catch (_) {
            // Disabled or invalid storage leaves the page free to rotate.
        }
        var fallbackLast;
        try {
            fallbackLast = window.sessionStorage.getItem(rotationKey);
        } catch (_) {
            fallbackLast = lastOnLoad;
        }
        var last = fallbackLast || (state && state.last);

        var bag = !fallbackLast && state && state.listId === listId ? state.bag : null;
        if (!Array.isArray(bag) || new Set(bag).size !== bag.length ||
            !bag.every(function (line) { return lines.includes(line) && line !== last; })) {
            bag = [];
        }
        if (bag.length === 0) {
            bag = lines.slice();
            for (var i = bag.length - 1; i > 0; i--) {
                var j = randomPosition(i + 1);
                var swap = bag[i];
                bag[i] = bag[j];
                bag[j] = swap;
            }
            if (bag.length > 1 && bag[0] === last) {
                var next = 1 + randomPosition(bag.length - 1);
                bag[0] = bag[next];
                bag[next] = last;
            }
        }

        var line = bag.shift();
        lastOnLoad = line;
        try {
            window.localStorage.setItem(rotationKey, JSON.stringify({listId: listId, bag: bag, last: line}));
            try {
                window.sessionStorage.removeItem(rotationKey);
            } catch (_) {
                // The saved bag is sufficient.
            }
        } catch (_) {
            try {
                window.sessionStorage.setItem(rotationKey, line);
            } catch (_) {
                // Keep the last choice in memory if neither storage API is available.
            }
        }
        return line;
    }

    // data-ss-next-item-red maps each line to the word(s) shown in a span with
    // class tag-red in THAT line only (snapsmack.ca's tagline, Sean 12 Dec,
    // PM 16528). Built with DOM methods and textContent only: a line is never
    // parsed as HTML. Accept words and phrases containing only ASCII letters,
    // digits and single spaces so they can be used literally in the regex.
    function redWordsOf(box, line) {
        var map;
        try {
            map = JSON.parse(box.getAttribute('data-ss-next-item-red') || '{}');
        } catch (_) {
            return [];
        }
        if (!map || typeof map !== 'object' || Array.isArray(map)) return [];
        var words = Object.prototype.hasOwnProperty.call(map, line) ? map[line] : [];
        return Array.isArray(words) ? words.filter(function (w) {
            return typeof w === 'string' && /^[A-Za-z0-9]+(?: [A-Za-z0-9]+)*$/.test(w);
        }) : [];
    }

    function writeLine(box, line, words) {
        if (words.length === 0) {
            box.textContent = line;
            return;
        }
        var pattern = new RegExp('\\b(' + words.join('|') + ')\\b', 'g');
        while (box.firstChild) box.removeChild(box.firstChild);
        var parts = line.split(pattern);
        for (var i = 0; i < parts.length; i++) {
            if (parts[i] === '') continue;
            if (i % 2 === 1) {
                var span = document.createElement('span');
                span.className = 'tag-red';
                span.textContent = parts[i];
                box.appendChild(span);
            } else {
                box.appendChild(document.createTextNode(parts[i]));
            }
        }
    }

    var advanceByName = Object.create(null);

    function bindList(name) {
        var list = byName('data-ss-next-item-list', name)[0];
        var lines = linesOf(list);
        var box = byName('data-ss-next-item-out', name)[0];
        if (!box || lines.length === 0) return;

        var position = list.getAttribute('data-ss-next-item-random') !== null ? randomPosition(lines.length) : 0;
        function advance() {
            box.textContent = lines[position];
            box.hidden = false;
            position = (position + 1) % lines.length;
        }

        var inputs = byName('data-ss-next-item-enter', name);
        for (var i = 0; i < inputs.length; i++) {
            inputs[i].addEventListener('keydown', function (event) {
                if (event.key !== 'Enter' || event.isComposing || event.repeat) return;
                event.preventDefault();
                advance();
            });
        }
        return advance;
    }

    function init() {
        var onLoad = document.querySelectorAll('[data-ss-next-item-on-load]');
        for (var j = 0; j < onLoad.length; j++) {
            var box = onLoad[j];
            var lines;
            try {
                lines = JSON.parse(box.getAttribute('data-ss-next-item-on-load'));
            } catch (_) {
                continue;
            }
            if (!Array.isArray(lines)) continue;
            lines = Array.from(new Set(lines.filter(function (line) {
                return typeof line === 'string' && line.trim() !== '';
            })));
            if (lines.length === 0) continue;
            var line = nextOnLoad(lines);
            if (line !== box.textContent || box.children.length === 0) writeLine(box, line, redWordsOf(box, line));
        }

        var buttons = document.querySelectorAll('[data-ss-next-item]');
        for (var i = 0; i < buttons.length; i++) {
            var button = buttons[i];
            var name = button.getAttribute('data-ss-next-item') || '';
            if (name === '') continue;
            if (!(name in advanceByName)) advanceByName[name] = bindList(name);
            if (advanceByName[name]) button.addEventListener('click', advanceByName[name]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
// ===== SNAPSMACK EOF =====
