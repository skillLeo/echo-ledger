//! The money of one call: what everything that is not its captions may cost. The server names it in the ticket (`cents`,
//! docs/MADAD_API.md) and holds it back from what the person has left this month.
//!
//! It counts for the call and not for each ticket: a newer ticket gives no second amount, and a call that ends and comes back
//! goes on counting. Before a clip, a judge or a search leaves, the highest price it can have is set aside; what it did not
//! cost comes back with the answer. So many questions at once can never spend more than there is. What brings no bill (a line
//! taken back, a time limit, a company that failed after it had the clip) stays spent at its highest price: nobody knows
//! whether the company takes it.
//!
//! When it is used up the extras end, and nothing else: the recording and the captions never ask here.

use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use madad_engines::engine::Pending;
use madad_engines::judge::{Bill, MAX_OUTPUT_TOKENS, NoVerdict};
use madad_engines::price::Rate;
use madad_engines::{
    Ask, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Told, Verdict,
};

use super::again::Listeners;

/// A US cent in millionths of a dollar, in which the engines count.
const CENT: u64 = 10_000;
/// With less than this part of a call's money left, only lines with a fact are heard again.
const LITTLE: u64 = 5;
/// More tokens than the instruction for a judge has without the sentence and the two readings.
const INSTRUCTION: u64 = 1_000;

/// The money of one call. A clone is the same money.
#[derive(Debug, Clone, Default)]
pub struct Money(Arc<Mutex<Purse>>);

/// In millionths of a US dollar. Without a ticket there is none.
#[derive(Debug, Default)]
struct Purse {
    /// Spent or set aside since the call began.
    used: u64,
    /// Of that: set aside for questions that have no answer yet. Most of it comes back.
    aside: u64,
    /// `used` may go up to here, says the newest ticket.
    until: u64,
    /// The most a ticket of this call gave: what the whole call may cost.
    most: u64,
    /// Not even a clip fits any more.
    used_up: bool,
}

impl Purse {
    fn limit(&self) -> u64 {
        self.until.min(self.most)
    }

    fn left(&self) -> u64 {
        self.limit().saturating_sub(self.used)
    }

    /// What would be left if everything that is set aside came back.
    fn with_aside(&self) -> u64 {
        self.left().saturating_add(self.aside)
    }

    /// Takes `price` when it fits. A price nobody knows never does.
    fn take(&mut self, price: u64) -> bool {
        let fits = price > 0 && price <= self.left();
        if fits {
            self.used += price;
            self.aside += price;
        }
        fits
    }
}

impl Money {
    /// What a first ticket with these US cents gives.
    pub fn of(cents: u64) -> Self {
        let money = Money::default();
        money.ticket(Some(cents));
        money
    }

    fn purse(&self) -> MutexGuard<'_, Purse> {
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// A ticket counts from now on. One that names no money gives none.
    pub(super) fn ticket(&self, cents: Option<u64>) {
        let given = cents.unwrap_or(0).saturating_mul(CENT);
        let mut purse = self.purse();
        let before = purse.limit();
        purse.until = given;
        purse.most = purse.most.max(given);
        // A call whose money is gone stays so until there is more of it, not until the next ticket of ten minutes.
        let more = purse.limit() > before;
        purse.used_up = purse.limit() == 0 || (purse.used_up && !more);
    }

    /// What is spent or set aside, in millionths of a US dollar.
    pub fn used(&self) -> u64 {
        self.purse().used
    }

    /// No clip leaves any more, until a ticket brings more.
    pub fn is_used_up(&self) -> bool {
        self.purse().used_up
    }

    /// What is left goes to the lines with a fact.
    pub(super) fn is_little(&self) -> bool {
        let purse = self.purse();
        purse.used_up || purse.left() < purse.most / LITTLE
    }

    /// Sets the highest `price` of something aside, in millionths of a US dollar. `None`: it does not fit, or nobody knows the
    /// price (0), and it must not leave.
    pub fn hold(&self, price: u64) -> Option<Held> {
        let fits = self.purse().take(price);
        fits.then(|| self.held(price))
    }

    /// The same for a clip. The first one that would not fit even if all that is set aside came back is the end: a clip is the
    /// cheapest thing there is to buy.
    fn hold_for_a_clip(&self, price: u64) -> Option<Held> {
        let mut purse = self.purse();
        if purse.used_up {
            return None;
        }
        let fits = purse.take(price);
        purse.used_up = !fits && price > purse.with_aside();
        drop(purse);
        fits.then(|| self.held(price))
    }

    fn held(&self, price: u64) -> Held {
        Held {
            money: self.clone(),
            price,
            cost: price,
        }
    }

    /// An engine hears a clip, when there is money for it. Without, nothing is sent, and the answer is that of an engine that
    /// is switched off: it says nothing about the company.
    pub async fn hear(&self, engine: &dyn ClipEngine, clip: &Clip, ask: &Ask<'_>) -> Told {
        let info = engine.info();
        let names = ask.terms.len().min(info.terms.max_terms);
        let price = info.price.sound_cost(clip.ms(), names);
        let Some(held) = self.hold_for_a_clip(price) else {
            return Told {
                sent: false,
                answer: Err(EngineError::Off),
            };
        };
        let told = engine.hear_and_tell(clip, ask).await;
        held.settle(match &told.answer {
            Ok(heard) => heard.cost_micro_usd,
            Err(_) if told.sent => price,
            Err(_) => 0,
        });
        told
    }

    /// The same for a judge, which costs about ten times as much: without the money for it, a clip may still fit.
    async fn decide(
        &self,
        judge: &dyn Judge,
        clip: &Clip,
        ask: &JudgeAsk<'_>,
    ) -> Result<Verdict, NoVerdict> {
        let price = judge_price(judge.info(), clip, ask);
        let held = self.hold(price).ok_or(NoVerdict {
            error: EngineError::Off,
            bill: Bill::Nothing,
        })?;
        let verdict = judge.decide_with_bill(clip, ask).await;
        held.settle(match &verdict {
            Ok(verdict) => verdict.cost_micro_usd,
            Err(NoVerdict {
                bill: Bill::Nothing,
                ..
            }) => 0,
            Err(NoVerdict {
                bill: Bill::AtLeast(known),
                ..
            }) => price.max(*known),
        });
        verdict
    }
}

/// The highest price of a judge's two questions. A word has no more tokens than bytes.
fn judge_price(info: &Info, clip: &Clip, ask: &JudgeAsk<'_>) -> u64 {
    let Rate::Tokens {
        sound_per_second, ..
    } = info.price.rate
    else {
        return 0;
    };
    let sound = clip.ms().saturating_mul(sound_per_second).div_ceil(1_000);
    let words = ask.sentence.len() + ask.a.len() + ask.b.len();
    let input = sound
        .saturating_add(INSTRUCTION)
        .saturating_add(words as u64);
    let one = info.price.token_cost(input, u64::from(MAX_OUTPUT_TOKENS));
    one.saturating_mul(2)
}

/// Money that is set aside for one question. Dropped without [`Held::settle`], all of it is spent.
#[derive(Debug)]
#[must_use = "what is not settled is spent"]
pub struct Held {
    money: Money,
    price: u64,
    cost: u64,
}

impl Held {
    /// The bill is known, in millionths of a US dollar: the rest comes back.
    pub fn settle(mut self, cost: u64) {
        self.cost = cost;
    }
}

impl Drop for Held {
    fn drop(&mut self) {
        let mut purse = self.money.purse();
        purse.aside = purse.aside.saturating_sub(self.price);
        purse.used = purse
            .used
            .saturating_sub(self.price)
            .saturating_add(self.cost);
    }
}

impl Listeners {
    /// The same engines and judges, each paid from the money of this call before anything leaves.
    pub(super) fn paid_by(self, money: &Money) -> Self {
        fn paid<T>(asks: T, money: &Money) -> Arc<Paid<T>> {
            let money = money.clone();
            Arc::new(Paid { asks, money })
        }
        Listeners {
            engines: (self.engines.into_iter())
                .map(|engine| -> Arc<dyn ClipEngine> { paid(engine, money) })
                .collect(),
            judges: (self.judges.into_iter())
                .map(|judge| -> Arc<dyn Judge> { paid(judge, money) })
                .collect(),
            show_words: self.show_words,
        }
    }
}

/// An engine or a judge that asks the call's money first.
#[derive(Debug)]
struct Paid<T> {
    asks: T,
    money: Money,
}

impl ClipEngine for Paid<Arc<dyn ClipEngine>> {
    fn info(&self) -> &'static Info {
        self.asks.info()
    }

    fn hear<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a Ask<'a>,
    ) -> Pending<'a, Result<Heard, EngineError>> {
        Box::pin(async move { self.hear_and_tell(clip, ask).await.answer })
    }

    fn hear_and_tell<'a>(&'a self, clip: &'a Clip, ask: &'a Ask<'a>) -> Pending<'a, Told> {
        Box::pin(self.money.hear(&*self.asks, clip, ask))
    }

    fn set_enabled(&self, enabled: bool) {
        self.asks.set_enabled(enabled);
    }

    fn copies_gone(&self, limit: Duration) -> Pending<'_, bool> {
        self.asks.copies_gone(limit)
    }

    fn copies_left(&self) -> u64 {
        self.asks.copies_left()
    }

    fn give_way(&self, wait: Duration) {
        self.asks.give_way(wait);
    }
}

impl Judge for Paid<Arc<dyn Judge>> {
    fn info(&self) -> &'static Info {
        self.asks.info()
    }

    fn decide<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a JudgeAsk<'a>,
    ) -> Pending<'a, Result<Verdict, EngineError>> {
        Box::pin(async move {
            let verdict = self.decide_with_bill(clip, ask).await;
            verdict.map_err(|none| none.error)
        })
    }

    fn decide_with_bill<'a>(
        &'a self,
        clip: &'a Clip,
        ask: &'a JudgeAsk<'a>,
    ) -> Pending<'a, Result<Verdict, NoVerdict>> {
        Box::pin(self.money.decide(&*self.asks, clip, ask))
    }

    fn set_enabled(&self, enabled: bool) {
        self.asks.set_enabled(enabled);
    }

    fn give_way(&self, wait: Duration) {
        self.asks.give_way(wait);
    }
}

#[cfg(test)]
mod tests {
    use madad_engines::registry;

    use super::*;

    /// 3 seconds with an engine at 0.54 US dollars an hour.
    const CLIP: u64 = 450;

    #[test]
    fn what_a_question_did_not_cost_comes_back_and_one_without_a_bill_stays_paid() {
        let money = Money::of(1);
        money.hold(9_000).expect("it fits").settle(1_000);
        assert_eq!(money.used(), 1_000);
        let first = money.hold(9_000).expect("the rest came back");
        assert!(money.hold(1).is_none(), "all of it is set aside");
        drop(first);
        assert_eq!(money.used(), 10_000, "nobody said what it cost");
    }

    #[test]
    fn a_bill_that_is_still_open_is_not_the_end() {
        let money = Money::of(1);
        let judge = money.hold(9_900).expect("it fits");
        assert!(money.hold_for_a_clip(CLIP).is_none());
        assert!(!money.is_used_up(), "most of a judge's price comes back");
        judge.settle(1_000);
        for _ in 0..20 {
            money
                .hold_for_a_clip(CLIP)
                .expect("there is money")
                .settle(CLIP);
        }
        assert_eq!(money.used(), 10_000);
        assert!(!money.is_used_up());
        assert!(money.hold_for_a_clip(CLIP).is_none());
        assert!(money.is_used_up());
    }

    #[test]
    fn a_judge_that_does_not_fit_leaves_the_clips_their_money() {
        let money = Money::of(3);
        assert!(money.hold(34_000).is_none());
        assert!(!money.is_used_up());
        assert!(money.hold_for_a_clip(CLIP).is_some());
    }

    #[test]
    fn a_price_nobody_knows_is_never_paid() {
        let money = Money::of(50);
        assert!(money.hold(0).is_none());
        assert!(money.hold_for_a_clip(0).is_none());
        assert!(!money.is_used_up(), "it says nothing about the money");
    }

    #[test]
    fn a_newer_ticket_gives_no_second_amount() {
        let money = Money::of(50);
        drop(money.hold(500_000));
        assert!(money.hold_for_a_clip(CLIP).is_none());
        money.ticket(Some(50));
        assert!(money.is_used_up(), "the same amount for the same call");
        money.ticket(Some(20));
        assert!(money.is_used_up());
        money.ticket(Some(60));
        assert!(!money.is_used_up(), "ten cents more");
        assert!(money.hold(100_001).is_none());
        drop(money.hold(100_000));
        assert_eq!(money.used(), 600_000);
    }

    #[test]
    fn a_ticket_that_names_no_money_gives_none() {
        for money in [Money::default(), Money::of(0)] {
            money.ticket(None);
            assert!(money.is_used_up() && money.is_little());
            assert!(money.hold(1).is_none());
        }
        let money = Money::of(50);
        money.ticket(None);
        assert!(money.is_used_up());
        assert!(money.hold(1).is_none());
        money.ticket(Some(u64::MAX));
        assert!(!money.is_used_up());
    }

    #[test]
    fn the_last_part_is_for_the_lines_with_a_fact() {
        let money = Money::of(50);
        assert!(!money.is_little());
        drop(money.hold(400_000));
        assert!(!money.is_little());
        drop(money.hold(CLIP));
        assert!(money.is_little() && !money.is_used_up());
    }

    #[test]
    fn a_judge_is_held_at_the_longest_answers_there_can_be() {
        let info = registry::info("gemini-3.8-flash").expect("a judge");
        let ask = JudgeAsk {
            language: "en",
            sentence: "I can pay ___ first.",
            a: "fifteen percent",
            b: "fifty percent",
        };
        let clip = Clip::new(vec![0_i16; 48_000]);
        let answers = info.price.token_cost(0, 2 * u64::from(MAX_OUTPUT_TOKENS));
        let highest = judge_price(info, &clip, &ask);
        assert!(
            (answers + 1..answers + 5_000).contains(&highest),
            "{highest}"
        );
        let engine = registry::info("mai-2.5").expect("an engine");
        assert_eq!(judge_price(engine, &clip, &ask), 0, "no judge");
    }
}
