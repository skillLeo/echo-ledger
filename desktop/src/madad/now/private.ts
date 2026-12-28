// Whether a call is about something that nobody sends on: health, a court case, or bank codes and passwords. Counted from what was said and a
// table of words (page_words.json, `private_subjects`), never by a model; in doubt it is private, and somebody of the family or a word of
// comfort is a doubt. The same rules as the server's
// (web/app/Services/Madad/Agreed/Draft/PrivateSubject.php), which says it again once it has the finished words. private_calls.json is the test of
// both.
import table from "../../../../services/madad-core/data/page_words.json";
import { fold, formsOf } from "./best";

const WORDS = table.private_subjects;
const SUBJECTS = ["health", "a court case", "bank codes"] as const;
/** No subject by itself, only a sign that code cannot be sure: a line that has a subject is named by that. */
const FAMILY = "a family matter";
export type PrivateSubject = (typeof SUBJECTS)[number] | typeof FAMILY | "not readable";
type Name = (typeof SUBJECTS)[number] | typeof FAMILY | "codes" | "digits" | "two_digits" | "tens" | "with_a_number" | "number_of" | "other_things";

/** More than one word in so many that cannot be read: nobody knows what the call is about. */
const UNREAD_ONE_IN = 5;
/** So many digits in a row are the number of a card or an account, also when one was heard wrong. A phone number is shorter. */
const LONG_NUMBER = 15;
const CARD_FROM = 13;
/** A code has so many digits, and they stand so close behind their word, or in front of it. */
const CODE = [4, 8] as const;
const NEAR = 3;
/** So many lines apart, a code and digits that can hardly be anything else still belong together. */
const LINES = 3;
/** The digits that a one-time code mostly has: they need no word of a code, only none like "order" or "invoice" close in front of them. */
const ALONE = 6;
/** The letters that Urdu has and Arabic does not. */
const URDU = /[ٹڈڑںےہگچپژکیھۂۓ]/u;
/** A letter that is neither Latin nor Arabic: no list has its words. */
const OTHER_LETTERS = /(?![\p{Script=Latin}\p{Script=Arabic}\u0640])\p{L}/u;
/** Written with commas or dots. */
const PARTED = /^\d+(?:\D\d+)+$/u;
/** "5,000": as an answer to a line about a code that is a price, not a code. */
const isPrice = (word: string) => /\d\D000$/.test(word);
const TOKEN = /[د]\. ?[إا]\.?|ر\. ?س\.?|us\$|[%٪$€£₹]|\p{Nd}+(?:[.,:/٬٫،]\p{Nd}+)*|[\p{L}\p{Nl}\p{No}]+(?:'[\p{L}\p{Nl}\p{No}]+)*/gu;

/** Digits as 0 to 9, whichever way they are written. */
const plain = (text: string) => text.replace(/[\u0660-\u0669\u06f0-\u06f9]/g, (digit) => String(digit.charCodeAt(0) & 15));
const tokensOf = (text: string, lang: string): string[] => plain(fold(text, lang)).match(TOKEN) ?? [];

/** Phrases by their first word, the longest first. */
type Phrases = Map<string, string[][]>;
const made = new Map<string, Phrases>();
function phrasesOf(name: Name, lang: string): Phrases {
  const key = `${name}|${lang}`;
  let phrases = made.get(key);
  if (!phrases) {
    made.set(key, (phrases = new Map()));
    // "1250 SAR" can stand in a line of any language, so every list has all amounts; and English words stand in lines of Roman Urdu, so their
    // other meanings ("hours of operation") count there too.
    const lists = WORDS[name] as unknown as Record<string, readonly string[]>;
    for (const phrase of name === "with_a_number" ? [...lists.en, ...lists.ar, ...lists.ur] : name === "other_things" && lang === "ur-Latn" ? [...lists.en, ...lists[lang]] : (lists[lang] ?? [])) {
      const words = tokensOf(phrase, lang);
      phrases.set(words[0], [...(phrases.get(words[0]) ?? []), words].sort((a, b) => b.length - a.length));
    }
  }
  return phrases;
}
/** How many words the phrase of this list has that begins here; 0: none does. */
function at(name: Name, words: readonly string[], n: number, lang: string, strip = true): number {
  const phrases = phrasesOf(name, lang);
  for (const form of strip ? formsOf(words[n], lang) : [words[n]]) {
    const found = phrases.get(form)?.find((phrase) => phrase.every((word, k) => k === 0 || words[n + k] === word));
    if (found) return found.length;
  }
  return 0;
}

/** Whether the word begins like one of this subject, in Arabic also behind "and", "the", "for", "with". */
const starts = new Map<string, RegExp>();
function begins(subject: (typeof SUBJECTS)[number], word: string, lang: string): boolean {
  const key = `${subject}|${lang}`;
  let of = starts.get(key);
  if (!of) starts.set(key, (of = new RegExp(`^(?:${(WORDS.beginnings[subject] as Record<string, readonly string[]>)[lang].map((one) => fold(one, lang)).join("|")})`, "u")));
  return formsOf(word, lang).some((form) => of.test(form));
}

/** The check digit that every card has. A digit that was said as a word counts as right. */
const isCard = (number: string) =>
  number.includes("#") || [...number].reverse().reduce((sum, digit, n) => sum + (n % 2 === 0 ? Number(digit) : Number(digit) * 2 - (Number(digit) > 4 ? 9 : 0)), 0) % 10 === 0;
/** The number of a card or an account. What begins with 00 is a phone number with its country. */
const isLong = (number: string) => !number.startsWith("00") && (number.length >= LONG_NUMBER || (number.length >= CARD_FROM && isCard(number)));

/** The digits that begin here, said one by one, in groups or as words: how many words, and the number. One that is written with commas or dots
 *  stands alone, or three prices or two days in a row would make the number of a card. */
function runAt(words: readonly string[], n: number, lang: string): [number, string] {
  if (PARTED.test(words[n])) {
    const number = words[n].replace(/\D+/g, "");
    // A time or a day with strokes is no code, but nothing else is as long as a card.
    return /[:/]/.test(words[n]) && number.length < CARD_FROM ? [0, ""] : [1, number];
  }
  const is = (name: Name, where: number) => where < words.length && at(name, words, where, lang, false) > 0;
  let [count, number] = [0, ""];
  for (; n + count < words.length; count++) {
    const word = words[n + count];
    if (/^\d+$/.test(word)) number += word;
    else if (is("digits", n + count)) number += "#";
    else if (is("two_digits", n + count)) number += "##";
    // "forty five", and in Arabic "five and forty": two digits together.
    else if (is("tens", n + count)) number += is("digits", n + count + 1) || (count > 0 && word.startsWith("و") && is("digits", n + count - 1)) ? "#" : "##";
    else break;
  }
  return [count, number];
}

/** "Riyals", "pieces", "invoice": what makes the number beside it an amount or a name. */
const isUnit = (words: readonly string[], n: number, lang: string) => n >= 0 && n < words.length && at("with_a_number", words, n, lang) > 0;
/** Whether these digits, which are no amount, can hardly be anything but a code: no round number, no year, nothing written with commas; and said one
 *  by one, at least as many words as a code has digits. */
function isOdd(words: readonly string[], from: number, to: number, number: string): boolean {
  return number.includes("#") ? to - from + 1 >= CODE[0] : words.slice(from, to + 1).every((word) => /^\d+$/.test(word)) && !/00$|^(?:19|20)\d\d$/.test(number);
}

/** Whether these digits can be a part of a number that is read out over some lines, as that of a card: groups of them, or nothing else in the
 *  line. One number in a sentence is a price, and so is a round one. */
const isPart = (words: readonly string[], from: number, to: number, number: string) =>
  to > from ? !number.endsWith("000") : words.length === 1 && /^\d+$/.test(words[from]) && !number.endsWith("00");

/** The lists for these letters: an engine can call a line by another language, so its letters count first. */
function listsOf(text: string, tag: string): string[] {
  const lists: string[] = [];
  if (/\p{Script=Arabic}/u.test(text)) {
    const isUrdu = URDU.test(text);
    if (isUrdu || tag === "ur") lists.push("ur");
    if (!isUrdu || tag === "ar") lists.push("ar");
  }
  if (/[\p{Script=Latin}\p{Nd}]/u.test(text)) lists.push("en", "ur-Latn");
  return lists;
}

interface Line {
  text: string;
  lang: string | null;
}
interface Read {
  subject: PrivateSubject | null;
  words: number;
  /** How many of them nobody can read: a digit or an "ok" in a line of Hindi does not make the rest of it readable. */
  unread: number;
  /** It speaks of a code, so digits at the beginning of the next line can be it. */
  isCode: boolean;
  /** It begins with digits that would be the answer to that. */
  begins: boolean;
  /** It has digits that are hardly anything but a code. */
  isOdd: boolean;
  /** Six digits like a code, unless the line before spoke of a thing with a number of its own. */
  isAlone: boolean;
  /** It speaks of such a thing: an order, a ticket. */
  isNamed: boolean;
  /** Digits that can be a part of a longer number. */
  part: string;
}
function read({ text, lang }: Line): Read {
  const tag = (lang ?? "").trim().toLowerCase().split(/[-_]/)[0];
  const lists = listsOf(text, tag);
  const all = text.match(/[\p{L}\p{M}\p{N}]+/gu) ?? [];
  const isRead = tag === "" || WORDS.reads.tags.includes(tag);
  const out: Read = { subject: null, words: all.length, unread: isRead ? all.filter((word) => OTHER_LETTERS.test(word)).length : all.length, isCode: false, begins: false, isOdd: false, isAlone: false, isNamed: false, part: "" };
  let isFamily = false;
  for (const list of lists) {
    const words = tokensOf(text, list);
    let part = "";
    const codes: number[] = [];
    const digits: [number, number, string][] = [];
    for (let n = 0; n < words.length; n++) {
      const other = at("other_things", words, n, list);
      if (other) {
        n += other - 1;
        continue;
      }
      out.subject ??= SUBJECTS.find((subject) => at(subject, words, n, list) || begins(subject, words[n], list)) ?? null;
      isFamily ||= at(FAMILY, words, n, list) > 0;
      out.isNamed ||= at("number_of", words, n, list) > 0;
      if (at("codes", words, n, list)) codes.push(n);
      else {
        const [count, number] = runAt(words, n, list);
        if (count) digits.push([n, n + count - 1, number]);
        n += Math.max(0, count - 1);
      }
    }
    out.isCode ||= codes.length > 0;
    for (const [from, to, number] of digits) {
      // "Fix the code for 5000 riyals": an amount is no code, wherever it stands.
      const isFree = number.length >= CODE[0] && !isUnit(words, from - 1, list) && !isUnit(words, to + 1, list);
      const isShort = isFree && number.length <= CODE[1];
      out.begins ||= isShort && from < NEAR && !isPrice(words[from]);
      if (isLong(number) || (isShort && codes.some((code) => (from > code && from - code <= NEAR) || (to < code && code - to < NEAR)))) out.subject ??= "bank codes";
      const odd = isShort && isOdd(words, from, to, number);
      out.isOdd ||= odd;
      out.isAlone ||= odd && number.length === ALONE && !Array.from({ length: NEAR }, (_, n) => from - 1 - n).some((before) => isUnit(words, before, list));
      if (isFree && isPart(words, from, to, number)) part += number;
    }
    if (part.length > out.part.length) out.part = part;
  }
  if (isFamily) out.subject ??= FAMILY;
  return out;
}

/** A line is read once, though the window looks at the whole call with every change of it. */
const known = new Map<string, Read>();
const KNOWN = 20_000;
function readOnce(line: Line): Read {
  const key = `${line.lang ?? ""}|${line.text}`;
  let is = known.get(key);
  if (!is) {
    if (known.size >= KNOWN) known.clear();
    known.set(key, (is = read(line)));
  }
  return is;
}

/** What the call is about, when that is private; null: nothing private in it. */
export function privateIn(lines: readonly Line[]): PrivateSubject | null {
  let [all, unread, asked, named, at] = [0, 0, false, false, 0];
  // In which line a code was spoken of, and digits said that can hardly be anything else.
  let [code, digits] = [-Infinity, Infinity];
  // Digits read out in parts over some lines, and in which line the last ones.
  let [parts, last] = ["", 0];
  for (const line of lines) {
    const is = readOnce(line);
    if (is.subject && is.subject !== FAMILY) return is.subject;
    if ((asked && is.begins) || (is.isAlone && !named)) return "bank codes";
    if (is.subject) return is.subject;
    all += is.words;
    unread += is.unread;
    if (!is.words) continue;
    [asked, named] = [is.isCode, is.isNamed];
    at++;
    if (is.isCode) code = at;
    if (is.isOdd) digits = at;
    // The same digits again are the other one who repeats them.
    if (is.part && (is.part.includes("#") || !parts.endsWith(is.part))) [parts, last] = [(at - last <= LINES ? parts : "") + is.part, at];
    if ((!parts.startsWith("0") && isLong(parts)) || Math.abs(code - digits) <= LINES) return "bank codes";
  }
  return unread * UNREAD_ONE_IN > all ? "not readable" : null;
}
