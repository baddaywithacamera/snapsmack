/**
 * Formats editor insertions using the vocabulary supplied by the admin header.
 */

// SNAPSMACK_EOF_HEADER
// The final line must be // ===== SNAPSMACK EOF =====

(() => {
    'use strict';
    const settings = document.querySelector('meta[name="snapsmack-shortcode-vocabulary"]');
    const vocabulary = settings ? JSON.parse(settings.content) : {};
    const names = vocabulary.names ?? {};
    const links = vocabulary.links ?? {};
    const enabled = settings?.dataset.greycodes === '1';
    const format = (template, useGreys = enabled) => {
        if (!useGreys) return template;
        return template.replace(/\[(\/?)([a-z][a-z0-9_-]*)([^\[\]\n\r]*)\]/gi, (token, slash, name, args) => {
            const key = name.toLowerCase();
            return Object.hasOwn(names, key) ? '{{' + slash + names[key] + args + '}}' : token;
        });
    };
    function formatLink(url, label, newTab, nofollow) {
        if (!enabled || nofollow || /[{}<>\n\r]/.test(label) || /[{}<>\s]/.test(url)) return null;
        const email = /^mailto:/i.test(url);
        if (!email && !/^https?:\/\//i.test(url)) return null;
        if (email && newTab) return null;
        const name = links[email ? 'email' : newTab ? 'new_window' : 'same_window'];
        if (!name) return null;
        return '{{' + name + ' ' + url.replace(/^mailto:/i, '') + ' ' + label + '}}';
    }
    window.SnapShortcodeVocabulary = Object.freeze({ names: Object.freeze(names), enabled, format, formatLink });
})();

// ===== SNAPSMACK EOF =====
