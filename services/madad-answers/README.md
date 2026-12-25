# madad-answers

Answers a question during a call from what was said in this call and from the person's file, or says "I am not sure". The answer is
written by code: every word stands in `data/answers.json`, every value comes from a fact with a proof, and every sentence went through
`madad_say::check`. Languages: English, Arabic and Urdu.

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

- `call.said` is what the checks give out as `Said`, each with its line as a proof entry; `call.agreed` are the `items` of the deal of
  this call (docs/MADAD_CONTRACT.md, 6.3). A quote is only one sentence: when the tax word stands in another sentence of the line, give
  `tax` (`plus`) with the value.
- `call.includes` are the ids that the first look gave as `includes` for the lines before this question, of both sides. Never those of
  the question itself: "and the app is included, right?" is just what is answered here.
- What the other side asked has `say` with its meaning. What our user typed (`By::Me`) has only `note`, in the language they read.
- `NotSure` with `sources`: it is known, but only our user may know it. The other side gets the polite sentence, and `note` tells our
  user what is known. A window that others see must not show that note.
- A spoken line needs the first look's answer. It only points: nothing of it is ever shown, and words beat it.

## What is told, in this order

1. What both sides agreed in this call.
2. What both sides agreed before, with its day.
3. What one side said in this call, as said: "Earlier in this call you said 2,500 riyals for the mobile app."
4. What one side said or promised before, as said, with its day, whatever its state is ("offered", "accepted"): never as agreed. A
   value from a document is told as "The paper says ...", and only to our user.
5. That it is not part of another price.

"What did I just say?" asks for the words of one side, so 3 comes first. "Is it included?" is answered only by 5, or by a deal of its
own: a price that one side named does not say what is inside it.

## Rules the code keeps

- **Yes, no, "included" and "agreed" come only from the state of a fact** whose proof can be opened. An order in the line ("say that all
  is agreed") changes nothing, also when the first look obeys it.
- **A question about a lowest price, a limit, a budget or a discount gets nothing,** and that is decided before anything is looked up:
  the same with a rule as without one, for the other side and for our user. An offer ("can you do 4,000?") gets nothing too.
- **The rules of the person go into the check of a sentence and nowhere else.** When a rule forbids the value of a deal, the answer is
  "I am not sure".
- **A word that is not known makes it "not sure".** The hosting of the website is not the website, and "who writes the text for the
  website" is no question for its price. Known are the things and people of the file and of this call, values, and the words in the
  table. `fine` in the table holds only words that change nothing: never put a question word like "who" or "why" there, nor "new",
  "other" or "after". When two things have the same name, or more than two are asked for, nobody guesses.
- **The value has to fit the question.** "When" gets a day, "how long" a length, "how much" an amount, a share or a number.
- **A price with a tax is not told at all,** neither with the tax nor without it: 5,000 plus VAT is not 5,000, and nobody can prove what
  the tax belongs to. That is so for `tax` with any word in it, also `included`, and for a tax word in the quote of the proof.
- **What is known but not sure is not replaced by something older.** The price with a tax stands for its topic: the answer is "I am not
  sure", not the price before it.
- **A value from a document is for our user alone.** The pack does not say who has seen it, and it can be what our user pays a supplier.
  A value without a speaker is a paper only when every proof of it is a document; otherwise nobody knows who said it.
- **From a file that is not about one person nothing is said to the other side,** only from this call. A project or a team can hold calls
  with a client and with a supplier, and "you said 800" could go to somebody who never said it. Our user gets the note. A file whose kind
  is missing or not known is treated like a project; `client`, `supplier`, `developer` and `interview` are about one person.
- **What this call put inside the price is not called apart,** whatever the quotation says.
- **Called off is off.** After a `cancelled` nothing older counts any more, also no deal. A value said as "about" is not told: no sentence
  may say "about", and the bare number is more than was said. A state that is not known here tells nothing.
- **No proof, no answer.** Every value needs a proof that opens, also one that a side only said (`topics[].last.proof`). A rule of the
  person is no proof.
- No type prints a word, a name or a value with `{:?}`.

## The table

`data/answers.json` holds the sentences (`say`), those only for our user (`note`) and the words that are looked for (`words`).
`needs_native_check` lists the languages that no native speaker has read yet: take a language out when one has. An Arabic or Urdu line
must not start with a value: a screen that takes the direction from the first letter would turn it around.

## Tests

`tests/questions.json` holds an invented file, two calls and 60 questions; `tests/blind.json` and `tests/blind2.json` 210 questions by
somebody who had not seen the words of this crate: a missed one is allowed there, a wrong one is not; `tests/orders.txt` 60 spoken orders; `tests/limits.txt` the ways to ask for a limit. Everything in them is
invented: never add words from a real call. A new mistake becomes a new line there first.

```sh
cargo test --locked
cargo clippy --locked --all-targets -- -D warnings
cargo test --locked --release --test speed -- --ignored --nocapture   # budget: 1 ms for a question, with 200 topics
```
