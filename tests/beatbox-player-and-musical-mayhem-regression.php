<?php
// SNAPSMACK_EOF_HEADER: last non-empty line must be the SNAPSMACK EOF comment.
declare(strict_types=1);

/**
 * BEATBOX skin + Music Player + Musical Mayhem end-to-end regression.
 *
 * Verifies:
 *  1. Strict layout.php renders [data-music], [data-music-bg] + [data-mayhem],
 *     [data-music-bar] hardware transport, and 1:1 grid tiles across public views.
 *  2. In real Chromium (Playwright), ss-engine-music-lights.js:
 *     - builds the 16-bar micro-VU meter and loads tracks,
 *     - plays/pauses/skips tracks and persists volume,
 *     - lights at least two photographs in view on every beat, never one hidden
 *       behind the tiles, and never the same one twice within 350 ms.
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
        'viewer_is_owner' => true,   // the tuning panel is for the owner; a visitor's page has none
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
            ],
            // The Sound Library's songs, as core/skin-presentation.php hands them over.
            'music' => ['count' => 2, 'tracks' => $playlist],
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

// The owner's image in the wall: the saved setting has to reach the page, and only when there is one.
$wallPage = static function (array $saved) use ($view, $root): string {
    $view['site']['skin_presentation'] = snapsmack_skin_presentation($saved, 'beatbox');
    ob_start();
    include $root . '/skins/beatbox/layout.php';
    return (string)ob_get_clean();
};
$check('no image in the wall until the owner chooses one', !str_contains($wallPage([]), 'data-wall-image'));
$wallHtml = $wallPage(['wall_image' => 'uploads/skin-images/band-logo.png', 'wall_image_every' => '12']);
$check('the chosen image and how often it shows reach the wall',
    str_contains($wallHtml, 'data-wall-image="/uploads/skin-images/band-logo.png" data-wall-image-every="12"'));
$check('and not the photo grid', substr_count($wallHtml, 'band-logo.png') === 1);
$check('an address outside this site is refused', !str_contains($wallPage(['wall_image' => 'https://example.test/x.png']), 'data-wall-image'));

// Songs typed into the old playlist box, before the Sound Library, still reach the page, all of them.
$long = json_encode(array_map(static fn(int $i): array => ['title' => "Song number {$i}", 'artist' => 'Studio Test',
    'src' => "/uploads/audio/song-number-{$i}.mp3"], range(1, 30)));
$music = snapsmack_skin_presentation(['beatbox__bb_playlist_json' => $long], 'beatbox')['music'] ?? [];
$check('thirty songs typed in the old box all reach the page',
    ($music['count'] ?? 0) === 30 && count(json_decode($music['tracks'] ?? '[]', true)) === 30);
$check('no songs, no player', !str_contains($wallPage([]), '<aside data-music-bar aria-label="BEATBOX audio player">')
    && str_contains($wallPage([]), 'aria-label="BEATBOX audio player" hidden>'));

ob_start();
include $root . '/skins/beatbox/layout.php';
$html = (string)ob_get_clean();

echo "BEATBOX PHP render:\n";
$check('renders data-music root', str_contains($html, 'data-music'));
$check('renders data-music-bg with data-mayhem', str_contains($html, 'data-music-bg') && str_contains($html, 'data-mayhem'));
$check('renders data-music-bar transport', str_contains($html, 'data-music-bar') && str_contains($html, 'data-bb="vu"'));
$check('renders 1:1 grid tiles', str_contains($html, 'class="bb-tile thumb-container"'));

$pwMod = $root . '/tools/browser-tests/node_modules/playwright';
if (!is_dir($pwMod)) {
    $pwMod = dirname($root) . '/snapsmack/tools/browser-tests/node_modules/playwright';
}
foreach (array_filter(explode(PATH_SEPARATOR, (string)getenv('NODE_PATH'))) as $nodePath) {
    if (!is_dir($pwMod)) $pwMod = $nodePath . '/playwright';
}
if (!is_dir($pwMod)) {
    echo "NOT CHECKED: Playwright was not found, so none of the browser checks ran.\n";
} else {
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
        copy($root . '/assets/js/ss-engine-music-lights.js', $tmpDir . '/ss-engine-music-lights.js');
        $testHtml = str_replace(
            '</body></html>',
            '<script src="ss-engine-music-lights.js"></script></body></html>',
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
    // Fold the settings away: open, they cover the photographs these checks light.
    await page.evaluate(() => document.querySelector('[data-bb-tune] button').click());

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

    // First visit: the warning is up, and nothing lights until it is answered.
    const litNow = () => page.evaluate(async () => {
      await new Promise((r) => setTimeout(r, 500));
      window.SmackMusic.hit(0, 1);
      return document.querySelectorAll('.om-card.bb-hit').length;
    });
    const first = { warned: await page.isVisible('[data-bb-warning]'), lit: await litNow() };
    await page.click('[data-bb="play"]');
    await page.waitForTimeout(150);
    first.playing = await page.getAttribute('[data-bb="play"]', 'data-playing');
    first.litPlaying = await litNow();
    await page.click('[data-bb="play"]');
    await page.click('[data-bb-lights="on"]');
    first.gone = !(await page.isVisible('[data-bb-warning]'));
    first.litAfter = await litNow();

    // Shuffle is checked by itself further down; these checks want the owner's own order.
    const shuffle = (on) => page.evaluate((on) => { const el = document.querySelector('[data-bb-tune] [data-bb="shuffle"]'); el.value = on ? 'on' : 'off'; el.dispatchEvent(new Event('input', { bubbles: true })); }, on);
    await shuffle(false);
    await page.reload({ waitUntil: 'networkidle' });
    await page.evaluate(() => {
      const om = document.getElementById('organized-mayhem');
      for (let i = 0; i < 8; i++) {
        const card = document.createElement('a');
        card.className = 'om-card';
        Object.assign(card.style, { position: 'absolute', top: (i * 90) + 'px', left: (i * 100) + 'px', width: '180px', height: '180px' });
        om.appendChild(card);
      }
    });

    const initial = await page.evaluate(() => ({
      vuBars: document.querySelectorAll('[data-bb="vu"] i').length,
      title: document.querySelector('[data-bb="title"]').textContent,
      tracks: window.SmackMusic ? window.SmackMusic.trackCount() : 0,
    }));

    await page.click('[data-bb="play"]');
    await page.waitForTimeout(150);
    const playingState = await page.evaluate(() => document.querySelector('[data-bb="play"]').getAttribute('data-playing'));

    await page.click('[data-bb="next"]');
    const nextTitle = await page.evaluate(() => document.querySelector('[data-bb="title"]').textContent);

    // A beat lights photographs the visitor can see, and only those.
    const fx = await page.evaluate(async () => {
      const om = document.getElementById('organized-mayhem');
      om.textContent = '';
      const tile = document.querySelector('.bb-tile').getBoundingClientRect();
      const add = (name, left, top, size) => {
        const card = document.createElement('a');
        card.className = 'om-card ' + name;
        Object.assign(card.style, { position: 'absolute', left: left + 'px', top: top + 'px', width: size + 'px', height: size + 'px' });
        om.appendChild(card);
      };
      for (let i = 0; i < 20; i++) add('behind', tile.left + 20, tile.top + 20, 60);
      for (let i = 0; i < 6; i++) add('open', i * 130, 560, 110);
      await new Promise((r) => setTimeout(r, 250));
      const lit = (name) => document.querySelectorAll('.om-card.' + name + '.bb-hit').length;
      const times = new Map();
      let soonest = Infinity;
      const out = { hidden: 0, least: 99, hits: 0 };
      const end = performance.now() + 2000;
      new MutationObserver((list) => list.forEach((m) => {
        const el = m.target, was = (m.oldValue || '').includes('bb-hit');
        if (was || !el.classList.contains('bb-hit')) return;
        const now = performance.now();
        if (times.has(el)) soonest = Math.min(soonest, now - times.get(el));
        times.set(el, now);
      })).observe(om, { subtree: true, attributes: true, attributeOldValue: true, attributeFilter: ['class'] });
      window.SmackMusic.hit(0, 0.2);
      out.least = lit('open');
      while (performance.now() < end) {
        for (const band of [0, 1, 2]) window.SmackMusic.hit(band, 1);
        out.hidden = Math.max(out.hidden, lit('behind'));
        await new Promise((r) => requestAnimationFrame(r));
      }
      out.soonest = Math.round(soonest);
      out.relit = times.size;
      return out;
    });

    // Lights off: the visitor's own switch, remembered, and Play does not undo it.
    const hitNow = () => page.evaluate(async () => {
      await new Promise((r) => setTimeout(r, 500));
      window.SmackMusic.hit(0, 1);
      return document.querySelectorAll('.om-card.bb-hit').length;
    });
    const lights = { before: await hitNow() };
    await page.click('[data-bb="lights"]');
    lights.cleared = await page.evaluate(() => document.querySelectorAll('.om-card.bb-hit').length);
    lights.off = await hitNow();
    lights.label = await page.textContent('[data-bb="lights"]');
    await page.reload({ waitUntil: 'networkidle' });
    await page.evaluate(() => {
      for (let i = 0; i < 6; i++) {
        const card = document.createElement('a');
        card.className = 'om-card';
        Object.assign(card.style, { position: 'absolute', left: i * 130 + 'px', top: '560px', width: '110px', height: '110px' });
        document.getElementById('organized-mayhem').appendChild(card);
      }
    });
    await page.click('[data-bb="play"]');
    lights.reloaded = await hitNow();
    lights.playing = await page.getAttribute('[data-bb="play"]', 'data-playing');
    await page.click('[data-bb="lights"]');
    lights.on = await hitNow();

    // The owner's panel: a setting is applied, survives a reload and can be put back.
    const panel = {};
    const boost = () => page.evaluate(() => document.querySelector('[data-music-bg]').style.getPropertyValue('--bb-boost'));
    const slide = (key, value) => page.evaluate(([key, value]) => {
      const el = document.querySelector('[data-bb-tune] [data-bb="' + key + '"]');
      el.value = value;
      el.dispatchEvent(new Event('input', { bubbles: true }));
    }, [key, value]);
    panel.unnamed = await page.evaluate(() => [...document.querySelectorAll('[data-bb-tune] label')].filter((l) => !l.title || !l.querySelector('span').textContent).length);
    panel.count = await page.locator('[data-bb-tune] label').count();
    await slide('boost', 400);
    panel.safe = await boost();
    await slide('safe', 'off');
    panel.unsafe = await boost();
    await page.reload({ waitUntil: 'networkidle' });
    panel.kept = await boost();
    panel.warnedAgain = await page.isVisible('[data-bb-warning]');
    await page.evaluate(() => document.querySelector('[data-bb-tune] button').click());
    await page.click('text=Reset to defaults');
    await page.evaluate(() => document.querySelector('[data-bb-tune] button').click());
    panel.reset = await boost();

    // The wall follows the border's own level; a beat still lifts one photograph to full.
    const wall = await page.evaluate(async () => {
      const om = document.getElementById('organized-mayhem');
      om.textContent = '';
      for (let i = 0; i < 6; i++) {
        const card = document.createElement('a');
        card.className = 'om-card';
        Object.assign(card.style, { position: 'absolute', left: i * 130 + 'px', top: '560px', width: '110px', height: '110px' });
        om.appendChild(card);
      }
      localStorage.setItem('ss_bb_lights_off', '0');
      const set = (key, value) => { const el = document.querySelector('[data-bb-tune] [data-bb="' + key + '"]'); el.value = value; el.dispatchEvent(new Event('input', { bubbles: true })); };
      const card = om.firstChild;
      const base = () => parseFloat(getComputedStyle(card).getPropertyValue('--bb-base'));
      const bright = () => parseFloat(getComputedStyle(card).filter.match(/brightness\(([\d.]+)/)[1]);
      const at = (share) => { for (let i = 0; i < 7; i++) window.SmackMusic.level(share); return base(); };
      const out = {};
      set('bdr', 70); set('rest', 20); set('mid', 80); set('safe', 'off');
      set('depth', 50); out.low = at(0); out.half = at(0.5); out.high = at(1);
      out.border = parseFloat(document.getElementById('browse-grid').style.getPropertyValue('--bb-bdr-len'));
      set('depth', 0); out.still = at(1);
      set('depth', 100); set('mid', 100); set('safe', 'on'); out.safe = at(1);
      const light = (v) => v <= 0.04045 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
      out.swing = light(out.safe) - light(at(0));
      set('safe', 'off'); at(0.5); card.style.setProperty('--bb-card-e', '1'); card.classList.add('bb-hit');
      await new Promise((r) => setTimeout(r, 200)); out.hit = bright(); out.boost = parseFloat(document.querySelector('[data-music-bg]').style.getPropertyValue('--bb-boost'));
      // Photographs out of view take turns. While the level keeps moving, each still gets one.
      for (let i = 0; i < 24; i++) { const c = document.createElement('a'); c.className = 'om-card'; Object.assign(c.style, { position: 'absolute', left: '-900px', top: '0', width: '50px', height: '50px' }); om.appendChild(c); }
      const away = [...om.querySelectorAll('.om-card')].slice(6);
      for (let i = 0; i < 12; i++) window.SmackMusic.level(0.5 + i / 40);
      out.waiting = away.filter((c) => parseFloat(getComputedStyle(c).getPropertyValue('--bb-base')) < 0.5).length;
      const pip = (share) => { set('pipslide', 300); set('pipbright', 75); window.SmackMusic.level(0); for (let i = 0; i < 400; i++) window.SmackMusic.level(share); return document.getElementById('browse-grid').style.getPropertyValue('--bb-pip-colour'); };
      out.pip = pip(1);
      return out;
    });

    // Shuffle: picked music starts by itself, on a random song, and each plays once a round.
    const mix = await page.evaluate(async () => {
      const el = document.querySelector('[data-bb-tune] [data-bb="shuffle"]'); el.value = 'on'; el.dispatchEvent(new Event('input', { bubbles: true }));
      const songs = ['A', 'B', 'C', 'D', 'E', 'F'].map((title) => ({ title, src: 'test-tone.wav' }));
      const title = () => document.querySelector('[data-bb="title"]').textContent;
      const wait = (ms) => new Promise((r) => setTimeout(r, ms));
      const out = { starts: {}, rounds: true, twice: false };
      for (let i = 0; i < 40; i++) { window.SmackMusic.setPlaylist(songs); out.starts[title()] = 1; }
      await wait(150);
      out.playing = document.querySelector('[data-bb="play"]').getAttribute('data-playing');
      const heard = [title()];
      for (let i = 0; i < 59; i++) { window.SmackMusic.next(); heard.push(title()); }
      for (let i = 0; i < 60; i += 6) if (new Set(heard.slice(i, i + 6)).size !== 6) out.rounds = false;
      for (let i = 1; i < 60; i++) if (heard[i] === heard[i - 1]) out.twice = true;
      window.SmackMusic.setPlaylist([songs[2]]); out.single = title();
      window.SmackMusic.pause(); await wait(100); window.SmackMusic.next(); await wait(150);
      out.paused = document.querySelector('[data-bb="play"]').getAttribute('data-playing');
      return out;
    });

    // Picking music must not get round the warning: it plays, and nothing lights until answered.
    await page.evaluate(() => localStorage.removeItem('ss_bb_lights_off'));
    await page.reload({ waitUntil: 'networkidle' });
    const gate = await page.evaluate(async () => {
      const om = document.getElementById('organized-mayhem');
      for (let i = 0; i < 8; i++) {
        const card = document.createElement('a');
        card.className = 'om-card';
        Object.assign(card.style, { position: 'absolute', top: (i * 90) + 'px', left: (i * 100) + 'px', width: '180px', height: '180px' });
        om.appendChild(card);
      }
      const wait = (ms) => new Promise((r) => setTimeout(r, ms));
      const strike = async () => {
        let most = 0;
        for (let i = 0; i < 8; i++) { window.SmackMusic.hit('bass', 1); most = Math.max(most, document.querySelectorAll('.om-card.bb-hit').length); await wait(60); }
        return most;
      };
      window.SmackMusic.setPlaylist([{ title: 'A', src: 'test-tone.wav' }, { title: 'B', src: 'test-tone.wav' }]);
      await wait(150);
      const out = { playing: document.querySelector('[data-bb="play"]').getAttribute('data-playing'),
        warned: !document.querySelector('[data-bb-warning]').hidden, before: await strike() };
      document.querySelector('[data-bb-lights="on"]').click();
      await wait(400);
      out.after = await strike();
      return out;
    });

    // A beat must not light a whole column. The same wall every run: fixed random numbers,
    // and an outer column down each side, which is where the low sounds belong.
    const strips = await page.evaluate(async () => {
      let seed = 7;
      Math.random = () => { seed = (seed * 16807) % 2147483647; return seed / 2147483647; };
      const om = document.getElementById('organized-mayhem');
      om.querySelectorAll('.om-card').forEach((c) => c.remove());
      [0, 290, 430, 720, 860, 1150].forEach((x) => { for (let i = 0; i < 5; i++) {
        const card = document.createElement('a');
        card.className = 'om-card';
        Object.assign(card.style, { position: 'absolute', top: (i * 125) + 'px', left: x + 'px', width: '125px', height: '122px' });
        om.appendChild(card);
      } });
      document.getElementById('browse-grid').style.display = 'none';
      await new Promise((r) => setTimeout(r, 300));
      const out = { beats: 0, lit: 0, strips: 0 };
      for (let i = 0; i < 30; i++) {
        const was = new Set(document.querySelectorAll('.om-card.bb-hit'));
        window.SmackMusic.hit(0, 0.9);
        const lit = [...document.querySelectorAll('.om-card.bb-hit')].filter((c) => !was.has(c));
        const cols = {};
        lit.forEach((c) => { (cols[c.style.left] = cols[c.style.left] || []).push(parseInt(c.style.top, 10) / 125); });
        const stacked = Object.values(cols).some((rows) => rows.some((n) => rows.includes(n + 1) && rows.includes(n + 2)));
        if (lit.length) out.beats++;
        out.lit += lit.length;
        if (stacked) out.strips++;
        await new Promise((r) => setTimeout(r, 260));
      }
      return out;
    });

    // A computer that asks for less motion: no warning, no lights, no moving meter.
    const calmPage = await browser.newPage({ viewport: { width: 1280, height: 800 }, reducedMotion: 'reduce' });
    await calmPage.goto(origin + '/', { waitUntil: 'networkidle' });
    const calm = { warned: await calmPage.isVisible('[data-bb-warning]'), button: await calmPage.isVisible('[data-bb="lights"]') };

    console.log(JSON.stringify({ first, initial, playingState, nextTitle, fx, lights, panel, wall, mix, gate, strips, calm }));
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
        $check('the softest beat lights at least two photographs in view', ($res['fx']['least'] ?? 0) >= 2);
        $check('photographs behind the tiles are never chosen', ($res['fx']['hidden'] ?? 1) === 0);
        $check('no photograph lights twice within 350 ms, however fast the beats come', ($res['fx']['relit'] ?? 0) >= 2 && ($res['fx']['soonest'] ?? 0) >= 340);
        $first = $res['first'] ?? [];
        $check('a first visit shows the warning, and nothing lights before it is answered, even with music playing', ($first['warned'] ?? false) === true && ($first['lit'] ?? 1) === 0 && ($first['playing'] ?? '') === '1' && ($first['litPlaying'] ?? 1) === 0);
        $check('choosing Lights on closes the warning and lets photographs light', ($first['gone'] ?? false) === true && ($first['litAfter'] ?? 0) >= 2);
        $panel = $res['panel'] ?? [];
        $check('every setting in the panel has a name and a line of help', ($panel['count'] ?? 0) >= 28 && ($panel['unnamed'] ?? 1) === 0);
        $check('Safe limits on stops the boost at 2.00, off lets it go to 4.00', ($panel['safe'] ?? '') === '2.00' && ($panel['unsafe'] ?? '') === '4.00');
        $check('settings survive a reload, the warning does not come back, and Reset restores them', ($panel['kept'] ?? '') === '4.00' && ($panel['warnedAgain'] ?? true) === false && ($panel['reset'] ?? '') === '2.00');
        $wall = $res['wall'] ?? [];
        $near = static fn(string $key, float $want): bool => abs((float)($wall[$key] ?? -1) - $want) < 0.006;
        $check('the wall moves from Rest to half way up at depth 50, with the border', $near('low', 0.20) && $near('half', 0.35) && $near('high', 0.50) && (float)($wall['border'] ?? 0) === 100.0);
        $check('depth 0 leaves the wall still', $near('still', 0.20));
        $check('Safe limits keeps the swing too small to count as a flash, even on white', ($wall['swing'] ?? 1) > 0.05 && ($wall['swing'] ?? 1) < 0.095);
        $check('photographs out of view keep up while the level keeps moving', ($wall['waiting'] ?? 1) === 0);
        $check('a hard beat still takes a photograph all the way up', abs((float)($wall['hit'] ?? 0) - (float)($wall['boost'] ?? -9)) < 0.02);
        $check("the peak marker at the top has the meter's red, dimmed", ($wall['pip'] ?? '') === 'rgb(196,32,24)');
        $mix = $res['mix'] ?? [];
        $check('music the visitor picks starts by itself, on a different song each time', ($mix['playing'] ?? '') === '1' && count($mix['starts'] ?? []) >= 4);
        $check('every song plays once before any repeats, and never twice running', ($mix['rounds'] ?? false) === true && ($mix['twice'] ?? true) === false);
        $check('picking one song plays that song, and a visitor who pauses stays paused', ($mix['single'] ?? '') === 'C' && ($mix['paused'] ?? '') === '0');
        $gate = $res['gate'] ?? [];
        $check('picked music plays behind the warning, and nothing lights until it is answered', ($gate['playing'] ?? '') === '1' && ($gate['warned'] ?? false) === true && ($gate['before'] ?? 1) === 0 && ($gate['after'] ?? 0) >= 1);
        $strips = $res['strips'] ?? [];
        $check('a beat lights several photographs, but not a strip of three down a column ('
            . ($strips['strips'] ?? '?') . ' of ' . ($strips['beats'] ?? '?') . ' beats)',
            ($strips['beats'] ?? 0) >= 25 && ($strips['lit'] ?? 0) >= 3 * ($strips['beats'] ?? 0) && ($strips['strips'] ?? 1) === 0);
        $calm = $res['calm'] ?? [];
        $check('a computer asking for less motion gets no warning and no lights button', ($calm['warned'] ?? true) === false && ($calm['button'] ?? true) === false);
        $lights = $res['lights'] ?? [];
        $check('Lights off puts out every photograph and keeps them out', ($lights['before'] ?? 0) >= 2 && ($lights['cleared'] ?? 1) === 0 && ($lights['off'] ?? 1) === 0 && ($lights['label'] ?? '') === 'Lights on');
        $check('Lights off is remembered, and playing music does not turn them back on', ($lights['reloaded'] ?? 1) === 0 && ($lights['playing'] ?? '') === '1');
        $check('the same button turns them on again', ($lights['on'] ?? 0) >= 2);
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
