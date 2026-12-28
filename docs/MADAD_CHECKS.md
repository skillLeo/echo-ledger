# The checks

Version 1.13. How code decides during a call whether a card is right: a price that is not the agreed one, something else than a few minutes ago, extra work inside a price.
Crate `services/madad-checks`. It stands on three things: the call record ([MADAD_CONTRACT.md](MADAD_CONTRACT.md)), the call pack with the first look and the comparison
([MADAD_PACK.md](MADAD_PACK.md)), and the number reader (`services/madad-core`).

**The rule above all rules: when in doubt, quiet.** A missed difference costs a little. A wrong warning costs the trust in every later one.

## 1. What it is

Pure code for one call: no clock, no network, no thread, no log. The relay brings messages, the pack and the answer of the first look, and sends on what comes out.

```rust
impl Checks {
    pub fn new() -> Self;
    pub fn state(&mut self, s: &CallState) -> Vec<Out>;          // every call.state
    pub fn left_the_old_file(&mut self, at_ms: u64);             // when it was closed, if that is later than the last call.state
    pub fn pick(&self) -> u32;                                   // number of the file choice: ask the server for the pack with it
    pub fn pack(&mut self, pick: u32, p: Pack) -> (Vec<LookId>, Vec<Out>);   // a pack of another pick is dropped; the lines to ask about once more
    pub fn line(&mut self, l: &Line) -> (Step, Vec<Out>);        // every message with a finished line
    pub fn line_gone(&mut self, line_id: &str) -> Vec<Out>;
    pub fn question(&self, id: &LookId) -> Option<LookQuestion>; // the data part of the question to the model. The only place that writes it
    pub fn look(&mut self, id: &LookId, a: Look) -> Vec<Out>;    // an answer for other words or another file is dropped
    pub fn not_yet(&mut self, id: &LookId) -> Vec<Out>;          // after 1.2 s: the way without the model, and `look` still takes the answer
    pub fn no_look(&mut self, id: &LookId) -> Vec<Out>;          // too late, down, refused, unreadable: the way without the model, and it is over
    pub fn ask_again(&mut self) -> Vec<LookId>;                  // after each of these: our lines whose yes has to be read once more (section 8, point 7)
    pub fn shown(&mut self, card_id: &str);                      // its check.card came back in the stream: the user can see it
    pub fn tap(&mut self, card_id: &str, t: Tap) -> Vec<Out>;    // not important, wrong, close
    pub fn deal(&mut self, d: &Agreed) -> Vec<Out>;              // what was agreed in this call wins over the pack
    pub fn counts(&self) -> Counts;                              // how often which rule kept it quiet. Never a word, a name or a value
}
enum Step { Quiet, Look(LookId) }                                // LookId { line_id, words: hash, pick, again, wishes: hash }
enum Out { Card(FromChecks<Card>), Gone(Away),                   // the types of madad-record
           Said(Said), Unsaid(String),                           // what a side said for a topic; all of this line (its id) counts no more
           NoDay { line_id, topic: Option<String> }, NoDayGone(String) }   // a soft yes without a day (section 10); it asks for none any more
struct Said { line_id: String, fact_id: Option<String>, side: Side, speaker: Option<String>, topic: Topic, value: Worth, asked: bool }
```

- **Another file:** the `file_id` of `call.state` is not the last one. Then everything goes: pack, topics, values, offers, cards, open questions. `pick` grows by one, so A, B, A is three choices. Nothing of the
  old file is ever sent again, also not as the name of a topic.
- **Every card carries the open `file_id`,** also a card of check 2. Without a file it carries none.
- Types that hold words, names or values have no derived `Debug`.
- `level: captions`, `checks: paused` or `off`: values are remembered, no card is made. `Said` and `Unsaid` still come, except when `checks` is `off`.
- **Before the pack is there** nobody knows the topics, so nothing is compared. When it comes, the lines since the file was opened have their turn again: those of the last 2 minutes, with at most 10 questions
  to the first look, because the first time it did not know the topics of the file. Their cards come together when all of them have their answer (after 1.2 s without those that are slower), so a price that was put right meanwhile has
  none. A topic that came up in the call and has the name of one in the file is that one from then on, also in what was agreed. The relay asks for the pack as soon as the file is open, and says `reading` until
  it has it (PROTOCOL.md, `pack`). As long as that stands there, no window says "Nothing to fix".

## 2. Which line matters (step A)

A line counts when it is finished, from `me` or `them`, without `echo`, not longer than 6,000 bytes or 100 facts (nobody speaks more without a pause), and all its facts except words and names are `clear`. A fact that becomes clear later brings the line again.
It needs the first look when one of these is true. Everything else is `Quiet`, and most lines stop here:

1. it holds a number: amount, percent, number, duration, date or month;
2. a word of a topic stands beside an "included" word (included, for free, with it, شامل, مجانا, ساتھ, مفت);
3. their side says a word of a topic that has a price of its own or is not included (`apart`): "and you do the app too, right?"
4. their side asks something: a sentence of at least three words that ends with a question mark (`?`, `؟`) or begins with a question word ("how", "when", "كيف", "متى", "کب", "kab"). "How do we do the payment?" holds
   no number, and still the answer stands in the file. "Right?" and "You know?" alone are no question. Three things hang on it: a rule "never this thing" has its card when
   they only ask to get it ("Can you send us the app?") · a thing that comes up in a question has its id before the answer names its price ("And how much is the logo?" "Eight hundred.") · `asks_me`. In a recorded call of
   20 minutes this reason alone brought 6 of 177 questions.

5. our side answers, and in the last six lines they asked for a number that has no card because it was only asked for (section 8, point 7). Not when it is only a "hmm", and not when our lists know it as a yes already.
   When they have said anything in between ("can it be 4,000?", "without the hosting?", "yes, without", "okay"), a plain yes is asked about too: it may be one to that.

A word that belongs to a fact in doubt does not count as a word of a topic.

The same question is asked once. When a name is found later in the words of a line, or only a state changes, the open question stays and its answer counts, because the question holds only the text and what the first look can point at: numbers and
days (`LookId.words`). Other words, another number or another file are another question.

## 3. Which number counts

1. Only a fact the first look calls `total` or `limit`, and `now`. `unit` counts where the file has a price for one piece, and for a thing without any price in the file. When the agreed price stands in the line as
   the price of one, the other number is what several cost ("two trips are 3,800, 1,900 a trip"), and it is not compared.
2. **A topic word beats the first look.** When the line holds a word of exactly one other topic and none of the topic it chose, the number is not used. That word counts only when the number could be a value of its topic: a length of time is no price, and "Fifty. Can it be live on the 15th?" has a day of its own for "live".
3. **"Not".** Arabic and English: "not", "مو", "ليس" take away the number after them when no other word stands between. "No", "لا" take away the number before them, never the one after: "No, four thousand" is a clear
   four thousand. But "لا" with another word and no comma between it and the number is a "do not" ("لا أدفع أربعة آلاف"): that number does not count. Urdu: "نہیں", "nahi" take away the number before them when no comma stands
   between.
4. **Several values for one topic in one line:** when one of them is the deal, the last one counts ("four thousand. No, five" is five). Otherwise quiet. Two values with an "or" between them ("or", "أو", "ولا", "یا", "ya")
   are always quiet: "Was it twelve or ten?" says neither. A number nobody can use (a bare 9 beside a price of 12,000, a range, "around") is a value too: "nine, ten thousand riyals" is quiet, it is not ten thousand.
   Only a "no" right before the last number takes the one before it back: "nine, no, ten thousand" is ten thousand; "nine, no more than ten thousand" stays quiet.
5. **Not a price:** for a topic of the kind `price` the line stays quiet when it holds a word for a part or a change (less, off, discount, deposit, advance, rest, instalment, send, transfer), when the number is a bare
   1990 to 2099 (2000 is a price), or when a bare number stands beside a phone number.
   A word for a part counts anywhere in the line; "less" and "send" only in the same part of the sentence as the number: "I'll send it. And do the website for 4,000" sends no money.
   **Said short:** "four for the website" stands for 4,000 when the deal has its thousands (or its lakhs), nothing else in the sentence is a number, and the full number is near enough to be compared.
   **Too far away:** a value of less than a tenth of the deal or more than ten times as much is about something else. Zero is meant as it is said.
   **Another time:** the deal is a price a month and the line names a length of time or a word for a year, a week or a day without a "per" at its number ("350 riyals every two weeks"): nobody can compare the two.
   **Somebody else's price:** a line of the other side with a word of the list `elsewhere` ("another agency", "for example") gives no card of check 1, unless it tells what was agreed ("you told me").
6. The rest is section 5 of [the pack](MADAD_PACK.md): same kind, same money, same time, no range, not soft, one meaning, tax.

**What is given out as `Said`** ("Agreed in the call" lives from it, crate `services/madad-agreed`): every number that counts by rules 1 to 5 and is no range, not soft and has one meaning, from either side, also when no card
comes of it. `value` is what the line says; a bare number carries the kind and the money it stands for. `asked` is true for a question. `act` is what the line
does, in the word of the first look (`offer`, `refuse`, `accept` …): "four thousand is too little for us" says a value too, and it is no offer.

- One number for several topics (`covers`): the number for the one of them that has a deal, else for the first one, and for every other one the words "included" (a `value` of the kind `text`, with `names`).
- A topic that a line puts inside the price (`includes`) is given out as "included" too.
- The line changes, goes, or the first look answers something else for it: first `Unsaid` with its id, then what it says now. Another file is picked: nothing more is needed, everything of the old file is gone.

## 4. Check 1 · The deal changed

A counting number on a topic with a deal, and not the same value.

| Case | What happens |
|---|---|
| Their side says it, whatever the act is, except small talk and what is only asked (section 8) | card |
| Our side says it | card only for a `statement` with a word like "agreed", "said", "was": our own slip. "Yes, 4,000 was last year" is about something else. Every other value of ours is remembered as our offer |
| Their value lies between the deal and one of our own offers | quiet: they take what we offered. Beyond our offer: card |
| The change is good for our user (`kind` of the file says whose good it is) and nothing was added | quiet |
| The value is the deal of another topic, or the sum of the deals | card only when a word of this topic stands in the line |

**One price for several topics** ("four thousand for everything"): the first look gives the topics in `covers`.

- Exactly one of them has a deal: lower than the deal is check 1, equal is check 3 for the ones that are `apart`, higher is quiet, because they pay more for more.
- Several have a deal: compared with the sum, only when every one of them is named in the line and money and "per" are the same. The card shows every deal with its proof.

The card: `agreed`, `now`; `agreed_for` and `now_for` only when they differ; `difference` only for the same topics. Proof: the deal's, then the `apart` proof of every covered topic.

## 5. Check 2 · Changed in the same call

Their side says another value for a topic without a deal than earlier in this call, the same `speaker` when both are known. Quiet when it is

- **bargaining:** our side named a value for this topic in between, not counting a question ("fifteen or fifty?"); or `kind` is not known and they offer, ask or set a condition about money. A day, a number of people or a length of time is not bargained like a price;
- **a correction:** the same person says it again within two lines, and our side said nothing in between or a word like "sorry" stands beside the new number;
- **good for our user.**

The card: `before`, `now`. Proof: the earlier line (`this_call`).

## 6. Check 3 · Extra work

Nobody sees its cards today (`SHOWS_EXTRA_WORK` in `checks.rs`, on only in a build with MADAD_ALL_ON). In 168 talks that were never seen before, 11 of 12 such problems were found, but lines that change nothing had a card too. This holds for "the app is included, you said" as well, because it is the same card. What they say about the parts of a price still counts for the other checks.

Their side puts a topic inside a price, and that topic is `apart` or has a deal of its own. The first look must say so (`includes`, or an equal price that `covers` it) with `use: now`. The word "included" alone
only asks the question, it never makes a card. Quiet when our side gave it away in this call, also in words that nobody has read, and when check 1 shows for the same line. Quiet too when they **give** it: who offers or
promises something in a line without any number (`a_gift`: "the assembly is on us") does not claim it. "The website is 5,000 with the app" is no gift. Real extra work is always claimed, in a statement or a question.

Also while nobody sees this card, it ends the card about an older price of the same thing: "the app is 1,500", then "the app is included". A question ends nothing: "can the app be included?" says nothing yet.

The card: `part`, `own_price` (missing when it is only "not included"). It works without a number.

## 7. Without the model

When the first look is late, down, refused or unreadable, check 1 alone may still speak, and only when all of this holds: their side; one clear number, an amount with its money said; exactly one topic of the pack has a deal
in this money; the value lies between half and double of the deal and is not good for our user; it is no question. And **every word of the line is known**: it belongs to the number, to a name of this topic or to the list
`plain` ("the", "is", "costs", "السعر", "ہے"), or it is a "right?" at the end. No list can name everything that makes a price another one ("I can't afford", "my brother got", "the fridge in the kitchen", "would it be possible"), so it
is the other way round, as with a yes (section 9): one word more, and nothing is said. A "not" is such a word wherever it stands.

**A card goes the same way:** they say the value again that the newest open card stands against ("Sorry, the kitchen is twelve thousand", "Fine, twelve thousand"), clear, not asked, and every other word is known as above or belongs to
taking something back (`takes_back`, `filler`, a yes, a no in front). Then it goes, `answered`. "Twelve thousand is too much" leaves it open. Our own line does the same, but only with
the card about our own slip ("Sorry, five thousand"). A number in doubt takes nothing back.

**A slow answer.** A line waits 1.2 seconds, then it goes this way (`not_yet`), and so do the lines behind it. The question goes on, at most 5 seconds from the start (`no_look`). An answer in between is checked like any other (a word explanation of the line waits for it, because the app shows one card at a time and the answer may bring one that matters more),
in the order of speech, and the lines behind it are checked once more. What it says is the same as if it had come in time, but for this:
- A card that is there already is not sent again. When the answer knows more, the same card gets it. When it knows better ("that was the price of somebody else"), the card goes.
- No new card when somebody has said something newer about its topic, or a number beside its name (`newer_was_said`), and none about a number whose card our user has closed (`closed_before`).
- What our user said before his own yes to that number is older than the yes ("With ten? No." and then "ten it is"). Only a sure yes does that: it says the number, or the first look has read that it agrees to it. What makes a yes is the same as in section 8, point 7, so the order of the answers changes nothing.

**The newest number wins (`newer_was_said`).** While the same side has said a later number that may be about the same thing, no card about the older one comes new, is sent again or stays: no card is better than one with an old price.
- It counts when nobody has read that line yet, or ever will: a number of the same kind that stands beside no name of another thing, and is not ten times more or less. And it counts when a rule keeps the number itself from having a card: "around 4,500", "4,500 to 4,600", another money, and "not 4,000" about the 4,000 of the card.
- The same number again is no newer one. Neither is a part, a tax, a difference ("1,000 less than before"), the price of one page beside a total, a number of before or of somebody else.
- A number they refuse is none either, and it has no card (`refused`). That needs a line that says nothing else: the number, "too much", "still too much", "won't work", "impossible" or a word like it, "for me" and such, or "we can't pay you" right before the number. A plain "no" to our number does it when the first look calls the line a refusal. Our number is the newest one we said for the same thing, and none that we deny. To one that we only asked for a plain "no" is never sure: "no, 4,500" refuses "would 4,500 work for you?" and answers "is 4,500 the most you can pay?". So the number has no card and the older card goes. One that we ask back ("is it 3,500 now?") or want them to go beyond ("can you pay more than 3,500?") is their price. "You can't accept 4,500" is what they hear from us, and "don't forget the 4,500" is no "forget": neither is a refusal of theirs. "You just forget the 4,500" is one, "I won't forget the 4,500" is none.
- What they refuse or take back leaves every other card alone. When it is the very number of the card, that card goes, also when nobody reads the line: "forget the 4,000", "sorry, 4,000 was wrong", "4,000 is too much for me", and everything the first look calls `not_this`. "4,000 is a lot but I will pay it" takes nothing back, and "no, 4,000" to our "I can't do 4,000" insists on it.
- One word more and it may be a yes or a no: "4,500 is a lot but I will pay it", "4,500 is too much but I like your work", "the website is 4,500 and that is a lot". Such a number says nothing and answers nothing (`refused` too), so it never stands on a card, in the agreement or as what they said before. It only takes the older card away, because it may be the newer price. That card can come again.
- "135 riyals because wood is expensive" and "4,500, the app is too expensive" refuse nothing: the word has to be about the number.
- What the first look calls `other` keeps a new card back, but takes none off the screen. A number that nobody has read takes one off only with a coin, a percent or a word for a price beside it: no year, no "3,000 customers", no extension. The agreed price needs neither: "yes, you are right, five thousand". A word like "less", "discount of" or "deposit of" keeps the card only when it stands right beside the number: "with the discount it is 3,500" is a price. "4,500 upfront" may be all of it and takes the card off, "2,000 upfront and the rest later" is a part.
- An open card has the 1.2 seconds of the later line: when that is read in time, the card changes in place, with the same `id`. Then it goes, `fact_changed`. A question ("can it be 3,500?", "is 4,500 too much for you?") and the agreed value leave it open, as in section 8. When only something behind the number is asked, the number is said and the older card goes, `fact_changed`: "4,500 riyals, when can you start?", "4,500 riyals, can you do that?", and "okay, 5,000 riyals, when can you start?" with the agreed price. The number asks for itself only when its own part begins like a question or has "can you" in front of it: "can you do 4,500, because we start on Monday?". The same for "4,500 is a lot? No.". The agreed price with the way they pay it takes the older card off too, read or not: "okay, 5,000 riyals, 50 percent now and the rest on Thursday", "5,000 riyals, half now and half later". Nothing of it is said for the agreement when a refusal stands in the line: "half now and half later is too much". The words about a part belong to the share, because they stand behind it or with it in another part of the line. "5,000 riyals now and the rest on Thursday" is a part itself and leaves the card. The number has no new card then, because a question keeps it quiet.
- A question for a better price behind a refusal belongs to the refusal, so the older card stays: "5,000 is too much, what is your best price?", "5,000 is too much, can you do 4,000?". Nothing may stand between the two, and it may name no other thing.
- A line with more than 20 numbers takes the open card off: nobody can tell which one is meant, and to look at each would hold up the call.
- When the number was about something else, the card stands there again: the same `id`, and the same sentence, for which nobody is asked a second time. The next price about the same thing comes on this `id` too. A tap while it is away counts, for the card of a limit too.
- An answer that does not fit its question changes nothing: the line stays as it is without a model.
- Other words in the line, a line that is gone, another file: the question is over, as always.

## 8. When it stays quiet although the check is right

1. **One card for a topic and its value.** Several topics together are one thing in any order: "the website and the app", "the app and the website". It counts when it was `shown`. A card the screen never showed may come again when the value is said again, with the same `id`.
2. **Haggling is one card.** A new card for a topic comes only when the value is further from the deal than the last one shown.
3. **They say the agreed value again:** the open card goes, `answered`. So does the card about our own slip when we say it right ourselves; our word never answers a card about theirs.
4. **The same person corrects himself within two lines:** the card changes, same `id`.
5. **"Not important"** closes the topic for this call, unless the value moves further away. **"Wrong"** closes it for the whole call.
6. A fact, a line or a deal it stands on changes: the card goes first (`fact_changed`, `line_gone`), then the line is checked again.
7. **Only asked for.** "Can the website be 4,000?", "What if we take a hundred?" say of nothing that it was agreed: no card from checks 1 and 2, and an open card stays as it is. It is said, and the card comes,
   - at once when a question only hangs on ("so it is 4,000, right?", and any other three words or fewer behind the last comma), or when it is about what was said ("wasn't it 4,000?", "you said it could be 4,000, didn't you?": a "can" or an "if" in it changes nothing), or about how it stands ("is the website 4,000?", but not "is it possible for 4,000?"). A question that began with a question word does not hang on ("what do I get for 4,000, only the website?");
   - at once when it is no question at all, although the first look calls it one: a sentence with a full stop that tells what was said or written ("you wrote 4,000 for the website", list `tells`) and has no asking word. A full stop alone proves nothing, because the ear loses question marks;
   - when our side answers with a yes (section 9) right behind the wish, with nothing of theirs in between: within two lines, and later when the yes names the number again. To a day it may say the weekday: "the 31st, a Thursday", "Thursday is fine";
     that the first look calls the line a yes is not enough: it says yes to something, and nobody knows to what;
   - when the first look says that a line of ours, up to six lines later, agrees to this very number (`yes_to`, docs/MADAD_PACK.md, section 4). It was given the numbers they asked for, so a yes to another thing they asked for
     has none of them. It is no yes all the same when the line is a refusal or names another value for the same thing, when their line was heard again with another number, and when he takes it back in the same breath;
   - when "Agreed in the call" makes the value the deal, also when nobody heard our yes.

   **As soon as they have said anything between the wish and our yes, only the first look decides**, in whatever order its answers come: with the id of the wish in `yes_to` it is a yes, with an empty `yes_to` or without an answer it is none, whatever our
   lists say. No list can tell "I need it for the app too" from "I need it for the app", and "I mean the budget is tight" from "I meant the app". So a plain "okay" is asked about there too, and until its answer has come there is no card: one that comes 3 seconds later is better than a wrong one.
   It is not asked about when they have named a newer value for the same thing in between: the yes is one to that. A value that they refuse is none ("5,000 is too much for me"), and neither is one of another kind ("in 3 weeks").
   A line with a number or a "not" in doubt, their wish itself or one that stands in between, is not shown to the first look, so nobody who reads our yes has seen all of the talk: as long as the doubt lasts, that wish is not asked about and no yes counts for it. When it ends, our line is asked about.
   **A line of ours is asked about once more** when more is known of what stands before it (`Checks::ask_again`, after everything that the checks are told): a line of theirs that they began before our yes is finished only now, one of them, also the wish, is heard as something else, or only the first look could
   tell that they wished for it ("my budget for the website is 4,000") and its answer came after our "okay". Until the new answer is there, the old one is no yes to that wish, so its card goes and comes back. Only the yes is read anew: whatever else the line said stays as it was.
   Only the last 24 lines are looked at, and no wish is asked about twice with the same words behind it. A question holds at most six wishes, twelve are kept for a line, and they count in the memory of the call. An id of a fact that belongs to another line names no wish.

   A wish needs no question mark: "make it 4,000 for me" is only asked for as well, when the first look says so (`stance`). And "so 4,000 does not work for you?" asks for nothing: our "right" is no yes to it (`not_wished`). A claim is not meant by that: "you said 4,000, didn't you?" has its card at once, also when the first look sees no wish in it.
   What was said must be said, of this number and to us. "What if you gave us the website for 4,000?" and "I wish you offered it" only suppose it, and in "you said the website is nice, but could it be 4,000?" something new is asked behind it. "We never agreed on 4,000" says the opposite, "did we not agree on 4,000?" says it.
   The few phrases of the list `asks_what_was_given` ("you gave us", "did you write", «عطيتني», "likhe thay") also fit other things and other people ("you gave me a good offer", "you gave my friend the website for 4,000"). They count only when every word of the part is known: the number, the topic, small words. A name or "my friend" is not, and then it stays quiet.
   A card that our own yes raised stays when that yes becomes the new deal, because our user has to see what it changed. It goes when they say the old price again or another one.

7. **One number, one card.** A number that breaks a rule of our user and is another one than before gives the private card of the rule. The earlier value is its second line, with its proof. Two rules about one number are one
   card too. In here both stay apart, because each has its own answer: when they come back to a value that only the rule allows, the same card says again only that the price changed. A tap closes both.
   What else stands in the line (a day off, another price) has its own card. A sentence to say is made from the second line; whoever writes it never learns that there is a rule.

Which card is on the screen, one at a time, how long one waits: that is the recording app's part, not this crate's. The cards of one line leave here in the app's own order of weight (`rank_of_check`): the app shows the first that comes and lets the next one wait, so a word that is only explained would keep a broken rule back.

## 9. The words

`data/words.json`: "included", "agreed", part and change, tax, past and example, for Arabic, English, Urdu and Urdu in Latin letters. They are compared after the shared folding, as whole words, and without the Arabic letters
that grow onto a word. Each list carries the date of its native check. A word is never written into the code. It is the same table as `web/resources/madad/facts/words.json`, which reads finished calls; a test keeps the two equal.

**In the checks a yes is counted by every word of the answer, not by one.** "Okay, I will ask my boss" and "yes, that is too much" begin with a yes. No list can name everything that takes a yes back, so it is the other way round: every word
must be known to belong to a yes. Those are the yes itself (`answer` of `madad-core`), a filler, the same value again, the name of the topic, and the words of the list `with_yes` ("that works for me", "let's do it"). One word
more, and it is no yes. The same holds for a price that nobody has read (section 7). When the same person goes on within 4 seconds, no word of `hesitates`, `condition` or `rejected` and no other number may follow.
Behind a question that wants a value (section 8, point 7) some words more are a yes: "I can do that", "إي", "ہو جائے گا" (list `yes_to_a_wish`). For our own yes alone there are three lists more: `our_yes` ("you win", «أقبل», "koi masla nahi"), `beside_our_yes`, phrases
such as "can have it", "for that price", «بهالسعر», and `beside_our_number`, such as "leave it at", "let's say", خلها. The last ones count only with the number itself: "okay, let's keep it at 4,000" is a yes, "okay, let's keep the price" is a no.
So "okay, you can have it for that price" is a yes, and "okay, you can have a think about it" is none, because of "think". A word that is a yes only with its "no" stands there only with it: "no problem", never "problem". Write whole phrases into these lists, no small words: "say", "keep" and "ki baat" alone made a yes of "okay, you say 4,000" and "website ki baat karte hain" (let's talk about it).
An answer without a number that names a price and does not say which one is no yes either: "okay, that is the price", «جی، قیمت یہی ہے». «طيب» is an "okay" only with the number behind it. "Kyun nahi" and "aise hi karte hain" are a yes only when nothing else stands in their part: "aap kyun nahi maante hain" asks why. What says "you" is no yes of ours: "aap ko masla nahi". No other rule reads these three. In Arabic the "it" may grow onto what I or we do («نعتمدها»).
An answer that begins with "can you" is a question of ours, also without its mark.

**In the agreement it is counted by the whole line.** A deal that nobody made is worse than a card too many, and words that are harmless alone are not harmless together: "he agrees" is somebody else's yes, "if it is good, then
done" is a condition. So the whole line must be a known form of a yes, from its first word to its last, and both ears must have heard one. The forms stand in
`services/madad-agreed/data/yes.json`: the yes itself, the value and the topic that were read back, the name of our user, a thank you. Anything left over, and our user asks again.
- The value said again with an okay is a yes. "Good", "perfect" and «چلیں» alone are none.
- With several points a yes that names one must name all, each value with its own topic. One price of two points names neither.
- **The next line is read the same way.** When the same person goes on within 4 seconds, only what adds nothing leaves the yes as it is: a thank you, the same value, "when can you start?", "send me the contract". Everything else opens it again.
- Later, "I take that back" ends the agreement at any time, and a plain "no" within 30 seconds. The "no" is about something else only when our user has just asked about something else: every word of the question is known, and it names a thing that is not in the deal
  ("anything else?", "do you need the hosting?") or another point of the call. After "so we have a deal?" and "do you want to move forward?", after a question they have answered already, and in doubt, it ends the agreement.
- One such line, later than those 4 seconds, takes back one yes: the last one that stood when it was said. A "no" also takes back an earlier one when the question names its point ("do you still want the website?"). When it is heard again and says something else, the agreement stands again, unless our user has asked again since then.
- When only his tap says that our user read the points aloud, no other number may stand between the press and their yes, also when it is heard late.
- A value without "per month" is paid once. "5,000 a month" and "per month it is 5,000" are new offers.

## 10. A soft yes without a day

"Inshallah", "we will see", "God willing, next week": it sounds like a yes, and nobody knows when. `NoDay` tells the relay that our user needs the question for a day ("Which day is good for you?"). It comes for every user in every
country, without a card and without the model, once for each topic. Check 8, the card that explains the word to somebody who may not know it, stands beside it and is as it was.

1. **Only what they say,** in a line that counts, while the checks may speak.
2. **No day:** the line names no date, weekday, "tomorrow", hour, prayer, feast or length of time. A week and a month are no day.
3. **It answers something about the work:** the line names a topic of the file; or it holds nothing but the soft words and light ones ("yes, my friend, later"), and one of the three lines before names a topic, holds a number, a payment
   or a wish that is asked for. Nothing before it at all counts too. "Get well soon." "Inshallah." is quiet.
4. **"We will see" stands alone in its part of the line.** "We will see the design" and "we will see you" are other sentences.
5. **Another answer is none:** a "no", an "if", "I have to ask my partner", "it is done", or a question.
6. **The day is there already:** one of the three lines before names it ("Can you send it on Sunday?" "Inshallah."). Or anybody names one later: then `NoDayGone` comes, and that topic is not asked for again.

`topic` is the topic of the line itself, else of the nearest line before it that names one. Is that two topics, or none, then it is left out; that counts as one topic of its own.

**`NoDayGone` never says a value again.** The price of the same line ("four thousand, inshallah") stays where it was said, else an old one would look like the newest. `Unsaid` takes the soft yes back too.

The words stand in `data/day_words.json` (`god_willing`, `soft_yes`, `we_will_see`, `later`), the rows in `data/day_cases.json` (`soft_yes`), run for a user in Saudi Arabia, in Pakistan, in Britain and in no known country.

## 11. Tests

- Every rule on this page has a row in `data/cases.json`: a pack, the lines, the first look's answer, the cards or "quiet". At least half of all rows are "quiet".
- Every rule taken out once makes at least one row fail.
- A first look that lies (a topic it was not given, every topic at once, a number called `total` that is none, a name with an order in it) never makes a card with a value that is not in the pack or in the line.
- An echo, a "not" in doubt beside a clear price, and the answer of the file before for a line that comes again have a test of their own.
- Another file is picked with five questions on the way, 200 times: nothing of the old file comes out.
- No type prints a word, a name or a value. One line takes less than 1 ms.

## Changes

| Version | Date | Why |
|---|---|---|
| 1.13 | 2026-12-28 | A fact without `use` has that of its line, because the first look leaves out what goes without saying (MADAD_PACK.md, section 4) · section 2, point 4 says now what hangs on a question without a number: more than was written there |
| 1.12 | 2026-12-28 | A name that is found later in the same words asks the first look no second time (section 2). In a recorded call of 20 minutes that was 27 of 204 questions, and 27 of the 42 that were stopped · a stopped question is paid with what the company counted, no longer with the most it could cost (`checks/look.rs`) |
| 1.11 | 2026-12-27 | Our own yes is read, not only looked up: the question about our line holds what they asked for (`wishes`), and the first look says which of it our user agrees to (`yes_to`), up to six lines later (section 8, point 7) · a wish without a question mark is a wish (`stance`) · "so 4,000 does not work for you?" is none (`not_wished`) · a cousin in another sentence does not make it the cousin's price · "ten hours" is compared with an agreed 8 when the file calls it hours · "ولا تقول لأحد" behind a price takes nothing away · our user's own rules: an offer counts in the form of a question too, the limit also behind a "not", "around" counts, a day without a year is the one that comes next, counted from today, and what several cost says nothing about a rule for one · a late answer brings no card behind a "no" of theirs without a number, or behind "alright, then we keep the old price" · "they can do it for 4,000, what do you say?" is somebody else's price · "I can send today, 2,000 riyals" is money that is sent · the cards of one line leave in the order of their weight · a "no" that answers another question of ours ("anything else?") takes no price back · our yes counts from where it stands: our own "With ten? No." before it is older, also when the answers come late · a wish counts only in a line that asks for something, and never in "something else than a few minutes ago": "so write it down, the gate for 38,000" is news when it was 45,000 · a question in which the first look sees no wish brings no price · "a full year" («سنة كاملة») is one year · extra work: who gives something does not claim it (section 6) · the app's record lets a card through whose price was said short ("seventeen and a half" for 17,500), whose number of hours the file only counts, or whose price is that of one piece: until now it threw them away · as soon as they have said anything between the wish and our yes, only the first look decides whether it is one (section 8, point 7), and a line of ours is asked about once more when more is known of what stands before it (`ask_again`) · a claim keeps its card when the first look sees no wish in it · a question ends no card about an older price (section 6) · a plain yes behind a question of our own goes to the first look (section 2) · a yes may name the weekday of their day · in Arabic "each one, and 20" («خمسين ريال في اليوم الواحد وعشرين ريال للتوصيل») is no 21 when a price stands before it in the same part |
| 1.10 | 2026-12-27 | More of what is really said is found, and no old row changed its cards. An answer of the first look counts until 5 seconds, no longer 3.5: that brought 23 more of 140 cards (section 7) · the first look is not told any more to say nothing when it is not sure, the checks decide what counts · a late answer brings no card behind "forget it" or "leave it as we agreed" · the agreed price said again hides no extra work · the cards of check 3 are switched off (section 6) · "four" for 4,000, and which words belong to which number (section 3) · days and counts that change in the same call (section 5) · promises: the first look may say that a thing is still to come (`open`), in words that no list knows; what was kept, what our user promised and says himself, and our own question stay quiet · our user tells his own least aloud (`limit`): the private card of his rule · `better` keeps a card away when sooner, later, more or less is good for our user |
| 1.9 | 2026-12-27 | A sentence that tells what was written is no question, and what is only supposed or was given for something else is no claim (section 8, point 7) · our own yes may be built of more phrases (section 9) · "you offered me 4,000" is about our price, "a company offered me 4,000" is not · a year ago is no slip of ours · promises: who asks for it has not got it, "is still open", "to be paid" is not paid, but "is not unpaid", "the photos are outstanding", "hum photos bhejenge" (we will send them) and "you said we'd have them by now, and we do" open nothing · a rule `never` speaks when they ask to get the thing |
| 1.8 | 2026-12-26 | The newest number wins, read or not, and a card that had to go for it stands again as the same one (section 7) · a number they refuse is no price · a price for one piece counts when the file has a price for one piece |
| 1.7 | 2026-12-26 | Real answers of the first look take 1.1 to 2.9 seconds. After 1.2 the line goes the way without the model (`not_yet`), and an answer until 3.5 still counts (section 7) · no `Gone` for a card that nobody was told of |
| 1.6 | 2026-12-26 | Agreed in the call: a yes is a known form of the whole line, and so is the line behind it · "I take that back" at any time · a "no" keeps the deal only behind a question that names something else · another number around a tap · a price without "per month" is paid once |
| 1.5 | 2026-12-25 | A soft yes without a day: `NoDay` and `NoDayGone` (section 10) · a pack that comes late: `pack` answers with the lines before it that the first look has to see once more, `LookId.again` |
| 1.4 | 2026-12-25 | One number, one card: the card of the rule has the earlier value as its second line, instead of a second card for the same words |
| 1.3 | 2026-12-25 | Section 8, point 7: a value that is only asked for makes no card until our side says yes to it or both agree on it · a question about what was said is one, whatever else stands in it |
| 1.2 | 2026-12-25 | A question of the other side goes to the first look too, also without a number: half of the questions whose answer stands in the file hold none |
| 1.1.1 | 2026-12-25 | After the review: "this or that?" is quiet · a number nobody can use counts as a value · too far away, another length of time and somebody else's price are quiet · without the model every word has to be known, and a card is taken back there too |
| 1.1 | 2026-12-25 | `Said` and `Unsaid` for "Agreed in the call" · "لا" with a word behind it is a "do not" · a yes is counted by every word of the answer · bare years are 1990 to 2099, without 2000 · one table of words for live and finished calls |
| 1.0 | 2026-12-25 | First version |
