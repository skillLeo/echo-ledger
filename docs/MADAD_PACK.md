# The call pack

Version 1.0. What the server knows about one person or project, prepared before a call so that nothing has to be searched while people talk.
The server makes it, the checks in the relay read it. It never goes to an app, a window or a page: they get cards, sentences and the deal
([MADAD_CONTRACT.md](MADAD_CONTRACT.md)).

This page also holds the question to the model that takes the first look at a line, and what "the same value" means, because both stand on the pack.

## 1. Rules

1. **One pack, one file.** It holds what this file knows and nothing of another one, also not of the project above it. Another person is picked: the
   whole pack goes, and nothing of it is kept.
2. **From the server only,** over the relay's signed way. It carries its workspace, its person and its version. The relay drops a pack that is not of the
   workspace, the person and the file of the call. Facts that an app sends are never used.
3. **Ready to show.** Values have the shape of the call record (`kind`, `value`, `unit?`, `per?`). Proofs are the call record's proof entries. A card takes both
   unchanged. Every date, minute, page, file name and quote was printed by the database.
4. **Only what is sure.** A topic has a `deal` only when both sides said yes to it, its proof opens, nothing replaced it, and nothing newer waits to be read. There is
   no "maybe": without a `deal` the checks say nothing about it.
5. **`private` is for code only.** It is never part of a request to a model, a sentence, a log, an error or a page.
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
     "deal": {"fact_id": "01KDA7", "value": {"kind": "amount", "value": 5000, "unit": "SAR"}, "at": "2026-12-01T15:12:00+03:00",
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
| `topics[].names` | in English, Arabic and Urdu. A language that is not known is missing |
| `topics[].words` | what people say for it, by language (`en`, `ar`, `ur`, `ur-Latn`). Compared after the shared folding, as whole words |
| `topics[].holds?` | ids of the topics inside it ("everything" holds the website and the app) |
| `topics[].deal?` | what both sides said yes to: `fact_id`, `value`, `at`, `proof` |
| `topics[].apart?` | it is not part of another price: `how` is `own_price` (it has a price of its own, or "separate price") or `not_included`; `proof`. May come from a document, because it only says what was offered |
| `promises[]` | open promises only, with the `topic?` it belongs to. `by` is `me` or `them`; `due` is a real date, worked out on the day it was said; `times`: how often it was promised |
| `names[]` | people, companies and products for the ears. Never a name with a number in it |
| `private.rules[]` | the person's own rules. `op`: `at_least`, `at_most`, `never`. Without `topic` it is about the whole file. `text` is for the person's own private card only |
| `cut?` | `true` when something was left out because of a limit |

## 4. The first look

A small model points; it never writes a number. The relay asks it about a settled line only when code found something that can matter, and waits at most
1.2 seconds.

**It gets:** the topics (id, names, kind, value now), first those of the pack, then those that came up in this call; the last lines; the new line with the numbers of its
clear facts (`f1`, `f2`, as in the call record). Never anything of `private`, never the file's name.

**It answers** in this shape and nothing else:

```json
{"act": "question",
 "facts": [{"f": "f1", "topic": "t-website", "use": "now"}],
 "covers": ["t-website", "t-app"],
 "new_topics": [],
 "asks_me": true,
 "answer_from": "file"}
```

| Field | Values |
|---|---|
| `act` | `offer`, `accept`, `refuse`, `question`, `promise`, `condition`, `statement`, `small_talk` |
| `facts[].topic` | the id of a topic it was given, the `key` of one in `new_topics`, or `none` |
| `facts[].use` | `now` (about this deal, now), `past`, `example`, `other_person`, `correction` |
| `covers` | the topics this price or sentence includes, only when the line says so |
| `new_topics` | `[{"key": "n1", "kind": "price", "names": {"en": "Logo", "ar": "الشعار", "ur": "لوگو"}}]`, at most 2 |
| `asks_me` | they wait for an answer from our user |
| `answer_from` | `file`, `web`, `user`, `none` |

**Code checks the answer first:**
- A fact, a topic or a word that it was not given, a second entry for the same fact, or a field with another type: the whole answer is thrown away, and this line stays quiet.
- A new topic's name has at most 40 letters and no digit, number word, link or line break. Otherwise the topic counts as `none`. Code gives it its id for this call: `c-1`, `c-2`, …
- Every question carries the line, its `rev` and the number of the file choice. An answer for a line that has changed, or for a file that is not open any more, is dropped.

**No answer in time, an error, a refusal, an answer that cannot be read:** the code-only way (the checks decide it from the line and the pack alone), otherwise quiet.

## 5. When two values can be compared

Two values are compared only when all of this holds. Otherwise the check stays quiet: a missed difference is better than a wrong warning.

1. **Same kind.** `amount` with `amount`, `percent` with `percent`, `duration` with `duration` (two weeks are 14 days), a full date with a full date.
2. **Same money.** Both units are turned into codes with `money`; equal codes, or the same plain name when there is no code. Riyals and dollars are never compared.
3. **A bare number** ("so it's four thousand") counts as an amount in the money of the topic's deal, when the topic's deal is an amount, the first look put the number on that
   topic, and it is at least a tenth and at most ten times the agreed one ("four" is not 5,000 made cheaper). Never in the code-only way.
4. **Same time.** `per` is equal, or it was said on one side only and the smaller value is at least half of the larger one.
5. **Not a range, not soft, only one meaning.** "Four to five thousand", "around four thousand" and "nine fifty" are not compared.

Two values are **the same** when the shared comparison (`services/madad-core`) says so.

## Changes

| Version | Date | Why |
|---|---|---|
| 1.0 | 2026-12-25 | First version |
