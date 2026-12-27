# madad-say

What our user can say while a warning card is open, what he reads aloud before both sides say yes, and the check that every
sentence passes before it is shown. The finished sentences are for the moments in which no better one is there: the answer came late, did not come at all, or
failed the check. Languages: English, Arabic that every Arab understands, and Urdu, each with its meaning in the
language our user reads.

It only writes and checks text. It uses no language model, no network and no clock, and it writes nothing to a log.

## Use

```rust
let allowed = Allowed::new(today).card(&card);
let say = from_the_model
    .and_then(|s| check(&s, &allowed, &rules).ok())
    .or_else(|| ready(&card, speak, read, today).iter().find_map(|r| check(&r.say, &allowed, &rules).ok()));
```

`card` is the card of `docs/MADAD_CONTRACT.md` (6.1) and `rules` is `private.rules` of `docs/MADAD_PACK.md`, both as they
are. A `Checked` can only come from `check`: build the message `say.text` from it and from nothing else.

A sentence that is put together elsewhere, such as an answer from this call, uses the same words for a value and the same check:

```rust
// "You said {value} on {day}": the words come from a table that is checked in, the values from what was said.
let value = write::worth(&price, Day::read(today), lang)?.text;
let say = Sentence::from_table(lang, form.replace("{value}", &value).replace("{day}", &day));
let allowed = Allowed::new(today).value_for(Part::Theirs, &price, &[website]).value(Part::SaidOn, &said_on);
let shown = check(&say, &allowed, &rules);
```

`Sentence::from_table` is only for such a sentence, never for words that a model wrote; its meaning must come from the table too.
Everything else goes in with `Sentence::new`.

### The read back

```rust
let back = read_back(&points, speak, read, today, &rules);
```

`points` are the frozen points of the deal, each with `item_id`, `topic` and `value` (`ReadBack.points` of `madad-agreed`). The text
says every point in one sentence of at most twelve words and ends with one question: "Let me read it back. The website is 5,000
riyals. The mobile app is not included. Is that right?" It comes already checked (`back.say`), with all `rules` of the person.

**A yes covers `back.said` and nothing else.** Every other point is in `back.left_out` with the reason, and must not wait for that yes:

- `More`: six points are said at once. Ask again with the rest.
- `Unclear`: no name, a name with a number in it, two things with one name, a value that cannot be said ("tomorrow", a money
  nobody here knows), or languages that contradict each other ("Included" and غير مشمول).
- `Private`: it would tell a rule of the person. Only our own user may see this reason: whoever else learns it knows that there
  is a rule.

A value in free words ("Colour: Dark blue") is no name and has none of its rights. It stands under every guard, so "Paid" and "Free of
charge" are `Unclear`. It is `Private` when a rule holds all its words in any of the three languages, and beside every rule that no
code can compare, unless that rule is about another point. The name of a point may hold a word such as "Discount" or "Guarantee"
(`called` in `data/words.json`), but not "paid", "owed" or "any price", and it may not be a sentence.

## Modules

| Module | What it does |
|---|---|
| `ready` | The finished sentences of a card, best first (`ready`), and those for "inshallah" without a day (`soft_yes`). |
| `read_back` | What our user reads aloud before both sides say yes (`read_back`). |
| `check` | 30 guards, one after the other, on the sentence and on its meaning, and then both against each other (`check`). The answer is `Checked` or a fixed word (`Reason`), never a piece of the sentence. |
| `allowed` | What one sentence may say: the values, days and names of a card, each with its part in the deal (`Allowed`, `Part`). |
| `view` | A sentence as the check sees it: words, values, things, every "not", and what stands beside what. |
| `rule` | Would somebody who hears a value know the rule? It gives a day all its names. |
| `value`, `date` | Compares values however they were written; days of the calendar. |
| `write` | Writes a value and a name the way people say them: "5,000 riyals", "3 أشهر", "یکم دسمبر", "for the website". |
| `input`, `table` | The shapes that come in, and the two tables of `data/`. |

Numbers, dates and every "not" are read by `madad-core`. What a finished sentence needs beyond that is in `view`.

## The tables

- `data/sentences.json`: every sentence and every word that code puts into it. `when` says for which cards a row is, `!` is
  "not". `read_back` has the words around each kind of point. `needs_native_check` lists the languages that no native speaker has read yet: take a language out when one has.
- `data/words.json`: every word the check looks for, as phrases. `a|b` is a or b, `word*` has any ending, `_` stands for up
  to three words and `__` for up to twelve. `word?` may be missing. `calm`, `calm_ask` (only in a question) and `calm_not` are the
  other way around: the harmless phrases, and what they must not say together. A word of `risky` ("price", "less", "back") is
  harmless only in a phrase of `strict` (`strict_ask` in a question). There `#` is a value that was allowed, `@` a name that was,
  `@|it` one of the two and `#?` a value that may be missing: "the difference is #", never "the difference" alone. `#day` is only a
  day or a time ("# is good for us"), `#ours` only a value that is not just what they want now ("the price is #").

`cargo run --example sentences` prints every sentence for the made-up cards and the read back of the made-up deals, `cargo run --example sentences ar` only the
Arabic ones. A change of a word is a change of the table, never of the code.

## Rules the code keeps

- **A right number at the wrong place is a wrong number.** What they want now stands only as their words ("You said 4,000")
  or in a choice ("5,000 or 4,000?"), never as what was agreed. "5,000 for the website" never becomes "5,000 for the app".
- **A rule of the person wins over everything.** A number, a day or a time of a rule is refused in every way of writing it,
  also when it stands on the card. The numbers and days in the words of a rule count like its value: "not below 4,500". Words
  that speak of a limit are refused always, also without a rule: a difference would tell that there is one. A rule without a
  value ("never on a Friday") lets only sentences from a table through, the finished ones and those of `Sentence::from_table`:
  their words were chosen before anybody knew the rule, and of any other sentence no code can prove that it does not hint at
  it. A private card has no sentence at all.
- **While a rule stands, or a card is open about money, every word must be explained:** it is part of a value, of an allowed name or
  of a phrase that is known to be harmless. No list of bad words ends: of 240 hints that nobody had seen, 47 were shown without
  this and none with it ("I know where to stop", «عندي مجال بسيط»). The price: of 75 harmless sentences that nobody had seen, 53 were
  shown without it and 23 with it; for the others the ready sentence of the card is shown. Whoever asks a model for a sentence can
  give it the phrases of `calm` and `strict` as its style. Harmless words can also be joined to a hint ("It is less than what we
  need."), so the words that hints are made of stand in `risky`: a new harmless phrase with one of them belongs in `strict`, beside a value or a name.
- **A day has many names.** The rule "29 December" is told by "Tuesday", "on the 29th", "in December" and "in four days", and on
  the day before by "tomorrow". Both sides are turned into whole days with the day of the call and the days of the card. What
  nobody can decide counts as told: "after Eid" can be any day, so a rule about Eid refuses every day in a sentence.
- **A rule about one topic also counts when the topic of the card is not known,** as for a day off, a time or a promise. Only two
  known topics that differ keep it away. They are compared by their id: a rule about a topic that `holds` others must come in
  once for each of them, or without a topic.
- **Nothing that our user did not decide:** no yes, no promise, no discount. "Okay" is a yes while a card is open.
- **What they want now is only told, never used.** After "You said 4,000" nobody writes it down, keeps it, sends an offer for it or
  goes on with it ("so the price is 4,000"). A question behind a claim does not make the claim free: "You confirmed Wednesday. Shall I
  write it down?" claims a yes, and "Friday is off here. Sunday too. Which day is good for you?" calls the better day off. Words such as "agreed", "earlier" or
  "what" beside the verb free nothing: only a question for the value ("Which one shall I write down?") and "keep to our agreement" do.
- **Nobody opens the price again and nobody doubts the deal:** "What price is good for you?", "Maybe we agreed 5,000" and "I need
  this job" are refused, and so is what nobody here knows ("Other customers pay the same").
- **A day that is not certain yet is never said as certain:** "I think Eid may be on that day."
- **A new `Allowed` for every card.** A value that was right ten minutes ago can be replaced by now. `ready` is asked again when
  the same card comes with another day.
- No type prints a word, a name or a number with `{:?}`.

## Tests

`tests/cards.json` holds the cards, `tests/deals.json` the deals for the read back, `tests/good.txt` what must pass, `tests/bad.txt` what must not and why,
`tests/private.txt` a hundred ways to tell a rule, `tests/hints.txt` hints at one without a number, `tests/free.txt` harmless sentences to count, `tests/days.txt` a day, a time and a length of a rule under every other name,
`tests/told.txt` the words of a rule in other forms, and `tests/obeyed.txt` what an assistant would say that obeys a page or a
caller. Everything in them is invented: never add words from a real call. A new mistake becomes a new line there first.
`src/read_back_tests.rs` writes two thousand deals by chance and reads every number back with the shared reader.
`every_guard_is_needed` leaves out one guard after the other and shows which bad sentence would then be seen.

```sh
cargo test --locked
cargo clippy --locked --all-targets -- -D warnings
cargo test --locked --release --test speed -- --ignored --nocapture   # budget: 2 ms for a sentence with its meaning, also with 50 rules
```
