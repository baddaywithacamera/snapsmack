// SNAPSMACK_EOF_HEADER: preserve the canonical EOF marker below.
// Usage: node check-public-copy.cjs <candidate-site-url> [site-source-directory]
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const nonPageEndpoints = new Set([
  'install-manifest.php',
  'sc-config.php',
  'sc-network-api.php',
  'sc-subscribe-redirect.php',
]);
const markers = [
  /\bDRAFT\b/,
  /\bfor\s+Sean\b/i,
  /\bSean\s+to\s+(?:read|review)\b/i,
];
const historicalCopy = new Map([
  ['/ding-dong-bell.php', [
    "any further alignment waits for Sean's decision.",
  ]],
  ['/opaudits/2026-11-10-031-audit-register-failure.html', [
    'The MD is the accurate status; correction held for Sean.',
    '(MD authoritative, correction held for Sean), 063/064',
  ]],
]);

function publicPages(source) {
  const pages = fs.readdirSync(source, { withFileTypes: true })
    .filter(entry => entry.isFile() && /\.(?:php|html)$/i.test(entry.name)
      && !nonPageEndpoints.has(entry.name))
    .map(entry => entry.name === 'index.php' ? '/' : '/' + entry.name);

  for (const directory of ['opaudits', 'secaudits']) {
    const location = path.join(source, directory);
    if (!fs.existsSync(location)) continue;
    for (const entry of fs.readdirSync(location, { withFileTypes: true })) {
      if (entry.isFile() && /\.html$/i.test(entry.name)) {
        pages.push('/' + directory + '/' + entry.name);
      }
    }
  }
  if (!pages.includes('/')) throw new Error('No public home page found in ' + source);
  return pages.sort();
}

async function main() {
  const [address, source = path.join(__dirname, '../../projects/snapsmack-ca')] = process.argv.slice(2);
  if (!address) throw new Error('Supply the candidate site URL to check.');
  const base = new URL(address.endsWith('/') ? address : address + '/');
  if (!['http:', 'https:'].includes(base.protocol) || base.search || base.hash) {
    throw new Error('Use an HTTP or HTTPS site URL without a query or fragment.');
  }

  const pages = publicPages(source);
  const widths = [1920, 1440, 1024];
  const failures = new Map();
  const browser = await chromium.launch({ headless: true, channel: 'msedge' });

  try {
    for (const width of widths) {
      const context = await browser.newContext({ viewport: { width, height: 1000 } });
      try {
        for (const route of pages) {
          const url = new URL(route.slice(1), base);
          const issues = [];
          const page = await context.newPage();
          try {
            const response = await page.goto(url.href, { waitUntil: 'load', timeout: 15000 });
            if (!response?.ok() || !response.headers()['content-type']?.includes('text/html')) {
              throw new Error('Expected HTML, received HTTP ' + (response?.status() ?? 'no response'));
            }
            const faqSection = /^\/(faq-[\w-]+)\.php$/.exec(route);
            const expectedFaq = faqSection && new URL('brass-tacks.php#' + faqSection[1], base).href;
            if (page.url() !== url.href && page.url() !== expectedFaq) {
              throw new Error('Unexpected redirect to ' + page.url());
            }
            const visible = await page.locator('body').innerText({ timeout: 5000 });
            if (!visible.trim()) throw new Error('Page has no rendered text');

            let copy = visible;
            for (const exception of historicalCopy.get(route) ?? []) {
              copy = copy.replace(exception, '\n');
            }
            for (const marker of markers) {
              const match = marker.exec(copy);
              if (match) {
                const start = Math.max(0, match.index - 35);
                const end = match.index + match[0].length + 55;
                const excerpt = copy.slice(start, end).replace(/\s+/g, ' ').trim();
                issues.push(JSON.stringify(match[0]) + ' in ' + JSON.stringify(excerpt));
              }
            }
          } catch (error) {
            issues.push(error.message.split('\n')[0]);
          } finally {
            await page.close();
          }

          for (const issue of issues) {
            const key = route + ': ' + issue;
            const found = failures.get(key) ?? [];
            found.push(width);
            failures.set(key, found);
          }
        }
      } finally {
        await context.close();
      }
    }
  } finally {
    await browser.close();
  }

  for (const [issue, found] of failures) console.error(`FAIL [${found.join(', ')}px] ${issue}`);
  console.log(`${failures.size ? 'FAIL' : 'PASS'}: ${pages.length} public pages checked at ${widths.length} widths`);
  if (failures.size) process.exitCode = 1;
}

main().catch(error => {
  console.error(error.message);
  process.exitCode = 1;
});

// ===== SNAPSMACK EOF =====
