// The core's own words in the window's language (D-252): the menu bar icon's menu, the Dock's, Windows' Jump List and
// the notifications the core sends are written in English in the core, which says each one in the language the window
// sends (words.rs). coreWords.json lists those English lines; the window puts each through its catalogue and sends them
// whenever its language changes, none in English. The core keeps them, so the next start speaks the language at once.
import { useEffect } from "react";
import CORE_WORDS from "../i18n/coreWords.json";
import { api, type CoreSentence } from "./ipc";
import { PDI, RLI, isolate, language, t, type Lang } from "../i18n";

/** The English lines the core says in the window's language (src-tauri/src/words.rs reads the same file). */
export const CORE_LINES: readonly string[] = CORE_WORDS;

/** Each line in `lang` (pure but for the catalogue): none in English, the core's own English then. */
export function coreWordLines(lang: Lang): Record<string, string> {
  if (lang === "en") return {};
  return Object.fromEntries(CORE_LINES.map((line) => [line, t(line)]));
}

/**
 * Sends the core its lines in the window's language once that is decided (useFollowLanguage: null before), and again
 * whenever it changes. Never before: a window starts in English until it knows, and the core would take that English
 * for a choice, keep it over the language it had, and start in English next time.
 */
export function useCoreWords(decided: Lang | null): void {
  useEffect(() => {
    if (decided === null) return;
    void api.coreWordsSet(decided, coreWordLines(decided)).catch(() => undefined);
  }, [decided]);
}

/** The main window's leaf that keeps the core's words in its language; it draws nothing. */
export function CoreWords({ decided }: { decided: Lang | null }): null {
  useCoreWords(decided);
  return null;
}

/**
 * A list in the window's language: each item through the catalogue, joined as the language joins one; "none" empty.
 * In Urdu each item sits in its own isolate and the list in a right-to-left one, so the first item is on the right:
 * one left-to-right run of Latin names ("Zoom, Google Meet") would put Zoom on the left.
 */
function listIn(items: readonly string[]): string {
  if (items.length === 0) return t("none");
  if (language() !== "ur") return items.map((item) => t(item)).join(", ");
  return `${RLI}${items.map((item) => isolate(t(item))).join("، ")}${PDI}`;
}

/**
 * A line the core sends the window (the Ready check's, the Mac check's) in the window's language (D-295): a line with
 * values through the catalogue with its values filled in, each isolated in a right-to-left language as t() does; a
 * fixed line through the catalogue as it is. The English stays the core's, for what is copied.
 */
export function coreLine(detail: string, sentence?: CoreSentence | null): string {
  if (!sentence) return t(detail);
  const values = Object.fromEntries(Object.entries(sentence.values).map(([name, value]) => [name, Array.isArray(value) ? listIn(value) : value]));
  return t(sentence.line, values);
}
