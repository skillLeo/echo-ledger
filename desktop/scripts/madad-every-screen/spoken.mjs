// What a screen reader says of a page (MC-15): every name in the window's language and in the voice of that language, and never only a sign.
// The window's own words come from one list (tokens/words/call.json), so a word that was left in another language is known exactly.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const { words } = JSON.parse(readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../tokens/words/call.json"), "utf8"));
const LANGS = { en: "English", ar: "Arabic", ur: "Urdu" };
const plain = (text) => text.replace(/[\u200E\u200F\u061C\u202A-\u202E\u2066-\u2069]/g, "").replace(/\s+/g, " ").trim();

/** One of the list's words, with anything in its places; null for one that is hardly more than its places. */
function shape(text) {
  if (!text || !/\p{L}{2}/u.test(text.replace(/\{\w+\}/g, ""))) return null;
  return new RegExp(`^${plain(text).split(/\{\w+\}/).map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")).join(".+")}$`, "u");
}
const LIST = Object.values(words).map((entry) => Object.fromEntries(Object.keys(LANGS).map((lang) => [lang, { text: entry[lang], shape: shape(entry[lang]) }])));

/** The language of the list in which the window says this, when it is not its own; undefined when it is, or when the list does not have it. */
export function otherLanguage(text, lang) {
  const said = plain(text);
  if (LIST.some((entry) => entry[lang].shape?.test(said))) return undefined;
  return Object.keys(LANGS).find((other) => other !== lang && LIST.some((entry) => entry[other].text !== entry[lang].text && entry[other].shape?.test(said)));
}

/** Runs in the page: each name and each of the window's own texts, with the language it is read in. */
const names = () => window.madadMeasures.spoken();

export async function measureSpoken(page, { lang, parts = false }) {
  return (await page.evaluate(names)).flatMap(({ text, sentence, voice, press, own, at, who }) => {
    const found = [];
    const add = (what) => found.push({ what, at, who });
    if (press && !/[\p{L}\p{N}]/u.test(text)) { add(text ? `a screen reader says only the sign "${text}" of a button` : "a screen reader has no name for a button"); return found; }
    const other = own && !parts && otherLanguage(text, lang);
    if (other) add(`${LANGS[other]} in the ${LANGS[lang]} window: "${text}"`);
    // One word or a name is read well enough in any voice; a sentence is not.
    const letters = plain(sentence).split(" ").filter((one) => /\p{L}/u.test(one));
    const arabic = letters.filter((one) => /\p{Script=Arabic}/u.test(one)).length;
    if (letters.length >= 3 && (voice === "en" ? arabic === letters.length : arabic === 0 && letters.filter((one) => /^\p{Ll}/u.test(one)).length >= 2)) add(`"${text}" is read in the ${LANGS[voice] ?? voice} voice`);
    return found;
  });
}
