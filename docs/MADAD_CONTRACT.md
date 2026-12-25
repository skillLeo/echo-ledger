# Madad contract · one line, one record · version 1.1.0

Status: **frozen at 1.1.0** once the samples pass the machine check and the owners of hearing, window and checks have agreed.
After that it changes only with a new version number and one line "why" in the change list at the end. An addition that old readers
can ignore raises the middle number (1.2.0). Anything an old reader would misread raises the first number (2.0.0).

This is the single shape for a spoken line while a call runs: what the hearing engines produce, what the call window, the phone and
the web page paint, what the checks, the sentence to say and the agreement read, and what a test call holds. There is no second record.

- Samples of every message, read by the tests of every part: `docs/madad-samples/`
- Machine check: `docs/madad-contract.schema.json`
- The player that plays test calls as these messages: `tools/madad-pretend-call/`

In the tables a `?` after a field name means "may be missing". The JSON examples are real JSON; the tests read them.

---

## 1. Words used here

| Word | Meaning |
|---|---|
| call | one recording with captions. Its id `call` is unique and never used again |
| line | one sentence or turn of one side, from its first word to its end |
| fact | a piece of a line that can hurt when it is wrong: a price, a percent, a date, a name, a "not", a yes (section 4.3) |
| ear 1 | the engine that writes the words live |
| ear 2 | another engine that hears the finished line again |
| listen again | up to 3 more tries on the sound of one fact, 6 seconds at most |
| recording app | the app that records this call: the computer app or the phone |
| reader | every part that receives the messages: window, phone, web page, checks, agreement, tests |

## 2. Rules that never change

1. **One part gives the numbers.** Only the recording app sets `seq` and `at_ms`. The relay and the server send it their results without
   a number; it puts them in order and passes one stream to every reader. Whoever hands the stream on changes nothing in it.
2. **The clock is the recording.** Every time in milliseconds is a place in the recording: 0 is its first sample. So each line and each
   fact can be found and played. While the recording is paused this clock stands still. The time of day comes from `call.state.wall`.
3. **Text places are UTF-16 code units**, `[from, to)`, counted as JavaScript counts `string.length`, into the exact text they belong to.
   JavaScript and Kotlin use the numbers as they are. Rust, Python and PHP convert them (PHP: `substr()` on UTF-16LE bytes, numbers doubled).
   A place is never empty and always covers whole words with their vowel marks. A text that has places is never trimmed or normalised.
4. **`heard` never changes** after `line.final`. `shown` is what is painted. No language model ever rewrites what was heard.
5. **Only settled and clear is used.** The translated voice, the checks, the sentence to say, the agreement and the memory use a line only
   after its `line.settled`, and a fact only while its state is `clear`. While a `not` or a `yesno` fact of a line is not clear, they use
   nothing of that line. One exception: the card "not sure I heard this" and its question may name a fact in `ask`, never as a settled value.
6. **No proof, no card.** Every card and every sentence carries `why`. Dates, minutes, pages, file names and quotes come from stored data,
   never from a language model.
7. **What people said is private.** Logs, error reports and test names never hold text, names, values, readings, quotes, file names or `vars`.
   They hold ids, states, counts and times.
8. **Readers forgive.** An unknown field is ignored. A message with an unknown type, or one that cannot be read, is skipped, counted as
   received, and never stops the call. Unknown values: a `state` is painted like `held` and never used; a `kind` is painted by its state and
   never used; a card with an unknown `check` or `title_key` is not shown.

## 3. The message

Every message on every path is one JSON object:

```json
{"v": 1, "seq": 1181, "type": "line.words", "call": "c_7f3k", "at_ms": 259380, "data": {}}
```

| Field | Rule |
|---|---|
| `v` | always `1` in contract 1.x |
| `seq` | per call, starts at 1, grows by exactly 1 with every message, never used again |
| `type` | one of section 6 |
| `call` | the call id |
| `at_ms` | the recording clock when the message was made; never goes down in a call |
| `data` | the content of that type |

- UTF-8 without a byte order mark, letters as letters (no `\u0633`), whole numbers without a decimal point (`7000`, not `7000.0`), an empty
  object stays `{}`.
- One message is at most 64 KiB.
- The first message of a call is a `call.state`.

**A reader needs only this:**

```
seq <= last            a repeat: ignore it
seq >  last + 1        something is missing: ask from last + 1 (section 8) and wait for it
otherwise              last = seq, also when the type is unknown

data.line              replace my copy of this line when its rev is higher; add it when I do not have it
line.gone              remove the line
check.card, say.text, agreed.changed, call.state     replace what I have
check.gone, say.gone                                 remove it
```

## 4. The line

Every message about a line carries the **whole** line. A reader never puts pieces together: it replaces the line. The message type says
what happened, the record says how the line is now.

A finished line:

```json
{
  "id": "them-142", "side": "them", "n": 142, "rev": 9, "state": "clear",
  "start_ms": 256040, "end_ms": 259380, "lang": "ar", "dialect": "gulf", "ears": 2,
  "heard": {"text": "إذن سبعة آلاف ريال لكل شيء"},
  "shown": {"text": "إذن تسعة آلاف ريال لكل شيء", "from": "ear2", "corrected": true},
  "translation": {"lang": "en", "text": "So it's nine thousand riyals for everything", "state": "settled"},
  "facts": [
    {"id": "them-142/f1", "kind": "amount", "value": 9000, "unit": "riyal", "state": "clear", "ears": 3, "tries": 3,
     "in_heard": [4, 18], "in_shown": [4, 18], "in_translation": [8, 28], "sound": [256610, 257900],
     "readings": [{"value": 7000, "unit": "riyal", "text": "سبعة آلاف ريال", "ears": 1},
                  {"value": 9000, "unit": "riyal", "text": "تسعة آلاف ريال", "ears": 3}]}
  ]
}
```

The same line while the person still speaks:

```json
{
  "id": "them-142", "side": "them", "n": 142, "rev": 3, "state": "moving", "start_ms": 256040, "lang": "ar", "ears": 1,
  "shown": {"text": "إذن سبعة آلاف", "from": "ear1", "stable": 4},
  "translation": {"lang": "en", "text": "So it's seven", "state": "moving", "stable": 7},
  "facts": []
}
```

### 4.1 Fields of a line

| Field | Rule |
|---|---|
| `id` | `"<side>-<n>"`. Stable for the whole call, never used again, also not after `line.gone` or a restart of the app |
| `side` | `me` (our user), `them` (the other people) or `both` (one microphone hears everybody). Lines of `both` are captions only: no check, no answer and no yes comes from them |
| `n` | the side's line number, from 1 |
| `rev` | grows by 1 with every message about this line |
| `state` | section 5 |
| `start_ms`, `end_ms?` | the line's sound. `start_ms` is fixed from the first message; readers order both sides by it. `end_ms` comes with `line.final` |
| `lang?` | the language with the most words: `ar`, `ur`, `en`, `ur-Latn` (Urdu in Latin letters) or another BCP 47 tag |
| `dialect?` | only when the engine says it: `gulf`, `saudi`, `egypt`, `levant`, … |
| `speaker?` | a label when one side has several voices: `s1`, `s2`. Never a name |
| `echo?` | `true`: the other side said the same words at the same moment, so this may be their loudspeaker. Never a yes, never an answer |
| `sound?` | `normal`, `quiet`, `clipped` or `gaps` |
| `ears` | how many different engines heard the whole line. `1` until ear 2 has answered |
| `ear2?` | `{"ms", "agrees", "text?"}`: how long ear 2 took after the end of the line, and whether it heard the same facts and words. Its `text` stands only in test calls and measurements |
| `heard` | `{"text", "conf?"}`: the words as ear 1 finished them. Missing while the line is `moving` |
| `shown` | section 4.2 |
| `translation?` | section 4.2 |
| `facts` | in the order of `shown.text`. Empty while `moving` and when there is none |
| `meta?` | engine names, word times, costs: for the Lab and measurements only. Readers ignore it |

### 4.2 What is painted: `shown` and `translation`

| Field | Rule |
|---|---|
| `shown.text` | the words on the screen |
| `shown.from` | `ear1` or `ear2`: whose words these are |
| `shown.names?` | `true` when a name is written the way the user's own list writes it (the same sound, never another name). Possible from `line.final` on |
| `shown.corrected?` | `true` when listening again changed a fact in it |
| `shown.stable?` | only while `moving`, see below |
| `translation.lang`, `.text` | lines of `them`: the language our user reads. Lines of `me`: the language the other side hears. One translation for all readers |
| `translation.state` | `moving` or `settled` |
| `translation.stable?` | only while `moving` |
| `translation.doubt?` | `[{"fact_id", "at": [from, to]}]`: the translation still says something else at this place after a second try. Painted red and wavy with "Translation may be wrong" and the original value beside it. Such a translation is never spoken |

- **Room from the first word.** When a line will have a translation, `translation` is there from its first message on, with an empty text until
  the first words come. No `translation` means one row.
- **`stable`** is the length at the start of the text that will not change any more. What comes after it is painted grey. It covers whole words
  only, never goes down, and the text never gets shorter before `line.final`. The recording app has already applied the calm rules: whole words
  only, and only the last two words may still change.
- **When `shown.text` may change after `line.final`:** once at `line.settled`, then once for each fact in doubt, and once more when the user asks
  to listen again. All places in the record always fit the text beside them.
- **After a changed fact** the same message carries the new translation, or the old one as `moving` with `stable` 0. An old number never stands
  there as settled.

### 4.3 A fact

| Field | Rule |
|---|---|
| `id` | `"<line id>/f<k>"`, k from 1 in the order they were found. Stable |
| `kind`, `value`, `unit?` | the table below. Only what was said, never a guess. While the fact is not clear: the best reading so far |
| `per?` | on an amount, only when it was said: `hour`, `day`, `week`, `month`, `year`, `piece`. Missing means "not said" |
| `range?` | `{"with": "<fact id>", "end": "low"}` or `"high"`: "4 to 5 thousand" is one range, not two prices |
| `soft?` | `true`: said as "about", "around", "a week or so" |
| `two_meanings?` | for a word like کل: `["yesterday", "tomorrow"]` |
| `ref?` | for a name: its id in the user's own list |
| `in_heard`, `in_shown`, `in_translation?` | where the fact stands in each text |
| `missing?` | the texts in which the value itself does not stand: `["heard", "shown"]`. The place there covers the words it changes |
| `sound` | `[start_ms, end_ms]` of the fact, for "Hear it again" |
| `state` | section 5 |
| `ears` | how many **different** engines heard this value. One engine twice is one |
| `readings` | every value that was heard, in the order it came: `{"value", "unit?", "text", "ears"}`. Two readings are the same only when value **and** unit are the same. `text` is what a question or button shows. `value: null` means "this ear did not hear it" |
| `tries` | listen-again tries so far, 0 to 3 |
| `question?` | only in `ask`: `{"lang", "text", "meaning?": {"lang", "text"}}`, the short question our user can ask |

| `kind` | `value` | `unit` | Example |
|---|---|---|---|
| `amount` | number | money: the ISO 4217 code only when the country was said or is known from the person's file (`SAR`, `AED`, `PKR`), otherwise the plain name `riyal`, `dirham`, `dinar`, `dollar`, `rupee`, `pound` | 9,000 riyals |
| `number` | number | the thing counted, when said | 3 pages |
| `percent` | number | | 15% |
| `duration` | number | `minute`, `hour`, `day`, `week`, `month`, `year`, `installment` | two weeks |
| `time` | `{"min": 210, "half?": "pm"}`, minutes after 12 o'clock, 0 to 719 | | 3:30 in the afternoon |
| `date` | `{"day": 15, "month?": 1, "year?": 2027}` | | the 15th |
| `weekday` | `"monday"` … `"sunday"` | | on Friday |
| `day` | `"today"`, `"tomorrow"`, `"yesterday"`, `"day after tomorrow"`, `"kal"`, `"parson"`, `"next week"` | | tomorrow |
| `month` | 1 to 12 | | before the end of December |
| `per` | `"hour"` … `"year"`, `"piece"` | | every month |
| `prayer` | `"fajr"`, `"dhuhr"`, `"asr"`, `"maghrib"`, `"isha"` | `after`, `before` | after Maghrib |
| `event` | `"ramadan"`, `"eid"` | `after`, `before` | after Eid |
| `code` | text | | 0551234567 |
| `not` | `"not"` | | we can't |
| `name` | text | | Khalid |
| `yesno` | `"yes"`, `"no"`, `"not yet"` ("inshallah", "we will see", "yes, but") | | agreed |
| `word` | text: an ordinary word that was not heard well | | |

- The first 14 kinds and their words are the ones of the shared tables in `services/madad-core/data/`.
- A full date that a check works out stands in the card, never in `value`.
- An amount with `per` is not `clear` before its `per` fact is clear, and the two ends of a range become clear together.

**A lost "not".** Ear 1 wrote "can", ear 2 heard "can't". The fact points at the word it would change:

```json
{"id": "them-7/f1", "kind": "not", "value": "not", "state": "checking", "ears": 1, "tries": 1,
 "in_heard": [3, 6], "in_shown": [3, 6], "missing": ["heard", "shown"], "sound": [31200, 31540],
 "readings": [{"value": null, "text": "can", "ears": 1}, {"value": "not", "text": "can't", "ears": 1}]}
```

When listening again finds that a fact was never said, `fact.clear` carries `"value": null`. Readers then paint and use nothing for it.

## 5. States

```
line:  moving ─► the state of its facts
fact:  held ─► clear
         ├───► checking ─► clear
         │         ├─────► ask ─► clear
         │         └─────► unsure
         ├───► unsure
         └───► not_checked
```

| State | Meaning | Painted |
|---|---|---|
| `moving` | the person still speaks | grey after `stable` |
| `held` | waits for ear 2 or for one more quiet check that nobody sees | grey |
| `clear` | settled | white |
| `checking` | the ears do not agree, listen again runs | red word, red wavy line, "Listening again" |
| `ask` | still open after the last try, any kind except `word` | both readings, red wavy line, the question |
| `unsure` | a `word` that stayed open. No question | red word, red wavy line; "Not heard clearly" only when pointed at |
| `not_checked` | no second ear answered, and the value sounds like another one | grey, "Not checked" |

- **The state of a finished line** is the worst of its facts: `ask` > `checking` > `unsure` > `not_checked` > `held` > `clear`. A line without facts
  is `held` until `line.settled`, then `clear`.
- `clear` with `ears: 1` is allowed only for a fact that sounds like no other value. A `not`, a `yesno` and a name always need two.
- **An open question closes** when the side that said it says exactly one of the readings again and both ears hear it, or when our user taps one.
  The other side saying a reading closes nothing.
- **In `ask` both readings stand in the texts**: `shown.text` and `translation.text` hold "15% or 50%?" in their language, and `in_shown` and
  `in_translation` cover it. No reader builds this sentence.
- A settled fact goes back to `checking` only when our user asks to listen again. A late answer moves nothing.
- `ask`, `unsure` and `not_checked` stay as they are when the call ends.

**Time limits**, on the steady clock of the recording app, never on `at_ms`:

| From | To | Limit |
|---|---|---|
| a word is spoken | it is in a `line.words` | 0.8 s for 95 of 100 |
| the line ends | `line.settled` | 1.2 s for 95 of 100, 1.5 s at most |
| the line ends | the translation is `settled` | 2.0 s, or 3.0 s when a word changed |
| `held` | another state | 6.0 s at most, then `not_checked` |
| `checking` | `clear`, `ask` or `unsure` | 2.5 s for half of them, 6.0 s at most |
| the fact is clear | its card | 0.3 s; the sentence to say 3.0 s |
| both said yes | the green card | 1.0 s |

When a limit is over, the computer wakes up, or the relay comes back without this call, the recording app itself ends what is open: `checking`
becomes `ask`, or `unsure` for a `word`; `held` becomes `not_checked`; an open card goes.

## 6. Message types

| Type | When | `data` |
|---|---|---|
| `call.state` | first message of a call, then with every change | section 6.4 |
| `line.words` | words or live translation of a moving line. At most 10 a second for each side | `{"line"}` |
| `line.final` | the line ended. Its facts are found and `held` | `{"line"}` |
| `line.settled` | exactly once for every finished line: ear 2 has answered, or is late, or is not used | `{"line", "changed"}` |
| `line.translation` | the translation of a finished line came or changed | `{"line"}` |
| `line.gone` | the line is taken back | `{"line_id", "reason"}`, `reason`: `echo`, `empty` |
| `fact.checking` | a fact is in doubt, or its next try starts | `{"line", "fact_id", "by"}`, `by`: `ears`, `user` |
| `fact.clear` | a fact is settled after `line.settled` | `{"line", "fact_id", "changed", "by"}`, `by`: `ear2`, `listen_again`, `answer`, `tap` |
| `fact.ask` | still open after the last try | `{"line", "fact_id"}` |
| `fact.unsure` | a `word` stayed open | `{"line", "fact_id"}` |
| `fact.not_checked` | no second ear answered in time | `{"line", "fact_id"}` |
| `check.card` | a card comes or changes | `{"card"}`, section 6.1 |
| `check.gone` | the card leaves | `{"card_id", "reason"}` |
| `say.text` | one sentence to say, or a short note | section 6.2 |
| `say.gone` | it is taken away | `{"id", "reason"}` |
| `agreed.changed` | the deal of this call changed | section 6.3 |
| `call.snapshot` | the answer to a late reader | section 8 |

- **Order for one line:** `line.words` (any number) → `line.final` → `line.settled` → `line.translation` and `fact.*` in any order. `line.gone` may come
  at any time and is the last one.
- **`changed`** in `line.settled`: `shown.text` is not the text of `line.final`. In `fact.clear`: the value is not the one ear 1 wrote.
- At `line.settled` facts that agree are `clear`, facts that differ are `checking` and the first `fact.checking` follows at once. Facts whose ear is
  late stay `held` until the next engine answers.
- **A line is cut** at a sentence end, a comma or a pause near 160 units, or after 12 seconds at the next small pause, at the latest after
  18 seconds, and never inside a fact. 2,000 units is the hard limit.
- `reason` in `check.gone` and `say.gone`: `replaced`, `closed`, `not_important`, `wrong`, `answered`, `expired`, `fact_changed`, `line_gone`, `file_changed`,
  `call_ended`.
- **When a fact in `why` changes, or its line goes,** the card and the sentence made from it go first (`fact_changed`, `line_gone`), and any yes or
  agreed point that stood on it is taken back with `agreed.changed`.

### 6.1 A card

```json
{"id": "card-7", "check": 1, "level": "amber", "title_key": "check.price_changed",
 "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
 "vars": {"agreed": {"kind": "amount", "value": 5000, "unit": "SAR"}, "now": {"kind": "amount", "value": 4000, "unit": "SAR"},
          "difference": {"kind": "amount", "value": 1000, "unit": "SAR"}},
 "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
            "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true},
           {"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2,
            "quote": "Mobile app: separate price.", "quote_lang": "en"}],
 "why": {"line_id": "them-142", "fact_id": "them-142/f1"}, "since_ms": 259400}
```

| `check` | `title_key` | `level` | `vars` |
|---|---|---|---|
| 1 | `check.price_changed` | amber | `agreed`, `now`, `difference?`, `agreed_for?` and `now_for?` (lists of topics) |
| 2 | `check.changed_in_call` | amber | `before`, `now` |
| 3 | `check.extra_work` | amber | `part` (topic), `own_price?` |
| 4 | `check.day_off` | amber | `date` (`"2027-01-15"`), `country`, `reason` (`weekend`, `holiday`), `holiday?` (names), `better?` (date), `days?` (7 times `{"date", "off"}`) |
| 5 | `check.promise` | amber | `by` (`me`, `them`), `what` (names), `due` (date), `new_due?`, `times?` |
| 6 | `check.your_rule` | amber | `limit`, `now` |
| 7 | `check.not_sure` | red | none: the readings stand in the fact |
| 8 | `check.other_words` | teal | `said` (text), `clock?` (`{"me": {"city", "time"}, "them": {"city", "time"}}`), `number?` |
| 9 | `check.both_yes` | green | `item_ids` |

- `agreed`, `now`, `before`, `difference`, `limit`, `own_price` are **values**: `{"kind", "value", "unit?", "per?"}` as in a fact, or
  `{"kind": "text", "names": {"en", "ar", "ur"}}` for "Separate price".
- **Texts are keys plus `vars`.** The reader's own language file writes the words. Numbers and dates never come as ready sentences.
- **Proof** has at least one entry for checks 1 to 6 and 9:

| `kind` | Fields |
|---|---|
| `this_call` | `line_id`, `start_ms`, `end_ms`, `said_by`, `quote`, `quote_lang` |
| `call`, `voice_note` | `recording_id`, `start_ms`, `end_ms`, `said_by`, `quote`, `quote_lang`, `at` (date and time with offset), `playable` |
| `document` | `file_id`, `name`, `page?`, `quote`, `quote_lang`, `at?` |
| `rule` | `rule_id`, `text` |
| `calendar` | `country`, `date`, `names?`, `source` |
| `web` | `url`, `title`, `place?`, `quote`, `checked_at` |
| `user` | `text`, `at` |

- **`"private": true`** must stand on every card of check 6. A window that is being shared, a page or card for the client and an export never hold
  a private card, and no sentence to say uses anything from it.
- **One card at a time.** The recording app decides the order and sends `check.gone` for the old one before the `check.card` of the next. The fact in
  `why` wears the colour of the open card.

### 6.2 A sentence to say

```json
{"id": "say-12", "purpose": "reply", "lang": "en",
 "text": "We agreed 5,000 riyals for the website on 1 December. The app has its own price. Shall I send it today?",
 "meaning": {"lang": "ar", "text": "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر. التطبيق له سعر منفصل. هل أرسله لك اليوم؟"},
 "card_id": "card-7", "why": {"line_id": "them-142", "fact_id": "them-142/f1"}}
```

- A sentence comes **whole and already checked by code**. It never changes on the screen, because our user may be reading it aloud. Another
  sentence has another `id` and takes its place.
- `purpose`: `reply`, `read_back`, `answer`. `sources?`: proof entries of an answer (`web`, `document`, `call`).
- `note?`: `{"lang", "text"}`, a short hint only for our user ("James agrees. You can go on."). At least one of `text` and `note` is there.
- The sentence does not leave with its card. It stays until the next one, `say.gone` or the end of the call.

### 6.3 The deal of this call

```json
{"state": "draft", "items": [
  {"id": "ag-1", "version": 1, "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
   "deal": {"value": {"kind": "amount", "value": 5000, "unit": "SAR"},
            "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
                       "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]},
   "offer": {"value": {"kind": "amount", "value": 4000, "unit": "SAR"}, "by": "them", "state": "proposed",
             "proof": [{"kind": "this_call", "line_id": "them-142", "start_ms": 256040, "end_ms": 259380, "said_by": "them",
                        "quote": "So it's four thousand for everything.", "quote_lang": "en"}]}}
]}
```

- `state`: `none`, `draft`, `reading_back`, `waiting_them`, `waiting_me`, `agreed`. With `agreed` comes `agreed_at` (date and time with offset).
- Each message carries **all** items. `deal?` is what both sides said yes to, `offer?` is what one side says now: `state` `proposed`, `read_back`, `yes_me`,
  `yes_them`. A new offer never overwrites the deal. An item with neither is "Not said yet".
- When both said yes, the offer becomes the deal and `version` grows by 1. "Yes, but", "inshallah" and a new number are not a yes.
- A yes counts only from a `yesno` fact that is `clear` with `ears` of 2 or more, on a line without `echo` and not of side `both`.
- Quotes are taken from `shown.text`.

### 6.4 The state of the call

```json
{"contract": "1.1.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:02:10+03:00", "level": "needed",
 "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA"},
           "them": {"lang": "en", "name": "James", "tz": "Europe/London", "country": "GB"}},
 "file_id": "p_james", "pack": {"state": "ready", "read": 7, "of": 7}, "app": "Zoom"}
```

- Each `call.state` carries everything that is known and replaces the one before.
- `state`: `before` (nobody speaks yet), `live`, `paused`, `after` (the recording ended, the agreement and the last results still come), `ended` (the last
  message). `captions`: `on`, `reconnecting`, `off`. `checks`: `on`, `paused`, `off`.
- `wall` is the time of day at this message's `at_ms`. It comes at the start and with every pause and resume. Count the time of day from the last one.
- `level`: `captions`, `needed`, `every_line`. `pack?`: how much of the person's file is read (`none`, `reading`, `ready`). Without a `ready` pack no reader says
  "Nothing to fix".
- Optional: `file_id`, `recording_id`, `app`, `device`, `message_key` with `vars` (a text of the language file, for example `call.reconnecting`; a raw error
  is never shown).
- **Another person or project:** first the open card, the sentence and the deal of the old file go (`file_changed`), then `call.state` carries the new
  `file_id`. Late results for the old file are dropped.

## 7. Commands of the user

A window sends a command to the recording app. There is no answer of its own: what changes comes as normal messages.

```json
{"v": 1, "command": "fact.pick", "command_id": "k-81", "call": "c_7f3k", "data": {"line_id": "them-142", "fact_id": "them-142/f1", "reading": 1}}
```

| Command | `data` | The user |
|---|---|---|
| `fact.pick` | `line_id`, `fact_id`, `reading` (its place in `readings`, from 0) | taps the right reading |
| `line.listen_again` | `line_id`, `at?` (place in `shown.text`) | wants a line or a word heard again |
| `card.not_important`, `card.wrong`, `card.close` | `card_id` | answers a card |
| `say.another`, `say.close` | `id` | wants another sentence, or none |
| `say.ask` | `text` | asks something |
| `level.set` | `level` | changes how often help comes |
| `file.pick` | `file_id` or `null` | picks another person, or no file |
| `agreed.read_back`, `agreed.i_said_it` | none | starts the read back, has read it aloud |
| `agreed.send_card` | none | opens the card for the client. The user sends it, nothing goes out by itself |
| `agreed.remove` | `item_id` | takes a point out |

A command with a `command_id` that was already seen is ignored, so a double tap counts once.

## 8. Late readers

A reader that opens late, loses a message or reconnects asks the recording app (or the player) with:

- `from=<seq>`: the first message it wants, that is the last one it has + 1. Without `from` it gets a snapshot.
- `lines=<n>`: at most the newest n lines. Without it, all.

The answer is **a replay** (every message from there on) when the app still has them, about the last 2 minutes, otherwise **a snapshot**:

```json
{"part": 1, "last": true, "older": 0, "call": {"contract": "1.1.0", "state": "live", "captions": "on", "checks": "on",
 "wall": "2026-12-25T11:02:10+03:00", "level": "needed", "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}},
 "agreed": {"state": "none", "items": []}, "lines": []}
```

- The snapshot comes in parts of at most 64 KiB, directly one after another. Each part is a `call.snapshot` whose `seq` is the number of the newest message
  that is already in it; a snapshot takes no number of its own. The next message has `seq` + 1.
- Part 1 holds `call`, `agreed`, the open card (`card?`), the sentence (`say?`) and the newest lines. The other parts hold older `lines`. Newest line first. A reader
  can paint after part 1. The part with `"last": true` says in `older` how many lines were left out.
- A snapshot replaces everything the reader had.
- The recording app keeps line records, not old messages: `line.words` are forgotten when the line is final. So its memory stays flat.

## 9. What each part does

| Part | Gives | Reads |
|---|---|---|
| hearing (recording app, relay) | `line.*`, `fact.*`, `call.state` | the sound, the names for this call |
| checks and sentences (relay, server) | `check.*`, `say.*`, `agreed.changed` | `line.settled`, `fact.clear`, `fact.ask`, `line.gone`, `call.state`, the person's file |
| windows (computer, phone, web) | commands | everything |
| tests and measurements | test calls through the player | everything, compared with a golden file |

A real call keeps the last record of each line with the recording, under the same access, keeping and deleting rules as its transcript.

## 10. Test calls and the player

A test call is a text file with one message in each row (JSON Lines), in the order of `seq`. The first row is a header, not a message:

```json
{"madad_call": "1.1.0", "name": "story-en", "title": "A price that changed", "duration_ms": 610000,
 "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "invented": true}
```

- Test calls hold only invented words, people and numbers. The sound or the words of a real person never become a test call.
- `wait_ms?` beside `seq` (only in the file): the player waits this long before the message, for a pause or for the time after the recording. It takes
  the field out before it sends.
- `tools/madad-pretend-call/` plays a test call at real speed or faster, without internet and without an engine, with the same messages in the same
  order each time: to standard output, a local web socket and a local event stream. It checks every file against the schema, and that every place
  in every text covers exactly the words it should.

## 11. Today's code

- `Channel::Mic` is `me`, `Channel::System` is `them`, a phone that records everybody on one microphone is `both`. "Turn" is a line.
- `CaptionEvent::Partial` is close to `line.words`, `Final` to `line.final`, `Retract` (which finds a line by its text) to `line.gone`. The old windows keep
  the old events.
- Today's readers of engine answers drop confidence, language and word times. The parts that fill this record keep them.

## Changes

| Version | Date | Why |
|---|---|---|
| 1.1.0 | 2026-12-25 | Before any reader existed: every message carries the whole line; one part gives the numbers; `line.settled`, `line.gone`, `say.gone`, `not_checked`; kinds of the shared tables; a lost "not"; a wrong translation; values only as they were said; deal and offer apart; private cards; proof that opens; commands; snapshots in parts |
| 1.0.0 | 2026-12-25 | First version |
