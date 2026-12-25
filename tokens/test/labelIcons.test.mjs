// Guards for the shared label and project icons (icons/labels.json): drawings from the pinned Tabler release with its
// licence, nothing but path data, the contract's names, groups and words, the projects' 30, and which icons mirror in
// right to left.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { PIN, PATH_DATA, LABELS, drawingOf, formatLabels } from '../icons/fromTabler.mjs';

const here = dirname(fileURLToPath(import.meta.url));
const repo = resolve(here, '../..');
const text = readFileSync(LABELS, 'utf8');
const data = JSON.parse(text);
const icons = data.groups.flatMap((g) => g.icons);
const byName = new Map(icons.map((i) => [i.name, i]));

/** The contract's "Icons and colours" icon tables as groups of { name, en, ur }, or null while docs/API.md has none. */
function contractIcons(md) {
  const start = md.indexOf('### Icons and colours');
  if (start < 0) return null;
  const end = md.indexOf('\n### ', start + 4);
  const groups = [];
  for (const line of md.slice(start, end < 0 ? undefined : end).split('\n')) {
    const g = line.match(/^\*\*([^*]+)\*\*\s*$/);
    if (g && !/^(Colours|Icons)/.test(g[1])) { groups.push({ name: g[1], icons: [] }); continue; }
    const row = line.match(/^\| `([a-z0-9-]+)` \| ([^|]+) \| ([^|]+) \|$/);
    if (row && groups.length) groups.at(-1).icons.push({ name: row[1], en: row[2].trim().split(/,\s*/), ur: row[3].trim().split(/،\s*/) });
  }
  return groups;
}
const api = readFileSync(resolve(repo, 'docs/API.md'), 'utf8');

test('the drawings come from the pinned Tabler release, with its MIT notice as the tarball has it', () => {
  assert.deepEqual({ package: data.tabler.package, version: data.tabler.version, integrity: data.tabler.integrity }, PIN);
  assert.match(data.tabler.licence, /^MIT License\n\nCopyright \(c\) 2020-2026 Paweł Kuna\n\nPermission is hereby granted, free of charge,/);
  assert.match(data.tabler.licence, /THE SOFTWARE IS PROVIDED "AS IS"/);
});

test('each icon holds its words and path data only, every name once', () => {
  assert.equal(icons.length, 201);
  assert.equal(byName.size, icons.length);
  for (const icon of icons) {
    for (const key of Object.keys(icon)) assert.ok(['name', 'en', 'ur', 'directional', 'paths', 'fills'].includes(key), `${icon.name}: ${key}`);
    assert.match(icon.name, /^[a-z0-9]+(-[a-z0-9]+)*$/);
    assert.ok(icon.en.length && icon.ur.length, icon.name);
    assert.ok(Array.isArray(icon.paths) && icon.paths.length, `${icon.name}: no drawing`);
    for (const d of [...icon.paths, ...(icon.fills ?? [])]) assert.match(d, PATH_DATA, icon.name);
    if ('directional' in icon) assert.equal(icon.directional, true, icon.name);
  }
});

test('names, groups and words are the contract\'s (docs/API.md "Icons and colours")', (t) => {
  const contract = contractIcons(api);
  if (!contract) return t.skip('docs/API.md has no "Icons and colours" yet: contract 2.0.0-ce lands with the labels server');
  assert.deepEqual(data.groups.map((g) => ({ name: g.name, icons: g.icons.map(({ name, en, ur }) => ({ name, en, ur })) })), contract);
});

test('the server\'s copy (web/resources/data/icons.json) has the same groups, names and words, so neither drifts', (t) => {
  // Like the user guide's copy: only web/ is deployed, so the server keeps its own copy of the list; it holds no drawings.
  const file = resolve(repo, 'web/resources/data/icons.json');
  if (!existsSync(file)) return t.skip('web/resources/data/icons.json lands with the labels server (2.0.0-ce)');
  const words = (groups) => groups.map((g) => ({ name: g.name, icons: g.icons.map(({ name, en, ur }) => ({ name, en, ur })) }));
  assert.deepEqual(words(JSON.parse(readFileSync(file, 'utf8')).groups), words(data.groups));
});

test('projects take 30 of them: the core\'s list, in the contract\'s order', () => {
  assert.equal(data.projects.length, 30);
  for (const name of data.projects) assert.ok(byName.has(name), name);
  const core = readFileSync(resolve(repo, 'desktop/src-tauri/src/commands.rs'), 'utf8').match(/PROJECT_ICONS: \[&str; 30\] = \[([\s\S]*?)\];/)[1];
  assert.deepEqual([...core.matchAll(/"([a-z0-9-]+)"/g)].map((m) => m[1]), data.projects);
  const documented = api.match(/\*\*The icons\*\* \(Tabler names\): ([^.]+)\./);
  if (documented) assert.deepEqual([...documented[1].matchAll(/`([a-z0-9-]+)`/g)].map((m) => m[1]), data.projects);
});

test('only icons that point along the reading direction mirror in right to left', () => {
  // Arrows and replies, sending, a call's way, chat bubbles, lines of text, a chart over time, a person running, and the
  // question mark (Urdu's ؟ is mirrored), as the app's own icons do (desktop icons.ts MIRRORED_IN_RTL: send, chat, help).
  const mirrored = ['arrow-back-up', 'send', 'phone-incoming', 'phone-outgoing', 'message', 'messages', 'message-circle', 'notes', 'file-text',
    'file-description', 'clipboard-list', 'checklist', 'chart-line', 'run', 'question-mark', 'user-question'];
  assert.deepEqual(icons.filter((i) => i.directional).map((i) => i.name).sort(), [...mirrored].sort());
  // Never: clocks turn the same way everywhere, circular arrows go round, logos and objects keep their drawing.
  for (const name of ['clock', 'clock-hour-4', 'alarm', 'stopwatch', 'history', 'rotate', 'repeat', 'hourglass', 'brand-whatsapp', 'brand-zoom', 'car', 'truck', 'plane', 'phone', 'circle-check']) {
    assert.ok(byName.has(name), name);
    assert.ok(!byName.get(name).directional, name);
  }
});

test('labels.json is as fromTabler.mjs writes it (one icon per line)', () => {
  assert.equal(formatLabels(data), text);
});

test('fromTabler keeps only <path d>, path data, and dots filled in the current colour', () => {
  const nodes = {
    ok: [['path', { d: 'M9 15l6 -6' }], ['path', { d: 'M9 9.5a.5 .5 0 1 0 1 0', fill: 'currentColor' }]],
    circle: [['circle', { cx: '12', cy: '12', r: '9' }]],
    script: [['path', { d: 'M0 0', onload: 'x' }]],
    words: [['path', { d: 'url(#x)' }]],
    painted: [['path', { d: 'M1 1', fill: 'red' }]],
  };
  assert.deepEqual(drawingOf('ok', nodes), { paths: ['M9 15l6 -6'], fills: ['M9 9.5a.5 .5 0 1 0 1 0'] });
  for (const name of ['circle', 'script', 'words', 'painted', 'missing']) assert.throws(() => drawingOf(name, nodes), undefined, name);
});
