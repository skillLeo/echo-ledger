// The numbers a few words say, in digits or in words, in English, Arabic and Urdu: "5,000 riyals", "تسعة آلاف ريال",
// "پندرہ فیصد". It is only here to compare the words at a place in a saved call with their fact: words it does not know
// give no number, and then nothing is said against them. It is not the reader of key facts the app uses.

/** 'zero one two' → [[zero, 0], [one, 1], [two, 2]]; a|b are two ways to write the same number. */
const counted = (list, first = 0, step = 1) =>
  list.split(' ').flatMap((names, i) => names.split('|').map((name) => [fold(name), first + i * step]));

const VALUES = new Map([
  ...counted('zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen'),
  ...counted('twenty thirty forty fifty sixty seventy eighty ninety', 20, 10),
  ...counted('صفر واحد|واحدة|أحد|إحدى اثنين|اثنان|اثنا|اثني|اثنتين|اثنتان ثلاثة|ثلاث أربعة|أربع خمسة|خمس ستة|ست سبعة|سبع ثمانية|ثماني|ثمان تسعة|تسع عشرة|عشر'),
  ...counted('عشرين|عشرون ثلاثين|ثلاثون أربعين|أربعون خمسين|خمسون ستين|ستون سبعين|سبعون ثمانين|ثمانون تسعين|تسعون', 20, 10),
  ...counted('مئتين|مئتان|مائتين|مائتان ثلاثمئة|ثلاثمائة أربعمئة|أربعمائة خمسمئة|خمسمائة ستمئة|ستمائة سبعمئة|سبعمائة ثمانمئة|ثمانمائة تسعمئة|تسعمائة', 200, 100),
  ...counted('ألفين|ألفان', 2000),
  ...counted('حادية ثانية ثالثة رابعة خامسة سادسة سابعة ثامنة تاسعة عاشرة', 1), // the hours of the clock: الخامسة is five o'clock
  ...counted('صفر ایک دو تین چار پانچ چھ|چھے سات آٹھ نو دس گیارہ بارہ تیرہ چودہ پندرہ سولہ سترہ اٹھارہ انیس بیس اکیس بائیس تئیس چوبیس پچیس چھبیس ستائیس اٹھائیس انتیس'),
  ...counted('تیس اکتیس بتیس تینتیس چونتیس پینتیس چھتیس سینتیس اڑتیس انتالیس چالیس اکتالیس بیالیس تینتالیس چوالیس پینتالیس چھیالیس سینتالیس اڑتالیس انچاس', 30),
  ...counted('پچاس اکاون باون ترپن چون پچپن چھپن ستاون اٹھاون انسٹھ ساٹھ اکسٹھ باسٹھ تریسٹھ چونسٹھ پینسٹھ چھیاسٹھ سڑسٹھ اڑسٹھ انہتر ستر', 50),
  ...counted('اکہتر بہتر تہتر چوہتر پچھتر چھہتر ستتر اٹھہتر اناسی اسی اکیاسی بیاسی تراسی چوراسی پچاسی چھیاسی ستاسی اٹھاسی نواسی', 71),
  ...counted('نوے اکانوے بانوے ترانوے چورانوے پچانوے چھیانوے ستانوے اٹھانوے ننانوے', 90),
]);
const TIMES = new Map([
  ...['hundred', 'مئة', 'مائة', 'سو'].map((word) => [fold(word), 100]),
  ...['thousand', 'grand', 'k', 'ألف', 'آلاف', 'تلاف', 'ہزار'].map((word) => [fold(word), 1000]),
  ...['lakh', 'لاکھ'].map((word) => [fold(word), 100_000]),
  ...['million', 'مليون', 'ملايين', 'ملین'].map((word) => [fold(word), 1_000_000]),
  ...['crore', 'کروڑ'].map((word) => [fold(word), 10_000_000]),
  ...['billion', 'مليار', 'مليارات', 'ارب'].map((word) => [fold(word), 1_000_000_000]),
]);
/** Words for a part of a number or for less than it. This reader does not count with them. */
const PARTS = new Set('half quarter point dozen نصف نص ربع ثلث إلا فاصلة نقطة ڈیڑھ ڈھائی اڑھائی ساڑھے سوا پونے آدھا آدھے چوتھائی اعشاریہ'.split(' ').map(fold));

/** "In the hundred" is a sign, not a number. */
const PERCENT = /[%٪]|(?:في\s+ال|بال)(?:مئة|مائة|مية)|per\s?cent|فی\s?صد/giu;
/** Words for money and time, by their unit in the contract. */
const UNITS = new Map(
  Object.entries({
    riyal: 'riyal riyals ريال ريالات ریال', dirham: 'dirham dirhams درهم دراهم درہم', dinar: 'dinar dinars دينار دنانير دینار',
    dollar: '$ dollar dollars دولار دولارات ڈالر', rupee: 'rupee rupees روبية روبيات روپے روپیہ', pound: '£ pound pounds جنيه جنيهات پاؤنڈ',
    minute: 'minute minutes دقيقة دقائق منٹ', hour: 'hour hours ساعة ساعات گھنٹہ گھنٹے', day: 'day days يوم أيام دن', week: 'week weeks أسبوع أسابيع ہفتہ ہفتے',
    month: 'month months شهر أشهر شهور مہینہ مہینے', year: 'year years سنة سنوات سال', installment: 'installment installments دفعة دفعات قسط أقساط قسطیں',
  }).flatMap(([unit, words]) => words.split(' ').map((word) => [fold(word), unit])),
);
/** One may name the money, another its country: 9,000 riyals and SAR 9,000 are the same (the shared tables). */
const MONEY = {
  riyal: ['SAR', 'QAR', 'OMR'], dirham: ['AED'], dinar: ['KWD', 'BHD'], dollar: ['USD'], rupee: ['PKR'], pound: ['GBP', 'EGP'],
};

/** Whether two units are the same, or one of them was not said. */
export const sameUnit = (a, b) => !a || !b || a === b || Boolean(MONEY[a]?.includes(b) || MONEY[b]?.includes(a));

/** Letters without vowel marks and hamzas, so أربعة and اربعة are one word. */
function fold(word) {
  return word.normalize('NFD').replace(/[\p{M}ـ]/gu, '').toLowerCase();
}

/** ٣٫٥ and ۳٫۵ → 3.5 */
const westernDigits = (text) =>
  text.replace(/[٠-٩۰-۹]/g, (digit) => digit.charCodeAt(0) & 0xf).replace(/٬/g, ',').replace(/٫/g, '.');

/** 15,000 · 12,499.50 · 1,50,000 · 15.000 · 2.5 */
const DIGITS = String.raw`\d{1,3}(?:,\d{2,3})*,\d{3}(?!\d)(?:\.\d+)?|\d{1,3}(?:\.\d{3})+(?!\d)|\d+(?:\.\d+)?`;

/** One word → { value }, { times }, { part } or nothing; `and` when Arabic writes its "and" in one piece with it: وعشرون, والنصف. */
function numberWord(word) {
  if (/^\d/.test(word)) return { value: Number(word.replaceAll(',', '').replace(/\.(?=\d{3}(?:\.|$))/g, '')) };
  const name = fold(word);
  for (const [start, and] of [['', false], ['و', true], ['ال', false], ['وال', true], ['ب', false], ['ل', false]]) {
    const rest = name.startsWith(start) ? name.slice(start.length) : '';
    if (VALUES.has(rest)) return { value: VALUES.get(rest), and, teen: rest === 'عشر' || (rest === 'عشرة' && !and) };
    if (TIMES.has(rest)) return { times: TIMES.get(rest) };
    if (PARTS.has(rest)) return { part: true };
  }
  return { and: name === 'و', link: name === 'و' || name === 'and' };
}

/**
 * Every number in the text, in its order: 'four or 5,500' → [4, 5500]. Nothing when this reader cannot be sure: a part of
 * a number is said (one and a half), or an unknown word stands before a thousand.
 */
function read(text) {
  const found = [];
  let [total, group, joined, unknown] = [0, null, false, false];
  const end = () => {
    if (group !== null || total > 0) found.push(total + (group ?? 0));
    [total, group] = [0, null];
  };
  const words = westernDigits(text.replace(PERCENT, '%'));
  let to = 0;
  for (const { 0: word, index } of words.matchAll(new RegExp(`${DIGITS}|[\\p{L}\\p{M}]+`, 'gu'))) {
    // A comma or a dash between two numbers: "2000, and 800" and "6,000 - 7,000" are two of them.
    if (/^\s*[,،؛;–—-]\s/.test(words.slice(to, index))) end();
    to = index + word.length;
    const { value, times, part, and, teen, link } = numberWord(word);
    if (part || (times && group === null && total === 0 && unknown)) return undefined;
    unknown = value === undefined && !times && !link;
    if (value !== undefined) {
      // One number: twenty five · one hundred five · خمسة عشر · خمسة وعشرون. Two: nine fifty · one five · خمسة وعشرة.
      const tens = group % 100;
      const fits = group === null || tens === 0 || ((joined || and) && value > 10) || (tens > 19 && value < 10) || (tens < 10 && teen);
      if (!fits) end();
      group = (group ?? 0) + value;
    } else if (times === 100) {
      group = (group ?? 1) * 100;
    } else if (times) {
      total += (group ?? 1) * times;
      group = null;
    } else if (!link) {
      end();
    }
    joined = Boolean(and && link);
  }
  end();
  return found;
}

/** The numbers in the text. Empty when there is none, and also when this reader cannot be sure. */
export const numbersIn = (text) => read(text) ?? [];

/** Minutes after 12: 3:30 → 210. */
const clock = (hour, minute) => (hour % 12) * 60 + minute;

/** The times of day in the text, in minutes after 12: 'at 3:30' → [210], 'nine fifty' → [590], 'nine' → [540]. */
function timesIn(text) {
  const written = [...westernDigits(text).matchAll(/(\d{1,2}):(\d{2})/g)].map(([, hour, minute]) => clock(Number(hour), Number(minute)));
  if (written.length > 0) return written;
  const [first, second, ...more] = numbersIn(text);
  if (first === undefined || more.length > 0) return [];
  // "15 past 3" is 3:15, and "15 to 8" is 7:45.
  const said = second !== undefined && first < 60 && /\p{L}/u.test(text) && text.match(/\d\s+(?:minutes?\s+)?(past|after|to|before)\s+\d/i)?.[1].toLowerCase();
  if (said) return [(clock(second, 0) + (said === 'past' || said === 'after' ? first : 720 - first)) % 720];
  return [second === undefined && first > 99 ? clock(Math.floor(first / 100), first % 100) : clock(first, second ?? 0)];
}

/** The first of two numbers may leave its thousand to the second: 4 to 5 thousand. */
const SHARED = [1, 100, 1000, 100_000, 1_000_000];

/** What the words say of a fact of this kind: for each number in them, whether it is the value. */
function compare({ kind, value, range }, words) {
  if (kind === 'time') return timesIn(words).map((minutes) => minutes === value?.min);
  const numbers = numbersIn(words);
  if (kind === 'date') return numbers.some((number) => number === value?.day) ? [true] : numbers.map(() => false);
  if (numbers.length === 2 && numbers[0] * 100 + numbers[1] === value) return [true]; // nine fifty is 950
  return numbers.map((number) => (range ? SHARED : [1]).some((times) => number * times === value));
}

export const isNumber = ({ kind, value }) => (typeof value === 'number' && kind !== 'month') || ((kind === 'time' || kind === 'date') && Boolean(value));

/** Whether the words say another number than the fact: seven thousand for 9000. Words without a number are never wrong. */
export function saysAnother(fact, words) {
  const said = isNumber(fact) ? compare(fact, words) : [];
  return said.length > 0 && !said.includes(true);
}

/** Whether the words say exactly this value and no other unit: fifteen percent for 15%. */
export function saysTheSame(fact, words) {
  const said = isNumber(fact) ? compare(fact, words) : [];
  const percent = words.search(PERCENT) >= 0;
  const units = [...words.matchAll(/[\p{L}\p{M}]+|[$£]/gu)].map(([word]) => UNITS.get(fold(word)) ?? (/^[A-Z]{3}$/.test(word) ? word : undefined));
  const fits = fact.kind === 'percent' ? !units.some(Boolean) : !percent && units.every((unit) => fact.kind === 'time' || sameUnit(unit, fact.unit));
  return said.length === 1 && said[0] && fits;
}

/** Whether an ear wrote this number in two pieces: "2000, and 800" for 2,800, "8 40,000" for 48,000, "9 to 7,000" for 97,000. */
export function inPieces({ kind, value }, words) {
  const [first, second, ...more] = numbersIn(words);
  if (!['number', 'amount'].includes(kind) || second === undefined || more.length > 0) return false;
  return [first + second, first * 1000 + second, Number(`${first}${second}`)].includes(value);
}

/** The places in the list of the numbers that say this value: one, or two for "nine fifty". Nothing when none does. */
function placesOf({ kind, value }, numbers) {
  for (const [i, number] of numbers.entries()) {
    const next = numbers[i + 1];
    if (kind === 'time') {
      if (clock(number, 0) === value.min || clock(Math.floor(number / 100), number % 100) === value.min) return [i];
      if (clock(number, next) === value.min) return [i, i + 1];
    } else if (kind === 'date' ? number === value.day : SHARED.some((times) => number * times === value)) {
      return [i];
    } else if (number * 100 + next === value) return [i, i + 1];
  }
  return undefined;
}

/**
 * How many of these readings a longer text says, each with a number of its own: two in "15% or 50%?", one in "15%". What
 * this reader cannot tell counts as said: a value that is no number, and a text with a part of a number in it.
 */
export function countSaid(readings, text) {
  const numbers = read(text);
  const count = (list) => {
    const left = [...(numbers ?? [])];
    return list.filter((reading) => {
      if (!numbers || !isNumber(reading)) return true;
      const places = placesOf(reading, left) ?? [];
      for (const i of places) left[i] = NaN;
      return places.length > 0;
    }).length;
  };
  return Math.max(count(readings), count(readings.toReversed()));
}
