// SNAPSMACK_EOF_HEADER: preserve the final EOF marker.
const assert = require('node:assert/strict');
const net = require('node:net');
const path = require('node:path');
const { spawn } = require('node:child_process');
const { chromium } = require('./runtime.cjs');

const root = path.resolve(__dirname, '../..');
const router = path.join(root, 'tools/_build/skin-visual-fixture-router.php');

async function reservePort() {
  const server = net.createServer();
  await new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, '127.0.0.1', resolve);
  });
  const port = server.address().port;
  await new Promise(resolve => server.close(resolve));
  return port;
}

(async () => {
  const port = await reservePort();
  const server = spawn('php', ['-S', '127.0.0.1:' + port, '-t', root, router], {
    cwd: root,
    stdio: 'ignore',
    windowsHide: true,
  });
  const stopped = new Promise(resolve => server.once('close', resolve));
  const address = `http://127.0.0.1:${port}/?skin=alfred&kind=feed&landing_cols=`;
  let browser;
  try {
    let ready = false;
    for (let i = 0; i < 50 && !ready; i += 1) {
      ready = await fetch(address + '3').then(response => response.ok).catch(() => false);
      if (!ready) await new Promise(resolve => setTimeout(resolve, 100));
    }
    assert.ok(ready, 'Strict ALFRED fixture failed to start');

    browser = await chromium.launch({ headless: true });
    for (const width of [1920, 1440, 1024]) {
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      for (const columns of [3, 4, 5]) {
        const response = await page.goto(address + columns);
        assert.equal(response.status(), 200);
        const result = await page.locator('#browse-grid.ss-square-wall').evaluate(grid => ({
          columns: getComputedStyle(grid).gridTemplateColumns.split(' ').length,
          cards: [...grid.querySelectorAll('.ss-masonry-item')].map(card => {
            const box = card.getBoundingClientRect();
            return box.width > 0 && Math.abs(box.width - box.height) <= 1;
          }),
        }));
        assert.equal(result.columns, columns, `${width}px: expected ${columns} landing columns`);
        assert.ok(result.cards.length > 0 && result.cards.every(Boolean), `${width}px: landing cards lost their square crop`);
      }
      await page.close();
    }
    console.log('PASS ALFRED: the saved 3, 4 and 5 column layouts render square cards at all supported widths');
  } finally {
    if (browser) await browser.close();
    if (server.exitCode === null) server.kill();
    await stopped;
  }
})().catch(error => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
