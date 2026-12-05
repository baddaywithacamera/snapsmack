// SNAPSMACK_EOF_HEADER
// SS-1635 (PM 13354/13355): PHOTOGRAM's comment and like carry the session
// token. Runs the REAL ss-config-bootstrap.js (data-csrf on its own tag, as
// core/public-config.php prints it) and the REAL ss-engine-photogram.js in
// Chromium, sends a comment and a like, and reads what was posted. Without a
// data-csrf (a page that opened no session) nothing is invented.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const bootstrap = fs.readFileSync('assets/js/ss-config-bootstrap.js', 'utf8');
const engine = fs.readFileSync('assets/js/ss-engine-photogram.js', 'utf8');

const page = (csrf) => `<!doctype html><html><head>
<script src="/ss-config-bootstrap.js" data-base-url="/" data-site-mode="carousel"${csrf ? ` data-csrf="${csrf}"` : ''}></script>
</head><body>
<button id="pg-like-btn" data-image-id="7" data-liked="0">like</button><span id="pg-like-count">0 likes</span>
<div id="pg-sheet-backdrop"></div><div id="pg-comments-sheet"><div id="pg-sheet-body"></div><textarea id="pg-sheet-input"></textarea><button id="pg-sheet-send">send</button></div>
<script src="/ss-engine-photogram.js"></script>
</body></html>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const run = async (csrf) => {
      const p = await browser.newPage();
      const posts = {};
      await p.route('https://pg.test/**', r => {
        const u = new URL(r.request().url());
        if (u.pathname === '/ss-config-bootstrap.js') return r.fulfill({ contentType: 'application/javascript', body: bootstrap });
        if (u.pathname === '/ss-engine-photogram.js') return r.fulfill({ contentType: 'application/javascript', body: engine });
        if (r.request().method() === 'POST') {
          posts[u.pathname] = new URLSearchParams(r.request().postData() || '');
          return r.fulfill({ contentType: 'application/json', body: '{"status":"ok"}' });
        }
        return r.fulfill({ contentType: 'text/html', body: page(csrf) });
      });
      await p.goto('https://pg.test/photo');
      await p.click('#pg-like-btn');
      await p.fill('#pg-sheet-input', 'Lovely light.');
      await p.click('#pg-sheet-send');
      for (let i = 0; i < 50 && Object.keys(posts).length < 2; i++) await p.waitForTimeout(100);
      const global = await p.evaluate(() => window.SNAP_CSRF);
      await p.close();
      return { posts, global };
    };

    let r = await run('tok-abc123');
    assert.equal(r.global, 'tok-abc123', 'the bootstrap exposes the token as window.SNAP_CSRF');
    assert.ok(r.posts['/process-comment.php'], 'a comment was posted');
    assert.equal(r.posts['/process-comment.php'].get('csrf_token'), 'tok-abc123', 'THE FIX: the comment carries the session token');
    assert.equal(r.posts['/process-comment.php'].get('comment_text'), 'Lovely light.', 'and its text, unchanged');
    assert.equal(r.posts['/process-comment.php'].get('img_id'), '7');
    assert.ok(r.posts['/process-like.php'], 'a like was posted');
    assert.equal(r.posts['/process-like.php'].get('csrf_token'), 'tok-abc123', 'the like carries it too (the signed-in visitor case)');
    console.log('PASS with a session token: comment and like both send it');

    r = await run('');
    assert.equal(r.global, undefined, 'no data-csrf: no SNAP_CSRF');
    assert.equal(r.posts['/process-comment.php'].get('csrf_token'), null, 'and no invented token on the comment');
    assert.equal(r.posts['/process-like.php'].get('csrf_token'), null, 'or the like');
    console.log('PASS without a session token: nothing is invented');

    // PM 13382 (Codex 13380/13381): the comment ICON opens the sheet, and a
    // comment takes its photo from the sheet itself, so it still works when
    // likes are off and the heart is absent.
    const p2 = await browser.newPage();
    const posts2 = {};
    await p2.route('https://pg.test/**', r => {
      const u = new URL(r.request().url());
      if (u.pathname === '/ss-config-bootstrap.js') return r.fulfill({ contentType: 'application/javascript', body: bootstrap });
      if (u.pathname === '/ss-engine-photogram.js') return r.fulfill({ contentType: 'application/javascript', body: engine });
      if (r.request().method() === 'POST') {
        posts2[u.pathname] = new URLSearchParams(r.request().postData() || '');
        return r.fulfill({ contentType: 'application/json', body: '{"status":"ok"}' });
      }
      return r.fulfill({ contentType: 'text/html', body: `<!doctype html><html><head>
<script src="/ss-config-bootstrap.js" data-base-url="/" data-site-mode="carousel" data-csrf="tok-xyz"></script>
</head><body>
<button id="pg-comment-btn">comment</button>
<div id="pg-sheet-backdrop"></div><div id="pg-comments-sheet" data-image-id="42"><div id="pg-sheet-body"></div><textarea id="pg-sheet-input"></textarea><button id="pg-sheet-send">send</button></div>
<script src="/ss-engine-photogram.js"></script></body></html>` });
    });
    await p2.goto('https://pg.test/photo2');
    await p2.click('#pg-comment-btn');
    const open = await p2.$eval('#pg-comments-sheet', el => el.classList.contains('open'));
    assert.equal(open, true, 'the comment ICON (#pg-comment-btn) opens the sheet');
    await p2.fill('#pg-sheet-input', 'No heart here.');
    await p2.click('#pg-sheet-send');
    for (let i = 0; i < 50 && !posts2['/process-comment.php']; i++) await p2.waitForTimeout(100);
    assert.ok(posts2['/process-comment.php'], 'with likes off (no heart) a comment is still posted');
    assert.equal(posts2['/process-comment.php'].get('img_id'), '42', 'its photo comes from the sheet (data-image-id)');
    assert.equal(posts2['/process-comment.php'].get('csrf_token'), 'tok-xyz', 'and it carries the token');
    await p2.close();
    console.log('PASS comment icon opens the sheet; a comment without a heart takes its photo from the sheet');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
