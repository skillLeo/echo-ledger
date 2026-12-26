// How a project looks in the redesigned Projects (flag projects_v2, PROJECTS_REDESIGN.md, contract 2.0.0-cd "Project
// looks and Overview"): its icon, or its initials on its colour. The server answers `color_token` (never null) and
// `icon`; until it does, the app works out the same default here, so a project looks the same before and after.
import type { ClientFolder } from "../../lib/ipc";
import { COLOR_TOKENS, defaultColorToken, type ColorToken } from "../../lib/projectColours";

export { COLOR_TOKENS, crc32, defaultColorToken, type ColorToken } from "../../lib/projectColours";

/** A project as its looks need it (a panel's row, a card, the page's header). */
export type ProjectLooks = Pick<ClientFolder, "name"> & Partial<Pick<ClientFolder, "avatar" | "icon" | "color_token">>;

/** The project's colour: the server's when it is one of the 8, else the default from its name. */
export function colorOf(project: ProjectLooks): ColorToken {
  const sent = project.color_token;
  return sent && (COLOR_TOKENS as readonly string[]).includes(sent) ? (sent as ColorToken) : defaultColorToken(project.name);
}

/**
 * Whether the server keeps a project's colour and line (contract 2.0.0-cd): its projects come with `color_token`, which
 * a 2.0.0-cd server never leaves out. An older one drops both without a word, so the pages offer neither.
 */
export function serverKeepsLooks(projects: readonly Partial<Pick<ClientFolder, "color_token">>[] | null | undefined): boolean {
  return !!projects?.some((p) => typeof p.color_token === "string");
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
  const written = project.name.trim().split(/\s+/).filter(Boolean);
  // "Ali & Sons" is AS: a sign is no letter. A name of signs alone keeps them.
  const spoken = written.map((word) => word.replace(/^[^\p{L}\p{N}]+/u, "")).filter(Boolean);
  const words = spoken.length ? spoken : written;
  if (!words.length) return "";
  const picked = words.length > 1 ? [letters(words[0])[0], letters(words[1])[0]] : letters(words[0]).slice(0, 2);
  return picked.join("").toLocaleUpperCase();
}
