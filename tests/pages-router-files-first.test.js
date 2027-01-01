// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JS SNAPSMACK EOF marker.
//
// The snapsmack.ca router, run for real between a stand-in file host and a
// stand-in server: what the file host has is served from it, everything else
// still reaches the server, and a broken file host costs nothing.
const http = require('http'), path = require('path'), fs = require('fs'), os = require('os');
const { pathToFileURL } = require('url');
let failed = 0, count = 0;
const check = (name, ok, seen) => { count++; if (!ok) failed++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : ' -- ' + JSON.stringify(seen)}`); };
const serve = handler => new Promise(r => { const s = http.createServer(handler); s.listen(0, '127.0.0.1', () => r([s, `http://127.0.0.1:${s.address().port}`])); });

(async () => {
  // Node wants to be told a streamed body is one-way; Workers does not.
  const realFetch = globalThis.fetch;
  globalThis.fetch = (u, i) => realFetch(u, i && i.body ? { ...i, duplex: 'half' } : i);
  const tmp = path.join(os.tmpdir(), `router-${process.pid}.mjs`);
  fs.copyFileSync(path.join(__dirname, '..', 'tools', '_build', 'pages', '_worker.js'), tmp);
  const worker = (await import(pathToFileURL(tmp))).default; fs.unlinkSync(tmp);

  let fileHits = [], serverHits = [], broken = false;
  const held = { '/releases/latest.json': '{"from":"files"}', '/sc-assets/fonts/Old%20Type/old.ttf': 'font', '/releases/ping.php': 'SOURCE' };
  const [files, FILES_BASE] = await serve((q, a) => {
    fileHits.push({ url: q.url, headers: q.headers });
    if (broken) { a.writeHead(503); return a.end('busy'); }
    if (q.url === '/releases/skins/big.zip') { a.writeHead(302, { location: 'https://elsewhere.test/big.zip' }); return a.end(); }
    if (!(q.url in held)) { a.writeHead(404); return a.end('no'); }
    if (q.headers['if-none-match'] === '"v1"') { a.writeHead(304, { etag: '"v1"' }); return a.end(); }
    a.writeHead(200, { etag: '"v1"' }); a.end(q.method === 'HEAD' ? '' : held[q.url]);
  });
  const [server, ORIGIN_BASE] = await serve((q, a) => { let b = ''; q.on('data', d => b += d).on('end', () => { serverHits.push({ url: q.url, method: q.method, body: b, headers: q.headers }); a.end('server'); }); });
  const ask = async (p, init = {}, env = { FILES_BASE, ORIGIN_BASE }) => {
    fileHits = []; serverHits = [];
    const r = await worker.fetch(new Request('https://snapsmack.ca' + p, init), env);
    return { status: r.status, body: await r.text(), location: r.headers.get('location'), files: fileHits, server: serverHits };
  };
  let r;
  r = await ask('/releases/latest.json', { headers: { cookie: 'sc=secret', authorization: 'Bearer x', 'cf-connecting-ip': '203.0.113.9' } });
  check('a published list comes from the file host', r.body === '{"from":"files"}' && !r.server.length, r);
  check('and the file host is told nothing about the visitor', !/secret|Bearer|203\.0\.113/.test(JSON.stringify(r.files)), r.files);
  r = await ask('/sc-assets/fonts/Old%20Type/old.ttf'); check('a font with a space in its address', r.body === 'font' && !r.server.length, r);
  r = await ask('/releases/latest.json', { method: 'HEAD' }); check('a headers-only request', r.status === 200 && !r.server.length, r);
  r = await ask('/releases/latest.json', { headers: { 'if-none-match': '"v1"' } }); check('"not changed" is passed on', r.status === 304 && !r.server.length, r);
  r = await ask('/releases/skins/big.zip'); check('a package too big for the host is sent on', r.status === 302 && r.location === 'https://elsewhere.test/big.zip' && !r.server.length, r);
  r = await ask('/releases/snapsmack-0.7.1.zip?x=1'); check('an old package only the server has still works', r.body === 'server' && r.server[0].url === '/releases/snapsmack-0.7.1.zip?x=1', r);
  for (const p of ['/releases/ping.php', '/releases/ping%2Ephp', '/releases/thomas-ping.php?v=1', '/smack-central/sc-login.php', '/api/forum/x']) {
    r = await ask(p); check(`${p} goes only to the server`, r.body === 'server' && !r.files.length && r.server.length === 1, r);
  }
  r = await ask('/releases/latest.json', { method: 'POST', body: 'a=1' });
  check('a write goes only to the server, body and all', !r.files.length && r.server[0].method === 'POST' && r.server[0].body === 'a=1', r);
  broken = true; r = await ask('/releases/latest.json'); check('a failing file host: the server answers', r.status === 200 && r.body === 'server', r); broken = false;
  r = await ask('/releases/latest.json', {}, { FILES_BASE: 'http://127.0.0.1:1', ORIGIN_BASE }); check('a file host that is not there: the server answers', r.body === 'server', r);
  r = await ask('/releases/latest.json', {}, { ORIGIN_BASE }); check('with no file host set, nothing changes', r.body === 'server' && !r.files.length, r);
  r = await ask('/releases/latest.json', {}, { FILES_BASE, ORIGIN_BASE: 'http://127.0.0.1:1' }); check('the server off: published files still work', r.body === '{"from":"files"}', r);
  r = await ask('/releases/ping.php', {}, { FILES_BASE, ORIGIN_BASE: 'http://127.0.0.1:1' }); check('the server off: a ping says so, and never shows source', r.status === 502 && !r.body.includes('SOURCE'), r);
  files.close(); server.close();
  console.log(`\n${failed ? 'FAIL' : 'PASS'}: router, files first (${count} checks, ${failed} failed)`);
  process.exitCode = failed ? 1 : 0;
})().catch(e => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
