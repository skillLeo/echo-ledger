// Writes the two font files that say where Urdu words stand in their line. A Mac's web view reads that from a font file
// alone: ascent-override and descent-override in the css change nothing there (Chromium and WebKit's own test browser
// follow them), so the heights stand in the files.
//
// src/assets/fonts/urdu-line.ttf, "EL Urdu Line": a face without a letter. In a line of a fixed height the engines put
// the words where the face of the SPACE has its baseline, and our Nastaliq has no space (its unicode-range leaves Latin
// words, digits and spaces to the sans face), so that was the computer's own face: Nastaliq, far taller, stood 4 px too
// high at 16 px, over the top edge of buttons and pills. Where a line is Urdu the space asks this face first (v2.css:
// unicode-range U+0020). It has no space either: the gap between two words stays the sans face's.
//
// src/assets/fonts/noto-nastaliq-urdu-field.woff2, "Noto Nastaliq Urdu Field": our Nastaliq itself, not one letter
// changed, with the line a text field needs. A field cuts its words at their own line, so that line holds the tallest
// and the deepest stroke, with the middle of the words in its middle.
//
//   node scripts/urduLine.mjs
import { readFileSync, writeFileSync } from "node:fs";
import { brotliCompressSync, brotliDecompressSync, constants } from "node:zlib";

/**
 * In thousandths of the letter's size: the line of noto-nastaliq-urdu-arabic.woff2 (1904 up, 596 down) with 29 of them
 * moved below. At 16 px that is 30 up and 10 down, whole pixels, so an engine that rounds puts the words where one that
 * does not puts them. It is also the middle of what our labels need: a word with a long stroke (24 to 30 px up, 5 down)
 * and one without (19 up, 6 down) both have about the same room above and below.
 */
const EM = 1000, UP = 1875, DOWN = 625;
/** The field's: at 16 px 36 up and 18 down (a word that starts with a long stroke reaches 35 up, a deep one 11 down). */
const FIELD_UP = 2250, FIELD_DOWN = 1125;
/** The sans face's: half of its x-height is the middle an icon in a line stands on, and a link's line hangs under it. */
const X = 520, CAP = 705, UNDERLINE = [-151, 59];
/** The three dots of words cut short: without them here the engines write three full stops. The sans face draws them. */
const SIGN = 0x2026;

const u8 = (...n) => Buffer.from(n);
const u16 = (...n) => Buffer.concat(n.map((one) => u8((one >> 8) & 255, one & 255)));
const u32 = (...n) => Buffer.concat(n.map((one) => u16(one >>> 16, one & 0xffff)));

/** One sign, on glyph 1, and the format's own end. */
function cmap() {
  const table = Buffer.concat([u16(4, 4, 1, 0), u16(SIGN, 0xffff), u16(0), u16(SIGN, 0xffff), u16((1 - SIGN) & 0xffff, 1), u16(0, 0)]);
  return Buffer.concat([u16(0, 1, 3, 1), u32(12), u16(4, table.length + 6, 0), table]);
}

function name() {
  const texts = [[1, "Urdu Line"], [2, "Regular"], [3, "Urdu Line 1.0"], [4, "Urdu Line"], [5, "Version 1.0"], [6, "UrduLine-Regular"]];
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
  "OS/2": Buffer.concat([u16(4, 0, 400, 5, 0, 650, 600, 0, 75, 650, 600, 0, 350, 50, 300, 0), Buffer.alloc(10), u32(0x80000000, 0, 0, 0), Buffer.from("ECHO"), u16(0x40, SIGN, SIGN, UP, -DOWN, 0, UP, DOWN), u32(1, 0), u16(X, CAP, 0, 0x20, 0)]),
  cmap: cmap(),
  // One byte, though no glyph has an outline: Windows and Chromium take no empty table.
  glyf: u8(0),
  head: Buffer.concat([u32(0x10000, 0x10000, 0, 0x5f0f3cf5), u16(3, EM), Buffer.alloc(16), u16(0, 0, 0, 0, 0, 8, 2, 0, 0)]),
  hhea: Buffer.concat([u32(0x10000), u16(UP, -DOWN, 0, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 1)]),
  hmtx: u16(0, 0, 0),
  loca: u16(0, 0, 0),
  maxp: Buffer.concat([u32(0x10000), u16(2, 0, 0, 0, 0, 1, 0, 0, 0, 0, 0, 0, 0, 0)]),
  name: name(),
  post: Buffer.concat([u32(0x30000, 0), u16(...UNDERLINE), u32(0, 0, 0, 0, 0)]),
};

const padded = (table) => Buffer.concat([table, Buffer.alloc((4 - (table.length % 4)) % 4)]);
const sum = (bytes) => { let all = 0; for (let at = 0; at < bytes.length; at += 4) all = (all + bytes.readUInt32BE(at)) >>> 0; return all; };
const tags = Object.keys(tables), pieces = tags.map((tag) => padded(tables[tag]));
let at = 12 + 16 * tags.length;
const rows = tags.map((tag, k) => { const row = Buffer.concat([Buffer.from(tag), u32(sum(pieces[k]), at, tables[tag].length)]); at += pieces[k].length; return row; });
const font = Buffer.concat([u32(0x10000), u16(tags.length, 128, 3, tags.length * 16 - 128), ...rows, ...pieces]);
const head = 12 + 16 * tags.length + pieces.slice(0, tags.indexOf("head")).reduce((all, piece) => all + piece.length, 0);
font.writeUInt32BE((0xb1b0afba - sum(font)) >>> 0, head + 8);
writeFileSync(new URL("../src/assets/fonts/urdu-line.ttf", import.meta.url), font);
console.log(`urdu-line.ttf: ${font.length} bytes`);

/** The Nastaliq's file with other heights: its tables lie one after the other in one compressed piece. */
function withLine(file, up, down) {
  const count = file.readUInt16BE(12), KNOWN = ["cmap", "head", "hhea", "hmtx", "maxp", "name", "OS/2"];
  let at = 48, inside = 0;
  const number = () => { let all = 0, byte; do { byte = file[at++]; all = all * 128 + (byte & 127); } while (byte & 128); return all; };
  const places = {};
  for (let k = 0; k < count; k++) {
    const flags = file[at++], id = flags & 63, version = flags >> 6;
    const tag = id === 63 ? file.toString("latin1", at, (at += 4)) : KNOWN[id] ?? id;
    const plain = number(), changed = id === 10 || id === 11 ? version === 0 : version !== 0;
    places[tag] = inside;
    inside += changed ? number() : plain;
  }
  const size = file.readUInt32BE(20), data = brotliDecompressSync(file.subarray(at, at + size));
  if (data.length !== inside) throw new Error(`the tables are ${inside} bytes, the file holds ${data.length}`);
  const { hhea, "OS/2": os2 } = places;
  for (const [place, value] of [[hhea + 4, up], [hhea + 6, -down], [hhea + 8, 0], [os2 + 68, up], [os2 + 70, -down], [os2 + 72, 0]]) data.writeInt16BE(value, place);
  data.writeUInt16BE(up, os2 + 74);
  data.writeUInt16BE(down, os2 + 76);
  const packed = brotliCompressSync(data, { params: { [constants.BROTLI_PARAM_MODE]: constants.BROTLI_MODE_FONT, [constants.BROTLI_PARAM_QUALITY]: 11, [constants.BROTLI_PARAM_LGWIN]: 24, [constants.BROTLI_PARAM_SIZE_HINT]: data.length } });
  const out = Buffer.concat([file.subarray(0, at), packed, Buffer.alloc((4 - ((at + packed.length) % 4)) % 4)]);
  out.writeUInt32BE(out.length, 8);
  out.writeUInt32BE(packed.length, 20);
  // Neither notes nor private data follow in our file.
  if (file.readUInt32BE(28) || file.readUInt32BE(40)) throw new Error("the file has more after its tables");
  return out;
}
const fonts = new URL("../src/assets/fonts/", import.meta.url);
const field = withLine(readFileSync(new URL("noto-nastaliq-urdu-arabic.woff2", fonts)), FIELD_UP, FIELD_DOWN);
writeFileSync(new URL("noto-nastaliq-urdu-field.woff2", fonts), field);
console.log(`noto-nastaliq-urdu-field.woff2: ${field.length} bytes`);
