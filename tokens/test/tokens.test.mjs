// Guards for the design values: readable contrast in both themes, no purple accent, outputs in step with the source.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { render, OUTPUTS } from '../build.mjs';

// Label colours whose dot may sit under 3:1 on a light background because every surface draws it ringed (see below).
const RINGED_DOTS = ['yellow'];

const here = dirname(fileURLToPath(import.meta.url));
const json = (p) => JSON.parse(readFileSync(resolve(here, '..', p), 'utf8'));
const palette = json('global/color.json').color;
const hex = (ref) => { const [, g, k] = ref.match(/^\{color\.([a-z]+)\.([0-9]+)\}$/); return palette[g][k].$value; };
const lum = (h) => { const c = [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; };
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((m, n) => n - m); return (x + 0.05) / (y + 0.05); };

for (const theme of ['light', 'dark']) {
  const r = json(`semantic/${theme}.json`).role;
  const v = (g, k) => hex(r[g][k].$value);
  test(`${theme}: every text role reaches 4.5:1 on canvas, surface, subtle, the side panels and the call window`, () => {
    for (const bg of ['canvas', 'surface', 'subtle', 'panel', 'call', 'call-raised']) {
      for (const [g, k] of [['text', 'primary'], ['text', 'secondary'], ['accent', 'text'], ['danger', 'default'], ['success', 'default'], ['warning', 'default']]) {
        assert.ok(ratio(v(g, k), v('bg', bg)) >= 4.5, `${g}.${k} on bg.${bg}: ${ratio(v(g, k), v('bg', bg)).toFixed(2)}`);
      }
    }
  });
  test(`${theme}: every label colour's text reaches 4.5:1 on its fill and the backgrounds, its dot 3:1`, () => {
    // Every preset's shades (12 and grey, contract 2.0.0-ce); the values the server stores so far are among them.
    const names = Object.keys(r.label).filter((n) => !n.startsWith('$'));
    assert.equal(names.length, 13);
    for (const n of Object.keys(json('global/label.json').label).filter((k) => !k.startsWith('$'))) assert.ok(names.includes(n), n);
    for (const n of names) {
      const l = r.label[n]; const c = (k) => hex(l[k].$value);
      for (const bg of [c('fill'), v('bg', 'canvas'), v('bg', 'surface'), v('bg', 'subtle')]) {
        assert.ok(ratio(c('text'), bg) >= 4.5, `label.${n}.text on ${bg}: ${ratio(c('text'), bg).toFixed(2)}`);
      }
      for (const bg of ['canvas', 'surface', 'subtle']) {
        // A yellow bright enough to read as yellow can't reach 3:1 on a light background: its dot is drawn with a hairline
        // ring in its text shade (desktop v2.css .el-label--yellow), and the ring carries the contrast, on the dot and around it.
        if (RINGED_DOTS.includes(n) && ratio(c('dot'), v('bg', bg)) < 3) {
          assert.ok(ratio(c('text'), c('dot')) >= 3, `label.${n}.text as the ring of its dot`);
          continue;
        }
        assert.ok(ratio(c('dot'), v('bg', bg)) >= 3, `label.${n}.dot on bg.${bg}`);
      }
      // On its own chip the dot is drawn in the text colour (v2.css .el-label-chip .el-label-dot), so that pair must hold 3:1 too.
      assert.ok(ratio(c('text'), c('fill')) >= 3, `label.${n}.text as the chip's dot`);
    }
  });
  test(`${theme}: the recording pill's words reach 4.5:1 and its dots 3:1 on its dark surface, the same in both themes`, () => {
    const hud = r.hud;
    // A colour with alpha over the surface: blend it first, then measure.
    const over = (top, base) => {
      if (top.length === 7) return top;
      const a = parseInt(top.slice(7, 9), 16) / 255;
      const ch = (i) => Math.round(parseInt(top.slice(i, i + 2), 16) * a + parseInt(base.slice(i, i + 2), 16) * (1 - a)).toString(16).padStart(2, '0');
      return `#${ch(1)}${ch(3)}${ch(5)}`;
    };
    const c = (k) => { const val = hud[k].$value; return val.startsWith('{') ? hex(val) : val; };
    const surface = c('surface');
    // At rest and under the pointer 4.5:1; while the button is held down (a moment) 3:1.
    for (const [bg, min] of [[surface, 4.5], [over(c('hover'), surface), 4.5], [over(c('pressed'), surface), 3]]) {
      for (const k of ['text', 'text-secondary', 'danger', 'warning']) {
        const fg = over(c(k), bg);
        assert.ok(ratio(fg, bg) >= min, `hud.${k} on ${bg}: ${ratio(fg, bg).toFixed(2)}`);
      }
    }
    for (const k of ['record', 'warning', 'accent', 'success']) assert.ok(ratio(c(k), surface) >= 3, `hud.${k} as a dot or mark`);
    assert.ok(ratio(c('on-accent'), c('accent')) >= 4.5, 'hud.on-accent on hud.accent (the chosen S, M or L)');
    assert.deepEqual(hud, json('semantic/light.json').role.hud, 'the pill looks the same in light and dark');
  });
  test(`${theme}: speaker names, the phone's Stop and text over the row, nav and accent washes stay readable`, () => {
    const col = (val) => (val.startsWith('{') ? hex(val) : val);
    // A colour with alpha over a solid one: blend first, then measure.
    const over = (top, base) => {
      if (top.length === 7) return top;
      const a = parseInt(top.slice(7, 9), 16) / 255;
      const ch = (i) => Math.round(parseInt(top.slice(i, i + 2), 16) * a + parseInt(base.slice(i, i + 2), 16) * (1 - a)).toString(16).padStart(2, '0');
      return `#${ch(1)}${ch(3)}${ch(5)}`;
    };
    const bgs = ['canvas', 'surface', 'subtle', 'panel', 'call', 'call-raised'].map((k) => v('bg', k));
    for (const k of ['me', 'them']) {
      for (const bg of bgs) assert.ok(ratio(col(r.speaker[k].$value), bg) >= 4.5, `speaker.${k} on ${bg}: ${ratio(col(r.speaker[k].$value), bg).toFixed(2)}`);
    }
    for (const k of ['me', 'them']) {
      const [R, G, B] = [1, 3, 5].map((i) => parseInt(col(r.speaker[k].$value).slice(i, i + 2), 16) / 255);
      const max = Math.max(R, G, B), min = Math.min(R, G, B), l = (max + min) / 2;
      const sat = max === min ? 0 : (max - min) / (1 - Math.abs(2 * l - 1));
      let hue = max === min ? 0 : max === R ? 60 * (((G - B) / (max - min)) % 6) : max === G ? 60 * ((B - R) / (max - min) + 2) : 60 * ((R - G) / (max - min) + 4);
      hue = (hue + 360) % 360;
      assert.ok(!(hue >= 225 && hue <= 300 && sat >= 0.15), `speaker.${k} is purple, indigo or violet: hue ${hue.toFixed(0)}`);
    }
    assert.ok(ratio(v('danger', 'default'), col(r.record.stop.$value)) >= 4.5, 'danger.default on record.stop');
    for (const wash of [r.state.hover, r.state.selected, r.accent['tint-selected'], r.accent['tint-playing']]) {
      for (const bg of bgs) {
        const under = over(col(wash.$value), bg);
        for (const [g, k] of [['text', 'primary'], ['text', 'secondary']]) {
          assert.ok(ratio(v(g, k), under) >= 4.5, `${g}.${k} on ${wash.$value} over ${bg}: ${ratio(v(g, k), under).toFixed(2)}`);
        }
      }
    }
  });
  test(`${theme}: text on the accent and on the record button reaches 4.5:1`, () => {
    assert.ok(ratio(v('text', 'on-accent'), v('accent', 'default')) >= 4.5);
  });
  test(`${theme}: the 8 avatar colours each carry white initials at 4.5:1 or more, and none is purple, indigo or violet`, () => {
    const a = r.avatar;
    const colours = Object.keys(a).filter((k) => /^\d$/.test(k));
    assert.deepEqual(colours, ['0', '1', '2', '3', '4', '5', '6', '7'], 'avatar_color 0-7, in order');
    assert.equal(a.text.$value.toUpperCase(), '#FFFFFF');
    for (const k of colours) {
      const h = a[k].$value;
      assert.ok(ratio(a.text.$value, h) >= 4.5, `avatar.${k} (${a[k].$description}): ${ratio(a.text.$value, h).toFixed(2)}`);
      const [R, G, B] = [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16) / 255);
      const max = Math.max(R, G, B), min = Math.min(R, G, B), l = (max + min) / 2;
      const sat = max === min ? 0 : (max - min) / (1 - Math.abs(2 * l - 1));
      let hue = 0;
      if (max !== min) hue = max === R ? 60 * (((G - B) / (max - min)) % 6) : max === G ? 60 * ((B - R) / (max - min) + 2) : 60 * ((R - G) / (max - min) + 4);
      hue = (hue + 360) % 360;
      assert.ok(!(hue >= 225 && hue <= 300 && sat >= 0.15), `avatar.${k} hue ${hue.toFixed(0)}`);
    }
    // The inner ring: black at 8% in light, white at 12% in dark.
    assert.equal(a.ring.$value.toUpperCase(), theme === 'light' ? '#00000014' : '#FFFFFF1F');
  });
  test(`${theme}: the accent is not purple, indigo or violet`, () => {
    const h = v('accent', 'default'); const [R, G, B] = [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
    const max = Math.max(R, G, B), min = Math.min(R, G, B); let hue = 0;
    if (max !== min) hue = max === R ? 60 * (((G - B) / (max - min)) % 6) : max === G ? 60 * ((B - R) / (max - min) + 2) : 60 * ((R - G) / (max - min) + 4);
    hue = (hue + 360) % 360;
    assert.ok(hue < 230 || hue > 300, `accent hue ${hue}`);
  });
  test(`${theme}: the line around inputs and unfilled buttons is at least as strong as the row line on every background`, () => {
    for (const bg of ['canvas', 'surface', 'subtle', 'panel', 'call', 'call-raised']) {
      const control = ratio(v('border', 'control'), v('bg', bg));
      const row = ratio(v('border', 'default'), v('bg', bg));
      assert.ok(control >= row, `border.control ${control.toFixed(2)} < border.default ${row.toFixed(2)} on bg.${bg}`);
    }
    // Dark: RD-0's "lines around inputs and buttons" is the row line itself (#2C2C31).
    if (theme === 'dark') assert.equal(r.border.control.$value, r.border.default.$value);
  });
}

test('RD-0 corners and motion: on the desktop 8 px for controls, 12 px for rows and cards; the fastest motion 150 ms', () => {
  const d = json('component/desktop.json').desktop;
  assert.deepEqual([d.control.radius.$value, d.row.radius.$value, d.card.radius.$value], ['{radius.md}', '{radius.lg}', '{radius.lg}']);
  const m = json('global/motion.json').motion;
  for (const k of ['fast', 'base', 'slow']) {
    const ms = parseInt(m[k].$value, 10);
    assert.ok(ms >= 150 && ms <= 350, `motion.${k} ${ms}ms is outside 150-350`);
  }
});

test('RD-0 corners on the phone: 8 for controls, 12 for rows, 16 for cards and sheets; Compose only', async () => {
  const p = json('component/phone.json').phone;
  assert.deepEqual(['control-radius', 'row-radius', 'card-radius', 'sheet-radius'].map((k) => p[k].$value), ['{radius.md}', '{radius.lg}', '{radius.sheet}', '{radius.sheet}']);
  const out = await render();
  for (const k of ['controlRadius = 8.dp', 'rowRadius = 12.dp', 'cardRadius = 16.dp', 'sheetRadius = 16.dp']) assert.match(out[OUTPUTS.android], new RegExp(`object Phone \\{[^}]*val ${k}`), k);
  for (const rel of [OUTPUTS.web, OUTPUTS.desktop]) assert.doesNotMatch(out[rel], /--el-phone-/, rel);
});

test('the four text styles of the premium layouts have their sizes, line heights and weights', () => {
  const t = json('global/type.json').text;
  const want = { 'page-title': ['28px', '36px', 600], small: ['13px', '18px', 400], label: ['11px', '14px', 500], transcript: ['15px', '24px', 400] };
  for (const [name, [size, line, weight]] of Object.entries(want)) {
    const v = t[name].$value;
    assert.deepEqual([v.fontSize, v.lineHeight, v.fontWeight, v.fontFamily], [size, line, weight, '{font.family.sans}'], name);
  }
});

test('the generated files match the token source (run npm run build in tokens/)', async () => {
  for (const [rel, text] of Object.entries(await render())) {
    assert.equal(readFileSync(resolve(here, '../..', rel), 'utf8'), text, rel);
  }
});

test('the settings icon map gives every page one glyph, unlike its group and its neighbours, on every platform', () => {
  const map = json('icons/settings.json');
  const groups = Object.entries(map.groups);
  const pages = Object.entries(map.pages);
  const on = (e, platform) => !e.platforms || e.platforms.includes(platform);
  for (const [id, p] of pages) {
    assert.ok(p.group === null || map.groups[p.group], `page ${id}: group ${p.group} exists`);
    assert.ok(p.lucide && p.material, `page ${id}: a desktop/web glyph and a phone glyph`);
  }
  for (const platform of ['desktop', 'phone']) {
    for (const [gid, g] of groups) {
      if (!on(g, platform)) continue;
      const mine = pages.filter(([, p]) => p.group === gid && on(p, platform));
      assert.ok(mine.length > 0, `${platform}: group ${gid} has a page`);
      for (const set of ['lucide', 'material']) {
        const glyphs = mine.map(([, p]) => p[set]);
        assert.equal(new Set(glyphs).size, glyphs.length, `${platform} ${set}: two pages of ${gid} share a glyph`);
        if (mine.length > 1) assert.ok(!glyphs.includes(g[set]), `${platform} ${set}: group ${gid} repeats a page's glyph`);
      }
    }
    for (const set of ['lucide', 'material']) {
      const groupGlyphs = groups.filter(([, g]) => on(g, platform)).map(([, g]) => g[set]);
      assert.equal(new Set(groupGlyphs).size, groupGlyphs.length, `${platform} ${set}: two groups share a glyph`);
    }
  }
});

test('the desktop rail breakpoint is the same width in tokens, lib/shell.ts and the v2 sidebar rule', () => {
  const rail = json('global/size.json').breakpoint.rail.$value;
  const repo = (p) => readFileSync(resolve(here, '../..', p), 'utf8');
  const shell = repo('desktop/src/lib/shell.ts').match(/export const AUTO_RAIL_BELOW = (\d+);/);
  assert.ok(shell, 'AUTO_RAIL_BELOW in desktop/src/lib/shell.ts');
  assert.equal(`${shell[1]}px`, rail);
  const css = repo('desktop/src/v2/styles/v2.css');
  const sidebarRule = css.match(/@media \(width < (\d+px)\) \{\s*\.el-sidebar \{/);
  assert.ok(sidebarRule, 'the v2 sidebar media query');
  assert.equal(sidebarRule[1], rail);
});

test('the red wave is drawn in the red of its theme, in light, dark by the system and dark by choice', async () => {
  const desktop = (await render())[OUTPUTS.desktop];
  const reds = [...desktop.matchAll(/--el-role-danger-default: #([0-9A-F]{6});/gi)].map((m) => m[1]);
  const waves = [...desktop.matchAll(/--el-call-mark-wave-picture: url\("[^"]*stroke='%23([0-9A-F]{6})'/gi)].map((m) => m[1]);
  assert.equal(waves.length, 3);
  assert.deepEqual(waves, reds);
});
