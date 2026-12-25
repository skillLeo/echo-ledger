# Madad contract · one line, one record · version 1.0.0

Status: **frozen** (1.0.0). It changes only with a new version number, one line "why" in the change list at the end, and a note to
every part that reads it. Additions that old readers can ignore raise the
middle number (1.1.0); anything an old reader would misread raises the first number (2.0.0) and is not allowed before the launch.

This is the single shape for a spoken line while a call runs: what the hearing engines produce, what the call window, the phone and the
web page paint, what the checks, the "say this" sentence and the agreement read, and what a saved call holds. It is the "one record per
line" of GT-11; there is no second record.

Samples of every message, read by the tests of every part: `docs/madad-samples/`. Machine check: `docs/madad-contract.schema.json`.
The pretend call that plays saved calls as these messages: `tools/madad-pretend-call/`.

---

## 1. Words used here

| Word | Meaning |
|---|---|
| call | one recording with captions. Id: `call` (string, unique, never reused) |
| side | `me` (the user, today's `Channel::Mic`) or `them` (the other person or people, today's `Channel::System`) |
| line | one sentence or turn of one side, from its first word to its end. Today's code calls it a turn |
| fact | a piece of a line that can hurt when it is wrong: an amount, a percent, a date, a day, a time, a name, a yes or no, a count |
| ear 1 | the engine that writes the words live |
| ear 2 | a second engine that hears every finished line again |
| listen again | up to 3 more tries on the sound of one fact, at most 6 s in all; the last try may be a judge that hears |
| producer | the part that sends messages (the desktop core, the relay, the server, the pretend call) |
| reader | a part that receives them (the call window, the phone, the web page, the checks, the agreement, a test) |

## 2. Rules that never change

1. **The recording clock.** Every time (`at_ms`, `start_ms`, `end_ms`, word times, proof minutes of this call) is in whole milliseconds
   on the recording's own clock: 0 is the first sample of the recording. So every line can be found and played in the recording.
   Wall-clock time appears only in `call.state.data.started_at` (ISO 8601 with offset).
2. **Text positions are UTF-16 code units**, counted the way JavaScript counts `string.length`, half-open `[from, to)`, into the exact
   string they belong to (`heard.text`, `shown.text` or `translation.text`). Rust and Kotlin readers convert; they never count bytes or
   characters. Otherwise the red line lands on the wrong Arabic letters.
3. **`heard` never changes** after `line.final`. `shown` is what is painted. It differs from `heard` only after one correction
   (`line.corrected`), at most once per line, and only by the listen-again loop. No language model ever rewrites what was heard.
4. **Only `clear` facts are used.** The translated voice, the checks, the "say this" sentence, the agreement and the memory may use a
   fact only while its state is `clear`. A fact in any other state may be painted, never acted on.
5. **No quote, no card.** Every card and every sentence carries `why` (the fact and line it came from). Dates, minutes, pages, file
   names and quotes in a card come from stored data, never from a language model.
6. **The words of a call are private.** Messages carry them; logs, the board, cards, test names and error reports never do. Logs keep
   ids, states, counts and times only.
7. **Readers are forgiving.** An unknown field is ignored. An unknown message type is ignored. A missing optional field means "not known".
   A reader never fails a whole call because of one message; it skips that message and counts it.

## 3. The message envelope

Every message, on every path (core to window, relay to app, server to web page, saved call on disk), is one JSON object:

```json
{"v": 1, "seq": 1181, "type": "line.final", "call": "c_7f3k", "at_ms": 259380, "data": { … }}
```

| Field | Type | Rule |
|---|---|---|
| `v` | integer | envelope version, always `1` in contract 1.x |
| `seq` | integer | per call, starts at 1, grows by exactly 1 with every message the producer sends for this call, never reused |
| `type` | string | one of section 6 (or `call.snapshot`, section 7) |
| `call` | string | the call id |
| `at_ms` | integer | recording clock when the producer made the message; never goes down within a call |
| `data` | object | the payload of that type |

- A reader keeps the highest `seq` it applied. A message with a `seq` at or below it is a repeat: ignore it. A `seq` more than one
  above it means messages were lost: ask for a catch-up from the last applied `seq` (section 7) and do not apply messages out of order.
- One message is at most 64 KiB. A line's `heard.text` is at most 2,000 UTF-16 code units; a longer turn is cut into lines.

## 4. The line record

Messages that carry a whole line carry this record. Optional fields are marked `?`.

```json
{
  "id": "them-142",
  "side": "them",
  "n": 142,
  "start_ms": 256040,
  "end_ms": 259380,
  "lang": "ar",
  "dialect?": "gulf",
  "speaker?": "s2",
  "heard": {
    "text": "إذن سبعة آلاف ريال لكل شيء",
    "engine": "ear1",
    "conf?": 0.71,
    "words?": [{"text": "سبعة", "at": [4, 8], "start_ms": 256610, "end_ms": 257020, "conf": 0.48}]
  },
  "shown": {"text": "إذن تسعة آلاف ريال لكل شيء", "corrected": true, "by?": "listen_again"},
  "ear2?": {"text": "إذن تسعة آلاف ريال لكل شيء", "ms": 640, "agrees": false},
  "translation?": {"lang": "en", "text": "So it's nine thousand riyals for everything", "state": "settled"},
  "state": "clear",
  "facts": [
    {"id": "them-142/f1", "kind": "amount", "value": 9000, "unit": "SAR",
     "in_heard": [4, 20], "in_shown": [4, 20], "in_translation?": [8, 28],
     "state": "clear", "readings": [7000, 9000], "tries": 2}
  ],
  "rev": 5
}
```

| Field | Rule |
|---|---|
| `id` | `"<side>-<n>"`. Stable for the whole call. Never reused, also not after a line is removed |
| `n` | the side's line number, from 1, in the order lines started |
| `start_ms`, `end_ms` | the line's sound on the recording clock; `end_ms` is set from `line.final` on |
| `lang` | language as heard: `ar`, `ur`, `en`, or another two-letter code. `dialect?` only when the engine says it (`gulf`, `saudi`, `egypt`, `levant`, …) |
| `speaker?` | a label when the engine separates voices on one side (`s1`, `s2`). Never a person's name |
| `heard.text` | the words as ear 1 finished them. Fixed from `line.final` on |
| `heard.engine` | the role that wrote it: `ear1`. Engine and vendor names never appear in a reader's screen; producers may add `meta.src` for the Lab, readers ignore it |
| `heard.conf?` | ear 1's confidence for the line, 0 to 1, when the engine gives one |
| `heard.words?` | words with their place in `heard.text`, times and confidence. Producers send them when the engine gives them; listen again and "Hear it" need them |
| `shown` | what the window paints. Equal to `heard` until `line.corrected`; then `corrected: true` and `by: "listen_again"` |
| `ear2?` | ear 2's own text for the finished line, `ms` from the line's end to ear 2's answer, `agrees` = same facts and same words after normal spelling rules |
| `translation?` | the translation into the reader's language: `state` is `moving` (may still change) or `settled` (fixed unless a fact changes) |
| `state` | the line's state, section 5 |
| `facts` | every fact found in the line, in text order. Empty list when there is none |
| `rev` | the line's revision: 1 at the first message about it, +1 with every message that changes it |

### A fact

| Field | Rule |
|---|---|
| `id` | `"<line id>/f<k>"`, k from 1 in text order. Stable |
| `kind` | `amount`, `percent`, `date`, `day`, `time`, `name`, `yesno`, `count` |
| `value` | the value in a normal form: a number for amount, percent and count; `"YYYY-MM-DD"` for a date; `"mon"`…`"sun"` for a day; `"HH:MM"` (24 h) or `{"after": "maghrib"}` for a time; the written form for a name; `true`/`false` for yes or no. While not clear: the current best reading |
| `unit?` | for an amount, the money as ISO 4217 (`SAR`, `AED`, `PKR`, `USD`, …), or the thing counted (`pages`, `cartons`) |
| `in_heard`, `in_shown`, `in_translation?` | UTF-16 ranges of the fact in each text |
| `state` | `held`, `checking`, `clear`, `ask`, `unsure` (section 5) |
| `readings` | every value the ears or tries heard, in the order they came, without repeats. One value when everyone agreed |
| `tries` | listen-again tries so far, 0 to 3 |
| `question?` | only in `ask`: `{"lang": "en", "text": "One-five or five-zero?", "meaning?": {"lang": "ar", "text": "…"}}` |

## 5. States

```
line:  moving ──► held ──► clear                       everything is fine, most lines
                     └──► checking ──► clear           the red line comes and goes away
                              ├──► ask ──► clear       question shown, answer heard or tapped
                              └──► unsure              an ordinary word that stayed open, no question
```

- **moving**: words are still coming (`line.words`). Painted grey. Not a fact yet.
- **held**: the line is finished; a fact in it waits for ear 2. Painted grey a little longer. Nothing may act on it.
- **checking**: ear 2 or ear 1's confidence disagreed on a fact; listen again runs. Red word, red wavy line, "Listening again".
- **clear**: settled. White. A line is `clear` only when every fact in it is `clear`.
- **ask**: after the last try the fact is still open and it is a price, date, name or "no": both readings and one short question.
- **unsure**: an ordinary word stayed open after the tries. No question. Painted red wavy only when pointed at.

The line's state is the "worst" of its facts in this order: `ask` > `checking` > `unsure` > `held` > `clear`; with no facts a finished line
is `clear`. Time limits: `held` → an answer within 1.2 s for 95 of 100 lines; `checking` → `clear` or `ask` within 6.0 s (half within
2.5 s). A fact never stays `checking` longer than 6.0 s: the producer then sends `fact.ask` (key facts) or `fact.unsure` (other words).
An `ask` becomes `clear` when the answer is heard in a later line of either side, or the user taps a reading (`data.by` says which).

## 6. Message types

| Type | When | `data` |
|---|---|---|
| `line.words` | words of a line that is still moving | `{"line": {"id", "side", "n", "start_ms", "lang?"}, "text": "…", "stable": 14}`: the whole moving text so far (not a piece to add). `stable` = UTF-16 length at the start that will not change any more; the window may move only what comes after it |
| `line.final` | the line ended | `{"line": <line record>}`, state `held` or `clear` (or `checking` when ear 1's own confidence already doubts a key fact) |
| `line.translation` | a translation came or changed | `{"line_id", "translation": {"lang", "text", "state"}, "facts?": [{"id", "in_translation"}]}` |
| `fact.checking` | listen again started or tried again | `{"line_id", "fact": <fact>}`, `fact.tries` = the try that runs now |
| `fact.clear` | a fact is settled | `{"line_id", "fact": <fact>, "changed": bool, "by?": "ear2" \| "listen_again" \| "answer" \| "tap"}` |
| `fact.ask` | still open after the last try, key fact | `{"line_id", "fact": <fact with readings and question>}` |
| `fact.unsure` | still open after the last try, ordinary word | `{"line_id", "fact": <fact>}` |
| `line.corrected` | the one correction of a line | `{"line_id", "shown": {"text", "corrected": true, "by": "listen_again"}, "fact_id?"}`. Written in the log (ids and times only) |
| `check.card` | a check card appears or changes | `{"card": <card>}`, section 6.1 |
| `check.gone` | a card leaves | `{"card_id", "reason": "replaced" \| "dismissed" \| "expired" \| "not_important" \| "wrong" \| "answered"}` |
| `say.text` | the sentence to say, growing then done | `{"id", "card_id?", "lang", "text", "meaning": {"lang", "text"}, "state": "moving" \| "done", "why": {"fact_id?", "line_id?", "card_id?"}}` |
| `agreed.changed` | the deal of this call changed | `{"items": [<agreed item>], "state": "none" \| "reading_back" \| "waiting_them" \| "waiting_me" \| "agreed"}` |
| `call.state` | the call's state changed | `{"state": "before" \| "live" \| "paused" \| "after" \| "ended" \| "reconnecting" \| "error", "sides": {"me": {"lang"}, "them": {"lang"}}, "file_id?", "recording_id?", "started_at?", "message_key?"}` |

- Messages about one line come in this order: `line.words`… → `line.final` → (`line.translation`, `fact.*`, `line.corrected` in any
  order) . A reader that gets `fact.*` or `line.translation` for a line it does not know asks for a catch-up.
- `message_key` names a text in the language file (for example `call.reconnecting`); readers never show a producer's raw error.

### 6.1 A card

```json
{"id": "card-7", "check": 1, "level": "amber", "title_key": "check.price_changed",
 "vars": {"agreed": {"value": 5000, "unit": "SAR"}, "now": {"value": 4000, "unit": "SAR"}},
 "proof": [{"kind": "call", "call": "c_1dec", "date": "2026-12-01", "minute_ms": 872000, "quote": "Five thousand for the website is fine.",
            "line_id": "them-61", "playable": true},
           {"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2, "quote": "Mobile app: separate price."}],
 "why": {"fact_id": "them-142/f1", "line_id": "them-142"}, "since_ms": 259400}
```

- `check`: the number of the check (1 price changed, 2 changed in this call, 3 extra work, 4 day off, 5 promise,
  6 your rule, 7 not sure, 8 words the other side may not know, 9 both said yes). `level`: `amber`, `red`, `green`, `teal`.
- Texts are keys plus `vars`; the reader's language file writes the words. `proof[].quote` and dates come from stored data.
- One card at a time is shown; the producer decides the order and sends `check.gone` for the one that leaves.

### 6.2 An agreed item

`{"topic": "website_price", "label_key?": "topic.price", "value": 5000, "unit": "SAR", "state": "proposed" | "read_back" | "yes_me" | "yes_them" | "agreed" | "replaced", "lines": ["them-150", "me-77"], "quotes": [{"line_id", "at": [a, b]}]}`
"yes, but", "inshallah" and a new number never make an item `agreed`.

## 7. Catch-up and late readers

A reader that opens late, loses messages, or reconnects asks the producer for everything after the last `seq` it applied:

- **Snapshot first** when it has nothing or the gap is large: one `call.snapshot` message `{"upto_seq": 1180, "lines": [<line record>], "open_cards": [<card>], "say?": <say.text data>, "agreed": <agreed.changed data>, "call": <call.state data>}`,
  then every message with `seq` > `upto_seq`. Lines in a snapshot are complete records (including moving lines, with their moving text in
  `shown.text` and state `moving`).
- **Replay** when the gap is small: every message from the asked `seq` on, in order.
- How a reader asks depends on the path: the pretend call and the relay take `from=<seq>` (section 9); the desktop core keeps the last
  calls' messages in memory for its windows. A window that opens 3 hours into a call paints from the snapshot in under 1 s.

## 8. What each part does

| Part | Sends | Reads |
|---|---|---|
| hearing (desktop core, relay) | `line.*`, `fact.*`, `call.state` | the sound; names and hints for the call |
| checks and sentences (relay and server) | `check.*`, `say.text`, `agreed.changed` | `line.final`, `fact.clear`, `line.corrected`, the person's file |
| windows (desktop, phone, web) | nothing (taps go back as commands, outside this contract) | everything |
| tests and bench | saved calls through the pretend call | everything, compared with a golden file |

## 9. Saved calls and the pretend call

A saved call is a text file, one envelope per line (JSON Lines, UTF-8, no BOM), in `seq` order, `at_ms` never going down. The first
line is a header that is not a message: `{"madad_call": "1.0.0", "name": "story-en", "title": "…", "duration_ms": 330000, "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "invented": true}`.
Saved calls hold only invented words and invented people. A recording of a real person never becomes a saved call without that
person's written permission.

`tools/madad-pretend-call/` plays a saved call at real speed (or faster for tests) with no engine and no internet, and gives the same
messages in the same order every time. Paths: standard output (one message per line), a local web socket and a local event stream,
both taking `from=<seq>` for catch-up. Its README has the commands.

## 10. Mapping to today's code

- `CaptionEvent::Partial` ≈ `line.words` without `stable`; `Final` ≈ `line.final` without `lang`, facts and words; `Retract` (finds a line
  by its text) stays for the old windows only. New readers use line ids.
- `Channel::Mic` = `me`, `Channel::System` = `them`. "turn" = line.
- Today's parsers drop confidence, language and word times; producers of this contract keep them.

## Changes

| Version | Date | Why |
|---|---|---|
| 1.0.0 | 2026-12-25 | First frozen version (one record per line, GT-11) |
