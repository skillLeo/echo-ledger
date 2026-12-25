# madad-agreed

"Agreed in this call": which points stand, what is read back, and when both sides said yes. The rules are in
`docs/MADAD_CONTRACT.md` (6.3) and `docs/MADAD_CHECKS.md` (9). A wrong "agreed" is worse than a missed one, so an answer
counts only when every word of it is known to belong to a yes.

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

`Out`: `Changed` (the whole deal; which points were agreed `made_here`; the topics that were agreed `before` this relay was there), `Card` (the green card, once for each agreement), `Gone` (that card leaves),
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
- Their yes is no yes when it is cut off, asks (also without a question mark), names only some of the points, or when the
  same person takes it back within 4 seconds. A value with "about" or "or so" beside it is neither read nor repeated. After "Hmm" or a yes that one ear heard, our user asks again.
- `they_said_yes` counts only while `checks` is `paused` or `off`, and only in `waiting_them`. The proof is of the kind
  `user`: `said_by(&proof)` tells whose yes it is, and a reader must show it as such.
- `data/words.json` is a plain copy of `web/resources/madad/facts/words.json` (a test compares them). `data/live.json`
  says what the panel reads otherwise. `data/answers.json` shows which real yeses are missed.
- `python3 tests/protections.py <empty folder>` takes out every protection once and shows which test falls.
