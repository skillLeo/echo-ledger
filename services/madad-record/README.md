# madad-record · one call, one record

The "recording app" part of [the contract](../../docs/MADAD_CONTRACT.md) 1.2.0, as rules alone: no network, no clock, no thread, no
logging. The computer app uses this crate; the phone has the same rules in Kotlin and passes the same test files.

```
ear 1 (app) ──┐                         ┌──► messages with numbers ──► windows, web page, relay
ears (relay) ─┼─►  Keeper::take(now, …) ┤
checks (relay)┤    Keeper::tick(now)    └──► jobs: hear again, translate, listen again, a command for the relay
user, app ────┘
```

| Module | What it is |
|---|---|
| `record` | The shapes of the contract: line, fact, card, proof, sentence, deal, call state. Stands alone: use it for everything that reads or makes them |
| `input` | What goes in: `{"in": "...", "data": {...}}` |
| `output` | What comes out: `Out::Send(message)` and `Out::Do(job)`, a job is `{"do": "...", "data": {...}}` |
| `keeper` | The rules |
| `facts` | From words to facts, the same for the app and the relay |

## What the relay sends

No `seq`, no `at_ms`, no `rev`, and no `id` for a new fact. Each result says which exact text it was made from; if that text has
changed since, it is dropped.

Ear 2 has answered (`made_from` is `heard.text`). In time, 1.5 s after the end of the line, its words and facts are taken as they are.
Later the words stay, and until 6 s after the end only another value still opens a doubt:

```json
{"in": "settled", "data": {"line_id": "them-2", "made_from": "I can pay fifteen percent first.",
 "shown": {"text": "I can pay fifteen percent first.", "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": false},
 "facts": [{"id": "them-2/f1", "kind": "percent", "value": 15, "state": "checking", "ears": 1, "tries": 1, "in_heard": [10, 25], "in_shown": [10, 25],
   "sound": [21300, 22100], "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 1}]}]}}
```

News about one fact (`made_from` is `shown.text`; only the words of this fact must still be the same, so two doubts in one line never
wait for each other). `words` are the words that stand there from now on. For `ask` it stays out: the keeper writes "A or B?":

```json
{"in": "fact", "data": {"line_id": "them-2", "made_from": "I can pay fifteen percent first.", "round": 1, "by": "listen_again", "words": "fifty percent",
 "fact": {"id": "them-2/f1", "kind": "percent", "value": 50, "state": "clear", "ears": 3, "tries": 3, "in_heard": [10, 25], "in_shown": [10, 25],
   "sound": [21300, 22100], "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 3}]}}}
```

A translation is only its text. The keeper compares every fact with it, finds the places, asks once more when something is missing, and
marks what still does not fit:

```json
{"in": "translation", "data": {"line_id": "them-2", "made_from": "I can pay fifty percent first.", "text": "أستطيع دفع 50% أولًا."}}
```

A card, a sentence and the deal name every line of this call they stand on, with the exact `shown.text`:

```json
{"in": "card", "data": {"made_from": [{"line_id": "them-9", "text": "So it's four thousand for everything."}],
 "item": {"id": "card-1", "check": 1, "level": "amber", "title_key": "check.price_changed", "file_id": "p_james",
  "vars": {"agreed": {"kind": "amount", "value": 5000, "unit": "SAR"}, "now": {"kind": "amount", "value": 4000, "unit": "SAR"}},
  "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
    "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}],
  "why": {"line_id": "them-9", "fact_id": "them-9/f1"}}}}
```

```json
{"in": "card_gone", "data": {"id": "card-1", "reason": "answered"}}
```

```json
{"in": "say", "data": {"made_from": [{"line_id": "them-9", "text": "So it's four thousand for everything."}],
 "item": {"id": "say-1", "purpose": "reply", "lang": "en", "text": "We agreed 5,000 riyals for the website on 1 December.", "card_id": "card-1", "file_id": "p_james",
  "why": {"line_id": "them-9", "fact_id": "them-9/f1"}}}}
```

## What the relay gets

Every message of the stream, and these jobs. Ear 2 for a finished line; lines of our own user only when a fact, a name or an unsure word
is in them:

```json
{"do": "second_ear", "data": {"line_id": "them-2", "side": "them", "start_ms": 20400, "end_ms": 23800, "lang": "en",
 "heard": "I can pay fifteen percent first.",
 "words": [{"text": "I", "start_ms": 20400, "end_ms": 20520, "conf": 0.99}, {"text": "fifteen", "start_ms": 21300, "end_ms": 21700, "conf": 0.71}],
 "facts": [{"id": "them-2/f1", "kind": "percent", "value": 15, "state": "held", "ears": 1, "tries": 0, "in_heard": [10, 25], "in_shown": [10, 25], "sound": [21300, 22100]}]}}
```

Our user wants it heard again (`round` 2 and more; news of an older round is dropped), or it is over here:

```json
{"do": "stop_listening", "data": {"line_id": "them-2", "fact_id": "them-2/f1", "round": 1}}
```

```json
{"do": "translate", "data": {"line_id": "them-2", "text": "I can pay fifty percent first.", "from": "en", "to": "ar", "keep": []}}
```

After a break the keeper gives the jobs for every line that is still open again.

## What the keeper does by itself

- Numbers, order, the calm rules on moving lines, at most 10 `line.words` a second for each side.
- Every line that began ends, 2 s after a break or a pause at the latest. It settles alone after 1.5 s. `held` and `checking` end after 6.0 s.
- "15% or 50%?" in the words and in the translation, and the red card for it (check 7).
- An open question closes when the side that said it says exactly one of the readings again and both ears hear it, or with a tap.
- Which card is shown, and when: 7, 1, 2, 3, 4, 6, 5, 9, 8; one at a time; at most one new one in 20 s except 7 and 1; one that waited 20 s is dropped.
  `card.not_important`, `card.wrong` and `card.close` close it at once and go on to the relay.
- Before a fact in `why` or in a proof changes, or its line goes, the card and the sentence go first, and offers and yeses that stood on it are
  taken back. Everything of another `file_id` is dropped.
- A late reader gets the last 2 minutes as they were, or a snapshot in parts of at most 64 KiB.
