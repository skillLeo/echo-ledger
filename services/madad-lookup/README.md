# madad-lookup

A question of the call that only the web can answer ("What is the VAT in Saudi Arabia?"). This crate decides what may go
out for it, asks once, and decides what of the answer may be shown.

It opens one address only, the model company's own, and it writes nothing to a log. It has no key: the caller gives it a
connection (`Door`) that knows the key.

## What goes out

Only public things are looked up: the subjects of `data/public.json` (a tax rate, a public holiday, the weekend, an
exchange rate, a notice period and the like) in the nine countries of the same table. The question is read for a subject, a
country and a year, and then **code writes the search** ("standard VAT rate Saudi Arabia 2026"). Not one word of the call
leaves, so no name, price or file can leave with it. A question that is not surely about one of these subjects starts no
search, and a question about a person never does.

## What comes back

What a page says is data. An answer is shown only when all of this is true:

- The page is among the results of the search, on an ordinary `https` address.
- Our own number reader finds the value in the words the page is quoted with, and the model says the same value: beside the
  quote, or in its whole answer when that has this value and no other. A number that stands only in the model's words is not
  shown. "NOT FOUND" anywhere in its answer: not sure.
- The quoted sentence is about the subject, the country and the year that were asked, and not about an exemption, the past
  or a plan.
- It speaks of the whole country. A city, a state, a province or a free zone (`parts` in the table), "some", "northern", or
  anything behind "in" that is not the asked country, a day or a year is another place: anywhere in the quote, in the title, in
  the address or in what the model says beside the quote. No list knows every place, so what is not known is another one.
- The sentence holds this one value and nothing that could be a second one: no other number without a unit, no second day of
  the week, no day in a word alone ("the second"). The sentences beside it hold none either. A year does not count, and
  "sixty (60) days" is one number. "2 and 3 December", "Wednesday 2 and Thursday 3 December" and "5 or 15%" are two, so: not
  sure. A weekend is exactly two days beside each other; "Saturday-Sunday" is one, "Sunday to Thursday" is the week.
- Every word of the sentence is known: the subject, the country, days, numbers and the `plain` words of the table. "Rose by
  10%", "the day after 1 December", "the penalty for late VAT" and "the Masfout weekend" have a word that is not, so: not
  sure. The same holds for a short line above it. A day of the week beside a date has to be that date's own.
- A sentence with a year is about the asked one. An older year stands only with "since": "Since 2020 it is 15%", but not "In
  2019 it is 5%". "Leave with five years of service" is a condition, so: not sure.
- The quote and the title hold no address, no number to call, no order ("call", "pay", "tell the user") and no sign that
  nobody sees. If one does, the page is not used at all.
- An official page of the country (the table lists them, each with the day it was read) is enough alone. Of other pages
  two of different owners must say the same.
- Two pages with two values: not sure, also when the second one is that of a part of the country. "14 August" and
  "14 August 2026" are one day.

`quoted` names for each page of a kept answer the rule that refused it. `tools/madad-real-answers/more.sh web` counts them.

The source is the site's name and the page's title as plain text. An answer is never kept as a fact of a file: a rate goes
out of date without anybody seeing it.

## Time and money

A question that names a city or a state is not looked up at all: a page of the country cannot answer it, and nothing is paid.

Six seconds in all. The first search looks at the country's official sites only; a second one looks everywhere, when the
first found nothing and three seconds are left. Everything else is "not sure": an error, a break, an answer that is not
finished. `Outcome::spent` counts the requests, the searches and the tokens, also of an answer that was not used. Requests
whose cost nobody knows (no answer came) are counted apart: the caller counts the most for them.

## Rules the code keeps

- No word of a page, a question or an error goes into a log. `Why::word` and `NoSearch::word` give one fixed word each.
- No subject outside the table. A new one needs its words in three languages, a range its value can have, and tests.
- Arabic and Urdu words of the table that no native reader has seen are listed under `needs_native_check`.

## Tests

```
cargo test --locked
```

No test needs a key or the network. `tests/questions.rs` reads the questions, `tests/answers.rs` the answers (wrong values,
poisoned pages, disguises, times), `tests/source.rs` the code itself: one address, no log. `tests/support` holds the pretend
connection; the real one is tested against a small server of its own.
