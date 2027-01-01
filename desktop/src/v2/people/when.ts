// Dates and times of People & projects in its three languages: always Western digits and the Gregorian calendar, as in
// the design ("Tue 1 Dec 2026, 3:12 PM", "الثلاثاء 1 ديسمبر 2026، 3:12 م").
import { clockTime } from "../../lib/format";
import type { PeopleLang, Words } from "./words";

const TAG: Record<PeopleLang, string> = { en: "en-GB", ar: "ar-EG-u-ca-gregory-nu-latn", ur: "ur-PK-u-ca-gregory-nu-latn" };

type Style = { weekday?: "short" | "long"; month?: "short" | "long"; year?: boolean };

/** Day, month and the rest in the language's own words, without the commas the system puts between them. */
function dayWords(date: Date, lang: PeopleLang, { weekday, month = "short", year = false }: Style): string {
  // Arabic and Urdu have no short day and month names in use.
  const long = lang !== "en";
  const parts = new Intl.DateTimeFormat(TAG[lang], {
    day: "numeric", month: long ? "long" : month, ...(weekday && { weekday: long ? "long" : weekday }), ...(year && { year: "numeric" }),
  }).formatToParts(date);
  const of = (type: Intl.DateTimeFormatPartTypes) => parts.find((p) => p.type === type)?.value ?? "";
  // en-GB says "Sept"; every other short month has three letters.
  const name = lang === "en" && month === "short" ? of("month").slice(0, 3) : of("month");
  return [weekday && of("weekday"), of("day"), name, year && of("year")].filter(Boolean).join(" ");
}

/** The app's own 12- or 24-hour choice, with Arabic's ص and م. It never breaks in two. */
export function timeOf(date: Date, lang: PeopleLang): string {
  const time = lang === "ar" ? clockTime(date, "en").replace(/\s?AM$/, " ص").replace(/\s?PM$/, " م") : clockTime(date, lang);
  return time.replace(/\s/g, "\u00a0");
}

/**
 * The time on another clock, with its weekday when that is not today here: "3:12 PM", "Friday, 1:12 AM". Null when this
 * system does not know the clock.
 */
export function clockThere(tz: string, words: Words, now: Date): string | null {
  let there: Record<string, number>;
  try {
    const parts = new Intl.DateTimeFormat("en-US", { timeZone: tz, year: "numeric", month: "numeric", day: "numeric", hour: "numeric", minute: "numeric", hourCycle: "h23" }).formatToParts(now);
    there = Object.fromEntries(parts.map((p) => [p.type, Number(p.value)]));
  } catch {
    return null;
  }
  // Written on a January day, when no clock here is moved: every time of the day exists on it.
  const time = timeOf(new Date(2001, 0, 15, there.hour, there.minute), words.lang);
  if (there.day === now.getDate() && there.month === now.getMonth() + 1) return time;
  const day = new Intl.DateTimeFormat(TAG[words.lang], { weekday: "long" }).format(new Date(there.year, there.month - 1, there.day, 12));
  return words.w("dayAndTime", { day, time });
}

/** "1 Dec 2026" */
export const dayYear = (iso: string, lang: PeopleLang): string => dayWords(new Date(iso), lang, { year: true });
/** "24 Nov", of another year "24 Nov 2026". */
export const dayShort = (iso: string, lang: PeopleLang): string => dayWords(new Date(iso), lang, { year: !sameYear(new Date(iso), new Date()) });
/** "1 December" */
export const dayMonth = (date: Date, lang: PeopleLang): string => dayWords(date, lang, { month: "long" });
/** "Tue 1 Dec 2026" */
export const dayFull = (iso: string, lang: PeopleLang): string => dayWords(new Date(iso), lang, { weekday: "short", year: true });

const sameYear = (one: Date, other: Date) => one.getFullYear() === other.getFullYear();
const midnight = (d: Date) => new Date(d.getFullYear(), d.getMonth(), d.getDate());
const daysBetween = (from: Date, to: Date) => Math.round((midnight(to).getTime() - midnight(from).getTime()) / 86_400_000);

/** The next call: "today, 11:00 AM", "tomorrow, 10:00 AM", "Wednesday, 4:00 PM", later "14 January, 4:00 PM". */
export function nextWhen(iso: string, words: Words, now: Date): string {
  const date = new Date(iso);
  const days = daysBetween(now, date);
  const day = days <= 0 ? words.w("today") : days === 1 ? words.w("tomorrow")
    : days < 7 ? new Intl.DateTimeFormat(TAG[words.lang], { weekday: "long" }).format(date) : dayWords(date, words.lang, { month: "long", year: !sameYear(date, now) });
  return words.w("dayAndTime", { day, time: timeOf(date, words.lang) });
}

/** The last call: "today", "yesterday", "Sunday 3 January"; of another year, or long ago, with the year. */
export function lastWhen(iso: string, words: Words, now: Date): string {
  const date = new Date(iso);
  const days = daysBetween(date, now);
  if (days <= 0) return words.w("today");
  if (days === 1) return words.w("yesterday");
  return dayWords(date, words.lang, { weekday: "long", month: "long", year: days > 180 || !sameYear(date, now) });
}
