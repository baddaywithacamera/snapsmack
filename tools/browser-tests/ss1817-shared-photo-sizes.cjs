// SNAPSMACK_EOF_HEADER: last non-empty line is the SNAPSMACK EOF comment.
'use strict';

const { chromium } = require('./runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const assert = require('node:assert/strict');

const root = path.resolve(__dirname, '../..');
const origin = 'http://ss1817.test';
const original = '/img_uploads/original.png';
const aspect = '/img_uploads/thumbs/a_original.png';
const media = fs.mkdtempSync(path.join(os.tmpdir(), 'ss1817-'));
const derivativeDir = path.join(media, 'img_uploads', 'thumbs');
fs.mkdirSync(derivativeDir, { recursive: true });
const derivativeFile = path.join(derivativeDir, 'a_original.png');
const skins = ['aurora', 'beatbox', 'heuristic', 'jive-turkey', 'parade',
  'sliders', 'sudden-impact', 'the-grid', 'telegram'];

const php = `<?php
$root = getenv('SS1817_ROOT');
define('SNAPSMACK_SKIN_RENDER', true);
define('BASE_URL', '/');
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/image-srcset.php';
$skin = getenv('SS1817_SKIN');
$item = ['id' => 1, 'img_slug' => 'photo', 'img_title' => 'Fixture photograph',
    'img_file' => '/img_uploads/original.png', 'img_thumb_aspect' => '/img_uploads/thumbs/a_original.png',
    'img_width' => 2400, 'img_height' => 1600];
$media = getenv('SS1817_MEDIA');
$variant = getenv('SS1817_VARIANT');
if ($variant === 'missing') $item['img_thumb_aspect'] = '/img_uploads/thumbs/a_missing.png';
if ($variant === 'mismatched') $item['img_height'] = 2400;
if ($variant === 'legacy') unset($item['img_width'], $item['img_height']);
require_once $root . '/core/skin-manifest.php';
$item['post_display'] = snap_grid_modal_display_sources($item, load_skin_manifest($skin), $media);
$response = ['status' => 200, 'kind' => 'photo', 'page_title' => 'Fixture',
    'item' => $item, 'items' => [], 'fragment' => getenv('SS1817_FRAGMENT') === '1',
    'autoopen' => true, 'navigation' => []];
if ($skin === 'telegram') {
    $response['kind'] = 'single';
    $coverSizes = load_skin_manifest($skin)['features']['post_cover_sizes'];
    $response['post'] = ['title' => 'Fixture', 'cover_url' => $item['img_file'],
        'cover_aspect' => '3/2', 'show_featured_image' => 1, 'cover_zoom' => 100,
        'cover_display' => snap_post_display_sources($item, $coverSizes, $media)];
}
$view = snapsmack_build_skin_view($response, [
    'site_name' => 'Fixture', 'language' => 'en', 'direction' => 'ltr',
    'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
    'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => $skin,
    'skin_canvas_width_option' => '', 'skin_presentation' => snapsmack_skin_presentation([], $skin),
    'footer' => ['site_name' => 'Fixture', 'site_url' => '/', 'slots' => []],
]);
snapsmack_render_strict_skin_template($root . '/skins/' . $skin, 'layout.php', $view);
`;

function render(skin, fragment, variant) {
  return execFileSync('php', [], {
    input: php,
    encoding: 'utf8',
    env: { ...process.env, SS1817_ROOT: root, SS1817_MEDIA: media, SS1817_SKIN: skin,
      SS1817_FRAGMENT: fragment ? '1' : '0', SS1817_VARIANT: variant },
  });
}

async function measure(browser, skin, markup, fragment, viewport, dpr, variant = '') {
  const context = await browser.newContext({ viewport, deviceScaleFactor: dpr });
  const page = await context.newPage();
  const requested = [];
  await context.route('**/*', route => {
    const url = new URL(route.request().url());
    if (url.origin !== origin) return route.abort();
    if (url.pathname === original || url.pathname === aspect) {
      requested.push(url.pathname);
      const [width, height] = url.pathname === original ? [2400, 1600] : [900, 600];
      return route.fulfill({ contentType: 'image/svg+xml', body: `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}"/>` });
    }
    if (url.pathname === '/photo') {
      return route.fulfill({ contentType: 'text/html', body: url.searchParams.has('modal') ? fragment : markup });
    }
    return route.abort();
  });
  try {
    await page.goto(origin + '/photo');
    const photo = page.locator(skin === 'telegram' ? '.featured-media img' : `[id$="-modal-frame"] img[src="${original}"]`).first();
    await photo.waitFor({ state: 'visible', timeout: 7000 });
    await photo.evaluate(img => img.decode());
    const info = await photo.evaluate(img => {
      const box = img.getBoundingClientRect();
      const style = getComputedStyle(img);
      const parent = img.parentElement.getBoundingClientRect();
      const ratio = img.naturalWidth / img.naturalHeight;
      const painted = style.objectFit === 'contain' ? Math.min(box.width, box.height * ratio)
        : style.objectFit === 'cover' ? Math.max(box.width, box.height * ratio) : box.width;
      return {
        box: +box.width.toFixed(1), parent: +parent.width.toFixed(1), painted: +painted.toFixed(1),
        src: new URL(img.currentSrc).pathname, sizes: img.getAttribute('sizes'), lightbox: img.dataset.lightboxSrc ?? null,
      };
    });
    const expected = !variant && info.painted * dpr <= 900 ? aspect : original;
    assert.equal(info.src, expected, JSON.stringify({ skin, viewport, dpr, variant, ...info }));
    assert.deepEqual(requested, [expected]);
    if (variant) assert.equal(info.sizes, null);
    if (skin !== 'telegram') {
      assert.equal(info.lightbox, original);
      if (expected === aspect) {
        await Promise.all([
          page.waitForRequest(r => new URL(r.url()).pathname === original, { timeout: 5000 }),
          photo.click(),
        ]);
      }
    }
    console.log(JSON.stringify({ skin, viewport, dpr, variant, requested, ...info }));
  } finally {
    await context.close();
  }
}

(async () => {
  const browser = await chromium.launch();
  try {
    const canvasPage = await browser.newPage();
    const png = await canvasPage.evaluate(() => {
      const canvas = document.createElement('canvas');
      canvas.width = 900;
      canvas.height = 600;
      return canvas.toDataURL().split(',')[1];
    });
    await canvasPage.close();
    fs.writeFileSync(derivativeFile, Buffer.from(png, 'base64'));
    for (const skin of process.argv[2] ? skins.filter(value => value === process.argv[2]) : skins) {
      const css = fs.readFileSync(path.join(root, 'skins', skin, 'style.css'), 'utf8');
      const engine = skin === 'telegram' ? '' : ['ss-engine-grid-modal.js', 'ss-engine-lightbox.js']
        .map(file => fs.readFileSync(path.join(root, 'assets/js', file), 'utf8')).join('\n');
      const pageFor = variant => render(skin, false, variant)
        .replace('</head>', `<style>${css}</style></head>`).replace('</body>', `<script>${engine}</script></body>`);
      const markup = pageFor('');
      const fragment = skin === 'telegram' ? '' : render(skin, true, '');
      const widths = skin === 'telegram' ? [[390, 844], [768, 900]]
        : skin === 'beatbox' ? [[1920, 1080], [1440, 900], [1024, 768], [390, 844]]
          : [[1920, 1080], [1440, 900], [1024, 768]];
      for (const [width, height] of widths) {
        for (const dpr of [1, 2]) await measure(browser, skin, markup, fragment, { width, height }, dpr);
      }
      const [width, height] = widths[0];
      for (const variant of ['missing', 'mismatched', 'legacy']) {
        await measure(browser, skin, pageFor(variant), skin === 'telegram' ? '' : render(skin, true, variant),
          { width, height }, 1, variant);
      }
    }
  } finally {
    await browser.close();
    if (fs.existsSync(derivativeFile)) fs.unlinkSync(derivativeFile);
    fs.rmdirSync(derivativeDir);
    fs.rmdirSync(path.dirname(derivativeDir));
    fs.rmdirSync(media);
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
// ===== SNAPSMACK EOF =====
