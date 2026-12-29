// "Ask again": the ready sentence with which our user asks the other side for what stays unclear, in the language they speak. It is put
// together from the fixed texts in tokens/words/ask_again.json (its cases are the test here and on the phone), so no word in it is
// written by an AI, and every value in it was heard by an ear. It is only shown and copied: nothing here sends or says anything.
import file from "../../../../tokens/words/ask_again.json";
import { alikeDigits } from "../cards/readings";
import { valueText } from "../cards/valueText";
import type { CallState, CardValue, Fact, FactState } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import type { WindowLang } from "../words";

export interface AskThem {
  lang: WindowLang;
  text: string;
  /** What it says, in our user's own language. Missing when that is theirs too. */
  meaning?: { lang: WindowLang; text: string };
}

type Heard = Fact["readings"][number];
const LANGS: readonly WindowLang[] = ["en", "ar", "ur"];
const fill = (text: string, a: string, b: string) => text.replace(/\{([ab])\}/g, (_, place) => (place === "a" ? a : b));

/** The two values that were heard, when there are exactly two. A value that an ear did not hear is no word to say, but of a lost "not"
 *  both are: "can" and "can't". */
function pairOf({ kind, readings }: Fact): [Heard, Heard] | undefined {
  const heard = new Map(readings.filter(({ value, text, ears }) => ears > 0 && text.trim() !== "" && (value !== null || kind === "not")).map((one) => [one.text.trim(), one]));
  const [a, b, more] = heard.values();
  return a && b && !more ? [a, b] : undefined;
}

const inWords = ({ kind }: Fact, { kind: own = kind, value, unit }: Heard, lang: WindowLang) => (value === undefined || value === null ? undefined : valueText({ kind: own, value, unit } as CardValue, lang));

/** "One-five or five-zero?" behind two numbers that sound alike when they are said. */
function digitByDigit(fact: Fact, [a, b]: [Heard, Heard], lang: WindowLang): string {
  const [one, two] = [a, b].map((heard) => inWords(fact, heard, "en"));
  const alike = one && two && alikeDigits(one, two);
  if (!alike) return "";
  const [first, second] = alike.map((number) => [...number].map((digit) => file.digit[lang][Number(digit)]).join(file.between_digits[lang]));
  const text = fill(file.sentences.digits[lang], first, second);
  return ` ${text[0].toUpperCase()}${text.slice(1)}`;
}

/** `newest`: it is the last thing that side said. Only then "the last part" is this line. */
export function askThem({ record, gone }: StoredLine, call: CallState | undefined, newest: boolean, uiLang: WindowLang): AskThem | undefined {
  if (gone || record.state === "moving" || record.side !== "them" || (call?.state !== "live" && call?.state !== "paused")) return undefined;
  const spoken = (record.lang ?? record.side_lang ?? call.sides.them.lang ?? "").split("-")[0];
  const lang = LANGS.find((one) => one === spoken);
  if (!lang) return undefined;
  const facts = (record.facts as Fact[]).filter(({ value }) => value !== null);
  const has = (state: FactState) => facts.some((fact) => fact.state === state);
  // While it is listened to again, the answer may come by itself.
  if (has("checking")) return undefined;
  const says = (make: (lang: WindowLang) => string, behind = ""): AskThem => ({ lang, text: make(lang) + behind, meaning: lang === uiLang ? undefined : { lang: uiLang, text: make(uiLang) } });

  // The note under the newest line names one question (paintLine.ts), and the button beside it asks for that one and for no other.
  const inState = (state: FactState) => facts.filter((fact) => fact.state === state);
  const named = newest ? inState("ask").find(({ question }) => question) : undefined;
  for (const fact of named ? [named] : [...inState("ask"), ...inState("unsure")]) {
    const pair = pairOf(fact);
    if (!pair) continue;
    const said = (heard: Heard, to: WindowLang) => (to === lang ? undefined : inWords(fact, heard, to)) ?? heard.text.trim();
    return says((to) => fill(file.sentences.either[to], said(pair[0], to), said(pair[1], to)), digitByDigit(fact, pair, lang));
  }
  // Grey is painted white while nobody checks, unless the line says itself that it was cut (paintLine.ts).
  const isGrey = record.cut === true || (has("not_checked") && call.checks === "on");
  return newest && (has("ask") || has("unsure") || isGrey) ? says((to) => file.sentences.last[to]) : undefined;
}
