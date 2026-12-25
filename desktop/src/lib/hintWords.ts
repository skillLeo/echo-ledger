import { t } from "../i18n/locale.ts";

/*
 * No number is ever suggested to a speech engine: the server takes every word with a digit out of a name before an engine
 * gets it (KeytermPolicy::forEngines). Where a name is typed, a quiet line says what is listened for. The name is saved as
 * it was typed. The web (HintLine.php) and the phone (HintWords.kt) say the same.
 */

/** A digit of any script (½ and Ⅷ too), a percent sign or a currency sign. */
const NUMBER = "\\p{N}%٪‰％﹪\\p{Sc}";
const LETTER = `\\p{L}\\p{M}'’${NUMBER}`;
/** The word goes with the signs that touch it: "Khalid (2)", "price-5000". */
const NUMBERED = new RegExp(`[^\\s${LETTER}]*[${LETTER}]*[${NUMBER}][${LETTER}]*[^\\s${LETTER}]*`, "gu");
const HAS_NUMBER = new RegExp(`[${NUMBER}]`, "u");
/** A name for an engine has at most this many letters and words. */
const MAX_CHARS = 50;
const MAX_WORDS = 5;

export function carriesNumber(text: string): boolean {
  return HAS_NUMBER.test(text);
}

/** `typed` without its words that carry a number; "" when no word of two letters or more is left. */
export function withoutNumbers(typed: string): string {
  const left = typed.replace(NUMBERED, " ").replace(/[()"“”«»]+/gu, " ").replace(/^[^\p{L}]+|[^\p{L}\p{M}]+$/gu, "").replace(/\s+/gu, " ");
  return /\p{L}[\p{L}\p{M}'’]/u.test(left) ? left : "";
}

/** The quiet line under a name that carries a number; null for any other name. Information, never an error. */
export function hintLine(typed: string): string | null {
  if (!carriesNumber(typed)) return null;
  const name = withoutNumbers(typed);
  if (!name) return t("Numbers are never suggested to the engine. This is saved, but not used for listening.");
  // Too long for every engine: it is not listened for either, but not because of its number.
  if ([...name].length > MAX_CHARS || name.split(" ").length > MAX_WORDS) return null;
  return t("We listen for “:name”. Numbers are never suggested to the engine.", { name });
}
