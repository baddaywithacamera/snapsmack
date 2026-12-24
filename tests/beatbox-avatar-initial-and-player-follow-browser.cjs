// SNAPSMACK_EOF_HEADER
// BEATBOX 0.1.26: the avatar circle shows one letter, and Player Colour can follow the wall.
//
// 1. With no profile picture the CMS prints the whole site name into the avatar circle;
//    BEATBOX shows only its first letter (0.1.18's rules, dropped by 0.1.24 and moved back).
//    Checked in the profile header (77px circle) and the pop-up header (32px circle) by
//    measuring the text the browser lays out: the first letter has width, the rest none.
// 2. Player Colour: Follow the background colour paints the player with the hue the light
//    engine writes to the bar (--bb-hue), and changes when that hue changes. Orange stays
//    the default and Custom still takes the owner's colour.
// Runs the REAL skins/beatbox/style.css in Chromium.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('../tools/browser-tests/runtime.cjs');

const CSS = fs.readFileSync(path.join(__dirname, '..', 'skins', 'beatbox', 'style.css'), 'utf8');
let checks = 0;
const ok = (cond, what) => { checks++; assert.ok(cond, what); console.log('  PASS  ' + what); };

const page = `<!doctype html><html><head><style>${CSS}</style></head><body class="beatbox-v2">
<div class="bb-profile-avatar" id="head-circle"><span class="bb-profile-avatar-initials" id="head">Darkroom Fixture</span></div>
<div class="bb-post-ig-header"><span class="bb-post-ig-avatar bb-post-ig-avatar--initials" id="pop">Darkroom Fixture</span></div>
<aside data-music-bar id="bar"><button type="button" data-bb="play">play</button><div data-bb="progfill"></div></aside>
<div id="ref"></div></body></html>`;

(async () => {
  const browser = await chromium.launch({ headless: true });
  try {
    const p = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    await p.setContent(page);

    // The laid-out width of the first character, and of everything after it.
    const letters = (id) => p.evaluate((id) => {
      const el = document.getElementById(id); const text = el.firstChild;
      const width = (a, b) => { const r = document.createRange(); r.setStart(text, a); r.setEnd(text, b); return r.getBoundingClientRect().width; };
      const box = el.getBoundingClientRect(); const circle = el.parentElement.id === 'head-circle' ? el.parentElement.getBoundingClientRect() : box;
      return { first: width(0, 1), rest: width(1, text.length), boxW: box.width, circleW: circle.width,
        letterSize: getComputedStyle(el, '::first-letter').fontSize };
    }, id);

    const head = await letters('head');
    ok(head.first > 10 && head.rest === 0, `profile header: only the first letter shows (first ${head.first.toFixed(1)}px, rest ${head.rest}px)`);
    ok(head.letterSize === '30px', `profile header: the letter is 30px, as on 0.1.18 (${head.letterSize})`);
    ok(head.boxW <= head.circleW + 0.5, `profile header: the initial sits inside the ${Math.round(head.circleW)}px circle`);

    const pop = await letters('pop');
    ok(pop.first > 5 && pop.rest === 0, `pop-up header: only the first letter shows (first ${pop.first.toFixed(1)}px, rest ${pop.rest}px)`);
    ok(pop.letterSize === '15px', `pop-up header: the letter is 15px, as on 0.1.18 (${pop.letterSize})`);
    ok(Math.round(pop.boxW) === 32, `pop-up header: the circle stays 32px (${pop.boxW}px)`);

    // Player colour. The reference element resolves the expected colour in the same browser.
    const colours = (mode, hue) => p.evaluate(({ mode, hue }) => {
      const bar = document.getElementById('bar');
      if (mode) bar.setAttribute('data-bb-colour', mode); else bar.removeAttribute('data-bb-colour');
      bar.style.setProperty('--bb-hue', String(hue));
      const ref = document.getElementById('ref'); ref.style.color = `hsl(${hue} 70% 55%)`;
      return { play: getComputedStyle(bar.querySelector('[data-bb="play"]')).backgroundColor,
        fill: getComputedStyle(bar.querySelector('[data-bb="progfill"]')).backgroundColor,
        want: getComputedStyle(ref).color };
    }, { mode, hue });

    const green = await colours('follow', 120);
    ok(green.play === green.want && green.fill === green.want, `follow: play button and progress line take the wall's hue 120 (${green.play})`);
    const pink = await colours('follow', 300);
    ok(pink.play === pink.want && pink.play !== green.play, `follow: they change when the wall turns to hue 300 (${pink.play})`);
    const orange = await colours(null, 300);
    ok(orange.play === 'rgb(229, 169, 60)', `default: the player stays orange whatever the wall does (${orange.play})`);
    await p.evaluate(() => document.getElementById('bar').style.setProperty('--bb-player-custom', '#123456'));
    const custom = await colours('custom', 300);
    ok(custom.play === 'rgb(18, 52, 86)', `custom: the owner's colour still wins (${custom.play})`);
  } finally {
    await browser.close();
  }
  console.log(`PASS: BEATBOX avatar initial and player colour follow (${checks} checks).`);
})().catch((e) => { console.error('FAIL: ' + (e && e.message ? e.message : e)); process.exit(1); });
// ===== SNAPSMACK EOF =====
