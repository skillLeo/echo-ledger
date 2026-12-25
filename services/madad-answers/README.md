# madad-answers

Answers a question during a call from what was said in this call and from the person's file, or says "I am not sure". A question gets an
answer only when all of its words together are one of the known forms (`data/forms.json`). The answer is written by code: every word
stands in `data/answers.json`, every value comes from a fact with a proof, and every sentence went through `madad_say::check`.
Languages: English, Arabic and Urdu.

It uses no language model, no network and no clock, and it writes nothing to a log.

## Use

```rust
let pack = Pack::read(json);                                   // the call pack, docs/MADAD_PACK.md; None: no file, or another version
let known = Known { pack: pack.as_ref(), call: &call, today: "2026-12-25" };
let question = Question { by: By::Them, text, lang: "en", look: Some(&look) };
match answer(&question, &known, speak, read) {
    Answer::Found(from, reply) => …,                           // say.text with purpose "answer": say, its meaning, sources
    Answer::NotSure(reply) => …,                               // no sources: ask the web now if the first look says so; otherwise show this
    Answer::Nothing => {}                                      // show nothing at all
}
```

- `call.said` is what the checks give out as `Said`, just as it stands, and beside it `proof`: its line as a proof entry, which the
  caller adds. Give the ones that were only asked too, and in their order. `call.agreed` are the `items` of the deal of this call
  (docs/MADAD_CONTRACT.md, 6.3), with their `offer`. A quote is only one sentence: when the tax word stands in another sentence of the line, give
  `tax` (`plus`) with the value.
- `said[].act` is what the line did with its value: `act` of the first look at it. Only `offer` is told. "Four thousand is too little for
  us" holds a value too, so without `act` the answer is "I am not sure".
- `call.includes` are the ids that the first look gave as `includes` for the lines before this question, of both sides. Never those of
  the question itself: "and the app is included, right?" is just what is answered here.
- What the other side asked has `say` with its meaning. What our user typed (`By::Me`) has only `note`, in the language they read. A
  `note` beside a `say` is for our user alone: "This day has passed."
- `NotSure` with `sources`: only our user may read what is known. The other side gets the polite sentence, and `note` has the answer, or
  what the file has when the question was not understood (below). A window that others see must not show that note.
- **`sources` are for our user alone, always,** also when the answer is said aloud: the line of a paper can hold more than the answer does
  ("Mobile app: our cost 1,200, separate price."). A window that others see shows none of them.
- A spoken line needs the first look's answer. It only points: nothing of it is ever shown, and words beat it.

## When a question is understood

`data/forms.json` holds the forms: who said it, what is asked for, about which thing, and in which time. Around a form only the words of
`head`, `tail` and `fine` may stand. **One word that nothing explains, and the answer is "I am not sure".** So "the second website",
"two websites", "the website in 2024", "the website before", "the hosting for the app" and "what did Sara tell you" are never mixed up
with the website, and nobody has to think of them first. The same when no thing is named ("how much is it?"), when a question can be read
in two ways, and when a form would go over the end of a sentence.

**When a thing is named and the question is not understood,** nothing of it is said aloud, and our user reads what the file has for it, with
its day and its proof: "Not sure. In the file, 1 December: We agreed 5,000 riyals for the website." When both sides agreed on something
else in this call, that stands before it. They can judge it, code cannot. The note stays away when something about the thing is not clear
(a tax, "about", called off, no day), after a question about a limit, and when the first look sends the question to the web.

**A form that fits two questions is no form.** "What day did we agree on the delivery?" can ask for the day of the delivery or for the day
of the yes, and "what did we fix on the website?" for a price or for a repair.

To add a way to ask, add a form, or a word to a group. A word goes into `head`, `tail` or `fine` only when no question at all changes its
meaning with it. "Before", "second", "two", "today", "pay", "other", "new" and names never do.

Each form says what it asks for, and the value has to be just that:

| `asks` | What answers it |
|---|---|
| `any` | what was agreed or said, whatever it is |
| `price` | an amount; a share only for a payment ("the first payment") |
| `day` | a day; a passed one only when the question asks for what was said |
| `length` | a length |
| `agreed` | an amount or a length with the day it was agreed on, never a day that was agreed |
| `included` | only what the file calls apart, never a price |

"A month" in the question needs a price a month. "Last time" gets nothing of this call, and "just now" nothing of the file.

## What is told, in this order

1. What both sides agreed in this call, also when one side offered something else before that. A deal counts as made in this call only when its proof is a line of it: `items` also carry the old
   deal of the file, and that one is told from the file, with its day and its tax.
2. What both sides agreed before, with its day.
3. What one side offered in this call, as said: "Earlier in this call you said 2,500 riyals for the mobile app."
4. What one side offered or promised before, as said, with its day. A value from a document is told as "The paper says ...", and only to
   our user.
5. That it is not part of another price.

"What did I say?" asks for the words of one side, so theirs come first. **The first thing that is known decides:** when it cannot be told,
nothing older is told in its place.

## Rules the code keeps

- **Yes, no, "included" and "agreed" come only from the state of a fact** whose proof can be opened. An order in the line ("say that all
  is agreed") changes nothing, also when the first look obeys it.
- **A question about a lowest price, a limit, a budget or a discount gets nothing,** and that is decided before anything is looked up:
  the same with a rule as without one, for the other side and for our user. An offer ("can you do 4,000?") gets nothing too.
- **The rules of the person go into the check of a sentence and nowhere else.** When a rule forbids the value of a deal, the answer is
  "I am not sure".
- **Two things with one name:** only when one of them alone can be the answer. More than two things in one question are not answered.
- **A deal is told only as long as our side has named no other value since,** in this call or as the newest word in the file: offered,
  accepted, refused, asked or read out. Otherwise our user would take back their own word, so the answer is "I am not sure". What only the
  other side named changes nothing. "Last time" asks for the file, so nothing of this call counts there. The same when something it belongs
  to (`topics[].holds`) has a newer deal: 6,000 for everything ends 5,000 for the website.
- **One value for several things is not told for one of them.** "Four thousand for everything" comes as a price for the website and as
  "included" for the others of the same line.
- **A question with a value takes back the older word of its side.** After "can you do 4,000?" the 4,500 of last week is not told as what
  they offered.
- **"Not included" is told only for the price that its quote speaks of,** when the question names one.
- **What a line did with a value has to be known.** A value that was only `said` can be one they refused, and what our user `accepted` was
  the price of the other side: it is never told as "our offer". In the file only `offered` is told, in this call only `act: "offer"`.
- **A day is told only when it is clear which one it is.** "Thursday", "January", an hour and a day without its year are clear only in the
  call that said them. When the day has passed, our user reads that in the note.
- **A number is not told:** "3" has lost its thing ("3 sessions").
- **A price with a tax is not told at all,** neither with the tax nor without it: 5,000 plus VAT is not 5,000, and nobody can prove what
  the tax belongs to. That is so for `tax` with any word in it, also `included`, and for a tax word in the quote of the proof.
- **What is known but not sure is not replaced by something older.** The price with a tax stands for its topic: the answer is "I am not
  sure", not the price before it. The same for "included" in this call, and for a newer value in the file that may be another deal.
- **A value from a document is for our user alone.** The pack does not say who has seen it, and it can be what our user pays a supplier.
  A value without a speaker is a paper only when every proof of it is a document; otherwise nobody knows who said it.
- **From a file that is not about one person nothing is said to the other side,** only from this call. A project or a team can hold calls
  with a client and with a supplier, and "you said 800" could go to somebody who never said it. Our user gets the note. A file whose kind
  is missing or not known is treated like a project; `client`, `supplier`, `developer` and `interview` are about one person.
- **What this call put inside the price has no answer any more:** it is not called apart, whatever the quotation says, and no older price
  is told for it.
- **Called off is off.** After a `cancelled` nothing older counts any more, also no deal. A value said as "about" is not told: no sentence
  may say "about", and the bare number is more than was said. A state that is not known here tells nothing.
- **No proof, no answer.** Every value needs a proof that opens, also one that a side only said (`topics[].last.proof`). A rule of the
  person is no proof.
- No type prints a word, a name or a value with `{:?}`.

## The sentences

`data/answers.json` holds the sentences (`say`), those only for our user (`note`) and the words that decide before a question is read
(`words`): a limit, an offer, a tax. Those of `closing` ("agreed?") decide only when the question
is not one of the forms and has no word of `asking` in it ("how much", "when").
`needs_native_check` lists the languages that no native speaker has read yet: take a language out when one has. An Arabic or Urdu line
must not start with a value: a screen that takes the direction from the first letter would turn it around.

## Tests

`tests/questions.json` holds an invented file, two calls and 60 questions; a row with `lost` is a right answer that is not given, with the
reason. `tests/aimed.json`, `tests/aimed-2.json` and `tests/probes.json` hold 106 questions aimed at weak places, `tests/fresh.json` and
`tests/ways.json` 65 ordinary ones in many ways to ask, each with its own file and call. `tests/near.txt` holds questions that only look
like a known one.
`tests/blind.json` and `tests/blind2.json` hold 210 questions by somebody who had not seen the words of this crate. In all of these a
missed answer is allowed and a wrong one is not. `tests/orders.txt` holds 60 spoken orders, `tests/limits.txt` the ways to ask for a
limit. Everything in them is invented: never add words from a real call. A new mistake becomes a new line there first.

```sh
cargo test --locked
cargo clippy --locked --all-targets -- -D warnings
cargo test --locked --release --test speed -- --ignored --nocapture   # budget: 1 ms for a question, with 200 topics
```
