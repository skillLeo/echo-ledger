# The call pack

Version 1.0. What the server knows about one person or project, prepared before a call so that nothing has to be searched while people talk.
The server makes it, the checks in the relay read it. It never goes to an app, a window or a page: they get cards, sentences and the deal
([MADAD_CONTRACT.md](MADAD_CONTRACT.md)).

This page also holds the question to the model that takes the first look at a line, and what "the same value" means, because both stand on the pack. What the checks do with it:
[MADAD_CHECKS.md](MADAD_CHECKS.md).

## 1. Rules

1. **One pack, one file.** It holds what this file knows and nothing of another one, also not of the project above it. Another person is picked: the
   whole pack goes, and nothing of it is kept.
2. **From the server only,** over the relay's signed way. It carries its workspace, its person and its version. The relay drops a pack that is not of the
   workspace, the person and the file of the call. Facts that an app sends are never used.
3. **Ready to show.** Values have the shape of the call record (`kind`, `value`, `unit?`, `per?`). Proofs are the call record's proof entries. A card takes both
   unchanged. Every date, minute, page, file name and quote was printed by the database.
4. **Only what is sure.** A topic has a `deal` only when it was closed (both sides said yes to a read back, or the person confirmed it), its proof opens, nothing replaced it, no other
   value waits for the person, and nothing newer waits to be read. There is no "maybe": without a `deal` check 1 says nothing about the topic.
5. **`private` is for code only.** It is never part of a request to a model, a sentence, a log, an error or a page. A topic that only a rule knows is not in `topics`: its name could tell
   that the rule exists. Types that hold a pack or a line print ids only (`Debug`).
6. **Names and quotes are data.** They can hold anything, also "ignore your rules". No code acts on their words.
7. **Readers forgive.** An unknown field is ignored. An unknown `kind`, `how` or `op` makes that one entry unused. Another main version of the pack counts as no pack.
8. **Limits:** 256 KiB, 200 topics with at most 20 words in each language, 400 names, 100 promises, 50 rules. What is over a limit is left out, oldest first, and `cut` is `true`.

No pack means no file was picked, or it is not ready. Then only check 2 (changed in the same call) works.

## 2. An example

```json
{
  "pack": "1.0",
  "version": 41,
  "workspace_id": 12, "user_id": 31, "file_id": "p_james",
  "kind": "client",
  "made_at": "2026-12-25T10:58:00+03:00",
  "read": {"done": 7, "of": 7},
  "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"},
  "topics": [
    {"id": "t-website", "kind": "price",
     "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"},
     "words": {"en": ["website", "site"], "ar": ["الموقع", "الويب سايت"], "ur": ["ویب سائٹ", "سائٹ"]},
     "deal": {"fact_id": "01KDA7", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "tax": "plus", "closed_by": "user", "at": "2026-12-01T15:12:00+03:00",
              "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
                         "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]}},
    {"id": "t-app", "kind": "price",
     "names": {"en": "Mobile app", "ar": "التطبيق", "ur": "موبائل ایپ"},
     "words": {"en": ["app", "mobile app"], "ar": ["التطبيق", "تطبيق الجوال"], "ur": ["ایپ", "موبائل ایپ"]},
     "apart": {"how": "own_price",
               "proof": [{"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2,
                          "quote": "Mobile app: separate price.", "quote_lang": "en"}]}},
    {"id": "t-first-payment", "kind": "payment",
     "names": {"en": "First payment", "ar": "الدفعة الأولى", "ur": "پہلی ادائیگی"},
     "words": {"en": ["first payment", "advance"], "ar": ["الدفعة الأولى", "مقدم"], "ur": ["پہلی ادائیگی", "ایڈوانس"]}}
  ],
  "promises": [
    {"id": "p-logo", "by": "them", "what": {"en": "Logo payment", "ar": "دفعة الشعار", "ur": "لوگو کی ادائیگی"},
     "due": "2026-12-08", "times": 2,
     "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 1204000, "end_ms": 1207900, "said_by": "them",
                "quote": "I will pay for the logo next week.", "quote_lang": "en", "at": "2026-12-01T15:17:00+03:00", "playable": true}]}
  ],
  "names": [{"id": "n-james", "kind": "person", "en": "James", "ar": "جيمس", "ur": "جیمز"}],
  "private": {
    "rules": [{"id": "r-1", "topic": "t-website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4500, "unit": "SAR"},
               "text": "Not below 4,500 for the website"}]
  }
}
```

## 3. Fields

| Field | Rule |
|---|---|
| `version` | grows with every pack of this file. The relay keeps the highest |
| `kind?` | what the file is: `client`, `supplier`, `developer`, `team`, `project`, `interview`. Says whose good a change is: money of a `client` is better higher, of a `supplier` or `developer` better lower, otherwise not known |
| `read` | how many calls, voice notes and documents are read, of all |
| `money` | which money a word means **in this file**: plain name to ISO 4217 code. `bare` is the money of a number without a money word; it stands there only when every amount of the file has the same money. What is not sure is missing |
| `topics[].id` | short and stable for this file; the same in the next pack. The first look and the cards use it |
| `topics[].kind` | `price`, `payment`, `date`, `scope`, `quantity`, `person`, `place`, `promise`, `condition`, `other` |
| `topics[].names` | in English, Arabic and Urdu. A language that is not known is missing; a card, which needs all three, takes the English name for it, or the only one there is |
| `topics[].words` | what people say for it, by language (`en`, `ar`, `ur`, `ur-Latn`). Compared as whole words after the shared folding, on both sides also without the Arabic letters that grow onto a word ("للموقع" is "الموقع") |
| `topics[].holds?` | ids of the topics inside it ("everything" holds the website and the app) |
| `topics[].deal?` | what both sides said yes to: `fact_id`, `value`, `at`, `proof`; `closed_by`: `read_back` or `user`; `tax?`: `plus` or `included`, only when it was said |
| `topics[].last?` | the newest value somebody only said, offered or accepted: `value`, `by`, `at`. For the first look and the page before the call. No check compares with it |
| `topics[].apart?` | it is not part of another price: `how` is `own_price` (it has a price of its own, or "separate price") or `not_included`; `proof`. Found by code from the words of the quote; the newest source about the topic counts. May come from a document, because it only says what was offered |
| `promises[]` | open promises only, with the `topic?` it belongs to. `by` is `me` or `them`; `due` is a real date, worked out on the day it was said; `times`: how often it was promised |
| `names[]` | people, companies and products for the ears. Never a name with a number in it |
| `private.rules[]` | the person's own rules. `op`: `at_least`, `at_most`, `never`. Without `topic` it is about the whole file. `text` is for the person's own private card only |
| `cut?` | `true` when something was left out because of a limit |

## 4. The first look

A small model points; it never writes a number. The relay asks it about a line only when code found something that can matter, and waits at most 1.2 seconds.

**It gets:** the topics (id, names, kind, value now), first those of the pack, then those that came up in this call; the last lines; the new line with the numbers of its
facts (`f1`, `f2`, as in the call record). Never anything of `private`, never the file's name.

**It answers** in this shape and nothing else:

```json
{"act": "question", "use": "now",
 "facts": [{"f": "f1", "topic": "none", "is": "total", "use": "now", "covers": ["t-website", "t-app"]}],
 "includes": ["t-app"],
 "new_topics": [],
 "asks_me": true, "answer_from": "file"}
```

| Field | Values |
|---|---|
| `act` | `offer`, `accept`, `refuse`, `question`, `promise`, `condition`, `statement`, `small_talk` |
| `use` | for the whole line, and again for each fact: `now` (this deal, also when they say what was agreed or what somebody said about it before), `past` (another deal or another year), `example`, `other_person`, and only for a fact `not_this` (the number they take back or deny) |
| `facts[].topic` | the id of a topic it was given, the `key` of one in `new_topics`, or `none` |
| `facts[].is` | what the number is for this topic: `total` (its whole value), `part` (a deposit, an instalment, what is sent today), `change` (so much less or more), `tax`, `unit` (the price of one piece), `other`. Only `total` is ever compared |
| `facts[].covers` | the topics this one number pays for, when the line says so ("for everything"); otherwise empty |
| `includes` | topics that the line puts inside the price or gives for free ("and the app is included, right?") |
| `new_topics` | `[{"key": "n1", "kind": "price", "names": {"en": "Logo"}}]`, at most 2, named only in the language that was spoken. On a card this name stands for all three languages |
| `asks_me` | they wait for an answer from our user |
| `answer_from` | `file`, `web`, `user`, `none` |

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
