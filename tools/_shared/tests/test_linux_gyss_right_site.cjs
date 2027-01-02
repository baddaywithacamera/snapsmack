// SNAPSMACK_EOF_HEADER: last non-empty line is the canonical JavaScript EOF marker.
// Run with node --experimental-vm-modules. Drives the real Linux GET YOUR SHIT
// SORTED page through its own buttons with two stand-in sites; no network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const file = process.env.GYSS_MAIN_JS ||
    path.resolve(__dirname, '../../linux/gyss/web/scripts/main.js');
const A = 'https://host.test/Alice', B = 'https://host.test/alice';
const settle = async () => { for (let i = 0; i < 40; i++) await new Promise(r => setImmediate(r)); };

async function page({ pingGate } = {}) {
    const sent = [], questions = [], elements = new Map(), started = [];
    const element = id => {
        if (!elements.has(id)) elements.set(id, {
            id, value: '', textContent: '', innerHTML: '', hidden: false, checked: false, dataset: {},
            listeners: {}, classList: { add() {}, remove() {}, toggle() {} },
            addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); },
            insertAdjacentHTML() {}, appendChild() {}, querySelectorAll: () => [], remove() {},
            querySelector: q => element(id + ' ' + q),
        });
        return elements.get(id);
    };
    const field = { value: 'title', addEventListener() {} };
    const document = {
        getElementById: element, createElement: () => element('new'),
        querySelector: () => null,
        querySelectorAll: q => q.startsWith('.repair-field') ? [field] : [],
        addEventListener(type, fn) { if (type === 'DOMContentLoaded') started.push(fn); },
    };
    class Api {
        constructor(url) { this.baseUrl = url; }
        async ping() {
            if (pingGate?.[this.baseUrl]) await pingGate[this.baseUrl];
            return { site_name: this.baseUrl, version: '1', site_mode: 'photoblog' };
        }
        async meta() { return { categories: [], albums: [] }; }
        async photos() { return { total: 1, photos: [{ id: 7, title: 'x', sort_order: 1 }] }; }
        async batchUpdate(u) { sent.push(['push', this.baseUrl, u[0].id]); return { applied: 1, failed: [], conflicts: [] }; }
        async enrichmentAudit() { return { items: [{ id: 9, missing: ['title'] }], ai_ready: true, prompt: 'p' }; }
        async enrichOne(id) { sent.push(['repair', this.baseUrl, id]); return { applied: ['title'] }; }
        async gramPosts() { return { total: 0, posts: [] }; }
    }
    const profiles = [A, B].map(url => ({ name: url, site_url: url, api_key: 'k', _path: url }));
    const session = { profile_name: A, site_url: A, filter: {}, unresolved_conflicts: [],
                      photos: [{ id: 7, title: 'mine', sort_order: 1, dirty: true }] };
    const modules = {
        './api.js': { SnapSmackGYSSAPI: Api },
        './profiles.js': {
            profileInventory: async () => ({ profiles, skipped: [] }),
            loadProfile: async p => profiles.find(x => x._path === p),
            saveProfile: async () => '', deleteProfile: async () => {}, touchProfile: async () => {},
        },
        './session.js': {
            createSession: (profile, filter, photos) => ({ profile_name: profile.name, site_url: profile.site_url,
                filter, photos, unresolved_conflicts: [] }),
            dirtyCount: s => s ? s.photos.filter(p => p.dirty).length : 0, markDirty() {},
            clearDirty: (s, ids) => s.photos.forEach(p => { if (ids.includes(p.id)) p.dirty = false; }),
            addConflicts() {}, removeConflict() {}, saveSession: async () => 'saved',
            listSessions: async () => [], loadSession: async () => session, deleteSession: async () => {},
        },
        './library.js': { syncLibrary: async () => ({}), libraryImages: async () => [],
            libraryStatus: async () => ({ exists: false }), hostnameFor: async () => 'h' },
        './shared-creds.js': { getCred: async () => '' },
    };
    const context = vm.createContext({ document, console, URL, Set, Map, setInterval() {},
        setTimeout: fn => { setImmediate(fn); }, confirm: text => { questions.push(text); return true; } });
    const entry = new vm.SourceTextModule(fs.readFileSync(file, 'utf8'), { context });
    await entry.link(name => new vm.SyntheticModule(Object.keys(modules[name]), function () {
        for (const [k, v] of Object.entries(modules[name])) this.setExport(k, v);
    }, { context }));
    await entry.evaluate();
    for (const fn of started) await fn();
    const fire = (id, type = 'click', event = {}) => Promise.all((element(id).listeners[type] || []).map(fn => fn(event)));
    const card = (cls, p) => ({ target: { closest: q => q === cls ? { dataset: { path: p } } : null } });
    return { sent, questions, element, fire, profiles, session,
             choose: url => fire('profile-list', 'click', card('.profile-card', url)),
             resume: () => fire('session-list', 'click', card('.session-resume', 's')) };
}

(async () => {
    let p = await page();
    await p.choose(B);
    await p.resume();
    await p.fire('btn-push');
    assert.match(p.questions.at(-1), /Alice/);
    assert.deepEqual(p.sent, [['push', A, 7]], 'resumed changes go to the site the question names');
    console.log('PASS  a resumed session is pushed to its own site');

    p = await page();
    await p.resume();
    await p.choose(B);
    await p.fire('btn-push');
    assert.deepEqual(p.sent, [['push', A, 7]]);
    console.log('PASS  choosing another site afterwards does not redirect the push');

    p = await page();
    p.profiles.shift();
    await p.choose(B);
    await p.resume();
    await p.fire('btn-push');
    assert.deepEqual(p.sent, []);
    assert.ok(p.session.photos[0].dirty, 'the changes are kept');
    console.log('PASS  with no saved connection nothing is sent and the changes stay');

    p = await page();
    await p.choose(A);
    await p.fire('btn-enrich-scan');
    await p.choose(B);
    await p.fire('btn-enrich-run');
    await settle();
    assert.deepEqual(p.sent, [], "the earlier site's repair list is gone");
    console.log('PASS  a repair list is not run on another site');

    let open;
    const gate = { [A]: new Promise(r => { open = r; }) };
    p = await page({ pingGate: gate });
    const slow = p.choose(A);
    await settle();
    await p.choose(B);
    open();
    await slow;
    assert.match(p.element('connect-status').textContent, /\/alice /);
    console.log('PASS  a slow earlier answer does not replace the later site');

    p = await page();
    for (let i = 0; i < 3; i++) await p.resume();
    assert.equal(p.element('sort-grid').listeners.drop.length, 1);
    console.log('PASS  one drop moves the photos once, however often the list redraws');
})().catch(error => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
