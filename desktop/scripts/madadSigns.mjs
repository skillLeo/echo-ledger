// Writes src/assets/fonts/madad-signs.ttf: a face that has nothing but the signs nobody sees. They turn the direction of a word
// (the call window puts them around every value in Arabic and Urdu, speech engines write them too), join or part two letters, or
// do nothing. None of the app's other faces has them all, and a browser that has to look for one stands still.
//
//   node scripts/madadSigns.mjs
import { writeFileSync } from "node:fs";

/** The same signs stand in the face's unicode-range in src/madad/captions.css; faces.test.ts there compares them. */
const SIGNS = [0xad, 0x61c, 0x200b, 0x200c, 0x200d, 0x200e, 0x200f, 0x202a, 0x202b, 0x202c, 0x202d, 0x202e, ...Array.from({ length: 16 }, (_, k) => 0x2060 + k), 0xfeff];
/** Inter's height, so a line never becomes higher because of a sign in it. */
const EM = 1000, UP = 969, DOWN = -242;

const u8 = (...n) => Buffer.from(n);
const u16 = (...n) => Buffer.concat(n.map((one) => u8((one >> 8) & 255, one & 255)));
const u32 = (...n) => Buffer.concat(n.map((one) => u16(one >>> 16, one & 0xffff)));

/** Every sign is a piece of its own and leads to glyph 1. The last piece is the format's own end. */
function cmap() {
  const count = SIGNS.length + 1, two = 2 ** Math.floor(Math.log2(count));
  const body = [u16(count * 2, two * 2, Math.log2(two), (count - two) * 2), u16(...SIGNS, 0xffff), u16(0), u16(...SIGNS, 0xffff), u16(...SIGNS.map((sign) => (1 - sign) & 0xffff), 1), u16(...SIGNS.map(() => 0), 0)];
  const table = Buffer.concat(body);
  return Buffer.concat([u16(0, 1, 3, 1), u32(12), u16(4, table.length + 6, 0), table]);
}

function name() {
  const texts = [[1, "Caption Signs"], [2, "Regular"], [3, "Caption Signs 1.0"], [4, "Caption Signs"], [5, "Version 1.0"], [6, "CaptionSigns-Regular"]];
  const rows = [], words = [];
  let at = 0;
  for (const [id, text] of texts) {
    const word = u16(...[...text].map((c) => c.charCodeAt(0)));
    rows.push(u16(3, 1, 0x409, id, word.length, at));
    words.push(word);
    at += word.length;
  }
  return Buffer.concat([u16(0, texts.length, 6 + 12 * texts.length), ...rows, ...words]);
}

const tables = {
  "OS/2": Buffer.concat([u16(4, 0, 400, 5, 0, 650, 600, 0, 75, 650, 600, 0, 350, 50, 300, 0), Buffer.alloc(10), u32(0x80000000, 0, 0, 0), Buffer.from("ECHO"), u16(0x40, SIGNS[0], SIGNS.at(-1), UP, DOWN, 0, UP, -DOWN), u32(1, 0), u16(0, 0, 0, 0x20, 0)]),
  cmap: cmap(),
  // One byte, though no glyph has an outline: Windows and Chromium take no empty table.
  glyf: u8(0),
  head: Buffer.concat([u32(0x10000, 0x10000, 0, 0x5f0f3cf5), u16(3, EM), Buffer.alloc(16), u16(0, 0, 0, 0, 0, 8, 2, 0, 0)]),
  hhea: Buffer.concat([u32(0x10000), u16(UP, DOWN, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 1)]),
  hmtx: u16(0, 0, 0),
  loca: u16(0, 0, 0),
  maxp: Buffer.concat([u32(0x10000), u16(2, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0)]),
  name: name(),
  post: u32(0x30000, 0, 0, 0, 0, 0, 0, 0),
};

const padded = (table) => Buffer.concat([table, Buffer.alloc((4 - (table.length % 4)) % 4)]);
const sum = (bytes) => { let all = 0; for (let at = 0; at < bytes.length; at += 4) all = (all + bytes.readUInt32BE(at)) >>> 0; return all; };
const tags = Object.keys(tables), pieces = tags.map((tag) => padded(tables[tag]));
let at = 12 + 16 * tags.length;
const rows = tags.map((tag, k) => { const row = Buffer.concat([Buffer.from(tag), u32(sum(pieces[k]), at, tables[tag].length)]); at += pieces[k].length; return row; });
const font = Buffer.concat([u32(0x10000), u16(tags.length, 128, 3, tags.length * 16 - 128), ...rows, ...pieces]);
const head = 12 + 16 * tags.length + pieces.slice(0, tags.indexOf("head")).reduce((all, piece) => all + piece.length, 0);
font.writeUInt32BE((0xb1b0afba - sum(font)) >>> 0, head + 8);
writeFileSync(new URL("../src/assets/fonts/madad-signs.ttf", import.meta.url), font);
console.log(`madad-signs.ttf: ${SIGNS.length} signs, ${font.length} bytes`);
