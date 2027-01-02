// A value of a card or of the deal as a person reads it: "5,000 SAR", «5 ريالات», "after Maghrib". The words, their forms
// and the rule for each form stand in tokens/words/values.json, one file for the computer, the phone and the web, with
// the cases that every reader runs as its test. The digits are 0-9; localDigits() in bidi.ts turns them where the person
// wants the row's own. What cannot be read gives `undefined`, so its place stays empty: never a guess, never "NaN".
import file from "../../../../tokens/words/values.json";
import type { CardValue } from "../store/events";
import type { WindowLang } from "../words";

/** One text, or one for each form of its number. */
type Text = string | Partial<Record<Intl.LDMLPluralRule | "st" | "nd" | "rd" | "th", string>>;
type InAll = Record<WindowLang, Text>;

const WEEKDAYS = ["sunday", "monday", "tuesday", "wednesday", "thursday", "friday", "saturday"] as const;
const NUMBER = new Intl.NumberFormat("en", { maximumFractionDigits: 10 });
/** Money that is not whole: 4,500.50. */
const CENTS = new Intl.NumberFormat("en", { minimumFractionDigits: 2, maximumFractionDigits: 10 });
const ARABIC = new Intl.PluralRules("ar");

/** Only the table's own entries: a unit called "constructor" is no unit, and its "$description" is no value. */
function from<T extends object>(table: T, key: unknown): InAll | undefined {
  if (!(typeof key === "string" || typeof key === "number") || !Object.prototype.hasOwnProperty.call(table, key)) return undefined;
  const found = table[key as keyof T] as unknown;
  return typeof found === "object" ? (found as InAll) : undefined;
}
const isNumber = (value: unknown): value is number => typeof value === "number" && Number.isFinite(value);
const whole = (value: unknown, least: number, most: number): value is number => Number.isInteger(value) && (value as number) >= least && (value as number) <= most;

const texts = (from: unknown): string[] => (typeof from === "string" ? [from] : typeof from === "object" && from ? Object.values(from).flatMap(texts) : []);
/** What stands behind a number in the table: SAR, ريال, PM, م. Of two words the first. */
export const UNITS = [...new Set([file.money, file.clock].flatMap(texts).flatMap((text) => /\{(?:n|time)\} ([^\s{]+)/.exec(text)?.[1] ?? []))];
/** What stands in front of a place in a recording: minute, الدقيقة, منٹ. */
export const MINUTES = texts(file.proof.minute).map((text) => text.replace("{at}", "").trim());

const fill = (text: string, places: Record<string, string | number>) => text.replace(/\{(\w+)\}/g, (_, name: string) => String(places[name] ?? ""));
const plain = (text: Text | undefined) => (typeof text === "string" ? text : undefined);

/** The text in the form of its number, with the number in it. */
function counted(text: Text, value: number, number: string, lang: WindowLang): string {
  const form = lang === "ar" ? ARABIC.select(value) : value === 1 ? "one" : "other";
  return fill(typeof text === "string" ? text : (text[form] ?? text.other ?? ""), { n: number });
}

/** A unit that is not in the table is written as it came, after the number. */
function withUnit(table: object, value: number, unit: string | undefined, number: string, lang: WindowLang): string {
  const words = from(table, unit);
  return words ? counted(words[lang], value, number, lang) : [number, unit].filter(Boolean).join(" ");
}

/** Minutes after 12 o'clock. */
function clock(min: number, half: "am" | "pm" | undefined, lang: WindowLang): string {
  return fill(file.clock[half ?? "plain"][lang], { time: `${Math.floor(min / 60) || 12}:${String(min % 60).padStart(2, "0")}` });
}

const ordinal = (day: number) => (day > 10 && day < 14 ? "th" : ((["th", "st", "nd", "rd"] as const)[day % 10] ?? "th"));

function date({ day, month, year }: { day: number; month?: number | "ramadan"; year?: number }, lang: WindowLang): string | undefined {
  if (!whole(day, 1, 31)) return undefined;
  if (month === undefined) {
    const text: Text = file.date.the_day[lang];
    return fill(typeof text === "string" ? text : (text[ordinal(day)] ?? ""), { day });
  }
  const name = plain(from(file.month, month)?.[lang]);
  return name && (year === undefined ? fill(file.date.day_month[lang], { day, month: name }) : fill(file.date.day_month_year[lang], { day, month: name, year }));
}

/** What was said or agreed, in the language of the window. `undefined`: there is nothing that can be shown. */
export function valueText(given: CardValue, lang: WindowLang): string | undefined {
  // It comes over a line, so a value of a newer version or without its content must not break the card.
  if (given.kind !== "text" && (given.value === undefined || given.value === null)) return undefined;
  switch (given.kind) {
    case "text":
      return given.names?.[lang] || undefined;
    case "amount": {
      if (!isNumber(given.value)) return undefined;
      const value = withUnit(file.money, given.value, given.unit, (Number.isInteger(given.value) ? NUMBER : CENTS).format(given.value), lang);
      const each = plain(from(file.each, given.per)?.[lang]);
      return each ? fill(file.amount_each[lang], { value, each }) : value;
    }
    case "number":
      return isNumber(given.value) ? [NUMBER.format(given.value), given.unit].filter(Boolean).join(" ") : undefined;
    case "percent":
      return isNumber(given.value) ? fill(file.percent[lang], { n: NUMBER.format(given.value) }) : undefined;
    case "duration":
      return isNumber(given.value) ? withUnit(file.duration, given.value, given.unit, NUMBER.format(given.value), lang) : undefined;
    case "time":
      return whole(given.value.min, 0, 719) ? clock(given.value.min, given.value.half, lang) : undefined;
    case "date":
      return date(given.value, lang);
    case "prayer":
    case "event": {
      const moment = from(file[given.kind], given.value) as Record<"plain" | "after" | "before", InAll> | undefined;
      return moment && plain((from(moment, given.unit) ?? moment.plain)[lang]);
    }
    case "weekday":
    case "month":
    case "day":
    case "per":
    case "not":
    case "yesno":
      return plain(from(file[given.kind], given.value)?.[lang]);
    case "code":
    case "name":
    case "word":
      return typeof given.value === "string" && given.value.trim() ? given.value : undefined;
    default:
      return undefined;
  }
}

/** A day of the calendar, "2027-01-15": Friday 15 January. `short` for a narrow place: Fri 15 Jan. The year only on wish. */
export function dayText(iso: string, lang: WindowLang, { short = false, year = false, weekday = true } = {}): string | undefined {
  const parts = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso);
  if (!parts) return undefined;
  const [y, m, d] = parts.slice(1).map(Number);
  const day = new Date(Date.UTC(y, m - 1, d));
  if (day.getUTCMonth() !== m - 1 || day.getUTCDate() !== d) return undefined;
  // Arabic and Urdu have no short names of days and months that everybody reads.
  const name = (words: InAll | undefined) => (short && lang === "en" ? plain(words?.en)?.slice(0, 3) : plain(words?.[lang]));
  return [weekday && name(from(file.weekday, WEEKDAYS[day.getUTCDay()])), d, name(from(file.month, m)), year && y].filter(Boolean).join(" ");
}

/** Whether a day, "2026-12-01", is in another year than this one: what was agreed or promised then is said with its year. */
export const isOtherYear = (iso: string): boolean => Number(iso.slice(0, 4)) !== new Date().getFullYear();

/** A time of the clock, "17:20": 5:20 PM. */
export function timeText(time: string, lang: WindowLang): string | undefined {
  const parts = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(time);
  if (!parts) return undefined;
  const hour = Number(parts[1]);
  return clock((hour % 12) * 60 + Number(parts[2]), hour < 12 ? "am" : "pm", lang);
}
