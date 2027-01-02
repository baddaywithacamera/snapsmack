// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JS SNAPSMACK EOF marker.
//
// snapsmack.ca on GitHub: the router in front (PM rooms 23978, 23985).
//
// GitHub Pages cannot run code, labels our .php pages as source, and has no
// redirects, so a Cloudflare Worker on snapsmack.ca stands in front of it:
//   - pages, pictures and the public update lists come from GitHub Pages;
//   - packages, and any file too big for Pages, are sent on to GitHub
//     Releases (302);
//   - the forum, SMACK CENTRAL, the pings and every write go to Sean's server.
// Every address stays what it is. Anything GitHub does not have, and any
// failure of it, goes to the server as it does today.
//
// PAGES_BASE   where the built site is, e.g. https://name.github.io/snapsmack
// ORIGIN_BASE  Sean's server, as in _worker.js, which does that half unchanged.
//
// SWITCHED OFF: nothing deploys this, and github-router.toml holds no route.

import server from './_worker.js';

const SERVER_ONLY = /^\/(smack-central|api)(\/|$)|^\/(releases|sc-assets)\/.*\.php(\/|$)|^\/(install-manifest|sc-network-api|sc-subscribe-redirect)\.php$/i;
// Written by tools/_build/join-github-site.php: "from to status", one a line.
const REDIRECTS = '/router-redirects.txt';
const PASSED_ON = ['content-type', 'content-length', 'content-range', 'accept-ranges', 'etag', 'last-modified', 'cache-control'];

// Ask GitHub for a public file. It is told nothing about the visitor.
function ask(base, path, request, fresh) {
  const headers = new Headers();
  for (const h of ['if-none-match', 'if-modified-since', 'range']) {
    if (request && request.headers.has(h)) headers.set(h, request.headers.get(h));
  }
  const init = { method: request ? request.method : 'GET', headers, redirect: 'manual' };
  if (fresh) init.cache = 'no-store';
  return fetch(base + path, init);
}

async function sentOn(base, path, url) {
  const list = await ask(base, REDIRECTS, null, true);
  if (list.status !== 200) return null;
  for (const line of (await list.text()).split('\n')) {
    const [from, to, status] = line.trim().split(' ');
    if (from === path && /^30[12]$/.test(status || '')) {
      return new Response(null, { status: Number(status), headers: { location: new URL(to, url.origin).href } });
    }
  }
  return null;
}

// GitHub's answer, or null when the server should answer instead.
async function fromGitHub(request, url, base) {
  const path = url.pathname;
  if (url.protocol === 'http:') return new Response(null, { status: 301, headers: { location: url.href.replace(/^http:/, 'https:') } });
  if (/^\/releases\/.*\.zip$|^\/faq-[a-z]+\.php$|^\/opaudits\/.*\.html$/.test(path)) {
    const moved = await sentOn(base, path, url);
    if (moved || !path.endsWith('.html')) return moved;
  }

  const list = /^\/releases\/.*\.(json|sig|sql)$/.test(path);
  const answer = await ask(base, path === '/' ? '/index.php' : path, request, list);
  // Not on Pages: any file too big for it is on the list instead. A redirect
  // here would show GitHub's own address, so that is not passed on either.
  if (![200, 206, 304].includes(answer.status)) return sentOn(base, path, url);

  const out = new Headers();
  for (const h of PASSED_ON) if (answer.headers.has(h)) out.set(h, answer.headers.get(h));
  // The runtime unpacks the body; these two described the packed one.
  if (answer.headers.has('content-encoding')) { out.delete('etag'); out.delete('content-length'); }
  if (path === '/' || path.endsWith('.php')) out.set('content-type', 'text/html; charset=UTF-8');
  if (list) out.set('cache-control', 'no-store, max-age=0');   // as the server sends them
  return new Response(answer.body, { status: answer.status, headers: out });
}

export default {
  async fetch(request, env) {
    const base = (env.PAGES_BASE || '').replace(/\/+$/, '');
    if (/^https?:\/\/[^/?#]+(\/[\w.-]+)*$/.test(base) && ['GET', 'HEAD'].includes(request.method)) {
      try {
        const url = new URL(request.url);
        const answer = SERVER_ONLY.test(decodeURIComponent(url.pathname)) ? null : await fromGitHub(request, url, base);
        if (answer) return answer;
      } catch (e) { /* the server answers instead */ }
    }
    return server.fetch(request, { ORIGIN_BASE: env.ORIGIN_BASE });
  },
};

// ===== SNAPSMACK EOF =====
