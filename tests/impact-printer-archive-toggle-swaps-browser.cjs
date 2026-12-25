// SS-2153. On IMPACT PRINTER the archive T/M toggle moved the URL and the
// active button but never swapped the grid. ss-engine-archive-toggle.js
// fetches the other layout and replaces the live pane with the new page's
// '.archive-grid, .archive-masonry'. The strict component's masonry pane had
// neither class, so T->M found nothing to swap in and M->T found nothing to
// swap out. archive.php's pane carried archive-masonry through 0.7.772D; the
// component now carries it again.
//
// This renders the real IMPACT PRINTER layout and core component for both
// panes, loads the real engine with the assets the archive runtime adds, and
// clicks the toggle both ways at 1920, 1440 and 1024 in Chromium. It checks
// the visible pane changes, the page never reloads, and the swapped-in pane
// shows every photograph.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const root = path.resolve(__dirname, '..');
const render = layout => {
  const result = spawnSync('php', ['-r', String.raw`
require 'core/trusted-html.php'; require 'core/skin-render-helpers.php'; require 'core/skin-view-contract.php'; require 'core/asset-registry.php'; require 'core/public-runtime.php';
define('SNAPSMACK_SKIN_RENDER', true); define('BASE_URL', 'https://impact.test/');
$active=$argv[1];
$items=[]; foreach ([0,1,2,0,1,2,0,1] as $id=>$orientation) $items[]=['img_slug'=>'photo-'.$id,'img_title'=>'Photograph '.$id,'img_orientation'=>$orientation,'img_file'=>'/photo-'.$orientation.'.svg','img_thumb_aspect'=>'/photo-'.$orientation.'.svg','img_width'=>[1200,800,1000][$orientation],'img_height'=>[800,1200,1000][$orientation],'url'=>'https://impact.test/photo-'.$id];
$layouts=[]; foreach (['thumbs'=>'T','masonry'=>'M'] as $mode=>$label) $layouts[]=['mode'=>$mode,'label'=>$label,'title'=>$mode,'active'=>$mode===$active,'url'=>'https://impact.test/archive?layout='.$mode];
$manifest=json_decode(file_get_contents('skins/impact-printer/manifest.json'),true);
// The archive runtime adds these to every archive page (core/public-runtime.php).
$manifest['require_scripts']=array_merge($manifest['require_scripts'] ?? [], snapsmack_archive_runtime_scripts());
$view=snapsmack_build_skin_view(['kind'=>'archive','items'=>$items,'navigation'=>[],'archive_layouts'=>$layouts,'archive_layout_active'=>$active],[
 'site_name'=>'IMPACT PRINTER','language'=>'en','direction'=>'ltr','skin_style_url'=>'/skins/impact-printer/style.css','skin_variant_url'=>'/skins/impact-printer/variant-plain.css','base_style_url'=>'/assets/css/public-base.css',
 'archive_layout'=>$active,'archive_thumb_style'=>'cropped','archive_grid'=>['cols'=>4,'step'=>'m'],'skin_presentation'=>[],'footer'=>[],
 'registered_assets'=>snapsmack_skin_declared_assets($manifest),'crop_circles'=>['search'=>['action'=>'/','placeholder'=>'Search'],'filters'=>[]]]);
ob_start(); include 'skins/impact-printer/layout.php'; echo ob_get_clean();
`, layout], { cwd: root, encoding: 'utf8' });
  assert.equal(result.status, 0, result.stderr);
  return result.stdout;
};
const html = { thumbs: render('thumbs'), masonry: render('masonry') };
for (const [layout, page] of Object.entries(html)) {
  assert.ok(/ss-engine-archive-toggle\.js/.test(page), `the ${layout} page must load the toggle engine`);
  assert.ok(/data-layout="masonry"/.test(page) && /data-layout="thumbs"/.test(page), `the ${layout} page must offer T and M`);
}
const photo = ['<svg xmlns="http://www.w3.org/2000/svg" width="300" height="200"><rect width="300" height="200" fill="gray"/></svg>',
  '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="300"><rect width="200" height="300" fill="gray"/></svg>',
  '<svg xmlns="http://www.w3.org/2000/svg" width="250" height="250"><rect width="250" height="250" fill="gray"/></svg>'];
const shown = page => page.evaluate(() => {
  const vis = e => { if (!e) return false; const b = e.getBoundingClientRect(); const s = getComputedStyle(e); return b.width > 0 && b.height > 0 && s.display !== 'none' && s.visibility !== 'hidden'; };
  const t = document.getElementById('browse-grid'), m = document.getElementById('justified-grid');
  const pane = vis(m) && !vis(t) ? 'masonry' : vis(t) && !vis(m) ? 'thumbs' : 'unclear';
  const el = pane === 'masonry' ? m : pane === 'thumbs' ? t : null;
  return { pane, photos: el ? [...el.querySelectorAll('img')].filter(vis).length : 0, sameDocument: window.__ss2153 === 1,
    url: new URL(location.href).searchParams.get('layout') };
});
(async () => {
  const browser = await chromium.launch({ headless: true });
  let checks = 0;
  try {
    for (const width of [1920, 1440, 1024]) {
      for (const [start, other] of [['thumbs', 'masonry'], ['masonry', 'thumbs']]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        const errors = []; page.on('pageerror', e => errors.push(String(e)));
        await page.route('https://impact.test/**', async route => {
          const u = new URL(route.request().url());
          const shape = /^\/photo-([012])\.svg$/.exec(u.pathname);
          if (shape) return route.fulfill({ contentType: 'image/svg+xml', body: photo[Number(shape[1])] });
          const file = path.join(root, u.pathname);
          if (u.pathname !== '/' && fs.existsSync(file) && fs.statSync(file).isFile()) return route.fulfill({ path: file });
          if (u.pathname === '/archive') return route.fulfill({ contentType: 'text/html', body: html[u.searchParams.get('layout') === 'masonry' ? 'masonry' : 'thumbs'] });
          return route.fulfill({ status: 404, body: '' });
        });
        await page.goto(`https://impact.test/archive?layout=${start}`, { waitUntil: 'load' });
        await page.evaluate(() => { window.__ss2153 = 1; });
        const fresh = await shown(page);
        assert.equal(fresh.pane, start, `${width} fresh ${start} load must show the ${start} pane`);
        for (const want of [other, start]) {
          await page.locator(`.archive-layout-toggle [data-layout="${want}"]`).click();
          await page.waitForFunction(w => {
            const el = document.getElementById(w === 'masonry' ? 'justified-grid' : 'browse-grid');
            return !!el && el.getBoundingClientRect().height > 0;
          }, want, { timeout: 5000 }).catch(() => {});
          await page.waitForTimeout(300);
          const after = await shown(page);
          const label = `${width} ${start}: clicking ${want === 'masonry' ? 'M' : 'T'}`;
          assert.equal(after.url, want, `${label} must move the address`);
          assert.equal(after.pane, want, `${label} must swap the grid to ${want} in place (saw ${after.pane})`);
          assert.equal(after.photos, 8, `${label} must show all eight photographs in the ${want} pane (saw ${after.photos})`);
          assert.equal(after.sameDocument, true, `${label} must not reload the page`);
          checks++;
        }
        assert.deepEqual(errors, [], `${width} ${start}: no page errors`);
        await page.close();
        console.log(`PASS IMPACT PRINTER ${width}: ${start} -> ${other} -> ${start} swaps in place`);
      }
    }
    assert.equal(checks, 12);
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
// ===== SNAPSMACK EOF =====
