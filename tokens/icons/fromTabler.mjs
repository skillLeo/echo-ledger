// Refreshes the drawings in tokens/icons/labels.json from one Tabler release's npm tarball, got with
// `npm pack @tabler/icons@<version> --ignore-scripts` (never installed). It checks the tarball's sha512 against the pinned
// one, reads only package.json, LICENSE and tabler-nodes-outline.json from it, and keeps only path data: each value must
// be made of path commands, digits, dots, commas, minus signs, exponents and spaces. Names, groups, search words,
// `directional` and `projects` stay as labels.json has them (they follow the contract, not Tabler).
// Usage: node tokens/icons/fromTabler.mjs <tabler-icons-3.59.0.tgz>, then npm run build in tokens/ for the apps' copies.
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { gunzipSync } from 'node:zlib';

export const PIN = {
  package: '@tabler/icons',
  version: '3.59.0',
  integrity: 'sha512-NKtHK6GgS2Q6ZwG7PuWyW4omrB57EgxfU202OM6SH6HYff176egrf9k990Q9Ccz7FODPfEMMaA+iPqN6jNiM+w==',
};

/** Path data only: SVG path commands, digits, '.', ',', '-', exponents and spaces. */
export const PATH_DATA = /^[MmLlHhVvCcSsQqTtAaZz0-9.,\- e]+$/;

export const LABELS = resolve(dirname(fileURLToPath(import.meta.url)), 'labels.json');

/** The regular files of a tar archive by path (ustar: 512-byte headers, contents padded to 512). */
export function readTar(buffer) {
  const files = new Map();
  for (let at = 0; at + 512 <= buffer.length;) {
    const header = buffer.subarray(at, at + 512);
    if (header.every((b) => b === 0)) break;
    const text = (from, length) => header.subarray(from, from + length).toString('utf8').replace(/\0[\s\S]*$/, '');
    const prefix = text(345, 155);
    const name = (prefix ? `${prefix}/` : '') + text(0, 100);
    const size = parseInt(text(124, 12).trim() || '0', 8);
    const type = text(156, 1);
    if (type === '' || type === '0') files.set(name, buffer.subarray(at + 512, at + 512 + size));
    at += 512 + Math.ceil(size / 512) * 512;
  }
  return files;
}

/** One icon's drawing from Tabler's outline nodes: stroked paths, and the dots drawn filled. */
export function drawingOf(name, nodes) {
  const parts = nodes[name];
  if (!Array.isArray(parts) || !parts.length) throw new Error(`${name}: not in this Tabler release`);
  const paths = [];
  const fills = [];
  for (const part of parts) {
    const [element, attributes] = part;
    const keys = Object.keys(attributes ?? {});
    if (element !== 'path' || keys.some((k) => k !== 'd' && k !== 'fill')) throw new Error(`${name}: only <path d> is kept, found <${element} ${keys.join(' ')}>`);
    if (typeof attributes.d !== 'string' || !PATH_DATA.test(attributes.d)) throw new Error(`${name}: not path data`);
    if (attributes.fill !== undefined && attributes.fill !== 'currentColor') throw new Error(`${name}: fill ${attributes.fill}`);
    (attributes.fill ? fills : paths).push(attributes.d);
  }
  return fills.length ? { paths, fills } : { paths };
}

/** labels.json as written: the header indented, one icon per line, so a change reads as one line per icon. */
export function formatLabels(data) {
  const { groups, ...head } = data;
  const top = JSON.stringify(head, null, 2).slice(0, -2);
  const icon = (i) => `        ${JSON.stringify(i)}`;
  const group = (g) => `    {\n      "name": ${JSON.stringify(g.name)},\n      "icons": [\n${g.icons.map(icon).join(',\n')}\n      ]\n    }`;
  return `${top},\n  "groups": [\n${groups.map(group).join(',\n')}\n  ]\n}\n`;
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const tarball = readFileSync(process.argv[2]);
  const integrity = `sha512-${createHash('sha512').update(tarball).digest('base64')}`;
  if (integrity !== PIN.integrity) throw new Error(`the tarball's ${integrity} is not the pinned ${PIN.integrity}`);
  const files = readTar(gunzipSync(tarball));
  const read = (path) => {
    const file = files.get(`package/${path}`);
    if (!file) throw new Error(`the tarball has no package/${path}`);
    return file.toString('utf8');
  };
  const pkg = JSON.parse(read('package.json'));
  if (pkg.name !== PIN.package || pkg.version !== PIN.version) throw new Error(`the tarball holds ${pkg.name} ${pkg.version}`);
  const nodes = JSON.parse(read('tabler-nodes-outline.json'));
  const data = JSON.parse(readFileSync(LABELS, 'utf8'));
  data.tabler = { ...PIN, licence: read('LICENSE').trim() };
  data.groups = data.groups.map((g) => ({
    name: g.name,
    icons: g.icons.map(({ name, en, ur, directional }) => ({ name, en, ur, ...(directional ? { directional } : {}), ...drawingOf(name, nodes) })),
  }));
  writeFileSync(LABELS, formatLabels(data));
  console.log(`wrote tokens/icons/labels.json: ${data.groups.reduce((n, g) => n + g.icons.length, 0)} icons from ${PIN.package} ${PIN.version}`);
}
