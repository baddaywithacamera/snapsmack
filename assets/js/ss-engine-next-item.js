/**
 * SNAPSMACK - NEXT ITEM (SS-1788)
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
 * shares one position in the list.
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

    var position = Object.create(null);

    function init() {
        var buttons = document.querySelectorAll('[data-ss-next-item]');
        for (var i = 0; i < buttons.length; i++) {
            (function (button) {
                var name = button.getAttribute('data-ss-next-item') || '';
                if (name === '') return;
                var lines = linesOf(byName('data-ss-next-item-list', name)[0]);
                var box = byName('data-ss-next-item-out', name)[0];
                if (!box || lines.length === 0) return;
                if (!(name in position)) position[name] = 0;
                button.addEventListener('click', function () {
                    box.textContent = lines[position[name] % lines.length];
                    box.hidden = false;
                    position[name] += 1;
                });
            })(buttons[i]);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
// ===== SNAPSMACK EOF =====
