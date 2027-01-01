/// <reference lib="es2021.intl" />
// What a card says: its title, its one sentence, its two values and where its proof is from. The card brings keys and
// values (docs/MADAD_CONTRACT.md, 6.1); the words are the window's own. A value that cannot be read takes its sentence
// with it: a sentence with a hole says something else.
import { proof as places } from "../../../../tokens/words/values.json";
import type { CardValue, CheckCard, HiddenCard, Names, Proof, Say, Topic } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import { soundAlike } from "./readings";
import { dayText, isOtherYear, timeText, valueText } from "./valueText";

export type AnyCard = CheckCard | HiddenCard;

/** A card that keeps its content to itself: on a web page, and in a window others may see. */
export const isHidden = (card: AnyCard): card is HiddenCard => card.vars === undefined && card.check !== 7;

const TITLES: Record<string, WordKey> = {
  "check.price_changed": "card.priceChanged",
  "check.deal_changed": "card.dealChanged",
  "check.changed_in_call": "card.changedInCall",
  "check.extra_work": "card.extraWork",
  "check.day_off": "card.dayOff",
  "check.promise": "card.promise",
  "check.your_rule": "card.yourRule",
  "check.not_sure": "card.notSure",
  "check.other_words": "card.madeClear",
  "check.both_yes": "card.agreed",
};
const DAYS: readonly CardValue["kind"][] = ["date", "weekday", "day", "month"];

/** Contract 1.3.0: a holiday that the moon decides (Eid) is only expected. It is never written as a fact. */
const isExpected = (card: AnyCard) => card.check === 4 && card.vars?.expected === true;

/** The name of the title in call.json, the same on the computer, the phone and the web. `undefined`: a check of a newer version. */
export function titleKeyOf(card: AnyCard): WordKey | undefined {
  if (!Object.prototype.hasOwnProperty.call(TITLES, card.title_key)) return undefined;
  // "This is against your rule" tells whoever reads it that there is a rule, and that this breaks it.
  if (card.check === 6 && isHidden(card)) return "card.checkRule";
  if (card.check === 1 && card.vars && card.title_key === "check.deal_changed" && DAYS.includes(card.vars.now.kind)) return "card.dayChanged";
  if (isExpected(card)) return "card.dayOffExpected";
  return TITLES[card.title_key];
}

/** `name`: the other side's, when it is known. */
export function titleOf(card: AnyCard, lang: WindowLang, name?: string): string | undefined {
  const key = titleKeyOf(card);
  if (key === "card.madeClear") return name ? word(key, lang, { name: own(name) }) : word("card.madeClearThem", lang);
  return key && word(key, lang);
}

/** Not in call.json: only this window says it. The phone and the web page do not know the field (contract, section 6.1). */
const TRIAL: Record<WindowLang, string> = { en: "test", ar: "تجريبي", ur: "ٹیسٹ" };
/** The word behind the title of a card whose check is not good enough for customers yet. */
export const trialOf = (card: AnyCard, lang: WindowLang): string | undefined => (card.trial === true ? TRIAL[lang] : undefined);

/** Signs nobody sees that turn the direction of what follows. In a name or a quote from outside they could end its own
 *  place and turn round what we wrote behind it: "minute 8:41", a price. */
const TURNS = /[\u202A-\u202E\u2066-\u2069]/g;
/** Words that come from outside (a name, a quote) keep their own direction inside the sentence. */
const own = (text: string) => `\u2068${text.replace(TURNS, "")}\u2069`;
const named = (names: Names | undefined, lang: WindowLang) => (names?.[lang] ? own(names[lang]) : undefined);

/** One of the two clocks of check 8. The city in the window's language comes only from newer cores, its English name always. The day is
 *  said only when it is not the same day in both places: "12:30 AM" and "9:30 PM" alone would hide it. */
interface Place {
  city: string;
  names?: Names;
  date?: string;
  time: string;
}
export function clockOf(here: Place, other: Place, lang: WindowLang) {
  const day = here.date && other.date && here.date !== other.date ? dayText(here.date, lang, { short: true, weekday: false }) : undefined;
  return { city: here.names?.[lang] || here.city, inLang: Boolean(here.names?.[lang]), time: timeText(here.time, lang), day };
}

export function topicsText(topics: readonly Topic[] | undefined, lang: WindowLang): string | undefined {
  const names = (topics ?? []).flatMap((topic) => named(topic.names, lang) ?? []);
  return names.length ? new Intl.ListFormat(lang, { type: "conjunction" }).format(names) : undefined;
}

/** Shorter than the calendar's own name, as people say it and as the design writes it. */
const COUNTRY: Record<string, Partial<Record<WindowLang, string>>> = { SA: { ar: "السعودية" }, AE: { en: "the UAE", ar: "الإمارات" }, GB: { en: "the UK" }, US: { en: "the US" } };
export function countryText(code: string, lang: WindowLang): string | undefined {
  if (!/^[A-Z]{2}$/.test(code)) return undefined;
  return COUNTRY[code]?.[lang] ?? new Intl.DisplayNames(lang, { type: "region", fallback: "none" }).of(code);
}

/** The word filled in, or nothing when one of its places has nothing to say. */
function filled(key: WordKey, lang: WindowLang, fill: Record<string, string | undefined>): string | undefined {
  return Object.values(fill).every(Boolean) ? word(key, lang, fill as Record<string, string>) : undefined;
}

export interface Around {
  /** The other side's name. */
  name?: string;
  /** Check 7: what was heard, from the fact of the line ("15%", "50%"). */
  readings?: readonly string[];
  /** Check 7: the language the line was said in. */
  spoken?: string;
}

/** The one sentence of a card. `undefined`: the title says it all, or the card keeps its content to itself. */
export function sentenceOf(card: AnyCard, lang: WindowLang, { name, readings = [] }: Around = {}): string | undefined {
  if (isHidden(card)) return undefined;
  const value = (v: CardValue | undefined) => v && valueText(v, lang);
  switch (card.check) {
    case 1: {
      const { agreed, now, now_for, difference } = card.vars;
      if (difference && agreed.kind === "amount" && now.kind === "amount" && agreed.value !== now.value) return filled(now.value < agreed.value ? "card.less" : "card.more", lang, { value: value(difference) });
      return (now.kind === "amount" ? filled("card.covers", lang, { value: value(now), topics: topicsText(now_for, lang) }) : undefined) ?? filled("card.wasNow", lang, { before: value(agreed), now: value(now) });
    }
    case 2: {
      const changed = filled("card.wasNow", lang, { before: value(card.vars.before), now: value(card.vars.now) });
      const topic = named(card.topic?.names, lang);
      return changed && topic ? `${topic}: ${lang === "en" ? changed.charAt(0).toLowerCase() + changed.slice(1) : changed}` : changed;
    }
    case 3: {
      const part = named(card.vars.part.names, lang);
      return filled("card.extraPrice", lang, { part, value: value(card.vars.own_price) }) ?? filled("card.extra", lang, { part });
    }
    case 4: {
      const { date, country: code, reason, holiday } = card.vars;
      const [day, country] = [dayText(date, lang, { year: isOtherYear(date) }), countryText(code, lang)];
      if (reason === "weekend") return filled("card.weekend", lang, { day, country });
      if (isExpected(card)) return filled("card.holidayExpected", lang, { day, country, holiday: named(holiday, lang) });
      return filled("card.holidayNamed", lang, { day, country, holiday: named(holiday, lang) }) ?? filled("card.holiday", lang, { day, country });
    }
    case 5: {
      const { by, what, due } = card.vars;
      const promise = { what: named(what, lang), day: dayText(due, lang, { year: isOtherYear(due) }) };
      return by === "me" ? filled("card.youPromised", lang, promise) : filled("card.theyPromised", lang, { ...promise, name: name ? own(name) : word("before.they", lang) });
    }
    case 6: {
      const { op, limit, now } = card.vars;
      return op === "never" ? filled("card.ruleNever", lang, { value: value(now) }) : filled(op === "at_least" ? "card.ruleAtLeast" : "card.ruleAtMost", lang, { value: value(limit) });
    }
    case 7:
      return readings.length === 2 ? word("card.wasIt", lang, { a: readings[0], b: readings[1] }) : word("card.unclear", lang);
    case 8: {
      const { said, clock, number } = card.vars;
      if (clock) {
        const [me, them] = [clockOf(clock.me, clock.them, lang), clockOf(clock.them, clock.me, lang)];
        // A day is never cut in two at the end of a row.
        const at = ({ time, day }: typeof me) => time && (day ? `${time} (${day.replace(/ /g, "\u00A0")})` : time);
        return filled("card.clock", lang, { said: said && own(said), mine: at(me), here: me.city && own(me.city), theirs: at(them), there: them.city && own(them.city) });
      }
      return number === undefined ? undefined : filled("card.number", lang, { said: said && own(said), value: valueText({ kind: "number", value: number }, lang) });
    }
    default:
      return undefined;
  }
}

/** A second, quieter sentence. */
export function noteOf(card: AnyCard, lang: WindowLang, { readings = [], spoken }: Around = {}): string | undefined {
  if (isHidden(card)) return undefined;
  if (card.check === 7) return readings.length === 2 && /^en\b/.test(spoken ?? "") && soundAlike(readings[0], readings[1]) ? word("card.soundAlike", lang) : undefined;
  if (card.check === 4) return card.vars.days?.length ? undefined : filled("card.better", lang, { day: card.vars.better && dayText(card.vars.better, lang, { year: isOtherYear(card.vars.better) }) });
  if (card.check === 6) {
    // Contract 1.8.0: the same number is also another one than before, and there is no second card for it.
    const was = card.vars.agreed ?? card.vars.before;
    return was && filled("card.wasNow", lang, { before: valueText(was, lang), now: valueText(card.vars.now, lang) });
  }
  if (card.check !== 5) return undefined;
  const { new_due, times } = card.vars;
  const parts = [filled("card.newDay", lang, { day: new_due && dayText(new_due, lang, { year: isOtherYear(new_due) }) }), times && times > 1 ? word("card.times", lang, { count: times }) : undefined];
  return parts.filter(Boolean).join(" · ") || undefined;
}

export interface Side {
  label: string;
  value: string;
  /** "Separate price": letters at a number's size would push the sentence away. */
  words: boolean;
  under?: string;
}

/** The two values that stand one over the other: what it was, and what it is now. */
export function pairOf(card: AnyCard, lang: WindowLang): readonly [Side, Side] | undefined {
  if (isHidden(card)) return undefined;
  const pair = (label: WordKey, was: CardValue | undefined, now: CardValue, under: readonly [string?, string?] = []): readonly [Side, Side] | undefined => {
    const [before, after] = [was && valueText(was, lang), valueText(now, lang)];
    const side = (name: WordKey, value: string, below?: string): Side => ({ label: word(name, lang), value, words: !/^\p{Nd}/u.test(value) || value.length > 12, under: below });
    return before && after ? [side(label, before, under[0]), side("W.now", after, under[1])] : undefined;
  };
  switch (card.check) {
    case 1:
      return pair("W.agreed", card.vars.agreed, card.vars.now, [topicsText(card.vars.agreed_for ?? (card.topic && [card.topic]), lang), topicsText(card.vars.now_for ?? (card.topic && [card.topic]), lang)]);
    case 2:
      return pair("card.before", card.vars.before, card.vars.now);
    case 6:
      return card.vars.limit && pair(card.vars.op === "at_most" ? "card.atMost" : "card.atLeast", card.vars.limit, card.vars.now);
    default:
      return undefined;
  }
}

/** "2026-12-01T15:12:00+03:00": the day and the time where it was said, as it stands there. */
function whenText(at: string | undefined, lang: WindowLang, withTime = false): string | undefined {
  const parts = /^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})/.exec(at ?? "");
  const day = parts && dayText(parts[1], lang, { short: true, year: true });
  if (!parts || !day) return undefined;
  const time = withTime && timeText(parts[2], lang);
  return time ? `${day}${lang === "en" ? "," : "،"} ${time}` : day;
}
/** The place in a recording, in minutes also past the hour. */
const minuteIn = (ms: number, lang: WindowLang) => places.minute[lang].replace("{at}", `${Math.floor(ms / 60_000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, "0")}`);
/** Only the name of the site: the rest of an address can say anything. */
function siteOf(url: string): string | undefined {
  try {
    const { protocol, hostname } = new URL(url);
    return protocol === "https:" || protocol === "http:" ? hostname.replace(/^www\./, "") : undefined;
  } catch {
    return undefined;
  }
}

export interface ProofText {
  icon: "phone" | "clock" | "doc" | "calendar" | "globe" | "person" | "lock";
  /** What was said or written, in its own language and in quotes; a calendar's day stands without them. `own`: the words
   *  are the window's, nobody said them. */
  quote?: { text: string; lang: string; own?: boolean };
  /** Where it is from, in the window's language. */
  source?: string;
  /** The end of the source, with the point before it: the minute or the page. It is never cut off. */
  place?: string;
  /** The day of a call as it stands in the source: where the whole of it has no room, the day and the minute find the call. */
  day?: string;
  /** The source is a name that is not ours, of a file or of a list of holidays: it runs in its own direction, or an Arabic row
   *  would cut off its beginning. */
  named?: boolean;
}

const quoted = (text: string) => `“${text.replace(TURNS, "")}”`;
/** What stands before the place, and the place. */
const from = (before: (string | undefined)[], place: string | undefined) => {
  const source = before.filter(Boolean).join(" · ");
  return place === undefined ? { source } : { source: `${source} · ${place}`, place: ` · ${place}` };
};

/** `undefined`: a proof of a kind this version does not know. */
export function proofText(proof: Proof, lang: WindowLang): ProofText | undefined {
  switch (proof.kind) {
    case "this_call":
      return { icon: "clock", quote: { text: quoted(proof.quote), lang: proof.quote_lang }, ...from([places.this_call[lang]], minuteIn(proof.start_ms, lang)) };
    case "call":
    case "voice_note": {
      // "Voice note" has to stay: its minute is no minute of a call.
      const at = proof.kind === "call" && whenText(proof.at, lang, true) ? proof.at.slice(0, 10) : undefined;
      const day = at && dayText(at, lang, { short: true, weekday: false, year: isOtherYear(at) });
      return { icon: "phone", quote: { text: quoted(proof.quote), lang: proof.quote_lang }, ...from([places[proof.kind][lang], whenText(proof.at, lang, true)], minuteIn(proof.start_ms, lang)), ...(day && { day }) };
    }
    case "document":
      return { icon: "doc", quote: { text: quoted(proof.quote), lang: proof.quote_lang }, named: true, ...from([own(proof.name)], proof.page === undefined ? undefined : places.page[lang].replace("{n}", String(proof.page))) };
    case "rule":
      return { icon: "lock", quote: { text: quoted(proof.text), lang: "" }, source: word("proof.rule", lang) };
    case "calendar": {
      const about = [proof.names?.[lang], dayText(proof.date, lang, { year: isOtherYear(proof.date) })].filter(Boolean).join(" · ");
      // The list of the weekend days has a name that says nothing to most people: what it is stands before it.
      const weekend = /^Unicode CLDR\b/.test(proof.source);
      const source = weekend ? `${word("proof.weekendDays", lang)} · ${own("Unicode CLDR")}` : own(proof.source);
      return { icon: "calendar", quote: about ? { text: about, lang, own: true } : undefined, source, named: !weekend };
    }
    case "web": {
      // As the design writes an answer from a website: whose site it is, then the page's title and when it was looked at.
      const site = siteOf(proof.url);
      const source = [proof.title && own(proof.title), filled("proof.checked", lang, { when: whenText(proof.checked_at, lang) })].filter(Boolean).join(" · ");
      return { icon: "globe", quote: site ? { text: site, lang: "", own: true } : undefined, source: source || undefined };
    }
    case "user": {
      // A yes that the person gave by hand (contract 1.3.0): whose yes it is, in our words. Its own text is for other readers.
      const yes = proof.said_by === "me" ? word("phone.youReadIt", lang) : proof.said_by === "them" ? word("agreed.heardByYou", lang) : undefined;
      if (yes) return { icon: "person", quote: { text: yes, lang, own: true }, source: whenText(proof.at, lang, true) };
      return { icon: "person", quote: { text: quoted(proof.text), lang: "" }, source: [word("proof.you", lang), whenText(proof.at, lang)].filter(Boolean).join(" · ") };
    }
    default:
      return undefined;
  }
}

/** Who said a line: its id begins with its side. */
export const saidBy = (line: string, lang: WindowLang, name?: string): string =>
  line.startsWith("me-") ? word("W.youS", lang) : line.startsWith("them-") && name ? word("W.he", lang, { name: own(name) }) : word("card.said", lang);

/** What it means, unless that says the same words again: who reads what to say in the window's own language needs no second line. */
export const meaningOf = <T extends { text: string }>({ text, meaning }: { text?: string; meaning?: T }): T | undefined => (meaning && meaning.text.trim() !== text?.trim() ? meaning : undefined);

/** "What did I miss?" (contract 1.3.0): the last minute in one to three points, each from one line. */
export type Missed = Extract<Say, { purpose: "missed" }>;
export const MOST_POINTS = 3;
/** The points of a sentence that is one; nothing for every other sentence. */
export function pointsOf(say: Say): Missed["points"] | undefined {
  if (say.purpose !== "missed" || !Array.isArray(say.points)) return undefined;
  const points = say.points.filter((point) => typeof point?.text === "string" && point.text !== "" && typeof point.line_id === "string").slice(0, MOST_POINTS);
  return points.length ? points : undefined;
}
/** Who said it and where in the recording: "James said · minute 8:41". */
/** Never without who said it: a point like "agreed" is nothing without that. */
export const pointFrom = (line: string, start_ms: number | undefined, lang: WindowLang, name?: string) => [saidBy(line, lang, name || word("before.they", lang)), start_ms !== undefined && minuteIn(start_ms, lang)].filter(Boolean).join(" · ");
