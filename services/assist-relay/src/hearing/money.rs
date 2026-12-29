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
//!
//! **Money beside it.** On a server for our own trial the look for problems has money of its own (`keeps_cents` in its row,
//! [`crate::checks::used::Row`]): the ticket has both together, and [`Money::keeps`] says how much of it is for everything else. All
//! of that stays there whatever the look spends, and every share of the call is a share of that. So the look makes nobody poorer.
//!
//! **The translator.** A ticket may name money for it beside that of the call (`translator`): then every translation is paid with it
//! and with nothing else, and the call keeps all of its own. It is one sum, and a larger one when both sides speak Arabic and Urdu with
//! each other. The lines tell which languages those are, so each line that is asked for is counted ([`Money::heard_speak`]). Until a side
//! was heard, its language is the one in the ticket ([`Money::ticket_says`]). When no ticket has one and the side says only "yes" and "ok"
//! ([`Money::heard_a_word`]), it is the one that the lines of the others are translated into. A call that was heard in Arabic and Urdu
//! keeps the larger sum. A part is left for the model that stands in for the first one: so that one goes on alone when the first one's
//! money is gone, and our user is told ([`Money::translator_is_over`]). A relay that starts again in the middle of a call may not know the
//! languages: until it does it pays nothing with the larger sum, and says nothing of an end. What is left for the second model stays whole
//! there ([`Money::begins_in_the_middle`]).
//!
//! Every question is counted here too, in the row of its language, engine and job ([`super::numbers`]): so nothing is spent
//! that the server does not hear of.

use std::sync::{Arc, Mutex, MutexGuard, PoisonError};
use std::time::Duration;

use madad_engines::again::{Done, Place};
use madad_engines::engine::Pending;
use madad_engines::judge::{Bill, Choice, MAX_OUTPUT_TOKENS, NoVerdict};
use madad_engines::price::Rate;
use madad_sound::Side;
use madad_engines::{
    Ask, Clip, ClipEngine, EngineError, Heard, Info, Judge, JudgeAsk, Told, Verdict,
};
use tokio::time::Instant;

use super::again::Listeners;
use super::numbers::{End, Job, Numbers, Row, row_of};
use super::ticket::TranslatorCents;
use crate::auth::LEEWAY_SECS;
use crate::time::unix_now;

/// A US cent in millionths of a dollar, in which the engines count.
const CENT: u64 = 10_000;
/// With less than this part of a call's money left, only lines with a fact are heard again.
const LITTLE: u64 = 5;
/// More tokens than the instruction for a judge has without the sentence and the two readings.
const INSTRUCTION: u64 = 1_000;

/// So much of the translator's money is left for the model that goes on alone: it takes about 4 cents for an hour of talk, so this is enough
/// for three hours. And never more than this part of what the call has. Of a rest nobody knows the whole ([`Money::begins_in_the_middle`]).
const FOR_THE_SECOND: (u64, u64) = (12 * CENT, 5);
/// The first model does not come back for less than this part more: a newer ticket brings back a few cents every time.
const A_LOT: u64 = 4;
/// So many lines of a side in a row are in one language, and then it speaks that. One line that was heard wrongly is none.
const SPEAKS: u32 = 2;
/// So much was spent here, about 20 lines of the first model, that a side which has not spoken until then counts as silent.
const HEARD_ENOUGH: u64 = 3 * CENT;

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
    /// So much of it is for everything but the look for problems, which has the rest. `None`: one purse for all of them.
    keeps: Option<u64>,
    /// One question alone is paid with it, and no call ([`Money::of_one_question`]).
    is_alone: bool,
    /// The call went on before this relay knew it ([`Money::begins_in_the_middle`]).
    is_a_rest: bool,
    /// Not even a clip fits any more: the price of the first one that did not.
    short_of: Option<u64>,
    /// The translator's own, when a ticket named some.
    translator: Option<OfTranslator>,
    /// What the server has booked of it, each time with the second of its answer.
    booked: Vec<(i64, u64)>,
    /// What it does not know yet.
    numbers: Numbers,
}

/// For which of the models for the lines the translator's money pays.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Payer {
    /// Another one stands in for it, and is left something.
    First,
    /// The server names no other one. When its money is over, the translation of the captions themselves goes on.
    Alone,
    /// It stands in for the first one, or has a line for itself. It goes on until nothing is left.
    Second,
}

/// The money that only translations are paid with. In each pair the first is for any call, and the second for one between Arabic and Urdu.
#[derive(Debug, Default)]
struct OfTranslator {
    used: u64,
    aside: u64,
    until: [u64; 2],
    most: [u64; 2],
    /// The language of the last lines of each side, and how many of them there are in a row. Our own side is the first.
    spoke: [(Option<Tongue>, u32); 2],
    speaks: [Option<Tongue>; 2],
    /// What the tickets say of each side. What was heard since counts more.
    says: [Option<Tongue>; 2],
    /// This side has said something, and it was too short to know the language.
    said_a_word: [bool; 2],
    /// What the lines of each side are translated into.
    goes_into: [Option<Tongue>; 2],
    /// They were heard to speak Arabic and Urdu with each other, now or once.
    was_between: bool,
    /// The limit at which there was nothing left for the first model.
    over_at: Option<u64>,
    /// The first ticket here names the rest of a sum: the part of the second model stays as large as it was.
    is_a_rest: bool,
    booked: Vec<(i64, u64)>,
    /// Booked so shortly before the newest ticket that nobody knows whether its cents count it.
    not_sure: u64,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Tongue {
    Arabic,
    Urdu,
    Other,
}

impl Tongue {
    fn of(language: &str) -> Self {
        match language.split('-').next() {
            Some("ar") => Tongue::Arabic,
            Some("ur") => Tongue::Urdu,
            _ => Tongue::Other,
        }
    }

    /// Whether the two sides speak Arabic and Urdu with each other.
    fn are_between(sides: [Option<Self>; 2]) -> bool {
        matches!(sides, [Some(Tongue::Arabic), Some(Tongue::Urdu)] | [Some(Tongue::Urdu), Some(Tongue::Arabic)])
    }
}

impl OfTranslator {
    fn limit(&self) -> u64 {
        self.limit_of(self.is_between())
    }

    /// What each side speaks, as far as anybody knows.
    fn tongues(&self) -> [Option<Tongue>; 2] {
        [0, 1].map(|i| self.speaks[i].or(self.says[i]).or(self.goes_into[1 - i].filter(|_| self.said_a_word[i])))
    }

    /// The larger sum is the one of this call.
    fn is_between(&self) -> bool {
        self.was_between || Tongue::are_between(self.tongues())
    }

    fn limit_of(&self, is_between: bool) -> u64 {
        let at = usize::from(is_between);
        self.until[at].min(self.most[at])
    }

    /// The larger sum may be the one of this call: the relay has started again in the middle of it, and too little was said here since.
    fn may_be_between(&self) -> bool {
        let is_known = self.tongues().iter().all(Option::is_some) || self.used.saturating_sub(self.aside) >= HEARD_ENOUGH;
        !self.is_between() && !is_known && self.limit_of(true) > self.limit_of(false)
    }

    fn a_lot(&self) -> u64 {
        self.most[usize::from(self.is_between())] / A_LOT
    }

    fn is_over(&self) -> bool {
        self.over_at.is_some_and(|at| self.limit() <= at.saturating_add(self.a_lot()))
    }

    /// The limit with which the first model ends. When the server was away, it books a lot at once, and a ticket a moment later may count it
    /// already: then the next one can bring the first model back, and until that one comes it only waits. No money is spent on it.
    fn limit_of_its_end(&self) -> u64 {
        let (at, limit) = (usize::from(self.is_between()), self.limit());
        let next = self.until[at].saturating_add(self.not_sure).min(self.most[at]);
        if next > limit.saturating_add(self.a_lot()) { next } else { limit }
    }

    fn ticket(&mut self, given: TranslatorCents, at: i64) {
        let sure = |(booked, _): &&(i64, u64)| *booked < at.saturating_sub(LEEWAY_SECS);
        let paid: u64 = self.booked.iter().filter(sure).map(|(_, cost)| cost).sum();
        self.not_sure = self.booked.iter().map(|(_, cost)| cost).sum::<u64>().saturating_sub(paid);
        for (i, cents) in [given.cents, given.ar_ur.max(given.cents)].into_iter().enumerate() {
            let given = cents.saturating_mul(CENT);
            self.until[i] = given.saturating_add(paid);
            self.most[i] = self.most[i].max(given);
        }
    }

    /// Another language than the ticket before is news: what was heard until now was said in the old one. One without a language is none.
    fn ticket_says(&mut self, languages: [Option<String>; 2]) {
        for (i, language) in languages.into_iter().enumerate() {
            let said = language.map(|language| Tongue::of(&language));
            if said.is_some() && said != self.says[i] {
                (self.says[i], self.speaks[i], self.spoke[i]) = (said, None, (None, 0));
            }
        }
    }

    fn speak(&mut self, side: Side, language: &str) {
        let (i, now) = (usize::from(side == Side::Them), Some(Tongue::of(language)));
        let (last, lines) = self.spoke[i];
        self.spoke[i] = (now, if last == now { lines.saturating_add(1) } else { 1 });
        if self.spoke[i].1 >= SPEAKS {
            self.speaks[i] = now;
        }
        self.was_between |= Tongue::are_between(self.speaks);
    }

    fn take(&mut self, price: u64, payer: Payer) -> bool {
        // Its end is told, so it is one: also for a shorter line that would still fit.
        let ends = payer != Payer::Second;
        if price == 0 || (ends && self.is_over()) {
            return false;
        }
        let (cents, part) = FOR_THE_SECOND;
        let part = if self.is_a_rest { 1 } else { part };
        let of = |limit: u64| limit - if payer == Payer::First { cents.min(limit / part) } else { 0 };
        let fits = self.used.saturating_add(price) <= of(self.limit());
        if fits {
            self.used += price;
            self.aside += price;
        } else if ends && !self.may_be_between() && self.used.saturating_sub(self.aside).saturating_add(price) > of(self.limit_of_its_end()) {
            // Also when all that is set aside comes back.
            self.over_at = Some(self.limit_of_its_end());
        }
        fits
    }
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
        let sure = self.used.saturating_sub(self.aside);
        self.limit().saturating_sub(sure)
    }

    fn is_used_up(&self) -> bool {
        self.limit() == 0 || self.short_of.is_some()
    }

    /// What the call may cost without the money that the look for problems has of its own.
    fn without_the_look(&self) -> u64 {
        self.keeps.map_or(self.most, |keeps| keeps.min(self.most))
    }

    /// So much of the call's money is kept for what matters more than a question that leaves `percent` of it alone.
    fn kept(&self, percent: u64) -> u64 {
        self.without_the_look().saturating_mul(percent) / 100
    }

    /// What the look may have spent in all when everything else keeps `keeps`. A ticket with less than both together takes it from
    /// the look.
    fn for_the_look(&self, keeps: u64) -> u64 {
        self.limit().saturating_sub(if self.is_alone { 0 } else { keeps })
    }

    /// Takes `price` when it fits and `keep` is still there after it. A price nobody knows never does.
    fn take(&mut self, price: u64, keep: u64) -> bool {
        let fits = price > 0 && price <= self.left().saturating_sub(keep);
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
        money.ticket(Some(cents), 0);
        money
    }

    /// What one question may cost that belongs to no call. Nobody else is paid with it, so the look keeps nothing for others.
    pub fn of_one_question(cents: u64) -> Self {
        let money = Money::of(cents);
        money.purse().is_alone = true;
        money
    }

    /// The look for problems has money of its own, says the server, and this much is for everything else, in millionths of a US
    /// dollar. `None`: it says no such thing.
    pub fn keeps(&self, keeps: Option<u64>) {
        self.purse().keeps = keeps;
    }

    /// Said before the first ticket here, when that is not the first one of its call: this relay has started again. The ticket has what is
    /// left, and nobody knows of how much. So the model that goes on alone keeps all that may have been left for it, and a restart takes
    /// none of its hours.
    pub(super) fn begins_in_the_middle(&self) {
        self.purse().is_a_rest = true;
    }

    /// The same ticket names money for the translator. One that names none any more takes nothing away.
    pub fn translator_ticket(&self, given: Option<TranslatorCents>, at: i64) {
        if let Some(given) = given {
            let mut purse = self.purse();
            let is_a_rest = purse.is_a_rest;
            let own = purse.translator.get_or_insert_default();
            own.is_a_rest = is_a_rest;
            own.ticket(given, at);
        }
    }

    /// The same ticket says what our own side and the other one speak. `None`: nobody has said it.
    pub(super) fn ticket_says(&self, languages: [Option<String>; 2]) {
        if let Some(own) = &mut self.purse().translator {
            own.ticket_says(languages);
        }
    }

    /// A line of this side is translated into this language.
    pub(super) fn line_goes_into(&self, side: Side, language: &str) {
        if let Some(own) = &mut self.purse().translator {
            own.goes_into[usize::from(side == Side::Them)] = Some(Tongue::of(language));
        }
    }

    /// Somebody on this side said so little that it tells no language.
    pub(super) fn heard_a_word(&self, side: Side) {
        if let Some(own) = &mut self.purse().translator {
            own.said_a_word[usize::from(side == Side::Them)] = true;
        }
    }

    /// Somebody on this side said a line in this language, which is asked for now.
    pub(super) fn heard_speak(&self, side: Side, language: &str) {
        if let Some(own) = &mut self.purse().translator {
            own.speak(side, language);
        }
    }

    /// Sets the highest price of a translation aside: of the translator's money, or of the call's when it has none.
    pub fn hold_translation(&self, row: Row, price: u64, payer: Payer) -> Option<Held> {
        let fits = self.purse().translator.as_mut().map(|own| own.take(price, payer));
        let Some(fits) = fits else { return self.hold(row, price) };
        fits.then(|| {
            let mut held = self.held(row, price);
            held.is_of_translator = true;
            held
        })
    }

    /// What the translator has spent or set aside of its own money. `None`: it has none.
    pub fn used_by_translator(&self) -> Option<u64> {
        self.purse().translator.as_ref().map(|own| own.used)
    }

    /// The first model for the lines has no money any more, and a simpler one goes on. It can come back: when both sides speak Arabic and
    /// Urdu after all.
    pub(super) fn translator_is_over(&self) -> bool {
        self.purse().translator.as_ref().is_some_and(OfTranslator::is_over)
    }

    fn purse(&self) -> MutexGuard<'_, Purse> {
        // A panic while holding the lock leaves plain numbers behind; carry on with them.
        self.0.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// A ticket counts from now on, which the server gave out in the second `at`. One that names no money gives none.
    ///
    /// Its cents are what the person has left without what the server had booked by then. So that much of this call is paid
    /// already, and they are for the rest. What the relay is not sure of counts as not booked: that is never too much.
    pub(crate) fn ticket(&self, cents: Option<u64>, at: i64) {
        let given = cents.unwrap_or(0).saturating_mul(CENT);
        let mut purse = self.purse();
        let sure = |(booked, _): &&(i64, u64)| *booked < at.saturating_sub(LEEWAY_SECS);
        let paid: u64 = purse.booked.iter().filter(sure).map(|(_, cost)| cost).sum();
        purse.until = given.saturating_add(paid);
        purse.most = purse.most.max(given);
        // A call whose money is gone stays so until the clip that did not fit would fit, not until the next ticket of ten
        // minutes. The ticket before may have given less than this one and brought nothing.
        let left = purse.with_aside();
        purse.short_of = purse.short_of.filter(|price| *price > left);
    }

    /// What is spent or set aside, in millionths of a US dollar.
    pub fn used(&self) -> u64 {
        self.purse().used
    }

    /// The call has cost something, whichever money paid for it: who forgets that gives the same money a second time.
    pub(super) fn has_spent(&self) -> bool {
        let purse = self.purse();
        purse.used > 0 || purse.translator.as_ref().is_some_and(|own| own.used > 0)
    }

    /// No clip leaves any more, until a ticket brings more.
    pub fn is_used_up(&self) -> bool {
        self.purse().is_used_up()
    }

    /// What is left goes to the lines with a fact. Most of what is set aside comes back, and a line that is sent away now does
    /// not.
    pub(super) fn is_little(&self) -> bool {
        let purse = self.purse();
        purse.is_used_up() || purse.with_aside() < purse.without_the_look() / LITTLE
    }

    /// Sets the highest `price` of a question aside, in millionths of a US dollar; it counts in `row`. `None`: it does not fit,
    /// or nobody knows the price (0), and it must not leave.
    pub fn hold(&self, row: Row, price: u64) -> Option<Held> {
        self.hold_and_keep(row, price, 0)
    }

    /// The same for a question that ends before others do: `percent` of what the call may cost has to be left after it.
    pub fn hold_and_keep(&self, row: Row, price: u64, percent: u64) -> Option<Held> {
        let mut purse = self.purse();
        let keep = purse.kept(percent);
        let fits = purse.take(price, keep);
        drop(purse);
        fits.then(|| self.held(row, price))
    }

    /// The same for a look that has money of its own: `own` is what it has spent or set aside before, and `keeps` what is for
    /// everything else ([`Money::keeps`]). It never takes a cent of that.
    pub fn hold_of_its_own(&self, row: Row, price: u64, own: u64, keeps: u64) -> Option<Held> {
        let mut purse = self.purse();
        let fits = own.saturating_add(price) <= purse.for_the_look(keeps) && purse.take(price, 0);
        drop(purse);
        fits.then(|| self.held(row, price))
    }

    /// The same for a clip. The first one that would not fit even if all that is set aside came back is the end: a clip is the
    /// cheapest thing there is to buy.
    fn hold_for_a_clip(&self, row: Row, price: u64) -> Option<Held> {
        let mut purse = self.purse();
        if purse.is_used_up() {
            return None;
        }
        let fits = purse.take(price, 0);
        purse.short_of = (!fits && price > purse.with_aside()).then_some(price);
        drop(purse);
        fits.then(|| self.held(row, price))
    }

    fn held(&self, row: Row, price: u64) -> Held {
        Held {
            money: self.clone(),
            price,
            cost: price,
            row,
            since: Instant::now(),
            end: End::None("other"),
            sound_ms: 0,
            is_unused: false,
            is_of_translator: false,
        }
    }

    /// Whether `price` could still fit when everything that is set aside comes back.
    pub fn could_pay(&self, price: u64) -> bool {
        self.could_pay_and_keep(price, 0)
    }

    /// The same for a question of [`Money::hold_and_keep`].
    pub fn could_pay_and_keep(&self, price: u64, percent: u64) -> bool {
        let purse = self.purse();
        price > 0 && price <= purse.with_aside().saturating_sub(purse.kept(percent))
    }

    /// The same for a look of [`Money::hold_of_its_own`]: `own` is what it has paid, without what is set aside.
    pub fn could_pay_of_its_own(&self, price: u64, own: u64, keeps: u64) -> bool {
        let purse = self.purse();
        price > 0 && own.saturating_add(price) <= purse.for_the_look(keeps) && price <= purse.with_aside()
    }

    /// An engine hears a clip, when there is money for it. Without, nothing is sent, and the answer is that of an engine that
    /// is switched off: it says nothing about the company.
    pub async fn hear(
        &self,
        job: Job,
        engine: &dyn ClipEngine,
        clip: &Clip,
        ask: &Ask<'_>,
    ) -> Told {
        let info = engine.info();
        let names = ask.terms.len().min(info.terms.max_terms);
        let price = info.price.sound_cost(clip.ms(), names);
        let row = Row {
            language: row_of(ask.language, ask.english_inside),
            engine: info.id,
            job,
        };
        let Some(held) = self.hold_for_a_clip(row, price) else {
            return Told {
                sent: false,
                answer: Err(EngineError::Off),
            };
        };
        let held = held.with_sound(clip.ms());
        let told = engine.hear_and_tell(clip, ask).await;
        match &told.answer {
            Ok(heard) => held.answered(heard.cost_micro_usd),
            Err(error) if told.sent => held.failed(error.name(), price),
            Err(error) => held.with_sound(0).failed(error.name(), 0),
        }
        told
    }

    /// The same for a judge, which costs about ten times as much: without the money for it, a clip may still fit.
    async fn decide(
        &self,
        language: &'static str,
        judge: &dyn Judge,
        clip: &Clip,
        ask: &JudgeAsk<'_>,
    ) -> Result<Verdict, NoVerdict> {
        let price = judge_price(judge.info(), clip, ask);
        let row = Row {
            language,
            engine: judge.info().id,
            job: Job::Judge,
        };
        let held = self.hold(row, price).ok_or(NoVerdict {
            error: EngineError::Off,
            bill: Bill::Nothing,
        })?;
        let held = held.with_sound(clip.ms());
        let verdict = judge.decide_with_bill(clip, ask).await;
        match &verdict {
            Ok(verdict) if verdict.choice == Choice::CannotTell => {
                held.failed("cannot_tell", verdict.cost_micro_usd);
            }
            Ok(verdict) => held.answered(verdict.cost_micro_usd),
            Err(NoVerdict { error, bill }) => match bill {
                Bill::Nothing => held.with_sound(0).failed(error.name(), 0),
                Bill::AtLeast(known) => held.failed(error.name(), price.max(*known)),
            },
        }
        verdict
    }

    /// A second ear heard a line with so many facts in it ([`Numbers::heard`]).
    pub(super) fn heard(
        &self,
        language: &'static str,
        ear1: Option<&'static str>,
        ear2: &'static str,
        facts: u64,
    ) {
        let mut purse = self.purse();
        purse.numbers.heard(language, ear1, ear2, facts, unix_now());
    }

    /// One of them was listened to again ([`Numbers::looped`]).
    pub(super) fn looped(&self, place: &Place, done: &Done) {
        self.purse().numbers.looped(place, done);
    }

    /// What the server does not know yet of the call with this id, with the number of the part ([`Numbers::part`]).
    pub(super) fn part(&self, call: &str, now: i64, is_over: bool) -> Option<(u32, Vec<u8>)> {
        self.purse().numbers.part(call, now, is_over)
    }

    /// The server has booked this part.
    pub(super) fn booked(&self, number: u32, now: i64) {
        let mut purse = self.purse();
        let (mut cost, translations) = purse.numbers.answered(number);
        match &mut purse.translator {
            Some(own) if translations > 0 => own.booked.push((now, translations)),
            Some(_) => {}
            None => cost += translations,
        }
        if cost > 0 {
            purse.booked.push((now, cost));
        }
    }

    /// The server does not take this part as it is ([`Numbers::refused`]). The money that is lost for good.
    pub(super) fn refused(&self, number: u32) -> u64 {
        self.purse().numbers.refused(number)
    }

    /// The server does not know the call any more. The money of this part, which nobody books.
    pub(super) fn gone(&self, number: u32) -> u64 {
        let (cost, translations) = self.purse().numbers.answered(number);
        cost + translations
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

/// Money that is set aside for one question. Dropped before its end is known, all of it is spent.
#[derive(Debug)]
#[must_use = "without an end all of it is spent"]
pub struct Held {
    money: Money,
    price: u64,
    cost: u64,
    row: Row,
    since: Instant,
    end: End,
    sound_ms: u64,
    is_unused: bool,
    /// Paid with the translator's own money.
    is_of_translator: bool,
}

impl Held {
    /// The question leaves now, some time after its money was set aside.
    pub fn sent(mut self) -> Self {
        self.since = Instant::now();
        self
    }

    /// It never left: all of it comes back, and it counts nowhere.
    pub fn unused(mut self) {
        self.is_unused = true;
        self.cost = 0;
    }

    /// So much sound goes with it.
    pub fn with_sound(mut self, sound_ms: u64) -> Self {
        self.sound_ms = sound_ms;
        self
    }

    /// There is an answer, and this is its bill in millionths of a US dollar: the rest comes back.
    pub fn answered(mut self, cost: u64) {
        let ms = self.since.elapsed().as_millis();
        self.end = End::Answer(u64::try_from(ms).unwrap_or(u64::MAX));
        self.cost = cost;
    }

    /// There is none. `why`: one word for it ([`EngineError::name`]).
    pub fn failed(mut self, why: &'static str, cost: u64) {
        self.end = End::None(why);
        self.cost = cost;
    }
}

impl Drop for Held {
    fn drop(&mut self) {
        let mut purse = self.money.purse();
        let Purse { used, aside, translator, .. } = &mut *purse;
        let (used, aside) = match translator {
            Some(own) if self.is_of_translator => (&mut own.used, &mut own.aside),
            _ => (used, aside),
        };
        *aside = aside.saturating_sub(self.price);
        *used = used.saturating_sub(self.price).saturating_add(self.cost);
        if !self.is_unused {
            purse
                .numbers
                .tried(self.row, self.end, self.sound_ms, self.cost);
        }
    }
}

impl Listeners {
    /// The same engines and judges, each paid from the money of this call before anything leaves.
    pub(super) fn paid_by(self, money: &Money) -> Self {
        fn paid<T>(asks: T, money: &Money, language: &'static str) -> Arc<Paid<T>> {
            let money = money.clone();
            Arc::new(Paid {
                asks,
                money,
                language,
            })
        }
        let language = self.language;
        Listeners {
            engines: (self.engines.into_iter())
                .map(|engine| -> Arc<dyn ClipEngine> { paid(engine, money, language) })
                .collect(),
            judges: (self.judges.into_iter())
                .map(|judge| -> Arc<dyn Judge> { paid(judge, money, language) })
                .collect(),
            money: money.clone(),
            ..self
        }
    }
}

/// An engine or a judge that asks the call's money first.
#[derive(Debug)]
struct Paid<T> {
    asks: T,
    money: Money,
    /// The row of the line's language: a judge is not told whether English stands in it.
    language: &'static str,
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
        Box::pin(self.money.hear(Job::Again, &*self.asks, clip, ask))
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
        Box::pin(self.money.decide(self.language, &*self.asks, clip, ask))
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
    use std::collections::BTreeMap;

    use madad_engines::registry;
    use serde_json::{Value, json};
    use tokio::time::advance;

    use super::*;
    use crate::checks::used::{
        Asker, Asks, Books, COMPANY, CostLine, Costs, Door, Kind, Kinds, Question, Row as AskRow,
        WhyNot,
    };
    use crate::config::{RelayConfig, Shared};
    use crate::hearing::room::{Rooms, Share};
    use crate::provider::Usage;

    /// 3 seconds with an engine at 0.54 US dollars an hour.
    const CLIP: u64 = 450;
    const ROW: Row = Row {
        language: "en",
        engine: "mai-2.5",
        job: Job::Ear2,
    };

    #[test]
    fn what_a_question_did_not_cost_comes_back_and_one_without_a_bill_stays_paid() {
        let money = Money::of(1);
        money.hold(ROW, 9_000).expect("it fits").answered(1_000);
        assert_eq!(money.used(), 1_000);
        let first = money.hold(ROW, 9_000).expect("the rest came back");
        assert!(money.hold(ROW, 1).is_none(), "all of it is set aside");
        drop(first);
        assert_eq!(money.used(), 10_000, "nobody said what it cost");
    }

    #[test]
    fn a_bill_that_is_still_open_is_not_the_end() {
        let money = Money::of(1);
        let judge = money.hold(ROW, 9_900).expect("it fits");
        assert!(money.hold_for_a_clip(ROW, CLIP).is_none());
        assert!(!money.is_used_up(), "most of a judge's price comes back");
        judge.answered(1_000);
        for _ in 0..20 {
            money
                .hold_for_a_clip(ROW, CLIP)
                .expect("there is money")
                .answered(CLIP);
        }
        assert_eq!(money.used(), 10_000);
        assert!(!money.is_used_up());
        assert!(money.hold_for_a_clip(ROW, CLIP).is_none());
        assert!(money.is_used_up());
    }

    #[test]
    fn a_judge_that_does_not_fit_leaves_the_clips_their_money() {
        let money = Money::of(3);
        assert!(money.hold(ROW, 34_000).is_none());
        assert!(!money.is_used_up());
        assert!(money.hold_for_a_clip(ROW, CLIP).is_some());
    }

    #[test]
    fn a_question_to_a_model_is_in_the_numbers_for_the_server_under_its_job() {
        let money = Money::of(5);
        for job in [Job::Checks, Job::Answers, Job::Missed] {
            let row = Row {
                engine: "claude-haiku-5-5",
                job,
                ..ROW
            };
            let hold = || money.hold(row, 900).expect("it fits").sent();
            hold().answered(400);
            hold().failed("timeout", 500);
        }
        let part = money.purse().numbers.part("c-1", 1_000, true);
        let body: serde_json::Value = serde_json::from_slice(&part.expect("rows").1).unwrap();
        let rows = body["rows"].as_array().unwrap();
        let told = rows.iter().map(|row| {
            assert_eq!(row["engine"], "claude-haiku-5-5");
            assert_eq!((&row["tries"], &row["no_timeout"]), (&2.into(), &1.into()));
            assert_eq!(row["cost_micro_usd"], 900);
            row["job"].as_str().unwrap()
        });
        assert_eq!(told.collect::<Vec<_>>(), ["checks", "answers", "missed"]);
        assert_eq!(money.used(), 2_700);
    }

    #[test]
    fn a_question_that_never_left_costs_nothing_and_counts_nowhere() {
        let money = Money::of(1);
        money.hold(ROW, 9_000).expect("it fits").unused();
        assert_eq!(money.used(), 0);
        assert!(money.purse().numbers.part("c-1", 1_000, true).is_none());
        assert!(money.could_pay(10_000) && !money.could_pay(10_001) && !money.could_pay(0));
        let first = money.hold(ROW, 9_000).expect("it fits");
        assert!(money.could_pay(10_000), "it may all come back");
        first.sent().answered(9_000);
        assert!(!money.could_pay(1_001));
    }

    /// The owner's own trial: 1,000 cents for the call, and 600 of its own for the look.
    #[test]
    fn a_look_with_money_of_its_own_leaves_everybody_else_what_they_have_without_it() {
        let (call, look) = (1_000 * CENT, 600 * CENT);
        let shares = |money: &Money| [money.is_little(), money.could_pay_and_keep(CENT, 40), money.could_pay_and_keep(CENT, 25), money.could_pay(CENT)];
        for others in (0..=1_000).step_by(50) {
            let without = Money::of(1_000);
            let with = Money::of(1_600);
            with.keeps(Some(call));
            // The look spends all it can, one question after the other, and has 600 for it however much the others spent before.
            for money in [&without, &with] {
                if others > 0 {
                    money.hold(ROW, others * CENT).expect("it fits").answered(others * CENT);
                }
            }
            let mut own = 0;
            while let Some(held) = with.hold_of_its_own(ROW, 7 * CENT, own, call) {
                held.answered(5 * CENT);
                own += 5 * CENT;
            }
            assert!(own <= look && own + 7 * CENT > look, "{others}: {own}");
            assert!(!with.could_pay_of_its_own(7 * CENT, own, call));
            // Now the others can do what they could do without a look: not a cent less.
            assert!(with.purse().left() >= without.purse().left(), "{others}");
            let (has, had) = (shares(&with), shares(&without));
            assert!(!has[0] || had[0], "{others}: the second ear hears less for it");
            assert!(has[1..].iter().zip(&had[1..]).all(|(has, had)| *has || !had), "{others}: {has:?}, without a look {had:?}");
        }
    }

    #[test]
    fn two_looks_in_the_same_second_have_the_money_of_one() {
        let money = Money::of(1_600);
        let (price, keeps) = (350 * CENT, 1_000 * CENT);
        let first = money.hold_of_its_own(ROW, price, 0, keeps).expect("it fits");
        // The first one has no answer yet: what it may cost is set aside. It can come back, so this is not the end of the look.
        assert!(money.hold_of_its_own(ROW, price, price, keeps).is_none());
        assert!(money.could_pay_of_its_own(price, 0, keeps));
        first.answered(10 * CENT);
        assert!(money.hold_of_its_own(ROW, price, 10 * CENT, keeps).is_some());
    }

    /// The internet was away, or ten minutes are over: the new ticket has what is left of both together.
    #[test]
    fn a_new_ticket_gives_the_look_its_money_only_once() {
        let money = Money::of(1_600);
        let keeps = 1_000 * CENT;
        money.hold_of_its_own(ROW, 600 * CENT, 0, keeps).expect("it fits").answered(600 * CENT);
        let look_is_over_and_the_others_have_theirs = |when: &str| {
            assert!(!money.could_pay_of_its_own(CENT, 600 * CENT, keeps), "{when}");
            assert!(money.could_pay(1_000 * CENT), "{when}");
            assert!(!money.could_pay(1_000 * CENT + 1), "{when}");
        };
        money.ticket(Some(1_600), 1_000);
        look_is_over_and_the_others_have_theirs("the server has not booked it yet");
        let (number, _) = money.part("c-1", 1_010, false).expect("there is something");
        money.booked(number, 1_010);
        money.ticket(Some(1_000), 1_010 + LEEWAY_SECS + 1);
        look_is_over_and_the_others_have_theirs("the server has booked it");
    }

    #[test]
    fn a_ticket_with_less_than_both_together_takes_it_from_the_look() {
        // The person's month is nearly over.
        for (cents, for_the_look) in [(1_600, 600), (1_300, 300), (1_000, 0), (400, 0), (0, 0)] {
            let money = Money::of(cents);
            let price = CENT;
            assert_eq!(money.could_pay_of_its_own(price, 0, 1_000 * CENT), for_the_look > 0, "{cents}");
            assert_eq!(money.could_pay_of_its_own(for_the_look * CENT, 0, 1_000 * CENT), for_the_look > 0, "{cents}");
            assert!(money.hold_of_its_own(ROW, for_the_look * CENT + 1, 0, 1_000 * CENT).is_none(), "{cents}");
        }
        // One question alone, before any call: nobody else is there to keep it for.
        assert!(Money::of_one_question(3).could_pay_of_its_own(3 * CENT, 0, 1_000 * CENT));
        assert!(!Money::of_one_question(3).could_pay_of_its_own(3 * CENT + 1, 0, 1_000 * CENT));
    }

    #[test]
    fn a_price_nobody_knows_is_never_paid() {
        let money = Money::of(50);
        assert!(money.hold(ROW, 0).is_none());
        assert!(money.hold_for_a_clip(ROW, 0).is_none());
        assert!(!money.is_used_up(), "it says nothing about the money");
    }

    #[test]
    fn a_newer_ticket_gives_no_second_amount() {
        let money = Money::of(50);
        drop(money.hold(ROW, 500_000));
        assert!(money.hold_for_a_clip(ROW, CLIP).is_none());
        money.ticket(Some(50), 0);
        assert!(money.is_used_up(), "the same amount for the same call");
        money.ticket(Some(20), 0);
        assert!(money.is_used_up());
        money.ticket(Some(60), 0);
        assert!(!money.is_used_up(), "ten cents more");
        assert!(money.hold(ROW, 100_001).is_none());
        drop(money.hold(ROW, 100_000));
        assert_eq!(money.used(), 600_000);
    }

    #[test]
    fn the_same_money_again_after_a_ticket_with_less_is_not_more() {
        let money = Money::of(50);
        drop(money.hold(ROW, 500_000));
        assert!(money.hold_for_a_clip(ROW, CLIP).is_none());
        for (cents, is_used_up) in [(5, true), (50, true), (0, true), (50, true), (51, false)] {
            money.ticket(Some(cents), 0);
            assert_eq!(money.is_used_up(), is_used_up, "{cents}");
        }

        // The server has booked 48 of the 50, and of the last eight the relay is not sure yet.
        let money = Money::of(50);
        drop(money.hold(ROW, 500_000));
        assert!(money.hold_for_a_clip(ROW, CLIP).is_none());
        money.purse().booked = vec![(1_000, 400_000), (1_060, 80_000)];
        for at in [1_060 + LEEWAY_SECS, 1_061 + LEEWAY_SECS] {
            money.ticket(Some(2), at);
            assert!(money.is_used_up(), "{at}");
        }

        // Less than what is spent is nothing, however much is set aside.
        let money = Money::of(50);
        money.hold(ROW, 300_000).expect("it fits").answered(300_000);
        let judge = money.hold(ROW, 100_000).expect("it fits");
        money.ticket(Some(20), 0);
        assert!(!money.could_pay(1));
        drop(judge);
    }

    /// The person's month is nearly over: a newer ticket names only what is left after the part that is booked.
    #[test]
    fn what_the_server_has_booked_is_not_taken_off_twice() {
        let spent = |is_booked_at: Option<i64>, next_ticket_at: i64| {
            let money = Money::of(50);
            money.hold(ROW, 300_000).expect("it fits").answered(300_000);
            let (number, _) = money.part("c-1", 1_000, false).expect("there is something");
            if let Some(at) = is_booked_at {
                money.booked(number, at);
            }
            money.ticket(Some(20), next_ticket_at);
            money
        };
        let booked = spent(Some(1_000), 1_000 + LEEWAY_SECS + 1);
        assert!(!booked.is_used_up());
        assert!(booked.hold(ROW, 200_001).is_none());
        assert!(booked.hold(ROW, 200_000).is_some(), "all 20 cents");
        for not_sure in [spent(None, 5_000), spent(Some(1_000), 1_000 + LEEWAY_SECS)] {
            assert!(not_sure.hold(ROW, 1).is_none(), "30 of 20 are gone");
        }

        // However much is booked, the call never costs more than its highest ticket gave.
        let money = spent(Some(1_000), 5_000);
        money.ticket(Some(50), 5_000);
        assert!(money.hold(ROW, 200_001).is_none());
        assert!(money.hold(ROW, 200_000).is_some());
    }

    #[test]
    fn a_part_the_server_never_takes_pays_nothing() {
        let money = Money::of(50);
        money.hold(ROW, 300_000).expect("it fits").answered(300_000);
        let (number, _) = money.part("c-1", 1_000, false).expect("there is something");
        assert_eq!(money.gone(number), 300_000);
        assert!(money.part("c-1", 2_000, true).is_none(), "it is given up");
        money.ticket(Some(20), 5_000);
        assert!(money.hold(ROW, 1).is_none());
        assert_eq!(money.used(), 300_000);
    }

    const LINE: Row = Row {
        language: "ur",
        engine: "claude-sonnet-5-6",
        job: Job::Translation,
    };

    fn with_translator(cents: u64, ar_ur: u64) -> Money {
        let money = Money::of(150);
        money.translator_ticket(Some(TranslatorCents { cents, ar_ur }), 0);
        money
    }

    fn they_speak(money: &Money, me: &str, them: &str) {
        for _ in 0..SPEAKS {
            money.heard_speak(Side::Me, me);
            money.heard_speak(Side::Them, them);
        }
    }

    /// Spends all that the first model may have, a cent for each line, and says how many cents that were.
    fn all_of_the_first(money: &Money) -> u64 {
        let before = money.used_by_translator().expect("a purse");
        while let Some(held) = money.hold_translation(LINE, CENT, Payer::First) {
            held.answered(CENT);
        }
        (money.used_by_translator().expect("a purse") - before) / CENT
    }

    #[test]
    fn the_translator_spends_its_own_money_and_the_second_ear_keeps_all_of_the_calls() {
        let money = with_translator(60, 120);
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (48, true));
        // The other one goes on alone with what is left for it: three hours of talk.
        let mut second = 0;
        while let Some(held) = money.hold_translation(LINE, CENT, Payer::Second) {
            held.answered(CENT);
            second += 1;
        }
        assert_eq!((second, money.used_by_translator(), money.used()), (12, Some(60 * CENT), 0));
        money.hold(ROW, 150 * CENT).expect("all of the call's money").answered(150 * CENT);
        assert!(money.hold_for_a_clip(ROW, CLIP).is_none() && money.is_used_up());

        // And the other way round: the call has nothing left, and every line is translated.
        let money = with_translator(60, 120);
        money.hold(ROW, 150 * CENT).expect("all of the call's money").answered(150 * CENT);
        assert!(money.hold(ROW, 1).is_none());
        assert_eq!(all_of_the_first(&money), 48);
    }

    #[test]
    fn arabic_with_urdu_has_the_larger_sum_and_keeps_it() {
        let money = with_translator(60, 120);
        they_speak(&money, "ar-SA", "ur");
        assert_eq!(all_of_the_first(&money), 108);

        // It began in English, and the first model was used up already. Then there is more for it.
        let money = with_translator(60, 120);
        they_speak(&money, "en", "ar");
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (48, true));
        they_speak(&money, "ur", "ar");
        assert!(!money.translator_is_over());
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (60, true));

        // English comes into a call that had the larger sum: it is not smaller for that.
        let money = with_translator(60, 120);
        they_speak(&money, "ur", "ar");
        they_speak(&money, "en", "en");
        assert_eq!(all_of_the_first(&money), 108);

        // A larger sum below the other one is none.
        let money = with_translator(60, 10);
        they_speak(&money, "ur", "ar");
        assert_eq!(all_of_the_first(&money), 48);
    }

    /// The server names one model alone as long as nobody may stand in for it. Then nothing is kept back, and its end is told all the same.
    #[test]
    fn a_model_that_is_named_alone_has_all_of_the_money_and_then_it_is_over() {
        let money = with_translator(60, 120);
        for spent in 0..60 {
            assert!(!money.translator_is_over(), "{spent}");
            money.hold_translation(LINE, CENT, Payer::Alone).expect("all 60 are for it").answered(CENT);
        }
        assert!(money.hold_translation(LINE, CENT, Payer::Alone).is_none() && money.translator_is_over());

        // A question that is too dear ends it, and no shorter one brings it back: our user was told that a simpler one goes on.
        let money = with_translator(60, 120);
        money.hold_translation(LINE, 59 * CENT, Payer::Alone).expect("it fits").answered(59 * CENT);
        assert!(money.hold_translation(LINE, 2 * CENT, Payer::Alone).is_none() && money.translator_is_over());
        assert!(money.hold_translation(LINE, CENT / 2, Payer::Alone).is_none());
    }

    /// The relay starts again in the middle of a call. It hears of the call for the first time, and the ticket has what is left of both sums.
    #[test]
    fn after_a_restart_nothing_is_over_before_the_languages_of_both_sides_are_known() {
        let is_told = |money: &Money| {
            assert!(money.hold_translation(LINE, CENT, Payer::First).is_none());
            money.translator_is_over()
        };
        // 70 of 120 cents were spent between Arabic and Urdu, so nothing is left of the 60 for a call with English.
        let money = with_translator(0, 50);
        for _ in 0..30 {
            assert!(!is_told(&money));
            money.heard_speak(Side::Them, "ar");
        }
        they_speak(&money, "ur", "ar");
        assert!(!money.translator_is_over());
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (40, true));

        // 57 were spent, and it ends before both sides have said two lines.
        let money = with_translator(3, 63);
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (2, false));
        they_speak(&money, "ur", "ar");
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (49, true));

        // All 60 of a call with English: it is over as soon as that is known. No line was paid with the larger sum until then.
        let money = with_translator(0, 60);
        assert!(!is_told(&money));
        they_speak(&money, "en", "ar");
        assert!(is_told(&money) && money.used_by_translator() == Some(0));

        // All 120, or the month has nothing left: there is no larger sum to wait for.
        assert!(is_told(&with_translator(0, 0)));
    }

    /// The languages of both sides as a ticket names them.
    fn says(me: &str, them: &str) -> [Option<String>; 2] {
        [me, them].map(|lang| (!lang.is_empty()).then(|| lang.to_owned()))
    }

    /// Somebody who says only "yes" and "ok" is never heard to speak a language, so no ticket names it either.
    #[test]
    fn who_says_only_a_word_speaks_what_the_lines_of_the_others_are_translated_into() {
        let talk = |money: &Money, them: &str, to: &str| {
            for _ in 0..3 {
                money.line_goes_into(Side::Them, to);
                money.heard_speak(Side::Them, them);
                money.line_goes_into(Side::Me, them);
                money.heard_a_word(Side::Me);
            }
        };
        for (them, to, all) in [("ar", "ur", 108), ("ur", "ar", 108), ("ar-SA", "ur-PK", 108), ("ar", "en", 48), ("en", "ur", 48), ("ar", "ar", 48)] {
            let money = with_translator(60, 120);
            talk(&money, them, to);
            assert_eq!((all_of_the_first(&money), money.translator_is_over()), (all, true), "{them} {to}");
        }

        // A side that says nothing at all is not known.
        let money = with_translator(60, 120);
        for _ in 0..30 {
            money.line_goes_into(Side::Them, "ur");
            money.heard_speak(Side::Them, "ar");
        }
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (48, true));

        // They speak after all, and it is English: this is a call with English, and 70 cents are more than it has.
        let money = with_translator(60, 120);
        talk(&money, "ar", "ur");
        spend(&money, 70);
        assert!(!money.translator_is_over());
        for _ in 0..SPEAKS {
            money.heard_speak(Side::Me, "en");
        }
        money.heard_a_word(Side::Me);
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (0, true));

        // And when it is Urdu it stays the call it was, whatever comes after.
        let money = with_translator(60, 120);
        talk(&money, "ar", "ur");
        they_speak(&money, "ur", "ar");
        they_speak(&money, "en", "en");
        assert_eq!(all_of_the_first(&money), 108);
    }

    #[test]
    fn the_languages_of_the_ticket_count_until_the_lines_say_something_else() {
        for (me, them, all) in [("ur", "ar-SA", 108), ("ar", "ur-Latn", 108), ("en", "ar", 48), ("ur", "", 48), ("", "ar", 48), ("ur", "ur", 48)] {
            let money = with_translator(60, 120);
            money.ticket_says(says(me, them));
            assert_eq!((all_of_the_first(&money), money.translator_is_over()), (all, true), "{me} {them}");
        }

        // The call was set to Arabic, and they speak English.
        let money = with_translator(60, 120);
        money.ticket_says(says("ur", "ar"));
        they_speak(&money, "ur", "en");
        // The next ticket says the same again: that is no news.
        money.ticket_says(says("ur", "ar"));
        assert_eq!(all_of_the_first(&money), 48);

        // English until now, and our user picks Urdu for themselves: the next line counts, not only the third one.
        let money = with_translator(60, 120);
        money.ticket_says(says("en", "ar"));
        they_speak(&money, "en", "ar");
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (48, true));
        money.ticket_says(says("ur", "ar"));
        assert!(!money.translator_is_over());
        // For a moment nobody hears which language it is. That takes nothing away.
        money.ticket_says(says("", "ar"));
        assert_eq!((48 + all_of_the_first(&money), money.translator_is_over()), (108, true));
    }

    /// The relay starts again, and its first ticket says who speaks what: the end is told at once, and the larger sum is there at once.
    #[test]
    fn after_a_restart_the_ticket_says_which_sum_it_is() {
        for (them, given, had) in [("ar", (0, 50), (40, true)), ("en", (0, 50), (0, true)), ("ar", (0, 0), (0, true)), ("en", (20, 80), (16, true))] {
            let money = with_translator(given.0, given.1);
            money.ticket_says(says("ur", them));
            assert_eq!((all_of_the_first(&money), money.translator_is_over()), had, "{them} {given:?}");
        }
    }

    /// The first model has its end behind it, or soon: the rest is not split once more, and the one that goes on alone has as long as without
    /// the restart. However often the relay starts again.
    #[test]
    fn after_a_restart_the_second_model_keeps_all_that_was_left_for_it() {
        let all_of_the_second = |money: &Money| {
            let mut cents = 0;
            while let Some(held) = money.hold_translation(LINE, CENT, Payer::Second) {
                held.answered(CENT);
                cents += 1;
            }
            cents
        };
        for (left, first, second) in [(60, 48, 12), (30, 18, 12), (12, 0, 12), (5, 0, 5), (0, 0, 0)] {
            for (them, given) in [("en", (left, left + 60)), ("ar", (0, left))] {
                let money = Money::of(150);
                money.begins_in_the_middle();
                money.translator_ticket(Some(TranslatorCents { cents: given.0, ar_ur: given.1 }), 0);
                money.ticket_says(says("ur", them));
                assert_eq!((all_of_the_first(&money), money.translator_is_over(), all_of_the_second(&money)), (first, true, second), "{them} {left}");
            }
        }
    }

    /// A line of the first model for each of these cents.
    fn spend(money: &Money, cents: u64) {
        for _ in 0..cents {
            money.hold_translation(LINE, CENT, Payer::First).expect("it fits").answered(CENT);
        }
    }

    /// The server books in the second `at` what it does not know yet.
    fn book(money: &Money, at: i64) {
        let (number, _) = money.part("c-1", at, false).expect("there is something");
        money.booked(number, at);
    }

    /// One more ticket for the same call, as after a change of its languages. The server names what is left of 60 and of 120 cents after
    /// what it has booked.
    fn one_more_ticket(money: &Money, booked: u64, at: i64) {
        let left = |of: u64| of.saturating_sub(booked);
        money.translator_ticket(Some(TranslatorCents { cents: left(60), ar_ur: left(120) }), at);
    }

    #[test]
    fn a_ticket_in_the_middle_of_a_call_has_what_is_left_and_counts_no_cent_twice() {
        for (me, all) in [("en", 48), ("ur", 108)] {
            let money = with_translator(60, 120);
            they_speak(&money, me, "ar");
            let mut at = 1_000;
            for booked in [10, 20, 30] {
                spend(&money, 10);
                // The server knows nothing of these ten yet.
                one_more_ticket(&money, booked - 10, at);
                book(&money, at);
                at += 600;
                // The languages change twice in two seconds.
                one_more_ticket(&money, booked, at);
                one_more_ticket(&money, booked, at + 1);
                assert!(!money.translator_is_over(), "{me} {booked}");
            }
            assert_eq!((30 + all_of_the_first(&money), money.translator_is_over()), (all, true), "{me}");
        }
    }

    #[test]
    fn what_was_spent_before_the_languages_changed_counts_in_the_sum_that_holds_then() {
        // Arabic with English until the first model is used up, then Arabic with Urdu: 120 for the whole call, and not 120 more.
        let money = with_translator(60, 120);
        they_speak(&money, "en", "ar");
        assert_eq!(all_of_the_first(&money), 48);
        book(&money, 1_000);
        one_more_ticket(&money, 48, 2_000);
        assert!(money.translator_is_over());
        they_speak(&money, "ur", "ar");
        assert_eq!((48 + all_of_the_first(&money), money.translator_is_over()), (108, true));
        // And back.
        book(&money, 2_000);
        one_more_ticket(&money, 108, 3_000);
        they_speak(&money, "en", "ar");
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (0, true));

        // Arabic with Urdu, then with English when more than 60 are spent: the call keeps the sum it had, and gets no new one.
        let money = with_translator(60, 120);
        they_speak(&money, "ur", "ar");
        spend(&money, 70);
        book(&money, 1_000);
        one_more_ticket(&money, 70, 2_000);
        they_speak(&money, "en", "ar");
        assert!(!money.translator_is_over());
        assert_eq!((70 + all_of_the_first(&money), money.translator_is_over()), (108, true));
    }

    /// The clocks of the server and of the relay are not the same, so nobody knows whether a ticket counts a part that was booked a moment
    /// before it. Until the next ticket no more is spent than is there for certain. Nobody is told that it is over when that one can bring
    /// the first model back.
    #[test]
    fn the_first_model_never_comes_back_after_the_app_was_told_that_it_is_over() {
        // The server was away, and half an hour comes to it at once.
        let money = with_translator(60, 120);
        they_speak(&money, "ur", "ar");
        spend(&money, 40);
        book(&money, 1_000);
        one_more_ticket(&money, 40, 1_010);
        assert_eq!((40 + all_of_the_first(&money), money.translator_is_over()), (68, false));
        book(&money, 1_060);
        one_more_ticket(&money, 68, 1_600);
        assert_eq!((68 + all_of_the_first(&money), money.translator_is_over()), (108, true));

        // One minute is not worth a silent wait: a simpler one goes on from here, so that is told, and the next ticket changes nothing.
        let money = with_translator(60, 120);
        they_speak(&money, "en", "ar");
        spend(&money, 40);
        book(&money, 1_000);
        spend(&money, 2);
        book(&money, 1_060);
        one_more_ticket(&money, 42, 1_070);
        assert_eq!((42 + all_of_the_first(&money), money.translator_is_over()), (46, true));
        book(&money, 1_120);
        one_more_ticket(&money, 46, 1_700);
        assert_eq!((all_of_the_first(&money), money.translator_is_over()), (0, true));

        // Nothing is left, whatever that ticket counts: this is the end at once.
        let money = with_translator(60, 120);
        they_speak(&money, "en", "ar");
        spend(&money, 48);
        book(&money, 1_000);
        for at in [1_010, 1_700] {
            one_more_ticket(&money, 48, at);
            assert_eq!((all_of_the_first(&money), money.translator_is_over()), (0, true), "{at}");
        }
    }

    #[test]
    fn a_newer_ticket_gives_the_translator_no_second_amount() {
        let money = with_translator(60, 120);
        assert_eq!(all_of_the_first(&money), 48);
        let (number, _) = money.part("c-1", 1_000, false).expect("there is something");
        money.booked(number, 1_000);
        // The call's own money did not pay for it.
        assert!(money.purse().booked.is_empty());
        let after = 1_000 + LEEWAY_SECS + 1;
        for (cents, at) in [(12, after), (60, 0), (12, after), (0, after)] {
            money.translator_ticket(Some(TranslatorCents { cents, ar_ur: cents + 60 }), at);
            assert!(money.translator_is_over(), "{cents}");
            assert!(money.hold_translation(LINE, CENT, Payer::First).is_none(), "{cents}");
        }
        // One without the claim takes nothing away.
        money.translator_ticket(Some(TranslatorCents { cents: 12, ar_ur: 72 }), after);
        money.translator_ticket(None, after);
        assert!(money.hold_translation(LINE, 12 * CENT, Payer::Second).is_some());
        assert!(money.hold_translation(LINE, 1, Payer::Second).is_none());
    }

    /// Many lines at once: what is only set aside does not end the first model, and together they never cost more than there is.
    #[test]
    fn money_that_comes_back_is_no_end_of_the_first_model() {
        let money = with_translator(60, 120);
        let lines: Vec<Held> = std::iter::from_fn(|| money.hold_translation(LINE, 10 * CENT, Payer::First)).collect();
        assert_eq!((lines.len(), money.translator_is_over()), (4, false));
        for held in lines {
            held.answered(CENT);
        }
        assert_eq!(money.used_by_translator(), Some(4 * CENT));
        // One that never left comes back whole, and one without a bill stays paid.
        money.hold_translation(LINE, 10 * CENT, Payer::First).expect("it fits").unused();
        drop(money.hold_translation(LINE, 10 * CENT, Payer::First));
        assert_eq!(money.used_by_translator(), Some(14 * CENT));
    }

    #[test]
    fn without_money_of_its_own_a_translation_is_paid_by_the_call_as_before() {
        let money = Money::of(5);
        they_speak(&money, "ur", "ar");
        money.hold_translation(LINE, 5 * CENT, Payer::First).expect("it fits").answered(5 * CENT);
        assert_eq!((money.used(), money.used_by_translator(), money.translator_is_over()), (5 * CENT, None, false));
        assert!(money.hold_translation(LINE, 1, Payer::Second).is_none());
        let (number, _) = money.part("c-1", 1_000, false).expect("there is something");
        money.booked(number, 1_000);
        assert_eq!(money.purse().booked, [(1_000, 5 * CENT)]);
    }

    #[test]
    fn a_ticket_that_names_no_money_gives_none() {
        for money in [Money::default(), Money::of(0)] {
            money.ticket(None, 0);
            assert!(money.is_used_up() && money.is_little());
            assert!(money.hold(ROW, 1).is_none());
        }
        let money = Money::of(50);
        money.ticket(None, 0);
        assert!(money.is_used_up());
        assert!(money.hold(ROW, 1).is_none());
        money.ticket(Some(u64::MAX), 0);
        assert!(!money.is_used_up());
    }

    #[test]
    fn the_last_part_is_for_the_lines_with_a_fact() {
        let money = Money::of(50);
        assert!(!money.is_little());
        drop(money.hold(ROW, 400_000));
        assert!(!money.is_little());
        drop(money.hold(ROW, CLIP));
        assert!(money.is_little() && !money.is_used_up());
    }

    #[test]
    fn what_a_judge_gives_back_is_not_missing_while_he_is_asked() {
        let money = Money::of(50);
        drop(money.hold(ROW, 370_000));
        let judge = money.hold(ROW, 35_000).expect("it fits");
        assert!(!money.is_little(), "13 cents, and 3.5 of them come back");
        judge.answered(2_000);
        assert!(!money.is_little());
        let judge = money.hold(ROW, 35_000).expect("it fits");
        judge.answered(35_000);
        assert!(money.is_little(), "9.3 cents");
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

    /// The questions to a model of one call: every kind is on, with this much money for each.
    fn asker(money: &Money, kinds: &[Kind], cents: u64) -> (Asker, Arc<Lines>) {
        let row =
            json!({"models": MODELS, "timeout_ms": 1_200, "most_asks": 5_000, "most_cents": cents});
        let row: AskRow = serde_json::from_value(row).expect("a row");
        let asks = Asks::from_iter(
            kinds
                .iter()
                .map(|kind| (kind.name().to_owned(), row.clone())),
        );
        let rooms = Arc::new(Rooms::default());
        rooms.told(COMPANY, Share::default());
        let lines = Arc::new(Lines::default());
        let config = Arc::new(Shared::new(RelayConfig::built_in()));
        let books = Books::new(config, lines.clone());
        let asks = Arc::new(Shared::new(asks));
        let door = Door::new(asks, rooms, &books, money.clone(), Kinds::default());
        (Asker::new(door, books, "c_1", Instant::now()), lines)
    }

    const MODELS: [&str; 2] = ["claude-haiku-5-5", "claude-opus-5-5"];

    #[derive(Debug, Default)]
    struct Lines(Mutex<Vec<CostLine>>);

    impl Costs for Lines {
        fn wrote(&self, line: &CostLine) {
            self.0.lock().expect("no panic").push(line.clone());
        }
    }

    fn question(kind: Kind, model: &'static str, language: &'static str) -> Question {
        let most = Usage {
            cache_write_tokens: 12_000,
            output_tokens: 300,
            ..Usage::default()
        };
        let until = Instant::now() + Duration::from_millis(1_200);
        Question {
            kind,
            model,
            language,
            most,
            until,
        }
    }

    /// The month of our user is counted from these numbers, and the relay's own log from the lines: they are the same.
    #[tokio::test(start_paused = true)]
    async fn what_goes_to_the_server_is_what_the_lines_say() {
        const KINDS: [(Kind, &str); 6] = [
            (Kind::FirstLook, "checks"),
            (Kind::KeepWarm, "checks"),
            (Kind::Sentence, "answers"),
            (Kind::ShortReply, "answers"),
            (Kind::Answer, "answers"),
            (Kind::Missed, "missed"),
        ];
        let money = Money::of(100_000);
        let (asker, lines) = asker(&money, &KINDS.map(|(kind, _)| kind), 100_000);
        // Tries, money, time limits.
        let mut wants = BTreeMap::<(String, String, String), (u64, u64, u64)>::new();
        for n in 0..360_u32 {
            let (kind, job) = KINDS[n as usize % 6];
            let model = MODELS[n as usize / 6 % 2];
            let language = ["ur", "ar", "en"][n as usize / 12 % 3];
            let leave = asker
                .open(question(kind, model, language))
                .expect("there is money");
            if n % 11 == 0 {
                drop(leave);
                continue;
            }
            let sent = leave.sent();
            advance(Duration::from_millis(100)).await;
            let used = Usage {
                input_tokens: 10 * n,
                cached_input_tokens: 7 * n,
                cache_write_tokens: n,
                output_tokens: n / 2,
                ..Usage::default()
            };
            match n % 5 {
                0 => {
                    advance(Duration::from_millis(1_200)).await;
                    drop(sent);
                }
                1 => sent.failed(WhyNot::Unreadable, None),
                2 => drop(sent),
                _ => sent.answered(Some(used)),
            }
            let paid = lines
                .0
                .lock()
                .expect("no panic")
                .last()
                .expect("its line")
                .micro_usd;
            let place = (language.to_owned(), model.to_owned(), job.to_owned());
            let row = wants.entry(place).or_default();
            *row = (row.0 + 1, row.1 + paid, row.2 + u64::from(n % 5 == 0));
        }
        let (_, body) = money.part("c_1", 1_000, true).expect("numbers");
        let body: Value = serde_json::from_slice(&body).expect("JSON");
        let text = |value: &Value| value.as_str().expect("a word").to_owned();
        let number = |value: &Value| value.as_u64().unwrap_or_default();
        let rows = body["rows"].as_array().expect("rows").iter();
        let got: BTreeMap<_, _> = rows
            .map(|row| {
                let place = (
                    text(&row["language"]),
                    text(&row["engine"]),
                    text(&row["job"]),
                );
                let failed = number(&row["no_timeout"]);
                (
                    place,
                    (
                        number(&row["tries"]),
                        number(&row["cost_micro_usd"]),
                        failed,
                    ),
                )
            })
            .collect();
        assert_eq!(got, wants);
        assert_eq!(got.values().map(|row| row.1).sum::<u64>(), money.used());
    }

    /// Nothing about suggestions was said at the beginning, so it is said when the money of the next ticket is gone.
    #[tokio::test(start_paused = true)]
    async fn a_call_that_began_without_money_hears_it_when_its_money_is_gone() {
        let money = Money::of(0);
        let (asker, _) = asker(&money, &[Kind::Sentence], 50);
        let sentence = || asker.open(question(Kind::Sentence, MODELS[0], "ur"));
        assert_eq!(sentence().err(), Some(WhyNot::NoMoney));
        assert!(
            !asker.door().tells_no_money(),
            "the call says more than that"
        );
        money.ticket(Some(1), 1_000);
        let mut asked = 0;
        while let Ok(leave) = sentence() {
            assert!(!asker.door().tells_no_money(), "there is some");
            leave.sent().answered(None);
            asked += 1;
        }
        assert!(asked > 0);
        let told = [(); 2].map(|()| asker.door().tells_no_money());
        assert_eq!(told, [true, false], "once in a call");
    }
}
