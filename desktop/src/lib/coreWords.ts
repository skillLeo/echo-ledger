// The core's own words in the window's language (D-252): the menu bar icon's menu, the Dock's, Windows' Jump List and
// the notifications the core sends are written in English in the core, which says each one in the language the window
// sends (words.rs). coreWords.json lists those English lines; the window puts each through its catalogue and sends them
// whenever its language changes, none in English. The core keeps them, so the next start speaks the language at once.
import { useEffect } from "react";
import CORE_WORDS from "../i18n/coreWords.json";
import { api } from "./ipc";
import { t, type Lang } from "../i18n";

/** The English lines the core says in the window's language (src-tauri/src/words.rs reads the same file). */
export const CORE_LINES: readonly string[] = CORE_WORDS;

/** Lines the core says where the catalogue has a word of its own for the place (i18n/context.ts): the small after-call
 * card's notification says Undo as the card does. */
const IN_PLACE: Readonly<Record<string, string>> = { Undo: "call_choice_context.undo" };

/** Each line in `lang` (pure but for the catalogue): none in English, the core's own English then. */
export function coreWordLines(lang: Lang): Record<string, string> {
  if (lang === "en") return {};
  return Object.fromEntries(CORE_LINES.map((line) => [line, t(IN_PLACE[line] ?? line)]));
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
