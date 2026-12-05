// SNAPSMACK_EOF_HEADER
// SS-1729 (Codex 13133): Troll Control's first ban/fingerprint requests got
// "CSRF token mismatch" 403 because the CSRF hook (ss-engine-admin-csrf.js)
// was loaded only from admin-footer.php, AFTER the page's inline script had
// already sent them. Runs the real engine in Chromium in both orders against a
// routed admin page whose inline script POSTs while the page loads (fetch and
// XHR), and checks the header the server receives.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const engine = fs.readFileSync('assets/js/ss-engine-admin-csrf.js', 'utf8');
const header = fs.readFileSync('core/admin-header.php', 'utf8');
const footer = fs.readFileSync('core/admin-footer.php', 'utf8');

function page(order) {
  const hook = '<script src="/engine.js"></script>';
  const load = `<script>
    fetch('/api/bans', {method: 'POST', body: 'a=1'});
    var x = new XMLHttpRequest(); x.open('POST', '/api/fingerprints'); x.send('b=2');
  </script>`;
  // footer: the old order. head: the new order. both: head AND footer, which
  // is what admin-header.php + admin-footer.php now print.
  const inHead = order === 'head' || order === 'both';
  const inFooter = order === 'footer' || order === 'both';
  return `<!doctype html><html><head><meta name="csrf-token" content="tok-123">${inHead ? hook : ''}</head>`
    + `<body><main>Troll Control</main>${load}${inFooter ? hook : ''}</body></html>`;
}

async function run(browser, order) {
  const p = await browser.newPage();
  const seen = {};
  await p.route('https://admin.test/**', async route => {
    const url = new URL(route.request().url());
    if (url.pathname === '/engine.js') return route.fulfill({ contentType: 'application/javascript', body: engine });
    if (url.pathname.startsWith('/api/')) {
      seen[url.pathname] = route.request().headers()['x-csrf-token'] ?? null;
      return route.fulfill({ contentType: 'application/json', body: '{"ok":true}' });
    }
    return route.fulfill({ contentType: 'text/html', body: page(order) });
  });
  await p.goto('https://admin.test/smack-fingerprints.php');
  await p.waitForFunction(() => true);
  for (let i = 0; i < 40 && Object.keys(seen).length < 2; i++) await p.waitForTimeout(25);
  await p.close();
  return seen;
}

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const footerOnly = await run(browser, 'footer');
    assert.equal(footerOnly['/api/bans'], null, 'THE FAULT: loaded after the page script, the first fetch goes without the token');
    assert.equal(footerOnly['/api/fingerprints'], null, 'and so does the first XHR');
    console.log('PASS footer-only order reproduces the 403 cause: no X-CSRF-Token on load-time requests');

    const head = await run(browser, 'head');
    assert.equal(head['/api/bans'], 'tok-123', 'loaded in the head, the load-time fetch carries the token');
    assert.equal(head['/api/fingerprints'], 'tok-123', 'and the load-time XHR carries it too');
    console.log('PASS head order: load-time fetch and XHR both carry the token');

    // admin-header.php now loads it in the head and admin-footer.php still does:
    // the second load must not stack a second hook.
    const both = await run(browser, 'both');
    assert.equal(both['/api/bans'], 'tok-123', 'loaded in head and footer, the header is sent once, not doubled');
    assert.equal(both['/api/fingerprints'], 'tok-123', 'same for XHR');
    console.log('PASS head + footer: one token value, no double hook');

    const tokenAt = header.indexOf('csrf_meta_tag()');
    const hookAt = header.indexOf('assets/js/ss-engine-admin-csrf.js');
    assert.ok(tokenAt > -1 && hookAt > tokenAt && hookAt < header.indexOf('</head>'),
      'admin-header.php loads the hook in the head, after the token meta');
    assert.ok(!/<script[^>]*src="assets\/js\/ss-engine-admin-csrf\.js[^"]*"[^>]*\b(defer|async)\b/i.test(header),
      'and synchronously, so it runs before body scripts');
    assert.ok(footer.includes('assets/js/ss-engine-admin-csrf.js'), 'the footer copy remains for footer-only pages');
    console.log('PASS admin-header.php wiring');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
