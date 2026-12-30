# madad-record · one call, one record

The "recording app" part of [the contract](../../docs/MADAD_CONTRACT.md) 1.19.0, as rules alone: no network, no clock, no thread, no
logging. The computer app uses this crate; the phone has the same rules in Kotlin and passes the same test files.

```
ear 1 (app) ──┐                         ┌──► messages with numbers ──► windows, web page, relay
ears (relay) ─┼─►  Keeper::take(now, …) ┤
checks (relay)┤    Keeper::tick(now)    └──► jobs: hear again, translate, listen again, a command for the relay
user, app ────┘
```

| Module | What it is |
|---|---|
| `record` | The shapes of the contract: line, fact, card, proof, sentence, deal, call state. Stands alone: use it for everything that reads or makes them. A word of a later version reads as `Unknown` and is never written |
| `input` | What goes in: `{"in": "...", "data": {...}}` |
| `output` | What comes out: `Out::Send(message)` and `Out::Do(job)`, a job is `{"do": "...", "data": {...}}` |
| `keeper` | The rules |
| `facts` | From words to facts, the same for the app and the relay |
| `way` | What the app says to the relay beside the sound, and which of its answers reach the record. No connection: the app has that |

## Starting it

- `Keeper::new` always begins a new call. An app that was closed and opened again gives it a new `call` id, so no line id and no `seq`
  is used twice.
- `Now` has two clocks: a steady one that also goes on while the computer sleeps, and the place in the recording.
- After every `take` and `tick`, `next_ms` says when `tick` is due. Nothing here waits, and nothing here may make the recording wait.

## What ear 1 sends

`ear_line` is its own number of the line: the same in everything it says about this line, and a higher one for each new line of the
side. One line of a side is open at a time. `words` are all words of the line so far, at most a few times a second. `ear1` says whose
engine writes them (`soniox`, `assemblyai`, `elevenlabs`, two of them with a `+` when the captions changed in the middle of the line); an
app that does not know it leaves it out:

```json
{"in": "words", "data": {"side": "them", "ear_line": 2, "start_ms": 20400, "fixed": ["I", "can", "pay"], "moving": ["fifteen"], "lang": "en",
 "translation": {"fixed": ["أستطيع"], "moving": ["الدفع"]}, "ear1": "soniox"}}
```

What an engine does not say stays out: a word without its times gets its share of the time around it, a word without `conf` is neither
sure nor unsure:

```json
{"in": "end", "data": {"side": "them", "ear_line": 2, "start_ms": 20400, "end_ms": 21700, "text": "I can pay fifteen percent first.",
 "words": [{"text": "I", "start_ms": 20400, "end_ms": 20520, "conf": 0.99}, {"text": "can"}, {"text": "pay"}, {"text": "fifteen", "conf": 0.71},
  {"text": "percent", "conf": 0.98}, {"text": "first.", "conf": 0.97}], "lang": "en", "echo": false, "ear1": "soniox"}}
```

Its own translation comes with the `end` (`translation`) or after it. Then it says which words it was made from, and it goes under the line
that has exactly these words (a comma or a full stop may have come since), or nowhere. With `"part": true` not all of it came in time, so the relay translates the line. Ear 1 may also
take a line back, also after its end:

```json
{"in": "own_translation", "data": {"side": "them", "ear_line": 2, "made_from": "I can pay fifteen percent first.", "text": "أستطيع دفع 15% أولًا."}}
```

```json
{"in": "gone", "data": {"side": "them", "ear_line": 3, "reason": "echo"}}
```

When its connection breaks (`break`) and nothing more comes, the keeper ends the line itself. An `end` that was lost is no harm: the
next line ends the open one. If ear 1 goes on with a line that was ended here, only its new words stand in a new line, however many lines
came in between; when its first words are others by then, its parts go and it is written again as one line. An `end` that comes while a later line of the same side is being spoken waits until that one is over, and so do
its translation and the `gone` of the half that it takes the place of. All these lines
are `cut`, the new one too, and so is a whole line that takes the place of one in which a person had chosen a value. So is one that ear 1 ends with `"cut": true`, because a part of its sentence stands in no line with it, and
one whose last words have no room (more than 1,600 units or 50 facts). "Yes, we agree" may have gone on with "but not now", and whoever
hears it again hears the same half. So nothing in such a line gets clear, and the line does not, whoever listens. Only a tap of our
user on a value (`fact.pick`) takes `cut` away and makes this one value clear.

## What the relay sends

No `seq`, no `at_ms`, no `rev`, and no `id` for a new fact. Each result says which exact text it was made from; if that text has
changed since, it is dropped.

Ear 2 has answered (`made_from` is `heard.text`). In time, 1.5 s after the end of the line, its words and facts are taken as they are.
Later the words stay, and until 6 s after the end only another value still opens a doubt. In a line whose `sound` was `quiet`, `clipped`
or `gaps`, a fact that both ears heard alike stays `held` until somebody has listened to it once more, or until those 6 s are over:

```json
{"in": "settled", "data": {"line_id": "them-2", "made_from": "I can pay fifteen percent first.",
 "shown": {"text": "I can pay fifteen percent first.", "from": "ear1"}, "ears": 2, "ear2": {"ms": 900, "agrees": false},
 "facts": [{"id": "them-2/f1", "kind": "percent", "value": 15, "state": "checking", "ears": 1, "tries": 0, "in_heard": [10, 25], "in_shown": [10, 25],
   "sound": [21300, 22100], "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 1}]}]}}
```

News about one fact (`made_from` is `shown.text`; only the words of this fact must still be the same, so two doubts in one line never
wait for each other). `words` are the words that stand there from now on; empty when nobody said it, and then a word of the line that
stands in the same place stays. For `ask` it stays out: the keeper writes "A or B?":

```json
{"in": "fact", "data": {"line_id": "them-2", "made_from": "I can pay fifteen percent first.", "round": 1, "by": "listen_again", "words": "fifty percent",
 "fact": {"id": "them-2/f1", "kind": "percent", "value": 50, "state": "clear", "ears": 3, "tries": 3, "in_heard": [10, 25], "in_shown": [10, 25],
   "sound": [21300, 22100], "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 3}]}}}
```

`"vote": true` beside `round` says that this is a mark of the ears' vote: the engines that heard the line do not agree on a word there
(the relay's switch `word_marks`, which is off). Then only a person settles the fact: it is never clear again by itself, also when its
doubt ends with as many readings as it began with, and while such a mark stands on an ordinary word, the finished translation of its
line is unsure as a whole (one `doubt` over all of it, with the `fact_id` of the mark), also while a person has the word heard
again. Its text stays as it was made, and nobody is asked for another one. Such a mark on an ordinary word is a hint beside the word
and nothing more: a card, a sentence and a point of a deal that quote the line keep their proof, and the relay reads the line for
its rules without the mark. Without the word, as in all news of before, nothing of this happens.

A translation is only its text. The keeper compares every fact and every "not" with it, finds the places, asks once more when something
is missing, and marks what still does not fit. Ear 1's own translation goes through the same checks: when it fits, nobody is asked.

One engine alone never settles a translation that only may be right (one "not" of two could be lost). A second engine is asked, and what
that one writes has no mark. When it says nothing, or nobody can be asked, the first text stands there with a mark over all of it, until a
right one comes. `again` is that of the job and says whose answer it is: after a break the first job goes out twice, and its second
answer changes nothing. Without the field (an older relay) the same text as the first is no second opinion.

A line with two prices, percents, days, times or durations is more careful. A second engine can have both prices right and the door and the
gate in each other's place, and nobody sees that here. So once a finished translation of such a line got a mark, or would have got one, the
mark stays over all of the text, whoever answers later. Of the first two tries the one with fewer mistakes stands there, and the first one when both have as many:


```json
{"in": "translation", "data": {"line_id": "them-2", "made_from": "I can pay fifty percent first.", "text": "أستطيع دفع 50% أولًا.", "again": false}}
```

Of a line in a language without word lists (French, Hindi) only the digits can be compared. Every price, number, day and "not" of its
translation that the line does not show has a mark at its place, and never the whole text.

Nobody could hear the line again, so nothing waits for it: what one ear is enough for is clear, as when ear 2 is late, and the rest is
`not_checked`: grey, never red, and never clear by itself. `why` is `too_old`, `gap`, `not_yet`, `empty`, `too_long`, `busy`, `no_ear` or
`not_here`, for the log only; another word counts like these:

```json
{"in": "not_heard_again", "data": {"line_id": "them-2", "why": "no_ear"}}
```

The same for one fact that our user wanted heard again, with the `round` of its job. It is again what it was before:

```json
{"in": "not_heard_again", "data": {"line_id": "them-2", "fact_id": "them-2/f1", "round": 2, "why": "too_old"}}
```

And nobody translates it, so ear 1's own translation has to do, and a corrected word does not wait:

```json
{"in": "not_translated", "data": {"line_id": "them-2"}}
```

The server may let a model translate every finished line, and not only a doubtful one. Without this message nobody is asked more than before,
and every message is as it was:

```json
{"in": "translates", "data": {"every_line": true, "within_ms": 2000}}
```

Then each finished line goes out as a job to translate with `"every_line": true`, at once. What ear 1 wrote stands there meanwhile, as
`moving`. The model's text takes its place one time: with `line.settled`, or later in a `line.translation`, at most `within_ms` after the last
word of the line, `end_ms` (2 s when it is missing, never more than 3 s). Alone it has to fit the line in everything, and beside what ear 1 wrote nothing in it may be wrong for sure. When both look right and
share only a few words, the model's is taken. When the answer is late, refused, less than half as long as the line or does not fit, or
when nobody can be asked, ear 1's translation goes on as without the model, with a mark only when it would have had one. Two models may be
asked at the same moment (`stands_in`, `more`). The line is the first one's: when the time is over and only the other one has answered, that text
stands there, and until 6 s after the last word the first one still takes its place: a text without a mark only with a right one, a text
with a mark with whatever it has. When the two say the opposite about who pays, the text stays and gets the mark. A line changes like this
once. When our user has decided about something in it, a text without a mark stays, and a mark gives way only to a right text. A third model
is asked about a mark only when nothing comes of the first one, or when the relay was away meanwhile and is back. The answer and the word that none comes say it too, and `made_from` tells for which words: an answer
for older words is dropped.

```json
{"in": "translation", "data": {"line_id": "them-2", "made_from": "I can pay fifty percent first.", "text": "يمكنني دفع 50% أولًا.", "again": false, "every_line": true}}
```

```json
{"in": "not_translated", "data": {"line_id": "them-2", "every_line": true, "made_from": "I can pay fifty percent first."}}
```

`Counts::every_line` says how many were asked, taken, late, refused by these checks, and came to nothing at the relay.

Arabic and Urdu have other words for a man and a woman. The app says what our user has said of themselves and of the people of the
file; nobody guesses it, and null is "not said". Only the app may say it:

```json
{"in": "spoken_to", "data": {"file_id": "p_1", "me": "her", "people": [{"name": "James", "spoken_to_as": "him"}]}}
```

A job to translate into one of these languages then says `said_by` and `said_to`, `her` or `him`, each only when it is known. The people
count only while `file_id` is the file of the call. The other side is the one whose very name the call shows for them, titles included, also when
nobody else is in the file: "Mr. Khan" is not "Mrs. Khan", and "Sara" is not "Sara Khan". Capital letters and the spaces around a name do
not count. In a number only the digits count. A call that names nobody is with the one person of the file, when that one has a name and
is not a number too: the call has no name for the other side, a number, a code of Google Meet or Zoom, or a title made only of words such
as "weekly sync". What can be a person, a firm or a group ("Daily", "Google", "Team", "786") names somebody. With more people in the file, and with any other name, nothing is said of
them. The server decides alike; both are held to `tests/same_name.json`. `me` counts in every call. It is in no message, no snapshot and no saved record.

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

Whether anybody can write a sentence now. `off` closes "Help me" and "Another"; `why` is there only when this call has had as many as it
may, and then it stays so until the call ends, whatever comes after it:

```json
{"in": "sentences", "data": {"state": "off", "why": "used_up"}}
```

Whether a model looks at the lines now. Without one the second ear goes on and only the plainest prices are compared, so `checks` stays
`on` and `looks` in `call.state` says it:

```json
{"in": "looks", "data": {"state": "off"}}
```

Which lines of our user go to the second ear: `facts` only those with a fact or an unsure word, as it is without this message, `all` every
one. `way.rs` makes it from the rights of the ticket:

```json
{"in": "ears", "data": {"mode": "all"}}
```

What the checks have of the person's file: `none`, `reading` or `ready`. `pack` in `call.state` never says more than this, because a
window says "Nothing to fix" only beside `ready`. With `file_id` it counts for that file alone:

```json
{"in": "pack", "data": {"state": "reading", "file_id": "p_james"}}
```

The names the relay works with, the app's own among them. The newest list counts, `[]` means none, and those of another file than that of the
call are dropped. When our user picks another person, the names of the old file go at once, also when the relay is away. Every line is
read with them and every translation is held against them. A translation that stood there before the list came gets its mark then, in the newest 60 lines and also beside the mark of a number:

```json
{"in": "file_names", "data": {"file_id": "p_james", "names": [{"id": "n-c1", "kind": "person", "forms": ["James", "جيمس", "جیمز"]}]}}
```

## What the relay gets

Every message of the stream, and these jobs. Ear 2 for a finished line; lines of our own user only when a fact, a name or an unsure word
is in them. A job about hearing says whose engine wrote the line live, when the app has said it: that company is no second ear for it.

```json
{"do": "second_ear", "data": {"line_id": "them-2", "side": "them", "start_ms": 20400, "end_ms": 23800, "lang": "en",
 "heard": "I can pay fifteen percent first.",
 "words": [{"text": "I", "start_ms": 20400, "end_ms": 20520, "conf": 0.99}, {"text": "fifteen", "start_ms": 21300, "end_ms": 21700, "conf": 0.71}],
 "facts": [{"id": "them-2/f1", "kind": "percent", "value": 15, "state": "held", "ears": 1, "tries": 0, "in_heard": [10, 25], "in_shown": [10, 25], "sound": [21300, 22100]}], "ear1": "soniox"}}
```

Our user wants something heard again (`round` 2 and more; news of an older round is dropped). There is one job for each fact in the
chosen place, or, when the whole line was chosen, for each fact of it that is not clear. For words without a fact it is a new fact of the
kind `word`: the chosen words, or the least sure word of the line:

```json
{"do": "listen_again", "data": {"line_id": "them-2", "fact_id": "them-2/f1", "round": 2, "side": "them", "lang": "en", "sound": [21300, 22100],
 "shown": "I can pay fifty percent first.",
 "fact": {"id": "them-2/f1", "kind": "percent", "value": 50, "state": "checking", "ears": 3, "tries": 1, "in_heard": [10, 25], "in_shown": [10, 23],
  "sound": [21300, 22100], "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 3}]}, "ear1": "soniox"}}
```

Or it is over here:

```json
{"do": "stop_listening", "data": {"line_id": "them-2", "fact_id": "them-2/f1", "round": 1}}
```

```json
{"do": "translate", "data": {"line_id": "them-2", "text": "I can pay fifty percent first.", "from": "en", "to": "ar", "keep": []}}
```

When a first translation is there and does not look right, `again` stands in the job: it is the last try, so another engine is worth more
than the same one. `keep` are the words that the first one left out or changed. It is empty when every fact is there and only the whole does
not look right:

```json
{"do": "translate", "data": {"line_id": "them-2", "text": "I can pay fifty percent first.", "from": "en", "to": "ar", "keep": ["fifty percent"], "again": true}}
```

After a break the keeper gives the jobs for every line that is still open again. A job that will have no result needs an answer too
(`not_heard_again`, `not_translated`), except `stop_listening` and the commands.

## What the keeper does by itself

- Numbers, order, the calm rules on moving lines, at most 10 `line.words` a second for each side.
- The words of the screen are the ones that were heard, as the shared rules write them (`madad_core::settle`): a name as our user's list has
  it, a coin in its usual form ("750 riyals" for "750 reals"), and a "not" that stuck to the next word on its own (مو كراتشي for موكراتشي).
  Outside of a fact only two kinds of words are written in another way than they were heard: a name that everybody knows, in Arabic and Urdu
  letters (لاهور for لهور, عدنان for ادنان), and three Urdu words of numbers (پرسنٹ, منتھس, ایئرز).
- The words of ear 2 come on the screen only when both ears have the same facts, one for one, and nothing is in doubt. Else the words of ear 1
  stay, also where the shared rules alone would take the other ones: no fact may lose its place.
- Every line that began ends, 2 s after a break or a pause at the latest. It settles alone after 1.5 s. `held` and `checking` end after 6.0 s.
- "15% or 50%?" in the words and in the translation, and the red card for it (check 7). What was said has room for 1,600 units in a line,
  the rest up to 2,000 is for its questions. One that has no room even so is a question all the same, beside the words as they were.
- An open question closes when the side that said it says exactly one of the readings again and both ears hear it, or with a tap
  (`fact.pick`). Nothing else closes it. The readings a window offers are those with a value, and "never said" (`null`).
- Which card is shown, and when: 7, 1, 2, 3, 4, 6, 5, 9, 8; one at a time; at most one new one in 20 s except 7 and 1; one that waited 20 s is dropped.
  `card.not_important`, `card.wrong` and `card.close` close it at once and go on to the relay. This card (its `id`) never comes again, also when
  a question had just taken its place.
- What stands in one of our user's own rules never leaves: its number, its day and its words, in any of the three languages. A sentence or a value
  of the deal that tells it is dropped, and so is a value with a rule among its proofs, or with no proof. A card that tells it is private.
  The limit is no secret any more when the same value (not only the same number) was said in this call by either side and is clear, stands in the
  deal, or stands in a quote of the other side that proves it. Our user's own papers, notes and older recordings make nothing known.
  The keeper knows only the rules whose cards it got: the relay compares every sentence with all rules of the file.
- A sentence comes only when every text in its `made_from` is still the present one. "What did I miss?" tells only lines in which nothing is open.
- Nothing is `agreed` without at least one point that both said yes to.
- Before a fact in `why` or in a proof changes, or its line goes, the card and the sentence go first, and offers and yeses that stood on it are
  taken back. Everything of another `file_id` is dropped.
- While a "not" or a yes of a line is open, nothing stands on that line, and what stood on it goes. A line has at most 50 facts, and at most 20 of
  them wait for an ear, the ones that may be a "not" or a yes first. One that comes after the 6 s, or that has no place in the line, is not in the
  record, but it counts: nothing stands on its line any more, and the line answers no question.
- The deal only goes forward: one in which a point has a lower `version` than in the last `agreed.changed` is dropped, because whoever made it does
  not know the last yes. So a relay that comes back as `new` has to be given the last `agreed.changed` first.
- Such a relay knows only the names of what was agreed before it. It lists them in `keeps`, beside `item`: each of these points stays as it stands
  here, a new offer comes beside it, and a deal that the relay sends for one is not taken. Without its name in `keeps` a point that is not sent goes.
- A late reader gets the last 2 minutes as they were, or a snapshot in parts of at most 64 KiB.
