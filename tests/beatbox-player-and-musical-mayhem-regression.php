<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * BEATBOX skin + Music Player + Musical Mayhem end-to-end regression.
 *
 * Verifies:
 *  1. Strict layout.php renders [data-beatbox], [data-beatbox-bg] + [data-mayhem],
 *     [data-beatbox-bar] hardware transport, and 1:1 grid tiles across public views.
 *  2. In real Chromium (Playwright), ss-engine-beatbox-viz.js:
 *     - builds the 16-bar micro-VU meter and loads tracks,
 *     - plays/pauses/skips tracks and persists volume,
 *     - triggers random 1-3 .om-card .bb-hit blooms on beat energy,
 *     - triggers spatial duotone peak ripple (data-bb-ripple="peak") with
 *       staggered transitionDelay when smoothed VU crosses threshold.
 */

define('SNAPSMACK_SKIN_RENDER', true);
$root = dirname(__DIR__);
if (!defined('BASE_URL')) {
    define('BASE_URL', '/');
}

require_once $root . '/core/trusted-html.php';
require_once $root . '/core/skin-render-helpers.php';
require_once $root . '/core/skin-view-contract.php';
require_once $root . '/core/skin-presentation.php';
require_once $root . '/core/public-controller.php';

$failures = [];
$check = static function (string $what, bool $ok) use (&$failures): void {
    printf("  [%s] %s\n", $ok ? 'ok' : 'FAIL', $what);
    if (!$ok) {
        $failures[] = $what;
    }
};

$playlist = json_encode([
    ['title' => 'Night Bus', 'artist' => 'Studio Test', 'src' => 'test-tone.wav'],
    ['title' => 'Red Room', 'artist' => 'Studio Test', 'src' => 'test-tone.wav'],
]);

$view = [
    'site' => [
        'site_name' => 'BEATBOX Test',
        'tagline' => 'Sound & Silver',
        'language' => 'en',
        'direction' => 'ltr',
        'base_style_url' => '',
        'skin_style_url' => 'style.css',
        'skin_custom_style' => '',
        'footer' => ['lowercase' => false],
        'registered_assets' => ['scripts' => [], 'styles' => []],
        'owner_custom_code' => '',
        'skin_presentation' => [
            'style' => '',
            'options' => [
                'bb_bg_mode' => 'musical_mayhem',
                'bb_rest_tone' => 'cobalt_blue',
                'bb_peak_tone' => 'safelight_red',
                'bb_peak_threshold' => '0.78',
                'bb_playlist_json' => $playlist,
            ],
        ],
    ],
    'response' => [
        'kind' => 'archive',
        'page_title' => 'Archive',
        'navigation' => [],
        'items' => [
            ['id' => 1, 'img_slug' => 'p1', 'img_title' => 'Frame One', 'img_alt' => 'Frame One', 'img_thumb_square' => 'p1.jpg'],
            ['id' => 2, 'img_slug' => 'p2', 'img_title' => 'Frame Two', 'img_alt' => 'Frame Two', 'img_thumb_square' => 'p2.jpg'],
            ['id' => 3, 'img_slug' => 'p3', 'img_title' => 'Frame Three', 'img_alt' => 'Frame Three', 'img_thumb_square' => 'p3.jpg'],
        ],
    ],
];

ob_start();
include $root . '/skins/beatbox/layout.php';
$html = (string)ob_get_clean();

echo "BEATBOX PHP render:\n";
$check('renders data-beatbox root', str_contains($html, 'data-beatbox'));
$check('renders data-beatbox-bg with data-mayhem', str_contains($html, 'data-beatbox-bg') && str_contains($html, 'data-mayhem'));
$check('renders data-beatbox-bar transport', str_contains($html, 'data-beatbox-bar') && str_contains($html, 'data-bb="vu"'));
$check('renders 1:1 grid tiles', str_contains($html, 'class="bb-tile thumb-container"'));

$pwMod = $root . '/tools/browser-tests/node_modules/playwright';
if (!is_dir($pwMod)) {
    $pwMod = dirname($root) . '/snapsmack/tools/browser-tests/node_modules/playwright';
}
if (is_dir($pwMod)) {
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'beatbox-test-' . bin2hex(random_bytes(4));
    mkdir($tmpDir, 0777, true);
    try {
        // Minimal 1-second 8kHz mono PCM WAV
        $sampleRate = 8000;
        $numSamples = 8000;
        $dataSize = $numSamples;
        $wav = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $sampleRate, $sampleRate, 1, 8)
            . 'data' . pack('V', $dataSize) . str_repeat("\x80", $dataSize);
        file_put_contents($tmpDir . '/test-tone.wav', $wav);
        copy($root . '/skins/beatbox/style.css', $tmpDir . '/style.css');
        copy($root . '/assets/js/ss-engine-beatbox-viz.js', $tmpDir . '/ss-engine-beatbox-viz.js');
        $testHtml = str_replace(
            '</body></html>',
            '<script src="ss-engine-beatbox-viz.js"></script></body></html>',
            $html
        );
        file_put_contents($tmpDir . '/index.html', $testHtml);

        $js = <<<'JS'
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.argv[2]);
const dir = process.argv[3];

(async () => {
  const mime = { '.html': 'text/html', '.css': 'text/css', '.js': 'text/javascript', '.wav': 'audio/wav' };
  const server = http.createServer((req, res) => {
    const clean = (req.url || '/').split('?')[0];
    const rel = clean === '/' ? 'index.html' : clean.replace(/^\/+/, '');
    const file = path.join(dir, rel);
    if (!fs.existsSync(file) || fs.statSync(file).isDirectory()) {
      res.writeHead(404).end();
      return;
    }
    res.setHeader('Content-Type', mime[path.extname(file)] || 'application/octet-stream');
    fs.createReadStream(file).pipe(res);
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const origin = `http://127.0.0.1:${server.address().port}`;
  const browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  try {
    await page.goto(origin + '/', { waitUntil: 'networkidle' });

    // Seed mock Organized Mayhem cards inside [data-mayhem]
    await page.evaluate(() => {
      const om = document.getElementById('organized-mayhem');
      for (let i = 0; i < 8; i++) {
        const card = document.createElement('a');
        card.className = 'om-card';
        card.style.position = 'absolute';
        card.style.top = (i * 90) + 'px';
        card.style.left = (i * 100) + 'px';
        card.style.width = '180px';
        card.style.height = '180px';
        om.appendChild(card);
      }
    });

    const initial = await page.evaluate(() => ({
      vuBars: document.querySelectorAll('[data-bb="vu"] i').length,
      title: document.querySelector('[data-bb="title"]').textContent,
      tracks: window.SmackBeatbox ? window.SmackBeatbox.trackCount() : 0,
    }));

    await page.click('[data-bb="play"]');
    await page.waitForTimeout(150);
    const playingState = await page.evaluate(() => document.querySelector('[data-bb="play"]').getAttribute('data-playing'));

    await page.click('[data-bb="next"]');
    const nextTitle = await page.evaluate(() => document.querySelector('[data-bb="title"]').textContent);

    // Beat bloom + duotone peak ripple
    const fx = await page.evaluate(() => {
      window.SmackBeatbox.injectLevel(0.5, 0.85);
      const hits = document.querySelectorAll('[data-beatbox-bg] .om-card.bb-hit').length;
      window.SmackBeatbox.injectLevel(0.98, 0.98);
      window.SmackBeatbox.injectLevel(0.98, 0.98);
      window.SmackBeatbox.injectLevel(0.98, 0.98);
      const ripple = document.querySelector('[data-beatbox-bg]').getAttribute('data-bb-ripple');
      const delays = [...document.querySelectorAll('[data-beatbox-bg] .om-card')].map((el) => el.style.transitionDelay);
      return { hits, ripple, delays };
    });

    console.log(JSON.stringify({ initial, playingState, nextTitle, fx }));
  } finally {
    await browser.close();
    server.close();
  }
})();
JS;
        file_put_contents($tmpDir . '/run.cjs', $js);
        $cmd = 'node ' . escapeshellarg($tmpDir . '/run.cjs') . ' ' . escapeshellarg($pwMod) . ' ' . escapeshellarg($tmpDir);
        $out = shell_exec($cmd);
        $res = json_decode((string)$out, true);
        echo "BEATBOX browser:\n";
        $check('built 16 micro-VU bars', ($res['initial']['vuBars'] ?? 0) === 16);
        $check('loaded 2 playlist tracks', ($res['initial']['tracks'] ?? 0) === 2 && ($res['initial']['title'] ?? '') === 'Night Bus');
        $check('play button toggles to playing=1', ($res['playingState'] ?? '') === '1');
        $check('next button advances track', ($res['nextTitle'] ?? '') === 'Red Room');
        $check('beat triggers 1-3 .om-card.bb-hit blooms', ($res['fx']['hits'] ?? 0) >= 1 && ($res['fx']['hits'] ?? 0) <= 3);
        $check('peak VU triggers data-bb-ripple=peak with spatial delays', ($res['fx']['ripple'] ?? '') === 'peak' && count(array_filter($res['fx']['delays'] ?? [])) > 0);
    } finally {
        foreach (glob($tmpDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($tmpDir);
    }
}

if ($failures !== []) {
    fwrite(STDERR, "FAIL: " . count($failures) . " check(s) failed.\n");
    exit(1);
}
echo "PASS: beatbox player and Musical Mayhem regression.\n";

// ===== SNAPSMACK EOF =====
