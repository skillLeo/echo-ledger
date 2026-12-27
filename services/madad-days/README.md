# Days off, prayer times and two clocks

Tables and small functions for the day check: is this day off in this country, the next working day for both sides, a
clock time in both cities, the prayer times of a day and lakh or crore as a help next to a number. No network, no clock
of its own, no logging.

## The tables

`data/sources.json` holds every page a row was read from: who published it, the address, the day it was read and, in our
own words, what it says. `data/days/<country>.json` holds one country.

| Field of a row | Meaning |
|---|---|
| `from`, `to` | first and last day off, both counted |
| `day` | which holiday; its names stand in `days` of the same file |
| `where` | the part of the country, for example `["Scotland"]`; missing means the whole country |
| `who` | a list. `everyone`: public offices, banks and private firms, by law. `private`: private firms only, by the labour law. `government`: public offices. `banks`: banks, for a payment that is due |
| `state` | `fixed`: the same date every year. `announced`: the government named the date. `expected`: follows the moon or a list that is not out yet, and may move by a day |
| `why` | how the dates follow from the source |
| `sources` | ids in `data/sources.json`; at least one. The first one stands on a card as its proof (`days::source`) |

`weekend` holds the usual days off (`days`), the days with half a day's work (`half`, missing means none), the days
every employer owes (`by_law`) and, for one part of a country, `where`. `moved.given_back` says what happens when a
holiday falls on a weekend: `listed` (the day given back is a row), `yes` or `maybe` (the next working day may be off as
well, so say so) or `no`.

`years` holds the first and the last year of the table. For a day outside it the answer is "not known", never a guess.

Rules: no source, no row. Never write a date from memory. A day that private firms may choose is never `everyone`. A
moon day is `expected` until a page with the announcement was opened. Names marked in `needs_native_check` wait for a
native reader.

## Prayer times

`src/prayer.rs` works them out from the place and the day. `data/prayer.json` says how each country does it, with the
page each number comes from: how deep the sun stands, how long the shadow is, or how many minutes after sunset.

- A time is always "about". `margin` says how many minutes a mosque's own calendar may lie outside: 3 where a calendar
  of a whole year was compared, 5 where only some days were.
- A prayer with two ways has a `from` and a `to`, because mosques in that country differ. `one()` gives a single time
  to say only when both lie within ten minutes; otherwise say from when to when.
- "Not known" is an answer: Fajr and Isha in Britain from April to September, Isha in a Ramadan nobody told us about,
  and Isha in Saudi Arabia after the last year of `ramadan.years`.

`tests/official.json` holds printed times of 7 cities on 12 days, and single days of the other countries, each with its
source. Five of the seven calendars are the state's own: Abu Dhabi, Sharjah, Doha, Riyadh and Muscat. A change to a rule
has to stay within 3 minutes of all of them.

## Lakh and crore

`src/money.rs` writes an amount the other way: `plain("2 lakh", 200000)` gives "200,000" and `in_lakh(250000)` gives
"2.5" lakh. It never reads an amount; that is the work of `madad-core`, whose table of number words it uses. When the
word and the amount do not fit together, there is no help.

## Which day "Friday" or "next week" means

`src/said.rs` turns what somebody said into a day, a span of days or two readings, from the day of the call where the
speaker is and the speaker's country. The server does the same in `web/app/Services/Madad/SaidDay.php`. Both read one table,
`data/said_days.json`, and pass one list of lines, `data/said_cases.json`.

- `when(said, on, country)` reads a line: the facts of `madad-core` and the words beside them. `fact(…)` reads one kept fact.
- `Either` means that both days can be meant ("Friday" said on a Friday). `Unclear` means that nobody can say. A check
  stays quiet for both.
- `last_moment(answer)` is the last day that fits the words: the `due` of a promise. "Next week" lasts to Saturday in Saudi
  Arabia and to Sunday everywhere else; a day of the moon gets one day more. "After Eid" has no last day.
- A week in Kuwait, Qatar, Bahrain and Oman ends on Saturday, but Sunday counts there too: one day late is harmless, one
  day early is not. When the country is not known and it is Sunday, nobody knows which week is running: two readings.
- A length counts from the day of the call only when nothing else is named beside it. "Within 14 days of the invoice" and
  "payment ke do din baad" are `Unclear`: nobody said which day the invoice came. A lost date costs one line without a day,
  a wrong one says that somebody broke a promise they kept. "The Friday after next" is `Unclear` too, in all four writings.
- `past` marks a day that is over ("last Friday"); it has no last moment. "Since Monday" is `Unclear`, and so is an Urdu line
  of the past ("Monday ko bhej diya tha"), which the reader's `which_day` knows.
- **The caller keeps finished sentences away in English and Arabic.** No verb is read here: "I sent it on Friday" gives the
  coming Friday, like "I send it on Friday". Ask only about a promise or a plan.
- "11 to 15 January", "11 & 15 January", "January 11 and 15", "January 11, 15 and 20" and "every other Friday" are more than one day: `Unclear`. A
  number with a counted word behind it is no day ("on January 11 and 15 people come"): the list is `counted`, and a word
  that is not in it costs the day, never gives a wrong one.
- "We start on Monday" is Monday; "start" and "end" say a part of a month only with their "of". "Early" is a part of a
  week, a month or a year, and a time of the day beside a day ("early Monday"). So are minutes and hours beside a day ("30
  minutes on Friday"), unless they are counted from it ("2 hours before Friday": `Unclear`).
- Working days ("in five working days") are unclear on purpose: they would need the days off of both sides.

The words in Arabic and Urdu wait for a native reader (`needs_native_check`). After a change to the table copy it to
`web/resources/madad/days/`; a test compares the two.
