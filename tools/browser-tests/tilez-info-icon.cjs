// SNAPSMACK_EOF_HEADER
// Last non-empty line must be the JavaScript SNAPSMACK EOF marker.
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('./runtime.cjs');

const root = path.resolve(__dirname, '../..');
const php = String.raw`<?php
declare(strict_types=1);
require_once 'core/skin-view-model.php';
require_once 'core/skin-view-contract.php';
require_once 'core/skin-presentation.php';
require_once 'core/skin-settings.php';

final class TilezInfoFixturePDO extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace(
            'ON DUPLICATE KEY UPDATE setting_val = ?',
            'ON CONFLICT(setting_key) DO UPDATE SET setting_val = ?',
            $query
        ), $options);
    }
}

$pdo = new TilezInfoFixturePDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE snap_settings(setting_key TEXT PRIMARY KEY, setting_val TEXT)');
$pdo->exec('CREATE TABLE snap_pages(id INTEGER PRIMARY KEY, slug TEXT, title TEXT, content TEXT,
    image_asset TEXT, image_size TEXT, image_align TEXT, image_shadow INTEGER, menu_order INTEGER,
    created_at TEXT, is_active INTEGER, show_in_nav INTEGER)');
$pdo->exec("INSERT INTO snap_pages(slug,is_active,show_in_nav) VALUES
    ('about',1,1),('the-artist',1,0),('hidden-page',0,1)");

$source = file_get_contents('smack-skin.php');
$start = strpos($source, '    // 4a. Persistence:');
$end = strpos($source, '    // MOBILE SKIN:', $start);
if ($start === false || $end === false || $end <= $start) {
    throw new RuntimeException('Cannot locate the Skin Admin persistence block.');
}
$handler = substr($source, $start, $end - $start);

function saveTilezInfo(PDO $pdo, string $handler, array $values): void {
    $_requested_skin = 'tilez';
    $_POST = ['skin_opt' => $values];
    eval($handler);
}

$cases = [
    'default' => [],
    'active-off-menu' => ['tilez_info_page_slug' => 'the-artist'],
    'hide' => ['tilez_show_info_icon' => '0', 'tilez_info_page_slug' => 'the-artist'],
    'show-again' => ['tilez_show_info_icon' => '1', 'tilez_info_page_slug' => 'the-artist'],
    'unknown' => ['tilez_info_page_slug' => 'does-not-exist'],
    'inactive' => ['tilez_info_page_slug' => 'hidden-page'],
];
$output = [];
foreach ($cases as $name => $values) {
    if ($values !== []) saveTilezInfo($pdo, $handler, $values);
    $settings = $pdo->query('SELECT setting_key, setting_val FROM snap_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($values as $key => $value) {
        if (($settings['tilez__' . $key] ?? null) !== $value) {
            throw new RuntimeException("Skin Admin did not persist {$key} for {$name}.");
        }
    }
    snapsmack_apply_skin_settings($settings, 'tilez');
    $view = snapsmack_build_skin_view(['status' => 200, 'kind' => 'feed', 'posts' => []], [
        'site_name' => 'TILEZ fixture',
        'language' => 'en',
        'direction' => 'ltr',
        'skin_style_url' => '',
        'skin_slug' => 'tilez',
        'skin_presentation' => snapsmack_skin_presentation($settings, 'tilez'),
        'info_page_url' => snapsmack_prepare_info_page_url($pdo, $settings, 'tilez'),
        'footer' => ['site_name' => 'TILEZ fixture', 'site_url' => '/', 'slots' => []],
    ]);
    ob_start();
    snapsmack_render_strict_skin_template('skins/tilez', 'layout.php', $view);
    $output[$name] = ob_get_clean();
}
echo json_encode($output, JSON_THROW_ON_ERROR);
`;

(async () => {
  const fixtures = JSON.parse(execFileSync('php', [], { cwd: root, input: php, encoding: 'utf8' }));
  const css = fs.readFileSync(path.join(root, 'skins/tilez/style.css'), 'utf8');
  const cases = {
    default: '/about',
    'active-off-menu': '/the-artist',
    hide: null,
    'show-again': '/the-artist',
    unknown: null,
    inactive: null,
  };
  const browser = await chromium.launch();
  try {
    for (const width of [1920, 1440, 1024]) {
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      try {
        for (const [name, destination] of Object.entries(cases)) {
          await page.setContent(fixtures[name].replace('</head>', `<style>${css}</style></head>`));
          const nav = page.locator('.tilez-icon-nav');
          const info = nav.getByRole('link', { name: 'About' });
          assert.equal(await info.count(), destination === null ? 0 : 1, `${width} ${name}: About icon count`);
          assert.equal(await nav.getByRole('link', { name: 'Home' }).count(), 1, `${width} ${name}: Home`);
          assert.equal(await nav.getByRole('link', { name: 'Blogroll' }).count(), 1, `${width} ${name}: Blogroll`);
          if (destination !== null) {
            assert.equal(await info.isVisible(), true, `${width} ${name}: About icon visibility`);
            assert.equal(new URL(await info.getAttribute('href'), 'https://fixture.test').pathname, destination);
          }
        }
      } finally {
        await page.close();
      }
    }
  } finally {
    await browser.close();
  }
  console.log('PASS: TILEZ information icon and scoped settings across 18 browser cases.');
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
// ===== SNAPSMACK EOF =====

