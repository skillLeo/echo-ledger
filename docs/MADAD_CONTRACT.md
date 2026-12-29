# Madad contract · one line, one record · version 1.19.0

Status: **frozen**. It changes only with a new version number and one line "why" in the change list at the end. An addition that old
readers can ignore raises the middle number (1.19.0). Anything an old reader would misread raises the first number (2.0.0).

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
| call | one recording with captions. The recording app gives its record a name of its own, `call`, that is unique and never used again. It is never the recording's id at the server |
| line | one sentence or turn of one side, from its first word to its end |
| fact | a piece of a line that can hurt when it is wrong: a price, a percent, a date, a name, a "not", a yes (section 4.3) |
| ear 1 | the engine that writes the words live |
| ear 2 | another engine that hears the finished line again |
| listen again | up to 3 more tries on the sound of one fact, 6 seconds at most |
| recording app | the app that records this call: the computer app or the phone |
| reader | every part that receives the messages: window, phone, web page, checks, agreement, tests |

## 2. Rules that never change

1. **One part gives the numbers and holds the line.** Only the recording app sets `seq`, `at_ms` and `rev`, and only it has the whole line. The relay
   and the server send it only their result, with the exact text it was made from. The app puts it into its newest copy of the line and passes
   one stream to every reader. A result made from a text that has changed since is dropped, and a translation is asked for again. Whoever hands the stream on changes nothing in it, with one
   exception: the private card on its way to a web page (section 6.1).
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
| `call` | the name of the record: `c_` and 1 to 64 letters, digits, `-` and `_`. The app picks it. The recording's id at the server stands in `recording_id` (section 6.4) |
| `at_ms` | the recording clock when the message was made; never goes down in a call |
| `data` | the content of that type |

- UTF-8 without a byte order mark, letters as letters (no `\u0633`), whole numbers without a decimal point (`7000`, not `7000.0`), an empty
  object stays `{}`.
- One message is at most 64 KiB.
- The first message of a call is a `call.state`.
- **One connection holds one record at a time.** The first message on it names the record, and no sound is taken before that. Another name in `call`
  begins a new record, and everything of the old one is thrown away. So the app stops sending under the old name first: a late message with it would
  begin the old name again and empty the new record. Results carry the name of their record. The 21st name closes the connection with `1008`, `too_much`.
- `call.state` `ended` ends the whole call. It is never sent for a record that only begins again.

**A reader needs only this:**

```
another name in call   a new record: throw away everything of the old one, start empty with last = 0
call.snapshot          outside the rules below: section 8. Part 1 sets last = its seq
seq <= last            a repeat: ignore it
seq >  last + 1        something is missing: ask once from last + 1, drop what comes until the answer is there, ask again after 2 s
otherwise              last = seq, also when the type is unknown

data.line              replace my copy of this line when its rev is higher; add it when I do not have it
line.gone              remove the line
check.card, say.text, agreed.changed, call.state     replace what I have
check.gone, say.gone                                 remove the one they name, and no other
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
  "shown": {"text": "إذن تسعة آلاف ريال لكل شيء", "from": "ear1", "corrected": true},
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
| `rev` | 1 in the first message about this line, and 1 more in each one after it |
| `state` | section 5 |
| `start_ms`, `end_ms?` | the line's sound. `start_ms` is fixed from the first message; readers order both sides by it, and lines that start at the same moment by `side` (`me` before `them`), then by `n`. `end_ms` comes with `line.final` |
| `lang?` | the language with the most words: `ar`, `ur`, `en`, `ur-Latn` (Urdu in Latin letters) or another BCP 47 tag. Missing: the engine named none |
| `side_lang?` | only without `lang`: the language the line's side spoke when the line began (`sides` in `call.state` at that moment). It never changes, so a line said before a change of language is painted and read as it was. It is no `lang`: a part that must know the language for sure goes on reading the words |
| `dialect?` | only when the engine says it: `gulf`, `saudi`, `egypt`, `levant`, … |
| `speaker?` | a label when one side has several voices: `s1`, `s2`. Never a name |
| `echo?` | `true`: fewer than 3 words while the other side was loud at the same moment, so this may be a loudspeaker. Decided from the sound at `line.final`. Never a yes, never an answer |
| `cut?` | `true`: only a part of what was said. Its beginning, its end or a word between stands in no line with it, so nobody knows how its sentence goes. Decided at `line.final`, gone only after a tap of our user. Never a yes, a price or an agreement (section 5) |
| `sound?` | `normal`, `quiet`, `clipped` or `gaps`: how the line itself reached ear 1. A pause between words is not `quiet`; `gaps` is a piece missing in a word of it, or a side that was muted all the time. Missing: nobody knows, and the line counts as `normal` |
| `ears` | how many different engines heard the whole line. `1` until ear 2 has answered |
| `ear2?` | `{"ms", "agrees", "text?"}`: how long ear 2 took after the end of the line, and whether it heard the same facts and words. Its `text` stands only in test calls and measurements |
| `heard` | `{"text", "conf?"}`: the words as ear 1 finished them. Missing while the line is `moving` |
| `shown` | section 4.2 |
| `translation?` | section 4.2 |
| `facts` | in the order of `shown.text`, and their places there never overlap. Empty when there is none. A `moving` line may already carry its facts, always as `held`, with only `id`, `kind`, `state`, `in_shown` and `in_translation?` |
| `meta?` | engine names, word times, costs: for the Lab and measurements only. Readers ignore it |

### 4.2 What is painted: `shown` and `translation`

| Field | Rule |
|---|---|
| `shown.text` | the words on the screen |
| `shown.from` | `ear1` or `ear2`: whose words these are |
| `shown.names?` | `true` when a fact is written in another way than the ear wrote it and says the same: a name the way the user's own list writes it (the same sound, never another name), a coin in its usual form ("750 riyals" for "750 reals"), a "not" as a word of its own («مو كراتشي» for «موكراتشي»). Everything outside of the facts stays as it was heard, but for two kinds of words that have their usual form wherever they stand: a name that everybody knows, in Arabic and Urdu letters («لاهور» for «لهور», «عدنان» for «ادنان»), and three Urdu words of numbers (پرسنٹ, منتھس, ایئرز). Possible from `line.final` on |
| `shown.corrected?` | `true` when listening again changed a fact in it |
| `shown.stable?` | only while `moving`, see below. Missing means 0 |
| `translation.lang`, `.text` | lines of `them`: the language our user reads. Lines of `me`: the language the other side hears. One translation for all readers |
| `translation.state` | `moving` or `settled` |
| `translation.stable?` | only while `moving`. Missing means 0 |
| `translation.doubt?` | `[{"at": [from, to], "fact_id?"}]`: after a second try the translation still says something else at this place. With `fact_id` the original value stands beside it. Without `fact_id` nobody said it at all (a made-up "yes", for example), and `at` may cover the whole text. Painted red and wavy with "Translation may be wrong". Such a translation is never spoken and never counts as an answer |
| `translation.was?` | the whole text that stood here as `settled` before another model translated the same words, with any other word, in every language, or with a question mark that came or went. Only more spaces, capital letters and the signs at the end of the line change quietly: nothing here decides whether another word says the same. Our user may have said it already. It stays in every message of the line after that; the next such change puts the text before it here |

- **Room from the first word.** When a line will have a translation, `translation` is there from its first message on, with an empty text until
  the first words come. No `translation` means one row.
- **`stable`** is the length at the start of the text that will not change any more before `line.settled`: it ends after the last word the engine has made
  final. What comes after it is painted grey. It covers whole words only, never goes down, and the text never gets shorter before `line.final`. The
  recording app has already applied the calm rules, so readers paint the text as it comes.
- **When `shown.text` may change after `line.final`:** once at `line.settled`, when ear 2's words are taken. A line that keeps the words of ear 1 may
  change there too, but only where `shown.names` allows it: a name, a coin or a "not" that is found only now is written in its usual way ("paper boat"
  becomes "Paper Boat"), and every other word stays as ear 1 heard it. After that only the words of a fact in doubt
  change: to both readings at `fact.ask`, to the right one when it is clear. A line with a doubt keeps the words of ear 1. All places in the record
  always fit the text beside them.
- **A translation is `settled`** only after code has compared every fact of the line with it.
- **After a changed fact** the recording app waits up to 1.5 s for the new translation and sends both in one message. If it takes longer, the old
  translation goes back to `moving`, with `stable` at the start of the changed fact. If no new one has come after 3.0 s, the old one becomes `settled`
  with a `doubt` at every place that no longer fits. An old number never stands there without a mark. When a translation leaves out a fact or a
  "not", `at` covers the word it would change.
- **A changed translation is shown as "Corrected"**, with `was` in full beside it, until our user has put it away. It is no doubt: `text` is the better
  one, it is not painted red, and it counts as every other. When the
  words of the line itself changed, `shown.corrected` says so and not `was`. `was` is never used for anything but this mark.
- **When no translation comes:** an empty one may stay `moving` until 6.0 s after the end of the line. Then it is `settled` and still empty: this line has
  no translation, and nobody waits any longer. Readers paint it like a line in the reader's own language (below). A reader that wants to say why
  compares `lang` of the line and of the translation. One that is only begun is not empty: it is `settled` at its time (section 5) as it is, with a
  `doubt` for each fact it leaves out. When a whole one still comes later, `line.translation` brings it in both cases.
- Once a line has a `translation` it keeps it, and its `lang` never changes. If the line turns out to be in the reader's own language, the text stays
  empty and `settled`: readers paint the words big and keep the place of the second row. Lines of `both` are translated like lines of `them`.

### 4.3 A fact

| Field | Rule |
|---|---|
| `id` | `"<line id>/f<k>"`, k from 1 in the order they were found. Stable |
| `kind`, `value`, `unit?` | the table below. Only what was said, never a guess. While the fact is not clear: the value whose words stand in the text. Where they do not, as with a lost "not", `missing` names the text. `value` is missing as long as no reading has one |
| `per?` | on an amount, only when it was said: `hour`, `day`, `week`, `month`, `year`, `piece`. Missing means "not said" |
| `range?` | `{"with": "<fact id>", "end": "low"}` or `"high"`: "4 to 5 thousand" is one range, not two prices |
| `soft?` | `true`: said as "about", "around", "a week or so" |
| `two_meanings?` | for a word like کل: `["yesterday", "tomorrow"]` |
| `also?` | `[{"kind": "time", "value": {"min": 590}}]`: the same words can mean this too ("nine fifty"). The checks use such a fact only when the line makes clear which one is meant |
| `ref?` | for a name: its id in the user's own list |
| `in_heard`, `in_shown`, `in_translation?` | where the fact stands in each text. In `heard` a "not" can be a part of the word beside it («موكراتشي»): then its place there is that whole word, and so is the one of a fact beside it |
| `missing?` | the texts in which the value itself does not stand: `["heard", "shown"]`. The place there covers the words it changes |
| `sound` | `[start_ms, end_ms]` of the fact, for "Hear it again" |
| `state` | section 5 |
| `ears` | how many **different** engines heard this value. One engine twice is one, so it is never more than the `ears` of the line, plus one for each other engine that listened again to this line or word |
| `readings` | every value that was heard, in the order it came: `{"value", "unit?", "kind?", "text", "ears"}`. `kind` only when this reading is of another kind than the fact ("5 am" against "5 riyals"); missing means the kind of the fact. Two readings are the same when the shared comparison (`compare` in the tables) says so: 9,000, 9,000 riyals and SAR 9,000 are one reading, 9,000 riyals and 9,000 dollars are two. `text` is what a question or button shows, and it says its own value and no other number: where an ear wrote 48,000 in two pieces, «8 و40,000 ريال», the reading of the last piece is "40,000 ريال", and it is never `clear` on these words. `value: null` means "this ear did not hear it". A reading without `value` means "heard, but it cannot be read as a number": a fact that has only that is never `clear` |
| `tries` | listen-again tries so far, 0 to 3. The quiet check of a `held` fact is none of them, but its engine counts in `ears`. They begin at 1 again when our user taps Listen again |
| `question?` | only in `ask`: `{"lang", "text", "meaning?": {"lang", "text"}}`, the short question our user can ask |

| `kind` | `value` | `unit` | Example |
|---|---|---|---|
| `amount` | number | money: the ISO 4217 code only when the country was said (`SAR`, `AED`, `PKR`), otherwise the plain name `riyal`, `dirham`, `dinar`, `dollar`, `rupee`, `pound`. A check that knows the country from the person's file writes the code into its card | 9,000 riyals |
| `number` | number | the thing counted, when said: the word as it was said, never translated. It is compared only within one language: "3 pages" and "3 phases" are two readings, "3 pages" and "3 صفحات" say nothing against each other | 3 pages |
| `percent` | number | | 15% |
| `duration` | number | `minute`, `hour`, `day`, `week`, `month`, `year`, `installment` | two weeks |
| `time` | `{"min": 210, "half?": "pm"}`, minutes after 12 o'clock, 0 to 719. `half` is only `"am"` or `"pm"` | | 3:30 in the afternoon |
| `date` | `{"day": 15, "month?": 1, "year?": 2027}`, `month` 1 to 12 or `"ramadan"` | | the 15th |
| `weekday` | `"monday"` … `"sunday"` | | on Friday |
| `day` | `"today"`, `"tomorrow"`, `"yesterday"`, `"day after tomorrow"`, `"kal"`, `"parson"`, `"next week"`, `"next month"` | | tomorrow |
| `month` | 1 to 12 | | before the end of December |
| `per` | `"hour"` … `"year"`, `"piece"` | | every month |
| `prayer` | `"fajr"`, `"dhuhr"`, `"asr"`, `"maghrib"`, `"isha"` | `after`, `before` | after Maghrib |
| `event` | `"ramadan"`, `"eid"`, `"national day"`; `"q1"`, `"q2"`, `"q3"`, `"q4"`: a quarter of the year | `after`, `before` | after Eid, in the third quarter |
| `code` | text | | 0551234567 |
| `not` | `"not"` | | we can't |
| `name` | text | | Khalid |
| `yesno` | `"yes"`, `"no"`, `"not yet"` ("inshallah", "we will see", "yes, but") | | agreed |
| `word` | text: an ordinary word that was not heard well | | |

**An answer that nobody can know.** An answer with a yes word and a no word in it that nobody can know ("ok نہیں") is `"no"` while it is `held`, never `"yes"`. When both ears heard it, it gets the two readings `"no"` and `"yes"` with the same `text`, and is asked. "Why not" is a yes only behind a line of the other side that asks for one.

- The first 14 kinds and their words are the ones of the shared tables in `services/madad-core/data/`.
- A full date that a check works out stands in the card, never in `value`.
- An amount with `per` is not `clear` before its `per` fact is clear, and the two ends of a range become clear together.

**A lost "not".** Ear 1 wrote "can", ear 2 heard "can't". The fact points at the word it would change:

```json
{"id": "them-7/f1", "kind": "not", "value": "not", "state": "checking", "ears": 1, "tries": 1,
 "in_heard": [3, 6], "in_shown": [3, 6], "missing": ["heard", "shown"], "sound": [31200, 31540],
 "readings": [{"value": null, "text": "can", "ears": 1}, {"value": "not", "text": "can't", "ears": 1}]}
```

When listening again finds that a fact was never said, `fact.clear` carries `"value": null`. The words that say it are then gone from `shown.text` and from
the translation too (`corrected`), and readers paint and use nothing for it.

## 5. States

```
line:  moving ─► the state of its facts
fact:  held ─► clear
         ├───► checking ─► clear
         │         ├─────► ask ─► clear
         │         ├─────► unsure
         │         └─────► not_checked
         ├───► unsure
         └───► not_checked
       clear ─► checking          a second ear was late, or our user taps Listen again
       not_checked ─► checking    our user taps Listen again, or the relay knows that the number may be another one
```

| State | Meaning | Painted |
|---|---|---|
| `moving` (a line) | the person still speaks | grey after `stable` |
| `held` | waits for ear 2 or for one more quiet check that nobody sees | grey |
| `clear` | settled | white |
| `checking` | the ears do not agree, listen again runs | red word, red wavy line, "Listening again" |
| `ask` | still open after the last try, any kind except `word` | both readings, red wavy line, the question |
| `unsure` | a `word` that stayed open. No question | red word, red wavy line; "Not heard clearly" only when pointed at |
| `not_checked` | one ear is not enough for this fact, and no second one answered; or its quiet check had begun and did not say yes; or its line was cut off. Never used | grey, "Not checked"; white while `checks` is `paused` or `off`, but never in a line with `cut` |

- **Only facts are painted by their state.** The words around them are grey after `stable` while the person speaks and white from `line.final` on, so no
  line goes white, grey and white again. The state of the line is there for the parts that use it.
- **The state of a finished line** is the worst of its facts: `ask` > `checking` > `unsure` > `not_checked` > `held` > `clear`. A line without facts
  is `held` until `line.settled`, then `clear`.
- **A line that was cut off** (`cut`) is never `clear`. The recording app ended it and not ear 1: after a break, in a pause, when the captions stopped,
  when the call ended, or because the next line began. Or the engine's stream was over in the middle of it, and no words of the next stream were joined
  to it: a stream that sends nothing may only be slow. Or its last words had no room in the line (section 6). When ear 1 goes on with it later, the rest
  is a line of its own and is `cut` too: "We do not" and "agree to this price" are no whole sentences. So are the first words of the next stream, when the
  stream before never finished its own, or when they came less than 1.5 s behind a half that went alone. When ear 1's own end still comes in time, the
  line is not cut. When the last words of a stream come only after the next stream's words are a line already, they wait until the line that is being
  spoken by then is over, however it ends. Then the cut line goes (`line.gone`) and all of its words come as a new line at the same `start_ms`, before
  the next line starts. Or the line that is being spoken is joined to them, and both come as one line at once.
  - Ear 1 may also end a cut line with other words, or say it again after a break. Then it goes, and all of it is said anew. When our user or an
    answer had chosen a value in the old line, the new one is `cut` too, although it is whole: he has not read these words, so nothing in them is
    ever `clear` without a new tap.
  - Hearing it again never makes a value in it `clear`, whoever hears it: every ear gets the same half, and "Yes, we agree" may go on with "but not
    now". With one reading it ends as `not_checked`, also when both ears heard the same (`ears: 2`). Two readings are a question, as everywhere. A line
    without facts becomes `not_checked` at `line.settled`.
  - Nothing of it is used: no yes, no price, no card, no sentence, no proof. When the person says it again, that is a line of its own, and that one
    counts. It closes no question in the cut line.
  - Only our user takes `cut` away, with a tap on a value in it (`fact.pick`), here also one that is `not_checked`. Then that value is `clear`, with what it
    waits for (the other end of its range, its `per`), and the line goes on without `cut`. Every other value in it still needs its own tap.
- `clear` with `ears: 1` is allowed only for a fact that sounds like no other value in a line whose `sound` is good, or after an answer or a tap. Without an answer or a tap a `not`,
  a `yesno` and a name always need two. A date or a time sounds like another one when its day, hour or minute does (13 and 30 January, 4:15 and 4:50).
- **An open question closes** when the side that said it says exactly one of the readings again, in a later line where it is clear and both ears heard
  it, or when our user taps one. The other side saying a reading closes nothing. In a line that was cut only the tap does, and
  so it is when one reading says that nothing was said ("Did you say 15%?"): a number in a later line does not tell that it was in this one too.
- **In `ask` both readings stand in the texts**: `shown.text` and `translation.text` hold "15% or 50%?" in their language, and `in_shown` and
  `in_translation` cover it. No reader builds this sentence. Only a "not" keeps its own word in the translation, marked at `in_translation`:
  what the other ear heard instead of it has no translation.
- **A late answer** never changes the words of a settled line. But until 6.0 s after the end of the line, an ear that hears another value, another name or a
  "not" still opens a doubt (`fact.checking`, `by: "ears"`), also on a `clear` or a `not_checked` fact or as a new
  one. After that only our user's Listen again does.
- **When nobody can hear a line again** (`not_heard_again`, section 9), nothing waits for it. A fact for which one ear is enough is `clear`. Every other
  fact of the line becomes `not_checked` at once, not only after 6.0 s: grey, and never clear by itself. Our user's Listen again opens it. So does the relay,
  in the same 6.0 s, when it knows that the number may be another one: an ear heard another one while the person still spoke, or "subah" stands
  directly before it, which sounds as "sawa", a quarter more, does. Then it is a doubt like every other.
- **An open `held` ends,** at its limit, when the call ends or when nobody can hear it again, by what was heard so far. With two or more readings it is
  `clear` when the quiet check found the right one, otherwise `unsure`. With one reading it is `clear` when two ears heard it or
  one ear is enough for it, otherwise `not_checked`, also when no answer came in time. But once its quiet check has begun, only a yes of that check
  makes it `clear`: two ears that agree on a word that was hard to hear may both be wrong. Without that yes it is `not_checked`, also with `ears: 2`.
- **Two `held` facts may be one number.** Ear 1 wrote "5000 and 600", and ear 2 heard 5,600. Then all but one of the pieces go from `facts`: at
  `line.settled`, or in the message about the one that stays. That one keeps its id, and its `in_heard` covers the words of all of them. Only a `number`
  or an `amount`, and only while every piece is `held`, so nobody has used one. Every other fact of a finished line stays in it.
- **A value that the rules cannot read for sure is never `clear` by hearing the same again.** "8-1000 riyals", written so by both ears, ends as
  `not_checked`, like a number without a value, unless a later listening hears one that can be read.
- From `checking` a fact may also become `not_checked`, but only with exactly one reading: our user tapped Listen again, and again no other ear heard it.
- `ask`, `unsure` and `not_checked` stay as they are when the call ends.

**Time limits**, on the steady clock of the recording app, never on `at_ms`:

| From | To | Limit |
|---|---|---|
| a word is spoken | it is in a `line.words` | 0.8 s for 95 of 100 |
| the line ends | `line.settled` | 1.2 s for 95 of 100, 1.5 s at most |
| the line ends | the translation is `settled` | 2.0 s, or 3.0 s when a word changed; 6.0 s at most while it is empty |
| `held` | another state | 6.0 s at most, then it ends as said above |
| `checking` | `clear`, `ask` or `unsure` | 2.5 s for half of them, 6.0 s at most |
| the fact is clear | its card | 0.3 s; the sentence to say 3.0 s |
| both said yes | the green card | 1.0 s |

Words that a break held up, so that their `line.final` comes 1.45 s after the end of the line or later, are heard by the other ear like any others.
So all times of such a line, also the 6.0 s for a late answer, count from its `line.final` and not from its end.

When a limit is over, the computer wakes up, or the relay comes back without this call, the recording app itself ends what is open: `checking`
becomes `ask`, or `unsure` for a `word`; `held` ends as said above; an open card goes.

`check` of the player refuses only what is over an "at most" of this table, or over the 3.0 s for a new translation (section 4.2). It counts
the other times and says in a note when a call misses them, all but the first row: no message says when a word was spoken.

## 6. Message types

| Type | When | `data` |
|---|---|---|
| `call.state` | first message of a call, then with every change | section 6.4 |
| `line.words` | words or live translation of a moving line. At most 10 a second for each side | `{"line"}` |
| `line.final` | the line ended. Its facts are found and `held` | `{"line"}` |
| `line.settled` | exactly once for every finished line: ear 2 has answered, is late, could not hear it, or is not used | `{"line", "changed"}` |
| `line.translation` | the translation of a finished line came or changed | `{"line"}` |
| `line.gone` | the line is taken back | `{"line_id", "reason"}`, `reason`: `echo`, `empty` |
| `fact.checking` | a fact is in doubt, or its next try starts | `{"line", "fact_id", "by", "command_id?"}`, `by`: `ears`, `user` |
| `fact.clear` | a fact is settled after `line.settled` | `{"line", "fact_id", "changed", "by", "command_id?"}`, `by`: `ear2`, `listen_again`, `answer`, `tap` |
| `fact.ask` | still open after the last try | `{"line", "fact_id", "command_id?"}` |
| `fact.unsure` | a `word` stayed open | `{"line", "fact_id", "command_id?"}` |
| `fact.not_checked` | no second ear answered in time, or none could hear it again | `{"line", "fact_id", "command_id?"}` |
| `check.card` | a card comes or changes | `{"card"}`, section 6.1 |
| `check.gone` | the card leaves | `{"card_id", "reason"}` |
| `say.text` | one sentence to say, or a short note | section 6.2 |
| `say.gone` | it is taken away, or an earlier answer is | `{"id", "reason"}`, section 6.2 |
| `agreed.changed` | the deal of this call changed | section 6.3 |
| `call.snapshot` | the answer to a late reader | section 8 |

- A side has at most one `moving` line. Its `line.final` comes before the next line of that side starts.
- **Order for one line:** `line.words` (any number) → `line.final` → `line.settled` → `line.translation` and `fact.*` in any order. `line.gone` may come
  at any time and is the last one.
- **`changed`** in `line.settled`: `shown.text` is not the text of `line.final`. In `fact.clear`: the value is not the one ear 1 wrote; the `kind` may
  change with it.
- At `line.settled` facts that agree are `clear`, or stay `held` for the quiet check when ear 1 was not sure of the word
  or the `sound` of the line is `quiet`, `clipped` or `gaps`. Facts that differ are
  `checking`, and the first `fact.checking` follows at once. Facts whose ear is late stay `held` until the next engine answers; when ear 2 is not
  used, a fact that needs it may be `not_checked` already here. Only a fact of the kind `word` may be `held` with two readings that differ: that is
  the quiet check of section 5, and it ends as `clear` or `unsure`.
- **Every line that began ends** with `line.final` or `line.gone`, at the latest 2 s after a break, a pause or the end of the call.
- **A line is cut** at a sentence end, a comma or a pause near 160 units, or after 12 seconds at the next small pause, at the latest after
  18 seconds, and never inside a fact. 2,000 units is the hard limit.
- `reason` in `check.gone` and `say.gone`: `replaced`, `closed`, `not_important`, `wrong`, `answered`, `expired`, `fact_changed`, `line_gone`, `file_changed`,
  `call_ended`. What goes with `call_ended` goes before the `call.state` that says `ended`.
- **When a fact in `why` changes, or its line goes,** the card, the sentence and every earlier answer made from it go first (`fact_changed`, `line_gone`),
  and any yes or agreed point that stood on it is taken back with `agreed.changed`, also before the change of its line is sent.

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
 "why": {"line_id": "them-188", "fact_id": "them-188/f1"}, "since_ms": 312400}
```

| `check` | `title_key` | `level` | `vars` |
|---|---|---|---|
| 1 | `check.price_changed`, or `check.deal_changed` when `agreed` is not an amount | amber | `agreed`, `now`, `agreed_for?` and `now_for?` (lists of topics), `difference?` only when both are for the same topics |
| 2 | `check.changed_in_call` | amber | `before`, `now` |
| 3 | `check.extra_work` | amber | `part` (topic), `own_price?` (missing: not included in the deal) |
| 4 | `check.day_off` | amber | `date` (`"2027-01-15"`), `country`, `reason` (`weekend`, `holiday`), `holiday?` (names), `expected?` (`true`: this holiday is not certain yet), `better?` (date), `days?` (7 times `{"date", "off"}`) |
| 5 | `check.promise` | amber | `by` (`me`, `them`), `what` (names), `due` (date), `new_due?`, `times?` |
| 6 | `check.your_rule` | amber | `op` (`at_least`, `at_most`, `never`), `limit?` (missing for `never`), `now`, and as its second line `agreed?` with `agreed_for?`, `now_for?`, `difference?`, or `before?` |
| 7 | `check.not_sure` | red | none: the readings stand in the fact |
| 8 | `check.other_words` | teal | `said` (text), `clock?` (`{"me": {"city", "names?", "date?", "time"}, "them": {"city", "names?", "date?", "time"}}`), `number?` |
| 9 | `check.both_yes` | green | `item_ids` |

- `agreed`, `now`, `before`, `difference`, `limit`, `own_price` are **values**: `{"kind", "value", "unit?", "per?"}` as in a fact, or
  `{"kind": "text", "names": {"en", "ar", "ur"}}` for "Separate price".
- **The two clocks** of check 8: `time` is the time of day there, always `HH:MM` with 24 hours. `city` is the English name, and `names` the same in three
  languages.
- **One number, one card.** When a number breaks a rule and is another one than before as well, only the card of check 6 comes. It carries the
  `vars` of check 1 (`agreed`, …) or of check 2 (`before`) beside its own, never both, and their proof behind the `rule` proof: a reader shows the earlier
  value as the second line. When only the rule is kept again, the same `id` comes back as a card of check 1 or 2, and the other way round.
- **A rule with `never`** forbids a topic or a kind of value, because code has to compare something. In the person's file it carries a topic alone ("no
  discount"), or a value without a number, such as `{"kind": "duration", "unit": "installment"}` ("never in instalments"). Its `text` is only for the
  card. A rule that has neither would be silent for ever, so it is refused when the file is made.
- **Texts are keys plus `vars`.** The reader's own language file writes the words. Numbers and dates never come as ready sentences.
- **Proof** has at least one entry for checks 1 to 6 and 9:

| `kind` | Fields |
|---|---|
| `this_call` | `line_id`, `fact_id?`, `start_ms`, `end_ms`, `said_by`, `quote`, `quote_lang` |
| `call`, `voice_note` | `recording_id`, `start_ms`, `end_ms`, `said_by`, `quote`, `quote_lang`, `at` (date and time with offset), `playable` |
| `document` | `file_id`, `name`, `page?`, `quote`, `quote_lang`, `at?` |
| `rule` | `rule_id`, `text` |
| `calendar` | `country`, `date`, `names?`, `source` |
| `web` | `url`, `title`, `place?`, `quote`, `checked_at` |
| `user` | `text`, `at`, `said_by?` (`me`, `them`) |

- **`recording_id`** in a proof is the id of `GET /api/sessions/{id}`, never the id of a sound file.
- **A yes by hand:** `said_by` says whose yes our user tells us about, `me` after `agreed.i_said_it`, `them` after `agreed.they_said_yes`. A reader
  writes "You read it aloud" or "You heard the yes" in its own language. Such a proof has no `quote`. Its `text` says the same in English, for readers
  that do not know `said_by`; nobody shows it as words of the other side.
- **`"private": true`** must stand on every card of check 6 and on every card with a `rule` proof. A window that is being shared, a page or card for
  the client and an export never hold a private card. The `text`, `meaning`, `note` and `points` of a sentence never hold anything from a rule. On the
  way to a web page a private card keeps `id`, `check`, `level`, `title_key` and `private`, and no other field: `vars` and `proof` are taken out, and
  `why`, `topic`, `file_id` and `since_ms` too.
- **`"trial": true`** stands on a card whose check found fewer than 90 of 100 problems in our test talks, or was never counted. A customer gets
  no such card at all: the server names the check in `quiet` in the ticket of the call. The people of our trial get it, because the server names
  it in `trial` there, and the call window writes "test" behind the title. Missing on every other card. The phone and the web page do not know
  the field and show the card without the word. On a private card on its way to a web page it is taken out like the rest.
- **`file_id?`** on a card, a sentence and the deal: the person or project whose file was used; missing means no file was used. The recording app
  drops every `check.card`, `say.text` and `agreed.changed` whose `file_id` is not the one of the last `call.state`.
- **`why`** always has `line_id`. `fact_id` is missing when the whole line is the reason.
- **The answer to a question about no line** names the newest settled line in `why`. When it has `sources` and no `fact_id`, it stands on its sources only: it
  stays when that line changes or goes. Before the first settled line a window sends no question.
- **Not certain yet:** `expected` stands on the card for Eid and every other holiday that follows the moon or is not announced.
- **The week on the card:** `days` is the week of `date`, Monday to Sunday everywhere. A day is `off` when one of the two sides does not work on it:
  with London and Riyadh that is Friday, Saturday, Sunday and the holidays of both. `better` is a day that is good for both; on the first card it may
  also be one outside this week.
- **Another day of this week:** after `card.day` the same card comes again, with the same `id` and `better` = that day, and then a new sentence for it,
  with the `command_id` of `card.day`. When that day is off, or is none of the seven in `days`, nothing happens.
- **One card at a time.** The recording app decides the order and sends `check.gone` for the old one before the `check.card` of the next. The fact in
  `why` wears the colour of the open card.

### 6.2 A sentence to say

```json
{"id": "say-12", "purpose": "reply", "lang": "en",
 "text": "We agreed 5,000 riyals for the website on 1 December. The app has its own price. Shall I send it today?",
 "meaning": {"lang": "ar", "text": "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر. التطبيق له سعر منفصل. هل أرسله لك اليوم؟"},
 "card_id": "card-7", "why": {"line_id": "them-188", "fact_id": "them-188/f1"}}
```

- A sentence comes **whole and already checked by code**. It never changes on the screen, because our user may be reading it aloud. Another
  sentence has another `id` and takes its place.
- `purpose`: `reply`, `read_back`, `answer`, `missed`. `sources?`: proof entries of an answer (`web`, `document`, `call`,
  `voice_note`). A voice note says whose words they are and when, as an earlier call does, and it is shown the same way.
- `note?`: `{"lang", "text"}`, a short hint only for our user ("James agrees. You can go on."). At least one of `text` and `note` is there.
- **`command_id?`** names the command that this sentence answers: `say.ask`, `say.another`, `say.missed` or `card.day` (section 7). Missing means that
  nobody asked for it. A corrected answer has a new `id` and may carry the same `command_id`; the wrong one is taken back first.
- **Earlier answers.** The side panel keeps every sentence with the purpose `answer`, also when the strip shows another one or none. `say.gone` with
  `fact_changed`, `line_gone`, `file_changed` or `wrong` takes it back there too, and may name an answer that left the strip long ago: its price changed,
  or its line went. With every other reason a sentence only leaves the strip.
- **What did I miss?** After `say.missed` comes one `say.text` with the purpose `missed`. Instead of `text` and `note` it has `points`: one to three
  `{"line_id", "text"}`, the oldest first, in `lang`, the language our user reads. Who spoke and the minute come from the line. A point whose line is not
  settled, or ended more than 60 seconds ago, is dropped, and without a point nothing comes. `why` names the line of the newest point. When a clear
  fact of one of these lines is doubted, its words change, or the line goes, the sentence goes first. When no sentence comes within 5 seconds, the window
  says in its own words that there is nothing to tell from the last minute.
- The sentence does not leave with its card. It stays until the next one, `say.gone` or the end of the call.

### 6.3 The deal of this call

```json
{"state": "draft", "items": [
  {"id": "ag-1", "version": 1, "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
   "deal": {"value": {"kind": "amount", "value": 5000, "unit": "SAR"},
            "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
                       "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]},
   "offer": {"value": {"kind": "amount", "value": 4000, "unit": "SAR"}, "by": "them", "state": "proposed",
             "proof": [{"kind": "this_call", "line_id": "them-188", "start_ms": 308100, "end_ms": 311900, "said_by": "them",
                        "quote": "So it's four thousand for everything.", "quote_lang": "en"}]}}
]}
```

- `state`: `none`, `draft`, `reading_back`, `waiting_them`, `waiting_me`, `agreed`. With `agreed` comes `agreed_at` (date and time with offset).
- Each message carries **all** items. `deal?` is what both sides said yes to, `offer?` is what one side says now: `state` `proposed`, `read_back`,
  `yes_me`, `yes_them`. A new offer never overwrites the deal. An item with neither is "Not said yet", and one without a deal has `version` 0.
- When both said yes, the offer becomes the deal and `version` grows by 1. The `proof` of a deal made in this call holds the line with the value and
  the line with the yes of each side. `agreed` stands only when no item has an `offer`.
- **A yes counts only inside a read back.** `agreed.read_back` freezes the points and their values; the yes covers exactly these. What is said later stays
  `proposed`.
- **Our user's yes** (`yes_me`) is the reading itself: `agreed.i_said_it`, or a line of `me` during `reading_back` that says all these values.
- **Their yes** (`yes_them`) is their next line that starts after our user's last line has ended, during `waiting_them`. It needs a `yesno` fact that is
  `clear` with `ears` of 2 or more, on a line without `echo` and not of side `both`. "Yes, but", "inshallah" and a new number are not a yes,
  and after one of them our user has to speak again before their next yes counts.
- **While ear 2 is off** (`checks` is `paused` or `off`) nobody can check their yes. Then, and only during `waiting_them`, our user may say it:
  `agreed.they_said_yes`. The deal becomes `agreed`, and in its `proof` a `user` entry with `said_by: "them"` stands where the line with their yes
  would be, never beside a yes that two ears heard. The `why` of the green card is then the line with the value. While `checks` is `on`, or in another
  state, nothing happens.
- **`agreed.stop`** ends a read back or the waiting for the yes: `state` goes back to `draft`, the points that were read back are `proposed` again, and
  nothing is agreed. The sentence of the read back goes before that (`closed`).
- **`waiting_me`** is kept for a read back by the other side. No writer sends it yet. A reader shows "Your yes is missing".
- Quotes are taken from `shown.text`: only the sentence with the clear fact, never an open question.

### 6.4 The state of the call

```json
{"contract": "1.6.0", "state": "live", "captions": "on", "checks": "on", "sentences": "on", "wall": "2026-12-25T11:02:10+03:00", "level": "needed",
 "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA", "city": "riyadh"},
           "them": {"lang": "en", "name": "James", "tz": "Europe/London", "country": "GB", "city": "london"}},
 "file_id": "p_james", "pack": {"state": "ready", "read": 7, "of": 7}, "app": "Zoom"}
```

- Each `call.state` carries everything that is known and replaces the one before.
- `state`: `before` (nobody speaks yet), `live`, `paused`, `after` (the recording ended, the agreement and the last results still come), `ended` (the last
  message). `captions`: `on`, `reconnecting`, `off`. `checks`: `on`, `paused` (the relay or ear 2 cannot be reached), `off` (our user switched them off).
- `checks_why?` stands only beside `paused`: `used_up` means that this call has had as many checks as it may. Captions go on. It ends when `checks` is `on`
  again. Without it the pause is for a moment, and a window promises nothing else. A window says `used_up` once and calmly, without red and without an offer.
  `language` means that the server has no translation and no checks for the language of this call yet: it is said in the same way and ends in the same way,
  mostly because the call goes on in another language. `language_unknown` means that nobody knows the language of this call yet, and until then there is
  no translation and there are no checks: a window does not say that a language is not ready, and does not promise that it becomes known. A reader that does not know a reason takes the pause as one without it.
- `sentences?`: `on`, or `off` while nobody can write a sentence (switched off, no key, this month's money used). Missing means `on`. With `off` a
  window sends no question (`say.ask`), and its button says why. `sentences_why?` stands only beside `off`: `used_up` means that this call has had as
  many as it may. It stays so until the call ends, and the next call begins with `on`. A window says it once and calmly, without red and without an offer.
- `looks?`: `on`, or `off` while no model looks at the lines (switched off, no key, its money used, or it does not answer). Missing means `on`. The second
  ear goes on, so `checks` stays `on`, but only the plainest prices are compared. It is `off` too while one of the checks 1 to 6 is off for this person
  (section 6.1): the other checks go on, and a line without a card may still have the problem that nobody tells.
- `translator_used_up_ms?`: when the money for the first translator of this call was used up, on the recording's own clock. From there on a simpler one
  translates every line alone. It stays where it is until the call ends, and the next call begins without it. Left out while it has not come, and
  again when the first translator is back, because the two sides speak languages with a larger sum: the end of that one is told at its own place.
  A window says it there between the lines, in one calm sentence, without red and without an offer. To who reads only what was said it says nothing.
- `sides`: `lang`, and what is known of `name`, `tz`, `country` and `city?`, an `id` of `services/madad-days/data/cities.json`. The time zone is not enough
  for a prayer time: the sun sets at 17:05 in Lahore and at 17:49 in Karachi. For the other side they are missing until our user has set them once.
- `wall` is the time of day at this message's `at_ms`. It stands in every `call.state`, whatever that one comes for. Count the time of day from the
  last one.
- `level`: `captions`, `needed`, `every_line`. `pack?`: how much of the person's file the checks have (`none`, `reading`, `ready`), never more than the relay
  says. Without a `ready` pack, with `looks: "off"` and while `checks` is not `on` no reader says "Nothing to fix": it says what is not checked.
- `missing?`: where the sound of a side was missing although somebody spoke there (macOS 26 loses the computer's sound now and then), the oldest first:
  `[{"side": "them", "start_ms": 402100, "end_ms": 410300}]`, on the recording's own clock, a second or longer each. Left out while there is none. A window
  shows each one between the lines, with its length. No reader takes such a place for a silence, for a yes or for an answer that did not come.
  `maybe: true` on one: for a part of it nobody can say whether anything is missing. It is as long as it can be, and a window says "may be missing".
- Optional: `file_id`, `recording_id` (the recording's id at the server, never the `call`), `app`, `device`, `message_key` with `vars` (a text of the
  language file, for example `call.reconnecting`; a raw error is never shown).
- **Another person or project:** first the open card, the sentence, the earlier answers and the deal of the old file go (`file_changed`), then
  `call.state` carries the new `file_id`. Late results for the old file are dropped.

## 7. Commands of the user

A window sends a command to the recording app. There is no answer of its own: what changes comes as normal messages.

```json
{"v": 1, "command": "fact.pick", "command_id": "k-81", "call": "c_7f3k", "data": {"line_id": "them-142", "fact_id": "them-142/f1", "reading": 1}}
```

`data` is always there: an empty object where the table says "none".

| Command | `data` | The user |
|---|---|---|
| `fact.pick` | `line_id`, `fact_id`, `reading` (its place in `readings`, from 0) | taps the right reading |
| `line.listen_again` | `line_id`, `at?` (a place `[from, to)` in `shown.text`) | wants a line or a word heard again, while it is `clear`, `unsure` or `not_checked`. In every other state no window offers it: a round is running, or both readings stand there to be tapped |
| `card.not_important`, `card.wrong`, `card.close` | `card_id` | answers a card |
| `card.day` | `card_id`, `date` | takes another day of the week on a card of check 4 |
| `say.another`, `say.close` | `id` | wants another sentence, or none |
| `say.ask` | `text`, which may be empty | asks something. Empty: wants any good answer to the other side's newest line |
| `say.missed` | none | wants the last 60 seconds in at most three points |
| `level.set` | `level` | changes how often help comes |
| `file.pick` | `file_id` or `null` | picks another person, or no file |
| `agreed.read_back`, `agreed.i_said_it` | none | starts the read back, has read it aloud |
| `agreed.they_said_yes` | none | heard their yes, while ear 2 is off |
| `agreed.stop` | none | ends the read back or the waiting; nothing is agreed |
| `agreed.send_card` | none | opens the card for the client. The user sends it, nothing goes out by itself |
| `agreed.remove` | `item_id` | takes a point out |

- **An empty `say.ask` has no answer in the first version.** The desktop window has no button for it, and the relay asks nobody.
- **An answer that comes later names its command.** `command_id` stands on the sentence that answers `say.ask`, `say.another`, `say.missed` or `card.day`, and
  on every `fact.*` message of the round that `line.listen_again` began: from its first `fact.checking` to the message that ends it. The other commands are
  answered at once, and nothing names them.
- The window makes the `command_id`, and never one that another window of this call can make too. A command with a `command_id` that was already seen is
  ignored, so a double tap counts once.

## 8. Late readers

A reader that opens late, loses a message or reconnects asks the recording app (or the player) with:

- `from=<seq>`: the first message it wants, that is the last one it has + 1. Without `from` it gets a snapshot.
- `lines=<n>`: at most the newest n lines, and in addition those that the card, the sentence and the deal point to. Without it, all.

The answer is **a replay** (every message from there on) when the app still has them, about the last 2 minutes, otherwise **a snapshot**:

```json
{"part": 1, "last": true, "older": 0, "call": {"contract": "1.6.0", "state": "live", "captions": "on", "checks": "on",
 "wall": "2026-12-25T11:02:10+03:00", "level": "needed", "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}},
 "agreed": {"state": "none", "items": []}, "lines": []}
```

- The snapshot comes in parts of at most 64 KiB, directly one after another. Each part is a `call.snapshot` whose `seq` is the number of the newest message
  that is already in it; a snapshot takes no number of its own. The next message has `seq` + 1. All parts of one snapshot carry the same `seq` and the
  same `at_ms`, and `wall` in `call` is the time of day at this `at_ms`.
- Part 1 holds `call`, `agreed`, the open card (`card?`), the sentence (`say?`), the lines these three point to, and the newest lines. The other parts
  hold older `lines`. Newest line first. A reader can paint after part 1. Only the part with `"last": true` has `older`: how many lines were left out.
- A snapshot replaces everything the reader had, also the earlier answers: a `say.gone` may be among what it missed. Old lines stay on the screen until
  the last part is there; then lines that were in no part go, when `older` is 0.
- The recording app keeps line records, not old messages: `line.words` are forgotten when the line is final. So its memory stays flat.

## 9. What each part does

| Part | Gives | Reads |
|---|---|---|
| hearing (recording app, relay) | `line.*`, `fact.*`, `call.state` | the sound, the names for this call |
| checks and sentences (relay, server) | `check.*`, `say.*`, `agreed.changed` | `line.settled`, every `fact.*`, `line.gone`, `call.state`, the person's file |
| windows (computer, phone, web) | commands | everything |
| tests and measurements | test calls through the player | everything, compared with a golden file |

The recording app also gives the relay work to do, such as hearing a line again, as `{"type": "job", …}`. A job is no message of this contract: it has no
`seq`, no reader gets it, and its form stands in `services/assist-relay/PROTOCOL.md`. Two ears are two companies: a job about a line says whose engine
wrote it live (`ear1?`: `soniox`, `assemblyai`, `elevenlabs`, or two of them with a `+`), and no engine of that company hears the line a second time.
An app that does not know it leaves it out, and then it counts as Soniox.

What the relay could not hear or translate again is told once for each line, so that nobody waits for it. These two are results for the recording app and
no messages either:

| Result | Fields | What follows |
|---|---|---|
| `not_heard_again` | `line_id`, `why`; for one word that our user tapped also `fact_id` and `round` | section 5 says it for the line. A tapped word is again what it was before |
| `not_translated` | `line_id`, `why` | what ear 1 has translated is taken, with a `doubt` at every place that does not fit |

`why` is a short word for the log, such as `too_old`, `busy` or `no_ear`. An unknown one counts like the others.

A real call keeps the last record of each line with the recording, under the same access, keeping and deleting rules as its transcript.

## 10. Test calls and the player

A test call is a text file with one message in each row (JSON Lines), in the order of `seq`. The first row is a header, not a message:

```json
{"madad_call": "1.3.0", "name": "story-en", "title": "A price that changed", "duration_ms": 610000,
 "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}, "invented": true}
```

- Test calls hold only invented words, people and numbers. The sound or the words of a real person never become a test call.
- `wait_ms?` beside `seq` (only in the file): the player waits this long before the message, only while the call is paused or after the recording. It
  takes the field out before it sends.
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
| 1.19.0 | 2026-12-29 | `translator_used_up_ms` in `call.state` can go away again: when the two sides turn out to speak languages with a larger sum, the first translator is back in the same call, and the window went on saying that a simpler one translates |
| 1.18.0 | 2026-12-29 | No new field in a message. What the recording app gives the relay beside them, the jobs to hear a line again, says whose engine wrote the line live (`ear1`, section 9): when Soniox was full, the captions came from AssemblyAI, AssemblyAI heard the same line again, and a price was `clear` although one company had heard it |
| 1.17.0 | 2026-12-28 | `language` in `checks_why`: a call in a language that is not open for customers has no translation and no checks, and a window said that they are off right now · `language_unknown`: an English call on Auto was told that its language is not ready, before anybody had heard which one it is |
| 1.16.0 | 2026-12-28 | `was` in a translation: two models translate every line, the quicker one stands there when the other one is late, and the other one's text takes its place. "Khalid" became "Omar", and nobody was told · `translator_used_up_ms` in `call.state`: when the money for the better translator was used up in the middle of a call, the lines after it came from a simpler one, and nobody knew |
| 1.15.0 | 2026-12-28 | `trial` on a card: a check that finds too few problems is off for customers, and the people of our trial have to see which cards those are · `looks` is `off` too while one of the checks 1 to 6 is off for this person: without its card a wrong price stood under "Nothing to fix" |
| 1.13.0 | 2026-12-28 | Said exactly, no new field: `not_checked` may still become `checking` by the ears. 470,000 stood grey for 74,000, although an engine had heard the right number before the person went on |
| 1.13.0 | 2026-12-28 | Said exactly, no new field: a name, a coin or a "not" that is found only at `line.settled` may be written in its usual way there, and the button for a piece of a number says a plain number. A question offered «8 و40,000 ريال», which everybody reads as 48,000, and stored 40,000. An answer that nobody can know ("ok نہیں") is asked with a yes and a no, and never counts as a yes |
| 1.12.0 | 2026-12-27 | `missing` in `call.state`: when the computer lost the other side's sound for some seconds, the call looked as if nobody had spoken there. `maybe` on one whose length nobody knows for sure |
| 1.11.0 | 2026-12-26 | `side_lang` in a line: after a change of language in a call without a translation every older line was painted and read as the new language |
| 1.10.0 | 2026-12-26 | `cut` in a line: a sentence that a break cut off looked like a whole one, and its first half could be taken for a yes or a price. A question whether something was said at all is closed only by a tap |
| 1.10.0 | 2026-12-25 | Said exactly, no new field: what else `shown.names` allows, and where a "not" stands that the ear wrote into another word. "750 reals" and «موكراتشي» stood on the screen as the engine wrote them, without a red line, and the translation was made from them |
| 1.10.0 | 2026-12-25 | Said exactly, no new field: what `sound` says, and that every fact of a line with bad sound gets the quiet check. Two ears can write the same wrong price when nobody could hear it well |
| 1.9.0 | 2026-12-25 | `checks_why` in `call.state`: when the checks of a call were used up a window said that they are off right now, as if they came back |
| 1.8.0 | 2026-12-25 | The earlier value on a card of check 6: one number gave two cards, and the second one said only half of it |
| 1.7.0 | 2026-12-25 | `looks` in `call.state`, `pack` never says more than the relay has, and what stands in the place of "Nothing to fix". While nobody looked at the lines, or nobody could read the file, a line without a card looked as if it fitted |
| 1.7.0 | 2026-12-25 | `sentences_why` in `call.state`: when the suggested answers of a call were used up no window could say so, and a question waited for an answer that could not come |
| 1.7.0 | 2026-12-25 | Said exactly, no new field: a value that cannot be read for sure is never `clear` by hearing the same again. Both ears can write the same broken number: hearing it twice proves nothing |
| 1.6.0 | 2026-12-25 | `voice_note` in the `sources` of an answer: what stood only in a voice note of the person's file was answered with "I am not sure" |
| 1.5.0 | 2026-12-25 | The `text` of `say.ask` may be empty: "Help me" with an empty field did nothing |
| 1.5.0 | 2026-12-25 | `sentences` in `call.state`: a question went out although nobody could write a sentence, and no answer ever came |
| 1.5.0 | 2026-12-25 | `recording_id` of a proof is named exactly: with the id of a sound file "Open" finds nothing |
| 1.5.0 | 2026-12-25 | Said exactly, no new field, for lines and facts: the first `rev`; lines that start together; places that never overlap; no `stable`; no `value`; the unit of a `number`; `half`; `tries` after a tap; when one ear is enough; what closes a question: each of them could be read in two ways |
| 1.5.0 | 2026-12-25 | Said exactly, no new field, for messages and times: what `check` refuses and what it only notes; `not_checked` at `line.settled`; a `kind` that changes; what goes before the end of the call and before a change: the text did not say it, so two parts could do it in two ways |
| 1.5.0 | 2026-12-25 | Said exactly, no new field, for cards, sentences and the deal: the fields of a private card on a web page; `better` outside the week; a corrected answer; `version` 0; a yes after "yes, but"; the sentence of a read back that is stopped: only the pretend call showed it |
| 1.5.0 | 2026-12-25 | Said exactly, no new field, for the state, commands, late readers and files: `wall` in every `call.state`; an empty `data`; lines beside `lines=n`; `older` only in the last part; where `wait_ms` may stand: the text named only some of the cases |
| 1.4.0 | 2026-12-25 | `command_id` on an answer that comes later: a window could not tell which question an answer belongs to |
| 1.4.0 | 2026-12-25 | `say.gone` may name an earlier answer: the side panel went on showing an answer whose price had changed |
| 1.4.0 | 2026-12-25 | `call` is the recording app's name for its record, never the recording's id at the server, and a new name begins a new record: app, relay and server had read it in different ways |
| 1.4.0 | 2026-12-25 | A line whose translation never comes says so after 6.0 s, instead of waiting for ever |
| 1.4.0 | 2026-12-25 | `not_heard_again` and `not_translated`: what cannot be heard or translated again is told at once, so no word stays red or grey for nothing |
| 1.4.0 | 2026-12-25 | `names` beside `city` on card 8: the text did not say in which language the city stands, nor how `time` is written |
| 1.4.0 | 2026-12-25 | What a rule with `never` has to carry: without a topic or a kind of value it could never speak |
| 1.4.0 | 2026-12-25 | Said exactly, no new field: how an open `held` ends, with one reading and with two; the quiet check is not counted in `tries`; `checking` ends as `not_checked` in the picture too; no two windows make the same `command_id` |
| 1.3.1 | 2026-12-25 | Said exactly, no new field: a fact never has more `ears` than engines that can have heard it |
| 1.3.0 | 2026-12-25 | `agreed.they_said_yes`, and `said_by` on a proof of the kind `user`: while ear 2 is off nobody but our user can say that the other side said yes |
| 1.3.0 | 2026-12-25 | `agreed.stop`: a read back could be started and not ended |
| 1.3.0 | 2026-12-25 | `waiting_me`: the text did not say that nobody sends it yet |
| 1.3.0 | 2026-12-25 | `expected` on a day off: Eid is certain only on the evening before |
| 1.3.0 | 2026-12-25 | `city` of both sides: in one time zone the sun does not set at the same time |
| 1.3.0 | 2026-12-25 | `card.day`: our user chooses from the week on the card. The text did not say on which day this week starts, nor that a day is off when only one side is closed |
| 1.3.0 | 2026-12-25 | `say.missed`, and `points` in a sentence with the purpose `missed`: each point opens its line |
| 1.3.0 | 2026-12-25 | Jobs for the relay are named: they look like messages and are none |
| 1.3.0 | 2026-12-25 | `event` knows the four quarters of a year: people say when that way ("we deliver in Q3") |
| 1.3.0 | 2026-12-25 | Said exactly, no new field: the value of a fact that is not clear is the one that stands in the text; `at` of `line.listen_again` is a place; all parts of a snapshot carry the same `seq`, and `wall` belongs to its `at_ms`; what the window says when nothing was missed |
| 1.2.1 | 2026-12-25 | The schema refuses what section 6 already forbade: a settled line with a fact that has two readings and is `clear`. `checking` may end as `not_checked` when the fact has only one reading: Listen again heard nothing new |
| 1.2.0 | 2026-12-25 | A reading may say its own `kind`: two engines can hear a time and a price for the same words, and a tap must find the right one |
| 1.1.0 | 2026-12-25 | Before any reader existed: every message carries the whole line; one part gives the numbers; `line.settled`, `line.gone`, `say.gone`, `not_checked`; kinds of the shared tables; a lost "not"; a wrong translation; values only as they were said; deal and offer apart; private cards; proof that opens; commands; snapshots in parts |
| 1.0.0 | 2026-12-25 | First version |
