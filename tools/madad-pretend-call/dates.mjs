// Whether the date on a card is the day somebody said: "the 15th", "on Friday", "tomorrow", "in two weeks". Words that
// say no day, such as "after Eid", cannot be compared here, and then nothing is said against the date.

const DAY_MS = 86_400_000;
const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
/** The weekend of each country the day tables know, as Date counts: 0 is Sunday. */
const WEEKENDS = { SA: [5, 6], QA: [5, 6], KW: [5, 6], BH: [5, 6], OM: [5, 6], AE: [6, 0], PK: [6, 0], GB: [6, 0], US: [6, 0] };
/** How many days from today each word can mean. kal is yesterday or tomorrow, parson two days from today to either side. */
const DAYS = { today: [0], tomorrow: [1], yesterday: [-1], 'day after tomorrow': [2], kal: [1, -1], parson: [2, -2] };

/** Whether this day is a weekend there; undefined for a country that is not in the list. */
export const isWeekend = (date, country) => WEEKENDS[country]?.includes(new Date(date).getUTCDay());

/** The seven dates of the week this day is in, Monday to Sunday. */
export function weekOf(date) {
  const monday = Date.parse(date) - ((new Date(date).getUTCDay() + 6) % 7) * DAY_MS;
  return Array.from({ length: 7 }, (_, i) => new Date(monday + i * DAY_MS).toISOString().slice(0, 10));
}

/** The date in a time zone, 2027-01-15; undefined for a zone nobody knows. */
function dateIn(timeZone, moment) {
  try {
    return new Intl.DateTimeFormat('sv-SE', { timeZone }).format(moment);
  } catch {
    return undefined;
  }
}

/** The dates it is at this moment: where the app runs, and where each side is. Near midnight these are two. */
export function datesOf(wall, sides) {
  const there = Object.values(sides).map(({ tz }) => tz && dateIn(tz, Date.parse(wall)));
  return [...new Set([wall.slice(0, 10), ...there])].filter(Boolean);
}

/** `months` after a date; the 31st becomes the last day of a shorter month. */
function monthsAfter(date, months) {
  const [year, month, day] = date.split('-').map(Number);
  const last = new Date(Date.UTC(year, month + months, 0)).getUTCDate();
  return Date.UTC(year, month - 1 + months, Math.min(day, last));
}

/** Whether `date` is the day this fact says, when it is `today`. `beside` are the other facts of the line: Friday the 15th. */
export function isTheDay(date, { kind, value, unit, soft }, today, beside = []) {
  const [year, month, day] = date.split('-').map(Number);
  const ahead = (Date.parse(date) - Date.parse(today)) / DAY_MS;
  const near = (days, more = 0) => ahead >= Math.floor(days) - more && ahead <= Math.ceil(days) + more;
  if (kind === 'date' && value.month !== 'ramadan') {
    const soon = value.year === undefined ? ahead >= 0 && ahead <= 366 : year === value.year;
    return day === value.day && (value.month === undefined || month === value.month) && soon;
  }
  if (kind === 'month') return month === value;
  if (kind === 'weekday') {
    const dated = beside.some((other) => other.kind === 'date' && isTheDay(date, other, today));
    return WEEKDAYS[new Date(date).getUTCDay()] === value && ahead >= 0 && (ahead < 14 || dated);
  }
  if (kind === 'day') {
    if (value === 'next week') return ahead > 0 && ahead < 14;
    if (value === 'next month') return new Date(monthsAfter(today, 1)).getUTCMonth() + 1 === month && ahead > 0 && ahead < 62;
    return DAYS[value].includes(ahead);
  }
  if (kind === 'duration') {
    const more = soft ? 3 : 0;
    if (unit === 'minute' || unit === 'hour') return ahead >= 0 && ahead <= Math.ceil(value / (unit === 'hour' ? 24 : 1440));
    if (unit === 'day' || unit === 'week') return near(value * (unit === 'week' ? 7 : 1), more);
    if ((unit === 'month' || unit === 'year') && Number.isInteger(value)) {
      return near((monthsAfter(today, value * (unit === 'year' ? 12 : 1)) - Date.parse(today)) / DAY_MS, more);
    }
  }
  return true;
}
