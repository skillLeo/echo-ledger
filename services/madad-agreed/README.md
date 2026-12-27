# madad-agreed

"Agreed in this call": which points stand, what is read back, and when both sides said yes. The rules are in
`docs/MADAD_CONTRACT.md` (6.3) and `docs/MADAD_CHECKS.md` (9). A wrong "agreed" is worse than a missed one, so an answer
counts only when the whole line is a known form of a yes.

## Interface

One `Deals` for each call. Every method takes `Now { ms, wall }` and gives a list of `Out`.

| Method | When |
|---|---|
| `state(now, &call_state)` | every `call.state`: the file, the names, and whether `checks` is on (ear 2 hears) |
| `file(now, pick, points)` | the file is open: its topics with their deals and offers |
| `goes_on(now, points)` | the last `agreed.changed` of the app: which points there are and their versions, nothing else of it |
| `line(now, &line)`, `line_gone(now, id)` | every message with a line, also while it is spoken; `line.gone` |
| `said(now, pick, news)` | what the checks give out in one step: `Said` (a value for a topic) or `Unsaid` |
| `read_back(now)`, `i_said_it(now)`, `they_said_yes(now)`, `stop(now)`, `remove(now, item_id)` | the commands `agreed.*` |

`pick()` is the number of the file choice. What was made for an older one is dropped.

`Out`: `Changed` (the whole deal; which points were agreed `made_here`; the topics that were agreed `before` this relay was there), `Card` (the green card, once for each agreement, and again when it stands again), `Gone` (that card leaves),
`ReadBack { points, left_out }` (what to say, and the ids of the points without a clear value), `NothingToRead`,
`WhoseCall` (no file is picked: ask our user first).

## States

| From | What happens | In words | To |
|---|---|---|---|
| `none` | `FirstPoint` | the first point is there | `draft` |
| `none, draft, reading_back, waiting_them, agreed` | `ReadBack` | `agreed.read_back` | `reading_back` |
| `reading_back` | `SaidIt` | our user read all of it, or says so | `waiting_them` |
| `waiting_them` | `BothYes` | their yes, nothing else is open | `agreed` |
| `waiting_them` | `BothYesInPart` | their yes, another point is still open | `draft` |
| `waiting_them` | `NoYes` | another answer | `draft` |
| `reading_back, waiting_them` | `Stop, PointChanged` | `agreed.stop`; a frozen point has a new value or is gone | `draft` |
| `agreed` | `NewOffer, ProofLost` | a new value; a line of the proof is gone or changed | `draft` |
| `none, draft, reading_back, waiting_them` | `ProofLost` | an older agreement of this call lost its proof | the same |
| `draft, agreed` | `NoPoint` | the last point is gone | `none` |
| `draft` | `YesStands` | the line that took their yes back is heard again and does not, and nothing is open | `agreed` |
| `none, draft, reading_back, waiting_them, agreed` | `OtherFile` | another person or project was picked | `none` |

Nothing leads to `waiting_me` (contract 1.3.0).

## Good to know

- A deal is never stored: it is looked up in the lines as they stand. A line that goes takes its deal with it.
- Another file takes everything away. The first file of a call keeps what was said before it, and a topic of the call
  ("c-1") becomes the topic of the file with the same name.
- What is agreed already is not read back again, until somebody says a value for it.
- The `version` of a point only grows, also when a yes is taken back: a reader drops whatever has a lower one.
- A relay that begins in the middle of a call, or was away when our user confirmed a yes by hand, does not know what was
  agreed. The app tells it with its last `agreed.changed`, and only the id, the topic and the version of each point are read.
  Such a point stands in `keeps`: the readers keep what they have of it. It has no item here until a new value is said, and
  leaves `keeps` with a new yes or when our user takes it out. At most 64 of them.
- `data/yes.json` holds the known forms of a yes, and what may stand beside one, before one and behind one. No bad
  word is looked for: what no form covers makes the line no yes. So "my brother agreed", "yes, and the app is free", "five thousand,
  right" and a yes to only one of the points are none. To teach it a new yes, add a form and a row to `data/answers*.json`.
- "Perfect", "hmm" and a yes that one ear heard are no answer: our user asks again. A yes that the ears did not compare
  counts as soon as a plain "yes" follows, or when the words of both ears are there and both are a whole yes. A line with more
  than 32 values is none. A yes without a sound is none.
- What the same person says within 4 seconds behind the yes is read by the same forms (`data/next-lines.json`): a thank you,
  the value again or "when can you start?" changes nothing, everything else opens it again. "I take that back" does so at
  any time, a plain "no" for 30 seconds. Such a "no" is about something else only when the line before it is a question of our
  user that he has ended and that names something else: "anything else", a thing of the list `other_thing` ("do you need the
  hosting?") or another point of the call. One word in it that `else_words` in `data/live.json` does not have makes it a question
  about the deal ("do you want to move forward?"), and so does a hosting in the deal itself. `data/questions.json` shows both kinds.
- What stands within 4 seconds behind a yes counts for that yes, also when another yes stands between. Later on one line takes
  back one yes, the last one that stood when it was said; a "no" also an earlier one whose point the question names. When that line is heard again as something else, or
  goes, the agreement stands again with its card, unless our user has pressed "Read back" for the point since then.
- When only the tap `i_said_it` says that our user read the points, no other number may stand between the press and their
  yes, whenever it comes. A number that is an open question waits.
- A price without a `per` is paid once, so "5,000 a month", "per month it is 5,000" or "from 14 January per month it is 5,000" beside it is a new offer. The other way round "5,000" is short for it.
- A value with "about" or "or so" beside it is neither read nor repeated.
- `they_said_yes` counts only while `checks` is `paused` or `off`, and only in `waiting_them`. The proof is of the kind
  `user`: `said_by(&proof)` tells whose yes it is, and a reader must show it as such.
- `data/words.json` is a plain copy of `web/resources/madad/facts/words.json` (a test compares them). `data/live.json`
  says what the panel reads otherwise. `data/answers*.json` show which real yeses are missed.
- `python3 tests/protections.py <empty folder>` takes out every protection once and shows which test falls.
