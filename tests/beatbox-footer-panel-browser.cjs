// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.24 footer (SS-2087): AURORA's footer. The 0.1.21 footer (held to the page
// text's width under a page or post, no rule there) is gone with the text-only panel: the
// footer is now the content column's width on every page, with AURORA's 1px rule above it,
// its text centred at 11px, and its links in the owner's Footer Link & Asterisk Colour (grey,
// #8b8b94, by default: owner order, not orange). The page still ends a player bar's height
// below it. The page is the real BEATBOX layout rendered through core under the real
// stylesheet.
const { chromium } = require('../tools/browser-tests/runtime.cjs');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(root, f), 'utf8');
const css = read('skins/beatbox/style.css');
const ORIGIN = 'http://bb-footer.test';

const PHP = `<?php
$root = getenv('BB_ROOT'); chdir($root);
require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/asset-registry.php';
require_once $root . '/core/skin-presentation.php';
if (!defined('SNAPSMACK_SKIN_RENDER')) define('SNAPSMACK_SKIN_RENDER', true);
if (!defined('BASE_URL')) define('BASE_URL', '/');
$o = json_decode(getenv('BB_OPTS'), true);
$presentation = snapsmack_skin_presentation($o['settings'], 'beatbox');
$presentation['music']['count'] = 1;            // an owner with songs: the player shows
$view = snapsmack_build_skin_view(['kind' => $o['kind'], 'status' => 200, 'page_title' => 'P', 'item' => ['title' => 'P', 'content' => snapsmack_trusted_html(str_repeat('<p>Words on the page.</p>', $o['kind'] === 'page' ? 4 : 30))], 'rendered_content' => snapsmack_trusted_html(str_repeat('<p>Words on the page.</p>', 4)), 'navigation' => [], 'items' => [], 'photographs' => $o['kind'] === 'post' ? [['id' => 1, 'img_file' => 'a.jpg', 'img_title' => 'A'], ['id' => 2, 'img_file' => 'b.jpg', 'img_title' => 'B']] : [], 'comments' => []], [
  'site_name' => 's', 'language' => 'en', 'direction' => 'ltr', 'skin_style_url' => '', 'base_style_url' => '', 'skin_variant_url' => '',
  'registered_assets' => [], 'owner_custom_code' => '', 'skin_slug' => 'beatbox', 'skin_canvas_width_option' => '',
  'search_dock' => ['enabled' => true],
  'crop_circles' => ['social' => [['url' => 'https://pixelfed.social/someone', 'label' => 'Pixelfed', 'icon' => 'pixelfed']],
    'icon_sprite_url' => '/assets/img/crop-circles.svg', 'icon_style' => 'outline', 'appearance' => []],
  'skin_presentation' => $presentation,
  'footer' => ['site_name' => 's', 'site_url' => '/', 'slots' => [['kind' => 'copyright', 'year' => '2026', 'site_name' => 's']]],
]);
ob_start(); @snapsmack_render_strict_skin_template($root . '/skins/beatbox', 'layout.php', $view); echo (string)ob_get_clean();
`;
const render = (settings, kind = 'page') => execFileSync('php', [], { input: PHP, encoding: 'utf8',
  env: { ...process.env, BB_ROOT: root, BB_OPTS: JSON.stringify({ settings, kind }) } });

(async () => {
  const failures = [];
  const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : ' ' + JSON.stringify(got)}`); if (!ok) failures.push(name); };
  const browser = await chromium.launch({ headless: true });
  let html = '';
  const measure = (p) => p.evaluate(() => {
    const f = document.querySelector('#system-footer'), b = f.getBoundingClientRect();
    const wrap = document.querySelector('.bb-content-wrap').getBoundingClientRect();
    const bar = f.querySelector('.footer-metadata-bar'), para = bar && bar.querySelector('p');
    const link = document.createElement('a'); link.className = 'footer-link'; link.href = '/x'; link.textContent = 'x'; para.appendChild(link);
    return { fL: b.left, fW: b.width, wL: wrap.left, wW: wrap.width, rule: getComputedStyle(f).borderTopWidth,
      align: getComputedStyle(bar).textAlign, size: getComputedStyle(para).fontSize, link: getComputedStyle(link).color,
      scrollX: document.documentElement.scrollWidth - innerWidth, below: document.documentElement.scrollHeight - (b.bottom + scrollY) };
  });
  const near = (x, y) => Math.abs(x - y) <= 1;
  for (const [w, h] of [[1920, 1080], [1440, 900], [1024, 768]]) {
    const context = await browser.newContext({ viewport: { width: w, height: h } });
    await context.route(ORIGIN + '/**', (route) => route.fulfill({ contentType: 'text/html', body: html }));
    const p = await context.newPage();
    for (const kind of ['page', 'landing', 'post']) {
      for (const extend of ['0', '60']) {
        html = render({ bb_panel_extend: extend }, kind).replace('</head>', `<style>${css}</style></head>`);
        await p.goto(ORIGIN + '/');
        const g = await measure(p);
        check(`${w} ${kind} extend ${extend}: the footer is the content column's width and left edge`, near(g.fL, g.wL) && near(g.fW, g.wW) && g.scrollX === 0, g);
        check(`${w} ${kind} extend ${extend}: AURORA's 1px rule above it`, g.rule === '1px', g);
        check(`${w} ${kind} extend ${extend}: its text is centred at 11px`, g.align === 'center' && g.size === '11px', g);
        check(`${w} ${kind} extend ${extend}: its links are grey #8b8b94, not orange`, g.link === 'rgb(139, 139, 148)', g);
        check(`${w} ${kind} extend ${extend}: the page still ends at least a player bar's height below the footer`, g.below >= 60, g);
        if (kind === 'post') {
          // SS-2087 (found on a local install): AURORA's post view sized the square photograph
          // from the window height, so the info panel was pushed out of the 935px column and
          // clipped to ~135px. The photograph and the 335px panel must share the column.
          const post = await p.evaluate(() => {
            const r = (s) => document.querySelector(s).getBoundingClientRect();
            const img = r('.bb-post-ig-image'), info = r('.bb-post-ig-info'), col = r('.bb-content-wrap');
            const body = document.querySelector('.bb-post-ig-body');
            return { img: [img.width, img.height], info: [info.left, info.width, info.height], colRight: col.right,
              scrolls: getComputedStyle(body).overflowY };
          });
          check(`${w} post extend ${extend}: the info panel is at least 300px wide and inside the column`,
            post.info[1] >= 300 && post.info[0] + post.info[1] <= post.colRight + 1, post);
          check(`${w} post extend ${extend}: the photograph is square and the panel is as tall as it, scrolling inside`,
            Math.abs(post.img[0] - post.img[1]) <= 1 && Math.abs(post.info[2] - post.img[1]) <= 1 && post.scrolls === 'auto', post);
        }
      }
    }
    html = render({ bb_link_color: '#ff0000' }, 'page').replace('</head>', `<style>${css}</style></head>`);
    await p.goto(ORIGIN + '/');
    const red = await measure(p);
    check(`${w}: the owner's Footer Link & Asterisk Colour reaches the footer links`, red.link === 'rgb(255, 0, 0)', red);
    await context.close();
  }
  await browser.close();
  if (failures.length) { console.error(`\n${failures.length} FAILED`); process.exit(1); }
  console.log('\nbeatbox-footer-panel-browser: all passed');
})().catch((e) => { console.error(e); process.exit(1); });
// ===== SNAPSMACK EOF =====
