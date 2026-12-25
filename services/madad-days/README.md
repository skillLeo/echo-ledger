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
| `who` | a list. `everyone`: public offices, banks and private firms, by law. `private`: private firms only, by the labour law. `government`: public offices. `banks`: banks, for a payment that is due |
| `state` | `fixed`: the same date every year. `announced`: the government named the date. `expected`: follows the moon or a list that is not out yet, and may move by a day |
| `why` | how the dates follow from the source |
| `sources` | ids in `data/sources.json`; at least one |

`weekend` holds the usual days off (`days`), the days with half a day's work (`half`, missing means none), the days
every employer owes (`by_law`) and, for one part of a country, `where`. `moved.given_back` says what happens when a
holiday falls on a weekend: `listed` (the day given back is a row), `yes` or `maybe` (the next working day may be off as
well, so say so) or `no`.

`years` holds the first and the last year of the table. For a day outside it the answer is "not known", never a guess.

Rules: no source, no row. Never write a date from memory. A day that private firms may choose is never `everyone`. A
moon day is `expected` until a page with the announcement was opened. Names marked in `needs_native_check` wait for a
native reader.
