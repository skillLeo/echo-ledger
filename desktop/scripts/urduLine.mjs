// Writes our Urdu font files: two that say where words stand in their line, and one number of the Nastaliq itself.
// Where words stand, a Mac's web view reads from a font file alone: ascent-override and descent-override in the css
// change nothing there (Chromium and WebKit's own test browser follow them), so the heights stand in the files.
//
// src/assets/fonts/noto-nastaliq-urdu-arabic.woff2, the Nastaliq as Google gives it: one number in it is wrong, how much
// wider a ھ before a last ی gets in bold (834, its sisters 45), and in bold it tore پڑھی, سیدھی and رھی in two.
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
import { fileURLToPath } from "node:url";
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
/** The ھ before a last ی: its number in the file, what it gains in width from thin to bold, and what it should. */
const HEH = 482, TORN = 834, WHOLE = 45;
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

/** "EL Urdu Line" as a font file. */
function lineFace() {
  const tags = Object.keys(tables), pieces = tags.map((tag) => padded(tables[tag]));
  let at = 12 + 16 * tags.length;
  const rows = tags.map((tag, k) => { const row = Buffer.concat([Buffer.from(tag), u32(sum(pieces[k]), at, tables[tag].length)]); at += pieces[k].length; return row; });
  const font = Buffer.concat([u32(0x10000), u16(tags.length, 128, 3, tags.length * 16 - 128), ...rows, ...pieces]);
  const head = 12 + 16 * tags.length + pieces.slice(0, tags.indexOf("head")).reduce((all, piece) => all + piece.length, 0);
  font.writeUInt32BE((0xb1b0afba - sum(font)) >>> 0, head + 8);
  return font;
}

/** The tables of a font file, by name: a plain one's, or a woff2's (one after the other in one compressed piece). */
export function tablesOf(file) {
  const found = {};
  if (file.toString("latin1", 0, 4) !== "wOF2") {
    for (let k = 0; k < file.readUInt16BE(4); k++) {
      const row = 12 + 16 * k, start = file.readUInt32BE(row + 8);
      found[file.toString("latin1", row, row + 4)] = file.subarray(start, start + file.readUInt32BE(row + 12));
    }
    return found;
  }
  const { data, places } = unpacked(file);
  for (const [tag, { start, length }] of Object.entries(places)) found[tag] = data.subarray(start, start + length);
  return found;
}

/** How far a face's line reaches above and below the baseline, in parts of the letter's size, by all three of its tables' ways of saying it. */
export function lineOf(file) {
  const { head, hhea, "OS/2": os2 } = tablesOf(file), em = head.readUInt16BE(18);
  return {
    up: [hhea.readInt16BE(4), os2.readInt16BE(68), os2.readUInt16BE(74)].map((n) => n / em),
    down: [-hhea.readInt16BE(6), -os2.readInt16BE(70), os2.readUInt16BE(76)].map((n) => n / em),
    gap: [hhea.readInt16BE(8), os2.readInt16BE(72)].map((n) => n / em),
  };
}

/** A woff2's one piece, unpacked, and where in it each table lies. */
function unpacked(file) {
  const count = file.readUInt16BE(12), KNOWN = ["cmap", "head", "hhea", "hmtx", "maxp", "name", "OS/2"];
  let at = 48, inside = 0;
  const number = () => { let all = 0, byte; do { byte = file[at++]; all = all * 128 + (byte & 127); } while (byte & 128); return all; };
  const places = {};
  for (let k = 0; k < count; k++) {
    const flags = file[at++], id = flags & 63, version = flags >> 6;
    const tag = id === 63 ? file.toString("latin1", at, (at += 4)) : KNOWN[id] ?? id;
    const plain = number(), changed = id === 10 || id === 11 ? version === 0 : version !== 0;
    places[tag] = { start: inside, length: changed ? number() : plain };
    inside += places[tag].length;
  }
  const data = brotliDecompressSync(file.subarray(at, at + file.readUInt32BE(20)));
  if (data.length !== inside) throw new Error(`the tables are ${inside} bytes, the file holds ${data.length}`);
  return { data, places, at };
}

/** Where the table that says how much wider a letter gets in bold keeps this letter's number. */
function gainAt(table, letter) {
  const store = table.readUInt32BE(4), rows = store + table.readUInt32BE(store + 8);
  if (table.readUInt16BE(store + 6) !== 1 || table.readUInt16BE(rows + 2) !== 1 || table.readUInt16BE(rows + 4) !== 1) throw new Error("not one number for each letter");
  return rows + 8 + 2 * letter;
}

/** How much wider each letter gets from thin to bold, in parts of its size. */
export function gainsOf(file) {
  const { HVAR: table, head, maxp } = tablesOf(file);
  return Array.from({ length: maxp.readUInt16BE(4) }, (_, letter) => table.readInt16BE(gainAt(table, letter)) / head.readUInt16BE(18));
}

/** The Nastaliq's file with the ھ as wide in bold as its sisters. A file that is right already stays as it is. */
function whole(file) {
  const { data, places, at } = unpacked(file), { start, length } = places.HVAR;
  const place = start + gainAt(data.subarray(start, start + length), HEH), gain = data.readInt16BE(place);
  if (gain === WHOLE) return file;
  if (gain !== TORN) throw new Error(`letter ${HEH} gains ${gain}: another file, look at پڑھی in bold`);
  data.writeInt16BE(WHOLE, place);
  return packed(file, data, at);
}

/** The Nastaliq's file with other heights, and nothing else changed. */
function withLine(file, up, down) {
  const { data, places, at } = unpacked(file), hhea = places.hhea.start, os2 = places["OS/2"].start;
  for (const [place, value] of [[hhea + 4, up], [hhea + 6, -down], [hhea + 8, 0], [os2 + 68, up], [os2 + 70, -down], [os2 + 72, 0]]) data.writeInt16BE(value, place);
  data.writeUInt16BE(up, os2 + 74);
  data.writeUInt16BE(down, os2 + 76);
  return packed(file, data, at);
}

/** A woff2 again, from its changed piece. */
function packed(file, data, at) {
  const piece = brotliCompressSync(data, { params: { [constants.BROTLI_PARAM_MODE]: constants.BROTLI_MODE_FONT, [constants.BROTLI_PARAM_QUALITY]: 11, [constants.BROTLI_PARAM_LGWIN]: 24, [constants.BROTLI_PARAM_SIZE_HINT]: data.length } });
  const out = Buffer.concat([file.subarray(0, at), piece, Buffer.alloc((4 - ((at + piece.length) % 4)) % 4)]);
  out.writeUInt32BE(out.length, 8);
  out.writeUInt32BE(piece.length, 20);
  // Neither notes nor private data follow in our file.
  if (file.readUInt32BE(28) || file.readUInt32BE(40)) throw new Error("the file has more after its tables");
  return out;
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
  const fonts = new URL("../src/assets/fonts/", import.meta.url);
  const nastaliq = whole(readFileSync(new URL("noto-nastaliq-urdu-arabic.woff2", fonts)));
  for (const [name, file] of [["noto-nastaliq-urdu-arabic.woff2", nastaliq], ["noto-nastaliq-urdu-field.woff2", withLine(nastaliq, FIELD_UP, FIELD_DOWN)], ["urdu-line.ttf", lineFace()]]) {
    writeFileSync(new URL(name, fonts), file);
    console.log(`${name}: ${file.length} bytes`);
  }
}
