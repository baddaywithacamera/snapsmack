// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JS SNAPSMACK EOF marker.
//
// The snapsmack.ca router for GitHub, run for real between a stand-in GitHub
// Pages (labels .php as source, has no redirects) and a stand-in server.
const http = require('http'), path = require('path'), fs = require('fs'), os = require('os');
const { pathToFileURL } = require('url');
const PAGES = path.join(__dirname, '..', 'tools', '_build', 'pages');
let failed = 0, count = 0;
const check = (name, ok, seen) => { count++; if (!ok) failed++; console.log(`  ${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : ' -- ' + JSON.stringify(seen)}`); };
const serve = handler => new Promise(r => { const s = http.createServer(handler); s.listen(0, '127.0.0.1', () => r([s, `http://127.0.0.1:${s.address().port}`])); });

(async () => {
  const realFetch = globalThis.fetch;   // Node wants to be told a streamed body is one-way; Workers does not.
  globalThis.fetch = (u, i) => realFetch(u, i && i.body ? { ...i, duplex: 'half' } : i);
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'github-router-'));
  fs.writeFileSync(path.join(tmp, 'package.json'), '{"type":"module"}');
  for (const f of ['github-router.js', '_worker.js']) fs.copyFileSync(path.join(PAGES, f), path.join(tmp, f));
  const router = (await import(pathToFileURL(path.join(tmp, 'github-router.js')))).default;
  fs.rmSync(tmp, { recursive: true });

  const ZIP = 'https://github.com/o/r/releases/download/release-files/abc.zip';
  const FONT = ZIP.replace('abc.zip', 'def.ttf');
  const held = {
    '/index.php': '<html>home</html>', '/tools.php': '<html>tools</html>', '/img/a%20b.png': 'png',
    '/releases/latest.json': '{"from":"github"}', '/releases/ping.php': 'SOURCE', '/install-manifest.php': 'SOURCE',
    '/opaudits/new.html': 'audit', '/opaudits/old.html': 'old copy',
    '/router-redirects.txt': `/opaudits/old.html /opaudits/old.pdf 301\n/faq-why.php /brass-tacks.php#faq-why 301\n/releases/skins/x%20y.zip ${ZIP} 302\n/releases/fonts/Big%20One.ttf ${FONT} 302\n/releases/ping.php ${ZIP} 302\n`,
  };
  let hub = [], server = [], broken = false;
  const [s1, root] = await serve((q, a) => {
    hub.push({ url: q.url, headers: q.headers });
    const p = q.url.replace(/^\/snapsmack/, '');
    if (broken) { a.writeHead(503); return a.end(); }
    if (p === '/img') { a.writeHead(301, { location: root + '/snapsmack/img/' }); return a.end(); }
    if (!(p in held)) { a.writeHead(404); return a.end('github 404'); }
    const head = { etag: '"v1"', 'cache-control': 'max-age=600', 'x-github-request-id': '1', 'content-type': p.endsWith('.php') ? 'application/x-httpd-php' : 'application/octet-stream' };
    if (q.headers['if-none-match'] === '"v1"') { a.writeHead(304, head); return a.end(); }
    a.writeHead(200, head); a.end(q.method === 'HEAD' ? '' : held[p]);
  });
  const [s2, ORIGIN_BASE] = await serve((q, a) => { let b = ''; q.on('data', d => b += d).on('end', () => { server.push({ url: q.url, method: q.method, body: b, headers: q.headers }); a.end('server'); }); });
  const ENV = { PAGES_BASE: root + '/snapsmack', ORIGIN_BASE }, OFF = { ...ENV, ORIGIN_BASE: 'http://127.0.0.1:1' };
  const ask = async (p, init = {}, env = ENV) => {
    hub = []; server = [];
    const r = await router.fetch(new Request('https://snapsmack.ca' + p, init), env);
    return { status: r.status, body: await r.text(), type: r.headers.get('content-type'), cache: r.headers.get('cache-control'),
      location: r.headers.get('location'), names: [...r.headers.keys()], hub, server };
  };
  let r;
  r = await ask('/tools.php', { headers: { cookie: 'sc=secret', authorization: 'Bearer x', 'cf-connecting-ip': '203.0.113.9' } });
  check('a page comes from GitHub as a web page, not a download', r.body.includes('tools') && r.type === 'text/html; charset=UTF-8' && !r.server.length, r);
  check('GitHub is told nothing about the visitor', !/secret|Bearer|203\.0\.113/.test(JSON.stringify(r.hub)), r.hub);
  check('and its own headers are not passed on', !r.names.some(n => n.startsWith('x-github')), r.names);
  r = await ask('/?from=mail'); check('the front page', r.body.includes('home') && r.type.startsWith('text/html') && !r.server.length && !r.hub[0].url.includes('mail'), r);
  r = await ask('/tools.php', { method: 'HEAD' }); check('a headers-only request', r.status === 200 && r.type.startsWith('text/html') && !r.server.length, r);
  r = await ask('/img/a%20b.png'); check('a picture with a space in its name', r.body === 'png' && !r.server.length, r);
  r = await ask('/tools.php', { headers: { 'if-none-match': '"v1"' } }); check('"not changed" is passed on', r.status === 304 && !r.server.length, r);
  r = await ask('/releases/latest.json'); check('an update list comes from GitHub and is never kept', r.body === '{"from":"github"}' && r.cache === 'no-store, max-age=0' && !r.server.length, r);
  r = await ask('/releases/skins/x%20y.zip'); check('a package is sent on to GitHub Releases', r.status === 302 && r.location === ZIP && !r.server.length, r);
  r = await ask('/releases/fonts/Big%20One.ttf', {}, OFF); check('so is any other file too big for Pages, with the server off', r.status === 302 && r.location === FONT && !r.server.length, r);
  r = await ask('/releases/fonts/Big%20One.ttf', { method: 'POST', body: 'a=1' }); check('but a write to that address still goes to the server', r.body === 'server' && !r.hub.length, r);
  r = await ask('/faq-why.php'); check('an old FAQ address still moves', r.status === 301 && r.location === 'https://snapsmack.ca/brass-tacks.php#faq-why' && !r.server.length, r);
  r = await ask('/opaudits/old.html'); check('an audit page the live site sends to its PDF still goes there', r.status === 301 && r.location === 'https://snapsmack.ca/opaudits/old.pdf', r);
  r = await ask('/opaudits/new.html'); check('and the other audit pages are shown', r.body === 'audit' && !r.server.length, r);
  r = await router.fetch(new Request('http://snapsmack.ca/tools.php?a=1'), OFF);
  check('http is sent to https', r.status === 301 && r.headers.get('location') === 'https://snapsmack.ca/tools.php?a=1', r.status);
  r = await ask('/releases/snapsmack-0.7.1.zip?x=1'); check('an old package only the server has still works', r.body === 'server' && r.server[0].url === '/releases/snapsmack-0.7.1.zip?x=1', r);
  r = await ask('/not-built-yet.php'); check('a page GitHub does not have: the server answers', r.body === 'server', r);
  r = await ask('/img'); check('a GitHub redirect never shows its own address', r.body === 'server' && !r.location, r);
  for (const p of ['/releases/ping.php?v=1', '/releases/ping%2Ephp', '/releases/thomas-ping.php', '/smack-central/sc-login.php', '/api/forum/x', '/install-manifest.php', '/sc-network-api.php', '/sc-subscribe-redirect.php']) {
    r = await ask(p); check(`${p} goes only to the server`, r.body === 'server' && !r.hub.length && r.server[0].url === p, r);
  }
  r = await ask('/%E0%A4%A'); check('an address that cannot be read: the server decides', r.body === 'server', r);
  r = await ask('/tools.php', { method: 'POST', body: 'a=1' }); check('a write goes only to the server, body and all', !r.hub.length && r.server[0].body === 'a=1' && r.server[0].method === 'POST', r);
  broken = true;
  for (const p of ['/tools.php', '/releases/latest.json', '/releases/skins/x%20y.zip']) { r = await ask(p); check(`GitHub failing: the server answers ${p}`, r.body === 'server', r); }
  broken = false;
  r = await ask('/tools.php', {}, { ...ENV, PAGES_BASE: 'http://127.0.0.1:1' }); check('GitHub not there: the server answers', r.body === 'server', r);
  r = await ask('/tools.php', {}, { ORIGIN_BASE }); check('with no GitHub address set, everything goes to the server', r.body === 'server' && !r.hub.length, r);
  r = await ask('/tools.php', {}, OFF); check('the server off: pages still work', r.body.includes('tools'), r);
  r = await ask('/releases/skins/x%20y.zip', {}, OFF); check('the server off: packages still work', r.location === ZIP, r);
  r = await ask('/releases/ping.php', {}, OFF); check('the server off: a ping says so and never shows source', r.status === 502 && !r.body.includes('SOURCE'), r);

  // Nothing here may be live by accident.
  const read = f => fs.readFileSync(path.join(__dirname, '..', f), 'utf8');
  const job = read('.github/workflows/snapsmack-ca-github.yml');
  check('the GitHub job is switched off', /\n  publish:\n    if: false/.test(job) && (job.match(/\n  \w+:\n    (if|runs-on):/g) || []).length === 1, job.length);
  check('no route is set for the router', !/^\s*\[?\[?routes?\b/m.test(read('tools/_build/pages/github-router.toml')));
  s1.close(); s2.close();
  console.log(`\n${failed ? 'FAIL' : 'PASS'}: GitHub router (${count} checks, ${failed} failed)`);
  process.exitCode = failed ? 1 : 0;
})().catch(e => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
