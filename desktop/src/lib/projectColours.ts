// A project's colour as the server keeps it (contract 2.0.0-cd "Project looks and Overview"): one of 8 names, the
// labels' presets of the same name (lib/dataColours), each drawn as stored with the labels' shades for both themes.
import type { DataColour } from "./dataColours";

/** The 8 colours a project can have, in the contract's order. */
export const COLOR_TOKENS = ["teal", "blue", "indigo", "purple", "pink", "red", "amber", "green"] as const satisfies readonly DataColour[];
export type ColorToken = (typeof COLOR_TOKENS)[number];

let table: Uint32Array | null = null;
/** CRC-32 (IEEE, as PHP's crc32 and zlib's) of some bytes. */
export function crc32(bytes: Uint8Array): number {
  if (!table) {
    table = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
      let c = n;
      for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
      table[n] = c >>> 0;
    }
  }
  let crc = 0xffffffff;
  for (const b of bytes) crc = table[(crc ^ b) & 0xff] ^ (crc >>> 8);
  return (crc ^ 0xffffffff) >>> 0;
}

/** The colour a project with none chosen has: its name's (trimmed, lower case, UTF-8) CRC-32 modulo 8 in the list. */
export function defaultColorToken(name: string): ColorToken {
  return COLOR_TOKENS[crc32(new TextEncoder().encode(name.trim().toLowerCase())) % COLOR_TOKENS.length];
}
