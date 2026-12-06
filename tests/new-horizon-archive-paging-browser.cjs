// SNAPSMACK_EOF_HEADER
'use strict';

// SS-1836: NEW HORIZON mounts both archive panes. Each keeps its own
// continuation, including across in-place layout changes and filter navigation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const origin = 'http://new-horizon-paging.test';
const engines = [
    'ss-engine-rows.js',
    'ss-engine-columns.js',
    'ss-engine-tag-infinite.js',
    'ss-engine-archive-grid-switch.js',
    'ss-engine-archive-toggle.js',
];
const scripts = Object.fromEntries(engines.map(name => [
    '/' + name, fs.readFileSync(path.join(__dirname, '../assets/js', name), 'utf8'),
]));

function wallTiles(page) {
    return [1, 2].map(index =>
        '<div class="ss-masonry-item" data-tile="w' + page + index + '" data-aspect="1"></div>'
    ).join('');
}

function render(page, layout, wallClass) {
    const more = page < 3;
    const wallSentinel = more
        ? '<div class="scroll-wall-sentinel nh-wall-sentinel" data-next="' + (page + 1) + '" data-has-more="1"></div>' : '';
    const feedSentinel = more
        ? '<div id="nh-sentinel" class="ss-feed-sentinel" data-feed data-base="/archive" data-next="' + (page + 1)
          + '" data-next-url="/archive?f%5B%5D=cat%3A6&amp;q=house&amp;page=' + (page + 1) + '"></div>' : '';
    const thumbs = [1, 2].map(index => '<div class="nh-tile" data-tile="t' + page + index + '"></div>').join('');
    return `<!doctype html><html data-archive-layout="${layout}"><style>
      body{margin:0}[data-tile]{height:400px;width:200px}
      .scroll-wall-sentinel,.ss-feed-sentinel{height:2px}
      html[data-archive-layout="masonry"] #browse-grid,
      html[data-archive-layout="masonry"] #nh-sentinel,
      html[data-archive-layout="thumbs"] #justified-grid,
      html[data-archive-layout="thumbs"] .nh-wall-sentinel{display:none}
    </style><div class="archive-layout-toggle">
      <button data-layout="thumbs">Thumbs</button><button data-layout="masonry">Masonry</button>
    </div>
    <section id="browse-grid" class="nh-grid archive-grid">${thumbs}</section>
    <section id="justified-grid" class="${wallClass}">${wallTiles(page)}</section>
    ${wallSentinel}${feedSentinel}${engines.map(name => '<script src="/' + name + '"></script>').join('')}
    </html>`;
}

async function scrollToEnd(page, grid, sentinel) {
    for (let attempt = 0; attempt < 10; attempt++) {
        const items = await page.locator(grid + ' [data-tile]').count();
        if (items >= 6) return;
        await page.evaluate(selector => document.querySelector(selector)?.scrollIntoView(), sentinel);
        await page.waitForFunction(
            ({ grid, items }) => document.querySelectorAll(grid + ' [data-tile]').length > items,
            { grid, items }, { timeout: 3500 }
        );
    }
    throw new Error(grid + ' did not finish loading');
}

async function verify(browser, wallClass, initialLayout) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 500 } });
    const continuation = [];
    const partials = [];
    try {
        await page.route(origin + '/**', route => {
            const url = new URL(route.request().url());
            if (scripts[url.pathname]) return route.fulfill({ contentType: 'application/javascript', body: scripts[url.pathname] });
            const query = url.searchParams;
            if (query.has('_partial')) partials.push(url.search);
            const number = Number(query.get('page') || query.get('c') || 1);
            if (number > 1) continuation.push({ number, filter: query.get('f[]'), search: query.get('q') });
            if (query.get('format') === 'json') {
                return route.fulfill({ json: { html: wallTiles(number), next: number + 1, has_more: number < 3 } });
            }
            return route.fulfill({ contentType: 'text/html', body: render(number, query.get('layout') || initialLayout, wallClass) });
        });
        await page.goto(origin + '/archive?f%5B%5D=cat%3A6&q=house&layout=' + initialLayout);
        const thumbnails = ['#browse-grid', '#nh-sentinel', 't'];
        const masonry = ['#justified-grid', '.nh-wall-sentinel[data-has-more="1"]', 'w'];
        const [first, second] = initialLayout === 'thumbs' ? [thumbnails, masonry] : [masonry, thumbnails];

        const ids = grid => page.locator(grid + ' [data-tile]').evaluateAll(nodes => nodes.map(node => node.dataset.tile));
        const expectedIds = prefix => ['11', '12', '21', '22', '31', '32'].map(id => prefix + id);
        await scrollToEnd(page, ...first);
        assert.deepEqual(await ids(first[0]), expectedIds(first[2]));
        assert.equal((await ids(second[0])).length, 2, 'the hidden pane has only its first batch');

        await page.locator('[data-layout="' + (initialLayout === 'thumbs' ? 'masonry' : 'thumbs') + '"]').click();
        await scrollToEnd(page, ...second);
        assert.deepEqual(await ids(second[0]), expectedIds(second[2]));
        await page.locator('[data-layout="' + initialLayout + '"]').click();
        assert.deepEqual(await ids(first[0]), expectedIds(first[2]), 'switching back preserves its cursor and tiles');
        assert.deepEqual(await ids(second[0]), expectedIds(second[2]));
        assert.deepEqual(partials, []);
        assert.deepEqual(continuation, [2, 3, 2, 3].map(number => ({ number, filter: 'cat:6', search: 'house' })));
        assert.equal(new URL(page.url()).searchParams.get('q'), 'house');
        console.log('PASS NEW HORIZON ' + wallClass + ', starting on ' + initialLayout);
    } finally {
        await page.close();
    }
}

(async () => {
    const browser = await chromium.launch();
    try {
        for (const wallClass of ['ss-scroll-wall', 'ss-masonry', 'ss-square-wall']) {
            for (const layout of ['thumbs', 'masonry']) await verify(browser, wallClass, layout);
        }
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
