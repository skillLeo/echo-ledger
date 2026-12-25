# Days off, prayer times and two clocks

Tables and small functions for the day check: is this day off in this country, the next working day for both sides, a
clock time in both cities. No network, no clock of its own, no logging.

## The tables

`data/sources.json` holds every page a row was read from: who published it, the address, the day it was read and, in our
own words, what it says. `data/days/<country>.json` holds one country.

| Field of a row | Meaning |
|---|---|
| `from`, `to` | first and last day off, both counted |
| `day` | which holiday; its names stand in `days` of the same file |
| `where` | the part of the country, for example `["Scotland"]`; missing means the whole country |
| `who` | `everyone`: every employer owes the day by law. `government`: public offices, private firms choose. `banks`: banks only, for a payment that is due |
| `state` | `fixed`: the same date by law. `announced`: the government named the date. `expected`: follows the moon, may move by a day |
| `why` | how the dates follow from the source |
| `sources` | ids in `data/sources.json`; at least one |

`weekend.days` are the usual days off, `weekend.half` the days with half a day's work (missing means none), and
`weekend.by_law` the days every employer owes. Each has its source. `moved` says what happens when a holiday falls on
a weekend.

`years` holds the first and the last year of the table. For a day outside it the answer is "not known", never a guess.

Rules: no source, no row. Never write a date from memory. A day that private firms may choose is never `everyone`. A
moon day is `expected` until a page with the announcement was opened. Names marked in `needs_native_check` wait for a
native reader.
