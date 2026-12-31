// SNAPSMACK_EOF_HEADER
// The final line must be // ===== SNAPSMACK EOF =====

(() => {
    'use strict';
    const settings = document.querySelector('meta[name="snapsmack-shortcode-vocabulary"]');
    const names = settings ? JSON.parse(settings.content) : {};
    const enabled = settings?.dataset.greycodes === '1';
    const format = (template, useGreys = enabled) => {
        if (!useGreys) return template;
        return template.replace(/\[(\/?)([a-z][a-z0-9_-]*)([^\[\]\r\n]*)\]/gi, (token, slash, name, args) => {
            const key = name.toLowerCase();
            return Object.hasOwn(names, key) ? '{{' + slash + names[key] + args + '}}' : token;
        });
    };
    window.SnapShortcodeVocabulary = Object.freeze({ names: Object.freeze(names), enabled, format });
})();

// ===== SNAPSMACK EOF =====
