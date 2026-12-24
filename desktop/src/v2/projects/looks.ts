// How a project looks in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN.md, contract 2.0.0-cd "Project
// looks and Overview"): its icon, or its initials on its colour. The server answers `color_token` (never null) and
// `icon`; until it does, the app works out the same default here, so a project looks the same before and after.
import type { ClientFolder } from "../../lib/ipc";

/** The 8 colours a project can have, in the contract's order. */
export const COLOR_TOKENS = ["teal", "blue", "indigo", "purple", "pink", "red", "amber", "green"] as const;
export type ColorToken = (typeof COLOR_TOKENS)[number];

/** A project as its looks need it (a panel's row, a card, the page's header). */
export type ProjectLooks = Pick<ClientFolder, "name"> & Partial<Pick<ClientFolder, "avatar" | "icon" | "color_token">>;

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

/** The project's colour: the server's when it is one of the 8, else the default from its name. */
export function colorOf(project: ProjectLooks): ColorToken {
  const sent = project.color_token;
  return sent && (COLOR_TOKENS as readonly string[]).includes(sent) ? (sent as ColorToken) : defaultColorToken(project.name);
}

/** The letters as a reader sees them (an accented or Urdu letter with its marks is one). */
function letters(text: string): string[] {
  const Segmenter = (Intl as { Segmenter?: new (locale?: string, options?: { granularity: "grapheme" }) => { segment: (s: string) => Iterable<{ segment: string }> } }).Segmenter;
  return Segmenter ? Array.from(new Segmenter(undefined, { granularity: "grapheme" }).segment(text), (s) => s.segment) : Array.from(text);
}

/**
 * The project's initials while it has no icon: its `avatar` when set, else the first letter of each of the first two
 * words of its name, in upper case (one word: its first two letters). "Acme Holdings" → "AH", "Acme" → "AC".
 */
export function initialsOf(project: Pick<ProjectLooks, "name" | "avatar">): string {
  const own = project.avatar?.trim();
  if (own) return own;
  const words = project.name.trim().split(/\s+/).filter(Boolean);
  if (!words.length) return "";
  const picked = words.length > 1 ? [letters(words[0])[0], letters(words[1])[0]] : letters(words[0]).slice(0, 2);
  return picked.join("").toLocaleUpperCase();
}
