// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JS SNAPSMACK EOF marker.
//
// snapsmack.ca on Cloudflare Pages: the router for the addresses that must
// stay on Sean's server (PM rooms 23414, 23420, 23425).
//
// Pages serves the unchanging pages as plain files. Every installed SNAPSMACK
// site, though, calls snapsmack.ca/releases/... by exact address for its
// update checks, skin registry, signed packages, key rotation and pings, and
// SMACK CENTRAL, the forum API and three server pages live on the same
// domain. _routes.json sends ONLY those addresses here; this passes each
// request to the origin unchanged -- method, query, body and headers -- and
// hands the origin's answer back unchanged, status and redirects included.
//
// ORIGIN_BASE (a Pages environment variable Sean sets) is the origin's own
// address on the existing tunnel, e.g. https://origin.snapsmack.ca. With it
// unset the router refuses with 502 rather than guessing.
//
// Nothing is cached, rewritten or stored here.

const HOP_BY_HOP = ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade', 'te', 'trailer', 'host'];

export default {
  async fetch(request, env) {
    const base = (env.ORIGIN_BASE || '').replace(/\/+$/, '');
    if (!/^https?:\/\/[^/]+$/.test(base)) {
      return new Response('snapsmack.ca router: ORIGIN_BASE is not set', { status: 502 });
    }
    const url = new URL(request.url);
    const target = base + url.pathname + url.search;

    const headers = new Headers(request.headers);
    for (const h of HOP_BY_HOP) headers.delete(h);
    // The origin keeps seeing the visitor's address, not the router's.
    const ip = request.headers.get('cf-connecting-ip');
    if (ip) headers.set('x-forwarded-for', ip);
    headers.set('x-forwarded-host', url.host);
    headers.set('x-forwarded-proto', url.protocol.replace(':', ''));

    const init = { method: request.method, headers, redirect: 'manual' };
    if (request.method !== 'GET' && request.method !== 'HEAD') init.body = request.body;

    let answer;
    try {
      answer = await fetch(target, init);
    } catch (e) {
      return new Response('snapsmack.ca router: the origin did not answer', { status: 502 });
    }
    // Same status, same headers, same bytes. A redirect from the origin is
    // passed through as a redirect, never followed here; one that names the
    // origin's own hostname is pointed back at the address the visitor used.
    const out = new Headers(answer.headers);
    // Always hand back plain bytes. The runtime asks the origin for br or gzip
    // and, with the label kept, passes the compressed body on; and it rewrites
    // the visitor's Accept-Encoding to "br, gzip" before this code sees it, so
    // the router cannot tell who asked for what. Measured on the local
    // emulator, 31 Dec: PHP curl with no encoding set -- how the CMS updater
    // fetches latest.json -- got br it could not parse. Without the label the
    // runtime sends the decoded body; Cloudflare may still compress it for
    // visitors that ask.
    // The validators described the compressed bytes, not the ones sent now.
    if (out.has('content-encoding')) out.delete('etag');
    out.delete('content-encoding');
    out.delete('content-length');
    const loc = out.get('location');
    if (loc) {
      try {
        const l = new URL(loc, base + '/');
        if (l.origin === base) out.set('location', url.origin + l.pathname + l.search + l.hash);
      } catch (e) { /* a Location that is not a URL is passed on as is */ }
    }
    return new Response(answer.body, { status: answer.status, statusText: answer.statusText, headers: out });
  },
};

// ===== SNAPSMACK EOF =====
