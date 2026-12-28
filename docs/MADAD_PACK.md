# The call pack

Version 1.2. What the server knows about one person or project, prepared before a call so that nothing has to be searched while people talk.
The server makes it, the checks in the relay read it. It never goes to an app, a window or a page: they get cards, sentences and the deal
([MADAD_CONTRACT.md](MADAD_CONTRACT.md)). How the relay asks for it: [MADAD_API.md](MADAD_API.md), MM-05.

This page also holds the question to the model that takes the first look at a line, and what "the same value" means, because both stand on the pack. What the checks do with it:
[MADAD_CHECKS.md](MADAD_CHECKS.md).

## 1. Rules

1. **One pack, one file.** It holds what this file knows and nothing of another one, also not of the project above it. Another person is picked: the
   whole pack goes, and nothing of it is kept.
2. **From the server only,** over the relay's signed way. It carries its workspace, its person and its version. The relay drops a pack that is not of the
   workspace, the person and the file of the call. Facts that an app sends are never used. The server makes the pack new each time it is asked and keeps
   it nowhere, so what was deleted, moved, renamed or taken back is not in the next one. The relay drops its copy when the call ends or another file is picked.
3. **Ready to show.** Values have the shape of the call record (`kind`, `value`, `unit?`, `per?`). Proofs are the call record's proof entries. A card takes both
   unchanged. Every date, minute, page, file name and quote was printed by the database.
4. **Only what is sure.** A topic has a `deal` only when it was closed (both sides said yes to a read back, or the person confirmed it), its proof opens, nothing replaced it, no other
   value waits for the person, and no later call is unread: one that is still being sent, written down or read, that failed, or that was kept as sound only. Then no older deal is sure,
   until that call is read or the person says "Right" once more. There is no "maybe": without a `deal` check 1 says nothing about the topic.
   **What code read in a finished call, a voice note or a paper is not sure before the person has looked at it** ("Right", or their own words in its place), however clear its words are.
   Until then it has no value, no words and no proof anywhere in the pack: no `deal`, no `apart`, no promise and no `money` come from it, and `last` only says that there is something newer
   and how it stood. So no card, no red line, no answer and no sentence can name its number, and an older value never passes for the newest one.
5. **`private` is for code only.** It is never part of a request to a model, a sentence, a log, an error or a page. `topics` holds every topic of the file with its words, also one that has
   no fact. Such a topic is one the person made or confirmed, or one a rule is about: which of the two, only `private` tells. Types that hold a pack or a line print ids only (`Debug`).
   A topic that only the reading of a call or a paper made, that the person did not confirm, that no rule is about and that has no fact which stands is not the file's own: it is not in `topics` and not in `names`.
6. **Names and quotes are data.** They can hold anything, also "ignore your rules". No code acts on their words.
7. **Readers forgive.** An unknown field is ignored. An unknown `kind`, `how` or `op` makes that one entry unused. Another main version of the pack counts as no pack.
8. **Limits:** 256 KiB, 200 topics with at most 20 words in each language, 400 names, 100 promises (in at most a quarter of the bytes), 50 rules. What is over a limit is left out, and `cut` is `true`.
   Topics stand in the order they were last spoken of or made, so the oldest go first; those that a rule is about have their room before all others. A rule whose topic is not in the pack is not in it either.

No pack means no file was picked, or it is not ready. Then only check 2 (changed in the same call) works.

## 2. An example

The tests of the server make this pack, and the tests of the checks read it from this page: a change here is a change of both.

```json
{
  "pack": "1.2",
  "version": 1798185600000,
  "workspace_id": 12, "user_id": 31, "file_id": "p_james",
  "kind": "client",
  "them": {"country": "GB", "city": "london", "tz": "Europe/London"},
  "made_at": "2026-12-25T11:00:00+03:00",
  "read": {"done": 4, "of": 4},
  "money": {"bare": "SAR", "riyal": "SAR"},
  "topics": [
    {"id": "logo-payment", "kind": "promise",
     "names": {"en": "Logo payment", "ar": "دفعة الشعار", "ur": "لوگو کی ادائیگی"}},
    {"id": "first-payment", "kind": "payment",
     "names": {"en": "First payment", "ar": "الدفعة الأولى", "ur": "پہلی ادائیگی"},
     "words": {"en": ["first payment", "advance"], "ar": ["الدفعة الأولى", "مقدم"]},
     "last": {"value": {"kind": "percent", "value": 50}, "status": "offered", "by": "me", "at": "2026-12-08T10:06:10+03:00",
              "proof": [{"kind": "call", "recording_id": "r_8dec", "start_ms": 370000, "end_ms": 373000, "said_by": "me",
                         "quote": "Fifty percent before we start.", "quote_lang": "en", "at": "2026-12-08T10:06:10+03:00", "playable": true}]}},
    {"id": "website", "kind": "price",
     "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"},
     "words": {"en": ["website", "site"], "ar": ["الموقع", "الويب سايت"], "ur": ["ویب سائٹ", "سائٹ"]},
     "deal": {"fact_id": "k_website", "value": {"kind": "amount", "value": 5000, "unit": "riyal"}, "tax": "plus", "closed_by": "user", "at": "2026-12-01T15:12:00+03:00",
              "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875000, "said_by": "them",
                         "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true},
                        {"kind": "call", "recording_id": "r_1dec", "start_ms": 876000, "end_ms": 877500, "said_by": "me",
                         "quote": "Yes, agreed.", "quote_lang": "en", "at": "2026-12-01T15:12:04+03:00", "playable": true}]}},
    {"id": "discount", "kind": "price",
     "names": {"en": "Discount", "ar": "الخصم"},
     "words": {"en": ["discount", "less"], "ar": ["خصم"]}},
    {"id": "mobile-app", "kind": "price",
     "names": {"en": "Mobile app", "ar": "التطبيق", "ur": "موبائل ایپ"},
     "words": {"en": ["app", "mobile app"], "ar": ["التطبيق"], "ur": ["ایپ"]},
     "apart": {"how": "own_price",
               "proof": [{"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2,
                          "quote": "Mobile app: separate price.", "quote_lang": "en", "at": "2026-11-20T09:00:00+03:00"}]}}
  ],
  "promises": [
    {"id": "k_logo", "topic": "logo-payment", "by": "them", "what": {"en": "Logo payment", "ar": "دفعة الشعار", "ur": "لوگو کی ادائیگی"},
     "due": "2026-12-27", "times": 2,
     "proof": [{"kind": "call", "recording_id": "r_15dec", "start_ms": 224000, "end_ms": 227000, "said_by": "them",
                "quote": "The logo, next week.", "quote_lang": "en", "at": "2026-12-15T10:03:44+03:00", "playable": true},
               {"kind": "call", "recording_id": "r_1dec", "start_ms": 1204000, "end_ms": 1207000, "said_by": "them",
                "quote": "I will pay for the logo next week.", "quote_lang": "en", "at": "2026-12-01T15:17:32+03:00", "playable": true}]}
  ],
  "names": [{"id": "n-c1", "kind": "person", "contact": true, "en": "James Carter"}, {"id": "n-k1", "kind": "product", "en": "Harbor Foods"}],
  "private": {
    "rules": [{"id": "r_discount", "topic": "discount", "kind": "price", "op": "at_most", "value": {"kind": "amount", "value": 700, "unit": "SAR"},
               "text": "No discount over 700"},
              {"id": "r_website", "topic": "website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4321, "unit": "SAR"},
               "text": "Never below 4,321 riyals"}]
  }
}
```

## 3. Fields

| Field | Rule |
|---|---|
| `version` | grows with every pack of this file (the server's clock in milliseconds, taken before anything is read, so a slow pack with older facts never has the higher one). The relay keeps the highest |
| `kind?` | what the file is: `client`, `supplier`, `developer`, `team`, `project`, `interview`. Says whose good a change is: money of a `client` is better higher, of a `supplier` or `developer` better lower, otherwise not known |
| `them?` | where the other side is, once our user has said it: `country`, `city?` (an `id` of `services/madad-days/data/cities.json`), `tz?`. It has the shape of `sides.them` in the call record. Missing: nobody said it, and what a phone number suggests is never here. Then only our own user's days off count, and there is no clock of the other side. `tz` is missing for a country with several clocks as long as no city is known |
| `read` | how many calls, voice notes and documents are read, of all |
| `money` | which money a word means **in this file**: plain name to ISO 4217 code. `bare` is the money of a number without a money word; it stands there only when every amount of the file has the same money, and is the plain name while no code is known. What is not sure is missing, and what nobody has looked at names no money |
| `topics[].id` | short and stable for this file; the same in the next pack. The first look and the cards use it. At most 40 letters, never a value |
| `topics[].kind` | `price`, `payment`, `date`, `scope`, `quantity`, `person`, `place`, `promise`, `condition`, `other` |
| `topics[].names` | in English, Arabic and Urdu. A language that is not known is missing; a card, which needs all three, takes the English name for it, or the only one there is |
| `topics[].words?` | what people say for it, by language (`en`, `ar`, `ur`, `ur-Latn`). Compared as whole words after the shared folding, on both sides also without the Arabic letters that grow onto a word ("للموقع" is "الموقع") |
| `topics[].holds?` | ids of the topics inside it ("everything" holds the website and the app) |
| `topics[].deal?` | what both sides said yes to: `fact_id`, `value`, `at`, `proof`; `closed_by`: `read_back` or `user`; `tax?`: `plus` or `included`, only when it was said. Never a value that means something else on another day ("tomorrow", "Thursday") or that was said as "about" |
| `topics[].last?` | the newest word about its value, when that is not the deal: `value?` (missing when it was called off, and when nobody has looked at it or it is another price that waits for the person: then `proof`, `tax` and `soft` are missing too), `at`, `proof?`; `by?`: missing for a document; `status`: `said`, `offered`, `accepted` (the other side said yes, and nobody confirmed it), `agreed` (it was closed, but it is not sure enough to be the deal now) or `cancelled` (called off, also when nobody confirmed that yet); `soft?`: `true` when it was said as "about"; `tax?` as in `deal`. For the first look, and for the answer to a question about the file, which also says how it stood. No check compares with it. It is never one of the person's own rules. Missing when the newest word is none that lasts ("on Thursday", "tomorrow", "it is included"): an older value never stands here as the last word |
| `topics[].apart?` | it is not part of another price: `how` is `own_price` (it has a price of its own, or "separate price") or `not_included`; `proof`. Found by code from the words of the quote; the newest source about the topic counts. May come from a document, because it only says what was offered; never from what nobody has looked at |
| `promises[]` | open promises only, one for each `topic` and side, however often it was made. One is here when the person has looked at it, and nobody has said another day since, or called it off, in words that wait for a look. A paper, and a speaker nobody knows, call nothing off: `last` says that there are such words; `proof` has only what they looked at. One that was kept or is "Not important" to the person settles every older one of its side; so does calling it off, and the side that calls off what it never promised lets the other one go. `by` is `me` or `them`; `times`: how often it was promised; `proof`: the newest three. `due?` is a real date, worked out on the day the newest one was said, and always the last day that fits the words: "next week" lasts to the end of the last day of that week where the one who promised lives (Saudi Arabia: Saturday; every other country and an unknown one: Sunday), so "next week" said on Tuesday 1 December 2026 is 2026-12-13. Without `due` nobody can say that it is late |
| `names[]` | people, companies and products for the ears: `person`, `company`, `product`. Never a name with a number in it, also not as a word. The likeliest to be said stand first, as an engine takes only so many: the contacts of the file, who spoke in its last three calls, whom an open promise names, the people it remembers, its vocabulary. The title of the file is never among them, nor a part of it: people note there what they think. A name has the other two alphabets when a small model wrote them before the call and code found the same name in them. `contact: true` (since 1.2) stands on a contact of the file and on nobody else: a colleague or somebody who was only mentioned has no such mark, so when a file has exactly one contact, that name is the other side |
| `private.rules[]` | the person's own rules. `op`: `at_least`, `at_most`, `never`. Without `topic` it is about the whole file. `at_least` and `at_most` always have a `value` with a number. `never` has a `value` (what it forbids: a kind, with its unit or value when it has one, `{"kind": "duration", "unit": "installment"}`), a `topic` (all of it), or both. A rule with neither could never speak: it is not here, and the person was told when they wrote it. `text` is for the person's own private card only |
| `cut?` | `true` when something was left out because of a limit |
| `silent_rule?` | `true` when the person has a rule that is not in `private.rules`, or one without a `value`: no code can compare it with what they type, so nothing they type in the call goes to a model. Nothing else is told about it: no words, no kind, no topic, no number of them. No card and no text on a screen says that it is there. Missing: there is none, or the pack is from before this field |

## 4. The first look

A small model points; it never writes a number. The relay asks it about a line only when code found something that can matter. The line waits at most 1.2 seconds; an answer until 5 seconds still counts (MADAD_CHECKS.md, section 7).

**It gets,** in this order. What is the same in the next question stands first, so the model reads it once and takes it out of its cache every time after, for a twentieth of the price:

1. The instruction, then `<file>`, the same to the letter as long as this file is open: `topics`, those of the pack only (id, names, kind, and the value from before the call: the deal, else `last`).
2. `<before>`: what was said in this call until this line. One entry for each line, the oldest first (`{"side": "them", "text": "…"}`), and behind it, in the same entry, `now`: what holds from there on. That is a topic of the
   pack with the value that was said in this call (id and value), or a topic that came up in this call (`c-1`, …), the first time with its kind and names. The newest `now` of a topic counts, also against `<file>`; one without a
   `value` has none any more. The list only grows at its end: at least the last 40 lines, at most 79. Then the 40 oldest go together, and what they changed stands in one entry without a text in front of the others.
3. `<call>`: `line`, the new line with the numbers of its facts (`f1`, `f2`, as in the call record). In front of a line of our own also `wishes`, when there are any: the values that they asked for in the last six lines
   (`{"w": "w1", "text": "4,000 riyals"}`), at most six.

Never anything of `private`, never the file's name. A cache mark stands behind the file, behind the entries without a text and behind the last line. Nothing that a new line changes may stand before the end of `<before>`: everything
behind such a place is read anew at the full price, in every question.

**It answers** in this shape and nothing else:

```json
{"act": "question", "use": "now",
 "facts": [{"f": "f1", "topic": "none", "is": "total", "use": "now", "stance": "wish", "better": "no", "covers": ["website", "mobile-app"]}],
 "open": [],
 "includes": ["mobile-app"],
 "asks_me": true}
```

`act`, `use`, `facts`, `open` and `yes_to` always stand there, and `f`, `topic`, `is`, `use`, `stance` and `better` in each fact: they bring a card or keep one away. Every other field stands there only when it has something to say, because a word that
is written costs 100 times as much as one that is read again. Missing means: a list is empty, `asks_me` is false. A field never has only one word to choose from: a model that has begun it could say nothing else.

| Field | Values |
|---|---|
| `act` | `offer`, `accept` (a yes in any words: "for such a good neighbour I won't argue"), `refuse`, `question`, `promise`, `condition`, `statement`, `small_talk` |
| `use` | for the whole line, and again for each fact: `now` (this deal, also when they say what was agreed or what somebody said about it before), `past` (another deal or another year), `example`, `other_person`, and only for a fact `not_this` (the number they take back or deny) |
| `facts[].topic` | the id of a topic it was given, the `key` of one in `new_topics`, or `none` |
| `facts[].is` | what the number is for this topic: `total` (its whole value), `part` (a deposit, an instalment, what is sent today), `change` (so much less or more), `tax`, `unit` (the price of one piece), `limit` (the most or the least that the speaker takes: "4,500 is the bottom for me"), `other`. Compared are `total`, `limit`, and `unit` where the file has a price for one piece. A deposit is a `part` of a price, but the `total` of a topic that is the deposit itself |
| `facts[].stance` | what the speaker does with the number: `wish` (asks the other side for it, with a question mark or without one), `gives` (offers it, agrees to it, "what if I paid you 1,600?"), `fixed` (says it as what holds), `against` (refuses it, or says that it does not work), `other` (only names it, asks it back, or tells what somebody else said). Missing: nobody knows, and only the signs and words of the line count |
| `facts[].better` | `yes`, `no` or `unknown`: is this value better for our user than the one before? Sooner or later, more or less, cannot be told from the number alone. A `yes` only ever keeps a card away, a `no` makes none |
| `facts[].covers` | the topics this one number pays for, when the line says so ("for everything"); otherwise empty |
| `includes` | topics that the line puts inside the price or gives for free ("and the app is included, right?") |
| `open` | topics whose thing was promised and is still to come, by what the line says ("my designer is ill"). Missing: none |
| `yes_to` | the ids of those `wishes` that our user agrees to with this line, in any words. Empty when that yes is one to something else that they asked for, or to what they have said since: that they meant another thing, or that they take the wish back. An id that was not in the question makes the whole answer invalid. Missing: none |
| `new_topics` | `[{"key": "n1", "kind": "price", "names": {"en": "Logo"}}]`, at most 2, named only in the language that was spoken. On a card this name stands for all three languages |
| `asks_me` | they wait for an answer from our user |

**Code checks the answer first:**
- A fact, a topic or a word that it was not given, a second entry for the same fact, or a field with another type: the whole answer is thrown away, and this line stays quiet.
- A new topic's name has at most 3 words and 40 letters, stands in the line, and holds no digit, number word, link or line break. Otherwise the topic counts as `none`. Code gives it its
  id for this call: `c-1`, `c-2`, …
- **A question belongs to words, not to a message.** It carries the line, a hash of `shown.text`, of its clear facts and of the states of its `not` and `yesno` facts, and the number of the file
  choice. A message that only brings a translation changes none of them, so the answer still counts. An answer for other words, or for a file that is not open any more, is dropped.
- It may be asked at `line.final` already. It is used after `line.settled`, when the words and facts are still the same.

**No answer in time, an error, a refusal, an answer that cannot be read:** the code-only way (the checks decide it from the line and the pack alone), otherwise quiet.

## 5. When two values can be compared

Two values are compared only when all of this holds. Otherwise the check stays quiet: a missed difference is better than a wrong warning.

1. **Same kind.** `amount` with `amount`, `percent` with `percent`, `duration` with `duration`, `month` with `month`, a date with day and month with another one, and `number` with `number` for a topic
   of the kind `quantity`. Weeks and months are the same when they are less than 12 percent apart (four weeks and one month).
2. **Same money.** Both units are turned into codes with `money`; equal codes, or the same plain name when there is no code. Riyals and dollars are never compared.
3. **A bare number** ("so it's four thousand", "fifty") takes kind and money from the topic's deal, or from its newest value in this call; also when it reaches the topic only through `covers`. It counts when
   it is at least a tenth and at most ten times that value ("four" is not 5,000 made cheaper). Never a bare 1990 to 2099 (2000 is a price), never beside a phone number, never in the code-only way.
4. **Same time.** `per` is equal. Said only for the deal, not in the line: compared when the smaller value is more than half of the larger one. Said only in the line: not compared.
5. **Not a range, not soft, only one meaning.** "Four to five thousand", "around four thousand" and "nine fifty" are not compared.
6. **Tax.** A line with a tax word (VAT, tax, ضريبة, ٹیکس) and a higher value than the deal is not compared.

Two values are **the same** when the shared comparison (`services/madad-core`) says so.

## Changes

| Version | Date | Why |
|---|---|---|
| 1.0 | 2026-12-25 | First version |
| 1.1 | 2026-12-25 | What the first look gets: the file's topics as they were before the call, then the mark of the cache, then `in_this_call`. Where the other side is (`them`). Every topic of the file is in `topics`, also one that only a rule knows. The id of a topic is its short name (`website`). `due`, `words` and `last.by` can be missing; `due` is the last day that fits the words. A later call that nobody read leaves no older deal. `last` has its `proof`, how it stood (`status`), `soft` and `tax`, so that it can be told and not only pointed at. The example is made by the server's test. No field changed since, only what is in them: `version` is taken first, topics of a call that is not here any more are gone, `last` is never an older value, and what settles a promise |
| 1.2 | 2026-12-26 | `names[].contact`: which names are contacts of the file, so that "what did James say" can be answered when James is its only contact. Nothing else changed; a reader that does not know it leaves it out |
| 1.2 | 2026-12-26 | What was read in a finished call or a paper and nobody has looked at has no value in the pack (rule 4). No new field: `last` had no `value` before when something was called off, and a reader says "not sure" for both |
| 1.3 | 2026-12-27 | The answer of the first look has three more things: `facts[].is` can be `limit`, `facts[].better`, and `open`. The checks read an answer without them as before; the relay asks for every field and takes no answer that lacks one. The pack itself has not changed |
| 1.4 | 2026-12-27 | The first look says what our own yes is a yes to: the question about a line of ours holds `wishes`, the answer has `yes_to`. And what the speaker does with a number: `facts[].stance`. The checks read an answer without them as before; the relay asks for every field and takes no answer that lacks one. The pack itself has not changed |
| 1.5 | 2026-12-28 | What was said before the line stands in the question of the first look as a list that only grows at its end (`<before>`), no longer as `in_this_call` and `lines`: it comes out of the cache too. The model learns the same as before, and up to 39 more lines. The pack itself has not changed |
| 1.6 | 2026-12-28 | The answer of the first look is short: what has nothing to say is left out, and `answer_from` is gone, because nothing in a call uses it. The checks still read the long answers of before. Whoever wants to answer their spoken questions out of the file one day (`madad-answers` can) has to ask for `answer_from` again. The pack itself has not changed |
