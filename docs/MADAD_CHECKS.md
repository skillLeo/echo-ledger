# The checks

Version 1.1. How code decides during a call whether a card is right: a price that is not the agreed one, something else than a few minutes ago, extra work inside a price.
Crate `services/madad-checks`. It stands on three things: the call record ([MADAD_CONTRACT.md](MADAD_CONTRACT.md)), the call pack with the first look and the comparison
([MADAD_PACK.md](MADAD_PACK.md)), and the number reader (`services/madad-core`).

**The rule above all rules: when in doubt, quiet.** A missed difference costs a little. A wrong warning costs the trust in every later one.

## 1. What it is

Pure code for one call: no clock, no network, no thread, no log. The relay brings messages, the pack and the answer of the first look, and sends on what comes out.

```rust
impl Checks {
    pub fn new() -> Self;
    pub fn state(&mut self, s: &CallState) -> Vec<Out>;          // every call.state
    pub fn pick(&self) -> u32;                                   // number of the file choice: ask the server for the pack with it
    pub fn pack(&mut self, pick: u32, p: Pack) -> Vec<Out>;      // a pack of another pick is dropped
    pub fn line(&mut self, l: &Line) -> (Step, Vec<Out>);        // every message with a finished line
    pub fn line_gone(&mut self, line_id: &str) -> Vec<Out>;
    pub fn question(&self, id: &LookId) -> Option<LookQuestion>; // the data part of the question to the model. The only place that writes it
    pub fn look(&mut self, id: &LookId, a: Look) -> Vec<Out>;    // an answer for other words or another file is dropped
    pub fn no_look(&mut self, id: &LookId) -> Vec<Out>;          // late, down, refused, unreadable: the way without the model
    pub fn shown(&mut self, card_id: &str);                      // its check.card came back in the stream: the user can see it
    pub fn tap(&mut self, card_id: &str, t: Tap) -> Vec<Out>;    // not important, wrong, close
    pub fn deal(&mut self, d: &Agreed) -> Vec<Out>;              // what was agreed in this call wins over the pack
    pub fn counts(&self) -> Counts;                              // how often which rule kept it quiet. Never a word, a name or a value
}
enum Step { Quiet, Look(LookId) }                                // LookId { line_id, words: hash, pick }
enum Out { Card(FromChecks<Card>), Gone(Away),                   // the types of madad-record
           Said(Said), Unsaid(String) }                          // what a side said for a topic; all of this line (its id) counts no more
struct Said { line_id: String, fact_id: Option<String>, side: Side, speaker: Option<String>, topic: Topic, value: Worth, asked: bool }
```

- **Another file:** the `file_id` of `call.state` is not the last one. Then everything goes: pack, topics, values, offers, cards, open questions. `pick` grows by one, so A, B, A is three choices. Nothing of the
  old file is ever sent again, also not as the name of a topic.
- **Every card carries the open `file_id`,** also a card of check 2. Without a file it carries none.
- Types that hold words, names or values have no derived `Debug`.
- `level: captions`, `checks: paused` or `off`: values are remembered, no card is made. `Said` and `Unsaid` still come, except when `checks` is `off`.

## 2. Which line matters (step A)

A line counts when it is finished, from `me` or `them`, without `echo`, and all its facts except words and names are `clear`. A fact that becomes clear later brings the line again.
It needs the first look when one of these is true. Everything else is `Quiet`, and most lines stop here:

1. it holds a number: amount, percent, number, duration, date or month;
2. a word of a topic stands beside an "included" word (included, for free, with it, شامل, مجانا, ساتھ, مفت);
3. their side says a word of a topic that has a price of its own or is not included (`apart`): "and you do the app too, right?"

A word that belongs to a fact in doubt does not count as a word of a topic.

## 3. Which number counts

1. Only a fact the first look calls `total` and `now`.
2. **A topic word beats the first look.** When the line holds a word of exactly one other topic and none of the topic it chose, the number is not used.
3. **"Not".** Arabic and English: "not", "مو", "ليس" take away the number after them when no other word stands between. "No", "لا" take away the number before them, never the one after: "No, four thousand" is a clear
   four thousand. But "لا" with another word between it and the number is a "do not" ("لا أدفع أربعة آلاف"): that number does not count. Urdu: "نہیں", "nahi" take away the number before them when no comma stands
   between.
4. **Several values for one topic in one line:** when one of them is the deal, the last one counts ("four thousand. No, five" is five). Otherwise quiet.
5. **Not a price:** for a topic of the kind `price` the line stays quiet when it holds a word for a part or a change (less, off, discount, deposit, advance, rest, instalment, send, transfer), when the number is a bare
   1990 to 2099 (2000 is a price), or when a bare number stands beside a phone number.
6. The rest is section 5 of [the pack](MADAD_PACK.md): same kind, same money, same time, no range, not soft, one meaning, tax.

**What is given out as `Said`** ("Agreed in the call" lives from it, crate `services/madad-agreed`): every number that counts by rules 1 to 5 and is no range, not soft and has one meaning, from either side, also when no card
comes of it. `value` is what the line says; a bare number carries the kind and the money it stands for. `asked` is true for a question.

- One number for several topics (`covers`): the number for the one of them that has a deal, else for the first one, and for every other one the words "included" (a `value` of the kind `text`, with `names`).
- A topic that a line puts inside the price (`includes`) is given out as "included" too.
- The line changes, goes, or the first look answers something else for it: first `Unsaid` with its id, then what it says now. Another file is picked: nothing more is needed, everything of the old file is gone.

## 4. Check 1 · The deal changed

A counting number on a topic with a deal, and not the same value.

| Case | What happens |
|---|---|
| Their side says it, whatever the act is, except small talk | card |
| Our side says it | card only for a `statement` with a word like "agreed", "said", "was": our own slip. Every other value of ours is remembered as our offer |
| Their value lies between the deal and one of our own offers | quiet: they take what we offered. Beyond our offer: card |
| The change is good for our user (`kind` of the file says whose good it is) and nothing was added | quiet |
| The value is the deal of another topic, or the sum of the deals | card only when a word of this topic stands in the line |

**One price for several topics** ("four thousand for everything"): the first look gives the topics in `covers`.

- Exactly one of them has a deal: lower than the deal is check 1, equal is check 3 for the ones that are `apart`, higher is quiet, because they pay more for more.
- Several have a deal: compared with the sum, only when every one of them is named in the line and money and "per" are the same. The card shows every deal with its proof.

The card: `agreed`, `now`; `agreed_for` and `now_for` only when they differ; `difference` only for the same topics. Proof: the deal's, then the `apart` proof of every covered topic.

## 5. Check 2 · Changed in the same call

Their side says another value for a topic without a deal than earlier in this call, the same `speaker` when both are known. Quiet when it is

- **bargaining:** our side named a value for this topic in between, not counting a question ("fifteen or fifty?"); or `kind` is not known and they offer, ask or set a condition;
- **a correction:** the same person says it again within two lines and our side said nothing about it in between;
- **good for our user.**

The card: `before`, `now`. Proof: the earlier line (`this_call`).

## 6. Check 3 · Extra work

Their side puts a topic inside a price, and that topic is `apart` or has a deal of its own. The first look must say so (`includes`, or an equal price that `covers` it) with `use: now`. The word "included" alone
only asks the question, it never makes a card. Quiet when our side gave it away in this call, and when check 1 shows for the same line.

The card: `part`, `own_price` (missing when it is only "not included"). It works without a number.

## 7. Without the model

When the first look is late, down, refused or unreadable, check 1 alone may still speak, and only when all of this holds: their side; exactly one clear number, an amount with its money said, not under a "not"; exactly
one topic of the pack has a deal in this money; a word of this topic stands in the line and no word of another one; the value lies between half and double of the deal and is not good for our user; `per` fits; no word for a
part, a change, a tax, the past, an example or another person.

## 8. When it stays quiet although the check is right

1. **One card for a topic and its value.** It counts when it was `shown`. A card the screen never showed may come again when the value is said again, with the same `id`.
2. **Haggling is one card.** A new card for a topic comes only when the value is further from the deal than the last one shown.
3. **They say the agreed value again:** the open card goes, `answered`.
4. **The same person corrects himself within two lines:** the card changes, same `id`.
5. **"Not important"** closes the topic for this call, unless the value moves further away. **"Wrong"** closes it for the whole call.
6. A fact, a line or a deal it stands on changes: the card goes first (`fact_changed`, `line_gone`), then the line is checked again.

Which card is on the screen, one at a time, how long one waits: that is the recording app's part, not this crate's.

## 9. The words

`data/words.json`: "included", "agreed", part and change, tax, past and example, for Arabic, English, Urdu and Urdu in Latin letters. They are compared after the shared folding, as whole words, and without the Arabic letters
that grow onto a word. Each list carries the date of its native check. A word is never written into the code. It is the same table as `web/resources/madad/facts/words.json`, which reads finished calls; a test keeps the two equal.

**A yes is counted by the whole answer, not by one word.** "Okay, I will ask my boss" and "yes, that is too much" begin with a yes. No list can name everything that takes a yes back, and words that are harmless alone are not
harmless together: "he agrees" is somebody else's yes, "if it is good, then done" is a condition. So it is the other way round: the whole line must be a known form of a yes, from its first word to its last. The forms stand in
`services/madad-agreed/data/yes.json`: the yes itself, the value and the topic that were read back, the name of our user, a thank you. Anything left over, and our user asks again.
- The value said again with an okay is a yes. "Good", "perfect" and «چلیں» alone are none.
- With several points a yes that names one must name all, each value with its own topic. One price of two points names neither.
- **The next line is read the same way.** When the same person goes on within 4 seconds, only what adds nothing leaves the yes as it is: a thank you, the same value, "when can you start?", "send me the contract". Everything else opens it again.
- Later, "I take that back" ends the agreement at any time, and a plain "no" within 30 seconds. The "no" is about something else only when our user has just asked about something else: every word of the question is known, and it names a thing that is not in the deal
  ("anything else?", "do you need the hosting?") or another point of the call. After "so we have a deal?" and "do you want to move forward?", after a question they have answered already, and in doubt, it ends the agreement.
- One such line, later than those 4 seconds, takes back one yes: the last one that stood when it was said. A "no" also takes back an earlier one when the question names its point ("do you still want the website?"). When it is heard again and says something else, the agreement stands again, unless our user has asked again since then.
- When only his tap says that our user read the points aloud, no other number may stand between the press and their yes, also when it is heard late.
- A value without "per month" is paid once. "5,000 a month" and "per month it is 5,000" are new offers.

## 10. Tests

- Every rule on this page has a row in `data/cases.json`: a pack, the lines, the first look's answer, the cards or "quiet". At least half of all rows are "quiet".
- Every rule taken out once makes at least one row fail.
- A first look that lies (a topic it was not given, every topic at once, a number called `total` that is none, a name with an order in it) never makes a card with a value that is not in the pack or in the line.
- Another file is picked with five questions on the way, 200 times: nothing of the old file comes out.
- No type prints a word, a name or a value. One line takes less than 1 ms.

## Changes

| Version | Date | Why |
|---|---|---|
| 1.2 | 2026-12-25 | A yes is a known form of the whole line, and so is the line behind it · "I take that back" at any time · another number around a tap · a price without "per month" is paid once |
| 1.1 | 2026-12-25 | `Said` and `Unsaid` for "Agreed in the call" · "لا" with a word behind it is a "do not" · a yes is counted by every word of the answer · bare years are 1990 to 2099, without 2000 · one table of words for live and finished calls |
| 1.0 | 2026-12-25 | First version |
