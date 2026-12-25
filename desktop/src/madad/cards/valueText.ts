// A value of a card or of the deal as a person reads it: "5,000 SAR", «5 ريالات», "after Maghrib". The digits are 0-9;
// localDigits() in bidi.ts turns them where the person wants the row's own. What cannot be read gives `undefined`, so the
// place stays empty: never a guess, never "NaN". The tables are here and not in call.json because they are grammar: which
// form of a word stands behind which number.
import type { CardValue } from "../store/events";
import type { WindowLang } from "../words";

type In<T> = Record<WindowLang, T>;

const MONTHS: In<readonly string[]> = {
  en: ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"],
  ar: ["يناير", "فبراير", "مارس", "أبريل", "مايو", "يونيو", "يوليو", "أغسطس", "سبتمبر", "أكتوبر", "نوفمبر", "ديسمبر"],
  ur: ["جنوری", "فروری", "مارچ", "اپریل", "مئی", "جون", "جولائی", "اگست", "ستمبر", "اکتوبر", "نومبر", "دسمبر"],
};
const WEEKDAYS = ["sunday", "monday", "tuesday", "wednesday", "thursday", "friday", "saturday"] as const;
const WEEKDAY: In<readonly string[]> = {
  en: ["Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"],
  ar: ["الأحد", "الإثنين", "الثلاثاء", "الأربعاء", "الخميس", "الجمعة", "السبت"],
  ur: ["اتوار", "پیر", "منگل", "بدھ", "جمعرات", "جمعہ", "ہفتہ"],
};

/** Words that are the whole value, by kind. */
const PLAIN: Record<string, Record<string, In<string>>> = {
  day: {
    today: { en: "today", ar: "اليوم", ur: "آج" },
    tomorrow: { en: "tomorrow", ar: "غدًا", ur: "آنے والا کل" },
    yesterday: { en: "yesterday", ar: "أمس", ur: "گزرا ہوا کل" },
    "day after tomorrow": { en: "the day after tomorrow", ar: "بعد غد", ur: "آنے والے پرسوں" },
    // One Urdu word for two days: both are said, because nobody knows yet which one was meant.
    kal: { en: "yesterday or tomorrow", ar: "أمس أو غدًا", ur: "کل (گزرا ہوا یا آنے والا)" },
    parson: { en: "two days ago or in two days", ar: "قبل يومين أو بعد يومين", ur: "پرسوں (گزرے ہوئے یا آنے والے)" },
    "next week": { en: "next week", ar: "الأسبوع القادم", ur: "اگلے ہفتے" },
    "next month": { en: "next month", ar: "الشهر القادم", ur: "اگلے مہینے" },
  },
  per: {
    hour: { en: "every hour", ar: "كل ساعة", ur: "ہر گھنٹے" },
    day: { en: "every day", ar: "كل يوم", ur: "ہر دن" },
    week: { en: "every week", ar: "كل أسبوع", ur: "ہر ہفتے" },
    month: { en: "every month", ar: "كل شهر", ur: "ہر مہینے" },
    year: { en: "every year", ar: "كل سنة", ur: "ہر سال" },
    piece: { en: "per piece", ar: "للقطعة", ur: "فی عدد" },
  },
  not: { not: { en: "not", ar: "لا", ur: "نہیں" } },
  yesno: {
    yes: { en: "yes", ar: "نعم", ur: "ہاں" },
    no: { en: "no", ar: "لا", ur: "نہیں" },
    "not yet": { en: "not yet", ar: "ليس بعد", ur: "ابھی نہیں" },
  },
};

/** What can stand after "after" and "before". */
const MOMENT: Record<string, Record<string, In<string>>> = {
  prayer: {
    fajr: { en: "Fajr", ar: "الفجر", ur: "فجر" },
    dhuhr: { en: "Dhuhr", ar: "الظهر", ur: "ظہر" },
    asr: { en: "Asr", ar: "العصر", ur: "عصر" },
    maghrib: { en: "Maghrib", ar: "المغرب", ur: "مغرب" },
    isha: { en: "Isha", ar: "العشاء", ur: "عشاء" },
  },
  event: {
    ramadan: { en: "Ramadan", ar: "رمضان", ur: "رمضان" },
    eid: { en: "Eid", ar: "العيد", ur: "عید" },
    "national day": { en: "National Day", ar: "اليوم الوطني", ur: "قومی دن" },
  },
};
const BESIDE: Record<string, In<(moment: string) => string>> = {
  after: { en: (m) => `after ${m}`, ar: (m) => `بعد ${m}`, ur: (m) => `${m} کے بعد` },
  before: { en: (m) => `before ${m}`, ar: (m) => `قبل ${m}`, ur: (m) => `${m} سے پہلے` },
};

/** Behind an amount: 500 riyals per month. */
const EACH: Record<string, In<string>> = {
  hour: { en: "per hour", ar: "في الساعة", ur: "فی گھنٹہ" },
  day: { en: "per day", ar: "في اليوم", ur: "فی دن" },
  week: { en: "per week", ar: "في الأسبوع", ur: "فی ہفتہ" },
  month: { en: "per month", ar: "في الشهر", ur: "فی مہینہ" },
  year: { en: "per year", ar: "في السنة", ur: "فی سال" },
  piece: { en: "per piece", ar: "للقطعة", ur: "فی عدد" },
};

/** English and Urdu: one, more. Arabic: 100 and 5,000 · 3 to 10 · 11 to 99. */
interface Noun {
  en: readonly [one: string, more: string];
  ar: readonly [hundred: string, few: string, many: string];
  ur: readonly [one: string, more: string];
}
const MONEY: Record<string, Noun> = {
  riyal: { en: ["riyal", "riyals"], ar: ["ريال", "ريالات", "ريالًا"], ur: ["ریال", "ریال"] },
  dirham: { en: ["dirham", "dirhams"], ar: ["درهم", "دراهم", "درهمًا"], ur: ["درہم", "درہم"] },
  dinar: { en: ["dinar", "dinars"], ar: ["دينار", "دنانير", "دينارًا"], ur: ["دینار", "دینار"] },
  dollar: { en: ["dollar", "dollars"], ar: ["دولار", "دولارات", "دولارًا"], ur: ["ڈالر", "ڈالر"] },
  rupee: { en: ["rupee", "rupees"], ar: ["روبية", "روبيات", "روبية"], ur: ["روپیہ", "روپے"] },
  pound: { en: ["pound", "pounds"], ar: ["جنيه", "جنيهات", "جنيهًا"], ur: ["پاؤنڈ", "پاؤنڈ"] },
};
/** The money of a country. Without a country's name it is the Saudi riyal, as the design writes it. English shows the code. */
const CODES: Record<string, readonly [money: string, ar?: string, ur?: string]> = {
  SAR: ["riyal"],
  QAR: ["riyal", "قطري", "قطری"],
  OMR: ["riyal", "عُماني", "عمانی"],
  YER: ["riyal", "يمني", "یمنی"],
  AED: ["dirham", "إماراتي", "اماراتی"],
  MAD: ["dirham", "مغربي", "مراکشی"],
  KWD: ["dinar", "كويتي", "کویتی"],
  BHD: ["dinar", "بحريني", "بحرینی"],
  JOD: ["dinar", "أردني", "اردنی"],
  IQD: ["dinar", "عراقي", "عراقی"],
  USD: ["dollar", "أمريكي", "امریکی"],
  CAD: ["dollar", "كندي", "کینیڈین"],
  AUD: ["dollar", "أسترالي", "آسٹریلوی"],
  PKR: ["rupee", "باكستاني", "پاکستانی"],
  INR: ["rupee", "هندي", "بھارتی"],
  GBP: ["pound", "إسترليني", "برطانوی"],
  EGP: ["pound", "مصري", "مصری"],
};

/** As Noun; Arabic says one and two without a digit. */
const LASTS: Record<string, Noun & { alone: readonly [one: string, two: string] }> = {
  minute: { en: ["minute", "minutes"], ar: ["دقيقة", "دقائق", "دقيقة"], alone: ["دقيقة واحدة", "دقيقتان"], ur: ["منٹ", "منٹ"] },
  hour: { en: ["hour", "hours"], ar: ["ساعة", "ساعات", "ساعة"], alone: ["ساعة واحدة", "ساعتان"], ur: ["گھنٹہ", "گھنٹے"] },
  day: { en: ["day", "days"], ar: ["يوم", "أيام", "يومًا"], alone: ["يوم واحد", "يومان"], ur: ["دن", "دن"] },
  week: { en: ["week", "weeks"], ar: ["أسبوع", "أسابيع", "أسبوعًا"], alone: ["أسبوع واحد", "أسبوعان"], ur: ["ہفتہ", "ہفتے"] },
  month: { en: ["month", "months"], ar: ["شهر", "أشهر", "شهرًا"], alone: ["شهر واحد", "شهران"], ur: ["مہینہ", "مہینے"] },
  year: { en: ["year", "years"], ar: ["سنة", "سنوات", "سنة"], alone: ["سنة واحدة", "سنتان"], ur: ["سال", "سال"] },
  installment: { en: ["installment", "installments"], ar: ["قسط", "أقساط", "قسطًا"], alone: ["قسط واحد", "قسطان"], ur: ["قسط", "قسطیں"] },
};

const NUMBER = new Intl.NumberFormat("en", { maximumFractionDigits: 10 });
/** Money that is not whole: 4,500.50. */
const CENTS = new Intl.NumberFormat("en", { minimumFractionDigits: 2, maximumFractionDigits: 10 });
const ARABIC = new Intl.PluralRules("ar");

/** Only the table's own entries: a unit called "constructor" is no unit. */
const from = <T>(table: Record<string, T>, key: unknown): T | undefined => (typeof key === "string" && Object.hasOwn(table, key) ? table[key] : undefined);
const isNumber = (value: unknown): value is number => typeof value === "number" && Number.isFinite(value);
const whole = (value: unknown, least: number, most: number): value is number => Number.isInteger(value) && (value as number) >= least && (value as number) <= most;

/** 0: 100 and 5,000 (also 1, 2 and 1.5) · 1: 3 to 10 · 2: 11 to 99. */
function arabicForm(value: number): 0 | 1 | 2 {
  const form = ARABIC.select(Math.abs(value));
  return form === "few" ? 1 : form === "many" ? 2 : 0;
}

function nounFor(noun: Noun, value: number, lang: WindowLang): string {
  return lang === "ar" ? noun.ar[arabicForm(value)] : noun[lang][Math.abs(value) === 1 ? 0 : 1];
}

function money(value: number, unit: string | undefined, lang: WindowLang): string {
  const number = (Number.isInteger(value) ? NUMBER : CENTS).format(value);
  if (!unit) return number;
  const code = from(CODES, unit);
  if (code && lang !== "en") {
    const [name, ar, ur] = code;
    const noun = nounFor(MONEY[name], value, lang);
    if (lang === "ur") return ur ? `${number} ${ur} ${noun}` : `${number} ${noun}`;
    if (!ar) return `${number} ${noun}`;
    // The country's word goes with its noun: ريال قطري · ريالات قطرية · ريالًا قطريًا · روبية هندية.
    const form = arabicForm(value);
    return `${number} ${noun} ${ar}${form === 1 || name === "rupee" ? "ة" : form === 2 ? "ًا" : ""}`;
  }
  const plain = from(MONEY, unit);
  // A code we have no words for is shown as it came.
  return `${number} ${plain ? nounFor(plain, value, lang) : unit}`;
}

function lasts(value: number, unit: string | undefined, lang: WindowLang): string {
  const noun = from(LASTS, unit);
  if (!noun) return unit ? `${NUMBER.format(value)} ${unit}` : NUMBER.format(value);
  if (lang === "ar" && (value === 1 || value === 2)) return noun.alone[value - 1];
  return `${NUMBER.format(value)} ${nounFor(noun, value, lang)}`;
}

/** Minutes after 12 o'clock. Urdu writes AM and PM, as the design does. */
function clock(min: number, half: "am" | "pm" | undefined, lang: WindowLang): string {
  const time = `${Math.floor(min / 60) || 12}:${String(min % 60).padStart(2, "0")}`;
  if (!half) return time;
  return `${time} ${lang === "ar" ? { am: "ص", pm: "م" }[half] : half.toUpperCase()}`;
}

function ordinal(day: number): string {
  const end = day > 10 && day < 14 ? "th" : (["th", "st", "nd", "rd"][day % 10] ?? "th");
  return `the ${day}${end}`;
}

function date({ day, month, year }: { day: number; month?: number | "ramadan"; year?: number }, lang: WindowLang): string | undefined {
  if (!whole(day, 1, 31)) return undefined;
  if (month === undefined) return { en: ordinal(day), ar: `يوم ${day}`, ur: `${day} تاریخ` }[lang];
  const name = month === "ramadan" ? MOMENT.event.ramadan[lang] : whole(month, 1, 12) ? MONTHS[lang][month - 1] : undefined;
  return name && [day, name, year].filter((part) => part !== undefined).join(" ");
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
      const amount = money(given.value, given.unit, lang);
      const each = from(EACH, given.per);
      return each ? `${amount} ${each[lang]}` : amount;
    }
    case "number":
      return isNumber(given.value) ? [NUMBER.format(given.value), given.unit].filter(Boolean).join(" ") : undefined;
    case "percent":
      return isNumber(given.value) ? `${NUMBER.format(given.value)}%` : undefined;
    case "duration":
      return isNumber(given.value) ? lasts(given.value, given.unit, lang) : undefined;
    case "time":
      return whole(given.value.min, 0, 719) ? clock(given.value.min, given.value.half, lang) : undefined;
    case "date":
      return date(given.value, lang);
    case "weekday":
      return WEEKDAY[lang][WEEKDAYS.indexOf(given.value)];
    case "month":
      return whole(given.value, 1, 12) ? MONTHS[lang][given.value - 1] : undefined;
    case "prayer":
    case "event": {
      const moment = from(MOMENT[given.kind], given.value)?.[lang];
      const beside = from(BESIDE, given.unit);
      return moment && beside ? beside[lang](moment) : moment;
    }
    case "day":
    case "per":
    case "not":
    case "yesno":
      return from(PLAIN[given.kind], given.value)?.[lang];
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
  const cut = (name: string) => (short && lang === "en" ? name.slice(0, 3) : name);
  return [weekday && cut(WEEKDAY[lang][day.getUTCDay()]), d, cut(MONTHS[lang][m - 1]), year && y].filter(Boolean).join(" ");
}

/** A time of the clock, "17:20": 5:20 PM. */
export function timeText(time: string, lang: WindowLang): string | undefined {
  const parts = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(time);
  if (!parts) return undefined;
  const hour = Number(parts[1]);
  return clock((hour % 12) * 60 + Number(parts[2]), hour < 12 ? "am" : "pm", lang);
}
