/**
 * SNAPSMACK - NEXT ITEM (SS-1788), standalone site copy
 *
 * SNAPSMACK_EOF_HEADER
 * An output with a JSON line list in data-ss-next-item-on-load can use the
 * same random selection on load. Its initial HTML is its no-script fallback.
 *
 * Each click of a button shows the next line of a list in a box, looping in
 * order. Nothing else: no request, no storage, no HTML.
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

    function startingPosition(lines, random) {
        return random ? Math.floor(Math.random() * lines.length) : 0;
    }

    var advanceByName = Object.create(null);

    function bindList(name) {
        var list = byName('data-ss-next-item-list', name)[0];
        var lines = linesOf(list);
        var box = byName('data-ss-next-item-out', name)[0];
        if (!box || lines.length === 0) return;

        var position = startingPosition(lines, list.getAttribute('data-ss-next-item-random') !== null);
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
            if (!Array.isArray(lines) || lines.length === 0) continue;
            var line = lines[startingPosition(lines, true)];
            if (typeof line === 'string' && line !== box.textContent) box.textContent = line;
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
